<?php
session_start();
include "includes/guard_customer.php";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Search by Image - Julie's RTW Shop</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .search-container {
            max-width: 800px;
            margin: 50px auto;
            padding: 20px;
            background: white;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }
        
        .upload-area {
            border: 3px dashed #ddd;
            border-radius: 10px;
            padding: 40px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
            margin: 20px 0;
        }
        
        .upload-area:hover {
            border-color: #007bff;
            background-color: #f8f9fa;
        }
        
        .upload-area.dragover {
            border-color: #007bff;
            background-color: #e3f2fd;
        }
        
        .upload-icon {
            font-size: 48px;
            color: #007bff;
            margin-bottom: 15px;
        }
        
        .upload-text {
            font-size: 18px;
            color: #666;
            margin-bottom: 10px;
        }
        
        .upload-note {
            font-size: 14px;
            color: #999;
        }
        
        .preview-container {
            margin: 20px 0;
            text-align: center;
        }
        
        .preview-image {
            max-width: 300px;
            max-height: 300px;
            border-radius: 10px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        
        .search-btn {
            background: #007bff;
            color: white;
            padding: 12px 30px;
            border: none;
            border-radius: 25px;
            font-size: 16px;
            cursor: pointer;
            transition: background 0.3s ease;
        }
        
        .search-btn:hover {
            background: #0056b3;
        }
        
        .search-btn:disabled {
            background: #ccc;
            cursor: not-allowed;
        }
        
        .results-container {
            margin-top: 30px;
        }
        
        .results-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 20px;
            margin-top: 20px;
        }
        
        .result-card {
            border: 1px solid #ddd;
            border-radius: 10px;
            padding: 15px;
            text-align: center;
            transition: transform 0.3s ease;
            background: white;
        }
        
        .result-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 4px 8px rgba(0,0,0,0.15);
        }
        
        .result-image {
            width: 100%;
            height: 200px;
            object-fit: cover;
            border-radius: 8px;
            margin-bottom: 10px;
        }
        
        .similarity-score {
            background: #007bff;
            color: white;
            padding: 4px 8px;
            border-radius: 15px;
            font-size: 12px;
            display: inline-block;
            margin-bottom: 8px;
        }
        
        .loading {
            text-align: center;
            padding: 20px;
            font-size: 18px;
            color: #666;
        }
        
        .error {
            background: #f8d7da;
            color: #721c24;
            padding: 15px;
            border-radius: 5px;
            margin: 15px 0;
        }
        
        .back-nav {
            margin-bottom: 20px;
        }
        
        .back-nav a {
            color: #007bff;
            text-decoration: none;
            font-size: 16px;
        }
        
        .back-nav a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="search-container">
        <div class="back-nav">
            <a href="home.php">← Back to Home</a>
        </div>
        
        <h1>Search by Image</h1>
        <p>Upload a photo to find similar products in our store</p>
        
        <form id="imageSearchForm" enctype="multipart/form-data">
            <div class="upload-area" id="uploadArea">
                <div class="upload-icon">📷</div>
                <div class="upload-text">Drag & drop an image here or click to browse</div>
                <div class="upload-note">Supported formats: JPG, PNG, GIF | Max size: 5MB</div>
            </div>
            
            <input type="file" id="imageInput" name="search_image" accept="image/*" style="display: none;">
            
            <div class="preview-container" id="previewContainer" style="display: none;">
                <img id="previewImage" class="preview-image" alt="Preview">
                <br><br>
                <button type="submit" class="search-btn" id="searchBtn">
                    🔍 Find Similar Products
                </button>
            </div>
        </form>
        
        <div class="results-container" id="resultsContainer">
            <!-- Search results will appear here -->
        </div>
    </div>

    <script>
        const uploadArea = document.getElementById('uploadArea');
        const imageInput = document.getElementById('imageInput');
        const previewContainer = document.getElementById('previewContainer');
        const previewImage = document.getElementById('previewImage');
        const searchForm = document.getElementById('imageSearchForm');
        const resultsContainer = document.getElementById('resultsContainer');
        const searchBtn = document.getElementById('searchBtn');

        // Upload area click handler
        uploadArea.addEventListener('click', () => {
            imageInput.click();
        });

        // Drag and drop handlers
        uploadArea.addEventListener('dragover', (e) => {
            e.preventDefault();
            uploadArea.classList.add('dragover');
        });

        uploadArea.addEventListener('dragleave', () => {
            uploadArea.classList.remove('dragover');
        });

        uploadArea.addEventListener('drop', (e) => {
            e.preventDefault();
            uploadArea.classList.remove('dragover');
            
            const files = e.dataTransfer.files;
            if (files.length > 0) {
                handleFileSelect(files[0]);
            }
        });

        // File input change handler
        imageInput.addEventListener('change', (e) => {
            if (e.target.files.length > 0) {
                handleFileSelect(e.target.files[0]);
            }
        });

        // Handle file selection
        function handleFileSelect(file) {
            // Validate file type
            if (!file.type.startsWith('image/')) {
                alert('Please select an image file.');
                return;
            }

            // Validate file size (5MB)
            if (file.size > 5 * 1024 * 1024) {
                alert('File size must be less than 5MB.');
                return;
            }

            // Create preview
            const reader = new FileReader();
            reader.onload = (e) => {
                previewImage.src = e.target.result;
                previewContainer.style.display = 'block';
                resultsContainer.innerHTML = ''; // Clear previous results
            };
            reader.readAsDataURL(file);
        }

        // Form submission handler
        searchForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            
            const formData = new FormData();
            formData.append('search_image', imageInput.files[0]);
            
            // Disable button and show loading
            searchBtn.disabled = true;
            searchBtn.textContent = '🔄 Searching...';
            
            resultsContainer.innerHTML = '<div class="loading">Analyzing image and searching for similar products...</div>';
            
            try {
                const response = await fetch('search_by_image_process.php', {
                    method: 'POST',
                    body: formData
                });
                
                const data = await response.json();
                
                if (data.success) {
                    displayResults(data.results);
                } else {
                    resultsContainer.innerHTML = `<div class="error">${data.error}</div>`;
                }
                
            } catch (error) {
                resultsContainer.innerHTML = '<div class="error">An error occurred while searching. Please try again.</div>';
                console.error('Search error:', error);
            } finally {
                // Re-enable button
                searchBtn.disabled = false;
                searchBtn.textContent = '🔍 Find Similar Products';
            }
        });

        // Display search results
        function displayResults(results) {
            if (results.length === 0) {
                resultsContainer.innerHTML = '<div class="loading">No similar products found. Try a different image.</div>';
                return;
            }

            let html = `
                <h2>Similar Products Found (${results.length} results)</h2>
                <div class="results-grid">
            `;

            results.forEach(product => {
                html += `
                    <div class="result-card">
                        <img src="${product.image_url}" alt="${product.name}" class="result-image">
                        <h3>${product.name}</h3>
                        <p>₱${parseFloat(product.price).toFixed(2)}</p>
                        <a href="viewproduct.php?id=${product.product_id}" class="search-btn" style="display: inline-block; text-decoration: none;">
                            View Product
                        </a>
                    </div>
                `;
            });

            html += '</div>';
            resultsContainer.innerHTML = html;
        }
    </script>
</body>
</html>