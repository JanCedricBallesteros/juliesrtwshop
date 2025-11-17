<?php
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $order_id = intval($_POST['order_id'] ?? 0);
    $gcash_name = trim($_POST['gcash_name'] ?? '');
    $gcash_number = trim($_POST['gcash_number'] ?? '');

    // Validate fields
    if (!$order_id || !$gcash_name || !$gcash_number || !isset($_FILES['proof_image'])) {
        $_SESSION['error'] = "Please fill in all fields and upload your payment screenshot.";
        header("Location: checkout.php");
        exit();
    }

    // Handle file upload
    $target_dir = "assets/payments/";
    if (!is_dir($target_dir)) {
        mkdir($target_dir, 0777, true);
    }
    $file_name = uniqid("gcash_", true) . "_" . basename($_FILES["proof_image"]["name"]);
    $target_file = $target_dir . $file_name;

    if (!move_uploaded_file($_FILES["proof_image"]["tmp_name"], $target_file)) {
        $_SESSION['error'] = "Failed to upload payment screenshot.";
        header("Location: checkout.php");
        exit();
    }

    // Insert payment info into database
    // Ensure payments.status can store Pending/Verified/Rejected
    try {
        $colRes = $conn->query("SHOW COLUMNS FROM payments LIKE 'status'");
        if ($colRes && $colRes->num_rows > 0) {
            $col = $colRes->fetch_assoc();
            $type = strtolower($col['Type'] ?? '');
            $desiredEnum = "ENUM('Pending','Verified','Rejected')";
            if (substr($type, 0, 5) === 'enum(') {
                $needsAlter = false;
                foreach (['Pending','Verified','Rejected'] as $v) {
                    if (strpos($type, "'" . strtolower($v) . "'") === false && strpos($type, "'" . $v . "'") === false) {
                        $needsAlter = true; break;
                    }
                }
                if ($needsAlter) {
                    $conn->query("ALTER TABLE payments MODIFY status $desiredEnum NOT NULL DEFAULT 'Pending'");
                }
            }
        }
        // Ensure orders.status can store Payment Submitted
        $colRes2 = $conn->query("SHOW COLUMNS FROM orders LIKE 'status'");
        if ($colRes2 && $colRes2->num_rows > 0) {
            $col2 = $colRes2->fetch_assoc();
            $type2 = strtolower($col2['Type'] ?? '');
            $desiredEnum2 = "ENUM('Order Placed','Payment Submitted','Payment Approved','Packing Order','Shipped','Delivered','Failed to Receive','Failed to Deliver','Cancelled')";
            if (substr($type2, 0, 5) === 'enum(') {
                if (strpos($type2, "'payment submitted'") === false && strpos($type2, "'Payment Submitted'") === false) {
                    $conn->query("ALTER TABLE orders MODIFY status $desiredEnum2 NOT NULL DEFAULT 'Order Placed'");
                }
            }
        }
    } catch (Throwable $e) { /* ignore */ }

    $stmt = $conn->prepare("INSERT INTO payments (order_id, gcash_name, gcash_number, proof_image, status) VALUES (?, ?, ?, ?, 'Pending')");
    $stmt->bind_param("isss", $order_id, $gcash_name, $gcash_number, $file_name);

    if ($stmt->execute()) {
        // Update order status to Payment Submitted
    $update_stmt = $conn->prepare("UPDATE orders SET status = 'Payment Submitted' WHERE order_id = ?");
        $update_stmt->bind_param("i", $order_id);
        $update_stmt->execute();
        $update_stmt->close();
        
        $_SESSION['message'] = "Payment submitted! Please wait for admin verification.";
        header("Location: cs_orders.php");
        exit();
    } else {
        $_SESSION['error'] = "Failed to submit payment. Please try again.";
        header("Location: checkout.php");
        exit();
    }
} else {
    header("Location: checkout.php");
    exit();
}
?>