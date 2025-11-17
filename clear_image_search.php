<?php
// clear_image_search.php - Clear image search session data and redirect to home
session_start();

// Clear image search results from session
unset($_SESSION['image_search_results']);
unset($_SESSION['image_search_total']);

// Redirect to normal home page
header('Location: home.php');
exit();
?>