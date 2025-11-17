<?php
// test_upload_debug.php - Simple test to debug upload issues
session_start();
header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Invalid request method');
    }
    
    if (!isset($_FILES['search_image']) || $_FILES['search_image']['error'] !== UPLOAD_ERR_OK) {
        $error_msg = 'No image uploaded';
        if (isset($_FILES['search_image']['error'])) {
            switch($_FILES['search_image']['error']) {
                case UPLOAD_ERR_INI_SIZE:
                    $error_msg = 'File too large (php.ini)';
                    break;
                case UPLOAD_ERR_FORM_SIZE:
                    $error_msg = 'File too large (form)';
                    break;
                case UPLOAD_ERR_PARTIAL:
                    $error_msg = 'Partial upload';
                    break;
                case UPLOAD_ERR_NO_FILE:
                    $error_msg = 'No file uploaded';
                    break;
                default:
                    $error_msg = 'Upload error code: ' . $_FILES['search_image']['error'];
            }
        }
        throw new Exception($error_msg);
    }
    
    $uploadedFile = $_FILES['search_image'];
    
    // Validate file type
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
    if (!in_array($uploadedFile['type'], $allowedTypes)) {
        throw new Exception('Invalid file type: ' . $uploadedFile['type'] . '. Only JPG, PNG, and GIF are allowed.');
    }
    
    // Validate file size (5MB)
    if ($uploadedFile['size'] > 5 * 1024 * 1024) {
        throw new Exception('File size too large: ' . round($uploadedFile['size'] / 1024 / 1024, 2) . 'MB. Maximum 5MB allowed.');
    }
    
    // Create uploads directory if it doesn't exist
    $uploadDir = __DIR__ . "/temp_uploads/";
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    // Generate unique filename
    $fileExtension = pathinfo($uploadedFile['name'], PATHINFO_EXTENSION);
    $fileName = 'test_' . uniqid() . '.' . $fileExtension;
    $filePath = $uploadDir . $fileName;
    
    // Move uploaded file
    if (!move_uploaded_file($uploadedFile['tmp_name'], $filePath)) {
        throw new Exception('Failed to save uploaded file');
    }
    
    // For testing, just create some dummy results instead of processing
    $dummyResults = [
        [
            'product_id' => 1,
            'name' => 'Test Product 1',
            'image_url' => 'assets/images/default.png',
            'price' => '299.99',
            'similarity' => 0.85
        ],
        [
            'product_id' => 2,
            'name' => 'Test Product 2',
            'image_url' => 'assets/images/default.png',
            'price' => '199.99',
            'similarity' => 0.72
        ]
    ];
    
    // Clean up test file
    unlink($filePath);
    
    // Store results in session
    $_SESSION['image_search_results'] = $dummyResults;
    $_SESSION['image_search_total'] = count($dummyResults);
    
    // Return success response
    echo json_encode([
        'success' => true,
        'redirect' => 'home.php?search_type=image',
        'total_found' => count($dummyResults),
        'debug' => [
            'file_size' => $uploadedFile['size'],
            'file_type' => $uploadedFile['type'],
            'file_name' => $uploadedFile['name']
        ]
    ]);
    
} catch (Exception $e) {
    // Clean up temporary file if it exists
    if (isset($filePath) && file_exists($filePath)) {
        unlink($filePath);
    }
    
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>