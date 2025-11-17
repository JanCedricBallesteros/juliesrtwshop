<?php
session_start();
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
include "includes/db_connect.php";
include "includes/guard_customer.php";

// Check if the user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$username = $isLoggedIn ? $_SESSION['username'] : null;

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    die("Invalid product ID.");
}

$product_id = intval($_GET['id']);
$query = "SELECT * FROM products WHERE product_id = ?";
$stmt = $conn->prepare($query);
$stmt->bind_param("i", $product_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    die("Product not found.");
}

$product = $result->fetch_assoc();

// Fetch all images for this product with variety associations
$images_stmt = $conn->prepare("SELECT image_url, is_primary, variety_association FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC");
$images_stmt->bind_param("i", $product['product_id']);
$images_stmt->execute();
$images_res = $images_stmt->get_result();
$product_images = [];
$variety_images = []; // Store images by variety
while ($img = $images_res->fetch_assoc()) {
    $product_images[] = $img;
    
    // Organize images by variety association
    if (!empty($img['variety_association'])) {
        if ($img['variety_association'] === 'general') {
            $variety_images['general'][] = $img;
        } else if (is_numeric($img['variety_association'])) {
            // variety_association stores the actual variety_id
            $variety_images[$img['variety_association']][] = $img;
        }
    } else {
        // Images without variety association are considered general
        $variety_images['general'][] = $img;
    }
}
$images_stmt->close();

// If no images in product_images table, fall back to the main image_url
if (empty($product_images) && !empty($product['image_url'])) {
    $product_images[] = ['image_url' => $product['image_url'], 'is_primary' => 1, 'variety_association' => 'general'];
    $variety_images['general'][] = ['image_url' => $product['image_url'], 'is_primary' => 1, 'variety_association' => 'general'];
}

// Ensure there's always a general set of images to fall back to
if (empty($variety_images['general']) && !empty($product_images)) {
    $variety_images['general'] = $product_images;
}

// Fetch varieties and their sizes for this product
$varieties_stmt = $conn->prepare("
    SELECT 
        pv.variety_id, 
        pv.variety_name,
        pvs.size,
        pvs.quantity
    FROM product_varieties pv
    LEFT JOIN product_variety_sizes pvs ON pv.variety_id = pvs.variety_id
    WHERE pv.product_id = ?
    ORDER BY pv.variety_name, pvs.size
");
$varieties_stmt->bind_param("i", $product['product_id']);
$varieties_stmt->execute();
$varieties_res = $varieties_stmt->get_result();

$varieties = [];
$has_varieties = false;
while ($variety = $varieties_res->fetch_assoc()) {
    $has_varieties = true;
    $variety_name = $variety['variety_name'];
    if (!isset($varieties[$variety_name])) {
        $varieties[$variety_name] = [
            'variety_id' => $variety['variety_id'],
            'sizes' => []
        ];
    }
    if ($variety['size'] && $variety['quantity'] > 0) {
        $varieties[$variety_name]['sizes'][$variety['size']] = $variety['quantity'];
    }
}
$varieties_stmt->close();

// Fallback to legacy product_sizes if no varieties exist
$legacy_sizes = [];
if (!$has_varieties) {
    $sizes_stmt = $conn->prepare("SELECT size, quantity FROM product_sizes WHERE product_id = ?");
    $sizes_stmt->bind_param("i", $product['product_id']);
    $sizes_stmt->execute();
    $sizes_res = $sizes_stmt->get_result();
    while ($sz = $sizes_res->fetch_assoc()) {
        $legacy_sizes[$sz['size']] = $sz['quantity'];
    }
    $sizes_stmt->close();
}

$sizes_list = ['XXS', 'XS', 'S', 'M', 'XL', 'XXL'];

// Fetch categories dynamically for the sidebar
$categoriesQuery = "SELECT * FROM categories ORDER BY category_name";
$categoriesResult = $conn->query($categoriesQuery);

// Debug: Check if query was successful
if (!$categoriesResult) {
    die("Error fetching categories: " . $conn->error);
}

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
} else {
    // If no categories found, create some default ones for testing
    $parentCategories = [
        ['category_id' => 1, 'category_name' => 'Clothing', 'parent_id' => null],
        ['category_id' => 2, 'category_name' => 'Accessories', 'parent_id' => null],
    ];
    $organizedCategories = [];
}

// Clean recursive function to display categories with flyout structure
function displayCategoryDropdown($organizedCategories, $parent_id = 'root', $level = 0) {
    if (!isset($organizedCategories[$parent_id])) return;
    
    foreach ($organizedCategories[$parent_id] as $category) {
        $hasChildren = isset($organizedCategories[$category['category_id']]);
        
        echo "<div class='category-item' data-category-id='{$category['category_id']}'>";
        echo "<a href='home.php?category=" . htmlspecialchars($category['category_id']) . "' class='category-link'>";
        echo htmlspecialchars($category['category_name']);
        if ($hasChildren) {
            echo "<span class='has-children-arrow'>▶</span>";
        }
        echo "</a>";
        
        if ($hasChildren) {
            echo "<div class='subcategories-flyout'>";
            displayCategoryDropdown($organizedCategories, $category['category_id'], $level + 1);
            echo "</div>";
        }
        
        echo "</div>";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($product['name']) ?> | Julie's RTW Shop</title>
    <link rel="stylesheet" href="assets/css/styles.css?v=20">
    <link rel="stylesheet" href="assets/css/viewproduct.css">
    </head>
<body>
    <?php include 'includes/loading_screen.php'; ?>
    <?php $hideSearchBar = true; include 'includes/navbar.php'; ?>

    <!-- Secondary Navigation Bar -->
    <nav class="secondary-nav">
        <div class="nav-container">
            <!-- Categories Dropdown -->
            <div class="nav-item dropdown">
                <button class="nav-btn dropdown-btn" aria-expanded="false">
                    <span>Categories</span>
                    <svg class="dropdown-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polyline points="6,9 12,15 18,9"></polyline>
                    </svg>
                </button>
                <div class="dropdown-content">
                    <div class="categories-menu">
                        <?php if (!empty($parentCategories)): ?>
                            <?php displayCategoryDropdown($organizedCategories, 'root', 0); ?>
                        <?php else: ?>
                            <div class="no-categories">
                                <p>No categories available</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Latest Button -->
            <div class="nav-item">
                <a href="home.php?sort=latest" class="nav-btn">Latest</a>
            </div>

            <!-- Parent Categories -->
            <?php if (!empty($parentCategories)): ?>
                <?php foreach ($parentCategories as $parent): ?>
                    <?php if (isset($parent['category_id']) && isset($parent['category_name'])): ?>
                        <div class="nav-item">
                            <a href="home.php?category=<?= htmlspecialchars($parent['category_id']) ?>" class="nav-btn">
                                <?= htmlspecialchars($parent['category_name']) ?>
                            </a>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </nav>
    <main>
        <div class="back-button-container">
            <button onclick="goBack()" class="back-button">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="m12 19-7-7 7-7"/>
                    <path d="M19 12H5"/>
                </svg>
                Back
            </button>
        </div>
        <div class="product-details">
            <div class="left-side">
                <div class="product-image-gallery">
                    <?php if (!empty($product_images)): ?>
                        <?php if (count($product_images) > 1): ?>
                            <button class="gallery-nav prev" onclick="changeImage(-1)">‹</button>
                            <button class="gallery-nav next" onclick="changeImage(1)">›</button>

                        <?php endif; ?>
                        
                        <div class="image-container">
                            <img id="mainProductImage" 
                                 src="<?= htmlspecialchars($product_images[0]['image_url']) ?>" 
                                 alt="<?= htmlspecialchars($product['name']) ?>"
                                 class="main-product-image">
                            
                            <div class="zoom-controls">
                                <button class="zoom-btn" id="zoomInBtn" onclick="zoomIn()" title="Zoom In">+</button>
                                <button class="zoom-btn" id="zoomOutBtn" onclick="zoomOut()" title="Zoom Out">−</button>
                                <button class="zoom-btn" id="resetZoomBtn" onclick="resetZoom()" title="Reset Zoom">⌂</button>
                            </div>
                        </div>
                        
                    <?php else: ?>
                        <div class="image-container">
                            <img src="assets/images/default.png" 
                                 alt="<?= htmlspecialchars($product['name']) ?>"
                                 class="main-product-image">
                            
                            <div class="zoom-controls">
                                <button class="zoom-btn" id="zoomInBtn" onclick="zoomIn()" title="Zoom In">+</button>
                                <button class="zoom-btn" id="zoomOutBtn" onclick="zoomOut()" title="Zoom Out">−</button>
                                <button class="zoom-btn" id="resetZoomBtn" onclick="resetZoom()" title="Reset Zoom">⌂</button>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <p class="product-description"><?= htmlspecialchars($product['description']) ?></p>
            </div>
            <div class="right-side">
                <h2><?= htmlspecialchars($product['name']) ?></h2>
                <p class="product-price">₱<?= number_format($product['price'], 2) ?></p>
                <p class="product-stock">Stock: <?= $product['stock'] ?> left</p>
                <form method="POST" action="add_to_cart.php" id="addToCartForm">
                    <input type="hidden" name="product_id" value="<?= $product['product_id'] ?>">
                    
                    <?php if ($has_varieties): ?>
                        <!-- Variety Selection -->
                        <label for="variety" style="margin-bottom: 8px; font-weight: bold;">Choose Variety:</label>
                        <!-- Hidden inputs store the selected variety for form submission -->
                        <input type="hidden" name="variety" id="selectedVariety" value="">
                        <input type="hidden" name="variety_id" id="selectedVarietyId" value="">
                        <div class="variety-selector" style="margin-bottom: 20px;">
                            <?php foreach ($varieties as $variety_name => $variety_data): ?>
                                <div class="variety-option" style="margin-bottom: 10px;">
                                    <button type="button"
                                            class="variety-btn"
                                            data-variety-name="<?= htmlspecialchars($variety_name) ?>"
                                            data-variety-id="<?= $variety_data['variety_id'] ?>"
                                            style="display: inline-block; padding: 8px 16px; margin-left: 8px; border: 2px solid #ddd; border-radius: 4px; cursor: pointer; transition: all 0.3s ease; background: #fff;">
                                        <?= htmlspecialchars($variety_name) ?>
                                    </button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div id="varietyError" style="color:#dc3545;display:none;margin-bottom:10px;">Please select a variety first.</div>

                        <!-- Size Selection (Dynamic based on variety) -->
                        <label for="size" style="margin-bottom: 8px; font-weight: bold;">Size:</label>
                        <div class="size-selector" id="sizeSelector" style="display: flex; gap: 12px; margin-bottom: 18px; opacity: 0.5;">
                            <p style="color: #888; font-style: italic;">Please select a variety first</p>
                        </div>
                        
                    <?php else: ?>
                        <!-- Legacy Size Selection (when no varieties) -->
                        <label for="size" style="margin-bottom: 8px; font-weight: bold;">Size:</label>
                        <div class="size-selector" style="display: flex; gap: 12px; margin-bottom: 18px;">
                            <?php foreach ($sizes_list as $size): ?>
                                <?php if (isset($legacy_sizes[$size]) && $legacy_sizes[$size] > 0): ?>
                                    <div style="display: flex; flex-direction: column; align-items: center; min-width: 54px;">
                                        <input type="radio" id="size-<?= $size ?>" name="size" value="<?= $size ?>">
                                        <label for="size-<?= $size ?>" class="size-btn" 
                                               style="padding: 8px 12px; border: 2px solid #ddd; border-radius: 4px; cursor: pointer; transition: all 0.3s ease;">
                                            <?= $size ?>
                                        </label>
                                        <span style="font-size:0.85em; color:#888; margin-top:3px;"><?= $legacy_sizes[$size] ?> left</span>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    
                    <div id="sizeError" style="color:#dc3545;display:none;margin-bottom:10px;">Please select a size before adding to cart.</div>
                    
                    <!-- Quantity Selection -->
                    <label for="quantity" style="margin-bottom: 8px; font-weight: bold;">Quantity:</label>
                    <div style="margin-bottom: 20px;">
                        <input type="number" id="quantity" name="quantity" value="1" min="1" max="1" 
                               style="width: 80px; padding: 8px; border: 1px solid #ddd; border-radius: 4px;">
                        <span id="maxQuantityText" style="margin-left: 10px; color: #888; font-size: 0.9em;">Max: 1</span>
                    </div>
                    
                    <button type="submit" class="add-to-cart" 
                            style="background-color: #b0302f; color: white; padding: 12px 24px; border: none; border-radius: 4px; cursor: pointer; font-size: 16px; transition: background-color 0.3s ease;">
                        Add to Cart
                    </button>
                </form>
            </div>
        </div>
    </main>
    <script>
        let currentImageIndex = 0;
        const productImages = <?= json_encode(array_column($product_images, 'image_url')) ?>;
        const varietiesData = <?= json_encode($varieties) ?>;
        const varietyImages = <?= json_encode($variety_images) ?>;
        const hasVarieties = <?= json_encode($has_varieties) ?>;
        let currentVarietyImages = productImages; // Start with all images
        
        // Zoom functionality variables
        let currentZoom = 1;
        let isDragging = false;
        let startX = 0;
        let startY = 0;
        let translateX = 0;
        let translateY = 0;
        const minZoom = 1;
        const maxZoom = 3;
        const zoomStep = 0.5;

        // Back button functionality
        function goBack() {
            if (window.history.length > 1) {
                window.history.back();
            } else {
                window.location.href = 'home.php';
            }
        }

        function showImage(index) {
            if (index >= 0 && index < currentVarietyImages.length) {
                currentImageIndex = index;
                
                // Update main image
                document.getElementById('mainProductImage').src = currentVarietyImages[index];
                
                // Update counter
                const counter = document.getElementById('currentImageIndex');
                if (counter) {
                    counter.textContent = index + 1;
                }
                
                // Reset zoom when changing images
                resetZoom();
            }
        }

        function changeImage(direction) {
            const newIndex = currentImageIndex + direction;
            if (newIndex >= 0 && newIndex < currentVarietyImages.length) {
                showImage(newIndex);
            } else if (newIndex < 0) {
                showImage(currentVarietyImages.length - 1); // Go to last image
            } else if (newIndex >= currentVarietyImages.length) {
                showImage(0); // Go to first image
            }
        }

        // Zoom functions
        function zoomIn() {
            if (currentZoom < maxZoom) {
                currentZoom = Math.min(currentZoom + zoomStep, maxZoom);
                updateImageTransform();
                updateZoomButtons();
            }
        }

        function zoomOut() {
            if (currentZoom > minZoom) {
                currentZoom = Math.max(currentZoom - zoomStep, minZoom);
                updateImageTransform();
                updateZoomButtons();
                
                // Reset position when zooming out to minimum
                if (currentZoom === minZoom) {
                    translateX = 0;
                    translateY = 0;
                }
            }
        }

        function resetZoom() {
            currentZoom = minZoom;
            translateX = 0;
            translateY = 0;
            updateImageTransform();
            updateZoomButtons();
        }

        function updateImageTransform() {
            const image = document.getElementById('mainProductImage');
            image.style.transform = `scale(${currentZoom}) translate(${translateX}px, ${translateY}px)`;
        }

        function updateZoomButtons() {
            const zoomInBtn = document.getElementById('zoomInBtn');
            const zoomOutBtn = document.getElementById('zoomOutBtn');
            const resetBtn = document.getElementById('resetZoomBtn');
            
            zoomInBtn.disabled = currentZoom >= maxZoom;
            zoomOutBtn.disabled = currentZoom <= minZoom;
            resetBtn.disabled = currentZoom === minZoom && translateX === 0 && translateY === 0;
        }

        // Mouse wheel zoom
        function handleWheel(e) {
            e.preventDefault();
            if (e.deltaY < 0) {
                zoomIn();
            } else {
                zoomOut();
            }
        }

        // Touch and mouse drag functionality
        function startDrag(e) {
            if (currentZoom <= minZoom) return;
            
            isDragging = true;
            const image = document.getElementById('mainProductImage');
            image.style.cursor = 'grabbing';
            
            if (e.type === 'mousedown') {
                startX = e.clientX - translateX;
                startY = e.clientY - translateY;
                e.preventDefault();
            } else if (e.type === 'touchstart') {
                startX = e.touches[0].clientX - translateX;
                startY = e.touches[0].clientY - translateY;
            }
        }

        function drag(e) {
            if (!isDragging || currentZoom <= minZoom) return;
            
            let clientX, clientY;
            if (e.type === 'mousemove') {
                clientX = e.clientX;
                clientY = e.clientY;
                e.preventDefault();
            } else if (e.type === 'touchmove') {
                clientX = e.touches[0].clientX;
                clientY = e.touches[0].clientY;
                e.preventDefault();
            }
            
            const newTranslateX = clientX - startX;
            const newTranslateY = clientY - startY;
            
            // Limit drag within reasonable bounds
            const maxTranslate = 100 * (currentZoom - 1);
            translateX = Math.max(-maxTranslate, Math.min(maxTranslate, newTranslateX));
            translateY = Math.max(-maxTranslate, Math.min(maxTranslate, newTranslateY));
            
            updateImageTransform();
        }

        function endDrag() {
            isDragging = false;
            const image = document.getElementById('mainProductImage');
            image.style.cursor = currentZoom > minZoom ? 'grab' : 'grab';
        }

        // Initialize zoom functionality
        document.addEventListener('DOMContentLoaded', function() {
            const image = document.getElementById('mainProductImage');
            const container = document.querySelector('.image-container');
            
            // Mouse events
            image.addEventListener('mousedown', startDrag);
            document.addEventListener('mousemove', drag);
            document.addEventListener('mouseup', endDrag);
            
            // Touch events
            image.addEventListener('touchstart', startDrag);
            document.addEventListener('touchmove', drag, { passive: false });
            document.addEventListener('touchend', endDrag);
            
            // Wheel zoom
            container.addEventListener('wheel', handleWheel, { passive: false });
            
            // Initialize button states
            updateZoomButtons();
            
            // Initialize navigation visibility
            updateNavigationVisibility();
            
            // Initialize with general images if no varieties
            if (!hasVarieties) {
                currentVarietyImages = productImages;
            }
        });

        function updateSizeOptions(varietyName) {
            const sizeSelector = document.getElementById('sizeSelector');
            const varietyData = varietiesData[varietyName];
            
            // Update images for this variety
            updateVarietyImages(varietyName);
            
            if (!varietyData || !varietyData.sizes) {
                sizeSelector.innerHTML = '<p style="color: #888; font-style: italic;">No sizes available for this variety</p>';
                return;
            }
            
            const sizes = ['XXS', 'XS', 'S', 'M', 'XL', 'XXL'];
            let sizeHtml = '';
            let hasAvailableSizes = false;
            
            sizes.forEach(size => {
                if (varietyData.sizes[size] && varietyData.sizes[size] > 0) {
                    hasAvailableSizes = true;
                    sizeHtml += `
                        <div style="display: flex; flex-direction: column; align-items: center; min-width: 54px;">
                            <input type="radio" id="size-${size}" name="size" value="${size}" 
                                   data-max-qty="${varietyData.sizes[size]}" onchange="updateQuantityLimit(${varietyData.sizes[size]})">
                            <label for="size-${size}" class="size-btn" 
                                   style="padding: 8px 12px; border: 2px solid #ddd; border-radius: 4px; cursor: pointer; transition: all 0.3s ease; text-align: center;">
                                ${size}
                            </label>
                            <span style="font-size:0.85em; color:#888; margin-top:3px;">${varietyData.sizes[size]} left</span>
                        </div>
                    `;
                }
            });
            
            if (!hasAvailableSizes) {
                sizeHtml = '<p style="color: #888; font-style: italic;">No sizes available for this variety</p>';
            }
            
            sizeSelector.innerHTML = sizeHtml;
            sizeSelector.style.opacity = '1';
            
            // Reset quantity when variety changes
            updateQuantityLimit(0);
            
            // Add click handlers for size buttons
            document.querySelectorAll('.size-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    // Remove active class from all size buttons
                    document.querySelectorAll('.size-btn').forEach(b => b.classList.remove('active'));
                    // Add active class to clicked button
                    this.classList.add('active');
                });
            });
        }

        function updateVarietyImages(varietyName) {
            const varietyData = varietiesData[varietyName];
            if (!varietyData) return;
            
            const varietyId = varietyData.variety_id.toString();
            let imagesToShow = [];
            
            console.log('Updating images for variety:', varietyName, 'ID:', varietyId);
            console.log('Available variety images:', varietyImages);
            
            // First, try to get images specific to this variety
            if (varietyImages[varietyId] && varietyImages[varietyId].length > 0) {
                imagesToShow = varietyImages[varietyId].map(img => img.image_url);
                console.log('Found specific images for variety:', imagesToShow);
            }
            
            // If no specific images, fall back to general images
            if (imagesToShow.length === 0 && varietyImages['general']) {
                imagesToShow = varietyImages['general'].map(img => img.image_url);
                console.log('Using general images:', imagesToShow);
            }
            
            // If still no images, use all product images
            if (imagesToShow.length === 0) {
                imagesToShow = productImages;
                console.log('Using all product images:', imagesToShow);
            }
            
            // Update current variety images
            currentVarietyImages = imagesToShow;
            currentImageIndex = 0;
            
            // Show the first image of this variety with transition
            showImageWithTransition(0);
            
            // Update navigation visibility
            updateNavigationVisibility();
        }

        function showImageWithTransition(index) {
            const imageElement = document.getElementById('mainProductImage');
            
            // Add loading class for smooth transition
            imageElement.classList.add('image-loading');
            
            setTimeout(() => {
                showImage(index);
                imageElement.classList.remove('image-loading');
            }, 150);
        }

        function updateNavigationVisibility() {
            const prevBtn = document.querySelector('.gallery-nav.prev');
            const nextBtn = document.querySelector('.gallery-nav.next');
            
            if (prevBtn && nextBtn) {
                if (currentVarietyImages.length <= 1) {
                    prevBtn.style.display = 'none';
                    nextBtn.style.display = 'none';
                } else {
                    prevBtn.style.display = 'block';
                    nextBtn.style.display = 'block';
                }
            }
        }

        function updateQuantityLimit(maxQty) {
            const quantityInput = document.getElementById('quantity');
            const maxQuantityText = document.getElementById('maxQuantityText');
            
            if (maxQty > 0) {
                quantityInput.max = maxQty;
                quantityInput.value = Math.min(quantityInput.value, maxQty);
                maxQuantityText.textContent = `Max: ${maxQty}`;
                quantityInput.disabled = false;
            } else {
                quantityInput.max = 1;
                quantityInput.value = 1;
                maxQuantityText.textContent = 'Max: 1';
                quantityInput.disabled = true;
            }
        }

        // Keyboard navigation
        document.addEventListener('keydown', function(e) {
            if (e.key === 'ArrowLeft') {
                changeImage(-1);
            } else if (e.key === 'ArrowRight') {
                changeImage(1);
            }
        });

        // Form validation
        document.getElementById('addToCartForm').addEventListener('submit', function(e) {
            let isValid = true;
            
            if (hasVarieties) {
                // Check if variety is selected via hidden input
                const selectedVariety = document.getElementById('selectedVariety');
                if (!selectedVariety || !selectedVariety.value.trim()) {
                    document.getElementById('varietyError').style.display = 'block';
                    isValid = false;
                } else {
                    document.getElementById('varietyError').style.display = 'none';
                }
            }
            
            // Check if size is selected
            const sizeSelected = document.querySelector('input[name="size"]:checked');
            if (!sizeSelected) {
                document.getElementById('sizeError').style.display = 'block';
                isValid = false;
            } else {
                document.getElementById('sizeError').style.display = 'none';
            }
            
            if (!isValid) {
                e.preventDefault();
            }
        });

        // Add variety button styling and logic (button-only, no radios)
        document.addEventListener('DOMContentLoaded', function() {
            const hiddenVariety = document.getElementById('selectedVariety');
            const hiddenVarietyId = document.getElementById('selectedVarietyId');

            // Style and behavior for variety buttons
            document.querySelectorAll('.variety-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    // Remove active class from all variety buttons
                    document.querySelectorAll('.variety-btn').forEach(b => {
                        b.style.backgroundColor = '';
                        b.style.borderColor = '#ddd';
                        b.style.color = '';
                        b.classList.remove('active');
                    });
                    // Add active style to clicked button
                    this.style.backgroundColor = '#b0302f';
                    this.style.borderColor = '#b0302f';
                    this.style.color = 'white';
                    this.classList.add('active');

                    // Update hidden inputs
                    const vName = this.getAttribute('data-variety-name');
                    const vId = this.getAttribute('data-variety-id');
                    if (hiddenVariety) hiddenVariety.value = vName || '';
                    if (hiddenVarietyId) hiddenVarietyId.value = vId || '';

                    // Hide error if shown
                    const vErr = document.getElementById('varietyError');
                    if (vErr) vErr.style.display = 'none';

                    // Update sizes and images for selected variety
                    updateSizeOptions(vName);
                });
            });

            // Add hover effects
            document.querySelectorAll('.variety-btn, .size-btn').forEach(btn => {
                btn.addEventListener('mouseenter', function() {
                    if (!this.classList.contains('active') && this.style.backgroundColor !== 'rgb(176, 48, 47)') {
                        this.style.borderColor = '#b0302f';
                    }
                });
                btn.addEventListener('mouseleave', function() {
                    if (!this.classList.contains('active') && this.style.backgroundColor !== 'rgb(176, 48, 47)') {
                        this.style.borderColor = '#ddd';
                    }
                });
            });
        });

        // Categories Dropdown Functionality
        document.addEventListener('DOMContentLoaded', function() {
            // Handle main Categories dropdown
            const dropdown = document.querySelector('.dropdown');
            const dropdownBtn = document.querySelector('.dropdown-btn');
            const dropdownContent = document.querySelector('.dropdown-content');
            
            if (!dropdown || !dropdownBtn || !dropdownContent) {
                console.error('Dropdown elements not found');
                return;
            }
            
            // Toggle main dropdown on click
            dropdownBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                
                const isExpanded = dropdownBtn.getAttribute('aria-expanded') === 'true';
                dropdownBtn.setAttribute('aria-expanded', !isExpanded);
                
                if (!isExpanded) {
                    dropdown.classList.add('active');
                    
                    // Get the button's position relative to the viewport
                    const buttonRect = dropdownBtn.getBoundingClientRect();
                    
                    // Position the dropdown using fixed positioning
                    dropdownContent.style.opacity = '1';
                    dropdownContent.style.visibility = 'visible';
                    dropdownContent.style.transform = 'translateY(0)';
                    dropdownContent.style.pointerEvents = 'auto';
                    dropdownContent.style.display = 'block';
                    dropdownContent.style.position = 'fixed';
                    dropdownContent.style.top = (buttonRect.bottom + 5) + 'px';
                    dropdownContent.style.left = buttonRect.left + 'px';
                    dropdownContent.style.backgroundColor = 'white';
                    dropdownContent.style.border = '1px solid rgba(176, 48, 47, 0.1)';
                    dropdownContent.style.borderRadius = '12px';
                    dropdownContent.style.boxShadow = '0 10px 40px rgba(0, 0, 0, 0.15)';
                    dropdownContent.style.zIndex = '999999';
                    dropdownContent.style.width = '300px';
                    dropdownContent.style.maxHeight = '400px';
                    dropdownContent.style.overflowY = 'auto';
                } else {
                    dropdown.classList.remove('active');
                    dropdownContent.style.opacity = '0';
                    dropdownContent.style.visibility = 'hidden';
                    dropdownContent.style.transform = 'translateY(-10px)';
                    dropdownContent.style.pointerEvents = 'none';
                    closeAllSubcategories();
                }
            });
            
            // Handle subcategory expand buttons
            const expandBtns = document.querySelectorAll('.expand-btn');
            
            expandBtns.forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    
                    const parentId = btn.getAttribute('data-parent');
                    const subcategoriesDiv = document.getElementById('sub-' + parentId);
                    
                    if (subcategoriesDiv) {
                        const isExpanded = subcategoriesDiv.classList.contains('show');
                        closeAllSubcategories();
                        
                        if (!isExpanded) {
                            subcategoriesDiv.classList.add('show');
                            btn.classList.add('expanded');
                        }
                    }
                });
            });
            
            // Handle hover on parent categories to show subcategories
            const parentCategoryItems = document.querySelectorAll('.parent-category-item');
            
            parentCategoryItems.forEach(function(parentItem) {
                const parentHeader = parentItem.querySelector('.parent-category-header');
                const subcategoriesDiv = parentItem.querySelector('.subcategories');
                const expandBtn = parentItem.querySelector('.expand-btn');
                
                if (parentHeader && subcategoriesDiv) {
                    parentItem.addEventListener('mouseenter', function() {
                        closeAllSubcategories();
                        subcategoriesDiv.classList.add('show');
                        if (expandBtn) {
                            expandBtn.classList.add('expanded');
                        }
                    });
                    
                    subcategoriesDiv.addEventListener('mouseenter', function() {
                        subcategoriesDiv.classList.add('show');
                        if (expandBtn) {
                            expandBtn.classList.add('expanded');
                        }
                    });
                    
                    parentItem.addEventListener('mouseleave', function() {
                        setTimeout(function() {
                            if (!parentItem.matches(':hover')) {
                                subcategoriesDiv.classList.remove('show');
                                if (expandBtn) {
                                    expandBtn.classList.remove('expanded');
                                }
                            }
                        }, 100);
                    });
                }
            });
            
            // Function to close all subcategories
            function closeAllSubcategories() {
                const allSubcategories = document.querySelectorAll('.subcategories');
                const allExpandBtns = document.querySelectorAll('.expand-btn');
                
                allSubcategories.forEach(function(sub) {
                    sub.classList.remove('show');
                });
                
                allExpandBtns.forEach(function(btn) {
                    btn.classList.remove('expanded');
                });
            }
            
            // Close dropdown when clicking outside
            document.addEventListener('click', function(e) {
                if (!dropdown.contains(e.target)) {
                    dropdownBtn.setAttribute('aria-expanded', 'false');
                    dropdown.classList.remove('active');
                    dropdownContent.style.opacity = '0';
                    dropdownContent.style.visibility = 'hidden';
                    dropdownContent.style.transform = 'translateY(-10px)';
                    dropdownContent.style.pointerEvents = 'none';
                    closeAllSubcategories();
                }
            });
            
            // Prevent dropdown from closing when clicking inside
            dropdownContent.addEventListener('click', function(e) {
                e.stopPropagation();
            });
            
            // Handle mobile touch events
            const navContainer = document.querySelector('.nav-container');
            if (navContainer) {
                navContainer.addEventListener('touchstart', function() {
                    this.classList.add('touching');
                });
                
                navContainer.addEventListener('touchmove', function() {
                    this.classList.remove('touching');
                });
                
                navContainer.addEventListener('scroll', function() {
                    if (dropdownBtn.getAttribute('aria-expanded') === 'true') {
                        dropdownBtn.setAttribute('aria-expanded', 'false');
                        dropdown.classList.remove('active');
                        dropdownContent.style.opacity = '0';
                        dropdownContent.style.visibility = 'hidden';
                        dropdownContent.style.transform = 'translateY(-10px)';
                        dropdownContent.style.pointerEvents = 'none';
                        closeAllSubcategories();
                    }
                });
            }
            
            // Reposition dropdown on window resize
            window.addEventListener('resize', function() {
                if (dropdownBtn.getAttribute('aria-expanded') === 'true') {
                    const buttonRect = dropdownBtn.getBoundingClientRect();
                    dropdownContent.style.top = (buttonRect.bottom + 5) + 'px';
                    dropdownContent.style.left = buttonRect.left + 'px';
                }
            });
        });
    </script>
</body>
</html>