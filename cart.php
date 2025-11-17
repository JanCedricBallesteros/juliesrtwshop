<?php
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";

// Simple mobile detection
$isMobile = false;
if (isset($_SERVER['HTTP_USER_AGENT'])) {
    $userAgent = $_SERVER['HTTP_USER_AGENT'];
    $isMobile = preg_match('/(Mobile|Android|iPhone|iPad|iPod|BlackBerry|Windows Phone)/i', $userAgent);
}

// Check if the user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$username = $isLoggedIn ? $_SESSION['username'] : null;

// Check if the cart exists
$cart = isset($_SESSION['cart']) ? $_SESSION['cart'] : [];

// Initialize selected items if not set
if (!isset($_SESSION['selected_items'])) {
    $_SESSION['selected_items'] = array_column($cart, 'cart_key');
}

// Handle item selection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_selection') {
    if (isset($_POST['cart_key'])) {
        $cart_key = $_POST['cart_key'];
        if (in_array($cart_key, $_SESSION['selected_items'])) {
            $_SESSION['selected_items'] = array_filter($_SESSION['selected_items'], function($key) use ($cart_key) {
                return $key !== $cart_key;
            });
        } else {
            $_SESSION['selected_items'][] = $cart_key;
        }
    } elseif (isset($_POST['select_all'])) {
        if ($_POST['select_all'] === '1') {
            $_SESSION['selected_items'] = array_column($cart, 'cart_key');
        } else {
            $_SESSION['selected_items'] = [];
        }
    }
    header('Location: cart.php');
    exit;
}

// Handle cart updates (e.g., remove item or update quantity)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'remove' && isset($_POST['cart_key'])) {
        // Remove item from cart using cart_key for exact match
        $cart_key = $_POST['cart_key'];
        foreach ($cart as $index => $item) {
            if (isset($item['cart_key']) && $item['cart_key'] === $cart_key) {
                unset($cart[$index]);
                break;
            }
        }
        $_SESSION['cart'] = array_values($cart); // Reindex the cart array
    } elseif (isset($_POST['action']) && $_POST['action'] === 'change_variation' && isset($_POST['cart_key'], $_POST['new_variety'], $_POST['new_size'])) {
        // Change variation and size for cart item
        $cart_key = $_POST['cart_key'];
        $new_variety = $_POST['new_variety'];
        $new_size = $_POST['new_size'];

        foreach ($cart as &$item) {
            if (isset($item['cart_key']) && $item['cart_key'] === $cart_key) {
                // Check stock for new variation/size combination
                $available_stock = 0;
                
                if ($new_variety && $new_variety !== 'none') {
                    $stock_query = "
                        SELECT pvs.quantity 
                        FROM product_variety_sizes pvs 
                        JOIN product_varieties pv ON pvs.variety_id = pv.variety_id 
                        WHERE pv.product_id = ? AND pv.variety_name = ? AND pvs.size = ?
                    ";
                    $stmt = $conn->prepare($stock_query);
                    $stmt->bind_param("iss", $item['product_id'], $new_variety, $new_size);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    if ($result->num_rows > 0) {
                        $available_stock = $result->fetch_assoc()['quantity'];
                    }
                    $stmt->close();
                } else {
                    $stmt = $conn->prepare("SELECT quantity FROM product_sizes WHERE product_id = ? AND size = ?");
                    $stmt->bind_param("is", $item['product_id'], $new_size);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    if ($result->num_rows > 0) {
                        $available_stock = $result->fetch_assoc()['quantity'];
                    }
                    $stmt->close();
                }

                if ($available_stock > 0) {
                    $item['variety'] = $new_variety !== 'none' ? $new_variety : '';
                    $item['size'] = $new_size;
                    if ($item['quantity'] > $available_stock) {
                        $item['quantity'] = $available_stock;
                    }
                    // Update cart_key to reflect new combination
                    $item['cart_key'] = $item['product_id'] . '_' . $new_variety . '_' . $new_size;
                    $_SESSION['success'] = "Variation updated successfully!";
                } else {
                    $_SESSION['error'] = "This combination is out of stock.";
                }
                break;
            }
        }
        $_SESSION['cart'] = $cart;
    } elseif (isset($_POST['action']) && $_POST['action'] === 'update' && isset($_POST['cart_key'], $_POST['quantity'])) {
        // Update item quantity using cart_key for exact match
        $cart_key = $_POST['cart_key'];
        $quantity = max(1, intval($_POST['quantity'])); // Ensure quantity is at least 1

        foreach ($cart as &$item) {
            if (isset($item['cart_key']) && $item['cart_key'] === $cart_key) {
                // Check stock availability for this specific variety and size
                $available_stock = 0;
                
                if (isset($item['variety']) && $item['variety']) {
                    // Check variety-specific stock
                    $stock_query = "
                        SELECT pvs.quantity 
                        FROM product_variety_sizes pvs 
                        JOIN product_varieties pv ON pvs.variety_id = pv.variety_id 
                        WHERE pv.product_id = ? AND pv.variety_name = ? AND pvs.size = ?
                    ";
                    $stmt = $conn->prepare($stock_query);
                    $stmt->bind_param("iss", $item['product_id'], $item['variety'], $item['size']);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    if ($result->num_rows > 0) {
                        $available_stock = $result->fetch_assoc()['quantity'];
                    }
                    $stmt->close();
                } else {
                    // Check legacy product_sizes stock
                    $stmt = $conn->prepare("SELECT quantity FROM product_sizes WHERE product_id = ? AND size = ?");
                    $stmt->bind_param("is", $item['product_id'], $item['size']);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    if ($result->num_rows > 0) {
                        $available_stock = $result->fetch_assoc()['quantity'];
                    }
                    $stmt->close();
                }

                // Restrict quantity to available stock
                if ($quantity > $available_stock) {
                    $quantity = $available_stock;
                    $_SESSION['error'] = "Quantity exceeds available stock. Set to maximum available ({$available_stock}).";
                }

                $item['quantity'] = $quantity;
                break;
            }
        }
        $_SESSION['cart'] = $cart;
    }
}

// Function to calculate shipping fee based on state/province (same as checkout.php)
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

// Recalculate the cart after updates
$total = 0;
$selected_total = 0;
$selected_count = 0;

foreach ($cart as $item) {
    $total += $item['price'] * $item['quantity'];
    if (in_array($item['cart_key'], $_SESSION['selected_items'])) {
        $selected_total += $item['price'] * $item['quantity'];
        $selected_count++;
    }
}

// Indicate this page's search scope for the shared navbar; dynamic filtering handled client-side
$searchScope = 'cart';
$searchTerm = '';

// Calculate shipping fee based on user's location (same logic as checkout.php)
$shipping_fee = 0;
$user_location = null;
if (isset($_SESSION['user_id'])) {
    $user_id = $_SESSION['user_id'];
    $location_stmt = $conn->prepare("SELECT state FROM users WHERE user_id = ?");
    $location_stmt->bind_param("i", $user_id);
    $location_stmt->execute();
    $location_result = $location_stmt->get_result();
    if ($location_result->num_rows > 0) {
        $user_data = $location_result->fetch_assoc();
        $user_location = $user_data['state'];
        if ($user_location) {
            $shipping_fee = calculateShippingFee($user_location);
        }
    }
    $location_stmt->close();
} else {
    // Default shipping fee for non-logged-in users
    $shipping_fee = 70; // Default Luzon rate
}

$total_with_shipping = $total + ($total > 0 ? $shipping_fee : 0);
$selected_total_with_shipping = $selected_total + ($selected_count > 0 ? $shipping_fee : 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shopping Cart - Julie's RTW Shop</title>
    <link rel="stylesheet" href="assets/css/styles.css?v=25">
    <link rel="stylesheet" href="assets/css/cart.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="assets/js/home.js?v=7" defer></script>
    <script src="assets/js/cart-search.js?v=1" defer></script>
    <style>
        .cart-search-results { background:#fff; border:1px solid rgba(0,0,0,0.06); border-radius:12px; padding:16px; margin:16px 0; box-shadow:0 6px 20px rgba(0,0,0,0.06); }
        .cart-search-results .search-results-header { display:flex; align-items:center; gap:12px; justify-content:space-between; margin-bottom:12px; }
        .cart-search-results h2 { font-size:18px; margin:0; }
        #cart-search-count { color:#666; font-size:14px; }
        .cart-search-list { display:grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap:12px; }
        .cart-search-item { display:flex; gap:12px; align-items:flex-start; padding:10px; border:1px solid rgba(0,0,0,0.06); border-radius:10px; background:#fafafa; }
        .cart-search-item img { width:64px; height:64px; object-fit:cover; border-radius:8px; flex-shrink:0; }
        .cart-search-meta { font-size:12px; color:#666; }
        .btn-small { padding:6px 10px; font-size:12px; border-radius:8px; border:1px solid rgba(0,0,0,0.1); background:#fff; cursor:pointer; }
        /* Row highlight when jumping from search results */
        .highlight-row { box-shadow: 0 0 0 3px rgba(176,48,47,0.25) inset; animation: rowFlash 1.2s ease; }
        @keyframes rowFlash { 0%{ background:#fff8f8;} 60%{ background:#fff;} 100%{ background:#fff;} }
    </style>
    </head>
<body>
    <?php include 'includes/loading_screen.php'; ?>
    <?php include 'includes/navbar.php'; ?>

    <main>
        <div class="cart-container">
            <div class="cart-header">
                <h1 class="cart-title">Shopping Cart</h1>
            </div>
            
            <?php if (isset($_SESSION['error'])): ?>
                <div class="error-message"><?= $_SESSION['error']; unset($_SESSION['error']); ?></div>
            <?php endif; ?>
            <?php if (isset($_SESSION['success'])): ?>
                <div class="success-message"><?= $_SESSION['success']; unset($_SESSION['success']); ?></div>
            <?php endif; ?>
            
            <?php if (empty($cart)): ?>
                <div class="empty-cart">
                    <h3>Your cart is empty</h3>
                    <p>Looks like you haven't added anything to your cart yet.</p>
                    <a href="home.php" class="btn">Continue Shopping</a>
                </div>
            <?php else: ?>
                <div id="cart-search-results" class="cart-search-results" style="display:none;">
                    <div class="search-results-header">
                        <h2>Search Results</h2>
                        <div>
                            <span id="cart-search-count"></span>
                            <button id="cart-search-clear" class="btn-small" type="button">Clear</button>
                        </div>
                    </div>
                    <div id="cart-search-list" class="cart-search-list"></div>
                </div>
                <div class="cart-table">
                    <table>
                        <tbody>
                            <?php foreach ($cart as $item): ?>
                                <tr>
                                    <td class="item-checkbox">
                                        <input type="checkbox" class="item-selector" 
                                               data-cart-key="<?= htmlspecialchars($item['cart_key'] ?? '') ?>"
                                               <?= in_array($item['cart_key'], $_SESSION['selected_items']) ? 'checked' : '' ?>>
                                    </td>
                                    <td>
                                        <img src="<?= htmlspecialchars($item['image_url']) ?>" 
                                             alt="<?= htmlspecialchars($item['name']) ?>" 
                                             class="product-image">
                                    </td>
                                    <td class="product-details">
                                        <div class="product-name">
                                            <?= htmlspecialchars($item['name']) ?>
                                        </div>
                                        </div>
                                        <?php if (isset($item['variety']) && $item['variety']): ?>
                                            <div class="product-meta">
                                                <strong>Variety:</strong> <?= htmlspecialchars($item['variety']) ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (isset($item['size']) && $item['size']): ?>
                                            <div class="product-meta">
                                                <strong>Size:</strong> <?= htmlspecialchars($item['size']) ?>
                                            </div>
                                        <?php endif; ?>
                                </td>
                                <td class="selectors-cell">
                                    <?php
                                    // Fetch available variations for this product
                                    $variations_query = "SELECT DISTINCT variety_name FROM product_varieties WHERE product_id = ?";
                                    $stmt = $conn->prepare($variations_query);
                                    $stmt->bind_param("i", $item['product_id']);
                                    $stmt->execute();
                                    $variations_result = $stmt->get_result();
                                    $available_variations = [];
                                    while ($row = $variations_result->fetch_assoc()) {
                                        $available_variations[] = $row['variety_name'];
                                    }
                                    $stmt->close();

                                    // Fetch available sizes for current variation
                                    $current_variety = $item['variety'] ?? '';
                                    $available_sizes = [];
                                    
                                    if ($current_variety) {
                                        $sizes_query = "
                                            SELECT pvs.size, pvs.quantity 
                                            FROM product_variety_sizes pvs 
                                            JOIN product_varieties pv ON pvs.variety_id = pv.variety_id 
                                            WHERE pv.product_id = ? AND pv.variety_name = ?
                                        ";
                                        $stmt = $conn->prepare($sizes_query);
                                        $stmt->bind_param("is", $item['product_id'], $current_variety);
                                        $stmt->execute();
                                        $sizes_result = $stmt->get_result();
                                        while ($row = $sizes_result->fetch_assoc()) {
                                            $available_sizes[] = $row;
                                        }
                                        $stmt->close();
                                    } else {
                                        // Get legacy sizes
                                        $sizes_query = "SELECT size, quantity FROM product_sizes WHERE product_id = ?";
                                        $stmt = $conn->prepare($sizes_query);
                                        $stmt->bind_param("i", $item['product_id']);
                                        $stmt->execute();
                                        $sizes_result = $stmt->get_result();
                                        while ($row = $sizes_result->fetch_assoc()) {
                                            $available_sizes[] = $row;
                                        }
                                        $stmt->close();
                                    }
                                    ?>
                                    
                                    <?php if (!empty($available_variations)): ?>
                                        <div class="selector-group">
                                            <label>Variation:</label>
                                            <select class="variation-selector" 
                                                    data-cart-key="<?= htmlspecialchars($item['cart_key'] ?? '') ?>"
                                                    data-product-id="<?= $item['product_id'] ?>">
                                                <?php foreach ($available_variations as $variation): ?>
                                                    <option value="<?= htmlspecialchars($variation) ?>" 
                                                            <?= $variation === $current_variety ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($variation) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    <?php endif; ?>

                                    <div class="selector-group">
                                        <label>Size:</label>
                                        <select class="size-selector" 
                                                data-cart-key="<?= htmlspecialchars($item['cart_key'] ?? '') ?>"
                                                data-product-id="<?= $item['product_id'] ?>">
                                            <?php foreach ($available_sizes as $size_info): ?>
                                                <option value="<?= htmlspecialchars($size_info['size']) ?>" 
                                                        <?= $size_info['size'] === ($item['size'] ?? '') ? 'selected' : '' ?>
                                                        data-stock="<?= $size_info['quantity'] ?>">
                                                    <?= htmlspecialchars($size_info['size']) ?> 
                                                    (<?= $size_info['quantity'] ?> left)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </td>
                                <td class="price-cell">₱<?= number_format($item['price'], 2) ?></td>
                                <td>
                                    <?php
                                    // Get current stock for this specific variety and size
                                    $available_stock = 0;
                                    
                                    if (isset($item['variety']) && $item['variety']) {
                                        // Check variety-specific stock
                                        $stock_query = "
                                            SELECT pvs.quantity 
                                            FROM product_variety_sizes pvs 
                                            JOIN product_varieties pv ON pvs.variety_id = pv.variety_id 
                                            WHERE pv.product_id = ? AND pv.variety_name = ? AND pvs.size = ?
                                        ";
                                        $stmt = $conn->prepare($stock_query);
                                        $stmt->bind_param("iss", $item['product_id'], $item['variety'], $item['size']);
                                        $stmt->execute();
                                        $result = $stmt->get_result();
                                        if ($result->num_rows > 0) {
                                            $available_stock = $result->fetch_assoc()['quantity'];
                                        }
                                        $stmt->close();
                                    } else {
                                        // Check legacy product_sizes stock
                                        $size_value = $item['size'] ?? '';
                                        $stmt = $conn->prepare("SELECT quantity FROM product_sizes WHERE product_id = ? AND size = ?");
                                        $stmt->bind_param("is", $item['product_id'], $size_value);
                                        $stmt->execute();
                                        $result = $stmt->get_result();
                                        if ($result->num_rows > 0) {
                                            $available_stock = $result->fetch_assoc()['quantity'];
                                        }
                                        $stmt->close();
                                    }
                                    ?>
                                    <div class="quantity-form">
                                        <form method="POST" action="cart.php">
                                            <input type="hidden" name="cart_key" value="<?= htmlspecialchars($item['cart_key'] ?? '') ?>">
                                            <input type="number" name="quantity" value="<?= $item['quantity'] ?>" 
                                                   min="1" max="<?= $available_stock ?>" 
                                                   class="quantity-input">
                                            <span class="stock-info">Stock: <?= $available_stock ?></span>
                                            <button type="submit" name="action" value="update" class="update-btn">
                                                Update
                                            </button>
                                        </form>
                                    </div>
                                </td>
                                <td class="total-cell">₱<?= number_format($item['price'] * $item['quantity'], 2) ?></td>
                                <td>
                                    <form method="POST" action="cart.php">
                                        <input type="hidden" name="cart_key" value="<?= htmlspecialchars($item['cart_key'] ?? '') ?>">
                                        <button type="submit" name="action" value="remove" class="remove-btn">
                                            Remove
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <!-- Mobile Cart Items (visible only on mobile) -->
                <div class="mobile-cart-items">
                    <?php foreach ($cart as $item): ?>
                        <div class="mobile-cart-item">
                            <div class="mobile-item-header">
                                <input type="checkbox" class="mobile-item-checkbox item-selector" 
                                       data-cart-key="<?= htmlspecialchars($item['cart_key'] ?? '') ?>"
                                       <?= in_array($item['cart_key'], $_SESSION['selected_items']) ? 'checked' : '' ?>>
                                <img src="<?= htmlspecialchars($item['image_url']) ?>" 
                                     alt="<?= htmlspecialchars($item['name']) ?>" 
                                     class="mobile-item-image">
                                <div class="mobile-item-details">
                                    <div class="mobile-item-name"><?= htmlspecialchars($item['name']) ?></div>
                                    <?php if (isset($item['variety']) && $item['variety']): ?>
                                        <div class="mobile-item-meta"><strong>Variety:</strong> <?= htmlspecialchars($item['variety']) ?></div>
                                    <?php endif; ?>
                                    <?php if (isset($item['size']) && $item['size']): ?>
                                        <div class="mobile-item-meta"><strong>Size:</strong> <?= htmlspecialchars($item['size']) ?></div>
                                    <?php endif; ?>
                                    <div class="mobile-item-price">₱<?= number_format($item['price'], 2) ?></div>
                                </div>
                            </div>
                            
                            <div class="mobile-item-controls">
                                <div class="mobile-selectors">
                                    <?php
                                    // Get variations for mobile (same logic as desktop)
                                    $variations_query = "SELECT DISTINCT variety_name FROM product_varieties WHERE product_id = ?";
                                    $stmt = $conn->prepare($variations_query);
                                    $stmt->bind_param("i", $item['product_id']);
                                    $stmt->execute();
                                    $variations_result = $stmt->get_result();
                                    $available_variations = [];
                                    while ($row = $variations_result->fetch_assoc()) {
                                        $available_variations[] = $row['variety_name'];
                                    }
                                    $stmt->close();

                                    if (!empty($available_variations)): ?>
                                        <select class="variation-selector" data-cart-key="<?= htmlspecialchars($item['cart_key']) ?>">
                                            <option value="none" <?= ($item['variety'] == 'none' || !$item['variety']) ? 'selected' : '' ?>>No Variety</option>
                                            <?php foreach ($available_variations as $variation): ?>
                                                <option value="<?= htmlspecialchars($variation) ?>" 
                                                        <?= ($item['variety'] == $variation) ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($variation) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>

                                    <?php
                                    // Get sizes for mobile
                                    $current_variety = $item['variety'] ?? '';
                                    $available_sizes = [];
                                    
                                    if ($current_variety && $current_variety != 'none') {
                                        $sizes_query = "
                                            SELECT pvs.size, pvs.quantity 
                                            FROM product_variety_sizes pvs 
                                            JOIN product_varieties pv ON pvs.variety_id = pv.variety_id 
                                            WHERE pv.product_id = ? AND pv.variety_name = ?
                                        ";
                                        $stmt = $conn->prepare($sizes_query);
                                        $stmt->bind_param("is", $item['product_id'], $current_variety);
                                        $stmt->execute();
                                        $sizes_result = $stmt->get_result();
                                        while ($row = $sizes_result->fetch_assoc()) {
                                            $available_sizes[] = $row;
                                        }
                                        $stmt->close();
                                    } else {
                                        $sizes_query = "SELECT size, quantity FROM product_sizes WHERE product_id = ?";
                                        $stmt = $conn->prepare($sizes_query);
                                        $stmt->bind_param("i", $item['product_id']);
                                        $stmt->execute();
                                        $sizes_result = $stmt->get_result();
                                        while ($row = $sizes_result->fetch_assoc()) {
                                            $available_sizes[] = $row;
                                        }
                                        $stmt->close();
                                    }

                                    if (!empty($available_sizes)): ?>
                                        <select class="size-selector" data-cart-key="<?= htmlspecialchars($item['cart_key']) ?>">
                                            <option value="">Select Size</option>
                                            <?php foreach ($available_sizes as $size_info): ?>
                                                <option value="<?= htmlspecialchars($size_info['size']) ?>" 
                                                        <?= ($item['size'] == $size_info['size']) ? 'selected' : '' ?>
                                                        <?= ($size_info['quantity'] <= 0) ? 'disabled' : '' ?>>
                                                    <?= htmlspecialchars($size_info['size']) ?> 
                                                    (<?= $size_info['quantity'] ?> left)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="mobile-quantity-control">
                                    <input type="number" 
                                           class="mobile-quantity-input quantity-input" 
                                           value="<?= $item['quantity'] ?>" 
                                           min="1" 
                                           data-cart-key="<?= htmlspecialchars($item['cart_key']) ?>">
                                    <span class="mobile-item-total">₱<?= number_format($item['price'] * $item['quantity'], 2) ?></span>
                                </div>
                                
                                <form method="POST" style="display: inline;">
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="cart_key" value="<?= htmlspecialchars($item['cart_key']) ?>">
                                    <button type="submit" class="mobile-remove-btn" onclick="return confirm('Remove this item from cart?')">Remove</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <!-- Cart Controls -->
                <div class="cart-controls">
                    <div class="select-controls">
                        <div class="control-buttons">
                            <button type="button" class="control-btn" onclick="selectAllItems(true)">Select All</button>
                            <button type="button" class="control-btn" onclick="selectAllItems(false)">Deselect All</button>
                        </div>
                    </div>
                    <div class="selected-info">
                        <strong><?= $selected_count ?> of <?= count($cart) ?> items selected</strong>
                    </div>
                </div>
                
                <div class="cart-summary">
                    <div class="summary-row">
                        <span>Selected Subtotal:</span>
                        <span>₱<?= number_format($selected_total, 2) ?></span>
                    </div>
                    
                    <?php if ($selected_count > 0): ?>
                    <div class="summary-row">
                        <span>Shipping Fee:</span>
                        <span>₱<?= number_format($shipping_fee, 2) ?></span>
                    </div>
                    <?php if (!$isLoggedIn): ?>
                    <div style="font-size: 0.85em; color: #718096; text-align: center; margin: 10px 0;">
                        <em>Login to see shipping rates for your location</em>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                    
                    <div class="summary-row summary-total">
                        <span>Selected Total:</span>
                        <span class="selected-total-amount">₱<?= number_format($selected_total_with_shipping, 2) ?></span>
                    </div>
                    <form action="checkout.php" method="post">
                        <input type="hidden" name="selected_items" value="<?= implode(',', $_SESSION['selected_items']) ?>">
                        <button type="submit" class="checkout-btn" <?= $selected_count === 0 ? 'disabled' : '' ?>>
                            <?= $selected_count === 0 ? 'Select Items to Checkout' : "Proceed to Checkout ($selected_count items)" ?>
                        </button>
                    </form>
                </div>
            <?php endif; ?>
            
            <?php
            // "You May Also Like" section - Show random products from cart items' categories
            if (!empty($cart)) {
                // Get categories from current cart items
                $cartProductIds = array_column($cart, 'product_id');
                $productIdsList = implode(',', array_map('intval', $cartProductIds));
                
                // Get random products from same categories (excluding cart items)
                $recommendationQuery = "
                    SELECT DISTINCT p.product_id, p.name, p.image_url, p.price, p.stock 
                    FROM products p 
                    WHERE p.category_id IN (
                        SELECT DISTINCT category_id 
                        FROM products 
                        WHERE product_id IN ($productIdsList)
                    ) 
                    AND p.product_id NOT IN ($productIdsList)
                    AND p.stock > 0
                    ORDER BY RAND() 
                    LIMIT 8
                ";
                
                $recommendationResult = $conn->query($recommendationQuery);
                
                if ($recommendationResult && $recommendationResult->num_rows > 0): ?>
                    <div class="recommendations-section">
                        <h2 class="recommendations-title">You May Also Like</h2>
                        <div class="recommendations-container">
                            <?php while ($product = $recommendationResult->fetch_assoc()): ?>
                                <a href="viewproduct.php?id=<?= $product['product_id'] ?>" class="recommendation-link">
                                    <div class="recommendation-product">
                                        <img src="<?= file_exists($product['image_url']) ? htmlspecialchars($product['image_url']) : 'assets/images/default.png' ?>" 
                                             alt="<?= htmlspecialchars($product['name']) ?>" 
                                             class="recommendation-image">
                                        <div class="recommendation-details">
                                            <p class="recommendation-name"><?= htmlspecialchars($product['name']) ?></p>
                                            <p class="recommendation-price">₱<?= number_format($product['price'], 2) ?></p>
                                            <p class="recommendation-stock">Stock: <?= $product['stock'] ?> left</p>
                                        </div>
                                    </div>
                                </a>
                            <?php endwhile; ?>
                        </div>
                    </div>
                <?php endif;
            }
            ?>
        </div>
    </main>

    <script>
        function selectAllItems(selectAll) {
            const formData = new FormData();
            formData.append('action', 'toggle_selection');
            formData.append('select_all', selectAll ? '1' : '0');
            
            fetch('cart.php', {
                method: 'POST',
                body: formData
            })
            .then(() => {
                location.reload();
            });
        }

        function toggleItemSelection(cartKey) {
            const formData = new FormData();
            formData.append('action', 'toggle_selection');
            formData.append('cart_key', cartKey);
            
            fetch('cart.php', {
                method: 'POST',
                body: formData
            })
            .then(() => {
                location.reload();
            });
        }

        function updateVariationSize(cartKey, newVariety, newSize) {
            const formData = new FormData();
            formData.append('action', 'change_variation');
            formData.append('cart_key', cartKey);
            formData.append('new_variety', newVariety);
            formData.append('new_size', newSize);
            
            fetch('cart.php', {
                method: 'POST',
                body: formData
            })
            .then(() => {
                location.reload();
            });
        }

        // Initialize event listeners
        document.addEventListener('DOMContentLoaded', function() {
            // Individual item checkboxes
            document.querySelectorAll('.item-selector').forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    toggleItemSelection(this.dataset.cartKey);
                });
            });

            // Variation selectors
            document.querySelectorAll('.variation-selector').forEach(select => {
                select.addEventListener('change', function() {
                    const cartKey = this.dataset.cartKey;
                    const productId = this.dataset.productId;
                    const newVariety = this.value;
                    
                    // Get corresponding size selector
                    const sizeSelect = document.querySelector(`select.size-selector[data-cart-key="${cartKey}"]`);
                    
                    // Fetch new sizes for this variation
                    fetch('get_sizes.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                        },
                        body: `product_id=${productId}&variety=${newVariety}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        // Update size options
                        sizeSelect.innerHTML = '';
                        
                        data.sizes.forEach(sizeInfo => {
                            const option = document.createElement('option');
                            option.value = sizeInfo.size;
                            option.textContent = `${sizeInfo.size} (${sizeInfo.quantity} left)`;
                            option.setAttribute('data-stock', sizeInfo.quantity);
                            sizeSelect.appendChild(option);
                        });
                        
                        // Update the cart with new variation/size
                        if (data.sizes.length > 0) {
                            updateVariationSize(cartKey, newVariety, data.sizes[0].size);
                        }
                    });
                });
            });

            // Size selectors
            document.querySelectorAll('.size-selector').forEach(select => {
                select.addEventListener('change', function() {
                    const cartKey = this.dataset.cartKey;
                    const variationSelect = document.querySelector(`select.variation-selector[data-cart-key="${cartKey}"]`);
                    const newVariety = variationSelect ? variationSelect.value : 'none';
                    updateVariationSize(cartKey, newVariety, this.value);
                });
            });
        });
    </script>

    <script>
        // Mobile search toggle function
        function toggleMobileSearch() {
            const searchModal = document.getElementById('mobile-search-modal');
            if (searchModal) {
                searchModal.classList.add('show');
                document.body.style.overflow = 'hidden';
                setTimeout(() => {
                    const searchInput = document.getElementById('mobile-search-input');
                    const desktopSearchBox = document.querySelector('.search-box');
                    if (searchInput && desktopSearchBox) {
                        searchInput.value = desktopSearchBox.value;
                        searchInput.focus();
                    }
                }, 100);
            }
        }

        function closeMobileSearch() {
            const searchModal = document.getElementById('mobile-search-modal');
            if (searchModal) {
                searchModal.classList.remove('show');
                document.body.style.overflow = 'auto';
            }
        }

        function submitMobileSearch() {
            const searchInput = document.getElementById('mobile-search-input');
            const searchTerm = searchInput.value.trim();
            if (searchTerm !== '') {
                const desktopSearchBox = document.querySelector('.search-box');
                if (desktopSearchBox) {
                    desktopSearchBox.value = searchTerm;
                    desktopSearchBox.dispatchEvent(new Event('input', { bubbles: true }));
                }
                closeMobileSearch();
                window.location.href = `home.php?search=${encodeURIComponent(searchTerm)}`;
            }
        }

        function handleMobileSearchKeyPress(event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                submitMobileSearch();
            }
        }

        // Close mobile search when clicking outside
        document.addEventListener('DOMContentLoaded', function() {
            const searchModal = document.getElementById('mobile-search-modal');
            if (searchModal) {
                searchModal.addEventListener('click', function(event) {
                    if (event.target === searchModal) {
                        closeMobileSearch();
                    }
                });
            }
        });
    </script>
</body>
</html>