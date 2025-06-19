<?php
if (!defined('EVENTLY_ACCESS')) {
    die('Direct access not permitted');
}

// Database Configuration
define('DB_HOST', 'localhost');
define('DB_NAME', 'evently_v2');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// Security Configuration
define('SESSION_LIFETIME', 3600 * 24); 
define('PASSWORD_MIN_LENGTH', 6);
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_DURATION', 900); 

// Application Configuration
define('APP_NAME', 'Evently v2.0');
define('APP_VERSION', '2.0.0');
define('APP_ENV', 'beta'); 
define('SITE_URL', 'http://localhost/evently-v2');

// Email Configuration (for future features)
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USER', '');
define('SMTP_PASS', '');
define('FROM_EMAIL', 'noreply@evently.com');
define('FROM_NAME', 'Evently v2.0');

// File Upload Configuration
define('MAX_FILE_SIZE', 5 * 1024 * 1024); 
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'pdf']);
define('UPLOAD_PATH', __DIR__ . '/uploads/');

// Rate Limiting
define('API_RATE_LIMIT', 100); 
define('LOGIN_RATE_LIMIT', 10); 

// Timezone
date_default_timezone_set('UTC');

class Database {
    private static $instance = null;
    private $connection;
    
    private function __construct() {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET
            ];
            
            $this->connection = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            if (APP_ENV === 'development') {
                die("Database connection failed: " . $e->getMessage());
            } else {
                die("Service temporarily unavailable. Please try again later.");
            }
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
    
    public function __clone() {
        throw new Exception("Cannot clone singleton");
    }
    
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}

class Security {
    public static function sanitizeInput($data) {
        if (is_array($data)) {
            return array_map([self::class, 'sanitizeInput'], $data);
        }
        return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
    }
    public static function generateCSRFToken() {
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
    public static function verifyCSRFToken($token) {
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }
    public static function generateRandomString($length = 32) {
        return bin2hex(random_bytes($length / 2));
    }
    public static function validateEmail($email) {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
    public static function validatePassword($password) {
        if (strlen($password) < PASSWORD_MIN_LENGTH) {
            return ['valid' => false, 'message' => 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters'];
        }
        
        $hasLower = preg_match('/[a-z]/', $password);
        $hasUpper = preg_match('/[A-Z]/', $password);
        $hasNumber = preg_match('/\d/', $password);
        $hasSpecial = preg_match('/[^a-zA-Z\d]/', $password);
        
        $strength = $hasLower + $hasUpper + $hasNumber + $hasSpecial;
        
        if ($strength < 2) {
            return ['valid' => false, 'message' => 'Password should contain uppercase, lowercase, numbers, or special characters'];
        }
        
        return ['valid' => true, 'strength' => $strength];
    }
    public static function checkRateLimit($key, $limit, $window = 3600) {
        $db = Database::getInstance()->getConnection();
        
        try {
            $stmt = $db->prepare("DELETE FROM rate_limits WHERE created_at < ?");
            $stmt->execute([date('Y-m-d H:i:s', time() - $window)]);
            $stmt = $db->prepare("SELECT COUNT(*) FROM rate_limits WHERE rate_key = ? AND created_at > ?");
            $stmt->execute([$key, date('Y-m-d H:i:s', time() - $window)]);
            $count = $stmt->fetchColumn();
            
            if ($count >= $limit) {
                return false;
            }
            $stmt = $db->prepare("INSERT INTO rate_limits (rate_key, created_at) VALUES (?, ?)");
            $stmt->execute([$key, date('Y-m-d H:i:s')]);
            
            return true;
            
        } catch (PDOException $e) {
            error_log("Rate limiting error: " . $e->getMessage());
            return true;
        }
    }
}
class SessionManager {
    
    public static function start() {
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.cookie_httponly', 1);
            ini_set('session.cookie_secure', isset($_SERVER['HTTPS']));
            ini_set('session.use_strict_mode', 1);
            ini_set('session.gc_maxlifetime', SESSION_LIFETIME);
            
            session_start();
            if (!isset($_SESSION['created'])) {
                $_SESSION['created'] = time();
            } elseif (time() - $_SESSION['created'] > 1800) { 
                session_regenerate_id(true);
                $_SESSION['created'] = time();
            }
        }
    }
    
    public static function destroy() {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            
            if (ini_get("session.use_cookies")) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000,
                    $params["path"], $params["domain"],
                    $params["secure"], $params["httponly"]
                );
            }
            
            session_destroy();
        }
    }
    
    public static function isLoggedIn() {
        return isset($_SESSION['user_id']) || isset($_SESSION['host_id']);
    }
    
    public static function requireLogin($redirectTo = 'login.php') {
        if (!self::isLoggedIn()) {
            header("Location: $redirectTo");
            exit;
        }
    }
    
    public static function requireHost($redirectTo = 'index.php') {
        if (!isset($_SESSION['host_id'])) {
            header("Location: $redirectTo");
            exit;
        }
    }
    
    public static function requireUser($redirectTo = 'index.php') {
        if (!isset($_SESSION['user_id'])) {
            header("Location: $redirectTo");
            exit;
        }
    }
}
class ErrorHandler {
    
    public static function init() {
        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }
    
    public static function handleError($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        
        $error = [
            'type' => 'Error',
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'severity' => $severity,
            'time' => date('Y-m-d H:i:s')
        ];
        
        self::logError($error);
        
        if (APP_ENV === 'development') {
            self::displayError($error);
        } else {
            self::displayGenericError();
        }
        
        return true;
    }
    
    public static function handleException($exception) {
        $error = [
            'type' => 'Exception',
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
            'time' => date('Y-m-d H:i:s')
        ];
        
        self::logError($error);
        
        if (APP_ENV === 'development') {
            self::displayError($error);
        } else {
            self::displayGenericError();
        }
    }
    
    public static function handleShutdown() {
        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE])) {
            self::handleError($error['type'], $error['message'], $error['file'], $error['line']);
        }
    }
    
    private static function logError($error) {
        $logMessage = sprintf(
            "[%s] %s: %s in %s on line %d\n",
            $error['time'],
            $error['type'],
            $error['message'],
            $error['file'],
            $error['line']
        );
        
        error_log($logMessage, 3, __DIR__ . '/logs/error.log');
    }
    
    private static function displayError($error) {
        echo "<div style='background: #f8d7da; color: #721c24; padding: 1rem; margin: 1rem; border-radius: 5px;'>";
        echo "<h3>{$error['type']}</h3>";
        echo "<p><strong>Message:</strong> {$error['message']}</p>";
        echo "<p><strong>File:</strong> {$error['file']} on line {$error['line']}</p>";
        if (isset($error['trace'])) {
            echo "<details><summary>Stack Trace</summary><pre>{$error['trace']}</pre></details>";
        }
        echo "</div>";
    }
    
    private static function displayGenericError() {
        if (!headers_sent()) {
            http_response_code(500);
        }
        echo "<div style='text-align: center; padding: 2rem;'>";
        echo "<h2>Oops! Something went wrong</h2>";
        echo "<p>We're sorry, but something unexpected happened. Please try again later.</p>";
        echo "</div>";
    }
}
class Logger {
    
    public static function log($level, $message, $context = []) {
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[$timestamp] [$level] $message";
        
        if (!empty($context)) {
            $logMessage .= ' ' . json_encode($context);
        }
        
        $logMessage .= PHP_EOL;
        
        $logFile = __DIR__ . "/logs/{$level}.log";
        file_put_contents($logFile, $logMessage, FILE_APPEND | LOCK_EX);
    }
    
    public static function info($message, $context = []) {
        self::log('info', $message, $context);
    }
    
    public static function warning($message, $context = []) {
        self::log('warning', $message, $context);
    }
    
    public static function error($message, $context = []) {
        self::log('error', $message, $context);
    }
    
    public static function debug($message, $context = []) {
        if (APP_ENV === 'development') {
            self::log('debug', $message, $context);
        }
    }
}
if (APP_ENV !== 'development') {
    ErrorHandler::init();
}
if (!file_exists(__DIR__ . '/logs')) {
    mkdir(__DIR__ . '/logs', 0755, true);
}
try {
    $db = Database::getInstance()->getConnection();
    $db->exec("CREATE TABLE IF NOT EXISTS rate_limits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        rate_key VARCHAR(255) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_rate_key_time (rate_key, created_at)
    ) ENGINE=InnoDB");
} catch (PDOException $e) {
    error_log("Failed to create rate_limits table: " . $e->getMessage());
}
function getDB() {
    return Database::getInstance()->getConnection();
}
function redirect($url, $message = '', $type = 'info') {
    if ($message) {
        $_SESSION['flash_message'] = $message;
        $_SESSION['flash_type'] = $type;
    }
    header("Location: $url");
    exit;
}
function getFlashMessage() {
    if (isset($_SESSION['flash_message'])) {
        $message = $_SESSION['flash_message'];
        $type = $_SESSION['flash_type'] ?? 'info';
        unset($_SESSION['flash_message'], $_SESSION['flash_type']);
        return ['message' => $message, 'type' => $type];
    }
    return null;
}
function formatCurrency($amount, $currency = 'USD') {
    return number_format($amount, 2) . ' ' . $currency;
}
function timeAgo($datetime) {
    $time = time() - strtotime($datetime);
    
    if ($time < 60) return 'just now';
    if ($time < 3600) return floor($time/60) . ' minutes ago';
    if ($time < 86400) return floor($time/3600) . ' hours ago';
    if ($time < 2592000) return floor($time/86400) . ' days ago';
    if ($time < 31104000) return floor($time/2592000) . ' months ago';
    
    return floor($time/31104000) . ' years ago';
}
function generateEventCode($eventType) {
    $prefix = strtoupper(substr($eventType, 0, 2));
    $year = date('Y');
    $random = strtoupper(substr(md5(uniqid()), 0, 4));
    return $prefix . $year . $random;
}
function generateTicketCode() {
    return 'TKT' . strtoupper(substr(md5(uniqid()), 0, 8));
}
function validateFileUpload($file) {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['valid' => false, 'message' => 'File upload error'];
    }
    
    if ($file['size'] > MAX_FILE_SIZE) {
        return ['valid' => false, 'message' => 'File size too large'];
    }
    
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, ALLOWED_EXTENSIONS)) {
        return ['valid' => false, 'message' => 'File type not allowed'];
    }
    
    return ['valid' => true];
}
function jsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}
function isAjaxRequest() {
    return !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && 
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
}
?>