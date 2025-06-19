<?php
session_start();
if (!isset($_SESSION['host_id'])) {
    header('Location: index.php');
    exit;
}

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

$hostId = $_SESSION['host_id'];
$hostName = $_SESSION['host_name'];

$message = '';
$messageType = '';
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $eventId = intval($_GET['delete']);
    
    try {
        $stmt = $pdo->prepare("SELECT title FROM events WHERE id = ? AND host_id = ?");
        $stmt->execute([$eventId, $hostId]);
        $event = $stmt->fetch();
        
        if ($event) {
            $stmt = $pdo->prepare("DELETE FROM events WHERE id = ? AND host_id = ?");
            $stmt->execute([$eventId, $hostId]);
            
            $message = "Event '{$event['title']}' has been deleted successfully.";
            $messageType = 'success';
        } else {
            $message = "Event not found or you don't have permission to delete it.";
            $messageType = 'error';
        }
    } catch (PDOException $e) {
        $message = "Error deleting event: " . $e->getMessage();
        $messageType = 'error';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_event') {
    header('Content-Type: application/json');
    
    try {
        $eventId = intval($_POST['event_id']);
        $stmt = $pdo->prepare("SELECT id FROM events WHERE id = ? AND host_id = ?");
        $stmt->execute([$eventId, $hostId]);
        
        if (!$stmt->fetch()) {
            echo json_encode(['success' => false, 'message' => 'Event not found or unauthorized']);
            exit;
        }
        $title = filter_var(trim($_POST['title']), FILTER_SANITIZE_STRING);
        $description = filter_var(trim($_POST['description']), FILTER_SANITIZE_STRING);
        $eventDate = $_POST['event_date'];
        $duration = intval($_POST['duration_hours']);
        $maxParticipants = intval($_POST['max_participants']);
        $meetingLink = filter_var(trim($_POST['meeting_link']), FILTER_SANITIZE_URL);
        $meetingPassword = filter_var(trim($_POST['meeting_password']), FILTER_SANITIZE_STRING);
        $meetingPlatform = $_POST['meeting_platform'];
        if (empty($title) || empty($eventDate) || $duration <= 0 || $maxParticipants <= 0) {
            echo json_encode(['success' => false, 'message' => 'Please fill all required fields']);
            exit;
        }
        $stmt = $pdo->prepare("
        UPDATE `events` SET
        `title` = ?,
        `description` = ?,
        `event_date` = ?,
        `duration_hours` = ?,
        `max_participants` = ?,
        `meeting_link` = ?,
        `meeting_password` = ?,
        `meeting_platform` = ?
        WHERE `id` = ? AND `host_id` = ?
       ");
        
        $stmt->execute([
            $title, $description, $eventDate, $duration, 
            $maxParticipants, $meetingLink, $meetingPassword, 
            $meetingPlatform, $eventId, $hostId
        ]);
        
        echo json_encode(['success' => true, 'message' => 'Event updated successfully!']);
        exit;
        
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Update failed: ' . $e->getMessage()]);
        exit;
    }
}
$events = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            e.*,
            COUNT(DISTINCT p.id) as registered_count,
            COUNT(DISTINCT CASE WHEN t.joined_at IS NOT NULL THEN p.id END) as attended_count,
            COUNT(DISTINCT p.id) as current_participants,
            AVG(r.rating) as avg_rating,
            CASE
                WHEN e.event_date > NOW() THEN 'upcoming'
                WHEN NOW() BETWEEN e.event_date AND DATE_ADD(e.event_date, INTERVAL e.duration_hours HOUR) THEN 'live'
                ELSE 'completed'
            END as status
        FROM events e
        LEFT JOIN participants p ON e.id = p.event_id AND p.registration_status = 'confirmed'
        LEFT JOIN tickets t ON p.id = t.participant_id
        LEFT JOIN event_ratings r ON e.id = r.event_id
        WHERE e.host_id = ?
        GROUP BY e.id
        ORDER BY e.event_date DESC
    ");
    $stmt->execute([$hostId]);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $message = "Error loading events: " . $e->getMessage();
    $messageType = 'error';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Events - Evently</title>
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

        .btn-primary {
            background: var(--gradient);
            color: white;
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.3);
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

        .btn-sm {
            padding: 0.5rem 1rem;
            font-size: 0.8rem;
        }

        /* Main Content */
        .main-content {
            max-width: 1200px;
            margin: 0 auto;
            padding: 2rem;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 3rem;
        }

        .page-header h1 {
            font-size: 2.5rem;
            font-weight: 700;
            color: var(--dark);
        }

        .alert {
            padding: 1rem;
            border-radius: 10px;
            margin-bottom: 2rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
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

        /* Events Grid */
        .events-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
            gap: 2rem;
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

        .event-header {
            background: var(--gradient);
            padding: 1.5rem;
            color: white;
            position: relative;
        }

        .event-status {
            position: absolute;
            top: 1rem;
            right: 1rem;
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
            background: rgba(255, 255, 255, 0.2);
        }

        .event-title {
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
        }

        .event-meta {
            font-size: 0.9rem;
            opacity: 0.9;
        }

        .event-body {
            padding: 1.5rem;
        }

        .event-stats {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
            margin-bottom: 1rem;
        }

        .stat-item {
            text-align: center;
        }

        .stat-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--primary);
        }

        .stat-label {
            font-size: 0.8rem;
            color: var(--gray-600);
        }

        .event-info {
            margin-bottom: 1.5rem;
        }

        .info-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 0.5rem;
            font-size: 0.9rem;
        }

        .info-label {
            color: var(--gray-600);
        }

        .info-value {
            font-weight: 600;
            color: var(--dark);
        }

        .event-actions {
            display: flex;
            gap: 0.5rem;
            justify-content: space-between;
        }

        .action-group {
            display: flex;
            gap: 0.5rem;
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

        /* Modal */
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
            max-height: 90vh;
            overflow-y: auto;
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

        .form-group {
            margin-bottom: 1.5rem;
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
            font-size: 1rem;
            transition: border-color 0.3s ease;
        }

        .form-group input:focus,
        .form-group textarea:focus,
        .form-group select:focus {
            outline: none;
            border-color: var(--primary);
        }

        .form-group textarea {
            resize: vertical;
            min-height: 100px;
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
        @media (max-width: 768px) {
            .events-grid {
                grid-template-columns: 1fr;
            }

            .page-header {
                flex-direction: column;
                gap: 1rem;
                align-items: flex-start;
            }

            .event-actions {
                flex-direction: column;
            }

            .form-row {
                grid-template-columns: 1fr;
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
                <span>My Events</span>
            </div>
            <a href="dashboard.php" class="btn btn-outline">
                <i class="fas fa-arrow-left"></i> Back
            </a>
        </div>
    </header>

    <main class="main-content">
        <div class="page-header">
            <h1>My Events</h1>
            <a href="create_event.php" class="btn btn-primary">
                <i class="fas fa-plus"></i> Create New Event
            </a>
        </div>

        <?php if ($message): ?>
            <div class="alert <?= $messageType === 'success' ? 'success' : 'error' ?>">
                <i class="fas fa-<?= $messageType === 'success' ? 'check-circle' : 'exclamation-circle' ?>"></i>
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <?php if (empty($events)): ?>
            <div class="empty-state">
                <i class="fas fa-calendar-times"></i>
                <h3>No Events Yet</h3>
                <p>You haven't created any events. Start by creating your first event!</p>
                <a href="create_event.php" class="btn btn-primary" style="margin-top: 1rem;">
                    <i class="fas fa-plus"></i> Create Event
                </a>
            </div>
        <?php else: ?>
            <div class="events-grid">
                <?php foreach ($events as $event): ?>
                    <div class="event-card">
                        <div class="event-header">
                            <div class="event-status"><?= htmlspecialchars($event['status']) ?></div>
                            <h3 class="event-title"><?= htmlspecialchars($event['title']) ?></h3>
                            <div class="event-meta">
                                <i class="fas fa-calendar"></i> <?= date('M j, Y', strtotime($event['event_date'])) ?> • 
                                <i class="fas fa-clock"></i> <?= date('g:i A', strtotime($event['event_date'])) ?>
                            </div>
                        </div>
                        
                        <div class="event-body">
                            <div class="event-stats">
                                <div class="stat-item">
                                    <div class="stat-value"><?= $event['current_participants'] ?>/<?= $event['max_participants'] ?></div>
                                    <div class="stat-label">Participants</div>
                                </div>
                                <div class="stat-item">
                                    <div class="stat-value"><?= $event['attended_count'] ?: 0 ?></div>
                                    <div class="stat-label">Attended</div>
                                </div>
                                <div class="stat-item">
                                    <div class="stat-value"><?= $event['avg_rating'] ? number_format($event['avg_rating'], 1) : 'N/A' ?></div>
                                    <div class="stat-label">Rating</div>
                                </div>
                            </div>

                            <div class="event-info">
                                <div class="info-row">
                                    <span class="info-label">Type:</span>
                                    <span class="info-value"><?= ucfirst(htmlspecialchars($event['event_type'])) ?></span>
                                </div>
                                <div class="info-row">
                                    <span class="info-label">Duration:</span>
                                    <span class="info-value"><?= $event['duration_hours'] ?> hours</span>
                                </div>
                                <div class="info-row">
                                    <span class="info-label">Platform:</span>
                                    <span class="info-value"><?= ucfirst(htmlspecialchars($event['meeting_platform'])) ?></span>
                                </div>
                            </div>

                            <div class="event-actions">
                                <div class="action-group">
                                    <a href="event_details.php?id=<?= $event['id'] ?>" class="btn btn-outline btn-sm">
                                        <i class="fas fa-eye"></i> View
                                    </a>
                                    <?php if ($event['status'] === 'upcoming'): ?>
                                        <button class="btn btn-primary btn-sm" onclick="editEvent(<?= htmlspecialchars(json_encode($event), ENT_QUOTES, 'UTF-8') ?>)">
                                            <i class="fas fa-edit"></i> Edit
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <button class="btn btn-danger btn-sm" onclick="deleteEvent(<?= $event['id'] ?>, '<?= htmlspecialchars($event['title'], ENT_QUOTES) ?>')">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>

    <div id="editModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="closeModal('editModal')">&times;</button>
            <h2>Edit Event</h2>
            
            <form id="editForm">
                <input type="hidden" id="eventId" name="event_id">
                
                <div class="form-group">
                    <label for="title">Event Title *</label>
                    <input type="text" id="title" name="title" required>
                </div>

                <div class="form-group">
                    <label for="description">Description *</label>
                    <textarea id="description" name="description" required></textarea>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="eventDate">Date & Time *</label>
                        <input type="datetime-local" id="eventDate" name="event_date" required>
                    </div>
                    <div class="form-group">
                        <label for="duration">Duration (hours) *</label>
                        <input type="number" id="duration" name="duration_hours" min="1" max="24" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="maxParticipants">Max Participants *</label>
                        <input type="number" id="maxParticipants" name="max_participants" min="1" required>
                    </div>
                    <div class="form-group">
                        <label for="platform">Meeting Platform *</label>
                        <select id="platform" name="meeting_platform" required>
                            <option value="zoom">Zoom</option>
                            <option value="meet">Google Meet</option>
                            <option value="teams">Microsoft Teams</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label for="meetingLink">Meeting Link</label>
                    <input type="url" id="meetingLink" name="meeting_link" placeholder="https://...">
                </div>

                <div class="form-group">
                    <label for="meetingPassword">Meeting Password (optional)</label>
                    <input type="text" id="meetingPassword" name="meeting_password">
                </div>

                <button type="submit" class="modal-btn modal-btn-primary">
                    <i class="fas fa-save"></i> Update Event
                </button>
            </form>
        </div>
    </div>

    <script>
        function deleteEvent(eventId, eventTitle) {
            if (confirm(`Are you sure you want to delete "${eventTitle}"?\n\nThis will also delete all registrations and cannot be undone.`)) {
                window.location.href = `host_events.php?delete=${eventId}`;
            }
        }
        function editEvent(event) {
            const eventDate = new Date(event.event_date);
            const offset = eventDate.getTimezoneOffset();
            const localDate = new Date(eventDate.getTime() - (offset * 60 * 1000));
            const formattedDate = localDate.toISOString().slice(0, 16);
            
            document.getElementById('eventId').value = event.id;
            document.getElementById('title').value = event.title;
            document.getElementById('description').value = event.description || '';
            document.getElementById('eventDate').value = formattedDate;
            document.getElementById('duration').value = event.duration_hours;
            document.getElementById('maxParticipants').value = event.max_participants;
            document.getElementById('platform').value = event.meeting_platform;
            document.getElementById('meetingLink').value = event.meeting_link || '';
            document.getElementById('meetingPassword').value = event.meeting_password || '';
            
            document.getElementById('editModal').classList.add('active');
        }
        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('active');
        }
        document.getElementById('editForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const form = e.target;
            const formData = new FormData(form);
            formData.append('action', 'update_event');
            
            const submitBtn = form.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating...';
            submitBtn.disabled = true;
            
            fetch('host_events.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                console.log('Response:', data);
                if (data.success) {
                    alert(data.message);
                    window.location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('An error occurred. Please check console for details.');
            })
            .finally(() => {
                submitBtn.innerHTML = originalText;
                submitBtn.disabled = false;
            });
        });
        window.addEventListener('click', function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.classList.remove('active');
            }
        });
    </script>
</body>
</html>