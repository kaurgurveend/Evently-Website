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
} catch(PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

// Get event ID from URL
$eventId = $_GET['id'] ?? 0;

if (!$eventId) {
    header('Location: events.php');
    exit;
}

$isLoggedIn = false;
$userName = '';
$accountType = '';
$userId = null;

// Check login status
if (isset($_SESSION['user_id'])) {
    $isLoggedIn = true;
    $userName = $_SESSION['user_name'];
    $accountType = 'user';
    $userId = $_SESSION['user_id'];
} elseif (isset($_SESSION['host_id'])) {
    $isLoggedIn = true;
    $userName = $_SESSION['host_name'];
    $accountType = 'host';
}

$message = '';
$messageType = '';

// Handle AJAX registration
if ($_POST && isset($_POST['action']) && $_POST['action'] === 'register_event') {
    header('Content-Type: application/json');
    
    if (!$isLoggedIn || $accountType !== 'user') {
        echo json_encode(['success' => false, 'message' => 'Please login as a user to register for events']);
        exit;
    }
    
    $fullName = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $phone = trim($_POST['phone']);
    $company = trim($_POST['company']);
    $reason = trim($_POST['reason']);
    $questions = trim($_POST['questions']);
    
    // Validation
    if (empty($fullName) || empty($email)) {
        echo json_encode(['success' => false, 'message' => 'Name and email are required']);
        exit;
    }
    
    try {
        // Check if already registered
        $stmt = $pdo->prepare("SELECT id FROM participants WHERE user_id = ? AND event_id = ?");
        $stmt->execute([$userId, $eventId]);
        
        if ($stmt->rowCount() > 0) {
            echo json_encode(['success' => false, 'message' => 'You are already registered for this event']);
            exit;
        }
        
        // Check event capacity
        $stmt = $pdo->prepare("SELECT current_participants, max_participants, title, meeting_link, meeting_password FROM events WHERE id = ?");
        $stmt->execute([$eventId]);
        $eventInfo = $stmt->fetch();
        
        if (!$eventInfo) {
            echo json_encode(['success' => false, 'message' => 'Event not found']);
            exit;
        }
        
        if ($eventInfo['current_participants'] >= $eventInfo['max_participants']) {
            echo json_encode(['success' => false, 'message' => 'Sorry, this event is full']);
            exit;
        }
        
        // Begin transaction
        $pdo->beginTransaction();
        
        // Insert participant
        $stmt = $pdo->prepare("
            INSERT INTO participants (user_id, event_id, full_name, email, phone, company, reason_joining, questions_for_host)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$userId, $eventId, $fullName, $email, $phone, $company, $reason, $questions]);
        $participantId = $pdo->lastInsertId();
        
        // Generate ticket code
        $ticketCode = 'TKT' . strtoupper(substr(md5(uniqid()), 0, 8));
        
        // Insert ticket
        $stmt = $pdo->prepare("
            INSERT INTO tickets (participant_id, event_id, user_id, ticket_code, ticket_type, meeting_access_granted)
            VALUES (?, ?, ?, ?, 'free', TRUE)
        ");
        $stmt->execute([$participantId, $eventId, $userId, $ticketCode]);
        
        // Update event participant count
        $stmt = $pdo->prepare("UPDATE events SET current_participants = current_participants + 1 WHERE id = ?");
        $stmt->execute([$eventId]);
        
        $pdo->commit();
        
        echo json_encode([
            'success' => true, 
            'message' => 'Registration successful!',
            'ticket_code' => $ticketCode,
            'event_title' => $eventInfo['title'],
            'meeting_link' => $eventInfo['meeting_link'],
            'meeting_password' => $eventInfo['meeting_password']
        ]);
        exit;
        
    } catch(PDOException $e) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Registration failed. Please try again']);
        exit;
    }
}

// Get event details
$event = null;
try {
    $stmt = $pdo->prepare("
        SELECT e.*, h.first_name, h.last_name, h.company as host_company,
               CASE 
                   WHEN e.event_date > NOW() THEN 'upcoming'
                   WHEN NOW() BETWEEN e.event_date AND DATE_ADD(e.event_date, INTERVAL e.duration_hours HOUR) THEN 'live'
                   ELSE 'completed'
               END as event_status,
               CASE 
                   WHEN e.event_date > NOW() AND TIMESTAMPDIFF(MINUTE, NOW(), e.event_date) <= 15 THEN TRUE
                   WHEN NOW() BETWEEN e.event_date AND DATE_ADD(e.event_date, INTERVAL e.duration_hours HOUR) THEN TRUE
                   ELSE FALSE
               END as can_join_now
        FROM events e 
        JOIN hosts h ON e.host_id = h.id 
        WHERE e.id = ?
    ");
    $stmt->execute([$eventId]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error
}

if (!$event) {
    header('Location: events.php?error=event_not_found');
    exit;
}

// Check if user is already registered
$isRegistered = false;
$userTicket = null;
if ($isLoggedIn && $accountType === 'user') {
    try {
        $stmt = $pdo->prepare("
            SELECT p.*, t.ticket_code 
            FROM participants p 
            JOIN tickets t ON p.id = t.participant_id 
            WHERE p.user_id = ? AND p.event_id = ? AND p.registration_status = 'confirmed'
        ");
        $stmt->execute([$userId, $eventId]);
        $userTicket = $stmt->fetch(PDO::FETCH_ASSOC);
        $isRegistered = (bool) $userTicket;
    } catch(PDOException $e) {
        // Handle error silently
    }
}

// Get event ratings
$eventRatings = [];
$avgRating = 0;
$totalRatings = 0;
try {
    $stmt = $pdo->prepare("
        SELECT AVG(rating) as avg_rating, COUNT(*) as total_ratings
        FROM event_ratings 
        WHERE event_id = ?
    ");
    $stmt->execute([$eventId]);
    $ratingData = $stmt->fetch();
    
    $avgRating = round($ratingData['avg_rating'] ?: 0, 1);
    $totalRatings = $ratingData['total_ratings'] ?: 0;
    
    // Get recent reviews
    $stmt = $pdo->prepare("
        SELECT r.*, u.first_name, u.last_name
        FROM event_ratings r
        JOIN participants p ON r.participant_id = p.id
        JOIN users u ON r.user_id = u.id
        WHERE r.event_id = ? AND r.review IS NOT NULL AND r.review != ''
        ORDER BY r.rated_at DESC
        LIMIT 5
    ");
    $stmt->execute([$eventId]);
    $eventRatings = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch(PDOException $e) {
    // Handle error silently
}

// Get related events from same host
$relatedEvents = [];
try {
    $stmt = $pdo->prepare("
        SELECT * FROM events 
        WHERE host_id = ? AND id != ? AND event_date > NOW() 
        ORDER BY event_date ASC 
        LIMIT 3
    ");
    $stmt->execute([$event['host_id'], $eventId]);
    $relatedEvents = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($event['title']) ?> - Evently v2.0</title>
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
            --shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            --shadow-lg: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        }

        body {
            font-family: 'Inter', sans-serif;
            background: var(--gray-100);
            color: var(--dark);
        }

        /* Header */
        .header {
            position: fixed;
            top: 0;
            width: 100%;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            z-index: 1000;
            padding: 1rem 0;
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
            display: flex;
            align-items: center;
            gap: 0.5rem;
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
        }

        .nav-links a:hover {
            color: var(--primary);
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

        .btn {
            padding: 0.75rem 1.5rem;
            border-radius: 50px;
            text-decoration: none;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
            cursor: pointer;
            font-size: 0.9rem;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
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

        .btn-success {
            background: #10b981;
            color: white;
        }

        .btn-success:hover {
            background: #059669;
            transform: translateY(-1px);
        }

        .btn-secondary {
            background: var(--gray-600);
            color: white;
        }

        .btn-secondary:hover {
            background: var(--gray-700);
            transform: translateY(-1px);
        }

        /* Main Content */
        .main {
            padding-top: 6rem;
            min-height: calc(100vh - 200px);
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 2rem;
        }

        .breadcrumb {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 2rem;
            font-size: 0.9rem;
            color: var(--gray-600);
        }

        .breadcrumb a {
            color: var(--primary);
            text-decoration: none;
        }

        .breadcrumb a:hover {
            text-decoration: underline;
        }

        /* Event Header */
        .event-header {
            background: white;
            border-radius: 20px;
            padding: 3rem;
            box-shadow: var(--shadow);
            margin-bottom: 3rem;
            position: relative;
            overflow: hidden;
        }

        .event-header::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 6px;
            background: var(--gradient);
        }

        .event-status-badge {
            position: absolute;
            top: 2rem;
            right: 2rem;
            padding: 0.75rem 1.5rem;
            border-radius: 30px;
            font-size: 0.9rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .event-status-badge.upcoming {
            background: rgba(59, 130, 246, 0.1);
            color: #3b82f6;
        }

        .event-status-badge.live {
            background: rgba(34, 197, 94, 0.1);
            color: #22c55e;
            animation: pulse 2s infinite;
        }

        .event-status-badge.completed {
            background: rgba(107, 114, 128, 0.1);
            color: #6b7280;
        }

        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }

        .event-type {
            background: rgba(99, 102, 241, 0.1);
            color: var(--primary);
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-size: 0.9rem;
            font-weight: 600;
            display: inline-block;
            margin-bottom: 1rem;
        }

        .event-title {
            font-size: 3rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 1rem;
            line-height: 1.1;
        }

        .event-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 2rem;
            margin-bottom: 2rem;
            color: var(--gray-600);
        }

        .meta-item {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-weight: 500;
        }

        .meta-item i {
            color: var(--primary);
        }

        .event-description {
            font-size: 1.1rem;
            line-height: 1.7;
            color: var(--gray-700);
        }

        /* Event Content */
        .event-content {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 3rem;
            margin-bottom: 3rem;
        }

        .event-details {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            box-shadow: var(--shadow);
        }

        .section-title {
            font-size: 1.5rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .detail-item {
            margin-bottom: 2rem;
        }

        .detail-label {
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .detail-value {
            color: var(--gray-700);
            line-height: 1.6;
        }

        /* Event Sidebar */
        .event-sidebar {
            display: flex;
            flex-direction: column;
            gap: 2rem;
        }

        .sidebar-card {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            box-shadow: var(--shadow);
        }

        .price-card {
            text-align: center;
            border: 2px solid #10b981;
            background: rgba(16, 185, 129, 0.05);
        }

        .price {
            font-size: 2.5rem;
            font-weight: 800;
            color: #10b981;
            margin-bottom: 0.5rem;
        }

        .price-note {
            color: var(--gray-600);
            margin-bottom: 2rem;
        }

        .host-card {
            text-align: center;
        }

        .host-avatar {
            width: 80px;
            height: 80px;
            background: var(--gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2rem;
            font-weight: 700;
            color: white;
            margin: 0 auto 1rem auto;
        }

        .host-name {
            font-size: 1.2rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .host-company {
            color: var(--gray-600);
            margin-bottom: 1rem;
        }

        .ratings-card {
            text-align: center;
        }

        .rating-summary {
            margin-bottom: 2rem;
        }

        .rating-score {
            font-size: 3rem;
            font-weight: 800;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .rating-stars {
            color: #fbbf24;
            font-size: 1.5rem;
            margin-bottom: 0.5rem;
        }

        .rating-count {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .review-item {
            text-align: left;
            padding: 1rem;
            background: var(--gray-50);
            border-radius: 10px;
            margin-bottom: 1rem;
        }

        .review-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.5rem;
        }

        .reviewer-name {
            font-weight: 600;
            color: var(--dark);
        }

        .review-rating {
            color: #fbbf24;
        }

        .review-text {
            color: var(--gray-700);
            font-size: 0.9rem;
            line-height: 1.5;
        }

        /* Registration Form Modal */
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
            max-width: 600px;
            transform: scale(0.7);
            transition: transform 0.3s ease;
            position: relative;
            max-height: 90vh;
            overflow-y: auto;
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
            margin-bottom: 1rem;
            text-align: center;
        }

        .form-group {
            margin-bottom: 1.5rem;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: var(--dark);
        }

        .form-group .required {
            color: #ef4444;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 10px;
            font-family: inherit;
            font-size: 1rem;
            transition: border-color 0.3s ease;
        }

        .form-group input:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--primary);
        }

        .form-group textarea {
            resize: vertical;
            min-height: 80px;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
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

        /* Related Events */
        .related-events {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            box-shadow: var(--shadow);
        }

        .related-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 1.5rem;
            margin-top: 1.5rem;
        }

        .related-card {
            border: 1px solid var(--gray-200);
            border-radius: 15px;
            padding: 1.5rem;
            transition: all 0.3s ease;
        }

        .related-card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow);
        }

        .related-title {
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .related-meta {
            color: var(--gray-600);
            font-size: 0.9rem;
            margin-bottom: 1rem;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .event-content {
                grid-template-columns: 1fr;
            }

            .event-title {
                font-size: 2rem;
            }

            .event-meta {
                gap: 1rem;
            }

            .form-row {
                grid-template-columns: 1fr;
            }

            .related-grid {
                grid-template-columns: 1fr;
            }

            .nav-links {
                display: none;
            }
        }
    </style>
</head>
<body>
    <header class="header">
        <nav class="nav-container">
            <div class="logo" onclick="window.location.href='index.php'">
                Evently 
            </div>
            <ul class="nav-links">
                <li><a href="index.php">Home</a></li>
                <li><a href="events.php">Events</a></li>
                <li><a href="index.php#services">Services</a></li>
                <li><a href="index.php#about">About</a></li>
                <li><a href="index.php#contact">Contact</a></li>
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
                    <a class="btn btn-outline" href="login.php">Login</a>
                    <a class="btn btn-primary" href="register.php">Sign Up</a>
                </div>
            <?php endif; ?>
        </nav>
    </header>

    <main class="main">
        <div class="container">
            <div class="breadcrumb">
                <a href="events.php">Events</a>
                <i class="fas fa-chevron-right"></i>
                <span><?= htmlspecialchars($event['title']) ?></span>
            </div>

            <!-- Event Header -->
            <div class="event-header">
                <div class="event-status-badge <?= $event['event_status'] ?>">
                    <?= $event['event_status'] === 'live' ? '🔴 LIVE NOW' : ucfirst($event['event_status']) ?>
                </div>
                
                <div class="event-type"><?= ucfirst($event['event_type']) ?></div>
                <h1 class="event-title"><?= htmlspecialchars($event['title']) ?></h1>
                
                <div class="event-meta">
                    <div class="meta-item">
                        <i class="fas fa-calendar"></i>
                        <?= date('l, F j, Y', strtotime($event['event_date'])) ?>
                    </div>
                    <div class="meta-item">
                        <i class="fas fa-clock"></i>
                        <?= date('g:i A', strtotime($event['event_date'])) ?> (<?= $event['duration_hours'] ?> hours)
                    </div>
                    <div class="meta-item">
                        <i class="fas fa-users"></i>
                        <?= $event['current_participants'] ?>/<?= $event['max_participants'] ?> participants
                    </div>
                    <div class="meta-item">
                        <i class="fas fa-video"></i>
                        <?= ucfirst($event['meeting_platform']) ?>
                    </div>
                </div>
                
                <div class="event-description">
                    <?= nl2br(htmlspecialchars($event['description'])) ?>
                </div>
            </div>

            <!-- Event Content -->
            <div class="event-content">
                <!-- Main Details -->
                <div class="event-details">
                    <h2 class="section-title">
                        <i class="fas fa-info-circle"></i>
                        Event Details
                    </h2>
                    
                    <div class="detail-item">
                        <div class="detail-label">What You'll Learn</div>
                        <div class="detail-value">
                            Join us for an immersive experience covering the latest trends and practical insights. 
                            This event is designed for professionals looking to enhance their skills and knowledge in the field.
                        </div>
                    </div>
                    
                    <div class="detail-item">
                        <div class="detail-label">Who Should Attend</div>
                        <div class="detail-value">
                            • Business professionals and entrepreneurs<br>
                            • Students and recent graduates<br>
                            • Anyone interested in the topic<br>
                            • Industry experts looking for networking opportunities
                        </div>
                    </div>
                    
                    <div class="detail-item">
                        <div class="detail-label">Meeting Platform</div>
                        <div class="detail-value">
                            This event will be hosted on <strong><?= ucfirst($event['meeting_platform']) ?></strong>. 
                            Meeting details will be provided after registration.
                            <?php if ($event['meeting_password']): ?>
                                Meeting password will be included in your confirmation.
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div class="detail-item">
                        <div class="detail-label">Event Code</div>
                        <div class="detail-value">
                            <code style="background: var(--gray-100); padding: 0.5rem; border-radius: 5px; font-family: monospace;">
                                <?= htmlspecialchars($event['event_code']) ?>
                            </code>
                        </div>
                    </div>
                </div>

                <!-- Sidebar -->
                <div class="event-sidebar">
                    <!-- Price Card -->
                    <div class="sidebar-card price-card">
                        <div class="price">FREE</div>
        
                        
                        <?php if ($isRegistered): ?>
                            <div style="text-align: center; margin-bottom: 1rem;">
                                <div style="color: #10b981; font-weight: 600; margin-bottom: 0.5rem;">
                                    <i class="fas fa-check-circle"></i> You're Registered!
                                </div>
                                <div style="font-size: 0.9rem; color: var(--gray-600); margin-bottom: 1rem;">
                                    Ticket: <strong><?= htmlspecialchars($userTicket['ticket_code']) ?></strong>
                                </div>
                                
                                <!-- Meeting Access Info -->
                                <?php if ($event['can_join_now']): ?>
                                    <div style="background: rgba(16, 185, 129, 0.1); padding: 1rem; border-radius: 10px; margin-bottom: 1rem; text-align: left;">
                                        <h4 style="color: #10b981; margin-bottom: 0.5rem;">🟢 Ready to Join!</h4>
                                        <p style="font-size: 0.9rem; margin-bottom: 0.5rem;"><strong>Platform:</strong> <?= ucfirst($event['meeting_platform']) ?></p>
                                        <p style="font-size: 0.9rem; margin-bottom: 0.5rem;">
                                            <strong>Meeting Link:</strong><br>
                                            <a href="<?= htmlspecialchars($event['meeting_link']) ?>" target="_blank" 
                                               style="color: var(--primary); word-break: break-all; font-size: 0.8rem;">
                                                <?= htmlspecialchars($event['meeting_link']) ?>
                                            </a>
                                        </p>
                                        <?php if ($event['meeting_password']): ?>
                                            <p style="font-size: 0.9rem;">
                                                <strong>Password:</strong> 
                                                <code style="background: white; padding: 2px 6px; border-radius: 4px; font-size: 0.8rem;">
                                                    <?= htmlspecialchars($event['meeting_password']) ?>
                                                </code>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <div style="background: rgba(59, 130, 246, 0.1); padding: 1rem; border-radius: 10px; margin-bottom: 1rem; text-align: left;">
                                        <h4 style="color: #3b82f6; margin-bottom: 0.5rem;">⏰ Meeting Access</h4>
                                        <p style="font-size: 0.9rem; color: var(--gray-700);">
                                            Meeting details will be available 15 minutes before the event starts.<br>
                                            <strong>Available at:</strong> <?= date('M j, g:i A', strtotime($event['event_date'] . ' -15 minutes')) ?>
                                        </p>
                                    </div>
                                <?php endif; ?>
                            </div>
                            
                            <?php if ($event['can_join_now']): ?>
                                <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 0.5rem;">
                                    <a href="<?= htmlspecialchars($event['meeting_link']) ?>" target="_blank" class="btn btn-success" style="text-decoration: none;">
                                        <i class="fas fa-video"></i> Join Event Now
                                    </a>
                                    <button class="btn btn-outline" onclick="showMeetingHelp('<?= $event['meeting_platform'] ?>')" title="How to join">
                                        <i class="fas fa-question-circle"></i>
                                    </button>
                                </div>
                            <?php else: ?>
                                <button class="btn btn-secondary" style="width: 100%; justify-content: center;" disabled>
                                    <i class="fas fa-clock"></i> Event Starts <?= date('M j, g:i A', strtotime($event['event_date'])) ?>
                                </button>
                            <?php endif; ?>
                        <?php elseif ($event['current_participants'] >= $event['max_participants']): ?>
                            <button class="btn btn-secondary" style="width: 100%; justify-content: center;" disabled>
                                <i class="fas fa-times"></i> Event Full
                            </button>
                        <?php elseif (!$isLoggedIn): ?>
                            <a href="login.php" class="btn btn-primary" style="width: 100%; justify-content: center; text-decoration: none;">
                                <i class="fas fa-sign-in-alt"></i> Login to Register
                            </a>
                        <?php elseif ($accountType !== 'user'): ?>
                            <div style="text-align: center; color: var(--gray-600); font-size: 0.9rem;">
                                Only participants can register for events
                            </div>
                        <?php else: ?>
                            <button class="btn btn-primary" style="width: 100%; justify-content: center;" onclick="openRegistrationModal()">
                                <i class="fas fa-ticket-alt"></i> Register Now
                            </button>
                        <?php endif; ?>
                    </div>

                    <!-- Host Info -->
                    <div class="sidebar-card host-card">
                        <h3 class="section-title">
                            <i class="fas fa-user"></i>
                            Event Host
                        </h3>
                        <div class="host-avatar">
                            <?= strtoupper(substr($event['first_name'], 0, 1)) ?>
                        </div>
                        <div class="host-name"><?= htmlspecialchars($event['first_name'] . ' ' . $event['last_name']) ?></div>
                        <div class="host-company"><?= htmlspecialchars($event['host_company']) ?></div>
                    </div>

                    <!-- Ratings -->
                    <?php if ($totalRatings > 0): ?>
                        <div class="sidebar-card ratings-card">
                            <h3 class="section-title">
                                <i class="fas fa-star"></i>
                                Ratings & Reviews
                            </h3>
                            <div class="rating-summary">
                                <div class="rating-score"><?= $avgRating ?></div>
                                <div class="rating-stars">
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                        <i class="fas fa-star" style="color: <?= $i <= $avgRating ? '#fbbf24' : '#e5e7eb' ?>"></i>
                                    <?php endfor; ?>
                                </div>
                                <div class="rating-count"><?= $totalRatings ?> review<?= $totalRatings > 1 ? 's' : '' ?></div>
                            </div>
                            
                            <?php foreach ($eventRatings as $review): ?>
                                <div class="review-item">
                                    <div class="review-header">
                                        <div class="reviewer-name"><?= htmlspecialchars($review['first_name']) ?></div>
                                        <div class="review-rating">
                                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                                <i class="fas fa-star" style="color: <?= $i <= $review['rating'] ? '#fbbf24' : '#e5e7eb' ?>"></i>
                                            <?php endfor; ?>
                                        </div>
                                    </div>
                                    <div class="review-text"><?= htmlspecialchars($review['review']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Related Events -->
            <?php if (!empty($relatedEvents)): ?>
                <div class="related-events">
                    <h2 class="section-title">
                        <i class="fas fa-calendar-alt"></i>
                        More Events from <?= htmlspecialchars($event['first_name']) ?>
                    </h2>
                    <div class="related-grid">
                        <?php foreach ($relatedEvents as $relatedEvent): ?>
                            <div class="related-card">
                                <div class="related-title"><?= htmlspecialchars($relatedEvent['title']) ?></div>
                                <div class="related-meta">
                                    <?= date('M j, Y g:i A', strtotime($relatedEvent['event_date'])) ?> • 
                                    <?= ucfirst($relatedEvent['event_type']) ?>
                                </div>
                                <a href="event_details.php?id=<?= $relatedEvent['id'] ?>" class="btn btn-outline">
                                    View Details
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <!-- Registration Modal -->
    <div id="registrationModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeModal('registrationModal')">&times;</button>
            <h2>Register for Event</h2>
            
            <div style="background: var(--gray-50); padding: 1rem; border-radius: 10px; margin-bottom: 2rem;">
                <h3 style="color: var(--primary); margin-bottom: 0.5rem;"><?= htmlspecialchars($event['title']) ?></h3>
                <p style="color: var(--gray-600); font-size: 0.9rem;">
                    <?= date('M j, Y g:i A', strtotime($event['event_date'])) ?>
                </p>
            </div>

            <form id="registrationForm">
                <input type="hidden" name="event_id" value="<?= $eventId ?>">
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="fullName">Full Name <span class="required">*</span></label>
                        <input type="text" id="fullName" name="full_name" required placeholder="Your full name">
                    </div>
                    <div class="form-group">
                        <label for="email">Email Address <span class="required">*</span></label>
                        <input type="email" id="email" name="email" required placeholder="your@email.com"
                               value="<?= $isLoggedIn ? htmlspecialchars($_SESSION['user_email'] ?? '') : '' ?>">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="phone">Phone Number</label>
                        <input type="tel" id="phone" name="phone" placeholder="+1 (555) 123-4567">
                    </div>
                    <div class="form-group">
                        <label for="company">Company/Organization</label>
                        <input type="text" id="company" name="company" placeholder="Your company">
                    </div>
                </div>

                <div class="form-group">
                    <label for="reason">Why are you interested in this event?</label>
                    <textarea id="reason" name="reason" placeholder="Tell us what you hope to learn or achieve..."></textarea>
                </div>

                <div class="form-group">
                    <label for="questions">Questions for the host (optional)</label>
                    <textarea id="questions" name="questions" placeholder="Any specific questions or topics you'd like covered?"></textarea>
                </div>

                <button type="submit" class="modal-btn modal-btn-primary">
                    <i class="fas fa-ticket-alt"></i> Register for Event
                </button>
            </form>
        </div>
    </div>

    <!-- Success Modal -->
    <div id="successModal" class="modal">
        <div class="modal-content" style="text-align: center; max-width: 500px;">
            <button class="modal-close" onclick="closeModal('successModal')">&times;</button>
            
            <div style="width: 80px; height: 80px; background: #10b981; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 1.5rem auto; font-size: 2rem; color: white;">
                <i class="fas fa-check"></i>
            </div>
            
            <h2>Registration Successful!</h2>
            <p>You have successfully registered for this event.</p>
            
            <div style="background: var(--gray-50); padding: 1.5rem; border-radius: 15px; margin: 1.5rem 0;">
                <h3>Your Ticket Information</h3>
                <div id="successTicketCode" style="font-size: 1.5rem; font-weight: 700; color: var(--primary); letter-spacing: 2px; font-family: monospace;">TICKET123</div>
                <p style="color: var(--gray-600); font-size: 0.9rem; margin-top: 0.5rem;">
                    Save this ticket code - you'll need it to join the event
                </p>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                <button class="btn btn-outline" onclick="closeModal('successModal')">
                    Close
                </button>
                <a href="my_events.php" class="btn btn-primary" style="text-decoration: none; text-align: center;">
                    View My Events
                </a>
            </div>
        </div>
    </div>

    <!-- Meeting Help Modal -->
    <div id="meetingHelpModal" class="modal">
        <div class="modal-content" style="max-width: 600px;">
            <button class="modal-close" onclick="closeModal('meetingHelpModal')">&times;</button>
            <h2 id="helpModalTitle">How to Join</h2>
            
            <div id="helpContent">
                <!-- Content will be populated by JavaScript -->
            </div>
            
            <div style="text-align: center; margin-top: 2rem;">
                <button class="btn btn-primary" onclick="closeModal('meetingHelpModal')">
                    Got it!
                </button>
            </div>
        </div>
    </div>

    <script>
        // Meeting help modal function
        function showMeetingHelp(platform) {
            const modal = document.getElementById('meetingHelpModal');
            const title = document.getElementById('helpModalTitle');
            const content = document.getElementById('helpContent');
            
            title.textContent = `How to Join ${platform.charAt(0).toUpperCase() + platform.slice(1)} Meeting`;
            
            let helpHTML = '';
            
            switch(platform) {
                case 'zoom':
                    helpHTML = `
                        <div style="text-align: left;">
                            <h3 style="color: var(--primary); margin-bottom: 1rem;">📹 Joining Zoom Meeting</h3>
                            
                            <div style="background: var(--gray-50); padding: 1.5rem; border-radius: 10px; margin-bottom: 1.5rem;">
                                <h4 style="margin-bottom: 1rem;">💻 From Computer/Laptop:</h4>
                                <ol style="line-height: 1.8; padding-left: 1.5rem;">
                                    <li>Click the "Join Event Now" button above</li>
                                    <li>Your browser will open the Zoom meeting link</li>
                                    <li>Choose "Open Zoom" or "Join from Browser"</li>
                                    <li>Enter your name when prompted</li>
                                    <li>Enter the meeting password if required</li>
                                    <li>Click "Join Meeting"</li>
                                </ol>
                            </div>
                            
                            <div style="background: var(--gray-50); padding: 1.5rem; border-radius: 10px; margin-bottom: 1.5rem;">
                                <h4 style="margin-bottom: 1rem;">📱 From Mobile:</h4>
                                <ol style="line-height: 1.8; padding-left: 1.5rem;">
                                    <li>Download the Zoom app from App Store/Play Store</li>
                                    <li>Click "Join Event Now" button</li>
                                    <li>App will open automatically</li>
                                    <li>Enter the meeting password if required</li>
                                </ol>
                            </div>
                            
                            <div style="background: rgba(245, 158, 11, 0.1); padding: 1rem; border-radius: 8px; margin-bottom: 1rem;">
                                <h4 style="color: #f59e0b; margin-bottom: 0.5rem;">⚡ Quick Access:</h4>
                                <p style="color: var(--gray-700); font-size: 0.9rem;">
                                    Meeting password: <strong><?= htmlspecialchars($event['meeting_password'] ?: 'Not required') ?></strong><br>
                                    Platform: <strong><?= ucfirst($event['meeting_platform']) ?></strong>
                                </p>
                            </div>
                            
                            <div style="background: rgba(16, 185, 129, 0.1); padding: 1rem; border-radius: 8px;">
                                <h4 style="color: #10b981; margin-bottom: 0.5rem;">✅ Pro Tips:</h4>
                                <ul style="line-height: 1.6; color: var(--gray-700);">
                                    <li>Join 5-10 minutes early to test audio/video</li>
                                    <li>Use headphones for better audio quality</li>
                                    <li>Check your internet connection beforehand</li>
                                    <li>Have your ticket code ready: <strong><?= htmlspecialchars($userTicket['ticket_code'] ?? 'TKT123') ?></strong></li>
                                </ul>
                            </div>
                        </div>
                    `;
                    break;
                    
                case 'meet':
                    helpHTML = `
                        <div style="text-align: left;">
                            <h3 style="color: var(--primary); margin-bottom: 1rem;">🎯 Joining Google Meet</h3>
                            
                            <div style="background: var(--gray-50); padding: 1.5rem; border-radius: 10px; margin-bottom: 1.5rem;">
                                <h4 style="margin-bottom: 1rem;">💻 From Computer/Laptop:</h4>
                                <ol style="line-height: 1.8; padding-left: 1.5rem;">
                                    <li>Click the "Join Event Now" button above</li>
                                    <li>Google Meet will open in your browser</li>
                                    <li>Allow camera and microphone access</li>
                                    <li>Click "Join now" to enter the meeting</li>
                                    <li>Wait for host to admit you if required</li>
                                </ol>
                            </div>
                            
                            <div style="background: rgba(16, 185, 129, 0.1); padding: 1rem; border-radius: 8px;">
                                <h4 style="color: #10b981; margin-bottom: 0.5rem;">✅ Important Notes:</h4>
                                <ul style="line-height: 1.6; color: var(--gray-700);">
                                    <li>Works best with Chrome browser</li>
                                    <li>No password usually required for Google Meet</li>
                                    <li>Can join as guest (no Google account needed)</li>
                                    <li>Your ticket: <strong><?= htmlspecialchars($userTicket['ticket_code'] ?? 'TKT123') ?></strong></li>
                                </ul>
                            </div>
                        </div>
                    `;
                    break;
                    
                case 'teams':
                    helpHTML = `
                        <div style="text-align: left;">
                            <h3 style="color: var(--primary); margin-bottom: 1rem;">💼 Joining Microsoft Teams</h3>
                            
                            <div style="background: var(--gray-50); padding: 1.5rem; border-radius: 10px; margin-bottom: 1.5rem;">
                                <h4 style="margin-bottom: 1rem;">💻 From Computer/Laptop:</h4>
                                <ol style="line-height: 1.8; padding-left: 1.5rem;">
                                    <li>Click the "Join Event Now" button above</li>
                                    <li>Choose "Join on the web instead"</li>
                                    <li>Enter your name</li>
                                    <li>Configure camera/microphone</li>
                                    <li>Enter meeting password if required</li>
                                    <li>Click "Join now"</li>
                                </ol>
                            </div>
                            
                            <div style="background: rgba(16, 185, 129, 0.1); padding: 1rem; border-radius: 8px;">
                                <h4 style="color: #10b981; margin-bottom: 0.5rem;">✅ Teams Tips:</h4>
                                <ul style="line-height: 1.6; color: var(--gray-700);">
                                    <li>No Microsoft account required for guest join</li>
                                    <li>Meeting password: <strong><?= htmlspecialchars($event['meeting_password'] ?: 'Not required') ?></strong></li>
                                    <li>Desktop app provides better experience</li>
                                    <li>Your ticket: <strong><?= htmlspecialchars($userTicket['ticket_code'] ?? 'TKT123') ?></strong></li>
                                </ul>
                            </div>
                        </div>
                    `;
                    break;
                    
                default:
                    helpHTML = `
                        <div style="text-align: left;">
                            <h3 style="color: var(--primary); margin-bottom: 1rem;">🔗 Joining Virtual Meeting</h3>
                            
                            <div style="background: var(--gray-50); padding: 1.5rem; border-radius: 10px; margin-bottom: 1.5rem;">
                                <h4 style="margin-bottom: 1rem;">📋 General Steps:</h4>
                                <ol style="line-height: 1.8; padding-left: 1.5rem;">
                                    <li>Click the "Join Event Now" button above</li>
                                    <li>The meeting platform will open</li>
                                    <li>Follow the platform's instructions</li>
                                    <li>Enter meeting password if required</li>
                                    <li>Test your audio and video</li>
                                    <li>Join the meeting room</li>
                                </ol>
                            </div>
                            
                            <div style="background: rgba(16, 185, 129, 0.1); padding: 1rem; border-radius: 8px;">
                                <h4 style="color: #10b981; margin-bottom: 0.5rem;">✅ Your Info:</h4>
                                <ul style="line-height: 1.6; color: var(--gray-700);">
                                    <li>Meeting password: <strong><?= htmlspecialchars($event['meeting_password'] ?: 'Not required') ?></strong></li>
                                    <li>Your ticket: <strong><?= htmlspecialchars($userTicket['ticket_code'] ?? 'TKT123') ?></strong></li>
                                    <li>Platform: <strong><?= ucfirst($event['meeting_platform']) ?></strong></li>
                                </ul>
                            </div>
                        </div>
                    `;
            }
            
            content.innerHTML = helpHTML;
            modal.classList.add('active');
        }

        // Modal functions
        function openRegistrationModal() {
            document.getElementById('registrationModal').classList.add('active');
        }

        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('active');
        }

        // Close modal when clicking outside
        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.classList.remove('active');
            }
        }

        // Registration form handler
        document.getElementById('registrationForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const formData = new FormData(e.target);
            formData.append('action', 'register_event');
            
            const submitBtn = e.target.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Registering...';
            submitBtn.disabled = true;
            
            fetch('event_details.php?id=<?= $eventId ?>', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Close registration modal
                    closeModal('registrationModal');
                    
                    // Show success modal
                    document.getElementById('successTicketCode').textContent = data.ticket_code;
                    document.getElementById('successModal').classList.add('active');
                    
                    // Reset form
                    e.target.reset();
                    
                    // Refresh page after delay
                    setTimeout(() => {
                        window.location.reload();
                    }, 5000);
                } else {
                    showNotification(data.message, 'error');
                }
            })
            .catch(error => {
                showNotification('An error occurred. Please try again.', 'error');
            })
            .finally(() => {
                submitBtn.innerHTML = originalText;
                submitBtn.disabled = false;
            });
        });

        // Notification system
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
            
            // Add notification styles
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