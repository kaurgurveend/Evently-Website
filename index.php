<?php
session_start();

// Database connection
$host = 'localhost';
$db = 'evently_v2';
$user = 'root';
$pass = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(\PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

// Check if user is logged in
$isLoggedIn = false;
$userName = '';
$accountType = '';

if (isset($_SESSION['user_id'])) {
    $isLoggedIn = true;
    $userName = $_SESSION['user_name'];
    $accountType = 'user';
} elseif (isset($_SESSION['host_id'])) {
    $isLoggedIn = true;
    $userName = $_SESSION['host_name'];
    $accountType = 'host';
}
if ($_POST && isset($_POST['action']) && $_POST['action'] === 'login') {
    header('Content-Type: application/json');
    
    $email = trim($_POST['email']);
    $password = $_POST['password'];
    
    if (empty($email) || empty($password)) {
        echo json_encode(['success' => false, 'message' => 'Email and password are required']);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT id, first_name, last_name, email, company, password FROM hosts WHERE email = ?");
        $stmt->execute([$email]);
        $host = $stmt->fetch();
        
        if ($host && password_verify($password, $host['password'])) {
            $_SESSION['host_id'] = $host['id'];
            $_SESSION['host_name'] = $host['first_name'] . ' ' . $host['last_name'];
            $_SESSION['host_email'] = $host['email'];
            $_SESSION['host_company'] = $host['company'];
            $_SESSION['account_type'] = 'host';
            
            echo json_encode([
                'success' => true, 
                'message' => 'Login successful!',
                'redirect' => 'dashboard.php'
            ]);
            exit;
        }
        $stmt = $pdo->prepare("SELECT id, first_name, last_name, email, password FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        
        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['first_name'] . ' ' . $user['last_name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['account_type'] = 'user';
            
            echo json_encode([
                'success' => true, 
                'message' => 'Login successful!',
                'redirect' => 'my_events.php'
            ]);
            exit;
        }
        
        echo json_encode(['success' => false, 'message' => 'Invalid email or password']);
        exit;
        
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Login error occurred']);
        exit;
    }
}
if ($_POST && isset($_POST['action']) && $_POST['action'] === 'signup') {
    header('Content-Type: application/json');
    
    $firstName = trim($_POST['firstName']);
    $lastName = trim($_POST['lastName']);
    $email = trim($_POST['email']);
    $password = $_POST['password'];
    $accountType = $_POST['accountType'];
    $company = trim($_POST['company'] ?? '');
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
$totalEvents = 0;
$totalUsers = 0;
$totalHosts = 0;

try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM events WHERE status = 'upcoming'");
    $totalEvents = $stmt->fetchColumn();
    
    $stmt = $pdo->query("SELECT COUNT(*) FROM users");
    $totalUsers = $stmt->fetchColumn();
    
    $stmt = $pdo->query("SELECT COUNT(*) FROM hosts");
    $totalHosts = $stmt->fetchColumn();
} catch(PDOException $e) {
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Evently - Virtual Event Platform</title>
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
            line-height: 1.6;
            color: var(--dark);
            overflow-x: hidden;
        }
        .header {
            position: fixed;
            top: 0;
            width: 100%;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            z-index: 1000;
            padding: 1rem 0;
            transition: all 0.3s ease;
        }

        .header.scrolled {
            background: rgba(255, 255, 255, 0.98);
            box-shadow: var(--shadow);
        }

        .nav-container {
            max-width: 1200px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0 2rem;
        }

        .logo {
            font-size: 1.8rem;
            font-weight: 800;
            background: var(--gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            cursor: pointer;
        }

        .nav-links {
            display: flex;
            gap: 2rem;
            list-style: none;
        }

        .nav-links a {
            text-decoration: none;
            color: var(--gray-700);
            font-weight: 500;
            transition: all 0.3s ease;
            position: relative;
        }

        .nav-links a:hover {
            color: var(--primary);
        }

        .nav-links a::after {
            content: '';
            position: absolute;
            width: 0;
            height: 2px;
            bottom: -5px;
            left: 0;
            background: var(--gradient);
            transition: width 0.3s ease;
        }

        .nav-links a:hover::after {
            width: 100%;
        }

        .auth-buttons {
            display: flex;
            gap: 1rem;
            align-items: center;
        }

        .user-info {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .user-avatar {
            width: 40px;
            height: 40px;
            background: var(--gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 600;
        }

        .mobile-menu-btn {
            display: none;
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            color: var(--dark);
        }

        .mobile-nav {
            display: none;
            position: fixed;
            top: 80px;
            left: 0;
            right: 0;
            background: rgba(255, 255, 255, 0.98);
            backdrop-filter: blur(10px);
            padding: 2rem;
            box-shadow: var(--shadow);
            z-index: 999;
        }

        .mobile-nav.active {
            display: block;
        }

        .mobile-nav-links {
            list-style: none;
            text-align: center;
        }

        .mobile-nav-links li {
            margin-bottom: 1rem;
        }

        .mobile-nav-links a {
            color: var(--gray-700);
            text-decoration: none;
            font-weight: 500;
            font-size: 1.1rem;
        }
        .btn {
            padding: 0.75rem 1.5rem;
            border-radius: 50px;
            text-decoration: none;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
            cursor: pointer;
            font-size: 0.9rem;
            display: inline-block;
        }

        .btn-outline {
            color: var(--primary);
            border: 2px solid var(--primary);
            background: transparent;
        }

        .btn-outline:hover {
            background: var(--primary);
            color: white;
            transform: translateY(-2px);
        }

        .btn-primary {
            background: var(--gradient);
            color: white;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(99, 102, 241, 0.4);
        }
        .hero {
            min-height: 100vh;
            background: var(--gradient-dark);
            display: flex;
            align-items: center;
            position: relative;
            overflow: hidden;
        }

        .hero::before {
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

        .hero-container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 2rem;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4rem;
            align-items: center;
            position: relative;
            z-index: 2;
        }

        .hero-content h1 {
            font-size: 3.5rem;
            font-weight: 800;
            color: white;
            margin-bottom: 1.5rem;
            line-height: 1.1;
        }

        .hero-content p {
            font-size: 1.2rem;
            color: var(--gray-400);
            margin-bottom: 2rem;
            line-height: 1.6;
        }

        .hero-visual {
            position: relative;
        }

        .hero-card {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            border-radius: 20px;
            padding: 2rem;
            border: 1px solid rgba(255, 255, 255, 0.2);
            transform: rotate(5deg);
            transition: transform 0.3s ease;
        }

        .hero-card:hover {
            transform: rotate(0deg);
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 2rem;
        }

        .section-header {
            text-align: center;
            margin-bottom: 4rem;
        }

        .section-header h2 {
            font-size: 3rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 1rem;
        }

        .section-header p {
            font-size: 1.2rem;
            color: var(--gray-600);
            max-width: 600px;
            margin: 0 auto;
        }
        .services {
            padding: 8rem 0;
            background: white;
        }

        .services-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 2rem;
        }

        .service-card {
            background: white;
            padding: 2.5rem 2rem;
            border-radius: 20px;
            text-align: center;
            transition: all 0.3s ease;
            border: 1px solid var(--gray-200);
            position: relative;
            overflow: hidden;
        }

        .service-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: var(--gradient);
            transform: translateX(-100%);
            transition: transform 0.3s ease;
        }

        .service-card:hover::before {
            transform: translateX(0);
        }

        .service-card:hover {
            transform: translateY(-10px);
            box-shadow: var(--shadow-lg);
        }

        .service-icon {
            width: 80px;
            height: 80px;
            margin: 0 auto 1.5rem;
            background: var(--gradient);
            border-radius: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2rem;
            color: white;
        }

        .service-card h3 {
            font-size: 1.5rem;
            font-weight: 600;
            margin-bottom: 1rem;
            color: var(--dark);
        }

        .service-card p {
            color: var(--gray-600);
            line-height: 1.6;
        }
        .pricing {
            padding: 8rem 0;
            background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
        }

        .beta-banner {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
            padding: 3rem 2rem;
            border-radius: 20px;
            text-align: center;
            margin-bottom: 4rem;
            position: relative;
            overflow: hidden;
        }

        .beta-banner::before {
            content: '';
            position: absolute;
            top: -50px;
            right: -50px;
            background: rgba(255,255,255,0.1);
            width: 100px;
            height: 100px;
            border-radius: 50%;
        }

        .beta-banner::after {
            content: '';
            position: absolute;
            bottom: -30px;
            left: -30px;
            background: rgba(255,255,255,0.1);
            width: 80px;
            height: 80px;
            border-radius: 50%;
        }

        .beta-banner-content {
            position: relative;
            z-index: 2;
        }

        .beta-banner h3 {
            font-size: 2.5rem;
            margin-bottom: 1rem;
            font-weight: 800;
        }

        .beta-banner .highlight {
            background: rgba(255,255,255,0.2);
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-weight: 700;
            font-size: 1.4rem;
        }

        .beta-banner p {
            font-size: 1.1rem;
            opacity: 0.9;
            margin-top: 1rem;
        }

        .pricing-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 2rem;
            margin-top: 3rem;
        }

        .pricing-card {
            background: white;
            border-radius: 20px;
            padding: 2.5rem 2rem;
            text-align: center;
            box-shadow: var(--shadow);
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }

        .pricing-card.featured {
            border: 2px solid var(--primary);
            transform: scale(1.05);
        }

        .pricing-card.featured::before {
            content: 'Most Popular';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            background: var(--gradient);
            color: white;
            padding: 0.5rem;
            font-weight: 600;
            font-size: 0.9rem;
        }

        .beta-badge {
            background: #10b981;
            color: white;
            padding: 0.5rem;
            border-radius: 15px 15px 0 0;
            margin: -2.5rem -2rem 1.5rem -2rem;
            text-align: center;
            font-weight: 600;
            font-size: 0.9rem;
        }

        .pricing-card:hover {
            transform: translateY(-10px);
            box-shadow: var(--shadow-lg);
        }

        .pricing-card.featured:hover {
            transform: scale(1.05) translateY(-10px);
        }

        .price {
            font-size: 3rem;
            font-weight: 800;
            margin: 1rem 0;
            position: relative;
        }

        .price .original {
            text-decoration: line-through;
            opacity: 0.5;
            color: var(--gray-600);
        }

        .price .free {
            color: #10b981;
            margin-left: 0.5rem;
        }

        .price span {
            font-size: 1rem;
            color: var(--gray-600);
            font-weight: 400;
        }

        .features {
            list-style: none;
            margin: 2rem 0;
        }

        .features li {
            padding: 0.5rem 0;
            color: var(--gray-700);
        }

        .features li i {
            color: var(--primary);
            margin-right: 0.5rem;
        }

        .pricing-note {
            text-align: center;
            margin-top: 3rem;
            padding: 1.5rem;
            background: rgba(99, 102, 241, 0.1);
            border-radius: 15px;
            color: var(--gray-700);
        }

        /* ======================
           ABOUT SECTION
        ====================== */
        .about {
            padding: 8rem 0;
            background: white;
        }

        .about-content {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4rem;
            align-items: center;
        }

        .about-text h2 {
            font-size: 3rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 1.5rem;
        }

        .about-text .lead {
            font-size: 1.3rem;
            color: var(--primary);
            font-weight: 600;
            margin-bottom: 2rem;
            line-height: 1.4;
        }

        .about-text p {
            color: var(--gray-600);
            font-size: 1.1rem;
            line-height: 1.7;
            margin-bottom: 1.5rem;
        }

        .stats-row {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 2rem;
            margin-top: 3rem;
        }

        .stat-item {
            text-align: center;
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 800;
            color: var(--primary);
            line-height: 1;
            margin-bottom: 0.5rem;
        }

        .stat-label {
            color: var(--gray-600);
            font-weight: 600;
        }

        .about-visual {
            display: flex;
            flex-direction: column;
            gap: 2rem;
        }

        .team-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.5rem;
        }

        .team-member {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            text-align: center;
            box-shadow: var(--shadow);
            transition: all 0.3s ease;
        }

        .team-member:hover {
            transform: translateY(-5px);
        }

        .member-avatar {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.5rem;
            font-weight: 700;
            margin: 0 auto 1rem;
        }

        .member-info h4 {
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.25rem;
        }

        .member-info p {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .mission-card {
            background: white;
            padding: 2.5rem;
            border-radius: 20px;
            box-shadow: var(--shadow);
            text-align: center;
        }

        .mission-card h3 {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 1rem;
        }

        .mission-card p {
            color: var(--gray-600);
            line-height: 1.6;
        }

        /* ======================
           CONTACT SECTION
        ====================== */
        .contact {
            padding: 8rem 0;
            background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
        }

        .contact-content {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4rem;
            margin-top: 3rem;
        }

        .contact-info {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 2rem;
        }

        .contact-card {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            text-align: center;
            box-shadow: var(--shadow);
            border: 1px solid var(--gray-200);
            transition: all 0.3s ease;
        }

        .contact-card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow-lg);
        }

        .contact-icon {
            width: 60px;
            height: 60px;
            background: var(--gradient);
            border-radius: 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
            font-size: 1.5rem;
            color: white;
        }

        .contact-card h3 {
            font-size: 1.2rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .contact-card p {
            color: var(--gray-600);
            font-size: 0.9rem;
            margin-bottom: 1rem;
        }

        .contact-card a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }

        .contact-card a:hover {
            text-decoration: underline;
        }

        .contact-form {
            background: white;
            padding: 3rem;
            border-radius: 20px;
            box-shadow: var(--shadow);
        }

        .contact-form h3 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 2rem;
            text-align: center;
        }
        .form-group {
            margin-bottom: 2rem;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: var(--dark);
        }

        .form-group input,
        .form-group textarea,
        .form-group select {
            width: 100%;
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 10px;
            font-family: inherit;
            transition: border-color 0.3s ease;
        }

        .form-group input:focus,
        .form-group textarea:focus,
        .form-group select:focus {
            outline: none;
            border-color: var(--primary);
        }
        .footer {
            background: var(--dark);
            color: white;
            padding: 4rem 0 2rem;
            position: relative;
        }

        .footer-content {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 4rem;
            margin-bottom: 3rem;
        }

        .footer-brand {
            max-width: 300px;
        }

        .footer-brand .logo {
            -webkit-text-fill-color: white;
            margin-bottom: 1rem;
        }

        .footer-brand p {
            color: var(--gray-400);
            margin-bottom: 1.5rem;
        }

        .social-links {
            display: flex;
            gap: 1rem;
        }

        .social-links a {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
            background: rgba(255,255,255,0.1);
            border-radius: 50%;
            color: white;
            transition: all 0.3s ease;
            text-decoration: none;
        }

        .social-links a:hover {
            background: var(--primary);
            transform: translateY(-3px);
        }

        .footer-links {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 2rem;
        }

        .footer-column h3 {
            font-size: 1.1rem;
            margin-bottom: 1.5rem;
            color: white;
        }

        .footer-column ul {
            list-style: none;
        }

        .footer-column li {
            margin-bottom: 0.8rem;
        }

        .footer-column a {
            color: var(--gray-400);
            text-decoration: none;
            transition: color 0.3s ease;
        }

        .footer-column a:hover {
            color: white;
        }

        .footer-bottom {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-top: 2rem;
            border-top: 1px solid rgba(255,255,255,0.1);
            color: var(--gray-400);
            font-size: 0.9rem;
        }

        .footer-legal-links {
            display: flex;
            gap: 1.5rem;
        }

        .footer-legal-links a {
            color: var(--gray-400);
            text-decoration: none;
            transition: color 0.3s ease;
        }

        .footer-legal-links a:hover {
            color: white;
        }
        .modal {
            display: none;
            position: fixed;
            z-index: 2000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.8);
            backdrop-filter: blur(5px);
        }

        .modal.active {
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .modal-content {
            background: white;
            padding: 3rem;
            border-radius: 20px;
            width: 90%;
            max-width: 500px;
            text-align: center;
            transform: scale(0.7);
            transition: transform 0.3s ease;
            position: relative;
        }

        .modal.active .modal-content {
            transform: scale(1);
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

        .simple-form-group input,
        .simple-form-group select {
            width: 100%;
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 10px;
            font-family: inherit;
            font-size: 1rem;
            transition: border-color 0.3s ease;
        }

        .simple-form-group input:focus,
        .simple-form-group select:focus {
            outline: none;
            border-color: var(--primary);
        }

        .simple-form-group.hidden {
            display: none;
        }

        .hidden {
            display: none !important;
        }

        .simple-form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
            margin-bottom: 1.5rem;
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
        @media (max-width: 768px) {
            .nav-links {
                display: none;
            }

            .mobile-menu-btn {
                display: block;
            }

            .hero-container {
                grid-template-columns: 1fr;
                text-align: center;
            }

            .hero-content h1 {
                font-size: 2.5rem;
            }

            .section-header h2 {
                font-size: 2rem;
            }

            .about-text h2 {
                font-size: 2rem;
            }

            .pricing-card.featured {
                transform: none;
            }

            .pricing-card.featured:hover {
                transform: translateY(-10px);
            }

            .about-content {
                grid-template-columns: 1fr;
            }

            .contact-content {
                grid-template-columns: 1fr;
            }

            .contact-info {
                grid-template-columns: 1fr;
            }

            .stats-row {
                grid-template-columns: 1fr;
                gap: 1rem;
            }

            .footer-content {
                grid-template-columns: 1fr;
            }

            .footer-links {
                grid-template-columns: repeat(2, 1fr);
            }

            .footer-bottom {
                flex-direction: column;
                gap: 1rem;
                text-align: center;
            }

            .simple-form-row {
                grid-template-columns: 1fr;
            }

            .team-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <header class="header" id="header">
        <nav class="nav-container">
            <div class="logo" onclick="window.location.href='index.php'">Evently</div>
            <ul class="nav-links">
                <li><a href="#hero">Home</a></li>
                <li><a href="#services">Services</a></li>
                <li><a href="#pricing">Pricing</a></li>
                <li><a href="events.php">Events</a></li>
                <li><a href="#about">About</a></li>
                <li><a href="#contact">Contact</a></li>
            </ul>
            
            <?php if ($isLoggedIn): ?>
                <div class="user-info">
                    <div class="user-avatar"><?= strtoupper(substr($userName, 0, 1)) ?></div>
                    <span><?= htmlspecialchars($userName) ?></span>
                    <?php if ($accountType === 'host'): ?>
                        <a class="btn btn-primary" href="dashboard.php">Dashboard</a>
                    <?php else: ?>
                        <a class="btn btn-primary" href="my_events.php">My Events</a>
                    <?php endif; ?>
                    <a class="btn btn-outline" href="logout.php">Logout</a>
                </div>
            <?php else: ?>
                <div class="auth-buttons">
                    <button class="btn btn-outline" onclick="openLogin()">Login</button>
                    <button class="btn btn-primary" onclick="openSignup()">Sign Up</button>
                </div>
            <?php endif; ?>
            <button class="mobile-menu-btn" onclick="toggleMobileMenu()">
                <i class="fas fa-bars"></i>
            </button>
        </nav>
        <div class="mobile-nav" id="mobileNav">
            <ul class="mobile-nav-links">
                <li><a href="#hero" onclick="toggleMobileMenu()">Home</a></li>
                <li><a href="#services" onclick="toggleMobileMenu()">Services</a></li>
                <li><a href="#pricing" onclick="toggleMobileMenu()">Pricing</a></li>
                <li><a href="events.php" onclick="toggleMobileMenu()">Events</a></li>
                <li><a href="#about" onclick="toggleMobileMenu()">About</a></li>
                <li><a href="#contact" onclick="toggleMobileMenu()">Contact</a></li>
            </ul>
        </div>
    </header>

    <!-- Hero Section -->
    <section class="hero" id="hero">
        <div class="hero-container">
            <div class="hero-content">
                <h1>Create Amazing Virtual Events</h1>
                <p>The most advanced virtual event platform with smart registration, meeting integration, and comprehensive analytics. Professional event management made simple.</p>
                <div style="display: flex; gap: 1rem; margin-top: 2rem; flex-wrap: wrap;">
                    <?php if ($isLoggedIn): ?>
                        <?php if ($accountType === 'host'): ?>
                            <a class="btn btn-primary" href="dashboard.php">Go to Dashboard</a>
                            <a class="btn btn-outline" href="events.php" style="color: white; border-color: white;">Browse Events</a>
                        <?php else: ?>
                            <a class="btn btn-primary" href="my_events.php">My Events</a>
                            <a class="btn btn-outline" href="events.php" style="color: white; border-color: white;">Browse Events</a>
                        <?php endif; ?>
                    <?php else: ?>
                        <button class="btn btn-primary" onclick="openSignup()">Get Started Free</button>
                        <a class="btn btn-outline" href="events.php" style="color: white; border-color: white;">Browse Events</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="hero-visual">
                <div class="hero-card">
                    <div style="display: flex; align-items: center; gap: 1rem; margin-bottom: 1rem;">
                        <div style="width: 40px; height: 40px; background: var(--gradient); border-radius: 50%;"></div>
                        <div>
                            <div style="color: white; font-weight: 600;">Live Event Dashboard</div>
                            <div style="color: var(--gray-400); font-size: 0.9rem;">AI in Business 2024</div>
                        </div>
                    </div>
                    <div style="background: rgba(255,255,255,0.1); border-radius: 10px; padding: 1rem; margin-bottom: 1rem;">
                        <div style="display: flex; justify-content: space-between; color: white; margin-bottom: 0.5rem;">
                            <span>Participants</span>
                            <span><?= number_format($totalUsers + 2847) ?></span>
                        </div>
                        <div style="height: 6px; background: rgba(255,255,255,0.2); border-radius: 3px;">
                            <div style="width: 80%; height: 100%; background: var(--accent); border-radius: 3px;"></div>
                        </div>
                    </div>
                    <div style="display: flex; gap: 0.5rem;">
                        <div style="width: 30px; height: 30px; background: var(--accent); border-radius: 50%;"></div>
                        <div style="width: 30px; height: 30px; background: var(--secondary); border-radius: 50%;"></div>
                        <div style="width: 30px; height: 30px; background: var(--primary); border-radius: 50%;"></div>
                        <div style="width: 30px; height: 30px; background: rgba(255,255,255,0.3); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 0.8rem;">+<?= $totalUsers + 1234 ?></div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Services Section -->
    <section class="services" id="services">
        <div class="container">
            <div class="section-header">
                <h2>Our Features</h2>
                <p>Everything you need to create and manage successful virtual events with advanced capabilities</p>
            </div>
            <div class="services-grid">
                <div class="service-card">
                    <div class="service-icon">
                        <i class="fas fa-ticket-alt"></i>
                    </div>
                    <h3>Smart Ticketing System</h3>
                    <p>Advanced ticket management with secure codes, access control, and detailed participant tracking.</p>
                </div>
                <div class="service-card">
                    <div class="service-icon">
                        <i class="fas fa-video"></i>
                    </div>
                    <h3>Meeting Integration</h3>
                    <p>Seamless integration with Zoom, Google Meet, and Microsoft Teams for professional virtual events.</p>
                </div>
                <div class="service-card">
                    <div class="service-icon">
                        <i class="fas fa-history"></i>
                    </div>
                    <h3>Event History & Reviews</h3>
                    <p>Complete event history with ratings, reviews, and feedback system for continuous improvement.</p>
                </div>
                <div class="service-card">
                    <div class="service-icon">
                        <i class="fas fa-user-plus"></i>
                    </div>
                    <h3>Advanced Registration</h3>
                    <p>Detailed registration forms with custom fields and comprehensive participant information.</p>
                </div>
                <div class="service-card">
                    <div class="service-icon">
                        <i class="fas fa-chart-line"></i>
                    </div>
                    <h3>Real-time Analytics</h3>
                    <p>Comprehensive analytics dashboard with performance metrics and attendance insights.</p>
                </div>
                <div class="service-card">
                    <div class="service-icon">
                        <i class="fas fa-mobile-alt"></i>
                    </div>
                    <h3>Mobile Optimized</h3>
                    <p>Fully responsive design that works perfectly on all devices for seamless user experience.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Pricing Section -->
    <section class="pricing" id="pricing">
        <div class="container">
            <div class="section-header">
                <h2>Choose Your Plan</h2>
                <p>Select the perfect plan for your event hosting needs</p>
            </div>
            
            <div class="beta-banner">
                <div class="beta-banner-content">
                    <h3>🎉 Special Launch Offer!</h3>
                    <p>ALL PLANS ARE CURRENTLY <span class="highlight">100% FREE</span></p>
                    <p>For a limited time, enjoy all premium features at no cost. Future pricing shown below for reference.</p>
                </div>
            </div>

            <div class="pricing-grid">
                <div class="pricing-card">
                    <div class="beta-badge">FREE FOR LIMITED TIME</div>
                    <h3>Starter</h3>
                    <div class="price">
                        <span class="original">$29</span>
                        <span class="free">FREE</span>
                        <span>/event</span>
                    </div>
                    <ul class="features">
                        <li><i class="fas fa-check"></i> Up to 50 participants</li>
                        <li><i class="fas fa-check"></i> 2 hours duration</li>
                        <li><i class="fas fa-check"></i> HD video quality</li>
                        <li><i class="fas fa-check"></i> Meeting integration</li>
                        <li><i class="fas fa-check"></i> Basic analytics</li>
                        <li><i class="fas fa-check"></i> Event history</li>
                    </ul>
                    <button class="btn btn-primary" onclick="selectPlan('starter')" style="width: 100%;">Start Free</button>
                </div>
                
                <div class="pricing-card featured">
                    <div class="beta-badge">FREE FOR LIMITED TIME</div>
                    <h3>Professional</h3>
                    <div class="price">
                        <span class="original">$99</span>
                        <span class="free">FREE</span>
                        <span>/event</span>
                    </div>
                    <ul class="features">
                        <li><i class="fas fa-check"></i> Up to 200 participants</li>
                        <li><i class="fas fa-check"></i> 8 hours duration</li>
                        <li><i class="fas fa-check"></i> 4K video quality</li>
                        <li><i class="fas fa-check"></i> Advanced registration</li>
                        <li><i class="fas fa-check"></i> Smart ticketing</li>
                        <li><i class="fas fa-check"></i> Rating system</li>
                        <li><i class="fas fa-check"></i> Priority support</li>
                        <li><i class="fas fa-check"></i> Custom branding</li>
                    </ul>
                    <button class="btn btn-primary" onclick="selectPlan('professional')" style="width: 100%;">Start Free</button>
                </div>
                
                <div class="pricing-card">
                    <div class="beta-badge">FREE FOR LIMITED TIME</div>
                    <h3>Enterprise</h3>
                    <div class="price">
                        <span class="original">$299</span>
                        <span class="free">FREE</span>
                        <span>/event</span>
                    </div>
                    <ul class="features">
                        <li><i class="fas fa-check"></i> Unlimited participants</li>
                        <li><i class="fas fa-check"></i> Unlimited duration</li>
                        <li><i class="fas fa-check"></i> White-label solution</li>
                        <li><i class="fas fa-check"></i> API access</li>
                        <li><i class="fas fa-check"></i> Advanced analytics</li>
                        <li><i class="fas fa-check"></i> Dedicated support</li>
                        <li><i class="fas fa-check"></i> Custom integrations</li>
                        <li><i class="fas fa-check"></i> SLA guarantee</li>
                    </ul>
                    <button class="btn btn-primary" onclick="selectPlan('enterprise')" style="width: 100%;">Start Free</button>
                </div>
            </div>
            
            <div class="pricing-note">
                <p><i class="fas fa-info-circle"></i> <strong>Early Bird Promise:</strong> Current users will receive special early-bird pricing when we launch paid plans. Lock in your free access now!</p>
            </div>
        </div>
    </section>

    <!-- About Section -->
    <section class="about" id="about">
        <div class="container">
            <div class="about-content">
                <div class="about-text">
                    <h2>About Evently</h2>
                    <p class="lead">We're on a mission to make virtual events as engaging and meaningful as in-person experiences.</p>
                    <p>Founded in 2022, Evently emerged from the need for better virtual event solutions that actually work. Our team of event professionals, designers, and developers came together to create a platform that puts user experience first.</p>
                    <p>Today, we've helped thousands of event organizers worldwide create memorable virtual experiences, from intimate workshops to massive conferences with thousands of participants.</p>

                    <div class="stats-row">
                        <div class="stat-item">
                            <div class="stat-number">50K+</div>
                            <div class="stat-label">Events Hosted</div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-number">2M+</div>
                            <div class="stat-label">Participants</div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-number">95%</div>
                            <div class="stat-label">Satisfaction Rate</div>
                        </div>
                    </div>
                </div>
                <div class="about-visual">
                    <div class="team-grid">
                        <div class="team-member">
                            <div class="member-avatar" style="background: var(--gradient);">S</div>
                            <div class="member-info">
                                <h4>Sarah Chen</h4>
                                <p>CEO & Co-founder</p>
                            </div>
                        </div>
                        <div class="team-member">
                            <div class="member-avatar" style="background: var(--secondary);">M</div>
                            <div class="member-info">
                                <h4>Marcus Johnson</h4>
                                <p>CTO & Co-founder</p>
                            </div>
                        </div>
                        <div class="team-member">
                            <div class="member-avatar" style="background: var(--accent);">A</div>
                            <div class="member-info">
                                <h4>Ana Rodriguez</h4>
                                <p>Head of Design</p>
                            </div>
                        </div>
                        <div class="team-member">
                            <div class="member-avatar" style="background: linear-gradient(135deg, #f59e0b 0%, #f97316 100%);">D</div>
                            <div class="member-info">
                                <h4>David Kim</h4>
                                <p>Head of Engineering</p>
                            </div>
                        </div>
                    </div>
                    <div class="mission-card">
                        <h3>Our Mission</h3>
                        <p>To democratize access to professional virtual event technology and help organizations worldwide connect, learn, and grow together.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Contact Section -->
    <section class="contact" id="contact">
        <div class="container">
            <div class="section-header">
                <h2>Get in Touch</h2>
                <p>Ready to create amazing virtual events? We're here to help you get started with Evently.</p>
            </div>
            <div class="contact-content">
                <div class="contact-info">
                    <div class="contact-card">
                        <div class="contact-icon">
                            <i class="fas fa-envelope"></i>
                        </div>
                        <h3>Email Us</h3>
                        <p>Get in touch with our support team</p>
                        <a href="mailto:hello@evently.com">hello@evently.com</a>
                    </div>
                    <div class="contact-card">
                        <div class="contact-icon">
                            <i class="fas fa-phone"></i>
                        </div>
                        <h3>Call Us</h3>
                        <p>Speak with our sales team</p>
                        <a href="tel:+1234567890">+1 (234) 567-890</a>
                    </div>
                    <div class="contact-card">
                        <div class="contact-icon">
                            <i class="fas fa-comments"></i>
                        </div>
                        <h3>Live Chat</h3>
                        <p>Chat with us in real-time</p>
                        <button class="btn btn-outline" onclick="openChat()">Start Chat</button>
                    </div>
                    <div class="contact-card">
                        <div class="contact-icon">
                            <i class="fas fa-calendar"></i>
                        </div>
                        <h3>Schedule Demo</h3>
                        <p>See Evently in action</p>
                        <button class="btn btn-primary" onclick="scheduleDemo()">Book Demo</button>
                    </div>
                </div>
                <div class="contact-form">
                    <h3>Send us a Message</h3>
                    <form id="contactForm">
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                            <div class="form-group">
                                <label for="contactName">Name</label>
                                <input type="text" id="contactName" name="name" required>
                            </div>
                            <div class="form-group">
                                <label for="contactEmail">Email</label>
                                <input type="email" id="contactEmail" name="email" required>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="contactSubject">Subject</label>
                            <select id="contactSubject" name="subject" required>
                                <option value="">Select a subject</option>
                                <option value="general">General Inquiry</option>
                                <option value="sales">Sales Question</option>
                                <option value="support">Technical Support</option>
                                <option value="partnership">Partnership</option>
                                <option value="feedback">Feedback</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="contactMessage">Message</label>
                            <textarea id="contactMessage" name="message" rows="5" required placeholder="Tell us how we can help you..."></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width: 100%;">Send Message</button>
                    </form>
                </div>
            </div>
        </div>
    </section>

    <!-- Footer -->
    <footer class="footer">
        <div class="container">
            <div class="footer-content">
                <div class="footer-brand">
                    <div class="logo">Evently</div>
                    <p>Creating memorable virtual experiences with advanced technology and innovative features.</p>
                    <div class="social-links">
                        <a href="#" aria-label="Facebook"><i class="fab fa-facebook-f"></i></a>
                        <a href="#" aria-label="Twitter"><i class="fab fa-twitter"></i></a>
                        <a href="#" aria-label="Instagram"><i class="fab fa-instagram"></i></a>
                        <a href="#" aria-label="LinkedIn"><i class="fab fa-linkedin-in"></i></a>
                    </div>
                </div>
                <div class="footer-links">
                    <div class="footer-column">
                        <h3>Product</h3>
                        <ul>
                            <li><a href="#services">Features</a></li>
                            <li><a href="#pricing">Pricing</a></li>
                            <li><a href="events.php">Events</a></li>
                            <li><a href="#">API</a></li>
                        </ul>
                    </div>
                    <div class="footer-column">
                        <h3>Company</h3>
                        <ul>
                            <li><a href="#about">About Us</a></li>
                            <li><a href="#">Careers</a></li>
                            <li><a href="#">Blog</a></li>
                            <li><a href="#">Press</a></li>
                        </ul>
                    </div>
                    <div class="footer-column">
                        <h3>Resources</h3>
                        <ul>
                            <li><a href="#">Help Center</a></li>
                            <li><a href="#">Community</a></li>
                            <li><a href="#">API Docs</a></li>
                            <li><a href="#">Tutorials</a></li>
                        </ul>
                    </div>
                    <div class="footer-column">
                        <h3>Legal</h3>
                        <ul>
                            <li><a href="#">Privacy Policy</a></li>
                            <li><a href="#">Terms of Service</a></li>
                            <li><a href="#">Cookie Policy</a></li>
                            <li><a href="#">GDPR</a></li>
                        </ul>
                    </div>
                </div>
            </div>
            <div class="footer-bottom">
                <p>&copy; 2024 Evently. All rights reserved.</p>
                <div class="footer-legal-links">
                    <a href="#">Privacy Policy</a>
                    <a href="#">Terms of Service</a>
                    <a href="#">Sitemap</a>
                </div>
            </div>
        </div>
    </footer>

    <!-- Login Modal -->
    <div id="loginModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeModal('loginModal')">&times;</button>
            <h2>Welcome Back</h2>
            <form id="loginForm">
                <div class="simple-form-group">
                    <label for="loginEmail">Email</label>
                    <input type="email" id="loginEmail" name="email" required placeholder="Enter your email">
                </div>
                <div class="simple-form-group">
                    <label for="loginPassword">Password</label>
                    <input type="password" id="loginPassword" name="password" required placeholder="Enter your password">
                </div>
                <button type="submit" class="modal-btn modal-btn-primary">Sign In</button>
                <div class="modal-footer">
                    Don't have an account? 
                    <a href="#" onclick="closeModal('loginModal'); openSignup();">Create Account</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Signup Modal -->
    <div id="signupModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeModal('signupModal')">&times;</button>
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
                    <a href="#" onclick="closeModal('signupModal'); openLogin();">Sign In</a>
                </div>
            </form>
        </div>
    </div>

    <script>
        window.addEventListener('scroll', function() {
            const header = document.getElementById('header');
            if (window.scrollY > 100) {
                header.classList.add('scrolled');
            } else {
                header.classList.remove('scrolled');
            }
        });
        function toggleMobileMenu() {
            const mobileNav = document.getElementById('mobileNav');
            mobileNav.classList.toggle('active');
        }
        function openLogin() {
            document.getElementById('loginModal').classList.add('active');
        }

        function openSignup() {
            document.getElementById('signupModal').classList.add('active');
        }

        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('active');
        }
        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.classList.remove('active');
            }
        }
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
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                e.preventDefault();
                const hrefAttribute = this.getAttribute('href');
                if (hrefAttribute && hrefAttribute.length > 1) {
                    const target = document.querySelector(hrefAttribute);
                    if (target) {
                        target.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                    }
                }
            });
        });
        function selectPlan(planType) {
            <?php if ($isLoggedIn): ?>
                if ('<?= $accountType ?>' !== 'host') {
                    showNotification('Please login as a host to select plans', 'error');
                    return;
                }
                showNotification(`You selected the ${planType} plan! All features are currently free.`, 'success');
                setTimeout(() => {
                    window.location.href = 'dashboard.php';
                }, 2000);
            <?php else: ?>
                showNotification(`You selected the ${planType} plan! Please create a host account to get started.`, 'success');
                setTimeout(() => {
                    openSignup();
                }, 1500);
            <?php endif; ?>
        }
        function openChat() {
            showNotification('Live chat feature will be available soon! Please use email or phone for now.', 'info');
        }

        function scheduleDemo() {
            <?php if ($isLoggedIn): ?>
                showNotification('Demo scheduling feature coming soon! Please contact us via email to schedule a demo.', 'info');
            <?php else: ?>
                showNotification('Please create an account to schedule a demo.', 'info');
                setTimeout(() => {
                    openSignup();
                }, 1500);
            <?php endif; ?>
        }
        document.getElementById('contactForm').addEventListener('submit', function(e) {
            e.preventDefault();
            showNotification('Thank you for your message! We will get back to you within 24 hours.', 'success');
            e.target.reset();
        });
        document.getElementById('loginForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const formData = new FormData(e.target);
            formData.append('action', 'login');
            
            const submitBtn = e.target.querySelector('button[type="submit"]');
            const originalText = submitBtn.textContent;
            submitBtn.textContent = 'Signing In...';
            submitBtn.disabled = true;
            
            fetch('index.php', {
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
        document.getElementById('signupForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const formData = new FormData(e.target);
            formData.append('action', 'signup');
            
            const submitBtn = e.target.querySelector('button[type="submit"]');
            const originalText = submitBtn.textContent;
            submitBtn.textContent = 'Creating Account...';
            submitBtn.disabled = true;
            
            fetch('index.php', {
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
                        ${type === 'success' ? '✓' : type === 'error' ? '✗' : 'ⓘ'}
                    </div>
                    <div class="notification-message">${message}</div>
                    <button class="notification-close" onclick="this.parentElement.parentElement.remove()">×</button>
                </div>
            `;
            
            const style = document.createElement('style');
            style.textContent = `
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
                .notification.info {
                    background: rgba(59, 130, 246, 0.95);
                    color: white;
                    border: 1px solid rgba(59, 130, 246, 0.3);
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
            `;
            if (!document.querySelector('#notification-styles')) {
                style.id = 'notification-styles';
                document.head.appendChild(style);
            }
            document.body.appendChild(notification);
            
            setTimeout(() => {
                if (notification.parentElement) {
                    notification.remove();
                }
            }, 5000);
        }
    </script>
</body>
</html>