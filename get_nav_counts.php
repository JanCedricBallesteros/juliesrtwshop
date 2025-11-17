<?php
session_start();
header('Content-Type: application/json');

// Safe default response
$response = [
    'success' => true,
    'cartCount' => 0,
    'ordersCount' => 0,
];

// Cart count from session
if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
    $response['cartCount'] = count($_SESSION['cart']);
}

// Orders notification count for logged-in users: unseen status changes
if (isset($_SESSION['user_id'])) {
    require_once __DIR__ . '/includes/db_connect.php';

    $sql = "SELECT COUNT(*) AS cnt FROM order_status_changes WHERE user_id = ? AND seen = 0";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('i', $_SESSION['user_id']);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            if ($res) {
                $row = $res->fetch_assoc();
                $response['ordersCount'] = (int)($row['cnt'] ?? 0);
            }
        }
        $stmt->close();
    }
}

echo json_encode($response);
exit;
?>
