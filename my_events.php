<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}
$host = 'localhost';
$db   = 'u985354573_virtual_eo';
$user = 'u985354573_veen';
$pass = '@Veen2607';
$charset = 'utf8mb4';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("SET time_zone = '+07:00'");
} catch(PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

$userId = $_SESSION['user_id'];
$userName = $_SESSION['user_name'];
$userEmail = $_SESSION['user_email'];

$message = '';
$messageType = '';
$isLoggedIn = true; 
$accountType = 'user'; 


if ($isLoggedIn && $accountType === 'user') {
    try {
        $stmt = $pdo->prepare("
            SELECT DISTINCT 
                p.user_id, 
                p.event_id, 
                e.title, 
                e.event_date
            FROM participants p
            JOIN events e ON p.event_id = e.id
            WHERE p.user_id = ?
            AND e.event_date BETWEEN DATE_ADD(NOW(), INTERVAL 1 HOUR) AND DATE_ADD(NOW(), INTERVAL 2 HOUR)
            AND p.registration_status = 'confirmed'
            AND e.status = 'upcoming'
            AND NOT EXISTS (
                SELECT 1 FROM user_reminders r 
                WHERE r.user_id = p.user_id 
                AND r.event_id = p.event_id 
                AND r.created_at > DATE_SUB(NOW(), INTERVAL 3 HOUR)
            )
        ");
        $stmt->execute([$userId]);
        $eventsNeedingReminders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($eventsNeedingReminders as $event) {
            $hoursUntil = round((strtotime($event['event_date']) - time()) / 3600, 1);
            $timeText = $hoursUntil < 1 ? round((strtotime($event['event_date']) - time()) / 60) . " minutes" : $hoursUntil . " hours";
            
            $message = "🔔 Your event '{$event['title']}' starts in {$timeText}. Get ready!";
            
            $insertStmt = $pdo->prepare("INSERT INTO user_reminders (user_id, event_id, message) VALUES (?, ?, ?)");
            $insertStmt->execute([$userId, $event['event_id'], $message]);
        }
        
        $cleanupStmt = $pdo->prepare("DELETE FROM user_reminders WHERE user_id = ? AND is_read = TRUE AND created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
        $cleanupStmt->execute([$userId]);
        
    } catch(PDOException $e) {
        error_log("Auto reminder creation failed: " . $e->getMessage());
    }
}
$reminders = [];
$unreadCount = 0;
try {
    $stmt = $pdo->prepare("
        SELECT r.id, r.message, e.title as event_title, e.event_date, e.meeting_link
        FROM user_reminders r
        JOIN events e ON r.event_id = e.id
        WHERE r.user_id = ? 
        AND r.is_read = FALSE 
        AND e.event_date BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 2 HOUR)
        ORDER BY e.event_date ASC
    ");
    $stmt->execute([$userId]);
    $reminders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $unreadCount = count($reminders);
} catch(PDOException $e) {
    error_log("Error fetching reminders: " . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'mark_reminder_read') {
    header('Content-Type: application/json');
    
    $reminderId = intval($_POST['reminder_id']);
    
    try {
        $stmt = $pdo->prepare("UPDATE user_reminders SET is_read = TRUE WHERE id = ? AND user_id = ?");
        $result = $stmt->execute([$reminderId, $userId]);
        
        if ($result) {
            echo json_encode(['success' => true, 'message' => 'Reminder marked as read']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update reminder']);
        }
    } catch(PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Database error']);
    }
    exit;
}

if ($_POST && isset($_POST['action']) && $_POST['action'] === 'submit_rating') {
    header('Content-Type: application/json');
    
    $eventId = intval($_POST['event_id']);
    $participantId = intval($_POST['participant_id']);
    $rating = intval($_POST['rating']);
    $review = trim($_POST['review']);
    $wouldRecommend = isset($_POST['would_recommend']) ? 1 : 0;
    
    if ($rating < 1 || $rating > 5) {
        echo json_encode(['success' => false, 'message' => 'Rating must be between 1 and 5']);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT id FROM event_ratings WHERE user_id = ? AND event_id = ?");
        $stmt->execute([$userId, $eventId]);
        
        if ($stmt->rowCount() > 0) {
            echo json_encode(['success' => false, 'message' => 'You have already rated this event']);
            exit;
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO event_ratings (user_id, event_id, participant_id, rating, review, would_recommend)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$userId, $eventId, $participantId, $rating, $review, $wouldRecommend]);
        
        echo json_encode(['success' => true, 'message' => 'Thank you for your rating!']);
        exit;
        
    } catch(PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Failed to submit rating']);
        exit;
    }
}

$userEvents = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM user_event_history WHERE user_id = ? ORDER BY event_date DESC");
    $stmt->execute([$userId]);
    $userEvents = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
}

$upcomingEvents = array_filter($userEvents, fn($event) => $event['event_status'] === 'upcoming');
$liveEvents = array_filter($userEvents, fn($event) => $event['event_status'] === 'live');
$completedEvents = array_filter($userEvents, fn($event) => $event['event_status'] === 'completed');

$stats = [
    'total_events' => count($userEvents),
    'upcoming_events' => count($upcomingEvents),
    'completed_events' => count($completedEvents),
    'avg_rating_given' => 0
];

try {
    $stmt = $pdo->prepare("SELECT AVG(rating) FROM event_ratings WHERE user_id = ?");
    $stmt->execute([$userId]);
    $stats['avg_rating_given'] = round($stmt->fetchColumn() ?: 0, 1);
} catch(PDOException $e) {
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Events - Evently v2.0</title>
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
            --gray-50: #f9fafb;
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

        .logo .version {
            display: none;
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

        .nav-links a.active {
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

        .btn-primary {
            background: var(--gradient);
            color: white;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(99, 102, 241, 0.4);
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

        .bell-notification {
            position: fixed;
            top: 100px;
            right: 30px;
            z-index: 1500;
        }

        .bell-icon {
            width: 60px;
            height: 60px;
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.5rem;
            cursor: pointer;
            box-shadow: 0 8px 25px rgba(245, 158, 11, 0.4);
            transition: all 0.3s ease;
            position: relative;
        }

        .bell-icon:hover {
            transform: scale(1.1);
            box-shadow: 0 12px 30px rgba(245, 158, 11, 0.5);
        }

        .notification-dot {
            position: absolute;
            top: -5px;
            right: -5px;
            background: #ef4444;
            color: white;
            border-radius: 50%;
            width: 24px;
            height: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.8rem;
            font-weight: 700;
            border: 3px solid white;
            animation: bounce 2s infinite;
        }

        @keyframes bounce {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-5px); }
        }

        @keyframes ring {
            0%, 100% { transform: rotate(0deg); }
            25% { transform: rotate(15deg); }
            75% { transform: rotate(-15deg); }
        }

        .ring-animation {
            animation: ring 2s infinite;
        }

        .notification-popup {
            position: absolute;
            top: 70px;
            right: 0;
            width: 380px;
            background: white;
            border-radius: 15px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15);
            opacity: 0;
            visibility: hidden;
            transform: translateY(-10px) scale(0.95);
            transition: all 0.3s ease;
            border: 1px solid var(--gray-200);
        }

        .notification-popup.active {
            opacity: 1;
            visibility: visible;
            transform: translateY(0) scale(1);
        }

        .notification-popup::before {
            content: '';
            position: absolute;
            top: -8px;
            right: 25px;
            width: 16px;
            height: 16px;
            background: white;
            border-left: 1px solid var(--gray-200);
            border-top: 1px solid var(--gray-200);
            transform: rotate(45deg);
        }

        .popup-header {
            padding: 1.5rem 1.5rem 0 1.5rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid var(--gray-200);
            padding-bottom: 1rem;
        }

        .popup-header h4 {
            margin: 0;
            color: var(--dark);
            font-size: 1.1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .close-popup {
            background: none;
            border: none;
            color: var(--gray-400);
            cursor: pointer;
            padding: 0.5rem;
            border-radius: 8px;
            transition: all 0.3s ease;
        }

        .close-popup:hover {
            background: var(--gray-100);
            color: var(--gray-600);
        }

        .popup-content {
            padding: 1rem 1.5rem;
            max-height: 400px;
            overflow-y: auto;
        }

        .notification-item {
            display: flex;
            gap: 1rem;
            padding: 1rem 0;
            border-bottom: 1px solid var(--gray-100);
        }

        .notification-item:last-child {
            border-bottom: none;
        }

        .notification-icon {
            width: 40px;
            height: 40px;
            background: rgba(99, 102, 241, 0.1);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--primary);
            flex-shrink: 0;
        }

        .notification-content {
            flex: 1;
        }

        .notification-content h5 {
            margin: 0 0 0.5rem 0;
            font-size: 1rem;
            font-weight: 600;
            color: var(--dark);
        }

        .notification-content p {
            margin: 0 0 1rem 0;
            font-size: 0.9rem;
            color: var(--gray-600);
        }

        .notification-actions {
            display: flex;
            gap: 0.5rem;
        }

        .btn-mini {
            padding: 0.4rem 0.8rem;
            border-radius: 8px;
            border: none;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
        }

        .btn-mini.btn-success {
            background: #10b981;
            color: white;
        }

        .btn-mini.btn-success:hover {
            background: #059669;
            transform: translateY(-1px);
        }

        .btn-mini.btn-outline {
            background: transparent;
            color: var(--primary);
            border: 1px solid var(--primary);
        }

        .btn-mini.btn-outline:hover {
            background: var(--primary);
            color: white;
        }

        .btn-mini.btn-primary {
            background: var(--primary);
            color: white;
        }

        .btn-mini.btn-primary:hover {
            background: var(--primary-dark);
        }

        .popup-footer {
            padding: 1rem 1.5rem;
            border-top: 1px solid var(--gray-200);
            text-align: center;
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

        .main {
            padding-top: 6rem;
            min-height: calc(100vh - 200px);
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 2rem;
        }

        .page-header {
            text-align: center;
            margin-bottom: 3rem;
        }

        .page-header h1 {
            font-size: 3rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 1rem;
        }

        .page-header p {
            font-size: 1.2rem;
            color: var(--gray-600);
            max-width: 600px;
            margin: 0 auto;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 3rem;
        }

        .stat-card {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
            text-align: center;
            transition: transform 0.3s ease;
        }

        .stat-card:hover {
            transform: translateY(-5px);
        }

        .stat-icon {
            width: 60px;
            height: 60px;
            border-radius: 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
            font-size: 1.5rem;
            color: white;
        }

        .stat-icon.events {
            background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%);
        }

        .stat-icon.upcoming {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
        }

        .stat-icon.completed {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        }

        .stat-icon.rating {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
        }

        .stat-number {
            font-size: 2rem;
            font-weight: 800;
            color: var(--dark);
            line-height: 1;
            margin-bottom: 0.25rem;
        }

        .stat-label {
            color: var(--gray-600);
            font-weight: 500;
            font-size: 0.9rem;
        }

        .event-tabs {
            display: flex;
            gap: 1rem;
            margin-bottom: 2rem;
            border-bottom: 2px solid var(--gray-200);
        }

        .tab-button {
            padding: 1rem 2rem;
            border: none;
            background: none;
            color: var(--gray-600);
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            border-bottom: 3px solid transparent;
            position: relative;
        }

        .tab-button.active {
            color: var(--primary);
            border-bottom-color: var(--primary);
        }

        .tab-button:hover {
            color: var(--primary);
        }

        .tab-badge {
            background: var(--gray-400);
            color: white;
            padding: 0.25rem 0.5rem;
            border-radius: 12px;
            font-size: 0.7rem;
            margin-left: 0.5rem;
        }

        .tab-button.active .tab-badge {
            background: var(--primary);
        }

        .events-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
            gap: 2rem;
            margin-bottom: 3rem;
        }

        .event-card {
            background: white;
            border-radius: 15px;
            overflow: hidden;
            box-shadow: var(--shadow);
            transition: all 0.3s ease;
            position: relative;
        }

        .event-card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow-lg);
        }

        .event-image {
            height: 150px;
            background: var(--gradient);
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
        }

        .event-status-badge {
            position: absolute;
            top: 15px;
            right: 15px;
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .event-status-badge.upcoming {
            background: rgba(59, 130, 246, 0.9);
            color: white;
        }

        .event-status-badge.live {
            background: rgba(34, 197, 94, 0.9);
            color: white;
            animation: pulse 2s infinite;
        }

        .event-status-badge.completed {
            background: rgba(107, 114, 128, 0.9);
            color: white;
        }

        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }

        .event-date {
            position: absolute;
            bottom: 15px;
            left: 15px;
            background: rgba(0, 0, 0, 0.6);
            backdrop-filter: blur(5px);
            border-radius: 8px;
            padding: 10px 15px;
            text-align: center;
        }

        .event-date .day {
            font-size: 1.2rem;
            font-weight: 700;
            line-height: 1;
        }

        .event-date .month {
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .event-content {
            padding: 1.5rem;
        }

        .event-title {
            font-size: 1.2rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.5rem;
            line-height: 1.3;
        }

        .event-host {
            font-size: 0.9rem;
            color: var(--gray-600);
            margin-bottom: 1rem;
        }

        .event-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            font-size: 0.9rem;
            color: var(--gray-600);
        }

        .ticket-info {
            background: var(--gray-50);
            padding: 1rem;
            border-radius: 10px;
            margin-bottom: 1rem;
        }

        .ticket-code {
            font-family: monospace;
            font-size: 1.1rem;
            font-weight: 700;
            color: var(--primary);
            letter-spacing: 1px;
        }

        .meeting-info {
            background: rgba(99, 102, 241, 0.1);
            padding: 1rem;
            border-radius: 10px;
            margin-bottom: 1rem;
        }

        .meeting-info h4 {
            color: var(--primary);
            margin-bottom: 0.5rem;
            font-size: 0.9rem;
        }

        .meeting-info p {
            color: var(--gray-700);
            font-size: 0.8rem;
            margin-bottom: 0.25rem;
        }

        .rating-section {
            border-top: 1px solid var(--gray-200);
            padding-top: 1rem;
            margin-top: 1rem;
        }

        .current-rating {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 0.5rem;
        }

        .stars {
            color: #fbbf24;
        }

        .event-actions {
            display: flex;
            gap: 0.5rem;
        }

        .event-actions .btn {
            flex: 1;
            justify-content: center;
            padding: 0.75rem;
        }

        .empty-state {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--gray-600);
        }

        .empty-state i {
            font-size: 4rem;
            color: var(--gray-400);
            margin-bottom: 1rem;
        }

        .empty-state h3 {
            font-size: 1.5rem;
            color: var(--dark);
            margin-bottom: 0.5rem;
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
            margin-bottom: 1rem;
            text-align: center;
        }

        .rating-input {
            text-align: center;
            margin-bottom: 2rem;
        }

        .star-rating {
            display: flex;
            justify-content: center;
            gap: 0.5rem;
            margin-bottom: 1rem;
        }

        .star {
            font-size: 2rem;
            color: var(--gray-300);
            cursor: pointer;
            transition: color 0.3s ease;
        }

        .star:hover,
        .star.active {
            color: #fbbf24;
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

        .form-group textarea {
            width: 100%;
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 10px;
            font-family: inherit;
            font-size: 1rem;
            transition: border-color 0.3s ease;
            resize: vertical;
            min-height: 100px;
        }

        .form-group textarea:focus {
            outline: none;
            border-color: var(--primary);
        }

        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 2rem;
        }

        .checkbox-group input[type="checkbox"] {
            width: 18px;
            height: 18px;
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

        @keyframes fadeOut {
            from { opacity: 1; transform: scale(1); }
            to { opacity: 0; transform: scale(0.9); }
        }

        @media (max-width: 768px) {
            .nav-links {
                display: none;
            }
            .mobile-menu-btn {
                display: block;
            }

            .bell-notification {
                right: 20px;
                top: 90px;
            }
            
            .bell-icon {
                width: 50px;
                height: 50px;
                font-size: 1.2rem;
            }
            
            .notification-popup {
                width: 320px;
                right: -10px;
            }
            
            .notification-popup::before {
                right: 35px;
            }

            .events-grid {
                grid-template-columns: 1fr;
            }

            .page-header h1 {
                font-size: 2rem;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .event-tabs {
                flex-wrap: wrap;
                gap: 0.5rem;
            }

            .tab-button {
                padding: 0.75rem 1.5rem;
            }
        }
    </style>
</head>
<body>
    <?php if (!empty($reminders)): ?>
    <div class="bell-notification" id="bellNotification">
        <div class="bell-icon" onclick="toggleNotificationPopup()">
            <i class="fas fa-bell ring-animation"></i>
            <span class="notification-dot"><?= $unreadCount ?></span>
        </div>
        
        <div class="notification-popup" id="notificationPopup">
            <div class="popup-header">
                <h4><i class="fas fa-bell"></i> Event Reminders</h4>
                <button class="close-popup" onclick="toggleNotificationPopup()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            
            <div class="popup-content">
                <?php foreach ($reminders as $reminder): ?>
                <div class="notification-item" data-reminder-id="<?= $reminder['id'] ?>">
                    <div class="notification-icon">
                        <i class="fas fa-calendar-alt"></i>
                    </div>
                    <div class="notification-content">
                        <h5><?= htmlspecialchars($reminder['event_title']) ?></h5>
                        <p>Starts at <?= date('g:i A', strtotime($reminder['event_date'])) ?> 
                           (<?= round((strtotime($reminder['event_date']) - time()) / 3600, 1) ?> hours)</p>
                        
                        <div class="notification-actions">
                            <?php if ($reminder['meeting_link']): ?>
                            <a href="<?= htmlspecialchars($reminder['meeting_link']) ?>" target="_blank" class="btn-mini btn-success">
                                <i class="fas fa-video"></i> Join
                            </a>
                            <?php endif; ?>
                            <button class="btn-mini btn-outline" onclick="dismissReminder(<?= $reminder['id'] ?>)">
                                <i class="fas fa-check"></i> Got it
                            </button>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            
            <div class="popup-footer">
                <button class="btn-mini btn-primary" onclick="dismissAllReminders()">
                    <i class="fas fa-check-double"></i> Mark All Read
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <header class="header" id="header">
        <nav class="nav-container">
            <div class="logo" onclick="window.location.href='index.php'">
                Evently 
                </div>
            <ul class="nav-links">
                <li><a href="index.php">Home</a></li>
                <li><a href="events.php">Events</a></li>
                <li><a href="my_events.php" class="active">My Events</a></li>
                <li><a href="index.php#about">About</a></li>
                <li><a href="index.php#contact">Contact</a></li>
            </ul>
            
            <div class="user-info">
                <div class="user-avatar"><?= strtoupper(substr($userName, 0, 1)) ?></div>
                <span><?= htmlspecialchars($userName) ?></span>
                <a class="btn btn-primary" href="events.php">
                    <i class="fas fa-search"></i> Browse Events
                </a>
                <a class="btn btn-outline" href="logout.php">Logout</a>
            </div>
            <button class="mobile-menu-btn" onclick="toggleMobileMenu()">
                <i class="fas fa-bars"></i>
            </button>
        </nav>
        <div class="mobile-nav" id="mobileNav">
            <ul class="mobile-nav-links">
                <li><a href="index.php" onclick="toggleMobileMenu()">Home</a></li>
                <li><a href="events.php" onclick="toggleMobileMenu()">Events</a></li>
                <li><a href="my_events.php" class="active" onclick="toggleMobileMenu()">My Events</a></li>
                <li><a href="index.php#about" onclick="toggleMobileMenu()">About</a></li>
                <li><a href="index.php#contact" onclick="toggleMobileMenu()">Contact</a></li>
            </ul>
        </div>
    </header>

    <main class="main">
        <div class="container">
            <div class="page-header">
                <h1>My Events Dashboard</h1>
                <p>Manage your event registrations and view your event history with smart reminders</p>
            </div>

            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon events">
                        <i class="fas fa-calendar"></i>
                    </div>
                    <div class="stat-number"><?= $stats['total_events'] ?></div>
                    <div class="stat-label">Total Events</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon upcoming">
                        <i class="fas fa-clock"></i>
                    </div>
                    <div class="stat-number"><?= $stats['upcoming_events'] ?></div>
                    <div class="stat-label">Upcoming Events</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon completed">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <div class="stat-number"><?= $stats['completed_events'] ?></div>
                    <div class="stat-label">Completed Events</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon rating">
                        <i class="fas fa-star"></i>
                    </div>
                    <div class="stat-number"><?= $stats['avg_rating_given'] ?></div>
                    <div class="stat-label">Average Rating Given</div>
                </div>
            </div>

            <div class="event-tabs">
                <button class="tab-button active" onclick="showTab('upcoming')">
                    Upcoming Events
                    <span class="tab-badge"><?= count($upcomingEvents) ?></span>
                </button>
                <button class="tab-button" onclick="showTab('live')">
                    Live Events
                    <span class="tab-badge"><?= count($liveEvents) ?></span>
                </button>
                <button class="tab-button" onclick="showTab('completed')">
                    Completed Events
                    <span class="tab-badge"><?= count($completedEvents) ?></span>
                </button>
                <button class="tab-button" onclick="showTab('all')">
                    All Events
                    <span class="tab-badge"><?= count($userEvents) ?></span>
                </button>
            </div>

            <div id="upcoming-tab" class="tab-content">
                <?php if (empty($upcomingEvents)): ?>
                    <div class="empty-state">
                        <i class="fas fa-calendar-plus"></i>
                        <h3>No Upcoming Events</h3>
                        <p>You haven't registered for any upcoming events yet.</p>
                        <a href="events.php" class="btn btn-primary" style="margin-top: 1rem;">
                            <i class="fas fa-search"></i> Browse Events
                        </a>
                    </div>
                <?php else: ?>
                    <div class="events-grid">
                        <?php foreach ($upcomingEvents as $event): ?>
                            <div class="event-card">
                                <div class="event-image">
                                    <div class="event-status-badge <?= $event['event_status'] ?>">
                                        <?= ucfirst($event['event_status']) ?>
                                    </div>
                                    <div class="event-date">
                                        <div class="day"><?= date('j', strtotime($event['event_date'])) ?></div>
                                        <div class="month"><?= date('M', strtotime($event['event_date'])) ?></div>
                                    </div>
                                    <div style="font-size: 3rem;">📅</div>
                                </div>
                                
                                <div class="event-content">
                                    <h3 class="event-title"><?= htmlspecialchars($event['title']) ?></h3>
                                    <div class="event-host">
                                        <i class="fas fa-user"></i> 
                                        <?= htmlspecialchars($event['host_first_name'] . ' ' . $event['host_last_name']) ?>
                                        <?php if ($event['host_company']): ?>
                                            - <?= htmlspecialchars($event['host_company']) ?>
                                        <?php endif; ?>
                                    </div>
                                    
                                    <div class="event-meta">
                                        <span><i class="far fa-clock"></i> <?= date('g:i A', strtotime($event['event_date'])) ?></span>
                                        <span><i class="fas fa-clock"></i> <?= $event['duration_hours'] ?>h</span>
                                    </div>

                                    <div class="ticket-info">
                                        <strong>Your Ticket:</strong><br>
                                        <span class="ticket-code"><?= htmlspecialchars($event['ticket_code']) ?></span>
                                    </div>

                                    <?php if ($event['meeting_link']): ?>
                                        <div class="meeting-info">
                                            <h4><i class="fas fa-video"></i> Meeting Details</h4>
                                            <p><strong>Platform:</strong> <?= ucfirst($event['meeting_platform']) ?></p>
                                            <?php if ($event['can_join_now']): ?>
                                                <p style="color: #10b981;"><strong>✓ You can join now!</strong></p>
                                            <?php else: ?>
                                                <p><strong>Join opens:</strong> 15 minutes before start</p>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>

                                    <div class="event-actions">
                                        <?php if ($event['can_join_now']): ?>
                                            <a href="<?= htmlspecialchars($event['meeting_link']) ?>" target="_blank" class="btn btn-success">
                                                <i class="fas fa-video"></i> Join Event
                                            </a>
                                        <?php else: ?>
                                            <button class="btn btn-secondary" disabled>
                                                <i class="fas fa-clock"></i> Starts in <?= date('M j, g:i A', strtotime($event['event_date'])) ?>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div id="live-tab" class="tab-content" style="display: none;">
                <?php if (empty($liveEvents)): ?>
                    <div class="empty-state">
                        <i class="fas fa-video"></i>
                        <h3>No Live Events</h3>
                        <p>You don't have any events happening right now.</p>
                    </div>
                <?php else: ?>
                    <div class="events-grid">
                        <?php foreach ($liveEvents as $event): ?>
                            <div class="event-card">
                                <div class="event-image">
                                    <div class="event-status-badge <?= $event['event_status'] ?>">
                                        🔴 LIVE NOW
                                    </div>
                                    <div style="font-size: 3rem;">🎥</div>
                                </div>
                                
                                <div class="event-content">
                                    <h3 class="event-title"><?= htmlspecialchars($event['title']) ?></h3>
                                    <div class="event-host">
                                        <i class="fas fa-user"></i> 
                                        <?= htmlspecialchars($event['host_first_name'] . ' ' . $event['host_last_name']) ?>
                                    </div>

                                    <div class="ticket-info">
                                        <strong>Your Ticket:</strong><br>
                                        <span class="ticket-code"><?= htmlspecialchars($event['ticket_code']) ?></span>
                                    </div>

                                    <div class="event-actions">
                                        <a href="<?= htmlspecialchars($event['meeting_link']) ?>" target="_blank" class="btn btn-success">
                                            <i class="fas fa-video"></i> Join Live Event
                                        </a>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div id="completed-tab" class="tab-content" style="display: none;">
                <?php if (empty($completedEvents)): ?>
                    <div class="empty-state">
                        <i class="fas fa-history"></i>
                        <h3>No Completed Events</h3>
                        <p>Your completed events will appear here.</p>
                    </div>
                <?php else: ?>
                    <div class="events-grid">
                        <?php foreach ($completedEvents as $event): ?>
                            <div class="event-card">
                                <div class="event-image">
                                    <div class="event-status-badge <?= $event['event_status'] ?>">
                                        Completed
                                    </div>
                                    <div class="event-date">
                                        <div class="day"><?= date('j', strtotime($event['event_date'])) ?></div>
                                        <div class="month"><?= date('M', strtotime($event['event_date'])) ?></div>
                                    </div>
                                    <div style="font-size: 3rem;">✅</div>
                                </div>
                                
                                <div class="event-content">
                                    <h3 class="event-title"><?= htmlspecialchars($event['title']) ?></h3>
                                    <div class="event-host">
                                        <i class="fas fa-user"></i> 
                                        <?= htmlspecialchars($event['host_first_name'] . ' ' . $event['host_last_name']) ?>
                                    </div>
                                    
                                    <div class="event-meta">
                                        <span><i class="far fa-calendar"></i> <?= date('M j, Y', strtotime($event['event_date'])) ?></span>
                                        <span><i class="fas fa-clock"></i> <?= $event['duration_hours'] ?>h</span>
                                    </div>

                                    <?php if ($event['joined_at']): ?>
                                        <div class="ticket-info">
                                            <strong>✓ You attended this event</strong><br>
                                            <small>Joined: <?= date('M j, g:i A', strtotime($event['joined_at'])) ?></small>
                                        </div>
                                    <?php endif; ?>

                                    <div class="rating-section">
                                        <?php if ($event['rating']): ?>
                                            <div class="current-rating">
                                                <span class="stars">
                                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                                        <i class="fas fa-star" style="color: <?= $i <= $event['rating'] ? '#fbbf24' : '#e5e7eb' ?>"></i>
                                                    <?php endfor; ?>
                                                </span>
                                                <span><?= $event['rating'] ?>/5</span>
                                            </div>
                                            <?php if ($event['review']): ?>
                                                <p style="font-size: 0.9rem; color: var(--gray-600); font-style: italic;">
                                                    "<?= htmlspecialchars($event['review']) ?>"
                                                </p>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <button class="btn btn-outline" onclick="openRatingModal(<?= $event['event_id'] ?>, '<?= htmlspecialchars($event['title'], ENT_QUOTES) ?>', <?= $event['participant_id'] ?>)">
                                                <i class="fas fa-star"></i> Rate Event
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div id="all-tab" class="tab-content" style="display: none;">
                <?php if (empty($userEvents)): ?>
                    <div class="empty-state">
                        <i class="fas fa-calendar"></i>
                        <h3>No Events Yet</h3>
                        <p>You haven't registered for any events yet.</p>
                        <a href="events.php" class="btn btn-primary" style="margin-top: 1rem;">
                            <i class="fas fa-search"></i> Browse Events
                        </a>
                    </div>
                <?php else: ?>
                    <div class="events-grid">
                        <?php foreach ($userEvents as $event): ?>
                            <div class="event-card">
                                <div class="event-image">
                                    <div class="event-status-badge <?= $event['event_status'] ?>">
                                        <?= ucfirst($event['event_status']) ?>
                                    </div>
                                    <div class="event-date">
                                        <div class="day"><?= date('j', strtotime($event['event_date'])) ?></div>
                                        <div class="month"><?= date('M', strtotime($event['event_date'])) ?></div>
                                    </div>
                                    <div style="font-size: 3rem;">
                                        <?= $event['event_status'] === 'completed' ? '✅' : ($event['event_status'] === 'live' ? '🔴' : '📅') ?>
                                    </div>
                                </div>
                                
                                <div class="event-content">
                                    <h3 class="event-title"><?= htmlspecialchars($event['title']) ?></h3>
                                    <div class="event-host">
                                        <i class="fas fa-user"></i> 
                                        <?= htmlspecialchars($event['host_first_name'] . ' ' . $event['host_last_name']) ?>
                                    </div>
                                    
                                    <div class="event-meta">
                                        <span><i class="far fa-calendar"></i> <?= date('M j, Y g:i A', strtotime($event['event_date'])) ?></span>
                                        <span><i class="fas fa-clock"></i> <?= $event['duration_hours'] ?>h</span>
                                    </div>

                                    <div class="ticket-info">
                                        <strong>Ticket:</strong> <span class="ticket-code"><?= htmlspecialchars($event['ticket_code']) ?></span>
                                    </div>

                                    <div class="event-actions">
                                        <?php if ($event['event_status'] === 'live' || $event['can_join_now']): ?>
                                            <a href="<?= htmlspecialchars($event['meeting_link']) ?>" target="_blank" class="btn btn-success">
                                                <i class="fas fa-video"></i> Join Event
                                            </a>
                                        <?php elseif ($event['event_status'] === 'completed' && !$event['rating']): ?>
                                            <button class="btn btn-outline" onclick="openRatingModal(<?= $event['event_id'] ?>, '<?= htmlspecialchars($event['title'], ENT_QUOTES) ?>', <?= $event['participant_id'] ?>)">
                                                <i class="fas fa-star"></i> Rate Event
                                            </button>
                                        <?php else: ?>
                                            <button class="btn btn-secondary" disabled>
                                                <i class="fas fa-info-circle"></i> <?= ucfirst($event['event_status']) ?>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <div id="ratingModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeModal('ratingModal')">&times;</button>
            <h2>Rate This Event</h2>
            
            <form id="ratingForm">
                <input type="hidden" id="ratingEventId" name="event_id">
                <input type="hidden" id="ratingParticipantId" name="participant_id">
                <input type="hidden" id="ratingValue" name="rating" value="5">
                
                <div class="rating-input">
                    <h3 id="ratingEventTitle">Event Title</h3>
                    <div class="star-rating">
                        <i class="fas fa-star star" data-rating="1"></i>
                        <i class="fas fa-star star" data-rating="2"></i>
                        <i class="fas fa-star star" data-rating="3"></i>
                        <i class="fas fa-star star" data-rating="4"></i>
                        <i class="fas fa-star star" data-rating="5"></i>
                    </div>
                    <p id="ratingText">Excellent</p>
                </div>

                <div class="form-group">
                    <label for="review">Write a review (optional)</label>
                    <textarea id="review" name="review" placeholder="Share your experience with this event..."></textarea>
                </div>

                <div class="checkbox-group">
                    <input type="checkbox" id="wouldRecommend" name="would_recommend" checked>
                    <label for="wouldRecommend">I would recommend this event to others</label>
                </div>

                <button type="submit" class="modal-btn modal-btn-primary">
                    <i class="fas fa-star"></i> Submit Rating
                </button>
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

        function toggleNotificationPopup() {
            const popup = document.getElementById('notificationPopup');
            popup.classList.toggle('active');
        }

        function dismissReminder(reminderId) {
            fetch('my_events.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `action=mark_reminder_read&reminder_id=${reminderId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const item = document.querySelector(`[data-reminder-id="${reminderId}"]`);
                    if (item) {
                        item.style.animation = 'fadeOut 0.3s forwards';
                        setTimeout(() => {
                            item.remove();
                            
                            const dot = document.querySelector('.notification-dot');
                            let count = parseInt(dot.textContent) - 1;
                            if (count <= 0) {
                                document.getElementById('bellNotification').style.animation = 'fadeOut 0.5s forwards';
                                setTimeout(() => {
                                    document.getElementById('bellNotification').remove();
                                }, 500);
                            } else {
                                dot.textContent = count;
                            }
                            
                            const remainingItems = document.querySelectorAll('.notification-item');
                            if (remainingItems.length === 0) {
                                toggleNotificationPopup();
                            }
                        }, 300);
                    }
                    
                    showNotification('Reminder dismissed', 'success');
                }
            })
            .catch(error => {
                console.error('Error:', error);
            });
        }

        function dismissAllReminders() {
            const allItems = document.querySelectorAll('.notification-item');
            
            allItems.forEach(item => {
                const reminderId = item.dataset.reminderId;
                fetch('my_events.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: `action=mark_reminder_read&reminder_id=${reminderId}`
                });
            });
            
            setTimeout(() => {
                document.getElementById('bellNotification').style.animation = 'fadeOut 0.5s forwards';
                setTimeout(() => {
                    document.getElementById('bellNotification').remove();
                }, 500);
            }, 300);
            
            showNotification('All reminders dismissed', 'success');
        }

        document.addEventListener('click', function(event) {
            const bellNotification = document.getElementById('bellNotification');
            const popup = document.getElementById('notificationPopup');
            
            if (bellNotification && !bellNotification.contains(event.target)) {
                popup.classList.remove('active');
            }
        });

        function showTab(tabName) {
            document.querySelectorAll('.tab-content').forEach(tab => {
                tab.style.display = 'none';
            });
            
            document.querySelectorAll('.tab-button').forEach(btn => {
                btn.classList.remove('active');
            });
            
            if (tabName === 'all') {
                document.getElementById('all-tab').style.display = 'block';
            } else {
                document.getElementById(tabName + '-tab').style.display = 'block';
            }
            
            event.target.classList.add('active');
        }

        function openRatingModal(eventId, eventTitle, participantId) {
            document.getElementById('ratingEventId').value = eventId;
            document.getElementById('ratingParticipantId').value = participantId;
            document.getElementById('ratingEventTitle').textContent = eventTitle;
            document.getElementById('ratingModal').classList.add('active');
        }

        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('active');
        }

        const stars = document.querySelectorAll('.star');
        const ratingTexts = ['Terrible', 'Poor', 'Fair', 'Good', 'Excellent'];

        stars.forEach(star => {
            star.addEventListener('click', function() {
                const rating = parseInt(this.dataset.rating);
                document.getElementById('ratingValue').value = rating;
                document.getElementById('ratingText').textContent = ratingTexts[rating - 1];
                
                stars.forEach((s, index) => {
                    if (index < rating) {
                        s.classList.add('active');
                    } else {
                        s.classList.remove('active');
                    }
                });
            });
            
            star.addEventListener('mouseover', function() {
                const rating = parseInt(this.dataset.rating);
                stars.forEach((s, index) => {
                    if (index < rating) {
                        s.style.color = '#fbbf24';
                    } else {
                        s.style.color = '#e5e7eb';
                    }
                });
            });
        });

        document.querySelector('.star-rating').addEventListener('mouseleave', function() {
            const currentRating = parseInt(document.getElementById('ratingValue').value);
            stars.forEach((s, index) => {
                if (index < currentRating) {
                    s.style.color = '#fbbf24';
                } else {
                    s.style.color = '#e5e7eb';
                }
            });
        });

        document.getElementById('ratingForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const formData = new FormData(e.target);
            formData.append('action', 'submit_rating');
            
            const submitBtn = e.target.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';
            submitBtn.disabled = true;
            
            fetch('my_events.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showNotification(data.message, 'success');
                    closeModal('ratingModal');
                    setTimeout(() => {
                        window.location.reload();
                    }, 1500);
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
            
            if (!document.querySelector('#notification-styles')) {
                const style = document.createElement('style');
                style.id = 'notification-styles';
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
                document.head.appendChild(style);
            }
            
            document.body.appendChild(notification);
            
            setTimeout(() => {
                if (notification.parentElement) {
                    notification.remove();
                }
            }, 5000);
        }

        document.addEventListener('DOMContentLoaded', function() {
            const defaultRating = 5;
            stars.forEach((s, index) => {
                if (index < defaultRating) {
                    s.classList.add('active');
                }
            });

            setInterval(function() {
                window.location.reload();
            }, 120000);
        });
    </script>
</body>
</html>