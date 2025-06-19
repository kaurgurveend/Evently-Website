<?php
session_start();
if (isset($_SESSION['user_id']) || isset($_SESSION['host_id'])) {
    $redirectUrl = isset($_SESSION['host_id']) ? 'dashboard.php' : 'my_events.php';
    header("Location: $redirectUrl");
    exit;
}
$host = 'localhost';
$db = 'evently_v2';
$user = 'root';
$pass = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    
    $firstName = trim($_POST['firstName']);
    $lastName = trim($_POST['lastName']);
    $email = trim($_POST['email']);
    $password = $_POST['password'];
    $accountType = $_POST['accountType'];
    $company = trim($_POST['company'] ?? '');
    
    // Validation
    if (empty($firstName) || empty($lastName) || empty($email) || empty($password) || empty($accountType)) {
        echo json_encode(['success' => false, 'message' => 'All fields are required']);
        exit;
    }
    
    if (strlen($password) < 6) {
        echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters']);
        exit;
    }
    
    if ($accountType === 'host' && empty($company)) {
        echo json_encode(['success' => false, 'message' => 'Company name is required for hosts']);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT email FROM hosts WHERE email = ? UNION SELECT email FROM users WHERE email = ?");
        $stmt->execute([$email, $email]);
        
        if ($stmt->rowCount() > 0) {
            echo json_encode(['success' => false, 'message' => 'Email is already registered']);
            exit;
        }
        
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        
        if ($accountType === 'host') {
            $stmt = $pdo->prepare("INSERT INTO hosts (first_name, last_name, email, company, password) VALUES (?, ?, ?, ?, ?)");
            $result = $stmt->execute([$firstName, $lastName, $email, $company, $hashedPassword]);
            
            if ($result) {
                $hostId = $pdo->lastInsertId();
                $_SESSION['host_id'] = $hostId;
                $_SESSION['host_name'] = $firstName . ' ' . $lastName;
                $_SESSION['host_email'] = $email;
                $_SESSION['host_company'] = $company;
                $_SESSION['account_type'] = 'host';
                
                echo json_encode([
                    'success' => true, 
                    'message' => 'Registration successful!',
                    'redirect' => 'dashboard.php'
                ]);
                exit;
            }
        } else {
            $stmt = $pdo->prepare("INSERT INTO users (first_name, last_name, email, password) VALUES (?, ?, ?, ?)");
            $result = $stmt->execute([$firstName, $lastName, $email, $hashedPassword]);
            
            if ($result) {
                $userId = $pdo->lastInsertId();
                $_SESSION['user_id'] = $userId;
                $_SESSION['user_name'] = $firstName . ' ' . $lastName;
                $_SESSION['user_email'] = $email;
                $_SESSION['account_type'] = 'user';
                
                echo json_encode([
                    'success' => true, 
                    'message' => 'Registration successful!',
                    'redirect' => 'my_events.php'
                ]);
                exit;
            }
        }
        
        echo json_encode(['success' => false, 'message' => 'Registration failed']);
        exit;
        
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Registration error occurred']);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign Up - Evently</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --primary: #6366f1;
            --primary-dark: #4f46e5;
            --secondary: #8b5cf6;
            --accent: #06b6d4;
            --dark: #0f172a;
            --gray-900: #111827;
            --gray-800: #1f2937;
            --gray-700: #374151;
            --gray-600: #4b5563;
            --gray-400: #9ca3af;
            --gray-200: #e5e7eb;
            --gray-100: #f3f4f6;
            --white: #ffffff;
            --gradient: linear-gradient(135deg, var(--primary) 0%, var(--secondary) 100%);
            --gradient-dark: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
            --shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            --shadow-lg: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        }

        body {
            font-family: 'Inter', sans-serif;
            background: var(--gradient-dark);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            overflow: hidden;
        }

        body::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000"><defs><radialGradient id="a" cx="50%" cy="50%"><stop offset="0%" stop-color="%23ffffff" stop-opacity="0.1"/><stop offset="100%" stop-color="%23ffffff" stop-opacity="0"/></radialGradient></defs><circle cx="200" cy="200" r="2" fill="url(%23a)"/><circle cx="800" cy="300" r="3" fill="url(%23a)"/><circle cx="400" cy="600" r="2" fill="url(%23a)"/></svg>') repeat;
            animation: float 20s ease-in-out infinite;
        }

        @keyframes float {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-20px); }
        }

        .modal-content {
            background: white;
            padding: 3rem;
            border-radius: 20px;
            width: 90%;
            max-width: 500px;
            position: relative;
            z-index: 2;
            box-shadow: var(--shadow-lg);
            text-align: center;
        }

        .modal-close {
            position: absolute;
            top: 1rem;
            right: 1rem;
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            color: var(--gray-600);
            z-index: 10;
        }

        .logo {
            font-size: 2.5rem;
            font-weight: 800;
            background: var(--gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            margin-bottom: 0.5rem;
        }

        .modal h2 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 2rem;
        }

        .simple-form-group {
            margin-bottom: 1.5rem;
            text-align: left;
        }

        .simple-form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: var(--dark);
        }

        .simple-form-group input {
            width: 100%;
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 10px;
            font-family: inherit;
            font-size: 1rem;
            transition: border-color 0.3s ease;
        }

        .simple-form-group input:focus {
            outline: none;
            border-color: var(--primary);
        }

        .modal-btn {
            width: 100%;
            padding: 1rem;
            border: none;
            border-radius: 12px;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s ease;
            margin-bottom: 1rem;
        }

        .modal-btn-primary {
            background: var(--gradient);
            color: white;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
        }

        .modal-btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(99, 102, 241, 0.4);
        }

        .modal-btn-primary:disabled {
            opacity: 0.6;
            transform: none;
            cursor: not-allowed;
        }

        .modal-footer {
            text-align: center;
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .modal-footer a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }

        .modal-footer a:hover {
            text-decoration: underline;
        }

        .back-home {
            text-align: center;
            margin-top: 2rem;
        }

        .back-home a {
            color: var(--gray-600);
            text-decoration: none;
            font-size: 0.9rem;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            transition: color 0.3s ease;
        }

        .back-home a:hover {
            color: var(--primary);
        }

        .notification {
            position: fixed;
            top: 100px;
            right: 20px;
            z-index: 3000;
            max-width: 400px;
            padding: 1rem 1.5rem;
            border-radius: 12px;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
            backdrop-filter: blur(10px);
            animation: slideInRight 0.3s ease-out;
        }

        .notification.success {
            background: rgba(34, 197, 94, 0.95);
            color: white;
            border: 1px solid rgba(34, 197, 94, 0.3);
        }

        .notification.error {
            background: rgba(239, 68, 68, 0.95);
            color: white;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .notification-content {
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .notification-icon {
            font-size: 1.2rem;
            font-weight: bold;
        }

        .notification-message {
            flex: 1;
            font-weight: 500;
        }

        .notification-close {
            background: none;
            border: none;
            color: inherit;
            font-size: 1.5rem;
            cursor: pointer;
            padding: 0;
            width: 24px;
            height: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            transition: background-color 0.2s ease;
        }

        .notification-close:hover {
            background-color: rgba(255, 255, 255, 0.2);
        }

        @keyframes slideInRight {
            from {
                transform: translateX(100%);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }

        @media (max-width: 768px) {
            .modal-content {
                margin: 1rem;
                padding: 2rem;
            }
            .simple-form-row {
                grid-template-columns: 1fr;
            }
        }
        .account-type-toggle {
            display: flex;
            background: var(--gray-100);
            border-radius: 12px;
            padding: 4px;
            margin-bottom: 2rem;
        }

        .account-type-option {
            flex: 1;
            position: relative;
        }

        .account-type-option input[type="radio"] {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }

        .account-type-label {
            display: block;
            padding: 0.75rem 1rem;
            text-align: center;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            transition: all 0.3s ease;
            color: var(--gray-600);
        }

        .account-type-option input:checked + .account-type-label {
            background: white;
            color: var(--primary);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }
        .hidden {
            display: none !important;
        }
    </style>
</head>
<body>
    <div class="modal-content">
        <a href="index.php" class="modal-close">&times;</a>
        
        <div class="logo">Evently</div>
    
        <h2>Join Evently</h2>
        
        <form id="signupForm">
            <div class="account-type-toggle">
                <div class="account-type-option">
                    <input type="radio" id="userType" name="accountType" value="user" checked>
                    <label for="userType" class="account-type-label">
                        <i class="fas fa-user"></i> Join Events
                    </label>
                </div>
                <div class="account-type-option">
                    <input type="radio" id="hostType" name="accountType" value="host">
                    <label for="hostType" class="account-type-label">
                        <i class="fas fa-calendar-plus"></i> Host Events
                    </label>
                </div>
            </div>

            <div class="simple-form-row">
                <div class="simple-form-group">
                    <label for="firstName">First Name</label>
                    <input type="text" id="firstName" name="firstName" required placeholder="John">
                </div>
                <div class="simple-form-group">
                    <label for="lastName">Last Name</label>
                    <input type="text" id="lastName" name="lastName" required placeholder="Doe">
                </div>
            </div>

            <div class="simple-form-group">
                <label for="signupEmail">Email</label>
                <input type="email" id="signupEmail" name="email" required placeholder="john@example.com">
            </div>

            <div class="simple-form-group hidden" id="companyField">
                <label for="company">Company/Organization</label>
                <input type="text" id="company" name="company" placeholder="Your company name">
            </div>

            <div class="simple-form-group">
                <label for="signupPassword">Password</label>
                <input type="password" id="signupPassword" name="password" required placeholder="Min. 6 characters">
            </div>

            <button type="submit" class="modal-btn modal-btn-primary">Create Account</button>
            <div class="modal-footer">
                Already have an account? 
                <a href="signin.php">Sign In</a> </div>
        </form>

        <div class="back-home">
            <a href="index.php">
                <i class="fas fa-arrow-left"></i> Back to Homepage
            </a>
        </div>
    </div>

    <script>
        document.querySelectorAll('input[name="accountType"]').forEach(radio => {
            radio.addEventListener('change', function() {
                const companyField = document.getElementById('companyField');
                const companyInput = document.getElementById('company');
                
                if (this.value === 'host') {
                    companyField.classList.remove('hidden');
                    companyInput.setAttribute('required', 'required');
                } else {
                    companyField.classList.add('hidden');
                    companyInput.removeAttribute('required');
                    companyInput.value = '';
                }
            });
        });
        document.getElementById('signupForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(e.target);      
            const submitBtn = e.target.querySelector('button[type="submit"]');
            const originalText = submitBtn.textContent;
            submitBtn.textContent = 'Creating Account...';
            submitBtn.disabled = true;
            
            fetch('register.php', { 
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showNotification(data.message, 'success');
                    setTimeout(() => {
                        window.location.href = data.redirect;
                    }, 1000);
                } else {
                    showNotification(data.message, 'error');
                }
            })
            .catch(error => {
                showNotification('An error occurred. Please try again.', 'error');
            })
            .finally(() => {
                submitBtn.textContent = originalText;
                submitBtn.disabled = false;
            });
        });
        function showNotification(message, type = 'success') {
            const existingNotifications = document.querySelectorAll('.notification');
            existingNotifications.forEach(notif => notif.remove());
            
            const notification = document.createElement('div');
            notification.className = `notification ${type}`;
            notification.innerHTML = `
                <div class="notification-content">
                    <div class="notification-icon">
                        ${type === 'success' ? '✓' : '✗'}
                    </div>
                    <div class="notification-message">${message}</div>
                    <button class="notification-close" onclick="this.parentElement.parentElement.remove()">×</button>
                </div>
            `;
            
            document.body.appendChild(notification);
            
            setTimeout(() => {
                if (notification.parentElement) {
                    notification.remove();
                }
            }, 5000);
        }
        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('firstName').focus();
        });
    </script>
</body>
</html>