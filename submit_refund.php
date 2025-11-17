<?php
// submit_refund.php
// Receives refund requests from `order_details.php` or `refund_request.php`.
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	header('Location: order_details.php');
	exit();
}

if (!isset($_SESSION['user_id'])) {
	header('Location: auth/login.php');
	exit();
}

$user_id = $_SESSION['user_id'];
$order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
$amount = isset($_POST['amount']) ? floatval($_POST['amount']) : 0.0;
$reason = isset($_POST['reason']) ? trim($_POST['reason']) : '';

$stmt = $conn->prepare("SELECT order_id, user_id, total_price, COALESCE(shipping_fee,0) AS shipping_fee FROM orders WHERE order_id = ? AND user_id = ? LIMIT 1");
$stmt->bind_param("ii", $order_id, $user_id);
$stmt->execute();
$res = $stmt->get_result();
if (!$res || $res->num_rows === 0) {
	$_SESSION['refund_error'] = 'Order not found or you do not have permission.';
	header("Location: order_details.php?order_id={$order_id}");
	exit();
}
$order = $res->fetch_assoc();

// Basic validation — include shipping fee in maximum allowable amount
$maxAmount = floatval($order['total_price']);
if ($amount <= 0) {
	$_SESSION['refund_error'] = 'Please enter a valid amount.';
	header("Location: order_details.php?order_id={$order_id}");
	exit();
}

if ($amount > $maxAmount) {
	$_SESSION['refund_error'] = 'Requested amount exceeds the order total (₱' . number_format($maxAmount,2) . ').';
	header("Location: order_details.php?order_id={$order_id}");
	exit();
}

$proof_path = null;
if (isset($_FILES['proof']) && is_uploaded_file($_FILES['proof']['tmp_name'])) {
	$file = $_FILES['proof'];
	if ($file['error'] === UPLOAD_ERR_OK) {
		if ($file['size'] > 5 * 1024 * 1024) {
			$_SESSION['refund_error'] = 'Proof file is too large (max 5MB).';
			header("Location: order_details.php?order_id={$order_id}");
			exit();
		}
		$allowed = ['image/jpeg','image/png','image/gif','application/pdf'];
		$finfo = finfo_open(FILEINFO_MIME_TYPE);
		$mime = finfo_file($finfo, $file['tmp_name']);
		finfo_close($finfo);
		if (!in_array($mime, $allowed, true)) {
			$_SESSION['refund_error'] = 'Invalid proof file type.';
			header("Location: order_details.php?order_id={$order_id}");
			exit();
		}

		$uploadDir = __DIR__ . '/uploads/refunds/';
		if (!is_dir($uploadDir)) {
			@mkdir($uploadDir, 0755, true);
		}
		$ext = pathinfo($file['name'], PATHINFO_EXTENSION);
		$filename = 'refund_' . $order_id . '_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
		$target = $uploadDir . $filename;
		if (!move_uploaded_file($file['tmp_name'], $target)) {
			$_SESSION['refund_error'] = 'Failed to save proof file.';
			header("Location: order_details.php?order_id={$order_id}");
			exit();
		}
		$proof_path = 'uploads/refunds/' . $filename;
	}
}

// Insert refund request (amount bound as double)
$ins = $conn->prepare("INSERT INTO refunds (order_id, user_id, amount, reason, proof_path, status, created_at) VALUES (?, ?, ?, ?, ?, 'pending', NOW())");
$ins->bind_param('iidss', $order_id, $user_id, $amount, $reason, $proof_path);
if ($ins->execute()) {
	// Auto-sync order status to Requesting Refund
	try {
		// Ensure orders.status enum includes refund states (safe no-op if already OK)
		$colRes = $conn->query("SHOW COLUMNS FROM orders LIKE 'status'");
		if ($colRes && $colRes->num_rows > 0) {
			$col = $colRes->fetch_assoc();
			$type = strtolower($col['Type'] ?? '');
			$desiredEnum = "ENUM('Order Placed','Payment Submitted','Payment Approved','Packing Order','Shipped','Delivered','Requesting Refund','Request Refund Accepted','Refunded','Failed to Receive','Failed to Deliver','Cancelled')";
			if (substr($type, 0, 5) === 'enum(') {
				$needsAlter = false;
				foreach (['Order Placed','Payment Submitted','Payment Approved','Packing Order','Shipped','Delivered','Requesting Refund','Request Refund Accepted','Refunded','Failed to Receive','Failed to Deliver','Cancelled'] as $v) {
					if (strpos($type, "'" . strtolower($v) . "'") === false && strpos($type, "'" . $v . "'") === false) { $needsAlter = true; break; }
				}
				if ($needsAlter) {
					$conn->query("ALTER TABLE orders MODIFY status $desiredEnum NOT NULL DEFAULT 'Order Placed'");
				}
			}
		}

		// Fetch current status for logging
		$cur = $conn->prepare("SELECT status FROM orders WHERE order_id = ?");
		$cur->bind_param('i', $order_id);
		$cur->execute();
		$cur->bind_result($old_status);
		$cur->fetch();
		$cur->close();

		$new_status = 'Requesting Refund';
		$upd = $conn->prepare("UPDATE orders SET status = ? WHERE order_id = ?");
		$upd->bind_param('si', $new_status, $order_id);
		$upd->execute();
		$upd->close();

		// Log status change for notifications
		if (!empty($old_status) && $old_status !== $new_status) {
			$log = $conn->prepare("INSERT INTO order_status_changes (order_id, user_id, old_status, new_status) VALUES (?, ?, ?, ?)");
			$log->bind_param('iiss', $order_id, $user_id, $old_status, $new_status);
			$log->execute();
			$log->close();
		}
	} catch (Throwable $e) {
		// Fail-soft: keep refund submitted even if status update fails
	}

	$_SESSION['refund_success'] = 'Refund request submitted. The admin will review and respond shortly.';
} else {
	$_SESSION['refund_error'] = 'Failed to submit refund request.';
}

header("Location: order_details.php?order_id={$order_id}");
exit();

?>

