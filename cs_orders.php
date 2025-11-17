<?php
session_start();
include "includes/db_connect.php";

// Simple mobile detection
$isMobile = false;
if (isset($_SERVER['HTTP_USER_AGENT'])) {
    $userAgent = $_SERVER['HTTP_USER_AGENT'];
    $isMobile = preg_match('/(Mobile|Android|iPhone|iPad|iPod|BlackBerry|Windows Phone)/i', $userAgent);
}

// Check if the user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit();
}

$isLoggedIn = isset($_SESSION['user_id']);
$username = $isLoggedIn ? $_SESSION['username'] : null;

$userId = $_SESSION['user_id'];

// Mark all order status changes as seen when visiting orders page
try {
    $updSeen = $conn->prepare("UPDATE order_status_changes SET seen = 1 WHERE user_id = ? AND seen = 0");
    $updSeen->bind_param("i", $userId);
    $updSeen->execute();
    $updSeen->close();
} catch (Throwable $e) { /* ignore */ }

// Get filter and sort parameters
$statusFilter = $_GET['status'] ?? 'all';
$sortBy = $_GET['sort'] ?? 'newest';
$searchScope = 'orders';
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';

// Build the WHERE clause
$whereClause = "user_id = ?";
$params = [$userId];
$types = "i";

if ($statusFilter !== 'all') {
    $whereClause .= " AND status = ?";
    $params[] = $statusFilter;
    $types .= "s";
}

// Apply search term filter (search by order ID, status, tracking number)
if ($searchTerm !== '') {
    if (ctype_digit($searchTerm)) {
        // Numeric search: exact order ID match
        $whereClause .= " AND order_id = ?";
        $params[] = intval($searchTerm);
        $types .= "i";
    } else {
        // Text search across status and tracking number
        $like = "%" . $searchTerm . "%";
        $whereClause .= " AND (status LIKE ? OR tracking_number LIKE ?)";
        $params[] = $like;
        $params[] = $like;
        $types .= "ss";
    }
}

// Build the ORDER BY clause
$orderClause = match($sortBy) {
    'oldest' => 'created_at ASC',
    'price_high' => 'total_price DESC',
    'price_low' => 'total_price ASC',
    default => 'created_at DESC' // newest
};

// Fetch orders for the logged-in user
$query = "SELECT * FROM orders WHERE $whereClause ORDER BY $orderClause";
$stmt = $conn->prepare($query);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your Orders - Julie's RTW Shop</title>
    <link rel="stylesheet" href="assets/css/styles.css?v=25">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="assets/js/home.js?v=7" defer></script>
    <style>
        .toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            min-width: 300px;
            max-width: 500px;
            background: white;
            padding: 16px 20px;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            display: flex;
            align-items: center;
            gap: 12px;
            z-index: 10000;
            animation: slideIn 0.3s ease-out;
        }
        
        .toast.success {
            border-left: 4px solid #28a745;
        }
        
        .toast.error {
            border-left: 4px solid #dc3545;
        }
        
        .toast-icon {
            font-size: 24px;
            flex-shrink: 0;
        }
        
        .toast.success .toast-icon {
            color: #28a745;
        }
        
        .toast.error .toast-icon {
            color: #dc3545;
        }
        
        .toast-content {
            flex: 1;
        }
        
        .toast-title {
            font-weight: 600;
            margin-bottom: 4px;
            color: #333;
        }
        
        .toast-message {
            font-size: 14px;
            color: #666;
        }
        
        @keyframes slideIn {
            from {
                transform: translateX(400px);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }
        
        @keyframes slideOut {
            from {
                transform: translateX(0);
                opacity: 1;
            }
            to {
                transform: translateX(400px);
                opacity: 0;
            }
        }
        
        .toast.hiding {
            animation: slideOut 0.3s ease-in forwards;
        }
    </style>
    </head>
<body>
    <?php include 'includes/loading_screen.php'; ?>
    <?php include 'includes/navbar.php'; ?>

    <main>
        <div class="orders-container">
            <div class="orders-header">
                <h1>Your Orders</h1>
                <p class="orders-subtitle">Track and manage your order history</p>
            </div>

            <!-- Filter and Sort Controls -->
            <div class="orders-controls">
                <form method="GET" class="filter-form">
                    <div class="filter-group">
                        <label for="status">Filter by Status:</label>
                        <select name="status" id="status" onchange="this.form.submit()">
                            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Orders</option>
                            <option value="Order Placed" <?= $statusFilter === 'Order Placed' ? 'selected' : '' ?>>Order Placed</option>
                            <option value="Payment Submitted" <?= $statusFilter === 'Payment Submitted' ? 'selected' : '' ?>>Payment Submitted</option>
                            <option value="Payment Approved" <?= $statusFilter === 'Payment Approved' ? 'selected' : '' ?>>Payment Approved</option>
                            <option value="Packing Order" <?= $statusFilter === 'Packing Order' ? 'selected' : '' ?>>Packing Order</option>
                            <option value="Shipped" <?= $statusFilter === 'Shipped' ? 'selected' : '' ?>>Shipped</option>
                            <option value="Delivered" <?= $statusFilter === 'Delivered' ? 'selected' : '' ?>>Delivered</option>
                            <option value="Failed to Receive" <?= $statusFilter === 'Failed to Receive' ? 'selected' : '' ?>>Failed to Receive</option>
                            <option value="Failed to Deliver" <?= $statusFilter === 'Failed to Deliver' ? 'selected' : '' ?>>Failed to Deliver</option>
                            <option value="Cancelled" <?= $statusFilter === 'Cancelled' ? 'selected' : '' ?>>Cancelled</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label for="sort">Sort by:</label>
                        <select name="sort" id="sort" onchange="this.form.submit()">
                            <option value="newest" <?= $sortBy === 'newest' ? 'selected' : '' ?>>Newest First</option>
                            <option value="oldest" <?= $sortBy === 'oldest' ? 'selected' : '' ?>>Oldest First</option>
                            <option value="price_high" <?= $sortBy === 'price_high' ? 'selected' : '' ?>>Highest Price</option>
                            <option value="price_low" <?= $sortBy === 'price_low' ? 'selected' : '' ?>>Lowest Price</option>
                        </select>
                    </div>
                </form>
            </div>

            <?php if ($result->num_rows > 0): ?>
                <div class="orders-summary">
                    <p class="orders-count">
                        Showing <?= $result->num_rows ?> order<?= $result->num_rows !== 1 ? 's' : '' ?>
                        <?php if ($statusFilter !== 'all'): ?>
                            with status: <strong><?= htmlspecialchars($statusFilter) ?></strong>
                        <?php endif; ?>
                        <?php if ($searchTerm !== ''): ?>
                            matching search: <strong><?= htmlspecialchars($searchTerm) ?></strong>
                        <?php endif; ?>
                    </p>
                </div>
                
                <div class="orders-grid">
                    <?php while ($order = $result->fetch_assoc()): ?>
                        <div class="order-card">
                            <div class="order-card-header">
                                <div class="order-id">
                                    <span class="order-label">Order</span>
                                    <span class="order-number">#<?= htmlspecialchars($order['order_id']) ?></span>
                                </div>
                                <div class="order-status status-<?= strtolower(str_replace(' ', '-', $order['status'])) ?>">
                                    <?= htmlspecialchars($order['status']) ?>
                                </div>
                            </div>

                            <div class="order-card-body">
                                <div class="order-info-grid">
                                    <div class="order-info-item">
                                        <span class="info-label">Total Amount</span>
                                        <span class="info-value price">₱<?= number_format($order['total_price'], 2) ?></span>
                                    </div>
                                    <div class="order-info-item">
                                        <span class="info-label">Order Date</span>
                                        <span class="info-value date"><?= date('M d, Y', strtotime($order['created_at'])) ?></span>
                                    </div>
                                    <?php if (!empty($order['tracking_number'])): ?>
                                        <div class="order-info-item full-width">
                                            <span class="info-label">Tracking Number</span>
                                            <span class="info-value tracking"><?= htmlspecialchars($order['tracking_number']) ?></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="order-card-footer">
                                <div class="order-actions">
                                    <a href="order_details.php?order_id=<?= $order['order_id'] ?>" class="btn btn-primary">
                                        <i class="icon-eye"></i>
                                        View Details
                                    </a>
                                    
                                    <?php
                                    // Check if payment exists for this order
                                    $pay_stmt = $conn->prepare("SELECT COUNT(*) FROM payments WHERE order_id = ?");
                                    $pay_stmt->bind_param("i", $order['order_id']);
                                    $pay_stmt->execute();
                                    $pay_stmt->bind_result($payment_count);
                                    $pay_stmt->fetch();
                                    $pay_stmt->close();
                                    ?>
                                    
                                    <?php if ($order['status'] === 'Order Placed' && $payment_count == 0): ?>
                                        <form method="POST" action="delete_order.php" class="delete-form" data-order-id="<?= $order['order_id'] ?>">
                                            <input type="hidden" name="order_id" value="<?= $order['order_id'] ?>">
                                            <button type="button" class="btn btn-danger cancel-order-btn" data-order-id="<?= $order['order_id'] ?>">
                                                <i class="icon-trash"></i>
                                                Cancel Order
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div class="empty-orders">
                    <div class="empty-icon">
                        <img src="assets/icons/orders.png" alt="No orders" class="empty-orders-icon">
                    </div>
                    <h3>No Orders Yet</h3>
                    <p>You haven't placed any orders yet. Start shopping to see your orders here!</p>
                    <a href="home.php" class="btn btn-primary">
                        <i class="icon-shopping"></i>
                        Start Shopping
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </main>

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

        // Toast notification function
        function showToast(message, type = 'success') {
            const toast = document.createElement('div');
            toast.className = `toast ${type}`;
            
            const icon = type === 'success' ? '✓' : '✕';
            const title = type === 'success' ? 'Success!' : 'Error!';
            
            toast.innerHTML = `
                <div class="toast-icon">${icon}</div>
                <div class="toast-content">
                    <div class="toast-title">${title}</div>
                    <div class="toast-message">${message}</div>
                </div>
            `;
            
            document.body.appendChild(toast);
            
            // Auto remove after 5 seconds
            setTimeout(() => {
                toast.classList.add('hiding');
                setTimeout(() => {
                    document.body.removeChild(toast);
                }, 300);
            }, 5000);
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

            // Show toast notifications from session
            <?php if (isset($_SESSION['message'])): ?>
                showToast('<?= addslashes($_SESSION['message']) ?>', 'success');
                <?php unset($_SESSION['message']); ?>
            <?php endif; ?>
            
            <?php if (isset($_SESSION['error'])): ?>
                showToast('<?= addslashes($_SESSION['error']) ?>', 'error');
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            // SweetAlert for cancel order buttons
            const cancelButtons = document.querySelectorAll('.cancel-order-btn');
            cancelButtons.forEach(button => {
                button.addEventListener('click', function(e) {
                    e.preventDefault();
                    const orderId = this.getAttribute('data-order-id');
                    const form = this.closest('form');
                    
                    Swal.fire({
                        title: 'Cancel Order?',
                        text: "Are you sure you want to cancel this order? This action cannot be undone.",
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#dc3545',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'Yes, cancel it!',
                        cancelButtonText: 'No, keep it',
                        reverseButtons: true,
                        focusCancel: true
                    }).then((result) => {
                        if (result.isConfirmed) {
                            // Show loading state
                            Swal.fire({
                                title: 'Cancelling Order...',
                                text: 'Please wait',
                                allowOutsideClick: false,
                                allowEscapeKey: false,
                                showConfirmButton: false,
                                didOpen: () => {
                                    Swal.showLoading();
                                }
                            });
                            // Submit the form
                            form.submit();
                        }
                    });
                });
            });
        });
    </script>
</body>
</html>