<?php
// search_by_image_process.php - Backend processing for image search
session_start();
require_once 'includes/db_connect.php';
include 'includes/guard_customer.php';
require_once __DIR__ . '/includes/embedding_util.php';

function generateEmbedding($imagePath) {
    // Delegate to common embedding utility (env-aware)
    return generateProductEmbedding($imagePath);
}

function calculateCosineSimilarity($vec1, $vec2) {
    if (count($vec1) !== count($vec2)) {
        return 0;
    }
    
    $dotProduct = 0;
    $norm1 = 0;
    $norm2 = 0;
    
    for ($i = 0; $i < count($vec1); $i++) {
        $dotProduct += $vec1[$i] * $vec2[$i];
        $norm1 += $vec1[$i] * $vec1[$i];
        $norm2 += $vec2[$i] * $vec2[$i];
    }
    
    $norm1 = sqrt($norm1);
    $norm2 = sqrt($norm2);
    
    if ($norm1 == 0 || $norm2 == 0) {
        return 0;
    }
    
    return $dotProduct / ($norm1 * $norm2);
}

function findSimilarProducts($searchEmbedding, $limit = 5) {
    global $conn;
    
    // Determine if archiving is enabled
    $hasArchived = false;
    $colCheck = $conn->query("SHOW COLUMNS FROM products LIKE 'is_archived'");
    if ($colCheck && $colCheck->num_rows > 0) { $hasArchived = true; }

    // Get all products that have embeddings (and are not archived if supported)
    $query = "SELECT product_id, name, image_url, price, stock, image_embedding 
              FROM products 
              WHERE image_embedding IS NOT NULL 
              AND image_embedding != '' 
              AND stock > 0" 
              . ($hasArchived ? " AND is_archived = 0" : "") .
              " ORDER BY product_id";
    
    $result = $conn->query($query);
    $similarities = [];
    
    if ($result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $productEmbedding = json_decode($row['image_embedding'], true);
            
            if ($productEmbedding === null) {
                continue; // Skip products with invalid embeddings
            }
            
            $similarity = calculateCosineSimilarity($searchEmbedding, $productEmbedding);
            
            if ($similarity > 0.1) { // Only include products with some similarity
                $similarities[] = [
                    'product_id' => $row['product_id'],
                    'name' => $row['name'],
                    'image_url' => $row['image_url'],
                    'price' => $row['price'],
                    'stock' => isset($row['stock']) ? (int)$row['stock'] : null,
                    'similarity' => $similarity
                ];
            }
        }
    }
    
    // Sort by similarity (highest first)
    usort($similarities, function($a, $b) {
        return $b['similarity'] <=> $a['similarity'];
    });
    
    // Return top N results
    return array_slice($similarities, 0, $limit);
}

// Main processing
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Invalid request method');
    }
    
    if (!isset($_FILES['search_image']) || $_FILES['search_image']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('No image uploaded or upload error');
    }
    
    $uploadedFile = $_FILES['search_image'];
    
    // Validate file type
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
    if (!in_array($uploadedFile['type'], $allowedTypes)) {
        throw new Exception('Invalid file type. Only JPG, PNG, and GIF are allowed.');
    }
    
    // Validate file size (5MB)
    if ($uploadedFile['size'] > 5 * 1024 * 1024) {
        throw new Exception('File size too large. Maximum 5MB allowed.');
    }
    
    // Create uploads directory if it doesn't exist
    $uploadDir = __DIR__ . "/temp_uploads/";
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    // Generate unique filename
    $fileExtension = pathinfo($uploadedFile['name'], PATHINFO_EXTENSION);
    $fileName = 'search_' . uniqid() . '.' . $fileExtension;
    $filePath = $uploadDir . $fileName;
    
    // Move uploaded file
    if (!move_uploaded_file($uploadedFile['tmp_name'], $filePath)) {
        throw new Exception('Failed to save uploaded file');
    }
    
    // Generate embedding for uploaded image
    $searchEmbedding = generateEmbedding($filePath);
    
    // Clean up temporary file
    unlink($filePath);
    
    if ($searchEmbedding === null) {
        throw new Exception('Failed to analyze the uploaded image. Please make sure the image is clear and try again.');
    }
    
    // Find similar products
    $similarProducts = findSimilarProducts($searchEmbedding, 8);
    
    // Clear any existing image search results first, then store new results
    unset($_SESSION['image_search_results']);
    unset($_SESSION['image_search_total']);
    
    $_SESSION['image_search_results'] = $similarProducts;
    $_SESSION['image_search_total'] = count($similarProducts);
    
    // Return success response for redirect
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'redirect' => 'home.php?search_type=image',
        'total_found' => count($similarProducts)
    ]);
    
} catch (Exception $e) {
    // Clean up temporary file if it exists
    if (isset($filePath) && file_exists($filePath)) {
        unlink($filePath);
    }
    
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>