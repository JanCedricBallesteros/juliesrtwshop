<?php
// cancel_refund.php
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: cs_orders.php');
    exit();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: auth/login.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$refund_id = isset($_POST['refund_id']) ? intval($_POST['refund_id']) : 0;

// Fetch refund and verify ownership
$stmt = $conn->prepare("SELECT id, order_id, user_id, status FROM refunds WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $refund_id);
$stmt->execute();
$res = $stmt->get_result();
if (!$res || $res->num_rows === 0) {
    $_SESSION['refund_error'] = 'Refund request not found.';
    header('Location: cs_orders.php');
    exit();
}
$r = $res->fetch_assoc();
if ((int)$r['user_id'] !== (int)$user_id) {
    $_SESSION['refund_error'] = 'You do not have permission to cancel this refund.';
    header('Location: cs_orders.php');
    exit();
}

if ($r['status'] !== 'pending') {
    $_SESSION['refund_error'] = 'Only pending refunds can be cancelled.';
    header('Location: order_details.php?order_id=' . intval($r['order_id']));
    exit();
}

// Mark as cancelled
$upd = $conn->prepare("UPDATE refunds SET status = 'cancelled', admin_note = CONCAT(IFNULL(admin_note,''), '\nCancelled by user'), processed_by = ?, processed_at = NOW() WHERE id = ?");
$upd->bind_param('ii', $user_id, $refund_id);
if ($upd->execute()) {
    $_SESSION['refund_success'] = 'Refund request cancelled.';
} else {
    $_SESSION['refund_error'] = 'Failed to cancel refund request.';
}

header('Location: order_details.php?order_id=' . intval($r['order_id']));
exit();
