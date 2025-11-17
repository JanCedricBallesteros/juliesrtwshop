<?php
session_start();
include "includes/db_connect.php";
include_once "includes/batch_stock_util.php"; // batch restore helpers

if (!isset($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: cs_orders.php");
    exit();
}

$order_id = intval($_POST['order_id']);
$user_id = $_SESSION['user_id'];

// Check order ownership, status, and payment
$stmt = $conn->prepare("SELECT status FROM orders WHERE order_id = ? AND user_id = ?");
$stmt->bind_param("ii", $order_id, $user_id);
$stmt->execute();
$stmt->bind_result($status);
if (!$stmt->fetch()) {
    $stmt->close();
    $_SESSION['error'] = "Order not found.";
    header("Location: cs_orders.php");
    exit();
}
$stmt->close();

// Check for payment
$pay_stmt = $conn->prepare("SELECT COUNT(*) FROM payments WHERE order_id = ?");
$pay_stmt->bind_param("i", $order_id);
$pay_stmt->execute();
$pay_stmt->bind_result($payment_count);
$pay_stmt->fetch();
$pay_stmt->close();

if ($status !== 'Order Placed' || $payment_count > 0) {
    $_SESSION['error'] = "You can only delete orders that are 'Order Placed' with no payment.";
    header("Location: cs_orders.php");
    exit();
}

// Restore stock for each item (variety/size-aware)
$item_stmt = $conn->prepare("SELECT order_item_id, product_id, quantity, variety_id, size FROM order_items WHERE order_id = ?");
$item_stmt->bind_param("i", $order_id);
$item_stmt->execute();
$item_result = $item_stmt->get_result();
while ($item = $item_result->fetch_assoc()) {
    $order_item_id = (int)$item['order_item_id'];
    $product_id = (int)$item['product_id'];
    $quantity = (int)$item['quantity'];
    $variety_id = isset($item['variety_id']) ? (int)$item['variety_id'] : null;
    $size = isset($item['size']) ? $item['size'] : null;

    if (!empty($variety_id) && !empty($size)) {
        $stmt_var = $conn->prepare("UPDATE product_variety_sizes SET quantity = quantity + ? WHERE variety_id = ? AND size = ?");
        $stmt_var->bind_param("iis", $quantity, $variety_id, $size);
        $stmt_var->execute();
        $stmt_var->close();
    } elseif (!empty($size)) {
        $stmt_size = $conn->prepare("UPDATE product_sizes SET quantity = quantity + ? WHERE product_id = ? AND size = ?");
        $stmt_size->bind_param("iis", $quantity, $product_id, $size);
        $stmt_size->execute();
        $stmt_size->close();
    }

    // Restore to the exact batches used by this order item
    $allocs = $conn->prepare("SELECT batch_id, quantity FROM order_item_batches WHERE order_item_id = ?");
    $allocs->bind_param("i", $order_item_id);
    $allocs->execute();
    $alloc_res = $allocs->get_result();
    while ($a = $alloc_res->fetch_assoc()) {
        $bId = intval($a['batch_id']);
        $qAlloc = intval($a['quantity']);
        // Add back to batch; if batch was used_up, re-activate
        $conn->query("UPDATE product_batches SET quantity = quantity + {$qAlloc}, status = CASE WHEN status='used_up' THEN 'active' ELSE status END WHERE batch_id = {$bId}");
    }
    $allocs->close();
    // Recalculate active stock from active batches only
    recalcActiveStock($conn, $product_id);
}
$item_stmt->close();

// Delete order items
$conn->query("DELETE FROM order_items WHERE order_id = $order_id");
// Delete batch allocations for those order items
$conn->query("DELETE oib FROM order_item_batches oib JOIN (SELECT order_item_id FROM order_items WHERE order_id = $order_id) t ON oib.order_item_id = t.order_item_id");
// Delete order
$conn->query("DELETE FROM orders WHERE order_id = $order_id");

$_SESSION['message'] = "Order deleted successfully.";
header("Location: cs_orders.php");
exit();
?>