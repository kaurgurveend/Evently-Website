<?php
session_start();
if (!isset($_SESSION['host_id'])) {
    header('Location: index.php');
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

$hostId = $_SESSION['host_id'];
$message = '';
$messageType = '';
$hostData = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM hosts WHERE id = ?");
    $stmt->execute([$hostId]);
    $hostData = $stmt->fetch(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    die("Failed to load host data");
}

if ($_POST) {
    if (isset($_POST['update_profile'])) {
        $firstName = trim($_POST['first_name']);
        $lastName = trim($_POST['last_name']);
        $email = trim($_POST['email']);
        $company = trim($_POST['company']);
        $errors = [];
        if (empty($firstName)) $errors[] = 'First name is required';
        if (empty($lastName)) $errors[] = 'Last name is required';
        if (empty($email)) $errors[] = 'Email is required';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email format';
        if (empty($company)) $errors[] = 'Company is required';
        
        if ($email !== $hostData['email']) {
            $stmt = $pdo->prepare("SELECT id FROM hosts WHERE email = ? AND id != ?");
            $stmt->execute([$email, $hostId]);
            if ($stmt->rowCount() > 0) {
                $errors[] = 'Email is already taken';
            }
        }
        
        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare("UPDATE hosts SET first_name = ?, last_name = ?, email = ?, company = ? WHERE id = ?");
                $stmt->execute([$firstName, $lastName, $email, $company, $hostId]);
                  
                $_SESSION['host_name'] = $firstName . ' ' . $lastName;
                $_SESSION['host_email'] = $email;
                $_SESSION['host_company'] = $company;
                
                $message = 'Profile updated successfully!';
                $messageType = 'success';

                $hostData['first_name'] = $firstName;
                $hostData['last_name'] = $lastName;
                $hostData['email'] = $email;
                $hostData['company'] = $company;
                
            } catch(PDOException $e) {
                $message = 'Failed to update profile. Please try again.';
                $messageType = 'error';
            }
        } else {
            $message = implode('<br>', $errors);
            $messageType = 'error';
        }
    }
    
    if (isset($_POST['change_password'])) {
        $currentPassword = $_POST['current_password'];
        $newPassword = $_POST['new_password'];
        $confirmPassword = $_POST['confirm_password'];
        
        $errors = [];
        if (empty($currentPassword)) $errors[] = 'Current password is required';
        if (empty($newPassword)) $errors[] = 'New password is required';
        if (strlen($newPassword) < 6) $errors[] = 'New password must be at least 6 characters';
        if ($newPassword !== $confirmPassword) $errors[] = 'New passwords do not match';
        
        if (empty($errors)) {
            if (password_verify($currentPassword, $hostData['password'])) {
                try {
                    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("UPDATE hosts SET password = ? WHERE id = ?");
                    $stmt->execute([$hashedPassword, $hostId]);
                    
                    $message = 'Password changed successfully!';
                    $messageType = 'success';
                    
                } catch(PDOException $e) {
                    $message = 'Failed to change password. Please try again.';
                    $messageType = 'error';
                }
            } else {
                $message = 'Current password is incorrect';
                $messageType = 'error';
            }
        } else {
            $message = implode('<br>', $errors);
            $messageType = 'error';
        }
    }
    
    if (isset($_POST['delete_account'])) {
        $confirmPassword = $_POST['delete_password'];
        
        if (password_verify($confirmPassword, $hostData['password'])) {
            try {
                $stmt = $pdo->prepare("DELETE FROM hosts WHERE id = ?");
                $stmt->execute([$hostId]);
                
                session_destroy();
                
                header('Location: index.php?account_deleted=1');
                exit;
                
            } catch(PDOException $e) {
                $message = 'Failed to delete account. Please try again.';
                $messageType = 'error';
            }
        } else {
            $message = 'Password is incorrect';
            $messageType = 'error';
        }
    }
}
$accountStats = [
    'total_events' => 0,
    'total_participants' => 0,
    'avg_rating' => 0,
    'member_since' => $hostData['created_at'] ?? date('Y-m-d')
];

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM events WHERE host_id = ?");
    $stmt->execute([$hostId]);
    $accountStats['total_events'] = $stmt->fetchColumn();
    
    $stmt = $pdo->prepare("SELECT SUM(current_participants) FROM events WHERE host_id = ?");
    $stmt->execute([$hostId]);
    $accountStats['total_participants'] = $stmt->fetchColumn() ?: 0;
    
    $stmt = $pdo->prepare("
        SELECT AVG(r.rating) 
        FROM event_ratings r 
        JOIN events e ON r.event_id = e.id 
        WHERE e.host_id = ?
    ");
    $stmt->execute([$hostId]);
    $accountStats['avg_rating'] = round($stmt->fetchColumn() ?: 0, 1);
    
} catch(PDOException $e) {
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings - Evently v2.0</title>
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
            background: #fafbfc;
            color: var(--dark);
        }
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
            padding: 0.5rem 1rem;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 500;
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

        .btn-primary {
            background: var(--gradient);
            color: white;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
            padding: 1rem 2rem;
            border-radius: 12px;
            font-weight: 600;
            font-size: 1rem;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(99, 102, 241, 0.4);
        }

        .btn-danger {
            background: #ef4444;
            color: white;
        }

        .btn-danger:hover {
            background: #dc2626;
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
        .main-content {
            max-width: 1200px;
            margin: 0 auto;
            padding: 2rem;
        }

        .page-header {
            margin-bottom: 3rem;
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

        .alert {
            padding: 1rem;
            border-radius: 12px;
            margin-bottom: 2rem;
            font-weight: 500;
            line-height: 1.4;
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
        .settings-layout {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 2rem;
        }
        .profile-card {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            box-shadow: var(--shadow);
            height: fit-content;
            position: sticky;
            top: 2rem;
        }

        .profile-avatar {
            width: 100px;
            height: 100px;
            background: var(--gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.5rem;
            font-weight: 700;
            color: white;
            margin: 0 auto 1.5rem auto;
        }

        .profile-details {
            text-align: center;
            margin-bottom: 2rem;
        }

        .profile-name {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .profile-company {
            color: var(--gray-600);
            margin-bottom: 1rem;
        }

        .profile-stats {
            border-top: 1px solid var(--gray-200);
            padding-top: 1.5rem;
        }

        .stat-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1rem;
        }

        .stat-item:last-child {
            margin-bottom: 0;
        }

        .stat-label {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .stat-value {
            font-weight: 600;
            color: var(--dark);
        }
        .settings-sections {
            display: flex;
            flex-direction: column;
            gap: 2rem;
        }

        .setting-section {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            box-shadow: var(--shadow);
        }

        .section-header {
            margin-bottom: 2rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid var(--gray-200);
        }

        .section-header h3 {
            font-size: 1.5rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .section-header p {
            color: var(--gray-600);
            font-size: 0.9rem;
        }
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.5rem;
            margin-bottom: 1.5rem;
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

        .form-group input {
            width: 100%;
            padding: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 12px;
            font-family: inherit;
            font-size: 1rem;
            transition: all 0.3s ease;
        }

        .form-group input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
        }
        .danger-zone {
            border: 2px solid #fecaca;
            border-radius: 15px;
            padding: 2rem;
            background: rgba(239, 68, 68, 0.05);
        }

        .danger-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1rem;
        }

        .danger-header h4 {
            color: #dc2626;
            font-size: 1.2rem;
            font-weight: 600;
        }

        .danger-header i {
            color: #dc2626;
            font-size: 1.5rem;
        }

        .danger-warning {
            color: #7f1d1d;
            font-size: 0.9rem;
            margin-bottom: 1.5rem;
            line-height: 1.5;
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
            font-size: 1.5rem;
            font-weight: 700;
            color: #dc2626;
            margin-bottom: 1rem;
            text-align: center;
        }

        .modal p {
            color: var(--gray-700);
            margin-bottom: 2rem;
            text-align: center;
            line-height: 1.6;
        }

        .modal-actions {
            display: flex;
            gap: 1rem;
        }

        .modal-btn {
            flex: 1;
            padding: 1rem;
            border: none;
            border-radius: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .modal-btn-cancel {
            background: var(--gray-200);
            color: var(--gray-700);
        }

        .modal-btn-cancel:hover {
            background: var(--gray-300);
        }

        .modal-btn-danger {
            background: #ef4444;
            color: white;
        }

        .modal-btn-danger:hover {
            background: #dc2626;
        }
        @media (max-width: 768px) {
            .main-content {
                padding: 1rem;
            }

            .settings-layout {
                grid-template-columns: 1fr;
            }

            .form-row {
                grid-template-columns: 1fr;
            }

            .profile-card {
                position: static;
            }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="header-container">
            <div class="logo">Evently</div>
            <div class="breadcrumb">
                <a href="dashboard.php">Dashboard</a>
                <i class="fas fa-chevron-right"></i>
                <span>Settings</span>
            </div>
            <a href="dashboard.php" class="btn btn-outline">
                <i class="fas fa-arrow-left"></i> Back
            </a>
        </div>
    </header>

    <main class="main-content">
        <div class="page-header">
            <h1>Account Settings</h1>
            <p>Manage your profile, security, and account preferences</p>
        </div>

        <?php if ($message): ?>
            <div class="alert <?= $messageType ?>">
                <i class="fas fa-<?= $messageType === 'success' ? 'check-circle' : 'exclamation-triangle' ?>"></i>
                <?= $message ?>
            </div>
        <?php endif; ?>

        <div class="settings-layout">
            <div class="profile-card">
                <div class="profile-avatar">
                    <?= strtoupper(substr($hostData['first_name'], 0, 1)) ?>
                </div>
                <div class="profile-details">
                    <div class="profile-name"><?= htmlspecialchars($hostData['first_name'] . ' ' . $hostData['last_name']) ?></div>
                    <div class="profile-company"><?= htmlspecialchars($hostData['company']) ?></div>
                    <div style="color: var(--gray-600); font-size: 0.8rem;">
                        <i class="fas fa-envelope"></i> <?= htmlspecialchars($hostData['email']) ?>
                    </div>
                </div>
                <div class="profile-stats">
                    <div class="stat-item">
                        <span class="stat-label">Total Events</span>
                        <span class="stat-value"><?= $accountStats['total_events'] ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Total Participants</span>
                        <span class="stat-value"><?= number_format($accountStats['total_participants']) ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Average Rating</span>
                        <span class="stat-value"><?= $accountStats['avg_rating'] ?>/5 ⭐</span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Member Since</span>
                        <span class="stat-value"><?= date('M Y', strtotime($accountStats['member_since'])) ?></span>
                    </div>
                </div>
            </div>

            <!-- Settings Sections -->
            <div class="settings-sections">
                <div class="setting-section">
                    <div class="section-header">
                        <h3><i class="fas fa-user"></i> Profile Information</h3>
                        <p>Update your personal information and company details</p>
                    </div>

                    <form method="POST" id="profileForm">
                        <div class="form-row">
                            <div class="form-group">
                                <label for="first_name">First Name <span class="required">*</span></label>
                                <input type="text" id="first_name" name="first_name" required 
                                       value="<?= htmlspecialchars($hostData['first_name']) ?>">
                            </div>
                            <div class="form-group">
                                <label for="last_name">Last Name <span class="required">*</span></label>
                                <input type="text" id="last_name" name="last_name" required 
                                       value="<?= htmlspecialchars($hostData['last_name']) ?>">
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="email">Email Address <span class="required">*</span></label>
                            <input type="email" id="email" name="email" required 
                                   value="<?= htmlspecialchars($hostData['email']) ?>">
                        </div>

                        <div class="form-group">
                            <label for="company">Company/Organization <span class="required">*</span></label>
                            <input type="text" id="company" name="company" required 
                                   value="<?= htmlspecialchars($hostData['company']) ?>">
                        </div>

                        <button type="submit" name="update_profile" class="btn btn-primary">
                            <i class="fas fa-save"></i> Save Changes
                        </button>
                    </form>
                </div>

                <div class="setting-section">
                    <div class="section-header">
                        <h3><i class="fas fa-shield-alt"></i> Security Settings</h3>
                        <p>Change your password to keep your account secure</p>
                    </div>

                    <form method="POST" id="passwordForm">
                        <div class="form-group">
                            <label for="current_password">Current Password <span class="required">*</span></label>
                            <input type="password" id="current_password" name="current_password" required 
                                   placeholder="Enter your current password">
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="new_password">New Password <span class="required">*</span></label>
                                <input type="password" id="new_password" name="new_password" required 
                                       placeholder="Min. 6 characters">
                            </div>
                            <div class="form-group">
                                <label for="confirm_password">Confirm New Password <span class="required">*</span></label>
                                <input type="password" id="confirm_password" name="confirm_password" required 
                                       placeholder="Repeat new password">
                            </div>
                        </div>

                        <button type="submit" name="change_password" class="btn btn-primary">
                            <i class="fas fa-key"></i> Change Password
                        </button>
                    </form>
                </div>

                <div class="setting-section">
                    <div class="section-header">
                        <h3><i class="fas fa-exclamation-triangle"></i> Danger Zone</h3>
                        <p>Irreversible and destructive actions</p>
                    </div>

                    <div class="danger-zone">
                        <div class="danger-header">
                            <i class="fas fa-trash-alt"></i>
                            <h4>Delete Account</h4>
                        </div>
                        <div class="danger-warning">
                            <strong>Warning:</strong> This action cannot be undone. This will permanently delete your account, 
                            all your events, participant data, and remove all associated data from our servers.
                        </div>
                        <button type="button" class="btn btn-danger" onclick="openDeleteModal()">
                            <i class="fas fa-trash-alt"></i> Delete Account
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <div id="deleteModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeDeleteModal()">&times;</button>
            <h2><i class="fas fa-exclamation-triangle"></i> Delete Account</h2>
            <p>Are you absolutely sure you want to delete your account? This action cannot be undone and will permanently delete all your data.</p>
            
            <form method="POST" id="deleteForm">
                <div class="form-group">
                    <label for="delete_password">Enter your password to confirm:</label>
                    <input type="password" id="delete_password" name="delete_password" required 
                           placeholder="Enter your password">
                </div>
                
                <div class="modal-actions">
                    <button type="button" class="modal-btn modal-btn-cancel" onclick="closeDeleteModal()">
                        Cancel
                    </button>
                    <button type="submit" name="delete_account" class="modal-btn modal-btn-danger">
                        Delete Account
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        document.getElementById('passwordForm').addEventListener('submit', function(e) {
            const newPassword = document.getElementById('new_password').value;
            const confirmPassword = document.getElementById('confirm_password').value;
            
            if (newPassword !== confirmPassword) {
                e.preventDefault();
                showNotification('New passwords do not match', 'error');
                return;
            }
            
            if (newPassword.length < 6) {
                e.preventDefault();
                showNotification('Password must be at least 6 characters long', 'error');
                return;
            }
        });
        function openDeleteModal() {
            document.getElementById('deleteModal').classList.add('active');
        }

        function closeDeleteModal() {
            document.getElementById('deleteModal').classList.remove('active');
            document.getElementById('delete_password').value = '';
        }
        window.onclick = function(event) {
            const modal = document.getElementById('deleteModal');
            if (event.target === modal) {
                closeDeleteModal();
            }
        }
        document.getElementById('deleteForm').addEventListener('submit', function(e) {
            const confirmed = confirm(
                'FINAL WARNING: This will permanently delete your account and all data. ' +
                'This action cannot be undone. Are you absolutely sure?'
            );
            
            if (!confirmed) {
                e.preventDefault();
            }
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
        const profileForm = document.getElementById('profileForm');
        const inputs = profileForm.querySelectorAll('input');
        
        inputs.forEach(input => {
            input.addEventListener('input', function() {
                this.style.borderColor = '#f59e0b';
            });
        });
        profileForm.addEventListener('submit', function() {
            inputs.forEach(input => {
                input.style.borderColor = '';
            });
        });
    </script>
</body>
</html>