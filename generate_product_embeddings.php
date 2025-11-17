<?php
// generate_product_embeddings.php - Script to generate embeddings for all products
require_once 'includes/db_connect.php';
require_once 'includes/embedding_util.php';

function generateEmbedding($imagePath) {
    if (!ai_feature_enabled()) {
        return null;
    }
    $pythonPath = ai_python_cmd();
    if (!$pythonPath) return null;
    $scriptPath = __DIR__ . "/ml_model/extract_embeddings.py";
    
    // Use escapeshellarg to properly escape the arguments
    $cmd = escapeshellcmd($pythonPath) . " " . escapeshellarg($scriptPath) . " " . escapeshellarg($imagePath);
    
    // Execute the command and capture output
    $output = @shell_exec($cmd . " 2>&1");
    
    if ($output === null) {
        return null;
    }
    
    // Try to decode JSON output
    $embedding = json_decode(trim($output), true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo "JSON Error for $imagePath: " . json_last_error_msg() . "\n";
        echo "Raw output: $output\n";
        return null;
    }
    
    return $embedding;
}

function updateProductEmbedding($productId, $embedding) {
    global $conn;
    
    $embeddingJson = json_encode($embedding);
    $stmt = $conn->prepare("UPDATE products SET image_embedding = ? WHERE product_id = ?");
    $stmt->bind_param("si", $embeddingJson, $productId);
    
    return $stmt->execute();
}

// Main execution
echo "Starting embedding generation for all products...\n";
if (!ai_feature_enabled()) {
    echo "AI features are disabled (ENABLE_PYTHON=false). Enable in .env to proceed.\n";
    exit(0);
}

// Get all products with images
$query = "SELECT product_id, name, image_url FROM products WHERE image_url IS NOT NULL AND image_url != ''";
$result = $conn->query($query);

if ($result->num_rows > 0) {
    $processed = 0;
    $errors = 0;
    
    while ($row = $result->fetch_assoc()) {
        $productId = $row['product_id'];
        $productName = $row['name'];
        $imageUrl = $row['image_url'];
        
        // Convert relative path to absolute path
        $imagePath = __DIR__ . "/" . $imageUrl;
        
        echo "Processing Product ID: $productId - $productName\n";
        echo "Image path: $imagePath\n";
        
        // Check if image file exists
        if (!file_exists($imagePath)) {
            echo "  ERROR: Image file not found: $imagePath\n";
            $errors++;
            continue;
        }
        
        // Generate embedding
        $embedding = generateEmbedding($imagePath);
        
        if ($embedding === null) {
            echo "  ERROR: Failed to generate embedding\n";
            $errors++;
            continue;
        }
        
        // Update database
        if (updateProductEmbedding($productId, $embedding)) {
            echo "  SUCCESS: Embedding saved (". count($embedding) . " features)\n";
            $processed++;
        } else {
            echo "  ERROR: Failed to save embedding to database\n";
            $errors++;
        }
        
        echo "\n";
    }
    
    echo "=== SUMMARY ===\n";
    echo "Total products processed: " . ($processed + $errors) . "\n";
    echo "Successfully processed: $processed\n";
    echo "Errors: $errors\n";
    
} else {
    echo "No products with images found in database.\n";
}

$conn->close();
?>