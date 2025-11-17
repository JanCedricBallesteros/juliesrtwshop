<?php
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit();
}

$order_id = isset($_GET['order_id']) ? intval($_GET['order_id']) : 0;
$user_id = $_SESSION['user_id'];

// Fetch order and check ownership
$stmt = $conn->prepare("SELECT * FROM orders WHERE order_id = ? AND user_id = ?");
$stmt->bind_param("ii", $order_id, $user_id);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();

if (!$order) {
    die("Order not found.");
}

// Mark notifications for this order as seen
if ($order) {
    try {
        $upd = $conn->prepare("UPDATE order_status_changes SET seen = 1 WHERE order_id = ? AND user_id = ? AND seen = 0");
        $upd->bind_param("ii", $order_id, $_SESSION['user_id']);
        $upd->execute();
        $upd->close();
    } catch (Throwable $e) { /* ignore */ }
}

// Fetch order items
$item_stmt = $conn->prepare("SELECT p.name, p.price, oi.quantity, oi.subtotal FROM order_items oi JOIN products p ON oi.product_id = p.product_id WHERE oi.order_id = ?");
$item_stmt->bind_param("i", $order_id);
$item_stmt->execute();
$items = $item_stmt->get_result();

// Fetch payment info
$pay_stmt = $conn->prepare("SELECT * FROM payments WHERE order_id = ? ORDER BY submitted_at DESC LIMIT 1");
$pay_stmt->bind_param("i", $order_id);
$pay_stmt->execute();
$payment = $pay_stmt->get_result()->fetch_assoc();

// Handle mark as delivered
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_delivered']) && $order['status'] === 'Shipped') {
    $upd = $conn->prepare("UPDATE orders SET status='Delivered' WHERE order_id=? AND user_id=?");
    $upd->bind_param("ii", $order_id, $user_id);
    $upd->execute();
    header("Location: order_details.php?order_id=$order_id");
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
                <?php
                    // Include shipping fee if available
                    $default_amount = isset($order['shipping_fee']) ? floatval($order['total_price']) + floatval($order['shipping_fee']) : floatval($order['total_price']);
                ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Details - Julie's RTW Shop</title>
    <link rel="stylesheet" href="assets/css/styles.css?v=26">
    <link rel="stylesheet" href="assets/css/order_details.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
</head>
<body>
    <?php include 'includes/loading_screen.php'; ?>
    <header>
        <h1>Order Details</h1>
        <a href="cs_orders.php" class="back-button">← Back to Orders</a>
    </header>
    <main>
        <div class="order-details-container">
            <h2>Order No.<?= htmlspecialchars($order['order_id']) ?></h2>
            
            <div class="order-info-section">
                <p>
                    <strong>Status:</strong>
                    <span class="status status-<?= strtolower(str_replace(' ', '-', $order['status'])) ?>">
                        <?= htmlspecialchars($order['status']) ?>
                    </span>
                </p>
                <p>
                    <strong>Total Price:</strong>
                    <span>₱<?= number_format($order['total_price'], 2) ?></span>
                </p>
                <?php if (isset($order['shipping_fee']) && $order['shipping_fee'] !== null && $order['shipping_fee'] !== ''): ?>
                    <p>
                        <strong>Shipping Fee:</strong>
                        <span>₱<?= number_format((float)$order['shipping_fee'], 2) ?></span>
                    </p>
                <?php endif; ?>
                <p>
                    <strong>Order Date:</strong>
                    <span><?= date('M d, Y', strtotime($order['created_at'])) ?></span>
                </p>
                <?php if (!empty($order['tracking_number'])): ?>
                    <p>
                        <strong>Tracking Number:</strong>
                        <a href="#" id="tracking-link" class="tracking-number" data-tracking="<?= htmlspecialchars($order['tracking_number']) ?>" title="Click to copy and track">
                            <?= htmlspecialchars($order['tracking_number']) ?>
                        </a>
                    </p>
                <?php endif; ?>
            </div>

            <h3>Order Items</h3>
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Unit Price</th>
                        <th>Qty</th>
                        <th>Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($item = $items->fetch_assoc()): ?>
                        <tr>
                            <td><?= htmlspecialchars($item['name']) ?></td>
                            <td>₱<?= number_format($item['price'], 2) ?></td>
                            <td><?= $item['quantity'] ?></td>
                            <td>₱<?= number_format($item['subtotal'], 2) ?></td>
                        </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>

            <h3>Payment Information</h3>
            <?php if ($payment): ?>
                <div class="payment-info-card">
                    <p><strong>GCash Name:</strong> <?= htmlspecialchars($payment['gcash_name']) ?></p>
                    <p><strong>GCash Number:</strong> <?= htmlspecialchars($payment['gcash_number']) ?></p>
                    <p>
                        <strong>Status:</strong> 
                        <span class="status status-<?= strtolower(str_replace(' ', '-', $payment['status'])) ?>">
                            <?= htmlspecialchars($payment['status']) ?>
                        </span>
                    </p>
                    <p><strong>Submitted At:</strong> <?= date('M d, Y g:i A', strtotime($payment['submitted_at'])) ?></p>
                    <p><strong>Proof of Payment:</strong></p>
                    <a href="assets/payments/<?= htmlspecialchars($payment['proof_image']) ?>" target="_blank">
                        <img src="assets/payments/<?= htmlspecialchars($payment['proof_image']) ?>" class="payment-proof-img" alt="GCash Proof">
                    </a>
                </div>
            <?php else: ?>
                <p class="no-payment-message">No payment has been submitted for this order yet.</p>
            <?php endif; ?>

            <h3>Refund Requests</h3>
            <?php
                // Fetch refund requests for this order
                $refunds = [];
                $refund_stmt = $conn->prepare("SELECT * FROM refunds WHERE order_id = ? ORDER BY created_at DESC");
                $refund_stmt->bind_param("i", $order_id);
                $refund_stmt->execute();
                $refund_res = $refund_stmt->get_result();
            ?>
            <?php if ($refund_res && $refund_res->num_rows > 0): ?>
                <div class="refund-requests">
                    <?php while ($r = $refund_res->fetch_assoc()): ?>
                        <div class="refund-item">
                            <p><strong>Request #<?= htmlspecialchars($r['id']) ?></strong> — <em><?= htmlspecialchars($r['status']) ?></em></p>
                            <p><strong>Amount:</strong> ₱<?= number_format($r['amount'], 2) ?></p>
                            <p><strong>Requested At:</strong> <?= date('M d, Y g:i A', strtotime($r['created_at'])) ?></p>
                            <?php if (!empty($r['reason'])): ?><p><strong>Reason:</strong> <?= nl2br(htmlspecialchars($r['reason'])) ?></p><?php endif; ?>
                            <?php if (!empty($r['proof_path'])): ?>
                                <p><a href="<?= htmlspecialchars($r['proof_path']) ?>" target="_blank">View proof</a></p>
                            <?php endif; ?>
                            <?php if (!empty($r['admin_note'])): ?><p><strong>Admin note:</strong> <?= nl2br(htmlspecialchars($r['admin_note'])) ?></p><?php endif; ?>
                            <?php if ($r['status'] === 'pending'): ?>
                                <form method="POST" action="cancel_refund.php" onsubmit="return confirm('Cancel this refund request?');" style="display:inline-block; margin-top:8px;">
                                    <input type="hidden" name="refund_id" value="<?= htmlspecialchars($r['id']) ?>">
                                    <button type="submit" class="btn btn-warning">Cancel Refund</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <hr>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <p>No refund requests for this order.</p>
            <?php endif; ?>

            <div class="request-refund">
                <p><a href="refund_request.php?order_id=<?= htmlspecialchars($order_id) ?>" class="btn">Open refund page</a></p>
            </div>

            <?php if ($order['status'] === 'Shipped'): ?>
                <form method="POST">
                    <button type="submit" name="mark_delivered" class="btn btn-success">
                        ✓ Mark as Delivered
                    </button>
                </form>
            <?php elseif ($order['status'] === 'Delivered'): ?>
                <div class="success-message">
                    Thank you for confirming delivery!
                </div>
            <?php endif; ?>
        </div>
    </main>
    <script>
    // Copy tracking number to clipboard and redirect to J&T tracking page
    document.addEventListener('DOMContentLoaded', function(){
        const link = document.getElementById('tracking-link');
        if (!link) return;
        link.addEventListener('click', function(e){
            e.preventDefault();
            const tn = this.dataset.tracking || this.textContent.trim();
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(tn).finally(function(){
                        window.open('https://www.jtexpress.ph/track-and-trace', '_blank');
                    });
                } else {
                    // Fallback for older browsers
                    const temp = document.createElement('textarea');
                    temp.value = tn; document.body.appendChild(temp); temp.select();
                    try { document.execCommand('copy'); } catch(_) {}
                    document.body.removeChild(temp);
                    window.open('https://www.jtexpress.ph/track-and-trace', '_blank');
                }
            } catch (err) {
                // On any error, still open tracker
                window.open('https://www.jtexpress.ph/track-and-trace', '_blank');
            }
        });
    });
    </script>
</body>
</html>