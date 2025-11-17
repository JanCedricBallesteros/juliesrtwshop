<?php
require_once 'includes/db_connect.php';
require_once 'includes/embedding_util.php';

// Define cosine similarity function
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

echo "=== Testing Image Search System ===\n\n";

// Test 1: Check if we have products with embeddings
echo "1. Checking products with embeddings:\n";
$result = $conn->query("SELECT COUNT(*) as total, COUNT(CASE WHEN image_embedding IS NOT NULL THEN 1 END) as with_embeddings FROM products");
$counts = $result->fetch_assoc();
echo "   Total products: {$counts['total']}\n";
echo "   Products with embeddings: {$counts['with_embeddings']}\n\n";

// Test 2: Test embedding generation for a test image
echo "2. Testing embedding generation for test image:\n";
$testImage = 'test_images/14197.jpg';
if (file_exists($testImage)) {
    echo "   Using test image: $testImage\n";
    
    $embedding = generateProductEmbedding($testImage);
    if ($embedding) {
        echo "   ✓ Embedding generated successfully\n";
        echo "   ✓ Embedding dimensions: " . count($embedding) . "\n";
        
        // Test 3: Find similar products
        echo "\n3. Finding similar products:\n";
        
        $result = $conn->query("SELECT product_id, name, image_embedding FROM products WHERE image_embedding IS NOT NULL LIMIT 5");
        $products = [];
        while ($row = $result->fetch_assoc()) {
            $products[] = $row;
        }
        
        if (!empty($products)) {
            $similarities = [];
            
            foreach ($products as $product) {
                $productEmbedding = json_decode($product['image_embedding'], true);
                if ($productEmbedding) {
                    $similarity = calculateCosineSimilarity($embedding, $productEmbedding);
                    $similarities[] = [
                        'id' => $product['product_id'],
                        'name' => $product['name'],
                        'similarity' => $similarity
                    ];
                }
            }
            
            // Sort by similarity (highest first)
            usort($similarities, function($a, $b) {
                return $b['similarity'] <=> $a['similarity'];
            });
            
            echo "   Top similar products:\n";
            foreach (array_slice($similarities, 0, 3) as $i => $result) {
                $percentage = round($result['similarity'] * 100, 2);
                echo "   " . ($i + 1) . ". {$result['name']} (ID: {$result['id']}) - {$percentage}% similar\n";
            }
        } else {
            echo "   No products with embeddings found for comparison\n";
        }
    } else {
        echo "   ✗ Failed to generate embedding\n";
    }
} else {
    echo "   ✗ Test image not found: $testImage\n";
}

echo "\n=== Test Complete ===\n";
?>