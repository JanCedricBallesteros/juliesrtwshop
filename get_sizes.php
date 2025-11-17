<?php
session_start();
include "includes/db_connect.php";

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['product_id'])) {
    $product_id = $_POST['product_id'];
    $variety = $_POST['variety'] ?? '';
    
    $sizes = [];
    
    if ($variety && $variety !== 'none') {
        // Get sizes for specific variety
        $query = "
            SELECT pvs.size, pvs.quantity 
            FROM product_variety_sizes pvs 
            JOIN product_varieties pv ON pvs.variety_id = pv.variety_id 
            WHERE pv.product_id = ? AND pv.variety_name = ?
            ORDER BY pvs.size
        ";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("is", $product_id, $variety);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $sizes[] = [
                'size' => $row['size'],
                'quantity' => (int)$row['quantity']
            ];
        }
        $stmt->close();
    } else {
        // Get legacy sizes
        $query = "SELECT size, quantity FROM product_sizes WHERE product_id = ? ORDER BY size";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $product_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $sizes[] = [
                'size' => $row['size'],
                'quantity' => (int)$row['quantity']
            ];
        }
        $stmt->close();
    }
    
    echo json_encode(['sizes' => $sizes]);
} else {
    echo json_encode(['error' => 'Invalid request']);
}
?>