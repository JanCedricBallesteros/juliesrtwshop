<?php
error_reporting(E_ALL);
ini_set('display_errors',1);
require_once __DIR__ . '/includes/embedding_util.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $targetDir = __DIR__ . "/test_images/";
    if (!is_dir($targetDir)) mkdir($targetDir, 0777, true);

    $filename = basename($_FILES["image"]["name"]);
    $targetFile = $targetDir . $filename;

    if (move_uploaded_file($_FILES["image"]["tmp_name"], $targetFile)) {
        echo "<h3>Image uploaded successfully!</h3>";
        echo "<p>Processing image: <strong>" . htmlspecialchars($filename) . "</strong></p>";
        
        if (!ai_feature_enabled()) {
            echo "<div style='background:#fff3cd;padding:15px;border-radius:5px;border-left:4px solid #ffc107;'>";
            echo "<h4>⚠ AI processing is disabled on this server.</h4>";
            echo "<p>Set <code>ENABLE_PYTHON=true</code> and configure <code>PYTHON_PATH</code> in <code>.env</code> if your hosting supports Python and shell_exec.</p>";
            echo "</div>";
        } else {
            $pythonExe = ai_python_cmd();
            $script = escapeshellarg(__DIR__ . "/ml_model/predict.py");
            $imageArg = escapeshellarg($targetFile);
            
            // Run the prediction script
            $cmd = escapeshellcmd($pythonExe) . " $script $imageArg 2>&1";
        }
        echo "<div style='background: #f8f9fa; padding: 15px; border-radius: 5px; margin: 10px 0;'>";
        echo "<h4>🔄 Processing your image...</h4>";
        if (isset($cmd)) {
            echo "<p><strong>Command:</strong> <code>" . htmlspecialchars($cmd) . "</code></p>";
        }
        echo "</div>";
        $output = isset($cmd) ? @shell_exec($cmd) : '';
        $pythonFound = isset($cmd);
        
        echo "<h4>🔍 AI Analysis Results:</h4>";
        if ($output) {
            // Debug: Show raw output first
            echo "<details><summary>🔧 Debug: Raw Output (click to expand)</summary>";
            echo "<pre style='background: #f1f1f1; padding: 10px; font-size: 12px; overflow-x: auto;'>" . htmlspecialchars($output) . "</pre>";
            echo "</details>";
            
            // Parse output and filter out technical messages
            $lines = explode("\n", $output);
            $cleanLines = [];
            $showLine = false;
            
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line)) continue;
                
                // Skip TensorFlow warnings and technical output
                if (strpos($line, 'tensorflow') !== false || 
                    strpos($line, 'oneDNN') !== false || 
                    strpos($line, 'SSE') !== false || 
                    strpos($line, 'WARNING') !== false ||
                    strpos($line, 'UserWarning') !== false ||
                    strpos($line, 'warnings.warn') !== false ||
                    strpos($line, 'Loading model from:') !== false ||
                    strpos($line, 'Loading classes from:') !== false ||
                    strpos($line, 'Processing image:') !== false ||
                    strpos($line, 'Applying GrabCut') !== false ||
                    strpos($line, 'Computing dominant') !== false ||
                    strpos($line, 'Analyzing texture') !== false ||
                    strpos($line, 'Loading model and') !== false) {
                    continue;
                }
                
                // Start showing lines from "Analysis Results"
                if (strpos($line, 'Analysis Results:') !== false) {
                    $showLine = true;
                }
                
                if ($showLine) {
                    $cleanLines[] = $line;
                }
            }
            
            echo "<div style='background-color: #f8f9fa; padding: 20px; border-radius: 8px; border-left: 4px solid #007bff;'>";
            
            foreach ($cleanLines as $line) {
                if (strpos($line, 'Analysis Results:') !== false) {
                    echo "<h5 style='color: #007bff; margin-top: 0;'>📊 " . htmlspecialchars($line) . "</h5>";
                } elseif (strpos($line, 'Top 3 predictions:') !== false) {
                    echo "<h5 style='color: #17a2b8; margin-top: 20px;'>🏆 " . htmlspecialchars($line) . "</h5>";
                } elseif (strpos($line, 'Final Result:') !== false) {
                    echo "<h4 style='color: white; background: linear-gradient(45deg, #007bff, #28a745); padding: 15px; border-radius: 5px; margin: 15px 0;'>✨ " . htmlspecialchars($line) . "</h4>";
                } elseif (strpos($line, '- ') === 0) {
                    // Analysis details (color, texture, etc.)
                    echo "<p style='margin: 8px 0; padding: 8px 15px; background: #e9ecef; border-radius: 3px; font-weight: 500;'>🔸 " . htmlspecialchars(substr($line, 2)) . "</p>";
                } elseif (strpos($line, '  ') === 0 && strpos($line, ':') !== false) {
                    // Top predictions
                    echo "<p style='margin: 5px 0; padding-left: 20px; font-family: monospace;'>• " . htmlspecialchars(trim($line)) . "</p>";
                } else {
                    echo "<p style='margin: 5px 0;'>" . htmlspecialchars($line) . "</p>";
                }
            }
            
            // If no clean lines were found, show a message but also try to extract key info
            if (empty($cleanLines)) {
                echo "<p style='color: orange;'>⚠️ Clean formatting failed, showing raw results:</p>";
                echo "<div style='background: #fff3cd; padding: 15px; border-radius: 5px;'>";
                
                // Try to extract key information manually
                if (strpos($output, 'Final Result:') !== false) {
                    preg_match('/Final Result: (.+)/', $output, $matches);
                    if (!empty($matches[1])) {
                        echo "<h4 style='color: #856404;'>✨ Result: " . htmlspecialchars($matches[1]) . "</h4>";
                    }
                }
                
                // Show last few lines which usually contain the results
                $allLines = explode("\n", $output);
                $lastLines = array_slice($allLines, -10);
                foreach ($lastLines as $line) {
                    $line = trim($line);
                    if (!empty($line) && strpos($line, 'tensorflow') === false && strpos($line, 'WARNING') === false) {
                        echo "<p>" . htmlspecialchars($line) . "</p>";
                    }
                }
                echo "</div>";
            }
            
            echo "</div>";
        } else {
            echo "<p style='color: red;'>No output received from the prediction script.</p>";
        }
        
        // Display the uploaded image
        echo "<h4>📷 Uploaded Image:</h4>";
        echo "<img src='test_images/" . htmlspecialchars($filename) . "' style='max-width: 350px; border: 2px solid #ddd; border-radius: 5px;' />";
        
        echo "<br><br><a href='upload_predict_enhanced.php' style='text-decoration: none; background-color: #007bff; color: white; padding: 10px 15px; border-radius: 3px;'>🔄 Upload Another Image</a>";
        
    } else {
        echo "<div style='color: red;'>";
        echo "<h4>❌ Error uploading the image.</h4>";
        echo "<p>Please check file permissions and try again.</p>";
        echo "</div>";
    }
}
?>

<!doctype html>
<html>
<head>
    <title>Fashion AI - Upload & Predict</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            max-width: 800px;
            margin: 50px auto;
            padding: 20px;
            background-color: #f9f9f9;
        }
        .upload-container {
            background-color: white;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        }
        .file-input {
            padding: 10px;
            border: 2px dashed #007bff;
            border-radius: 5px;
            width: 100%;
            margin: 15px 0;
        }
        .submit-btn {
            background-color: #007bff;
            color: white;
            padding: 12px 25px;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 16px;
        }
        .submit-btn:hover {
            background-color: #0056b3;
        }
    </style>
</head>
<body>
    <div class="upload-container">
        <h2>🔮 Fashion AI Prediction System</h2>
        <p>Upload a fashion item image to get AI-powered analysis including category, color, and texture detection.</p>
        
        <form method="POST" enctype="multipart/form-data">
            <label for="image"><strong>Choose Fashion Image:</strong></label>
            <input type="file" name="image" id="image" accept="image/*" class="file-input" required>
            <br>
            <input type="submit" value="🚀 Upload and Analyze" class="submit-btn">
        </form>
        
        <hr style="margin: 30px 0;">
        
        <h3>📋 Supported Features:</h3>
        <ul>
            <li><strong>Fashion Classification:</strong> Detects shirts, pants, dresses, shoes, accessories, etc.</li>
            <li><strong>Color Analysis:</strong> Identifies dominant colors in the item</li>
            <li><strong>Texture Detection:</strong> Determines if item is solid or patterned</li>
            <li><strong>Confidence Scores:</strong> Shows prediction certainty</li>
        </ul>
    </div>
</body>
</html>