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
        if (!ai_feature_enabled()) {
            echo "<div style='background:#fff3cd;padding:12px;border-left:4px solid #ffc107;border-radius:4px;'>";
            echo "⚠ AI processing is disabled. Configure ENABLE_PYTHON and PYTHON_PATH in .env if supported.";
            echo "</div>";
            $output = '';
        } else {
            $python = ai_python_cmd();
            $script = escapeshellarg(__DIR__ . "/ml_model/predict.py");
            $imageArg = escapeshellarg($targetFile);
            $cmd = escapeshellcmd($python) . " $script $imageArg 2>&1";
            $output = @shell_exec($cmd);
        }

        echo "<h3>Image uploaded successfully!</h3>";
        if (!empty($output)) {
            echo "<pre>" . htmlspecialchars($output) . "</pre>";
        }
        echo "<img src='test_images/" . htmlspecialchars($filename) . "' width='350' />";
    } else {
        echo "Error uploading the image.";
    }
}
?>

<!doctype html>
<html><body>
<h2>Upload & Predict</h2>
<form method="POST" enctype="multipart/form-data">
  <input type="file" name="image" required><br><br>
  <input type="submit" value="Upload and Predict">
</form>
</body></html>
