<?php
// test_embeddings.php - Simple test script to verify embedding functionality
require_once 'includes/db_connect.php';
require_once 'includes/embedding_util.php';

echo "<h2>Testing Embedding System</h2>\n";

// Test 1: Check if embedding column exists
echo "<h3>Test 1: Database Schema</h3>\n";
$check_col = $conn->query("SHOW COLUMNS FROM products LIKE 'image_embedding'");
if ($check_col->num_rows > 0) {
    echo "✅ image_embedding column exists in products table<br>\n";
} else {
    echo "❌ image_embedding column missing from products table<br>\n";
}

// Test 2: Check Python environment
echo "<h3>Test 2: Python Environment</h3>\n";
$pythonPath = ai_python_cmd();
if (ai_feature_enabled()) {
    echo "AI feature flag: ENABLE_PYTHON=true<br>\n";
    if ($pythonPath) {
        echo "Python command: " . htmlspecialchars($pythonPath) . "<br>\n";
        $cmd = escapeshellcmd($pythonPath) . " --version";
        $version = @shell_exec($cmd);
        echo "Python version: " . htmlspecialchars(trim((string)$version)) . "<br>\n";
    } else {
        echo "❌ No Python command available. Set PYTHON_PATH in .env<br>\n";
    }
} else {
    echo "⚠ AI features are disabled (ENABLE_PYTHON=false).<br>\n";
}

// Test 3: Check embedding script
echo "<h3>Test 3: Embedding Script</h3>\n";
$scriptPath = __DIR__ . "/ml_model/extract_embeddings.py";
if (file_exists($scriptPath)) {
    echo "✅ Embedding script found at: $scriptPath<br>\n";
} else {
    echo "❌ Embedding script not found at: $scriptPath<br>\n";
}

// Test 4: Check TensorFlow installation
echo "<h3>Test 4: TensorFlow Installation</h3>\n";
if ($pythonPath) {
    $cmd = escapeshellcmd($pythonPath) . " -c \"import tensorflow as tf; print('TensorFlow version:', tf.__version__)\"";
    $tf_output = @shell_exec($cmd . " 2>&1");
    if (strpos($tf_output, 'TensorFlow version:') !== false) {
        echo "✅ TensorFlow installed: " . trim($tf_output) . "<br>\n";
    } else {
        echo "❌ TensorFlow not available or error:<br>\n";
        echo "<pre>" . htmlspecialchars($tf_output) . "</pre>\n";
    }
}

// Test 5: Test embedding generation with a sample image
echo "<h3>Test 5: Embedding Generation Test</h3>\n";
$testImages = glob("test_images/*.jpg");
if (empty($testImages)) {
    $testImages = glob("test_images/*.png");
}
if (empty($testImages)) {
    $testImages = glob("test_images/*.jpeg");
}

if (!empty($testImages) && $pythonPath && file_exists($scriptPath)) {
    $testImage = $testImages[0];
    echo "Testing with image: " . basename($testImage) . "<br>\n";
    
    $cmd = escapeshellcmd($pythonPath) . " " . escapeshellarg($scriptPath) . " " . escapeshellarg($testImage);
    $embedding_output = @shell_exec($cmd . " 2>&1");
    
    $embedding = json_decode($embedding_output, true);
    if ($embedding && is_array($embedding)) {
        echo "✅ Embedding generated successfully! Vector size: " . count($embedding) . "<br>\n";
        echo "Sample values: [" . implode(", ", array_slice($embedding, 0, 5)) . "...]<br>\n";
    } else {
        echo "❌ Failed to generate embedding. Output:<br>\n";
        echo "<pre>" . htmlspecialchars($embedding_output) . "</pre>\n";
    }
} else {
    if (empty($testImages)) {
        echo "⚠ No test images found in test_images/ directory<br>\n";
    } else {
        echo "⚠ Skipping test due to missing Python or script<br>\n";
    }
}

// Test 6: Check existing products with images
echo "<h3>Test 6: Products with Images</h3>\n";
$query = "SELECT COUNT(*) as total_products, 
                 COUNT(CASE WHEN image_url IS NOT NULL AND image_url != '' THEN 1 END) as with_images,
                 COUNT(CASE WHEN image_embedding IS NOT NULL AND image_embedding != '' THEN 1 END) as with_embeddings
          FROM products";
$result = $conn->query($query);
if ($row = $result->fetch_assoc()) {
    echo "Total products: {$row['total_products']}<br>\n";
    echo "Products with images: {$row['with_images']}<br>\n";
    echo "Products with embeddings: {$row['with_embeddings']}<br>\n";
    
    $missing = $row['with_images'] - $row['with_embeddings'];
    if ($missing > 0) {
        echo "⚠ $missing products need embeddings generated<br>\n";
        echo "<a href='generate_product_embeddings.php' style='padding: 10px; background: #007bff; color: white; text-decoration: none; border-radius: 4px;'>Generate Missing Embeddings</a><br>\n";
    } else if ($row['with_embeddings'] > 0) {
        echo "✅ All products with images have embeddings!<br>\n";
    }
}

echo "<br><a href='search_by_image.php' style='padding: 10px; background: #28a745; color: white; text-decoration: none; border-radius: 4px;'>Test Image Search</a>\n";
echo "<br><br><a href='admin/manage_embeddings.php' style='padding: 10px; background: #6c757d; color: white; text-decoration: none; border-radius: 4px;'>Admin: Manage Embeddings</a>\n";

$conn->close();
?>