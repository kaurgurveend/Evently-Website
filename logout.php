<?php
session_start();
$wasHost = isset($_SESSION['host_id']);
$wasUser = isset($_SESSION['user_id']);
$userName = '';

if ($wasHost) {
    $userName = $_SESSION['host_name'] ?? 'Host';
} elseif ($wasUser) {
    $userName = $_SESSION['user_name'] ?? 'User';
}
$_SESSION = array();
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();
$redirectUrl = 'index.php';
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'message' => 'Logged out successfully',
        'redirect' => 'index.php'
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Logged Out - Evently</title>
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
            --dark: #0f172a;
            --gray-600: #4b5563;
            --gray-200: #e5e7eb;
            --gray-100: #f3f4f6;
            --white: #ffffff;
            --success: #10b981;
            --gradient: linear-gradient(135deg, var(--primary) 0%, var(--secondary) 100%);
            --shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
        }

        body {
            font-family: 'Inter', sans-serif;
            background: #fafbfc;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
        }

        .logout-container {
            background: white;
            border-radius: 20px;
            padding: 3rem;
            width: 100%;
            max-width: 450px;
            box-shadow: var(--shadow);
            text-align: center;
            border: 1px solid var(--gray-200);
        }

        .logo {
            font-size: 2.2rem;
            font-weight: 800;
            background: var(--gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            margin-bottom: 2rem;
        }

        .logout-icon {
            width: 70px;
            height: 70px;
            background: var(--success);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 2rem;
            font-size: 1.8rem;
            color: white;
            animation: checkmark 0.6s ease-in-out;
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

        .logout-message h1 {
            font-size: 1.8rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .logout-message p {
            color: var(--gray-600);
            font-size: 1rem;
            margin-bottom: 2rem;
        }

        .user-farewell {
            background: var(--gray-100);
            border-radius: 12px;
            padding: 1.2rem;
            margin-bottom: 2rem;
        }

        .user-farewell h3 {
            color: var(--dark);
            margin-bottom: 0.3rem;
            font-size: 1.1rem;
            font-weight: 600;
        }

        .user-farewell p {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .redirect-info {
            color: var(--gray-600);
            font-size: 0.9rem;
            margin-bottom: 2rem;
        }

        #countdown {
            font-weight: 600;
            color: var(--primary);
        }

        .action-buttons {
            display: flex;
            gap: 1rem;
            justify-content: center;
        }

        .btn {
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

        .btn-primary {
            background: var(--gradient);
            color: white;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(99, 102, 241, 0.4);
        }

        .btn-outline {
            color: var(--primary);
            border: 2px solid var(--gray-200);
            background: white;
        }

        .btn-outline:hover {
            border-color: var(--primary);
            background: var(--primary);
            color: white;
            transform: translateY(-2px);
        }
        @media (max-width: 768px) {
            .logout-container {
                margin: 1rem;
                padding: 2rem;
            }

            .action-buttons {
                flex-direction: column;
                gap: 0.8rem;
            }

            .btn {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>
<body>
    <div class="logout-container">
        <div class="logo">Evently</div>
        
        <div class="logout-icon">
            <i class="fas fa-check"></i>
        </div>
        
        <div class="logout-message">
            <h1>Successfully Logged Out</h1>
            <p>You have been securely logged out. Thanks for using Evently!</p>
        </div>

        <?php if ($userName): ?>
            <div class="user-farewell">
                <h3>Goodbye, <?= htmlspecialchars($userName) ?>! 👋</h3>
                <p>Come back soon to discover more amazing events!</p>
            </div>
        <?php endif; ?>

        <div class="redirect-info">
            Redirecting to homepage in <span id="countdown">3</span> seconds...
        </div>

        <div class="action-buttons">
            <a href="index.php" class="btn btn-primary">
                <i class="fas fa-home"></i> Go Home
            </a>
            <a href="events.php" class="btn btn-outline">
                <i class="fas fa-calendar"></i> Browse Events
            </a>
        </div>
    </div>

    <script>
        let countdown = 3;
        const countdownElement = document.getElementById('countdown');
        
        const timer = setInterval(() => {
            countdown--;
            countdownElement.textContent = countdown;
            
            if (countdown <= 0) {
                clearInterval(timer);
                window.location.href = 'index.php';
            }
        }, 1000);
        window.history.pushState(null, null, window.location.href);
        window.onpopstate = function () {
            window.history.pushState(null, null, window.location.href);
        };
        try {
            localStorage.clear();
            sessionStorage.clear();
        } catch(e) {
        }
        if (typeof Storage !== "undefined") {
            localStorage.removeItem('user_session');
            localStorage.removeItem('host_session');
            sessionStorage.clear();
        }
        document.addEventListener('DOMContentLoaded', function() {
            const authElements = document.querySelectorAll('[data-auth], [data-session]');
            authElements.forEach(el => el.remove());
        });
    </script>
</body>
</html>