<?php
session_start();
include "includes/db_connect.php";
// guard_customer will redirect admin/supplier to their dashboards
include "includes/guard_customer.php";

if (!isset($_SESSION['user_id'])) {
	header('Location: auth/login.php');
	exit();
}

$user_id = $_SESSION['user_id'];
$order_id = isset($_GET['order_id']) && is_numeric($_GET['order_id']) ? intval($_GET['order_id']) : null;

$order = null;
if ($order_id) {
	$stmt = $conn->prepare("SELECT order_id, total_price, shipping_fee, status FROM orders WHERE order_id = ? AND user_id = ? LIMIT 1");
	$stmt->bind_param('ii', $order_id, $user_id);
	$stmt->execute();
	$order = $stmt->get_result()->fetch_assoc();
}

?>
<!doctype html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width,initial-scale=1">
	<title>Request Refund</title>
	<link rel="stylesheet" href="assets/css/styles.css?v=1">
	<style>
		.refund-form { max-width:680px; margin:28px auto; padding:18px; border:1px solid #eee; border-radius:8px; background:#fff }
		.refund-form label { display:block; margin-bottom:6px }
		.refund-form input, .refund-form textarea { width:100%; padding:8px; margin-bottom:12px }
		.info { margin-bottom:12px; color:#444 }
	</style>
</head>
<body>
	<?php include 'includes/navbar.php'; ?>
	<main>
		<div class="refund-form">
			<h2>Request a Refund</h2>

			<?php if (!empty($_SESSION['refund_success'])): ?>
				<div class="success-message"><?= htmlspecialchars($_SESSION['refund_success']); unset($_SESSION['refund_success']); ?></div>
			<?php endif; ?>
			<?php if (!empty($_SESSION['refund_error'])): ?>
				<div class="error-message"><?= htmlspecialchars($_SESSION['refund_error']); unset($_SESSION['refund_error']); ?></div>
			<?php endif; ?>

			<?php if ($order_id && !$order): ?>
				<div class="error-message">Order not found or you don't have permission to request a refund for that order.</div>
				<p><a href="cs_orders.php">Back to orders</a></p>
			<?php else: ?>

				<?php if ($order): ?>
					<p class="info">You are requesting a refund for Order #<?= htmlspecialchars($order['order_id']) ?> — total ₱<?= number_format($order['total_price'],2) ?> (status: <?= htmlspecialchars($order['status']) ?>)</p>
				<?php endif; ?>

				<form action="submit_refund.php" method="POST" enctype="multipart/form-data">
					<!-- Order ID fixed to the current order -->
					<input type="hidden" name="order_id" value="<?= htmlspecialchars($order_id) ?>">

					<?php $default_amount = $order ? floatval($order['total_price']) : 0; ?>
					<!-- Amount fixed to total (including shipping if available) -->
					<input type="hidden" name="amount" value="<?= number_format($default_amount,2,'.','') ?>">

					<label for="reason">Reason</label>
					<textarea name="reason" id="reason" rows="4" required></textarea>

					<label for="proof">Proof (image/pdf, max 5MB)</label>
					<input type="file" name="proof" id="proof" accept="image/*,application/pdf">

					<div style="display:flex; gap:8px; align-items:center;">
						<button type="submit" class="login-btn">Submit Refund Request</button>
						<a href="order_details.php?order_id=<?= htmlspecialchars($order_id) ?>" class="btn" style="padding:8px 12px; text-decoration:none;">Back to Order</a>
					</div>
				</form>
			<?php endif; ?>
		</div>
	</main>
</body>
</html>

