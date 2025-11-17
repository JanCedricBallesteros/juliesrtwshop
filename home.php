﻿<?php
// Start output buffering early to avoid "headers already sent" on shared hosting
if (!headers_sent()) { ob_start(); }
error_reporting(E_ALL);
ini_set('display_errors', 1);
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";
// Debug information
echo "<!--Debug: Starting execution-->";

// Simple mobile detection
$isMobile = false;
if (isset($_SERVER['HTTP_USER_AGENT'])) {
    $userAgent = $_SERVER['HTTP_USER_AGENT'];
    $isMobile = preg_match('/(Mobile|Android|iPhone|iPad|iPod|BlackBerry|Windows Phone)/i', $userAgent);
}

// Check if the user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$username = $isLoggedIn ? $_SESSION['username'] : null;

// Get cart item count
$cartCount = 0;
if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
    $cartCount = count($_SESSION['cart']);
}

# Check for image search results
$isImageSearch = isset($_GET['search_type']) && $_GET['search_type'] === 'image';
$imageSearchResults = [];
$imageSearchTotal = 0;

if ($isImageSearch && isset($_SESSION['image_search_results'])) {
    $imageSearchResults = $_SESSION['image_search_results'];
    $imageSearchTotal = $_SESSION['image_search_total'] ?? 0;
    // Don't clear the session data immediately - keep it for navigation
}

// Sorting, Category, and Search
$sortOption = $_GET['sort'] ?? 'price_high_low';
$categoryId = isset($_GET['category']) && is_numeric($_GET['category']) ? $_GET['category'] : null;
// Active state flags for secondary nav
$isLatestActive = (isset($_GET['sort']) && $_GET['sort'] === 'latest' && empty($categoryId));
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : null;

// Build query - Skip database query if showing image search results
if ($isImageSearch && !empty($imageSearchResults)) {
    // Use image search results instead of database query
    $result = null;
} else {
    // Regular search/filter logic
    // Build a tolerant, tokenized search filter that's "relative but not too specific".
    // Split search terms into tokens and require each token to match name OR description OR tags.
    $searchFilter = '';
    $relevanceSelect = '';
    $searchTermTrim = trim($searchTerm ?? '');
    if (!empty($searchTermTrim)) {
        // Normalize spaces and escape
        $termEscaped = $conn->real_escape_string(preg_replace('/\s+/', ' ', $searchTermTrim));
        $tokens = preg_split('/\s+/', $termEscaped);
        $tokenConds = [];
        $scoreParts = [];
        foreach ($tokens as $t) {
            if ($t === '') continue;
            $like = "%" . $t . "%";
            // require each token somewhere (AND between tokens) but allow it in multiple fields
            // Use ai_tags (actual column) instead of deprecated/incorrect 'tags'
            $tokenConds[] = "(name LIKE '" . $conn->real_escape_string($like) . "' OR description LIKE '" . $conn->real_escape_string($like) . "' OR ai_tags LIKE '" . $conn->real_escape_string($like) . "')";
            // simple scoring: name matches are worth more, description and ai_tags less
            $scoreParts[] = "(CASE WHEN name LIKE '" . $conn->real_escape_string($like) . "' THEN 5 WHEN description LIKE '" . $conn->real_escape_string($like) . "' THEN 2 WHEN ai_tags LIKE '" . $conn->real_escape_string($like) . "' THEN 1 ELSE 0 END)";
        }
        if (count($tokenConds) > 0) {
            $searchFilter = 'AND (' . implode(' AND ', $tokenConds) . ')';
            $relevanceSelect = ', (' . implode(' + ', $scoreParts) . ') AS relevance_score';
        }
    }

    // Function to recursively get all descendant category IDs
    function getAllDescendantCategoryIds($conn, $parentId) {
        $categoryIds = [$parentId];
        
        $childQuery = "SELECT category_id FROM categories WHERE parent_id = ?";
        $stmt = $conn->prepare($childQuery);
        $stmt->bind_param("i", $parentId);
        $stmt->execute();
        $childResult = $stmt->get_result();
        
        while ($childRow = $childResult->fetch_assoc()) {
            $childIds = getAllDescendantCategoryIds($conn, $childRow['category_id']);
            $categoryIds = array_merge($categoryIds, $childIds);
        }
        
        return $categoryIds;
    }

    // Fetch all descendant category IDs for the selected category (unlimited nesting)
    if ($categoryId) {
        $childCategoryIds = getAllDescendantCategoryIds($conn, $categoryId);
        $categoryFilter = "WHERE category_id IN (" . implode(",", $childCategoryIds) . ") $searchFilter";
    } else {
        $categoryFilter = $searchFilter ? "WHERE 1=1 $searchFilter" : "";
    }

    // Add conditions to exclude products with 0 stock
    $stockFilter = "stock > 0";

    // Combine filters properly
    $filter = $categoryFilter ? 
        "$categoryFilter AND $stockFilter" : 
        "WHERE $stockFilter";

    // Build product query. If search is active, include relevance_score and order by it first.
    switch ($sortOption) {
        case 'price_low_high':
            $orderClause = 'price ASC';
            break;
        case 'latest':
            $orderClause = 'created_at DESC';
            break;
        case 'price_high_low':
        default:
            $orderClause = 'price DESC';
            break;
    }

    // If products table has is_archived column, ensure only active (non-archived) products show to customers
    $archivedExists = false;
    $colCheckFront = $conn->query("SHOW COLUMNS FROM products LIKE 'is_archived'");
    if ($colCheckFront && $colCheckFront->num_rows > 0) { $archivedExists = true; }
    if ($colCheckFront) { $colCheckFront->close(); }

    // Inject archived filter safely
    $archiveCondition = $archivedExists ? (strpos($filter, 'WHERE') !== false ? ' AND is_archived = 0' : 'WHERE is_archived = 0') : '';
    $finalFilter = $filter . $archiveCondition;

    if (!empty($relevanceSelect)) {
        // When search is active, select relevance and order by it first, then fall back to chosen sort
        $query = "SELECT * $relevanceSelect FROM products $finalFilter ORDER BY relevance_score DESC, $orderClause";
    } else {
        $query = "SELECT * FROM products $finalFilter ORDER BY $orderClause";
    }

    $result = $conn->query($query);
}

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
    <title>Julie's RTW Shop - Quality Ready-to-Wear Fashion</title>
    <meta name="description" content="Discover quality ready-to-wear fashion at Julie's RTW Shop. Browse our collection of trendy clothing and accessories.">
    <meta name="keywords" content="ready to wear, fashion, clothing, RTW, Julie's shop">
    <!-- Cache-busted stylesheet to ensure latest product-name visibility fix loads -->
    <link rel="stylesheet" href="assets/css/styles.css?v=40">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- No extra JS files - inline only -->
    <script src="assets/js/home.js?v=7" defer></script>
    <style>
        /* Shopee-style Loading Screen */
        #loading-screen {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: linear-gradient(135deg, #b0302f 0%, #8b2635 100%);
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            z-index: 999999;
            transition: opacity 0.5s ease, visibility 0.5s ease;
            opacity: 0;
            visibility: hidden;
        }
        
        #loading-screen.hidden {
            opacity: 0;
            visibility: hidden;
        }
        
        .loading-logo {
            width: 150px;
            height: 150px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 30px;
            animation: pulse 1.5s ease-in-out infinite;
        }
        
        .loading-logo img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            filter: drop-shadow(0 4px 8px rgba(0, 0, 0, 0.3));
        }
        
        @keyframes pulse {
            0%, 100% {
                transform: scale(1);
            }
            50% {
                transform: scale(1.05);
            }
        }
        
        .loading-dots {
            display: flex;
            gap: 12px;
            margin-bottom: 20px;
        }
        
        .loading-dot {
            width: 12px;
            height: 12px;
            background: white;
            border-radius: 50%;
            animation: bounce 1.4s ease-in-out infinite;
        }
        
        .loading-dot:nth-child(1) {
            animation-delay: 0s;
        }
        
        .loading-dot:nth-child(2) {
            animation-delay: 0.2s;
        }
        
        .loading-dot:nth-child(3) {
            animation-delay: 0.4s;
        }
        
        @keyframes bounce {
            0%, 80%, 100% {
                transform: translateY(0);
                opacity: 0.7;
            }
            40% {
                transform: translateY(-20px);
                opacity: 1;
            }
        }
        
        .loading-text {
            color: white;
            font-size: 16px;
            font-weight: 500;
            letter-spacing: 1px;
            opacity: 0.9;
        }
    </style>
    </head>
<body>
    <!-- Shopee-style Loading Screen -->
    <div id="loading-screen">
        <div class="loading-logo">
            <img src="assets/icons/logo.png" alt="Julie's RTW Shop">
        </div>
        <div class="loading-dots">
            <div class="loading-dot"></div>
            <div class="loading-dot"></div>
            <div class="loading-dot"></div>
        </div>
        <div class="loading-text">Loading...</div>
    </div>

    <?php $searchTerm = $searchTerm ?? ($searchTerm ?? ''); include 'includes/navbar.php'; ?>

    <!-- Secondary Navigation Bar -->
    <nav class="secondary-nav">
        <div class="nav-container">
            <!-- Categories Dropdown -->
            <div class="nav-item dropdown">
                <!-- Removed conditional 'active' class so Categories button styling stays consistent regardless of selected filter -->
                <button class="nav-btn dropdown-btn" aria-expanded="false" data-filter-active="<?= $categoryId ? 'true' : 'false' ?>">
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
                <a href="home.php?sort=latest" class="nav-btn <?= $isLatestActive ? 'active' : '' ?>">Latest</a>
            </div>

            <!-- Parent Categories -->
            <?php if (!empty($parentCategories)): ?>
                <?php foreach ($parentCategories as $parent): ?>
                    <?php if (isset($parent['category_id']) && isset($parent['category_name'])): ?>
                        <div class="nav-item">
                            <a href="home.php?category=<?= htmlspecialchars($parent['category_id']) ?>" class="nav-btn <?= ($categoryId && intval($categoryId) === intval($parent['category_id'])) ? 'active' : '' ?>">
                                <?= htmlspecialchars($parent['category_name']) ?>
                            </a>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </nav>

    <main>
        <section class="latest">
            <div class="products-header">
                <?php if ($isImageSearch): ?>
                    <h2>Image Search Results (<?= $imageSearchTotal ?> found)</h2>
                    <div class="search-actions">
                        <a href="clear_image_search.php" class="clear-search">✕ Clear Search</a>
                    </div>
                <?php else: ?>
                    <h2>Products</h2>
                    <div class="sort-container">
                        <label for="sort-products">Sort by:</label>
                        <select id="sort-products">
                            <option value="latest" <?= $sortOption === 'latest' ? 'selected' : '' ?>>Latest Products</option>
                            <option value="price_high_low" <?= $sortOption === 'price_high_low' ? 'selected' : '' ?>>Price: High to Low</option>
                            <option value="price_low_high" <?= $sortOption === 'price_low_high' ? 'selected' : '' ?>>Price: Low to High</option>
                        </select>
                    </div>
                <?php endif; ?>
            </div>
            <div class="product-container">
                <?php if ($isImageSearch): ?>
                    <?php if (empty($imageSearchResults)): ?>
                        <div class="no-products">No similar products found for your image.</div>
                    <?php else: ?>
                        <?php foreach ($imageSearchResults as $product): ?>
                            <a href="viewproduct.php?id=<?= $product['product_id'] ?>" class="product-link">
                                <div class="product" tabindex="0">
                                    <img src="<?= htmlspecialchars(!empty($product['image_url']) ? $product['image_url'] : 'assets/images/default.png') ?>"
                                         alt="<?= htmlspecialchars($product['name']) ?>"
                                         onerror="this.onerror=null;this.src='assets/images/default.png';">
                                    <p class="product-name"><?= htmlspecialchars($product['name']) ?></p>
                                    <p class="product-price">₱<?= number_format($product['price'], 2) ?></p>
                                    <?php if (isset($product['stock'])): ?>
                                        <p class="product-stock">Stock: <?= (int)$product['stock'] ?> left</p>
                                    <?php endif; ?>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($result && $result->num_rows === 0): ?>
                        <div class="no-products">No products found.</div>
                    <?php endif; ?>
                    <?php if ($result): ?>
                        <?php while ($row = $result->fetch_assoc()): ?>
                            <a href="viewproduct.php?id=<?= $row['product_id'] ?>" class="product-link">
                                <div class="product" tabindex="0">
                             <img src="<?= htmlspecialchars(!empty($row['image_url']) ? $row['image_url'] : 'assets/images/default.png') ?>"
                                 alt="<?= htmlspecialchars($row['name']) ?>"
                                 onerror="this.onerror=null;this.src='assets/images/default.png';">
                                    <p class="product-name"><?= htmlspecialchars($row['name']) ?></p>
                                    <p class="product-price">₱<?= number_format($row['price'], 2) ?></p>
                                    <p class="product-stock">Stock: <?= $row['stock'] ?> left</p>
                                </div>
                            </a>
                        <?php endwhile; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
        <button class="image-search-btn" aria-label="Search by Image" title="Search by Image" onclick="openImageSearchModal();">
            <img src="assets/icons/camera.png" alt="Search by Image">
            <span>Search by Image</span>
        </button>
        <?php if ($isLoggedIn): ?>
            <button class="help-btn" aria-label="Help / Message Admin">
                <img src="assets/icons/chat.png" alt="Chat">
            </button>
            <div id="chat-popup" class="chat-popup">
                <div class="chat-header">
                    <span>Message Admin</span>
                    <button class="close-chat" aria-label="Close chat">&times;</button>
                </div>
                <div class="chat-messages" id="chat-messages"></div>
                <form id="chat-form" autocomplete="off">
                    <input type="text" id="chat-input" name="message" placeholder="Type a message..." required autocomplete="off" />
                    <button type="submit">Send</button>
                </form>
            </div>
        <?php endif; ?>
        
        <!-- Image Search Modal -->
        <div id="image-search-modal" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.7); z-index: 99999;">
            <div style="background: white; border-radius: 15px; width: 90%; max-width: 800px; max-height: 90vh; overflow: hidden; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.3);">
                <div style="display: flex; justify-content: space-between; align-items: center; padding: 20px 25px; border-bottom: 1px solid #eee; background: linear-gradient(135deg, #b0302f 0%, #8b2635 100%); color: white; border-radius: 15px 15px 0 0;">
                    <h2 style="margin: 0; font-size: 24px; font-weight: 600;">Search by Image</h2>
                    <button onclick="document.getElementById('image-search-modal').style.display='none'; document.body.style.overflow='auto';" style="background: none; border: none; color: white; font-size: 28px; cursor: pointer; padding: 0; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 50%;" onmouseover="this.style.backgroundColor='rgba(255,255,255,0.2)'" onmouseout="this.style.backgroundColor='transparent'">&times;</button>
                </div>
                <div style="padding: 25px; max-height: calc(90vh - 80px); overflow-y: auto; scrollbar-width: none; -ms-overflow-style: none;">
                    <style>
                        .modal-body::-webkit-scrollbar { display: none; }
                    </style>
                    <p style="margin-top: 0; margin-bottom: 20px; color: #666; font-size: 16px;">Upload a photo to find similar products in our store</p>
                    
                    <form id="imageSearchForm" method="POST" action="search_by_image_process.php" enctype="multipart/form-data" onsubmit="return false;">
                        <div id="uploadArea" onclick="console.log('HTML onclick triggered'); document.getElementById('imageInput').click();" style="border: 3px dashed #ddd; border-radius: 10px; padding: 40px; text-align: center; cursor: pointer; transition: all 0.3s ease; margin: 20px 0; background: #fafafa;" onmouseover="this.style.borderColor='#b0302f'; this.style.backgroundColor='#f8f9fa';" onmouseout="this.style.borderColor='#ddd'; this.style.backgroundColor='#fafafa';">
                            <div style="margin-bottom: 15px;">
                                <img src="assets/icons/image_icon.png" alt="Upload Image" style="width: 48px; height: 48px; filter: brightness(0) saturate(100%) invert(23%) sepia(80%) saturate(3520%) hue-rotate(348deg) brightness(90%) contrast(90%);">
                            </div>
                            <div style="font-size: 18px; color: #666; margin-bottom: 10px; font-weight: 500;">Drag & drop an image here or click to browse</div>
                            <div style="font-size: 14px; color: #999;">Supported formats: JPG, PNG, GIF | Max size: 5MB</div>
                        </div>
                        
                        <input type="file" id="imageInput" name="search_image" accept="image/*" onchange="console.log('File selected via HTML:', this.files); if(this.files.length > 0) showPreview(this.files[0]);" style="display: none;">
                        
                        <div id="previewContainer" style="margin: 20px 0; text-align: center; display: none;">
                            <img id="previewImage" style="max-width: 300px; max-height: 300px; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.15); border: 2px solid #eee;" alt="Preview">
                            <br><br>
                            <button type="button" id="searchBtn" onclick="submitImageSearch();" style="background: linear-gradient(135deg, #b0302f 0%, #8b2635 100%); color: white; padding: 12px 30px; border: none; border-radius: 25px; font-size: 16px; cursor: pointer; font-weight: 500; margin: 10px 5px;" onmouseover="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 6px 16px rgba(176, 48, 47, 0.3)';" onmouseout="this.style.transform='translateY(0)'; this.style.boxShadow='none';">
                                Find Similar Products
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </main>
    
    <script>
        // Only show loading screen if page takes longer than 500ms to load
        const loadingScreen = document.getElementById('loading-screen');
        let loadingVisible = false;
        
        // Show loading screen after 500ms if still loading
        const showLoadingTimer = setTimeout(function() {
            if (loadingScreen) {
                loadingScreen.style.opacity = '1';
                loadingScreen.style.visibility = 'visible';
                loadingVisible = true;
            }
        }, 500);
        
        // Hide loading screen when page is fully loaded
        window.addEventListener('load', function() {
            clearTimeout(showLoadingTimer); // Cancel showing if page loaded fast
            
            if (loadingScreen) {
                if (loadingVisible) {
                    // Was shown, so fade it out
                    loadingScreen.classList.add('hidden');
                    setTimeout(function() {
                        loadingScreen.remove();
                    }, 500);
                } else {
                    // Never shown, remove immediately
                    loadingScreen.remove();
                }
            }
        });
        
        // Test function to see if JavaScript is working
        console.log('JavaScript loaded successfully');
        
        // Mobile search toggle function
        function toggleMobileSearch() {
            const searchModal = document.getElementById('mobile-search-modal');
            if (searchModal) {
                searchModal.classList.add('show');
                document.body.style.overflow = 'hidden';
                // Focus on the search input and sync with desktop search
                setTimeout(() => {
                    const searchInput = document.getElementById('mobile-search-input');
                    const desktopSearchBox = document.querySelector('.search-box');
                    if (searchInput && desktopSearchBox) {
                        // Sync mobile input with desktop search value
                        searchInput.value = desktopSearchBox.value;
                        searchInput.focus();
                    }
                }, 100);
            }
        }
        
        function closeMobileSearch() {
            const searchModal = document.getElementById('mobile-search-modal');
            if (searchModal) {
                searchModal.classList.remove('show');
                document.body.style.overflow = 'auto';
            }
        }
        
        function submitMobileSearch() {
            const searchInput = document.getElementById('mobile-search-input');
            const searchTerm = searchInput.value.trim();
            if (searchTerm !== '') {
                // Also update the desktop search box for live search sync
                const desktopSearchBox = document.querySelector('.search-box');
                if (desktopSearchBox) {
                    desktopSearchBox.value = searchTerm;
                    // Trigger the input event to activate live search
                    desktopSearchBox.dispatchEvent(new Event('input', { bubbles: true }));
                }
                // Close mobile search overlay
                closeMobileSearch();
                // Navigate to search results as fallback
                window.location.href = `home.php?search=${encodeURIComponent(searchTerm)}`;
            }
        }
        
        // Handle enter key in mobile search
        function handleMobileSearchKeyPress(event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                submitMobileSearch();
            }
        }
        
        // Sync mobile search input with live search in real-time
        function setupMobileSearchSync() {
            const mobileSearchInput = document.getElementById('mobile-search-input');
            const desktopSearchBox = document.querySelector('.search-box');
            
            if (mobileSearchInput && desktopSearchBox) {
                mobileSearchInput.addEventListener('input', function() {
                    // Sync desktop search box value
                    desktopSearchBox.value = this.value;
                    // Trigger live search
                    desktopSearchBox.dispatchEvent(new Event('input', { bubbles: true }));
                });
            }
        }
        
        // Initialize mobile search sync when DOM is ready
        document.addEventListener('DOMContentLoaded', function() {
            setupMobileSearchSync();
        });
        
        // Close mobile search when clicking outside
        document.addEventListener('DOMContentLoaded', function() {
            const searchModal = document.getElementById('mobile-search-modal');
            if (searchModal) {
                searchModal.addEventListener('click', function(event) {
                    if (event.target === searchModal) {
                        closeMobileSearch();
                    }
                });
            }
        });
        
        // Simple modal functions that work
        function openImageSearchModal() {
            console.log('Opening image search modal');
            var modal = document.getElementById('image-search-modal');
            if (modal) {
                modal.style.display = 'flex';
                modal.style.justifyContent = 'center';
                modal.style.alignItems = 'center';
                document.body.style.overflow = 'hidden';
                console.log('Modal opened, now setting up upload handlers');
                
                // Immediate setup without timeout
                var uploadArea = document.getElementById('uploadArea');
                var imageInput = document.getElementById('imageInput');
                var searchForm = document.getElementById('imageSearchForm');
                
                console.log('Found elements:', uploadArea, imageInput, searchForm);
                
                if (uploadArea && imageInput) {
                    // Clear any existing handlers
                    uploadArea.onclick = null;
                    uploadArea.removeEventListener('click', function(){});
                    
                    // Set simple click handler
                    uploadArea.onclick = function(e) {
                        console.log('UPLOAD AREA CLICKED!');
                        e.preventDefault();
                        e.stopPropagation();
                        imageInput.click();
                        console.log('File input clicked');
                    };
                    
                    // File change handler
                    imageInput.onchange = function(e) {
                        console.log('File selected:', e.target.files);
                        if (e.target.files && e.target.files.length > 0) {
                            showPreview(e.target.files[0]);
                        }
                    };
                    
                    console.log('Upload handlers set successfully');
                } else {
                    console.error('Upload elements not found!');
                }
                
                // Add form submission handler
                if (searchForm) {
                    console.log('Setting up form submission handler');
                    searchForm.onsubmit = function(e) {
                        e.preventDefault();
                        console.log('JavaScript form handler triggered!');
                        
                        if (!imageInput.files || !imageInput.files[0]) {
                            alert('Please select an image first.');
                            return false;
                        }
                        
                        console.log('Submitting file:', imageInput.files[0]);
                        
                        var formData = new FormData();
                        formData.append('search_image', imageInput.files[0]);
                        
                        var searchBtn = document.getElementById('searchBtn');
                        if (searchBtn) {
                            searchBtn.disabled = true;
                            searchBtn.textContent = 'Searching...';
                        }
                        
                        // Submit to search_by_image_process.php
                        var xhr = new XMLHttpRequest();
                        xhr.open('POST', 'search_by_image_process.php', true);
                        
                        xhr.onload = function() {
                            console.log('Response status:', xhr.status);
                            console.log('Response text:', xhr.responseText);
                            
                            if (xhr.status === 200) {
                                try {
                                    var data = JSON.parse(xhr.responseText);
                                    console.log('Parsed data:', data);
                                    if (data.success) {
                                        console.log('Success! Redirecting to:', data.redirect);
                                        closeImageSearchModal();
                                        window.location.href = data.redirect || 'home.php?search_type=image';
                                    } else {
                                        alert('Error: ' + data.error);
                                        if (searchBtn) {
                                            searchBtn.disabled = false;
                                            searchBtn.textContent = 'Find Similar Products';
                                        }
                                    }
                                } catch (error) {
                                    console.log('Parse error:', error);
                                    console.log('Raw response:', xhr.responseText);
                                    alert('Error processing response: ' + error.message);
                                    if (searchBtn) {
                                        searchBtn.disabled = false;
                                        searchBtn.textContent = 'Find Similar Products';
                                    }
                                }
                            } else {
                                console.log('HTTP error:', xhr.status, xhr.statusText);
                                alert('Server error: ' + xhr.status);
                                if (searchBtn) {
                                    searchBtn.disabled = false;
                                    searchBtn.textContent = 'Find Similar Products';
                                }
                            }
                        };
                        
                        console.log('Sending AJAX request...');
                        xhr.send(formData);
                        return false;
                    };
                    console.log('Form handler attached successfully');
                } else {
                    console.error('Search form not found!');
                }
            } else {
                console.error('Modal not found!');
            }
        }

        function closeImageSearchModal() {
            var modal = document.getElementById('image-search-modal');
            if (modal) {
                modal.style.display = 'none';
                document.body.style.overflow = 'auto';
            }
        }

        function setupImageSearchHandlers() {
            console.log('setupImageSearchHandlers called');
            
            var uploadArea = document.getElementById('uploadArea');
            var imageInput = document.getElementById('imageInput');
            var previewImage = document.getElementById('previewImage');
            var previewContainer = document.getElementById('previewContainer');
            var searchForm = document.getElementById('imageSearchForm');
            var searchBtn = document.getElementById('searchBtn');
            
            console.log('Found elements:', {
                uploadArea: !!uploadArea,
                imageInput: !!imageInput,
                previewImage: !!previewImage,
                previewContainer: !!previewContainer,
                searchForm: !!searchForm,
                searchBtn: !!searchBtn
            });
            
            if (!uploadArea) {
                console.error('uploadArea not found!');
                return;
            }
            
            if (!imageInput) {
                console.error('imageInput not found!');
                return;
            }
            
            console.log('Setting up click handler on uploadArea');
            
            // Simple click handler
            uploadArea.onclick = function(e) {
                console.log('Upload area clicked!');
                e.preventDefault();
                imageInput.click();
            };
            
            // Test the click handler immediately
            console.log('Click handler set, uploadArea.onclick:', typeof uploadArea.onclick);
            
            // File change handler
            imageInput.onchange = function(e) {
                console.log('File selected:', e.target.files[0]);
                if (e.target.files.length > 0) {
                    showPreview(e.target.files[0]);
                }
            };
            
            // Drag and drop handlers
            uploadArea.addEventListener('dragover', function(e) {
                e.preventDefault();
                e.stopPropagation();
                e.dataTransfer.dropEffect = 'copy';
                uploadArea.style.borderColor = '#b0302f';
                uploadArea.style.backgroundColor = '#f8f9fa';
            });
            
            uploadArea.addEventListener('dragenter', function(e) {
                e.preventDefault();
                e.stopPropagation();
                console.log('Drag enter detected');
                uploadArea.style.borderColor = '#b0302f';
                uploadArea.style.backgroundColor = '#f8f9fa';
            });
            
            uploadArea.addEventListener('dragleave', function(e) {
                e.preventDefault();
                e.stopPropagation();
                console.log('Drag leave detected');
                uploadArea.style.borderColor = '#ddd';
                uploadArea.style.backgroundColor = '#fafafa';
            });
            
            uploadArea.addEventListener('drop', function(e) {
                e.preventDefault();
                e.stopPropagation();
                uploadArea.style.borderColor = '#ddd';
                uploadArea.style.backgroundColor = '#fafafa';
                
                const files = e.dataTransfer.files;
                if (files.length > 0) {
                    console.log('File dropped:', files[0]);
                    
                    // Validate file type
                    const file = files[0];
                    if (!file.type.startsWith('image/')) {
                        alert('Please drop an image file (JPG, PNG, GIF)');
                        return;
                    }
                    
                    // Validate file size (5MB)
                    if (file.size > 5 * 1024 * 1024) {
                        alert('File size must be less than 5MB');
                        return;
                    }
                    
                    // Create a new FileList and assign it
                    const dt = new DataTransfer();
                    dt.items.add(file);
                    imageInput.files = dt.files;
                    
                    showPreview(file);
                }
            });
            
            // Set cursor style
            uploadArea.style.cursor = 'pointer';
            
            console.log('Handlers attached successfully');
            
            // Form submission handler
            if (searchForm) {
                // Clear existing handler
                searchForm.onsubmit = null;
                
                searchForm.onsubmit = function(e) {
                    e.preventDefault();
                    console.log('Form submitted');
                    
                    if (!imageInput || !imageInput.files[0]) {
                        alert('Please select an image first.');
                        return false;
                    }
                    
                    console.log('Submitting file:', imageInput.files[0]);
                    
                    var formData = new FormData();
                    formData.append('search_image', imageInput.files[0]);
                    
                    // Disable button
                    if (searchBtn) {
                        searchBtn.disabled = true;
                        searchBtn.textContent = 'Searching...';
                    }
                    
                    // Simple fetch request
                    var xhr = new XMLHttpRequest();
                    xhr.open('POST', 'search_by_image_process.php', true);
                    
                    xhr.onload = function() {
                        console.log('Response received:', xhr.responseText);
                        
                        if (xhr.status === 200) {
                            try {
                                var data = JSON.parse(xhr.responseText);
                                if (data.success) {
                                    console.log('Success! Redirecting...');
                                    closeImageSearchModal();
                                    window.location.href = data.redirect || 'home.php?search_type=image';
                                } else {
                                    alert('Error: ' + data.error);
                                    if (searchBtn) {
                                        searchBtn.disabled = false;
                                        searchBtn.textContent = 'ðŸ” Find Similar Products';
                                    }
                                }
                            } catch (error) {
                                console.log('Parse error:', error);
                                alert('Error processing response');
                                if (searchBtn) {
                                    searchBtn.disabled = false;
                                    searchBtn.textContent = 'ðŸ” Find Similar Products';
                                }
                            }
                        } else {
                            alert('Server error: ' + xhr.status);
                            if (searchBtn) {
                                searchBtn.disabled = false;
                                searchBtn.textContent = 'ðŸ” Find Similar Products';
                            }
                        }
                    };
                    
                    xhr.send(formData);
                };
            }
        }
        
        function showPreview(file) {
            console.log('Showing preview for:', file.name);
            var previewImage = document.getElementById('previewImage');
            var previewContainer = document.getElementById('previewContainer');
            
            if (previewImage && previewContainer) {
                var reader = new FileReader();
                reader.onload = function(e) {
                    previewImage.src = e.target.result;
                    previewContainer.style.display = 'block';
                    console.log('Preview shown');
                };
                reader.readAsDataURL(file);
            }
        }
        
        function submitImageSearch() {
            console.log('submitImageSearch called!');
            
            var imageInput = document.getElementById('imageInput');
            var searchBtn = document.getElementById('searchBtn');
            
            if (!imageInput || !imageInput.files || !imageInput.files[0]) {
                alert('Please select an image first.');
                return;
            }
            
            console.log('Submitting file:', imageInput.files[0]);
            
            var formData = new FormData();
            formData.append('search_image', imageInput.files[0]);
            
            if (searchBtn) {
                searchBtn.disabled = true;
                searchBtn.textContent = 'Searching...';
            }
            
            var xhr = new XMLHttpRequest();
            xhr.open('POST', 'search_by_image_process.php', true);
            
            xhr.onload = function() {
                console.log('Response status:', xhr.status);
                console.log('Response text:', xhr.responseText);
                
                if (xhr.status === 200) {
                    try {
                        var data = JSON.parse(xhr.responseText);
                        console.log('Parsed data:', data);
                        if (data.success) {
                            console.log('Success! Redirecting to:', data.redirect);
                            closeImageSearchModal();
                            window.location.href = data.redirect || 'home.php?search_type=image';
                        } else {
                            alert('Error: ' + data.error);
                            if (searchBtn) {
                                searchBtn.disabled = false;
                                searchBtn.textContent = 'Find Similar Products';
                            }
                        }
                    } catch (error) {
                        console.log('Parse error:', error);
                        console.log('Raw response:', xhr.responseText);
                        alert('Error processing response: ' + error.message);
                        if (searchBtn) {
                            searchBtn.disabled = false;
                            searchBtn.textContent = 'Find Similar Products';
                        }
                    }
                } else {
                    console.log('HTTP error:', xhr.status, xhr.statusText);
                    alert('Server error: ' + xhr.status);
                    if (searchBtn) {
                        searchBtn.disabled = false;
                        searchBtn.textContent = 'Find Similar Products';
                    }
                }
            };
            
            console.log('Sending AJAX request...');
            xhr.send(formData);
        }
    </script>
    <script src="assets/js/chat.js?v=3" defer></script>
    
    <!-- Working Dropdown JavaScript - Inline -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            console.log('Loading working dropdown system...');
            
            // Handle sort dropdown changes
            const sortSelect = document.getElementById('sort-products');
            if (sortSelect) {
                sortSelect.addEventListener('change', function() {
                    const selectedSort = this.value;
                    const currentUrl = new URL(window.location);
                    currentUrl.searchParams.set('sort', selectedSort);
                    window.location.href = currentUrl.toString();
                });
            }
            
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
                    dropdownContent.style.top = (buttonRect.bottom + 5) + 'px'; // 5px gap below button
                    dropdownContent.style.left = buttonRect.left + 'px';
                    dropdownContent.style.backgroundColor = 'white';
                    dropdownContent.style.border = '1px solid rgba(176, 48, 47, 0.1)';
                    dropdownContent.style.borderRadius = '12px';
                    dropdownContent.style.boxShadow = '0 10px 40px rgba(0, 0, 0, 0.15)';
                    dropdownContent.style.zIndex = '999999';
                    dropdownContent.style.width = '300px';
                    // Remove height restrictions and scrollbars for flyout design
                    dropdownContent.style.overflow = 'visible';
                    
                    // Reattach event listeners after dropdown is shown
                    setTimeout(function() {
                        attachCategoryEventListeners();
                    }, 100);
                } else {
                    dropdown.classList.remove('active');
                    // Hide dropdown
                    dropdownContent.style.opacity = '0';
                    dropdownContent.style.visibility = 'hidden';
                    dropdownContent.style.transform = 'translateY(-10px)';
                    dropdownContent.style.pointerEvents = 'none';
                    // Close all subcategories when main dropdown closes
                    closeAllSubcategories();
                }
            });
            
            // Enhanced Flyout Category Event Listeners
            function attachCategoryEventListeners() {
                console.log('Setting up enhanced flyout category event listeners...');
                
                // Handle category link clicks to close dropdown
                const categoryLinks = document.querySelectorAll('.category-link:not([data-link-attached])');
                console.log('Found category links:', categoryLinks.length);
                
                categoryLinks.forEach(function(link) {
                    link.setAttribute('data-link-attached', 'true');
                    
                    // Close dropdown when clicking a category
                    link.addEventListener('click', function(e) {
                        console.log('Category link clicked:', link.href);
                        // Close the dropdown after a short delay
                        setTimeout(function() {
                            dropdown.classList.remove('active');
                            dropdownBtn.setAttribute('aria-expanded', 'false');
                            dropdownContent.style.opacity = '0';
                            dropdownContent.style.visibility = 'hidden';
                            dropdownContent.style.transform = 'translateY(-10px)';
                            dropdownContent.style.pointerEvents = 'none';
                        }, 150);
                    });
                });
                
                // Enhanced flyout positioning and hover management for all levels
                const categoryItems = document.querySelectorAll('.category-item:not([data-flyout-attached])');
                console.log('Found category items for flyout attachment:', categoryItems.length);
                
                categoryItems.forEach(function(item) {
                    item.setAttribute('data-flyout-attached', 'true');
                    const flyout = item.querySelector(':scope > .subcategories-flyout'); // Only direct children
                    
                    if (flyout) {
                        console.log('Setting up flyout for:', item.querySelector('.category-link').textContent.trim());
                        
                        // Add mouse enter for smart positioning
                        item.addEventListener('mouseenter', function() {
                            // Smart positioning for all levels
                            setTimeout(() => {
                                const itemRect = item.getBoundingClientRect();
                                const windowWidth = window.innerWidth;
                                const flyoutWidth = flyout.offsetWidth || 250;
                                
                                // Reset classes
                                flyout.classList.remove('position-left');
                                
                                // Check if flyout would go off right edge
                                const wouldOverflow = itemRect.right + flyoutWidth + 10 > windowWidth;
                                
                                if (wouldOverflow) {
                                    // Add class to position on left
                                    flyout.classList.add('position-left');
                                }
                                
                                // Force show the flyout (in case CSS isn't working)
                                flyout.style.opacity = '1';
                                flyout.style.visibility = 'visible';
                                flyout.style.transform = flyout.classList.contains('position-left') ? 'translateX(0)' : 'translateX(0)';
                                flyout.style.pointerEvents = 'auto';
                            }, 10);
                        });
                        
                        // Add mouse leave with delay to allow moving to flyout
                        item.addEventListener('mouseleave', function(e) {
                            // Check if we're moving to the flyout or its children
                            if (e.relatedTarget && (flyout.contains(e.relatedTarget) || flyout === e.relatedTarget)) {
                                return; // Don't hide if moving to flyout
                            }
                            
                            setTimeout(() => {
                                // Double-check we're not hovering over item or flyout
                                if (!item.matches(':hover') && !flyout.matches(':hover')) {
                                    flyout.style.opacity = '';
                                    flyout.style.visibility = '';
                                    flyout.style.transform = '';
                                    flyout.style.pointerEvents = '';
                                }
                            }, 100);
                        });
                        
                        // Keep flyout open when hovering over it
                        flyout.addEventListener('mouseleave', function(e) {
                            // Check if we're moving back to the parent item
                            if (e.relatedTarget && (item.contains(e.relatedTarget) || item === e.relatedTarget)) {
                                return; // Don't hide if moving back to parent
                            }
                            
                            setTimeout(() => {
                                // Double-check we're not hovering over item or flyout
                                if (!item.matches(':hover') && !flyout.matches(':hover')) {
                                    flyout.style.opacity = '';
                                    flyout.style.visibility = '';
                                    flyout.style.transform = '';
                                    flyout.style.pointerEvents = '';
                                }
                            }, 100);
                        });
                    }
                });
            }
            
            // Call the function initially
            attachCategoryEventListeners();
            
            // Handle window resize for mobile/desktop switching
            window.addEventListener('resize', function() {
                const newIsMobile = window.innerWidth <= 768;
                // Remove all attached flags and reattach on resize
                document.querySelectorAll('[data-flyout-attached]').forEach(el => {
                    el.removeAttribute('data-flyout-attached');
                });
                document.querySelectorAll('[data-link-attached]').forEach(el => {
                    el.removeAttribute('data-link-attached');
                });
                attachCategoryEventListeners();
            });
            
            // Simple function to close dropdown (no subcategories to manage with flyouts)
            function closeAllSubcategories() {
                // With flyout system, subcategories auto-hide on mouse leave
                console.log('Flyout system - no manual closing needed');
            }
            
            // Close main dropdown when clicking outside
            document.addEventListener('click', function(e) {
                if (!dropdown.contains(e.target)) {
                    dropdownBtn.setAttribute('aria-expanded', 'false');
                    dropdown.classList.remove('active');
                    // Hide dropdown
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