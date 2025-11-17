<?php
session_start();
include "includes/db_connect.php";

// Set JSON header
header('Content-Type: application/json');

// Check if it's an AJAX request
if (!isset($_GET['search']) || $_SERVER['HTTP_X_REQUESTED_WITH'] !== 'XMLHttpRequest') {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request']);
    exit;
}

$searchTerm = trim($_GET['search']);
$categoryId = isset($_GET['category']) && is_numeric($_GET['category']) ? $_GET['category'] : null;
$sortOption = $_GET['sort'] ?? 'price_high_low';

// Build search filter
$searchFilter = "";
if (!empty($searchTerm)) {
    $searchFilter = "AND name LIKE '%" . $conn->real_escape_string($searchTerm) . "%'";
}

// Handle category filter
$categoryFilter = "";
if ($categoryId) {
    // Fetch all child category IDs for the selected parent category
    $childCategoryIds = [$categoryId];
    $childQuery = "SELECT category_id FROM categories WHERE parent_id = ?";
    $stmt = $conn->prepare($childQuery);
    $stmt->bind_param("i", $categoryId);
    $stmt->execute();
    $childResult = $stmt->get_result();
    while ($childRow = $childResult->fetch_assoc()) {
        $childCategoryIds[] = $childRow['category_id'];
    }
    $categoryFilter = "WHERE category_id IN (" . implode(",", $childCategoryIds) . ") $searchFilter";
} else {
    $categoryFilter = !empty($searchFilter) ? "WHERE 1=1 $searchFilter" : "";
}

// Add stock filter
$stockFilter = "stock > 0";
$filter = $categoryFilter ? "$categoryFilter AND $stockFilter" : "WHERE $stockFilter";

// Exclude archived products if the column exists (graceful if not migrated yet)
$archivedExists = false;
$colCheck = $conn->query("SHOW COLUMNS FROM products LIKE 'is_archived'");
if ($colCheck && $colCheck->num_rows > 0) { $archivedExists = true; }
if ($archivedExists) {
    // If filter already has WHERE, append AND; otherwise start WHERE
    $filter .= (stripos($filter, 'WHERE') !== false ? " AND " : " WHERE ") . "is_archived = 0";
}

// Build query based on sort option
switch ($sortOption) {
    case 'price_low_high':
        $query = "SELECT * FROM products $filter ORDER BY price ASC LIMIT 20";
        break;
    case 'price_high_low':
    default:
        $query = "SELECT * FROM products $filter ORDER BY price DESC LIMIT 20";
        break;
}

$result = $conn->query($query);

if (!$result) {
    http_response_code(500);
    echo json_encode(['error' => 'Database query failed']);
    exit;
}

$products = [];
while ($row = $result->fetch_assoc()) {
    $products[] = [
        'product_id' => $row['product_id'],
        'name' => $row['name'],
        'price' => $row['price'],
        'stock' => $row['stock'],
        'image_url' => $row['image_url']
    ];
}

echo json_encode([
    'success' => true,
    'products' => $products,
    'total' => count($products),
    'search_term' => $searchTerm
]);
?>