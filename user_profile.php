<?php
session_start();
include "includes/db_connect.php";
include "includes/guard_customer.php";

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$message = '';
$messageType = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $phone = trim($_POST['phone']);
    $address = trim($_POST['address']);
    $city = trim($_POST['city']);
    $country = trim($_POST['country']);
    $state = trim($_POST['state']);
    $postal_code = trim($_POST['postal_code']);
    
    // Validate required fields
    if (empty($full_name) || empty($email) || empty($address) || empty($city) || empty($country) || empty($state)) {
        $message = "Please fill in all required fields.";
        $messageType = "error";
    } else {
        // Update user profile
        $updateQuery = "UPDATE users SET full_name = ?, email = ?, phone = ?, address = ?, city = ?, country = ?, state = ?, postal_code = ? WHERE user_id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("ssssssssi", $full_name, $email, $phone, $address, $city, $country, $state, $postal_code, $user_id);
        
        if ($stmt->execute()) {
            $message = "Profile updated successfully!";
            $messageType = "success";
        } else {
            $message = "Error updating profile. Please try again.";
            $messageType = "error";
        }
    }
}

// Fetch current user data
$userQuery = "SELECT * FROM users WHERE user_id = ?";
$stmt = $conn->prepare($userQuery);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$userResult = $stmt->get_result();
$userData = $userResult->fetch_assoc();

if (!$userData) {
    header("Location: auth/login.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Profile - Julie's RTW Shop</title>
    <link rel="stylesheet" href="assets/css/styles.css">
    <link rel="stylesheet" href="assets/css/profile.css">
    <link rel="stylesheet" href="assets/css/user-profile.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    </head>
<body class="profile-page">
    <?php include 'includes/loading_screen.php'; ?>
    <?php $isLoggedIn = true; $username = $userData['username']; include 'includes/navbar.php'; ?>

    <main class="profile-main">
        <div class="profile-container">
            <h1>My Profile</h1>
            
            <?php if ($message): ?>
                <div class="message <?= $messageType ?>">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="profile-form">
                <div class="form-section">
                    <h2>Personal Information</h2>
                    
                    <div class="form-group">
                        <label for="username">Username</label>
                        <input type="text" id="username" value="<?= htmlspecialchars($userData['username']) ?>" disabled>
                        <small>Username cannot be changed</small>
                    </div>

                    <div class="form-group">
                        <label for="full_name">Full Name *</label>
                        <input type="text" id="full_name" name="full_name" value="<?= htmlspecialchars($userData['full_name'] ?? '') ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="email">Email Address *</label>
                        <input type="email" id="email" name="email" value="<?= htmlspecialchars($userData['email'] ?? '') ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="phone">Phone Number</label>
                        <input type="tel" id="phone" name="phone" value="<?= htmlspecialchars($userData['phone'] ?? '') ?>">
                    </div>
                </div>

                <div class="form-section">
                    <h2>Shipping Address</h2>
                    
                    <div class="form-group">
                        <label for="address">Street Address *</label>
                        <textarea id="address" name="address" rows="3" required><?= htmlspecialchars($userData['address'] ?? '') ?></textarea>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="country">Country *</label>
                            <select id="country" name="country" required>
                                <option value="">Select Country</option>
                                <!-- Countries will be loaded dynamically -->
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="state">State/Province *</label>
                            <select id="state" name="state" required disabled>
                                <option value="">Select State/Province</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="city">City *</label>
                            <select id="city" name="city" required disabled>
                                <option value="">Select City</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="postal_code">Postal Code</label>
                            <input type="text" id="postal_code" name="postal_code" value="<?= htmlspecialchars($userData['postal_code'] ?? '') ?>">
                        </div>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn-primary">Update Profile</button>
                    <a href="home.php" class="btn-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </main>

    <script>
        // API endpoints for CountriesNow API
        const API_BASE = 'https://countriesnow.space/api/v0.1/countries';
        
        // Philippine provinces and cities fallback data
        const philippineData = {
            "Metro Manila": ["Caloocan", "Las Piñas", "Makati", "Malabon", "Mandaluyong", "Manila", "Marikina", "Muntinlupa", "Navotas", "Parañaque", "Pasay", "Pasig", "Pateros", "Quezon City", "San Juan", "Taguig", "Valenzuela"],
            "Cebu": ["Cebu City", "Mandaue", "Lapu-Lapu", "Talisay", "Toledo", "Danao", "Carcar", "Bogo", "Naga", "Minglanilla", "Consolacion", "Liloan", "Compostela", "Cordova", "Balamban"],
            "Laguna": ["Calamba", "Santa Rosa", "Biñan", "San Pedro", "Cabuyao", "Los Baños", "Santa Cruz", "Sta. Rosa", "Pagsanjan", "Alaminos", "Bay", "Calauan", "Famy", "Kalayaan", "Liliw"],
            "Cavite": ["Cavite City", "Bacoor", "Imus", "Dasmariñas", "General Trias", "Trece Martires", "Rosario", "Silang", "Tagaytay", "Kawit", "Noveleta", "Maragondon", "Naic", "Tanza", "Ternate"],
            "Rizal": ["Antipolo", "Cainta", "Taytay", "Angono", "Binangonan", "Rodriguez", "San Mateo", "Marikina", "Pasig", "Teresa", "Morong", "Baras", "Tanay", "Pililla", "Jala-Jala"],
            "Bulacan": ["Malolos", "Meycauayan", "San Jose del Monte", "Marilao", "Bocaue", "Balagtas", "Guiguinto", "Pandi", "Santa Maria", "Pulilan", "Calumpit", "Hagonoy", "Paombong", "Bulakan", "Obando"],
            "Batangas": ["Batangas City", "Lipa", "Tanauan", "Santo Tomas", "Calaca", "Lemery", "Rosario", "Balayan", "Nasugbu", "Malvar", "Bauan", "San Pascual", "Taysan", "Lobo", "Mabini"],
            "Quezon": ["Lucena", "Tayabas", "Sariaya", "Candelaria", "Tiaong", "San Antonio", "Dolores", "Pagbilao", "Padre Burgos", "Atimonan", "Plaridel", "Gumaca", "Lopez", "Calauag", "Guinayangan"],
            "Pampanga": ["San Fernando", "Angeles", "Mabalacat", "Apalit", "Macabebe", "Masantol", "Minalin", "Santo Tomas", "Sasmuan", "Lubao", "Guagua", "Bacolor", "Santa Rita", "Arayat", "Magalang"],
            "Nueva Ecija": ["Cabanatuan", "Gapan", "San Jose", "Palayan", "Muñoz", "Talavera", "Santa Rosa", "Aliaga", "Cuyapo", "Nampicuan", "Rizal", "Bongabon", "Pantabangan", "Carranglan", "Lupao"],
            "Iloilo": ["Iloilo City", "Passi", "Oton", "Pavia", "Santa Barbara", "Cabatuan", "Leganes", "New Lucena", "Zarraga", "Dumangas", "Anilao", "Banate", "Barotac Nuevo", "Barotac Viejo", "Batad"],
            "Negros Occidental": ["Bacolod", "Talisay", "Silay", "Bago", "Himamaylan", "Kabankalan", "Sagay", "San Carlos", "Victorias", "Cadiz", "Escalante", "Manapla", "Pulupandan", "Valladolid", "La Carlota"],
            "Pangasinan": ["Dagupan", "San Carlos", "Urdaneta", "Alaminos", "Manaoag", "Rosales", "Umingan", "Tayug", "Asingan", "Villasis", "Alcala", "Bautista", "Bayambang", "Binalonan", "Bolinao"],
            "Davao del Sur": ["Davao City", "Digos", "Hagonoy", "Magsaysay", "Malalag", "Matanao", "Padada", "Santa Cruz", "Sulop", "Kiblawan", "Bansalan"],
            "South Cotabato": ["General Santos", "Koronadal", "Kidapawan", "Tacurong", "Polomolok", "Tupi", "Tantangan", "Surallah", "Banga", "Norala", "Santo Niño", "Lake Sebu"],
            "Albay": ["Legazpi", "Ligao", "Tabaco", "Daraga", "Camalig", "Guinobatan", "Malilipot", "Malinao", "Manito", "Oas", "Polangui", "Rapu-Rapu", "Santo Domingo", "Tiwi", "Bacacay"],
            "Cagayan": ["Tuguegarao", "Aparri", "Baggao", "Ballesteros", "Buguey", "Calayan", "Camalaniugan", "Claveria", "Enrile", "Gattaran", "Gonzaga", "Iguig", "Lal-lo", "Lasam", "Pamplona"]
        };
        
        // DOM elements
        const countrySelect = document.getElementById('country');
        const stateSelect = document.getElementById('state');
        const citySelect = document.getElementById('city');
        
        // Stored user data for pre-selection
        const userData = {
            country: '<?= htmlspecialchars($userData['country'] ?? '') ?>',
            state: '<?= htmlspecialchars($userData['state'] ?? '') ?>',
            city: '<?= htmlspecialchars($userData['city'] ?? '') ?>'
        };
        
        // Load countries on page load
        document.addEventListener('DOMContentLoaded', function() {
            loadCountries();
        });
        
        // Load countries from API
        async function loadCountries() {
            try {
                const response = await fetch(API_BASE);
                const data = await response.json();
                
                if (data.error) {
                    throw new Error(data.msg);
                }
                
                // Clear and populate country dropdown
                countrySelect.innerHTML = '<option value="">Select Country</option>';
                
                data.data.forEach(country => {
                    const option = document.createElement('option');
                    option.value = country.country;
                    option.textContent = country.country;
                    countrySelect.appendChild(option);
                });
                
                // If there's a saved country, select it
                if (userData.country) {
                    countrySelect.value = userData.country;
                    loadStates(userData.country);
                }
                
            } catch (error) {
                console.error('Error loading countries:', error);
                countrySelect.innerHTML = '<option value="">Error loading countries</option>';
            }
        }
        
        // Handle country selection change
        countrySelect.addEventListener('change', function() {
            const selectedCountry = this.value;
            
            // Reset state and city dropdowns
            stateSelect.innerHTML = '<option value="">Select State/Province</option>';
            stateSelect.disabled = true;
            citySelect.innerHTML = '<option value="">Select City</option>';
            citySelect.disabled = true;
            
            if (selectedCountry) {
                loadStates(selectedCountry);
            }
        });
        
        // Load states/provinces for selected country
        async function loadStates(country) {
            try {
                stateSelect.innerHTML = '<option value="">Loading states...</option>';
                stateSelect.disabled = false;
                
                // Use Philippine fallback data if Philippines is selected
                if (country === 'Philippines') {
                    stateSelect.innerHTML = '<option value="">Select State/Province</option>';
                    
                    Object.keys(philippineData).forEach(province => {
                        const option = document.createElement('option');
                        option.value = province;
                        option.textContent = province;
                        stateSelect.appendChild(option);
                    });
                    
                    // If there's a saved state, select it
                    if (userData.state) {
                        stateSelect.value = userData.state;
                        loadCities(country, userData.state);
                    }
                    
                    console.log('Philippine provinces loaded from fallback data');
                    return;
                }
                
                // For other countries, use the API
                const response = await fetch(`${API_BASE}/states`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({ country: country })
                });
                
                const data = await response.json();
                
                if (data.error) {
                    throw new Error(data.msg);
                }
                
                // Clear and populate state dropdown
                stateSelect.innerHTML = '<option value="">Select State/Province</option>';
                
                data.data.states.forEach(state => {
                    const option = document.createElement('option');
                    option.value = state.name;
                    option.textContent = state.name;
                    stateSelect.appendChild(option);
                });
                
                // If there's a saved state, select it
                if (userData.state) {
                    stateSelect.value = userData.state;
                    loadCities(country, userData.state);
                }
                
            } catch (error) {
                console.error('Error loading states:', error);
                stateSelect.innerHTML = '<option value="">Error loading states</option>';
            }
        }
        
        // Handle state selection change
        stateSelect.addEventListener('change', function() {
            const selectedCountry = countrySelect.value;
            const selectedState = this.value;
            
            // Reset city dropdown
            citySelect.innerHTML = '<option value="">Select City</option>';
            citySelect.disabled = true;
            
            if (selectedCountry && selectedState) {
                loadCities(selectedCountry, selectedState);
            }
        });
        
        // Load cities for selected country and state
        async function loadCities(country, state) {
            try {
                citySelect.innerHTML = '<option value="">Loading cities...</option>';
                citySelect.disabled = false;
                
                // Use Philippine fallback data if Philippines is selected
                if (country === 'Philippines' && philippineData[state]) {
                    citySelect.innerHTML = '<option value="">Select City</option>';
                    
                    philippineData[state].forEach(city => {
                        const option = document.createElement('option');
                        option.value = city;
                        option.textContent = city;
                        citySelect.appendChild(option);
                    });
                    
                    // If there's a saved city, select it
                    if (userData.city) {
                        citySelect.value = userData.city;
                    }
                    
                    console.log('Philippine cities loaded from fallback data for', state);
                    return;
                }
                
                // For other countries or if Philippine data is not available, use the API
                const response = await fetch(`${API_BASE}/state/cities`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({ 
                        country: country,
                        state: state 
                    })
                });
                
                const data = await response.json();
                
                if (data.error) {
                    // If API fails for Philippines, try fallback data
                    if (country === 'Philippines' && philippineData[state]) {
                        citySelect.innerHTML = '<option value="">Select City</option>';
                        
                        philippineData[state].forEach(city => {
                            const option = document.createElement('option');
                            option.value = city;
                            option.textContent = city;
                            citySelect.appendChild(option);
                        });
                        
                        if (userData.city) {
                            citySelect.value = userData.city;
                        }
                        
                        console.log('Used Philippine fallback data after API error for', state);
                        return;
                    }
                    throw new Error(data.msg);
                }
                
                // Clear and populate city dropdown
                citySelect.innerHTML = '<option value="">Select City</option>';
                
                data.data.forEach(city => {
                    const option = document.createElement('option');
                    option.value = city;
                    option.textContent = city;
                    citySelect.appendChild(option);
                });
                
                // If there's a saved city, select it
                if (userData.city) {
                    citySelect.value = userData.city;
                }
                
            } catch (error) {
                console.error('Error loading cities:', error);
                
                // Final fallback for Philippines
                if (country === 'Philippines' && philippineData[state]) {
                    citySelect.innerHTML = '<option value="">Select City</option>';
                    
                    philippineData[state].forEach(city => {
                        const option = document.createElement('option');
                        option.value = city;
                        option.textContent = city;
                        citySelect.appendChild(option);
                    });
                    
                    if (userData.city) {
                        citySelect.value = userData.city;
                    }
                    
                    console.log('Used Philippine fallback data after network error for', state);
                } else {
                    citySelect.innerHTML = '<option value="">Error loading cities</option>';
                }
            }
        }
        
        // Form validation to ensure all address fields are selected
        document.querySelector('form').addEventListener('submit', function(e) {
            const country = countrySelect.value;
            const state = stateSelect.value;
            const city = citySelect.value;
            
            if (!country || !state || !city) {
                e.preventDefault();
                alert('Please select your complete address (Country, State/Province, and City)');
                return false;
            }
        });
    </script>

    <script src="assets/js/home.js" defer></script>
</body>
</html>