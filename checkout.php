<?php
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";
include_once "includes/batch_stock_util.php"; // Batch-aware stock handling

// Simple mobile detection
$isMobile = false;
if (isset($_SERVER['HTTP_USER_AGENT'])) {
    $userAgent = $_SERVER['HTTP_USER_AGENT'];
    $isMobile = preg_match('/(Mobile|Android|iPhone|iPad|iPod|BlackBerry|Windows Phone)/i', $userAgent);
}

// Check if the user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$username = $isLoggedIn ? $_SESSION['username'] : null;

if ($conn->connect_error) {
    die("Database connection failed: " . $conn->connect_error);
}

// Function to calculate shipping fee based on state/province
function calculateShippingFee($state) {
    // Define province groups (keeping original Philippine provinces for compatibility)
    $luzon_provinces = ['Metro Manila', 'Laguna', 'Cavite', 'Rizal', 'Bulacan', 'Batangas', 'Quezon', 'Pampanga', 'Nueva Ecija', 'Pangasinan'];
    $visayas_provinces = ['Cebu', 'Iloilo', 'Negros Occidental'];
    $mindanao_provinces = ['Davao'];
    
    if (in_array($state, $luzon_provinces)) {
        return 70;
    } elseif (in_array($state, $visayas_provinces)) {
        return 80;
    } elseif (in_array($state, $mindanao_provinces)) {
        return 100;
    }
    
    // Default for other Philippines provinces (can be adjusted)
    return 70;
}

// Function to get logistics provider based on location
function getLogisticsProvider($state) {
    // For Philippines, use J&T
    return "J&T Express";
    
    // Future: Add international logistics providers here
    // if (isInternational($state)) {
    //     return "DHL" or "FedEx" etc.
    // }
}

// Check if the cart exists
$cart = isset($_SESSION['cart']) ? $_SESSION['cart'] : [];

// Get selected items from POST or use all items if none selected
$selected_items = [];
if (isset($_POST['selected_items']) && !empty($_POST['selected_items'])) {
    $selected_cart_keys = explode(',', $_POST['selected_items']);
    foreach ($cart as $item) {
        if (in_array($item['cart_key'], $selected_cart_keys)) {
            $selected_items[] = $item;
        }
    }
} else {
    // If no items selected, use all cart items (fallback)
    $selected_items = $cart;
}

// Redirect to cart if no items selected for checkout
if (empty($selected_items)) {
    $_SESSION['error'] = 'Please select items to checkout.';
    header("Location: cart.php");
    exit();
}

// Calculate the subtotal amount for selected items only
$subtotal = 0;
foreach ($selected_items as $item) {
    $subtotal += $item['price'] * $item['quantity'];
}

// Fetch customer details if logged in and calculate shipping
$customer = null;
$shipping_fee = 0;
$logistics_provider = "";
if (isset($_SESSION['user_id'])) {
    $user_id = $_SESSION['user_id'];
    $cust_stmt = $conn->prepare("SELECT full_name, phone, address, city, country, state, postal_code FROM users WHERE user_id = ?");
    $cust_stmt->bind_param("i", $user_id);
    $cust_stmt->execute();
    $customer = $cust_stmt->get_result()->fetch_assoc();
    
    if ($customer && $customer['state']) {
        $shipping_fee = calculateShippingFee($customer['state']);
        $logistics_provider = getLogisticsProvider($customer['state']);
    }
}

// Calculate the total amount including shipping
$total = $subtotal + $shipping_fee;

// Handle form submission for checkout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['place_order'])) {
    if (!isset($_SESSION['user_id'])) {
        // Store checkout intent and cart data for post-login continuation
        $_SESSION['checkout_intent'] = true;
        $_SESSION['redirect_after_login'] = 'checkout.php';
        
        // Ensure cart is preserved in session (it should already be there)
        if (empty($_SESSION['cart'])) {
            die("Your cart is empty. Please add items to your cart before checking out.");
        }
        
        // Show a message and redirect to login
        $_SESSION['info_message'] = "Please login to complete your order. Your cart will be preserved.";
        header("Location: auth/login.php");
        exit();
    }

    $user_id = $_SESSION['user_id'];
    $status = 'Order Placed';

    // Ensure DB schema supports new statuses (ENUM migration) before inserting
    try {
        $colRes = $conn->query("SHOW COLUMNS FROM orders LIKE 'status'");
        if ($colRes && $colRes->num_rows > 0) {
            $col = $colRes->fetch_assoc();
            $type = strtolower($col['Type'] ?? '');
            $desiredEnum = "ENUM('Order Placed','Payment Submitted','Payment Approved','Packing Order','Shipped','Delivered','Failed to Receive','Failed to Deliver','Cancelled')";
            if (substr($type, 0, 5) === 'enum(') {
                $needsAlter = false;
                foreach (['Order Placed','Payment Submitted','Payment Approved','Packing Order','Shipped','Delivered','Failed to Receive','Failed to Deliver','Cancelled'] as $v) {
                    if (strpos($type, "'" . strtolower($v) . "'") === false && strpos($type, "'" . $v . "'") === false) {
                        $needsAlter = true; break;
                    }
                }
                if ($needsAlter) {
                    $conn->query("ALTER TABLE orders MODIFY status $desiredEnum NOT NULL DEFAULT 'Order Placed'");
                }
            }
        }
    } catch (Throwable $e) { /* ignore */ }

    // Start transaction for data consistency
    $conn->begin_transaction();
    
    try {
        // Insert the order into the `orders` table with shipping fee
        $order_query = "INSERT INTO orders (user_id, total_price, shipping_fee, status) VALUES (?, ?, ?, ?)";
        $stmt = $conn->prepare($order_query);
        $stmt->bind_param("idds", $user_id, $total, $shipping_fee, $status);

        if (!$stmt->execute()) {
            throw new Exception("Failed to place order: " . $stmt->error);
        }

        $order_id = $conn->insert_id; // Get the newly created order ID
        $_SESSION['last_order_id'] = $order_id;

        // Check if order_items table has variety/size columns, if not add them
        $check_columns = $conn->query("SHOW COLUMNS FROM order_items LIKE 'variety'");
        if ($check_columns->num_rows === 0) {
            // Add variety and size columns to order_items table
            $conn->query("ALTER TABLE order_items ADD COLUMN variety VARCHAR(100) NULL AFTER subtotal");
            $conn->query("ALTER TABLE order_items ADD COLUMN size ENUM('XXS','XS','S','M','XL','XXL') NULL AFTER variety");
            $conn->query("ALTER TABLE order_items ADD COLUMN variety_id INT(11) NULL AFTER size");
        }

        // Ensure order_item_batches mapping table exists (for batch allocations)
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS order_item_batches (
                order_item_batch_id INT AUTO_INCREMENT PRIMARY KEY,
                order_item_id INT NOT NULL,
                batch_id INT NOT NULL,
                quantity INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) { /* ignore */ }

        // Insert each item into the `order_items` table and decrease stock
        foreach ($selected_items as $item) {
            $product_id = $item['product_id'];
            $quantity = $item['quantity'];
            $variety = isset($item['variety']) && !empty($item['variety']) ? $item['variety'] : null;
            $size = isset($item['size']) && !empty($item['size']) ? $item['size'] : null;
            $variety_id = isset($item['variety_id']) && !empty($item['variety_id']) ? intval($item['variety_id']) : null;

            // Insert into `order_items` with variety and size information
            $order_item_query = "INSERT INTO order_items (order_id, product_id, quantity, subtotal, variety, size, variety_id) VALUES (?, ?, ?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($order_item_query);
            $subtotal_item = $item['price'] * $quantity;
            $stmt->bind_param("iiidssi", $order_id, $product_id, $quantity, $subtotal_item, $variety, $size, $variety_id);

            if (!$stmt->execute()) {
                throw new Exception("Failed to add order item: " . $stmt->error);
            }

            // Decrease stock appropriately based on whether item has varieties
            if ($variety_id && $size) {
                // Update variety-specific stock
                $update_variety_stock = "UPDATE product_variety_sizes SET quantity = quantity - ? WHERE variety_id = ? AND size = ?";
                $stmt_var = $conn->prepare($update_variety_stock);
                $stmt_var->bind_param("iis", $quantity, $variety_id, $size);
                
                if (!$stmt_var->execute()) {
                    throw new Exception("Failed to update variety stock: " . $stmt_var->error);
                }
                
                // Check if the variety stock went below zero
                $check_stock = "SELECT quantity FROM product_variety_sizes WHERE variety_id = ? AND size = ?";
                $stmt_check = $conn->prepare($check_stock);
                $stmt_check->bind_param("is", $variety_id, $size);
                $stmt_check->execute();
                $result_check = $stmt_check->get_result();
                if ($result_check->num_rows > 0) {
                    $stock_row = $result_check->fetch_assoc();
                    if ($stock_row['quantity'] < 0) {
                        throw new Exception("Insufficient stock for variety: $variety, size: $size");
                    }
                }
                $result_check->free();
                $stmt_check->close();
                $stmt_var->close();
            } elseif ($size) {
                // Update legacy product_sizes stock
                $update_size_stock = "UPDATE product_sizes SET quantity = quantity - ? WHERE product_id = ? AND size = ?";
                $stmt_size = $conn->prepare($update_size_stock);
                $stmt_size->bind_param("iis", $quantity, $product_id, $size);
                
                if (!$stmt_size->execute()) {
                    throw new Exception("Failed to update size stock: " . $stmt_size->error);
                }
                
                // Check if the size stock went below zero
                $check_stock = "SELECT quantity FROM product_sizes WHERE product_id = ? AND size = ?";
                $stmt_check = $conn->prepare($check_stock);
                $stmt_check->bind_param("is", $product_id, $size);
                $stmt_check->execute();
                $result_check = $stmt_check->get_result();
                if ($result_check->num_rows > 0) {
                    $stock_row = $result_check->fetch_assoc();
                    if ($stock_row['quantity'] < 0) {
                        throw new Exception("Insufficient stock for size: $size");
                    }
                }
                $result_check->free();
                $stmt_check->close();
                $stmt_size->close();
            }

            // Allocate and deduct batches, and record allocation map for returns/cancellations
            $order_item_id = $conn->insert_id;
            $alloc = allocateAndDeductBatches($conn, $product_id, $quantity);
            if (!$alloc['success']) {
                throw new Exception("Insufficient stock to fulfill quantity for product ID: $product_id");
            }
            if (!empty($alloc['allocations'])) {
                $insAlloc = $conn->prepare("INSERT INTO order_item_batches (order_item_id, batch_id, quantity) VALUES (?, ?, ?)");
                foreach ($alloc['allocations'] as $a) {
                    $bId = intval($a['batch_id']);
                    $qAlloc = intval($a['qty']);
                    $insAlloc->bind_param("iii", $order_item_id, $bId, $qAlloc);
                    if (!$insAlloc->execute()) {
                        throw new Exception("Failed to record batch allocation: " . $insAlloc->error);
                    }
                }
                $insAlloc->close();
            }
        }

        // Commit the transaction
        $conn->commit();

    // Remove only checked out items from cart
        if (isset($_POST['selected_items']) && !empty($_POST['selected_items'])) {
            $selected_cart_keys = explode(',', $_POST['selected_items']);
            $remaining_cart = [];
            foreach ($_SESSION['cart'] as $item) {
                if (!in_array($item['cart_key'], $selected_cart_keys)) {
                    $remaining_cart[] = $item;
                }
            }
            $_SESSION['cart'] = $remaining_cart;
            
            // Clear selection
            $_SESSION['selected_items'] = [];
        } else {
            // Clear entire cart if no specific selection
            $_SESSION['cart'] = [];
        }
        
        // Clear checkout intent
        unset($_SESSION['checkout_intent']);
        unset($_SESSION['redirect_after_login']);
        
        // Show success message on the same page (original flow)
        $success_message = "Thank you for your purchase! Your order has been placed.";
        
    } catch (Exception $e) {
        // Rollback the transaction on error
        $conn->rollback();
        die("Checkout failed: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout - Julie's RTW Shop</title>
    <link rel="stylesheet" href="assets/css/styles.css?v=25">
    <link rel="stylesheet" href="assets/css/checkout.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="assets/js/home.js?v=7" defer></script>
    
    
    </head>
<body>
    <?php include 'includes/loading_screen.php'; ?>
    <?php include 'includes/navbar.php'; ?>

    <?php
        // Prepare to emit toast(s) via JS and then clear session flashes
        $toasts = [];
        if (isset($_SESSION['message'])) { $toasts[] = ['type'=>'success','text'=>$_SESSION['message']]; unset($_SESSION['message']); }
        if (isset($_SESSION['error'])) { $toasts[] = ['type'=>'error','text'=>$_SESSION['error']]; unset($_SESSION['error']); }
        if (!empty($success_message)) { $toasts[] = ['type'=>'success','text'=>$success_message]; }
    ?>
    <div id="toast-container" aria-live="polite" aria-atomic="true" style="position: fixed; bottom: 20px; right: 20px; z-index: 9999; display: flex; flex-direction: column; align-items: flex-end;"></div>
    <?php if (!empty($toasts)): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function(){
            const toasts = <?= json_encode($toasts, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
            const container = document.getElementById('toast-container');
            function showToast(text, type) {
                const el = document.createElement('div');
                el.className = 'toast-notification ' + (type === 'error' ? 'toast-error' : 'toast-success');
                el.style.minWidth = '260px';
                el.style.maxWidth = '380px';
                el.style.background = '#ffffff';
                el.style.color = '#222';
                el.style.padding = '12px 14px';
                el.style.borderRadius = '8px';
                el.style.boxShadow = '0 8px 20px rgba(0,0,0,0.12)';
                el.style.marginTop = '10px';
                el.style.display = 'flex';
                el.style.gap = '10px';
                el.style.alignItems = 'center';
                el.style.fontFamily = "Inter, system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial";
                el.style.borderLeft = '6px solid ' + (type === 'error' ? '#dc3545' : '#28a745');
                el.innerHTML = `<div class="toast-body">${text}</div>`;
                container.appendChild(el);
                // Auto hide after 5s
                setTimeout(() => {
                    el.style.opacity = '0';
                    el.style.transform = 'translateX(20px)';
                    setTimeout(() => { try { container.removeChild(el); } catch(e){} }, 400);
                }, 5000);
            }
            toasts.forEach(t => showToast(t.text, t.type || 'success'));
        });
    </script>
    <?php endif; ?>

    <main>
    <div class="checkout-wrapper">
        <div class="checkout-container">
            <!-- Header -->
            <div class="checkout-header">
                <h1>Checkout</h1>
            </div>

            <!-- Info Message for Returning Users -->
            <?php if (!isset($success_message) && isset($_SESSION['checkout_intent'])): ?>
                <div class="info-message">
                    <p>Welcome back! You can now continue with your order.</p>
                </div>
            <?php endif; ?>

            <!-- Customer Details and Shipping Information -->
            <?php if (!isset($success_message) && $customer): ?>
                <div class="customer-info-grid">
                    <!-- Shipping Details Card -->
                    <div class="info-card">
                        <h3>Shipping Details</h3>
                        <p><strong>Name:</strong> <?= htmlspecialchars($customer['full_name']) ?></p>
                        <p><strong>Phone:</strong> <?= htmlspecialchars($customer['phone']) ?></p>
                        <p>
                            <strong>Address:</strong><br>
                            <?= htmlspecialchars($customer['address']) ?>,<br>
                            <?= htmlspecialchars($customer['city']) ?>,
                            <?= htmlspecialchars($customer['state']) ?>
                            <?= htmlspecialchars($customer['postal_code']) ?>
                        </p>
                    </div>

                    <!-- Shipping Fee Card -->
                    <div class="info-card shipping-card">
                        <h3>Shipping Information</h3>
                        <p><strong>Logistics Provider:</strong> <?= htmlspecialchars($logistics_provider) ?></p>
                        <p><strong>Shipping Fee:</strong> ₱<?= number_format($shipping_fee, 2) ?></p>
                        <p class="delivery-estimate">Estimated delivery: 3-5 business days</p>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!isset($success_message)): ?>
            <!-- Order Summary -->
            <div class="order-summary">
                <h2>Order Summary</h2>
                
                <div class="product-container">
                    <?php foreach ($selected_items as $item): ?>
                        <div class="product-item">
                            <!-- Product Image -->
                            <div class="product-image">
                                <a href="viewproduct.php?id=<?= $item['product_id'] ?>">
                                    <img src="<?= htmlspecialchars($item['image_url']) ?>" 
                                         alt="<?= htmlspecialchars($item['name']) ?>"
                                         onerror="this.onerror=null;this.src='assets/images/default.png';">
                                </a>
                            </div>

                            <!-- Product Details -->
                            <div class="product-details">
                                <div>
                                    <p class="product-name"><?= htmlspecialchars($item['name']) ?></p>
                                    
                                    <div class="product-meta">
                                        <?php if (isset($item['variety']) && !empty($item['variety'])): ?>
                                            <div class="product-meta-item">
                                                <strong>Variety:</strong> <?= htmlspecialchars($item['variety']) ?>
                                            </div>
                                        <?php endif; ?>
                                        
                                        <?php if (isset($item['size']) && !empty($item['size'])): ?>
                                            <div class="product-meta-item">
                                                <strong>Size:</strong> <?= htmlspecialchars($item['size']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="product-pricing">
                                    <div>
                                        <p class="product-price">₱<?= number_format($item['price'], 2) ?></p>
                                        <p class="product-quantity">Quantity: <?= $item['quantity'] ?></p>
                                    </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!isset($success_message)): ?>
            <!-- Totals Section -->
            <div class="totals-container">
                <div class="totals-row">
                    <span>Subtotal:</span>
                    <span>₱<?= number_format($subtotal, 2) ?></span>
                </div>
                <div class="totals-row">
                    <span>Shipping Fee:</span>
                    <span>₱<?= number_format($shipping_fee, 2) ?></span>
                </div>
                <hr class="totals-divider">
                <div class="totals-final">
                    <span>Total Amount:</span>
                    <span>₱<?= number_format($total, 2) ?></span>
                </div>
            </div>
            <?php endif; ?>

            <!-- Payment Form (shown after successful order placement) -->
            <?php if (isset($success_message)): ?>
                <!-- GCash Payment Form -->
                <div class="payment-section">
                    <h3>GCash Payment Details</h3>
                    
                    <div class="payment-info">
                        <p>Send payment to:</p>
                        <p><strong>GCash Number: 09XXXXXXXXX</strong></p>
                        <p><strong>Account Name: Julie's RTW Shop</strong></p>
                    </div>

                    <form method="POST" action="submit_payment.php" enctype="multipart/form-data" class="payment-form">
                        <input type="hidden" name="order_id" value="<?= $_SESSION['last_order_id'] ?? '' ?>">
                        
                        <div class="form-group">
                            <label for="gcash_name">GCash Account Name *</label>
                            <input type="text" id="gcash_name" name="gcash_name" required placeholder="Enter your GCash account name">
                        </div>

                        <div class="form-group">
                            <label for="gcash_number">GCash Number *</label>
                            <input type="text" id="gcash_number" name="gcash_number" required placeholder="09XXXXXXXXX" maxlength="11">
                        </div>

                        <div class="form-group">
                            <label for="proof_image">Upload Payment Screenshot *</label>
                            <input type="file" id="proof_image" name="proof_image" accept="image/*" required>
                        </div>

                        <button type="submit" class="btn-submit-payment">Submit Payment Proof</button>
                    </form>
                </div>
            <?php else: ?>
                <!-- Place Order Button -->
                <div class="checkout-actions">
                    <form method="POST" action="checkout.php">
                        <?php if (isset($_POST['selected_items'])): ?>
                            <input type="hidden" name="selected_items" value="<?= htmlspecialchars($_POST['selected_items']) ?>">
                        <?php endif; ?>
                        <button type="submit" name="place_order" class="btn-primary">Place Order</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
    </main>
</body>
</html>