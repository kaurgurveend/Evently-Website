<?php
$host = 'localhost';
$db = 'evently_v2';
$user = 'root';
$pass = '';

$setupComplete = false;
$message = '';
$messageType = '';
if ($_POST && isset($_POST['setup_database'])) {
    try {
        $pdo = new PDO("mysql:host=$host", $user, $pass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("DROP DATABASE IF EXISTS `$db`");
        $pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$db`"); 
        // 1. USERS TABLE
        $pdo->exec("
            CREATE TABLE `users` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `first_name` VARCHAR(50) NOT NULL,
                `last_name` VARCHAR(50) NOT NULL,
                `email` VARCHAR(100) NOT NULL UNIQUE,
                `password` VARCHAR(255) NOT NULL,
                `phone` VARCHAR(20),
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        // 2. HOSTS TABLE
        $pdo->exec("
            CREATE TABLE `hosts` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `first_name` VARCHAR(50) NOT NULL,
                `last_name` VARCHAR(50) NOT NULL,
                `email` VARCHAR(100) NOT NULL UNIQUE,
                `company` VARCHAR(100),
                `password` VARCHAR(255) NOT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 3. EVENTS TABLE
        $pdo->exec("
            CREATE TABLE `events` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `host_id` INT NOT NULL,
                `title` VARCHAR(200) NOT NULL,
                `description` TEXT,
                `event_date` DATETIME NOT NULL,
                `duration_hours` INT NOT NULL,
                `event_type` ENUM('webinar', 'conference', 'workshop', 'meeting') NOT NULL,
                `max_participants` INT NOT NULL,
                `current_participants` INT DEFAULT 0,
                `ticket_price` DECIMAL(10,2) DEFAULT 0.00,
                `event_code` VARCHAR(10) UNIQUE,
                
                -- Meeting details
                `meeting_link` VARCHAR(500),
                `meeting_password` VARCHAR(100),
                `meeting_id` VARCHAR(100),
                `meeting_platform` ENUM('zoom', 'meet', 'teams', 'other') DEFAULT 'zoom',
                
                `status` ENUM('upcoming', 'live', 'completed') DEFAULT 'upcoming',
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                
                FOREIGN KEY (`host_id`) REFERENCES `hosts`(`id`) ON DELETE CASCADE,
                INDEX `idx_event_date` (`event_date`),
                INDEX `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 4. PARTICIPANTS TABLE 
        $pdo->exec("
            CREATE TABLE `participants` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `event_id` INT NOT NULL,
                
                -- Registration form data
                `full_name` VARCHAR(100) NOT NULL,
                `email` VARCHAR(100) NOT NULL,
                `phone` VARCHAR(20),
                `company` VARCHAR(100),
                `reason_joining` TEXT,
                `questions_for_host` TEXT,
                
                -- Tracking
                `registration_status` ENUM('pending', 'confirmed', 'cancelled') DEFAULT 'confirmed',
                `registered_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                
                UNIQUE KEY `unique_participant` (`user_id`, `event_id`),
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE,
                INDEX `idx_email` (`email`),
                INDEX `idx_registration_status` (`registration_status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 5. TICKETS TABLE 
        $pdo->exec("
            CREATE TABLE `tickets` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `participant_id` INT NOT NULL,
                `event_id` INT NOT NULL,
                `user_id` INT NOT NULL,
                
                -- Ticket details
                `ticket_code` VARCHAR(12) UNIQUE NOT NULL,
                `ticket_type` ENUM('free', 'paid') DEFAULT 'free',
                `ticket_price` DECIMAL(10,2) DEFAULT 0.00,
                
                -- Access control
                `can_join` BOOLEAN DEFAULT TRUE,
                `joined_at` TIMESTAMP NULL,
                `join_count` INT DEFAULT 0,
                
                -- Meeting access
                `meeting_access_granted` BOOLEAN DEFAULT FALSE,
                `meeting_access_granted_at` TIMESTAMP NULL,
                
                `status` ENUM('active', 'used', 'expired', 'cancelled') DEFAULT 'active',
                `issued_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                
                FOREIGN KEY (`participant_id`) REFERENCES `participants`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                INDEX `idx_ticket_code` (`ticket_code`),
                INDEX `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 6. EVENT RATINGS TABLE 
        $pdo->exec("
            CREATE TABLE `event_ratings` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `event_id` INT NOT NULL,
                `participant_id` INT NOT NULL,
                
                `rating` INT CHECK (`rating` >= 1 AND `rating` <= 5),
                `review` TEXT,
                `would_recommend` BOOLEAN DEFAULT TRUE,
                
                `rated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                
                UNIQUE KEY `unique_rating` (`user_id`, `event_id`),
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`participant_id`) REFERENCES `participants`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 7. USER REMINDERS TABLE 
        $pdo->exec("
            CREATE TABLE `user_reminders` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `event_id` INT NOT NULL,
                `message` TEXT NOT NULL,
                `is_read` BOOLEAN DEFAULT FALSE,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`event_id`) REFERENCES `events`(`id`) ON DELETE CASCADE,
                INDEX `idx_user_read` (`user_id`, `is_read`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 8. CREATE VIEW for user event history
        $pdo->exec("DROP VIEW IF EXISTS `user_event_history`");
        $pdo->exec("
            CREATE VIEW `user_event_history` AS
            SELECT 
                p.user_id,
                e.id as event_id,
                e.title,
                e.description,
                e.event_date,
                e.duration_hours,
                e.event_type,
                e.meeting_link,
                e.meeting_password,
                e.meeting_id,
                e.meeting_platform,
                h.first_name as host_first_name,
                h.last_name as host_last_name,
                h.company as host_company,
                t.ticket_code,
                t.joined_at,
                t.join_count,
                t.status as ticket_status,
                r.rating,
                r.review,
                r.would_recommend,
                p.registered_at,
                p.id as participant_id,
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
            FROM participants p
            JOIN events e ON p.event_id = e.id
            JOIN hosts h ON e.host_id = h.id
            LEFT JOIN tickets t ON p.id = t.participant_id AND p.user_id = t.user_id AND p.event_id = t.event_id
            LEFT JOIN event_ratings r ON p.user_id = r.user_id AND p.event_id = r.event_id
            WHERE p.registration_status = 'confirmed'
            ORDER BY e.event_date DESC
        ");

        // 9. CREATE FUNCTIONS
        $pdo->exec("DROP FUNCTION IF EXISTS GET_EVENT_FILL_RATE");
        $pdo->exec("
            CREATE FUNCTION GET_EVENT_FILL_RATE(event_id INT) 
            RETURNS DECIMAL(5,2)
            READS SQL DATA
            DETERMINISTIC
            BEGIN
                DECLARE fill_rate DECIMAL(5,2) DEFAULT 0.00;
                DECLARE current_count INT DEFAULT 0;
                DECLARE max_count INT DEFAULT 1;
                
                SELECT current_participants, max_participants 
                INTO current_count, max_count
                FROM events 
                WHERE id = event_id;
                
                IF max_count > 0 THEN
                    SET fill_rate = (current_count / max_count) * 100;
                END IF;
                
                RETURN fill_rate;
            END
        ");

        $pdo->exec("DROP FUNCTION IF EXISTS calculate_event_revenue");
        $pdo->exec("
            CREATE FUNCTION calculate_event_revenue(event_id INT) 
            RETURNS DECIMAL(10,2)
            READS SQL DATA
            DETERMINISTIC
            BEGIN
                DECLARE total_revenue DECIMAL(10,2) DEFAULT 0.00;
                
                SELECT COALESCE(SUM(t.ticket_price), 0)
                INTO total_revenue
                FROM tickets t
                WHERE t.event_id = event_id 
                AND t.status = 'active';
                
                RETURN total_revenue;
            END
        ");

        $pdo->exec("DROP FUNCTION IF EXISTS get_event_capacity_status");
        $pdo->exec("
            CREATE FUNCTION get_event_capacity_status(event_id INT) 
            RETURNS VARCHAR(20)
            READS SQL DATA
            DETERMINISTIC
            BEGIN
                DECLARE fill_rate DECIMAL(5,2);
                DECLARE capacity_status VARCHAR(20) DEFAULT 'available';
                
                SET fill_rate = GET_EVENT_FILL_RATE(event_id);
                
                IF fill_rate >= 100 THEN
                    SET capacity_status = 'full';
                ELSEIF fill_rate >= 90 THEN
                    SET capacity_status = 'almost_full';
                ELSEIF fill_rate >= 50 THEN
                    SET capacity_status = 'half_full';
                ELSEIF fill_rate >= 20 THEN
                    SET capacity_status = 'low';
                ELSE
                    SET capacity_status = 'available';
                END IF;
                
                RETURN capacity_status;
            END
        ");

        // 10. CREATE STORED PROCEDURE with auto reminder creation
        $pdo->exec("DROP PROCEDURE IF EXISTS register_user_to_event");
        $pdo->exec("
            CREATE PROCEDURE register_user_to_event(
                IN p_user_id INT,
                IN p_event_id INT,
                IN p_full_name VARCHAR(100),
                IN p_email VARCHAR(100),
                IN p_phone VARCHAR(20),
                IN p_company VARCHAR(100),
                IN p_reason TEXT,
                OUT p_ticket_code VARCHAR(12),
                OUT p_status VARCHAR(100),
                OUT p_participant_id INT
            )
            BEGIN
                DECLARE v_max_participants INT;
                DECLARE v_current_participants INT;
                DECLARE v_event_exists INT DEFAULT 0;
                DECLARE v_already_registered INT DEFAULT 0;
                DECLARE v_new_participant_id INT;
                DECLARE v_new_ticket_code VARCHAR(12);
                DECLARE v_event_date DATETIME;
                DECLARE v_event_title VARCHAR(200);
                DECLARE v_reminder_message TEXT;
                
                DECLARE EXIT HANDLER FOR SQLEXCEPTION
                BEGIN
                    ROLLBACK;
                    SET p_status = 'ERROR: Registration failed due to database error';
                    SET p_ticket_code = NULL;
                    SET p_participant_id = NULL;
                END;
                
                START TRANSACTION;
                
                -- Check if event exists and get event details
                SELECT COUNT(*), max_participants, current_participants, event_date, title
                INTO v_event_exists, v_max_participants, v_current_participants, v_event_date, v_event_title
                FROM events 
                WHERE id = p_event_id AND event_date > NOW();
                
                IF v_event_exists = 0 THEN
                    SET p_status = 'ERROR: Event not found or has already started/completed';
                    ROLLBACK;
                ELSE
                    -- Check if user is already registered
                    SELECT COUNT(*) INTO v_already_registered
                    FROM participants 
                    WHERE user_id = p_user_id AND event_id = p_event_id;
                    
                    IF v_already_registered > 0 THEN
                        SET p_status = 'ERROR: User is already registered for this event';
                        ROLLBACK;
                    ELSEIF v_current_participants >= v_max_participants THEN
                        SET p_status = 'ERROR: Event is full';
                        ROLLBACK;
                    ELSE
                        -- Insert participant details
                        INSERT INTO participants (user_id, event_id, full_name, email, phone, company, reason_joining)
                        VALUES (p_user_id, p_event_id, p_full_name, p_email, p_phone, p_company, p_reason);
                        
                        SET v_new_participant_id = LAST_INSERT_ID();
                        SET v_new_ticket_code = CONCAT('TKT', UPPER(SUBSTRING(MD5(CONCAT(v_new_participant_id, NOW())), 1, 8)));
                        
                        -- Insert ticket for the participant
                        INSERT INTO tickets (participant_id, event_id, user_id, ticket_code, meeting_access_granted)
                        VALUES (v_new_participant_id, p_event_id, p_user_id, v_new_ticket_code, TRUE);
                        
                        -- Increment current participants count for the event
                        UPDATE events SET current_participants = current_participants + 1 WHERE id = p_event_id;
                        
                        -- AUTO CREATE REMINDER (for website display)
                        SET v_reminder_message = CONCAT('🔔 Reminder: Your event \"', v_event_title, '\" is starting soon! Don\\'t forget to join. Ticket: ', v_new_ticket_code);
                        
                        INSERT INTO user_reminders (user_id, event_id, message)
                        VALUES (p_user_id, p_event_id, v_reminder_message);
                        
                        SET p_status = 'SUCCESS: Registration completed with reminder created';
                        SET p_ticket_code = v_new_ticket_code;
                        SET p_participant_id = v_new_participant_id;
                        
                        COMMIT;
                    END IF;
                END IF;
            END
        ");

        // 11. CREATE TRIGGERS
        $pdo->exec("DROP TRIGGER IF EXISTS generate_event_code");
        $pdo->exec("
            CREATE TRIGGER generate_event_code
            BEFORE INSERT ON events
            FOR EACH ROW
            BEGIN
                IF NEW.event_code IS NULL OR NEW.event_code = '' THEN
                    SET NEW.event_code = CONCAT(
                        UPPER(SUBSTRING(NEW.event_type, 1, 2)),
                        YEAR(NEW.event_date),
                        UPPER(SUBSTRING(MD5(CONCAT(NEW.title, RAND())), 1, 4))
                    );
                END IF;
                
                IF NEW.event_date <= NOW() AND DATE_ADD(NEW.event_date, INTERVAL NEW.duration_hours HOUR) > NOW() THEN
                    SET NEW.status = 'live';
                ELSEIF NEW.event_date > NOW() THEN
                    SET NEW.status = 'upcoming';
                ELSE
                    SET NEW.status = 'completed';
                END IF;
            END
        ");

        $pdo->exec("DROP TRIGGER IF EXISTS update_participant_count_on_cancel");
        $pdo->exec("
            CREATE TRIGGER update_participant_count_on_cancel
            AFTER UPDATE ON participants
            FOR EACH ROW
            BEGIN
                IF OLD.registration_status = 'confirmed' AND NEW.registration_status = 'cancelled' THEN
                    UPDATE events 
                    SET current_participants = current_participants - 1 
                    WHERE id = NEW.event_id AND current_participants > 0;
                ELSEIF OLD.registration_status = 'cancelled' AND NEW.registration_status = 'confirmed' THEN
                    UPDATE events 
                    SET current_participants = current_participants + 1 
                    WHERE id = NEW.event_id;
                END IF;
            END
        ");

        // 12. CREATE event_statistics VIEW
        $pdo->exec("DROP VIEW IF EXISTS event_statistics");
        $pdo->exec("
            CREATE VIEW event_statistics AS
            SELECT 
                e.id,
                e.title,
                e.event_date,
                e.event_type,
                e.max_participants,
                e.current_participants,
                e.status,
                e.host_id,
                CONCAT(h.first_name, ' ', h.last_name) as host_name,
                h.company as host_company,
                ROUND(AVG(r.rating), 1) as average_rating,
                COUNT(r.rating) as total_ratings,
                e.meeting_link,
                e.meeting_password,
                e.meeting_platform
            FROM events e
            JOIN hosts h ON e.host_id = h.id
            LEFT JOIN event_ratings r ON e.id = r.event_id
            GROUP BY e.id, e.title, e.event_date, e.event_type, e.max_participants, e.current_participants, e.status, e.host_id, host_name, h.company, e.meeting_link, e.meeting_password, e.meeting_platform
        ");
        if (isset($_POST['insert_sample_data'])) {
            $hashedPassword = password_hash('host123', PASSWORD_DEFAULT);
            $pdo->exec("
                INSERT INTO `hosts` (`first_name`, `last_name`, `email`, `company`, `password`)
                VALUES ('Sarah', 'Johnson', 'host@example.com', 'TechCorp Solutions', '$hashedPassword')
            ");
            $hashedPassword2 = password_hash('user123', PASSWORD_DEFAULT);
            $pdo->exec("
                INSERT INTO `users` (`first_name`, `last_name`, `email`, `password`, `phone`)
                VALUES ('John', 'Doe', 'user@example.com', '$hashedPassword2', '+1234567890')
            ");

            $pdo->exec("
                INSERT INTO `users` (`first_name`, `last_name`, `email`, `password`, `phone`)
                VALUES ('Jane', 'Smith', 'jane@example.com', '$hashedPassword2', '+1987654321')
            ");
            $stmt = $pdo->prepare("SELECT id FROM hosts WHERE email = 'host@example.com'");
            $stmt->execute();
            $hostId = $stmt->fetchColumn();

            if ($hostId) {
                $sampleEvents = [
                    [
                        'title' => 'AI in Business: Future Trends 2024',
                        'description' => 'Join industry experts as we explore how artificial intelligence is revolutionizing business processes, from automation to predictive analytics.',
                        'event_date' => date('Y-m-d H:i:s', strtotime('+2 hours')), // 2 hours from now for testing reminders
                        'duration_hours' => 2,
                        'event_type' => 'webinar',
                        'max_participants' => 100,
                        'meeting_link' => 'https://zoom.us/j/123456789?pwd=example',
                        'meeting_password' => 'AI2024',
                        'meeting_platform' => 'zoom'
                    ],
                    [
                        'title' => 'Digital Marketing Masterclass',
                        'description' => 'Master the latest digital marketing strategies including social media marketing, SEO, content marketing, and paid advertising.',
                        'event_date' => date('Y-m-d H:i:s', strtotime('+5 days +10:00')),
                        'duration_hours' => 3,
                        'event_type' => 'workshop',
                        'max_participants' => 50,
                        'meeting_link' => 'https://meet.google.com/abc-defg-hij',
                        'meeting_platform' => 'meet'
                    ]
                ];

                foreach ($sampleEvents as $event) {
                    $stmt = $pdo->prepare("
                        INSERT INTO events (host_id, title, description, event_date, duration_hours, event_type, max_participants, meeting_link, meeting_password, meeting_platform)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                        $hostId,
                        $event['title'],
                        $event['description'],
                        $event['event_date'],
                        $event['duration_hours'],
                        $event['event_type'],
                        $event['max_participants'],
                        $event['meeting_link'],
                        $event['meeting_password'] ?? '',
                        $event['meeting_platform']
                    ]);
                }
                $userId1 = 1;
                $eventId1 = 1;

                $stmt = $pdo->prepare("
                    INSERT INTO participants (user_id, event_id, full_name, email, phone, company, reason_joining)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $userId1, $eventId1, 'John Doe', 'user@example.com', '+1234567890', 
                    'Tech Startup Inc.', 'Want to learn about AI implementation'
                ]);
                $participantId = $pdo->lastInsertId();

                $ticketCode = 'TKT' . strtoupper(substr(md5(uniqid()), 0, 8));
                $stmt = $pdo->prepare("
                    INSERT INTO tickets (participant_id, event_id, user_id, ticket_code, ticket_type, meeting_access_granted)
                    VALUES (?, ?, ?, ?, 'free', TRUE)
                ");
                $stmt->execute([$participantId, $eventId1, $userId1, $ticketCode]);
                $pdo->exec("UPDATE events SET current_participants = current_participants + 1 WHERE id = $eventId1");
                $stmt = $pdo->prepare("
                    INSERT INTO user_reminders (user_id, event_id, message)
                    VALUES (?, ?, ?)
                ");
                $stmt->execute([
                    $userId1, 
                    $eventId1, 
                    '🔔 Reminder: Your event "AI in Business: Future Trends 2024" is starting soon! Ticket: ' . $ticketCode
                ]);
            }

            $message = '🎉 Database setup completed successfully with sample data and reminders!<br><br>
                       <strong>Sample Accounts:</strong><br>
                       📧 Host: host@example.com / host123<br>
                       👤 User: user@example.com / user123<br><br>
                       <strong>Features:</strong><br>
                       ✅ Event registration with auto-reminders<br>
                       ✅ Rating system connected to database<br>
                       ✅ Website reminder notifications<br>
                       ✅ Sample event starting in 2 hours (for testing)<br><br>
                       Login as user to see reminder in action!';
        } else {
            $message = '✅ Database structure created successfully with reminder system! You can now start using Evently v2.0';
        }

        $messageType = 'success';
        $setupComplete = true;

    } catch (PDOException $e) {
        $message = '❌ Database setup failed: ' . $e->getMessage();
        $messageType = 'error';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Evently v2.0 - Database Setup with Reminders</title>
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
            flex-direction: column;
            align-items: center;
            position: relative;
            padding-top: 2rem;
            padding-bottom: 2rem;
            overflow-y: auto;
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

        .setup-container {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-radius: 20px;
            padding: 3rem;
            width: 100%;
            max-width: 700px;
            box-shadow: var(--shadow-lg);
            position: relative;
            z-index: 2;
            margin: 2rem auto;
        }

        .logo {
            font-size: 2.5rem;
            font-weight: 800;
            background: var(--gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            text-align: center;
            margin-bottom: 0.5rem;
        }

        .version-badge {
            background: var(--gradient);
            color: white;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            text-align: center;
            margin: 0 auto 2rem auto;
            width: fit-content;
        }

        .setup-header {
            text-align: center;
            margin-bottom: 2rem;
        }

        .setup-header h1 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .setup-header p {
            color: var(--gray-600);
            font-size: 1rem;
            line-height: 1.6;
        }

        .alert {
            padding: 1.5rem;
            border-radius: 15px;
            margin-bottom: 2rem;
            font-weight: 500;
            line-height: 1.6;
            display: flex;
            align-items: center;
            gap: 1rem;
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

        .setup-info {
            background: var(--gray-50);
            border-radius: 15px;
            padding: 2rem;
            margin-bottom: 2rem;
        }

        .setup-info h3 {
            color: var(--dark);
            margin-bottom: 1rem;
            font-size: 1.3rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .features-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }

        .feature-item {
            background: white;
            padding: 1rem;
            border-radius: 10px;
            border-left: 3px solid var(--primary);
        }

        .feature-item h4 {
            color: var(--dark);
            font-size: 0.9rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }

        .feature-item p {
            color: var(--gray-600);
            font-size: 0.8rem;
            line-height: 1.4;
        }

        .new-feature {
            border-left-color: #10b981 !important;
            background: rgba(16, 185, 129, 0.05) !important;
        }

        .checkbox-group {
            margin-bottom: 2rem;
        }

        .checkbox-group label {
            display: flex;
            align-items: flex-start;
            gap: 0.75rem;
            cursor: pointer;
            color: var(--gray-700);
            line-height: 1.6;
        }

        .checkbox-group input[type="checkbox"] {
            margin-top: 0.25rem;
            width: 18px;
            height: 18px;
            flex-shrink: 0;
        }

        .sample-data-info {
            background: rgba(99, 102, 241, 0.1);
            border: 1px solid rgba(99, 102, 241, 0.3);
            border-radius: 10px;
            padding: 1rem;
            margin-top: 0.5rem;
            font-size: 0.9rem;
            color: var(--gray-700);
        }

        .btn {
            width: 100%;
            padding: 1rem;
            border: none;
            border-radius: 12px;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s ease;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            justify-content: center;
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

        .btn-success {
            background: #10b981;
            color: white;
        }

        .btn-success:hover {
            background: #059669;
            transform: translateY(-1px);
        }

        .success-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
            margin-top: 2rem;
        }

        .setup-footer {
            text-align: center;
            margin-top: 2rem;
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        @media (max-width: 768px) {
            .setup-container {
                margin: 1rem;
                padding: 2rem;
            }

            .features-grid {
                grid-template-columns: 1fr;
            }

            .success-actions {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="setup-container">
        <div class="logo">Evently</div>
        <div class="version-badge">v2.0 - With Website Reminders</div>
        
        <div class="setup-header">
            <h1>Database Setup</h1>
            <p>Set up Evently with enhanced features including website reminder system</p>
        </div>

        <?php if ($message): ?>
            <div class="alert <?= $messageType ?>">
                <i class="fas fa-<?= $messageType === 'success' ? 'check-circle' : 'exclamation-triangle' ?>"></i>
                <?= $message ?>
            </div>
        <?php endif; ?>

        <?php if (!$setupComplete): ?>
            <div class="setup-info">
                <h3><i class="fas fa-rocket"></i> What's New in v2.0</h3>
                <div class="features-grid">
                    <div class="feature-item">
                        <h4>🎫 Smart Ticketing</h4>
                        <p>Separate participants and tickets management for better tracking</p>
                    </div>
                    <div class="feature-item">
                        <h4>📹 Meeting Integration</h4>
                        <p>Full support for Zoom, Google Meet, and Microsoft Teams</p>
                    </div>
                    <div class="feature-item">
                        <h4>📚 Event History</h4>
                        <p>Complete event history with ratings and reviews</p>
                    </div>
                    <div class="feature-item new-feature">
                        <h4>🔔 Website Reminders</h4>
                        <p>Simple banner reminders when events are starting soon</p>
                    </div>
                    <div class="feature-item">
                        <h4>⭐ Rating System</h4>
                        <p>Event ratings and recommendations connected to database</p>
                    </div>
                    <div class="feature-item new-feature">
                        <h4>🎯 Auto Registration</h4>
                        <p>Stored procedure automatically creates reminders on signup</p>
                    </div>
                </div>
            </div>

            <form method="POST">
                <div class="checkbox-group">
                    <label>
                        <input type="checkbox" name="insert_sample_data" checked>
                        <span>
                            <strong>Insert sample data for testing</strong><br>
                            Creates demo accounts, events, and test reminders
                        </span>
                    </label>
                    <div class="sample-data-info">
                        <strong>Sample data includes:</strong><br>
                        • Host account: host@example.com (password: host123)<br>
                        • User accounts: user@example.com, jane@example.com (password: user123)<br>
                        • Sample events with meeting links<br>
                        • <strong>🔔 Test reminder event starting in 2 hours</strong><br>
                        • Sample registration with active reminder
                    </div>
                </div>

                <button type="submit" name="setup_database" class="btn btn-primary">
                    <i class="fas fa-database"></i> Setup Evently v2.0 with Reminders
                </button>
            </form>

            <div class="setup-footer">
                Make sure your MySQL server is running. This will create database: <strong><?= $db ?></strong>
            </div>

        <?php else: ?>
            <div class="success-actions">
                <a href="index.php" class="btn btn-success">
                    <i class="fas fa-home"></i> Go to Homepage
                </a>
                <a href="my_events.php" class="btn btn-primary">
                    <i class="fas fa-bell"></i> Test Reminders
                </a>
            </div>

            <div class="setup-footer">
                Setup completed! Login as <strong>user@example.com</strong> and go to "My Events" to see reminder in action!<br>
                <small>🔔 Sample event starts in 2 hours - perfect for testing reminders</small>
            </div>
        <?php endif; ?>
    </div>

    <script>
        <?php if ($setupComplete): ?>
        setTimeout(() => {
            if (confirm('Setup completed! Would you like to test the reminder system now?')) {
                window.location.href = 'my_events.php';
            }
        }, 5000);
        <?php endif; ?>
    </script>
</body>
</html>