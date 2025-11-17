<?php
include "includes/db_connect.php";

// Fetch categories dynamically for the sidebar
$categoriesQuery = "SELECT * FROM categories ORDER BY category_name";
$categoriesResult = $conn->query($categoriesQuery);

// Organize categories into hierarchical structure (unlimited nesting)
$allCategories = [];
$organizedCategories = [];

if ($categoriesResult->num_rows > 0) {
    // First, collect all categories
    while ($row = $categoriesResult->fetch_assoc()) {
        if (!isset($row['category_name']) || !isset($row['category_id'])) {
            continue;
        }
        $allCategories[] = $row;
    }
    
    // Then organize them hierarchically
    foreach ($allCategories as $category) {
        $parent_key = $category['parent_id'] ?? 'root';
        $organizedCategories[$parent_key][] = $category;
    }
    
    // Get main categories (root level)
    $parentCategories = $organizedCategories['root'] ?? [];
}

echo "<h1>Debug Categories Structure</h1>";
echo "<h2>All Categories:</h2>";
echo "<pre>";
print_r($allCategories);
echo "</pre>";

echo "<h2>Organized Categories:</h2>";
echo "<pre>";
print_r($organizedCategories);
echo "</pre>";

// Test the display function
function displayCategoryDropdown($organizedCategories, $parent_id = 'root', $level = 0) {
    if (!isset($organizedCategories[$parent_id])) return;
    
    $indent = str_repeat("  ", $level);
    
    foreach ($organizedCategories[$parent_id] as $category) {
        $hasChildren = isset($organizedCategories[$category['category_id']]);
        
        echo $indent . "- " . htmlspecialchars($category['category_name']) . " (ID: {$category['category_id']})";
        if ($hasChildren) {
            echo " [HAS CHILDREN]";
        }
        echo "\n";
        
        if ($hasChildren) {
            displayCategoryDropdown($organizedCategories, $category['category_id'], $level + 1);
        }
    }
}

echo "<h2>Category Tree:</h2>";
echo "<pre>";
displayCategoryDropdown($organizedCategories, 'root', 0);
echo "</pre>";
?>