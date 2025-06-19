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

$isLoggedIn = false;
$userName = '';
$accountType = '';
$userId = null;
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
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'register_event') {
    header('Content-Type: application/json');

    if (!$isLoggedIn || $accountType !== 'user') {
        echo json_encode(['success' => false, 'message' => 'Please login as a user to register for events']);
        exit;
    }

    $eventId = intval($_POST['event_id']);
    $fullName = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $phone = trim($_POST['phone'] ?? '');
    $company = trim($_POST['company'] ?? '');
    $reason = trim($_POST['reason'] ?? '');
    $questions = trim($_POST['questions'] ?? '');
    if (empty($fullName) || empty($email)) {
        echo json_encode(['success' => false, 'message' => 'Name and email are required']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("CALL register_user_to_event(?, ?, ?, ?, ?, ?, ?, @ticket_code, @status, @participant_id)");
        $stmt->execute([$userId, $eventId, $fullName, $email, $phone, $company, $reason]);
        $stmt->closeCursor();
        $result = $pdo->query("SELECT @ticket_code as ticket_code, @status as status, @participant_id as participant_id")->fetch(PDO::FETCH_ASSOC);

        if (strpos($result['status'], 'SUCCESS') === 0) {
            $stmt = $pdo->prepare("SELECT title, meeting_link, meeting_password, meeting_platform, event_date FROM events WHERE id = ?");
            $stmt->execute([$eventId]);
            $eventInfo = $stmt->fetch(PDO::FETCH_ASSOC);

            $hoursUntilEvent = round((strtotime($eventInfo['event_date']) - time()) / 3600, 1);

            $successMessage = 'Registration successful!';
            if ($hoursUntilEvent <= 2 && $hoursUntilEvent > 0) {
                $successMessage .= ' Check "My Events" for reminder - event starts in ' . $hoursUntilEvent . ' hours!';
            }

            echo json_encode([
                'success' => true,
                'message' => $successMessage,
                'ticket_code' => $result['ticket_code'],
                'participant_id' => $result['participant_id'],
                'event_title' => $eventInfo['title'],
                'meeting_link' => $eventInfo['meeting_link'],
                'meeting_password' => $eventInfo['meeting_password'],
                'meeting_platform' => $eventInfo['meeting_platform'],
                'hours_until_event' => $hoursUntilEvent
            ]);
        } else {
            $errorMessage = str_replace('ERROR: ', '', $result['status']);
            echo json_encode([
                'success' => false,
                'message' => $errorMessage
            ]);
        }

    } catch(PDOException $e) {
        error_log("Registration stored procedure failed: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Registration failed. Please try again.']);
    }
    exit;
}
$typeFilter = $_GET['type'] ?? '';
$searchFilter = $_GET['search'] ?? '';
$sql = "
    SELECT
        es.id,
        es.title,
        es.event_date,
        es.event_type,
        es.max_participants,
        es.current_participants,
        es.status,
        es.host_id,
        es.host_name,
        es.host_company,
        es.average_rating,
        es.total_ratings,
        es.meeting_link,
        es.meeting_password,
        es.meeting_platform,
        GET_EVENT_FILL_RATE(es.id) as fill_rate,
        calculate_event_revenue(es.id) as revenue,
        get_event_capacity_status(es.id) as capacity_status
    FROM event_statistics es
    WHERE es.event_date > NOW() AND es.status = 'upcoming'
";

$params = [];

if ($typeFilter) {
    $sql .= " AND es.event_type = ?";
    $params[] = $typeFilter;
}

if ($searchFilter) {
    $sql .= " AND (es.title LIKE ? COLLATE utf8mb4_unicode_ci OR es.host_name LIKE ? COLLATE utf8mb4_unicode_ci)";
    $params[] = "%$searchFilter%";
    $params[] = "%$searchFilter%";
}

$sql .= " ORDER BY es.event_date ASC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $events = [];
    $message = "Error loading events: " . $e->getMessage();
    $messageType = 'error';
    error_log("Error in events.php main query: " . $e->getMessage());
}
$userRegistrations = [];
if ($isLoggedIn && $accountType === 'user') {
    try {
        $stmt = $pdo->prepare("SELECT event_id FROM participants WHERE user_id = ? AND registration_status = 'confirmed'");
        $stmt->execute([$userId]);
        $userRegistrations = array_column($stmt->fetchAll(), 'event_id');
    } catch(PDOException $e) {
        error_log("Error fetching user registrations: " . $e->getMessage());
    }
}
$eventStats = [
    'total_upcoming' => count($events),
    'total_hosts' => 0,
    'avg_rating' => 0,
    'total_capacity' => 0
];

try {
    $stmt = $pdo->query("SELECT COUNT(DISTINCT host_id) FROM events WHERE event_date > NOW()");
    $eventStats['total_hosts'] = $stmt->fetchColumn() ?: 0;

    $stmt = $pdo->query("SELECT ROUND(AVG(average_rating), 1) FROM event_statistics WHERE average_rating > 0");
    $eventStats['avg_rating'] = $stmt->fetchColumn() ?: 0;

    $stmt = $pdo->query("SELECT SUM(max_participants) FROM events WHERE event_date > NOW()");
    $eventStats['total_capacity'] = $stmt->fetchColumn() ?: 0;

} catch(PDOException $e) {
    error_log("Error fetching dashboard statistics: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Browse Events - Evently v2.0</title>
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

        /* Mobile Menu */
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

        .alert {
            padding: 1rem;
            border-radius: 12px;
            margin-bottom: 2rem;
            font-weight: 500;
            line-height: 1.4;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .alert i {
            font-size: 1.25rem;
        }

        .alert.success {
            background: rgba(34, 197, 94, 0.1);
            color: #16a34a;
            border: 1px solid rgba(34, 197, 94, 0.3);
        }

        .alert.error {
            background: rgba(239, 68, 68, 0.1);
            color: #dc2626;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .beta-notice {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
            padding: 1rem 2rem;
            border-radius: 15px;
            text-align: center;
            margin-bottom: 3rem;
            font-weight: 600;
        }

        /* Stats Bar */
        .stats-bar {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
            margin-bottom: 3rem;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 2rem;
        }

        .stat-item {
            text-align: center;
        }

        .stat-number {
            font-size: 2rem;
            font-weight: 800;
            color: var(--primary);
            margin-bottom: 0.25rem;
        }

        .stat-label {
            color: var(--gray-600);
            font-size: 0.9rem;
            font-weight: 500;
        }

        /* Filters */
        .filters {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
            margin-bottom: 3rem;
        }

        .filters-row {
            display: grid;
            grid-template-columns: 2fr 1fr auto;
            gap: 1rem;
            align-items: end;
        }

        .filter-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: var(--dark);
        }

        .filter-group input,
        .filter-group select {
            width: 100%;
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 10px;
            font-family: inherit;
            font-size: 1rem;
            transition: border-color 0.3s ease;
        }

        .filter-group input:focus,
        .filter-group select:focus {
            outline: none;
            border-color: var(--primary);
        }

        /* Events Grid */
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
            height: 180px;
            background: var(--gradient);
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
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
            font-size: 1.5rem;
            font-weight: 700;
            line-height: 1;
        }

        .event-date .month {
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .event-content {
            padding: 1.5rem;
        }

        .event-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1rem;
        }

        .event-type {
            background: rgba(99, 102, 241, 0.1);
            color: var(--primary);
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }

        .event-time {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .event-title {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.75rem;
            line-height: 1.3;
        }

        .event-description {
            color: var(--gray-600);
            line-height: 1.6;
            margin-bottom: 1rem;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .event-host {
            font-size: 0.9rem;
            color: var(--gray-600);
            margin-bottom: 1rem;
        }

        .event-stats {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            font-size: 0.9rem;
            color: var(--gray-600);
        }

        .event-stats .stat {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .event-stats .stat i {
            color: var(--primary);
        }

        .event-price {
            font-size: 1.1rem;
            font-weight: 700;
            color: #10b981;
            text-align: right;
        }

        .event-actions {
            display: flex;
            gap: 0.5rem;
        }

        .event-actions .btn {
            flex: 1;
            justify-content: center;
            padding: 0.75rem;
            text-align: center;
        }

        .registered-badge {
            position: absolute;
            top: 15px;
            right: 15px;
            background: #10b981;
            color: white;
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }

        /* Empty State */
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

        /* Modal Styles */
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

        /* Form Styles */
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

        .hidden {
            display: none !important;
        }

        /* Event Registration Modal */
        .event-info {
            background: var(--gray-50);
            padding: 1rem;
            border-radius: 10px;
            margin-bottom: 2rem;
        }

        .event-info h3 {
            color: var(--primary);
            margin-bottom: 0.5rem;
            font-size: 1.1rem;
        }

        .event-info p {
            color: var(--gray-600);
            font-size: 0.9rem;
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

        /* Success Modal */
        .success-modal .modal-content {
            text-align: center;
            max-width: 500px;
        }

        .success-icon {
            width: 80px;
            height: 80px;
            background: #10b981;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1.5rem;
            font-size: 2rem;
            color: white;
        }

        .ticket-info {
            background: var(--gray-50);
            padding: 1.5rem;
            border-radius: 15px;
            margin: 1.5rem 0;
        }

        .ticket-code {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--primary);
            letter-spacing: 2px;
            font-family: monospace;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .nav-links {
                display: none;
            }

            .mobile-menu-btn {
                display: block;
            }

            .filters-row {
                grid-template-columns: 1fr;
                gap: 1rem;
            }

            .events-grid {
                grid-template-columns: 1fr;
            }

            .page-header h1 {
                font-size: 2rem;
            }

            .stats-bar {
                grid-template-columns: repeat(2, 1fr);
            }

            .form-row {
                grid-template-columns: 1fr;
            }

            .simple-form-row {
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
                <li><a href="index.php">Home</a></li>
                <li><a href="index.php#services">Services</a></li>
                <li><a href="index.php#pricing">Pricing</a></li>
                <li><a href="events.php">Events</a></li>
                <li><a href="index.php#about">About</a></li>
                <li><a href="index.php#contact">Contact</a></li>
            </ul>

            <?php if ($isLoggedIn): ?>
                <div class="user-info">
                    <div class="user-avatar"><?= strtoupper(substr($userName, 0, 1)) ?></div>
                    <span><?= htmlspecialchars($userName) ?></span>

                    <?php if ($accountType === 'user'): ?>
                        <a class="btn btn-primary" href="my_events.php">
                            <i class="fas fa-calendar"></i> My Events
                        </a>
                    <?php else: ?>
                        <a class="btn btn-primary" href="dashboard.php">Dashboard</a>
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
                <li><a href="index.php" onclick="toggleMobileMenu()">Home</a></li>
                <li><a href="index.php#services" onclick="toggleMobileMenu()">Services</a></li>
                <li><a href="index.php#pricing" onclick="toggleMobileMenu()">Pricing</a></li>
                <li><a href="events.php" onclick="toggleMobileMenu()">Events</a></li>
                <li><a href="index.php#about" onclick="toggleMobileMenu()">About</a></li>
                <li><a href="index.php#contact" onclick="toggleMobileMenu()">Contact</a></li>
            </ul>
        </div>
    </header>

    <main class="main">
        <div class="container">
            <div class="page-header">
                <h1>Upcoming Events</h1>
                <p>Discover amazing virtual events with auto reminder system</p>
            </div>

            <?php if ($message): ?>
                <div class="alert <?= $messageType ?>">
                    <i class="fas fa-<?= $messageType === 'success' ? 'check-circle' : 'exclamation-triangle' ?>"></i>
                    <?= $message ?>
                </div>
            <?php endif; ?>

            <div class="beta-notice">
                🎉 Special Launch Offer: All events are currently FREE with auto reminders!
                <br><small>✨ Get reminded when your events are starting - check "My Events" dashboard</small>
            </div>

            <div class="stats-bar">
                <div class="stat-item">
                    <div class="stat-number"><?= $eventStats['total_upcoming'] ?></div>
                    <div class="stat-label">Upcoming Events</div>
                </div>
                <div class="stat-item">
                    <div class="stat-number"><?= $eventStats['total_hosts'] ?></div>
                    <div class="stat-label">Active Hosts</div>
                </div>
                <div class="stat-item">
                    <div class="stat-number"><?= $eventStats['avg_rating'] ?>/5</div>
                    <div class="stat-label">Average Rating</div>
                </div>
                <div class="stat-item">
                    <div class="stat-number"><?= number_format($eventStats['total_capacity']) ?></div>
                    <div class="stat-label">Total Capacity</div>
                </div>
            </div>

            <div class="filters">
                <form method="GET" id="filterForm">
                    <div class="filters-row">
                        <div class="filter-group">
                            <label for="search">Search Events</label>
                            <input type="text" id="search" name="search"
                                   value="<?= htmlspecialchars($searchFilter) ?>"
                                   placeholder="Search by title, description, or host...">
                        </div>
                        <div class="filter-group">
                            <label for="type">Event Type</label>
                            <select id="type" name="type">
                                <option value="">All Types</option>
                                <option value="webinar" <?= $typeFilter === 'webinar' ? 'selected' : '' ?>>Webinars</option>
                                <option value="conference" <?= $typeFilter === 'conference' ? 'selected' : '' ?>>Conferences</option>
                                <option value="workshop" <?= $typeFilter === 'workshop' ? 'selected' : '' ?>>Workshops</option>
                                <option value="meeting" <?= $typeFilter === 'meeting' ? 'selected' : '' ?>>Meetings</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-search"></i> Filter
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <?php if (empty($events)): ?>
                <div class="empty-state">
                    <i class="fas fa-calendar-times"></i>
                    <h3>No Events Found</h3>
                    <p>Try adjusting your search filters or check back later for new events.</p>
                    <?php if ($isLoggedIn && $accountType === 'host'): ?>
                        <a href="create_event.php" class="btn btn-primary" style="margin-top: 1rem;">
                            <i class="fas fa-plus"></i> Create Your First Event
                        </a>
                    <?php elseif (!$isLoggedIn): ?>
                        <button onclick="openSignup()" class="btn btn-primary" style="margin-top: 1rem;">
                            <i class="fas fa-plus"></i> Become a Host
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="events-grid">
                    <?php foreach ($events as $event): ?>
                        <div class="event-card">
                            <?php if (in_array($event['id'], $userRegistrations)): ?>
                                <div class="registered-badge">
                                    <i class="fas fa-check"></i> Registered
                                </div>
                            <?php endif; ?>

                            <div class="event-image">
                                <div class="event-date">
                                    <div class="day"><?= date('j', strtotime($event['event_date'])) ?></div>
                                    <div class="month"><?= date('M', strtotime($event['event_date'])) ?></div>
                                </div>
                                <div style="font-size: 3rem;">
                                    <?php
                                    $icons = [
                                        'webinar' => '🎓',
                                        'conference' => '🎤',
                                        'workshop' => '🔧',
                                        'meeting' => '👥'
                                    ];
                                    echo $icons[$event['event_type']] ?? '📅';
                                    ?>
                                </div>
                            </div>

                            <div class="event-content">
                                <div class="event-meta">
                                    <span class="event-type"><?= ucfirst($event['event_type']) ?></span>
                                    <span class="event-time">
                                        <i class="far fa-clock"></i>
                                        <?= date('g:i A', strtotime($event['event_date'])) ?>
                                    </span>
                                </div>

                                <h3 class="event-title"><?= htmlspecialchars($event['title']) ?></h3>

                                <div class="event-host">
                                    <i class="fas fa-user"></i>
                                    <?= htmlspecialchars($event['host_name']) ?>
                                    <?php if ($event['host_company']): ?>
                                        - <?= htmlspecialchars($event['host_company']) ?>
                                    <?php endif; ?>
                                </div>

                                <div class="event-stats">
                                    <div class="stat">
                                        <i class="fas fa-users"></i>
                                        <?= $event['current_participants'] ?>/<?= $event['max_participants'] ?> participants
                                    </div>
                                    <div class="stat">
                                        <i class="fas fa-star"></i>
                                        <?= $event['average_rating'] ?: 'No ratings' ?>
                                    </div>
                                </div>

                                <div class="event-stats">
                                    <div class="event-price">
                                        <i class="fas fa-gift" style="color: #10b981;"></i> FREE
                                    </div>
                                </div>

                                <div class="event-actions">
                                    <?php if (in_array($event['id'], $userRegistrations)): /* If user is already registered */ ?>
                                        <a href="event_details.php?id=<?= $event['id'] ?>" class="btn btn-success">
                                            <i class="fas fa-check"></i> View Details
                                        </a>
                                    <?php elseif ($event['current_participants'] >= $event['max_participants']): /* If event is full */ ?>
                                        <button class="btn btn-secondary" disabled>
                                            <i class="fas fa-times"></i> Full
                                        </button>
                                    <?php else: /* For all other cases (not registered, not full), direct to details page */ ?>
                                        <a href="event_details.php?id=<?= $event['id'] ?>" class="btn btn-primary">
                                            <i class="fas fa-eye"></i> View Details
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </main>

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

    <div id="registrationModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeModal('registrationModal')">&times;</button>
            <h2>Event Registration</h2>

            <div class="event-info">
                <h3 id="modalEventTitle">Event Title</h3>
                <p id="modalEventDate">Event Date</p>
                <p><small><i class="fas fa-bell"></i> Auto reminder will be created for you!</small></p>
            </div>

            <form id="registrationForm">
                <input type="hidden" id="eventId" name="event_id">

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

    <div id="successModal" class="modal success-modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeModal('successModal')">&times;</button>

            <div class="success-icon">
                <i class="fas fa-check"></i>
            </div>

            <h2>Registration Successful!</h2>
            <p>You have successfully registered for <strong id="successEventTitle">Event Name</strong></p>

            <div class="ticket-info">
                <h3>Your Ticket Information</h3>
                <div class="ticket-code" id="successTicketCode">TICKET123</div>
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

        function openRegistrationModal(eventId, eventTitle, eventDate) {
            document.getElementById('eventId').value = eventId;
            document.getElementById('modalEventTitle').textContent = eventTitle;
            document.getElementById('modalEventDate').textContent = eventDate;
            document.getElementById('registrationModal').classList.add('active');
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
        document.getElementById('loginForm').addEventListener('submit', function(e) {
            e.preventDefault();

            const formData = new FormData(e.target);
            formData.append('action', 'login');

            const submitBtn = e.target.querySelector('button[type="submit"]');
            const originalText = submitBtn.textContent;
            submitBtn.textContent = 'Signing In...';
            submitBtn.disabled = true;

            fetch('events.php', {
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

            fetch('events.php', {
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
        document.getElementById('registrationForm').addEventListener('submit', function(e) {
            e.preventDefault();

            const formData = new FormData(e.target);
            formData.append('action', 'register_event');

            const submitBtn = e.target.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Registering...';
            submitBtn.disabled = true;

            fetch('events.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    closeModal('registrationModal');
                    document.getElementById('successEventTitle').textContent = data.event_title;
                    document.getElementById('successTicketCode').textContent = data.ticket_code;

                    let reminderHtml = '';
                    if (data.hours_until_event <= 2 && data.hours_until_event > 0) {
                        reminderHtml = `
                            <div style="background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: 10px; padding: 1rem; margin: 1rem 0;">
                                <h4 style="color: #f59e0b; margin-bottom: 0.5rem;">🔔 Reminder Set!</h4>
                                <p style="color: var(--gray-700); font-size: 0.9rem;">
                                    Your event starts in ${data.hours_until_event} hours. Check "My Events" for your reminder!
                                </p>
                            </div>
                        `;
                    }
                    const modalContent = document.querySelector('#successModal .modal-content');
                    const buttons = modalContent.querySelector('div[style*="grid-template-columns"]');
                    if (reminderHtml && buttons) {
                        buttons.insertAdjacentHTML('beforebegin', reminderHtml);
                    }

                    document.getElementById('successModal').classList.add('active');
                    e.target.reset();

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
    </script>
</body>
</html>