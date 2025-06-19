<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Database connection - SESUAI dengan setup_database.php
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

$message = '';
$messageType = '';
$redirectToDashboard = false;
$successData = null; // For popup data

// Check if user is logged in as host
$isLoggedIn = false;
$hostId = null;
$hostName = '';

if (isset($_SESSION['host_id'])) {
    $isLoggedIn = true;
    $hostId = $_SESSION['host_id'];
    $hostName = $_SESSION['host_name'] ?? 'Host';
} else {
    // FOR TESTING - Create temporary session (remove this in production)
    $_SESSION['host_id'] = 1;
    $_SESSION['host_name'] = 'Test Host';
    $hostId = 1;
    $hostName = 'Test Host';
    $isLoggedIn = true;
    $message = "⚠️ Using test session (host_id = 1). In production, require proper login.";
    $messageType = 'warning';
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_event'])) {
    
    // Get and sanitize form data
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $event_type = $_POST['event_type'];
    $event_date = $_POST['event_date'];
    $event_time = $_POST['event_time'];
    $duration_hours = intval($_POST['duration_hours']);
    $max_participants = intval($_POST['max_participants']);
    $meeting_platform = $_POST['meeting_platform'];
    
    // Facilities - we'll ignore this since it's not in the database structure
    $facilities = isset($_POST['facilities']) ? $_POST['facilities'] : [];
    
    // Basic validation
    $errors = [];
    
    if (empty($title)) $errors[] = "Event title is required";
    if (empty($description)) $errors[] = "Event description is required";
    if (empty($event_date)) $errors[] = "Event date is required";
    if (empty($event_time)) $errors[] = "Event time is required";
    if ($duration_hours < 1 || $duration_hours > 8) $errors[] = "Duration must be between 1 and 8 hours";
    if ($max_participants < 1) $errors[] = "Maximum participants must be at least 1";
    
    // Check if event date is in the future
    $full_datetime = $event_date . ' ' . $event_time;
    if (strtotime($full_datetime) <= time()) {
        $errors[] = "Event date and time must be in the future";
    }
    
    if (empty($errors)) {
        try {
            // Generate meeting details based on platform
            $meeting_id = generateMeetingId($meeting_platform);
            $meeting_password = generateMeetingPassword();
            $meeting_link = generateMeetingLink($meeting_platform, $meeting_id);
            
            // Insert event into database - SESUAI STRUKTUR DATABASE YANG BENAR
            $sql = "INSERT INTO events (
                host_id, 
                title, 
                description, 
                event_date, 
                duration_hours, 
                event_type, 
                max_participants, 
                ticket_price,
                meeting_link, 
                meeting_password, 
                meeting_id, 
                meeting_platform,
                status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'upcoming')";
            
            $stmt = $pdo->prepare($sql);
            $result = $stmt->execute([
                $hostId,
                $title,
                $description,
                $full_datetime,
                $duration_hours,
                $event_type,
                $max_participants,
                0.00, // ticket_price - default to free
                $meeting_link,
                $meeting_password,
                $meeting_id,
                $meeting_platform
            ]);
            
            if ($result) {
                $event_id = $pdo->lastInsertId();
                
                // Get the generated event_code (created by trigger)
                $stmt = $pdo->prepare("SELECT event_code FROM events WHERE id = ?");
                $stmt->execute([$event_id]);
                $event_code = $stmt->fetchColumn();
                
                // Set success data for popup
                $successData = [
                    'event_id' => $event_id,
                    'event_code' => $event_code,
                    'title' => $title,
                    'datetime' => date('F j, Y \a\t g:i A', strtotime($full_datetime)),
                    'max_participants' => $max_participants,
                    'platform' => $meeting_platform,
                    'meeting_link' => $meeting_link,
                    'meeting_id' => $meeting_id
                ];
                
                $message = "🎉 Event Created Successfully!";
                $messageType = 'success';
                $redirectToDashboard = true;
                
                // Clear form data after successful submission
                $_POST = [];
                
            } else {
                $message = "❌ Failed to create event. Please try again.";
                $messageType = 'error';
            }
            
        } catch(PDOException $e) {
            $message = "❌ Database Error: " . $e->getMessage();
            $messageType = 'error';
            error_log("Create Event Error: " . $e->getMessage()); // Log error for debugging
        }
    } else {
        $message = "❌ Please fix the following errors:<br>• " . implode('<br>• ', $errors);
        $messageType = 'error';
    }
}

// Helper functions for generating meeting details
function generateMeetingId($platform) {
    switch($platform) {
        case 'zoom':
            return str_pad(mt_rand(1000000000, 9999999999), 10, '0', STR_PAD_LEFT);
        case 'meet':
            return substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 3) . '-' . 
                   substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 4) . '-' . 
                   substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 3);
        case 'teams':
            return 'TM' . str_pad(mt_rand(100000000, 999999999), 9, '0', STR_PAD_LEFT);
        default:
            return str_pad(mt_rand(1000000000, 9999999999), 10, '0', STR_PAD_LEFT);
    }
}

function generateMeetingPassword() {
    return str_pad(mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
}

function generateMeetingLink($platform, $meeting_id) {
    switch($platform) {
        case 'zoom':
            return "https://zoom.us/j/" . $meeting_id;
        case 'meet':
            return "https://meet.google.com/" . $meeting_id;
        case 'teams':
            return "https://teams.microsoft.com/l/meetup-join/" . base64_encode($meeting_id);
        default:
            return "https://zoom.us/j/" . $meeting_id;
    }
}

function getMeetingPlatformIcon($platform) {
    switch($platform) {
        case 'zoom': return '📹';
        case 'meet': return '🎯';
        case 'teams': return '💼';
        default: return '📹';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Event - Evently v2.0</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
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

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: #fafbfc;
            margin: 0;
            padding: 0;
            min-height: 100vh;
            color: var(--dark);
        }

        /* Header */
        .header {
            background: white;
            border-bottom: 1px solid var(--gray-200);
            padding: 1rem 0;
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .header-container {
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
            color: var(--primary);
        }

        .breadcrumb {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .breadcrumb a {
            color: var(--primary);
            text-decoration: none;
        }

        .breadcrumb a:hover {
            text-decoration: underline;
        }

        .btn {
            padding: 0.75rem 1.5rem;
            border-radius: 10px;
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
            color: var(--gray-600);
            border: 1px solid var(--gray-300);
            background: white;
        }

        .btn-outline:hover {
            background: var(--gray-50);
        }

        /* Main Content */
        .main-content {
            max-width: 800px;
            margin: 0 auto;
            padding: 2rem;
        }

        .page-header {
            margin-bottom: 2rem;
            text-align: center;
        }

        .page-header h1 {
            font-size: 2.5rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .page-header p {
            color: var(--gray-600);
            font-size: 1.1rem;
        }

        /* Debug message */
        .debug-message {
            background: #fef3c7;
            border: 1px solid #f59e0b;
            color: #92400e;
            padding: 0.75rem;
            border-radius: 8px;
            margin-bottom: 2rem;
            font-size: 0.9rem;
        }

        /* Form Container */
        .form-container {
            background: white;
            border-radius: 15px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        /* Form Section */
        .form-section {
            padding: 2rem;
            border-bottom: 1px solid var(--gray-200);
        }

        .form-section:last-child {
            border-bottom: none;
        }

        .section-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 0.5rem;
        }

        .section-icon {
            width: 24px;
            height: 24px;
            background: var(--primary);
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 12px;
        }

        .section-title {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--dark);
        }

        .section-description {
            color: var(--gray-600);
            font-size: 0.9rem;
            margin-bottom: 1.5rem;
        }

        /* Form Groups */
        .form-group {
            margin-bottom: 1.5rem;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }

        .form-group label {
            display: block;
            margin-bottom: 0.5rem;
            color: var(--dark);
            font-weight: 500;
            font-size: 0.9rem;
        }

        .form-group label .required {
            color: #ef4444;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 0.75rem;
            border: 2px solid var(--gray-200);
            border-radius: 8px;
            font-size: 0.9rem;
            transition: all 0.2s ease;
            box-sizing: border-box;
            background: white;
            font-family: inherit;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
        }

        .form-helper {
            font-size: 0.8rem;
            color: var(--gray-500);
            margin-top: 0.25rem;
        }

        /* Event Type Cards */
        .event-type-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 1rem;
            margin-top: 0.5rem;
        }

        .event-type-card {
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 12px;
            background: white;
            cursor: pointer;
            transition: all 0.2s;
            text-align: center;
            position: relative;
        }

        .event-type-card:hover {
            border-color: var(--primary);
            background: var(--gray-50);
        }

        .event-type-card.selected {
            border-color: var(--primary);
            background: rgba(99, 102, 241, 0.05);
        }

        .event-type-card input[type="radio"] {
            display: none;
        }

        .event-type-icon {
            font-size: 1.5rem;
            margin-bottom: 0.5rem;
        }

        .event-type-title {
            font-weight: 600;
            color: var(--dark);
            font-size: 0.9rem;
            margin-bottom: 0.25rem;
        }

        .event-type-desc {
            font-size: 0.75rem;
            color: var(--gray-600);
        }

        /* Meeting Platform Cards */
        .platform-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
            margin-top: 0.5rem;
        }

        .platform-card {
            padding: 1.25rem;
            border: 2px solid var(--gray-200);
            border-radius: 12px;
            background: white;
            cursor: pointer;
            transition: all 0.2s;
            text-align: center;
            position: relative;
        }

        .platform-card:hover {
            border-color: var(--primary);
            background: var(--gray-50);
        }

        .platform-card.selected {
            border-color: var(--primary);
            background: rgba(99, 102, 241, 0.05);
        }

        .platform-card input[type="radio"] {
            display: none;
        }

        .platform-icon {
            font-size: 2rem;
            margin-bottom: 0.75rem;
        }

        .platform-title {
            font-weight: 600;
            color: var(--dark);
            font-size: 0.9rem;
        }

        /* Auto-generated info */
        .auto-generated-info {
            background: rgba(99, 102, 241, 0.05);
            border: 1px solid rgba(99, 102, 241, 0.2);
            border-radius: 8px;
            padding: 1rem;
            margin-top: 1rem;
        }

        .auto-generated-info .icon {
            color: var(--primary);
            margin-right: 0.5rem;
        }

        .auto-generated-info h4 {
            color: var(--primary);
            font-size: 0.9rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }

        .auto-generated-info p {
            color: var(--gray-600);
            font-size: 0.8rem;
            line-height: 1.4;
        }

        /* Facilities */
        .facilities-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 0.75rem;
            margin-top: 0.5rem;
        }

        .facility-item {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem;
            border: 1px solid var(--gray-200);
            border-radius: 8px;
            background: white;
            cursor: pointer;
            transition: all 0.2s;
        }

        .facility-item:hover {
            background: var(--gray-50);
            border-color: var(--primary);
        }

        .facility-item input[type="checkbox"] {
            width: auto;
            margin: 0;
        }

        .facility-icon {
            font-size: 1.1rem;
        }

        .facility-label {
            font-size: 0.9rem;
            font-weight: 500;
            color: var(--dark);
        }

        /* Submit Button */
        .submit-section {
            padding: 2rem;
            background: var(--gray-50);
            text-align: center;
        }

        .submit-btn {
            background: var(--gradient);
            color: white;
            padding: 1rem 2rem;
            border: none;
            border-radius: 12px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            font-family: inherit;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
            min-width: 280px;
        }

        .submit-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(99, 102, 241, 0.4);
        }

        /* Success Pop-up Overlay */
        .success-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.8);
            backdrop-filter: blur(8px);
            display: none;
            justify-content: center;
            align-items: center;
            z-index: 10000;
            animation: fadeIn 0.3s ease-out;
        }

        .success-overlay.show {
            display: flex;
        }

        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        .success-popup {
            background: white;
            border-radius: 20px;
            padding: 3rem;
            width: 100%;
            max-width: 500px;
            box-shadow: var(--shadow-lg);
            text-align: center;
            border: 1px solid var(--gray-200);
            animation: slideUp 0.4s ease-out;
            margin: 1rem;
            max-height: 90vh;
            overflow-y: auto;
        }

        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(30px) scale(0.95);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .success-popup .logo {
            font-size: 2rem;
            font-weight: 800;
            background: var(--gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            margin-bottom: 1.5rem;
        }

        .success-icon {
            width: 80px;
            height: 80px;
            background: #10b981;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 2rem;
            font-size: 2rem;
            color: white;
            animation: checkmark 0.6s ease-in-out;
            position: relative;
        }

        .success-icon::after {
            content: '';
            position: absolute;
            width: 100%;
            height: 100%;
            border-radius: 50%;
            background: #10b981;
            opacity: 0.3;
            animation: ripple 0.8s ease-out;
        }

        @keyframes checkmark {
            0% {
                transform: scale(0);
                opacity: 0;
            }
            50% {
                transform: scale(1.1);
            }
            100% {
                transform: scale(1);
                opacity: 1;
            }
        }

        @keyframes ripple {
            0% {
                transform: scale(1);
                opacity: 0.3;
            }
            100% {
                transform: scale(1.3);
                opacity: 0;
            }
        }

        .success-content h1 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .success-content .subtitle {
            color: var(--gray-600);
            font-size: 1.1rem;
            margin-bottom: 2rem;
        }

        .event-details {
            background: var(--gray-100);
            border-radius: 15px;
            padding: 1.5rem;
            margin-bottom: 2rem;
            text-align: left;
        }

        .event-details h3 {
            color: var(--dark);
            margin-bottom: 1rem;
            font-size: 1.2rem;
            font-weight: 600;
            text-align: center;
        }

        .detail-item {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 0.75rem;
            padding: 0.5rem;
            background: white;
            border-radius: 8px;
            border: 1px solid var(--gray-200);
        }

        .detail-item:last-child {
            margin-bottom: 0;
        }

        .detail-icon {
            width: 32px;
            height: 32px;
            background: var(--primary);
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 0.9rem;
            flex-shrink: 0;
        }

        .detail-content {
            flex: 1;
        }

        .detail-label {
            font-size: 0.8rem;
            color: var(--gray-600);
            margin-bottom: 0.2rem;
        }

        .detail-value {
            font-weight: 600;
            color: var(--dark);
            font-size: 0.95rem;
        }

        .event-code-highlight {
            background: var(--gradient);
            color: white;
            padding: 1rem;
            border-radius: 12px;
            margin-bottom: 2rem;
        }

        .event-code-highlight h4 {
            font-size: 1rem;
            margin-bottom: 0.5rem;
            opacity: 0.9;
        }

        .event-code {
            font-size: 1.8rem;
            font-weight: 800;
            letter-spacing: 2px;
            font-family: 'Courier New', monospace;
        }

        .popup-redirect-info {
            color: var(--gray-600);
            font-size: 0.95rem;
            margin-bottom: 2rem;
        }

        .popup-redirect-info #popupCountdown {
            font-weight: 600;
            color: var(--primary);
        }

        .popup-action-buttons {
            display: flex;
            gap: 1rem;
            justify-content: center;
        }

        .popup-action-buttons .btn {
            padding: 0.8rem 1.8rem;
            border-radius: 10px;
            text-decoration: none;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
            cursor: pointer;
            font-size: 0.95rem;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }

        .popup-action-buttons .btn-primary {
            background: var(--gradient);
            color: white;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
        }

        .popup-action-buttons .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(99, 102, 241, 0.4);
        }

        .popup-action-buttons .btn-outline {
            color: var(--primary);
            border: 2px solid var(--gray-200);
            background: white;
        }

        .popup-action-buttons .btn-outline:hover {
            border-color: var(--primary);
            background: var(--primary);
            color: white;
            transform: translateY(-2px);
        }

        /* Notifications */
        .notification {
            position: fixed;
            top: 20px;
            right: 20px;
            max-width: 300px;
            padding: 15px;
            border-radius: 12px;
            font-size: 14px;
            line-height: 1.4;
            z-index: 1000;
            box-shadow: 0 8px 32px rgba(0,0,0,0.2);
            backdrop-filter: blur(10px);
            animation: slideIn 0.5s ease-out;
            opacity: 0;
        }

        .notification.show {
            opacity: 1;
        }

        .notification.success {
            background: linear-gradient(135deg, #4caf50, #8bc34a);
            color: white;
            border-left: 5px solid #2e7d32;
        }

        .notification.error {
            background: linear-gradient(135deg, #f44336, #ff7043);
            color: white;
            border-left: 5px solid #c62828;
        }

        .notification.warning {
            background: linear-gradient(135deg, #ff9800, #ffc107);
            color: #333;
            border-left: 5px solid #f57c00;
        }

        .notification .close-btn {
            position: absolute;
            top: 10px;
            right: 15px;
            background: none;
            border: none;
            color: inherit;
            font-size: 20px;
            cursor: pointer;
            opacity: 0.7;
            transition: opacity 0.3s;
        }

        .notification .close-btn:hover {
            opacity: 1;
        }

        .notification .countdown {
            margin-top: 10px;
            font-size: 12px;
            opacity: 0.8;
        }

        @keyframes slideIn {
            from {
                transform: translateX(100%);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }

        @keyframes slideOut {
            from {
                transform: translateX(0);
                opacity: 1;
            }
            to {
                transform: translateX(100%);
                opacity: 0;
            }
        }

        /* Loading overlay */
        .loading-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.8);
            display: none;
            justify-content: center;
            align-items: center;
            z-index: 9999;
        }

        .loading-spinner {
            width: 50px;
            height: 50px;
            border: 5px solid #f3f3f3;
            border-top: 5px solid #3498db;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        /* Responsive */
        @media (max-width: 768px) {
            .main-content {
                padding: 1rem;
            }

            .form-row {
                grid-template-columns: 1fr;
            }

            .event-type-grid,
            .platform-grid {
                grid-template-columns: 1fr;
            }

            .facilities-grid {
                grid-template-columns: 1fr;
            }

            /* Pop-up responsive */
            .success-popup {
                margin: 1rem;
                padding: 2rem;
                max-height: 85vh;
            }

            .success-content h1 {
                font-size: 1.6rem;
            }

            .popup-action-buttons {
                flex-direction: column;
                gap: 0.8rem;
            }

            .popup-action-buttons .btn {
                width: 100%;
                justify-content: center;
            }

            .event-details {
                padding: 1rem;
            }

            .event-code {
                font-size: 1.4rem;
                letter-spacing: 1px;
            }
        }
    </style>
</head>
<body>
    <!-- Success Pop-up Overlay -->
    <div class="success-overlay" id="successOverlay">
        <div class="success-popup">
            <div class="logo">Evently</div>
            
            <div class="success-icon">
                <i class="fas fa-check"></i>
            </div>
            
            <div class="success-content">
                <h1>🎉 Event Created Successfully!</h1>
                <p class="subtitle">Your virtual event is ready and waiting for participants!</p>
            </div>

            <div class="event-code-highlight">
                <h4>Your Event Code</h4>
                <div class="event-code" id="eventCode">EVT123456</div>
            </div>

            <div class="event-details">
                <h3>📋 Event Summary</h3>
                
                <div class="detail-item">
                    <div class="detail-icon">
                        <i class="fas fa-heading"></i>
                    </div>
                    <div class="detail-content">
                        <div class="detail-label">Event Title</div>
                        <div class="detail-value" id="eventTitle">Event Title</div>
                    </div>
                </div>

                <div class="detail-item">
                    <div class="detail-icon">
                        <i class="fas fa-calendar"></i>
                    </div>
                    <div class="detail-content">
                        <div class="detail-label">Date & Time</div>
                        <div class="detail-value" id="eventDateTime">Date & Time</div>
                    </div>
                </div>

                <div class="detail-item">
                    <div class="detail-icon">
                        <i class="fas fa-users"></i>
                    </div>
                    <div class="detail-content">
                        <div class="detail-label">Max Participants</div>
                        <div class="detail-value" id="maxParticipants">50 people</div>
                    </div>
                </div>

                <div class="detail-item">
                    <div class="detail-icon">
                        <i class="fas fa-video"></i>
                    </div>
                    <div class="detail-content">
                        <div class="detail-label">Meeting Platform</div>
                        <div class="detail-value" id="meetingPlatform">Platform</div>
                    </div>
                </div>
            </div>

            <div class="popup-redirect-info">
                Redirecting to dashboard in <span id="popupCountdown">5</span> seconds...
            </div>

            <div class="popup-action-buttons">
                <a href="dashboard.php" class="btn btn-primary">
                    <i class="fas fa-tachometer-alt"></i> Go to Dashboard
                </a>
                <a href="create_event.php" class="btn btn-outline">
                    <i class="fas fa-plus"></i> Create Another
                </a>
            </div>
        </div>
    </div>

    <!-- Loading overlay -->
    <div class="loading-overlay" id="loadingOverlay">
        <div class="loading-spinner"></div>
    </div>

    <!-- Notification container -->
    <div class="notification-container" id="notificationContainer"></div>

    <!-- Header -->
    <header class="header">
        <div class="header-container">
            <div class="logo">Evently</div>
            <div class="breadcrumb">
                <a href="dashboard.php">Dashboard</a>
                <i class="fas fa-chevron-right"></i>
                <span>Create Event</span>
            </div>
            <a href="dashboard.php" class="btn btn-outline">
                <i class="fas fa-arrow-left"></i> Back
            </a>
        </div>
    </header>

    <!-- Main Content -->
    <main class="main-content">
        <div class="page-header">
            <h1>Create New Event</h1>
            <p>Build amazing virtual experiences that connect and inspire</p>
        </div>

        <!-- Debug Message (remove in production) -->
        <?php if (!empty($message) && $messageType === 'warning'): ?>
        <div class="debug-message">
            <strong>DEBUG:</strong> <?= $message ?>
        </div>
        <?php endif; ?>

        <!-- Form Container -->
        <div class="form-container">
            <form method="POST" id="eventForm">
                
                <!-- Basic Information Section -->
                <div class="form-section">
                    <div class="section-header">
                        <div class="section-icon">
                            <i class="fas fa-info"></i>
                        </div>
                        <div class="section-title">Basic Information</div>
                    </div>
                    <div class="section-description">Tell participants what your event is about</div>

                    <div class="form-group">
                        <label for="title">Event Title <span class="required">*</span></label>
                        <input type="text" id="title" name="title" required 
                               value="<?= htmlspecialchars($_POST['title'] ?? '') ?>"
                               placeholder="Enter a clear, descriptive title">
                        <div class="form-helper">Choose a clear, descriptive title</div>
                    </div>

                    <div class="form-group">
                        <label for="description">Event Description <span class="required">*</span></label>
                        <textarea id="description" name="description" rows="4" required 
                                  placeholder="Describe your event, target audience, and key takeaways"><?= htmlspecialchars($_POST['description'] ?? '') ?></textarea>
                        <div class="form-helper">Include key topics, target audience, and main takeaways</div>
                    </div>

                    <div class="form-group">
                        <label>Event Type <span class="required">*</span></label>
                        <div class="event-type-grid">
                            <label class="event-type-card" onclick="selectEventType('webinar', this)">
                                <input type="radio" name="event_type" value="webinar" required 
                                       <?= ($_POST['event_type'] ?? '') === 'webinar' ? 'checked' : '' ?>>
                                <div class="event-type-icon">🎓</div>
                                <div class="event-type-title">Webinar</div>
                                <div class="event-type-desc">Educational presentation</div>
                            </label>
                            <label class="event-type-card" onclick="selectEventType('workshop', this)">
                                <input type="radio" name="event_type" value="workshop" required 
                                       <?= ($_POST['event_type'] ?? '') === 'workshop' ? 'checked' : '' ?>>
                                <div class="event-type-icon">🛠️</div>
                                <div class="event-type-title">Workshop</div>
                                <div class="event-type-desc">Hands-on learning</div>
                            </label>
                            <label class="event-type-card" onclick="selectEventType('conference', this)">
                                <input type="radio" name="event_type" value="conference" required 
                                       <?= ($_POST['event_type'] ?? '') === 'conference' ? 'checked' : '' ?>>
                                <div class="event-type-icon">📝</div>
                                <div class="event-type-title">Conference</div>
                                <div class="event-type-desc">Multi-session event</div>
                            </label>
                            <label class="event-type-card" onclick="selectEventType('meeting', this)">
                                <input type="radio" name="event_type" value="meeting" required 
                                       <?= ($_POST['event_type'] ?? '') === 'meeting' ? 'checked' : '' ?>>
                                <div class="event-type-icon">👥</div>
                                <div class="event-type-title">Meeting</div>
                                <div class="event-type-desc">Team discussion</div>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Schedule & Capacity Section -->
                <div class="form-section">
                    <div class="section-header">
                        <div class="section-icon">
                            <i class="fas fa-calendar"></i>
                        </div>
                        <div class="section-title">Schedule & Capacity</div>
                    </div>
                    <div class="section-description">When will your event happen and how many people can join?</div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="event_date">Event Date <span class="required">*</span></label>
                            <input type="date" id="event_date" name="event_date" required 
                                   value="<?= $_POST['event_date'] ?? '' ?>">
                        </div>
                        <div class="form-group">
                            <label for="event_time">Event Time <span class="required">*</span></label>
                            <input type="time" id="event_time" name="event_time" required 
                                   value="<?= $_POST['event_time'] ?? '' ?>">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="duration_hours">Duration (Hours) <span class="required">*</span></label>
                            <select id="duration_hours" name="duration_hours" required>
                                <option value="1" <?= ($_POST['duration_hours'] ?? '1') === '1' ? 'selected' : '' ?>>1 hour</option>
                                <option value="2" <?= ($_POST['duration_hours'] ?? '') === '2' ? 'selected' : '' ?>>2 hours</option>
                                <option value="3" <?= ($_POST['duration_hours'] ?? '') === '3' ? 'selected' : '' ?>>3 hours</option>
                                <option value="4" <?= ($_POST['duration_hours'] ?? '') === '4' ? 'selected' : '' ?>>4 hours</option>
                                <option value="5" <?= ($_POST['duration_hours'] ?? '') === '5' ? 'selected' : '' ?>>5 hours</option>
                                <option value="6" <?= ($_POST['duration_hours'] ?? '') === '6' ? 'selected' : '' ?>>6 hours</option>
                                <option value="7" <?= ($_POST['duration_hours'] ?? '') === '7' ? 'selected' : '' ?>>7 hours</option>
                                <option value="8" <?= ($_POST['duration_hours'] ?? '') === '8' ? 'selected' : '' ?>>8 hours</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="max_participants">Maximum Participants <span class="required">*</span></label>
                            <select id="max_participants" name="max_participants" required>
                                <option value="25" <?= ($_POST['max_participants'] ?? '50') === '25' ? 'selected' : '' ?>>25 participants</option>
                                <option value="50" <?= ($_POST['max_participants'] ?? '50') === '50' ? 'selected' : '' ?>>50 participants</option>
                                <option value="100" <?= ($_POST['max_participants'] ?? '') === '100' ? 'selected' : '' ?>>100 participants</option>
                                <option value="200" <?= ($_POST['max_participants'] ?? '') === '200' ? 'selected' : '' ?>>200 participants</option>
                                <option value="500" <?= ($_POST['max_participants'] ?? '') === '500' ? 'selected' : '' ?>>500 participants</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Meeting Platform Section -->
                <div class="form-section">
                    <div class="section-header">
                        <div class="section-icon">
                            <i class="fas fa-video"></i>
                        </div>
                        <div class="section-title">Meeting Platform</div>
                    </div>
                    <div class="section-description">Choose meeting platform - we'll auto-generate the meeting room</div>

                    <div class="form-group">
                        <div class="platform-grid">
                            <label class="platform-card" onclick="selectPlatform('zoom', this)">
                                <input type="radio" name="meeting_platform" value="zoom" required 
                                       <?= ($_POST['meeting_platform'] ?? '') === 'zoom' ? 'checked' : '' ?>>
                                <div class="platform-icon">📹</div>
                                <div class="platform-title">Zoom</div>
                            </label>
                            <label class="platform-card" onclick="selectPlatform('meet', this)">
                                <input type="radio" name="meeting_platform" value="meet" required 
                                       <?= ($_POST['meeting_platform'] ?? '') === 'meet' ? 'checked' : '' ?>>
                                <div class="platform-icon">🎯</div>
                                <div class="platform-title">Google Meet</div>
                            </label>
                            <label class="platform-card" onclick="selectPlatform('teams', this)">
                                <input type="radio" name="meeting_platform" value="teams" required 
                                       <?= ($_POST['meeting_platform'] ?? '') === 'teams' ? 'checked' : '' ?>>
                                <div class="platform-icon">💼</div>
                                <div class="platform-title">Microsoft Teams</div>
                            </label>
                        </div>
                    </div>

                    <div class="auto-generated-info">
                        <h4><i class="fas fa-magic icon"></i>Auto-Generated Meeting Details</h4>
                        <p>We'll automatically create meeting room, generate secure links and passwords. Meeting details will be shared with participants after registration.</p>
                    </div>
                </div>

                <!-- Event Facilities Section -->
                <div class="form-section">
                    <div class="section-header">
                        <div class="section-icon">
                            <i class="fas fa-star"></i>
                        </div>
                        <div class="section-title">Event Facilities</div>
                    </div>
                    <div class="section-description">Choose additional features (or reference - will be shown in success message)</div>

                    <div class="form-group">
                        <div class="facilities-grid">
                            <label class="facility-item">
                                <input type="checkbox" name="facilities[]" value="session_recording">
                                <span class="facility-icon">📹</span>
                                <span class="facility-label">Session Recording</span>
                            </label>
                            <label class="facility-item">
                                <input type="checkbox" name="facilities[]" value="qa_session">
                                <span class="facility-icon">❓</span>
                                <span class="facility-label">Q&A Session</span>
                            </label>
                            <label class="facility-item">
                                <input type="checkbox" name="facilities[]" value="breakout_rooms">
                                <span class="facility-icon">🏢</span>
                                <span class="facility-label">Breakout Rooms</span>
                            </label>
                            <label class="facility-item">
                                <input type="checkbox" name="facilities[]" value="study_materials">
                                <span class="facility-icon">📚</span>
                                <span class="facility-label">Study Materials</span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Submit Section -->
                <div class="submit-section">
                    <button type="submit" name="create_event" class="submit-btn">
                        <i class="fas fa-rocket"></i> Create Event & Generate Meeting Room
                    </button>
                </div>
            </form>
        </div>
    </main>

    <script>
        // Event type selection function
        function selectEventType(type, element) {
            // Remove selected class from all event type cards
            document.querySelectorAll('.event-type-card').forEach(card => {
                card.classList.remove('selected');
            });
            
            // Add selected class to clicked card
            element.classList.add('selected');
            
            // Check the radio button
            element.querySelector('input[type="radio"]').checked = true;
        }

        // Platform selection function
        function selectPlatform(platform, element) {
            // Remove selected class from all platform cards
            document.querySelectorAll('.platform-card').forEach(card => {
                card.classList.remove('selected');
            });
            
            // Add selected class to clicked card
            element.classList.add('selected');
            
            // Check the radio button
            element.querySelector('input[type="radio"]').checked = true;
        }

        // Function to show success popup
        function showSuccessPopup(eventData) {
            // Update popup content with event data
            if (eventData.event_code) {
                document.getElementById('eventCode').textContent = eventData.event_code;
            }
            if (eventData.title) {
                document.getElementById('eventTitle').textContent = eventData.title;
            }
            if (eventData.datetime) {
                document.getElementById('eventDateTime').textContent = eventData.datetime;
            }
            if (eventData.max_participants) {
                document.getElementById('maxParticipants').textContent = eventData.max_participants + ' people';
            }
            if (eventData.platform) {
                const platformIcons = {
                    'zoom': '📹 Zoom',
                    'meet': '🎯 Google Meet',
                    'teams': '💼 Microsoft Teams'
                };
                document.getElementById('meetingPlatform').textContent = platformIcons[eventData.platform] || '📹 ' + eventData.platform;
            }

            // Show the overlay
            document.getElementById('successOverlay').classList.add('show');
            
            // Start countdown
            startPopupCountdown();
        }

        // Countdown and redirect function for popup
        function startPopupCountdown() {
            let countdown = 5;
            const countdownElement = document.getElementById('popupCountdown');
            
            const timer = setInterval(() => {
                countdown--;
                countdownElement.textContent = countdown;
                
                if (countdown <= 0) {
                    clearInterval(timer);
                    window.location.href = 'dashboard.php';
                }
            }, 1000);
        }

        // Close popup if clicked outside
        document.getElementById('successOverlay').addEventListener('click', function(e) {
            if (e.target === this) {
                window.location.href = 'dashboard.php';
            }
        });

        // Enhanced notification and redirect system
        function showNotification(message, type, autoRedirect = false) {
            const container = document.getElementById('notificationContainer');
            const notification = document.createElement('div');
            notification.className = `notification ${type}`;
            
            let countdownHtml = '';
            if (autoRedirect) {
                countdownHtml = '<div class="countdown" id="countdown">Redirecting to dashboard in <span id="countdownTimer">3</span> seconds...</div>';
            }
            
            notification.innerHTML = `
                <button class="close-btn" onclick="closeNotification(this)">&times;</button>
                <div>${message}</div>
                ${countdownHtml}
            `;
            
            container.appendChild(notification);
            
            // Show notification with animation
            setTimeout(() => notification.classList.add('show'), 100);
            
            // Auto redirect if success
            if (autoRedirect) {
                let countdown = 3;
                const countdownElement = document.getElementById('countdownTimer');
                
                const timer = setInterval(() => {
                    countdown--;
                    if (countdownElement) {
                        countdownElement.textContent = countdown;
                    }
                    
                    if (countdown <= 0) {
                        clearInterval(timer);
                        showLoadingOverlay();
                        setTimeout(() => {
                            window.location.href = 'dashboard.php';
                        }, 500);
                    }
                }, 1000);
            } else {
                // Auto close error notifications after 8 seconds
                setTimeout(() => {
                    closeNotification(notification.querySelector('.close-btn'));
                }, 8000);
            }
        }

        function closeNotification(btn) {
            const notification = btn.parentElement;
            notification.style.animation = 'slideOut 0.3s ease-out forwards';
            setTimeout(() => {
                if (notification.parentElement) {
                    notification.parentElement.removeChild(notification);
                }
            }, 300);
        }

        function showLoadingOverlay() {
            document.getElementById('loadingOverlay').style.display = 'flex';
        }

        function hideLoadingOverlay() {
            document.getElementById('loadingOverlay').style.display = 'none';
        }

        // Show success popup if event was created successfully
        <?php if (!empty($successData)): ?>
        document.addEventListener('DOMContentLoaded', function() {
            const eventData = {
                event_code: '<?= $successData['event_code'] ?>',
                title: '<?= addslashes($successData['title']) ?>',
                datetime: '<?= $successData['datetime'] ?>',
                max_participants: <?= $successData['max_participants'] ?>,
                platform: '<?= $successData['platform'] ?>'
            };
            
            // Hide loading overlay if visible
            hideLoadingOverlay();
            
            // Show success popup after short delay
            setTimeout(() => {
                showSuccessPopup(eventData);
            }, 300);
        });
        <?php endif; ?>

        // Show notification if there's a message from PHP (for errors only now)
        <?php if (!empty($message) && $messageType !== 'warning' && empty($successData)): ?>
        document.addEventListener('DOMContentLoaded', function() {
            showNotification(
                '<?= addslashes($message) ?>', 
                '<?= $messageType ?>', 
                false
            );
        });
        <?php endif; ?>

        // Enhanced form submission with loading
        document.getElementById('eventForm').addEventListener('submit', function(e) {
            // Show loading overlay on form submission
            showLoadingOverlay();
            
            // Hide loading if there's an error (page reload will handle success)
            setTimeout(() => {
                hideLoadingOverlay();
            }, 5000);
        });

        // Set minimum date to today
        document.getElementById('event_date').min = new Date().toISOString().split('T')[0];

        // Auto-focus first empty field
        document.addEventListener('DOMContentLoaded', function() {
            const firstEmptyField = document.querySelector('input:not([value]):not([type="checkbox"]):not([type="radio"]), select:not([value]), textarea:empty');
            if (firstEmptyField) {
                firstEmptyField.focus();
            }

            // Restore selected event type if form was submitted with errors
            <?php if (!empty($_POST['event_type'])): ?>
            const selectedType = '<?= $_POST['event_type'] ?>';
            const typeCard = document.querySelector(`input[name="event_type"][value="${selectedType}"]`).closest('.event-type-card');
            if (typeCard) {
                typeCard.classList.add('selected');
            }
            <?php endif; ?>

            // Restore selected platform if form was submitted with errors
            <?php if (!empty($_POST['meeting_platform'])): ?>
            const selectedPlatform = '<?= $_POST['meeting_platform'] ?>';
            const platformCard = document.querySelector(`input[name="meeting_platform"][value="${selectedPlatform}"]`).closest('.platform-card');
            if (platformCard) {
                platformCard.classList.add('selected');
            }
            <?php endif; ?>
        });
    </script>
</body>
</html>