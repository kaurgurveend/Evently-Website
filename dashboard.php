<?php
session_start();

// Check if logged in as host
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
$hostCompany = $_SESSION['host_company'] ?? '';

// Get dashboard statistics
$stats = [
    'total_events' => 0,
    'total_participants' => 0,
    'upcoming_events' => 0,
    'avg_rating' => 0.0
];

try {
    // Total events
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM events WHERE host_id = ?");
    $stmt->execute([$hostId]);
    $stats['total_events'] = $stmt->fetchColumn();

    // Total participants across all events
    $stmt = $pdo->prepare("SELECT SUM(current_participants) FROM events WHERE host_id = ?");
    $stmt->execute([$hostId]);
    $stats['total_participants'] = $stmt->fetchColumn() ?: 0;

    // Upcoming events
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM events WHERE host_id = ? AND event_date > NOW()");
    $stmt->execute([$hostId]);
    $stats['upcoming_events'] = $stmt->fetchColumn();

    // Average rating
    $stmt = $pdo->prepare("
        SELECT AVG(r.rating)
        FROM event_ratings r
        JOIN events e ON r.event_id = e.id
        WHERE e.host_id = ?
    ");
    $stmt->execute([$hostId]);
    $stats['avg_rating'] = round($stmt->fetchColumn() ?: 0, 1);

} catch(PDOException $e) {
    // Handle error silently
}

// Get recent events
$recentEvents = [];
try {
    $stmt = $pdo->prepare("
        SELECT
            id, title, event_date, max_participants, current_participants, duration_hours,
            CASE
                WHEN event_date > NOW() THEN 'upcoming'
                WHEN NOW() BETWEEN event_date AND DATE_ADD(event_date, INTERVAL duration_hours HOUR) THEN 'live'
                ELSE 'completed'
            END as status,
            meeting_link, meeting_password, meeting_platform
        FROM events
        WHERE host_id = ?
        ORDER BY event_date DESC
        LIMIT 5
    ");
    $stmt->execute([$hostId]);
    $recentEvents = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}

// Monthly stats
$monthlyStats = [
    'events_hosted' => 0,
    'new_participants' => 0,
    'completion_rate' => 0
];

try {
    // Events this month
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM events
        WHERE host_id = ? AND MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())
    ");
    $stmt->execute([$hostId]);
    $monthlyStats['events_hosted'] = $stmt->fetchColumn();

    // New participants this month
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM participants p
        JOIN events e ON p.event_id = e.id
        WHERE e.host_id = ? AND MONTH(p.registered_at) = MONTH(NOW()) AND YEAR(p.registered_at) = YEAR(NOW())
    ");
    $stmt->execute([$hostId]);
    $monthlyStats['new_participants'] = $stmt->fetchColumn();

    // Completion rate (events with at least 1 participant)
    $stmt = $pdo->prepare("
        SELECT
            COUNT(CASE WHEN current_participants > 0 THEN 1 END) * 100.0 / COUNT(*) as completion_rate
        FROM events
        WHERE host_id = ? AND event_date < NOW()
    ");
    $stmt->execute([$hostId]);
    $completionResult = $stmt->fetchColumn();
    $monthlyStats['completion_rate'] = round($completionResult ?: 0);

} catch(PDOException $e) {
    // Handle error silently
}

// Get events with revenue and capacity status
$eventsWithRevenue = [];
$totalRevenue = 0;
try {
    $stmt = $pdo->prepare("
        SELECT
            e.id,
            e.title,
            e.event_date,
            calculate_event_revenue(e.id) as revenue,
            get_event_capacity_status(e.id) as capacity_status
        FROM events e
        WHERE e.host_id = ?
        ORDER BY e.event_date DESC
        LIMIT 5
    ");
    $stmt->execute([$hostId]);
    $eventsWithRevenue = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Calculate total revenue
    foreach ($eventsWithRevenue as $event) {
        $totalRevenue += $event['revenue'];
    }

} catch(PDOException $e) {
    error_log("Error fetching events with revenue: " . $e->getMessage());
}

// ========================================
// COMPLEX QUERY 7: Event Type Distribution (GROUP BY HAVING)
// ========================================
$eventTypeQuery = "
SELECT 
    event_type,
    COUNT(*) as count,
    SUM(current_participants) as total_participants,
    AVG(current_participants) as avg_participants,
    MAX(current_participants) as max_participants
FROM events
WHERE host_id = ?
GROUP BY event_type
HAVING count > 0
ORDER BY total_participants DESC
";

try {
    $stmt = $pdo->prepare($eventTypeQuery);
    $stmt->execute([$hostId]);
    $eventTypes = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $eventTypes = [];
}

// ========================================
// COMPLEX QUERY 8: Top Rated Events (Subquery)
// ========================================
$topRatedQuery = "
SELECT 
    e.title,
    e.event_date,
    e.current_participants,
    (SELECT AVG(rating) FROM event_ratings WHERE event_id = e.id) as avg_rating,
    (SELECT COUNT(*) FROM event_ratings WHERE event_id = e.id) as review_count,
    (SELECT COUNT(DISTINCT user_id) FROM participants WHERE event_id = e.id) as unique_participants
FROM events e
WHERE e.host_id = ? 
AND EXISTS (SELECT 1 FROM event_ratings WHERE event_id = e.id)
ORDER BY avg_rating DESC, review_count DESC
LIMIT 3
";

try {
    $stmt = $pdo->prepare($topRatedQuery);
    $stmt->execute([$hostId]);
    $topRated = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $topRated = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Host Dashboard - Evently</title>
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
            --shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1);
            --shadow-lg: 0 20px 25px -5px rgba(0, 0, 0, 0.25);
        }

        body {
            font-family: 'Inter', sans-serif;
            background: #fafbfc;
            color: var(--dark);
        }

        /* Header sederhana */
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

        .user-section {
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

        .btn-primary {
            background: var(--gradient);
            color: white;
        }

        .btn-primary:hover {
            transform: translateY(-1px);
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
        .main {
            max-width: 1200px;
            margin: 0 auto;
            padding: 2rem;
        }

        .welcome-section {
            margin-bottom: 3rem;
        }

        .welcome-title {
            font-size: 2rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .welcome-subtitle {
            color: var(--gray-600);
            font-size: 1.1rem;
        }

        /* Quick Actions */
        .quick-actions {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            margin-bottom: 3rem;
        }

        .action-card {
            background: white;
            padding: 2rem;
            border-radius: 12px;
            border: 1px solid var(--gray-200);
            text-align: center;
            transition: all 0.3s ease;
            cursor: pointer;
        }

        .action-card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow);
            border-color: var(--primary);
        }

        .action-icon {
            width: 60px;
            height: 60px;
            background: var(--gradient);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
            font-size: 1.5rem;
            color: white;
        }

        .action-card h3 {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .action-card p {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 3rem;
        }

        .stat-card {
            background: white;
            padding: 1.5rem;
            border-radius: 12px;
            border: 1px solid var(--gray-200);
            text-align: center;
        }

        .stat-number {
            font-size: 2rem;
            font-weight: 800;
            color: var(--primary);
            margin-bottom: 0.5rem;
        }

        .stat-label {
            color: var(--gray-600);
            font-size: 0.9rem;
            font-weight: 500;
        }

        /* Content Sections */
        .content-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 2rem;
        }

        .content-card {
            background: white;
            border-radius: 12px;
            border: 1px solid var(--gray-200);
            overflow: hidden;
        }

        .card-header {
            padding: 1.5rem;
            border-bottom: 1px solid var(--gray-200);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .card-header h3 {
            font-size: 1.2rem;
            font-weight: 600;
            color: var(--dark);
        }

        .card-content {
            padding: 1.5rem;
        }

        /* Event List */
        .event-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 1rem 0;
            border-bottom: 1px solid var(--gray-100);
        }

        .event-item:last-child {
            border-bottom: none;
        }

        .event-info h4 {
            font-size: 1rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.25rem;
        }

        .event-meta {
            font-size: 0.8rem;
            color: var(--gray-600);
        }

        .event-actions {
            display: flex;
            gap: 0.5rem;
        }

        .btn-sm {
            padding: 0.25rem 0.75rem;
            font-size: 0.8rem;
        }

        .event-status {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .event-status.upcoming {
            background: rgba(59, 130, 246, 0.1);
            color: #3b82f6;
        }

        .event-status.live {
            background: rgba(34, 197, 94, 0.1);
            color: #22c55e;
            animation: pulse 2s infinite;
        }

        .event-status.completed {
            background: rgba(107, 114, 128, 0.1);
            color: #6b7280;
        }

        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 3rem 1rem;
            color: var(--gray-500);
        }

        .empty-state i {
            font-size: 3rem;
            margin-bottom: 1rem;
            color: var(--gray-400);
        }

        .empty-state h3 {
            font-size: 1.2rem;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .meeting-info {
            background: rgba(99, 102, 241, 0.1);
            border-radius: 8px;
            padding: 0.75rem;
            margin-top: 0.5rem;
            font-size: 0.8rem;
        }

        .meeting-info h5 {
            color: var(--primary);
            margin-bottom: 0.25rem;
            font-size: 0.8rem;
        }

        .meeting-info p {
            color: var(--gray-700);
            margin-bottom: 0.25rem;
        }

        .meeting-link {
            color: var(--primary);
            text-decoration: none;
            font-weight: 500;
        }

        .meeting-link:hover {
            text-decoration: underline;
        }

        /* Tambahan CSS untuk Revenue Card */
        .revenue-card .revenue-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.75rem 0;
            border-bottom: 1px solid var(--gray-100);
        }
        .revenue-card .revenue-item:last-child {
            border-bottom: none;
        }
        .revenue-card .revenue-item h4 {
            font-size: 0.95rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.25rem;
        }
        .revenue-card .revenue-item p {
            font-size: 0.85rem;
            color: var(--gray-600);
        }
        .revenue-card .revenue-total {
            text-align: right;
            padding-top: 1rem;
            font-size: 1rem;
            font-weight: 700;
            color: var(--dark);
            border-top: 1px solid var(--gray-200);
            margin-top: 1rem;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .main {
                padding: 1rem;
            }

            .content-grid {
                grid-template-columns: 1fr;
            }

            .quick-actions {
                grid-template-columns: repeat(2, 1fr);
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="header-container">
            <div class="logo">Evently</div>
            <div class="user-section">
                <div class="user-avatar"><?= strtoupper(substr($hostName, 0, 1)) ?></div>
                <span style="font-weight: 500;"><?= htmlspecialchars($hostName) ?></span>
                <a href="settings.php" class="btn btn-outline">
                    <i class="fas fa-cog"></i>
                </a>
                <a href="logout.php" class="btn btn-outline">
                    <i class="fas fa-sign-out-alt"></i>
                </a>
            </div>
        </div>
    </header>

    <main class="main">
        <div class="welcome-section">
            <h1 class="welcome-title">Welcome back, <?= htmlspecialchars(explode(' ', $hostName)[0]) ?>! 👋</h1>
            <p class="welcome-subtitle">Ready to create amazing virtual events?</p>
        </div>

        <div class="quick-actions">
            <div class="action-card" onclick="window.location.href='create_event.php'">
                <div class="action-icon">
                    <i class="fas fa-plus"></i>
                </div>
                <h3>Create Event</h3>
                <p>Start a new virtual event</p>
            </div>
            <div class="action-card" onclick="window.location.href='host_events.php'">
                <div class="action-icon">
                    <i class="fas fa-calendar"></i>
                </div>
                <h3>My Events</h3>
                <p>Manage your events</p>
            </div>
            <div class="action-card" onclick="window.location.href='participants.php'">
                <div class="action-icon">
                    <i class="fas fa-users"></i>
                </div>
                <h3>Participants</h3>
                <p>View registrations</p>
            </div>
            <div class="action-card" onclick="window.location.href='analytics.php'">
                <div class="action-icon">
                    <i class="fas fa-chart-line"></i>
                </div>
                <h3>Analytics</h3>
                <p>Performance insights</p>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?= $stats['total_events'] ?></div>
                <div class="stat-label">Total Events</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= number_format($stats['total_participants']) ?></div>
                <div class="stat-label">Total Participants</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $stats['upcoming_events'] ?></div>
                <div class="stat-label">Upcoming Events</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $stats['avg_rating'] ?></div>
                <div class="stat-label">Average Rating</div>
            </div>
        </div>

        <div class="content-grid">
            <div class="content-card">
                <div class="card-header">
                    <h3>Recent Events</h3>
                    <a href="my_events.php" class="btn btn-outline">View All</a>
                </div>
                <div class="card-content">
                    <?php if (empty($recentEvents)): ?>
                        <div class="empty-state">
                            <i class="fas fa-calendar-plus"></i>
                            <h3>No Events Yet</h3>
                            <p>Create your first event to get started!</p>
                            <a href="create_event.php" class="btn btn-primary" style="margin-top: 1rem;">
                                <i class="fas fa-plus"></i> Create Event
                            </a>
                        </div>
                    <?php else: ?>
                        <?php foreach ($recentEvents as $event): ?>
                            <div class="event-item">
                                <div class="event-info">
                                    <h4><?= htmlspecialchars($event['title']) ?></h4>
                                    <div class="event-meta">
                                        <?= date('M j, Y • g:i A', strtotime($event['event_date'])) ?> •
                                        <?= $event['current_participants'] ?>/<?= $event['max_participants'] ?> participants
                                    </div>
                                    <?php if ($event['status'] === 'upcoming' && $event['meeting_link']): ?>
                                        <div class="meeting-info">
                                            <h5><i class="fas fa-video"></i> <?= ucfirst($event['meeting_platform']) ?> Meeting Ready</h5>
                                            <p><strong>Link:</strong> <a href="<?= htmlspecialchars($event['meeting_link']) ?>" target="_blank" class="meeting-link">Join Meeting</a></p>
                                            <?php if ($event['meeting_password']): ?>
                                                <p><strong>Password:</strong> <?= htmlspecialchars($event['meeting_password']) ?></p>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div style="display: flex; flex-direction: column; align-items: flex-end; gap: 0.5rem;">
                                    <div class="event-status <?= $event['status'] ?>"><?= ucfirst($event['status']) ?></div>
                                    <div class="event-actions">
                                        <a href="event_details.php?id=<?= $event['id'] ?>" class="btn btn-outline btn-sm">
                                            <i class="fas fa-eye"></i> View
                                        </a>
                                        <?php if ($event['status'] === 'upcoming'): ?>
                                            <a href="<?= htmlspecialchars($event['meeting_link']) ?>" target="_blank" class="btn btn-primary btn-sm">
                                                <i class="fas fa-video"></i> Join
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="content-card">
                <div class="card-header">
                    <h3>This Month</h3>
                </div>
                <div class="card-content">
                    <div style="margin-bottom: 2rem;">
                        <div style="display: flex; justify-content: space-between; margin-bottom: 0.5rem;">
                            <span style="color: var(--gray-600);">Events Hosted</span>
                            <strong><?= $monthlyStats['events_hosted'] ?></strong>
                        </div>
                        <div style="display: flex; justify-content: space-between; margin-bottom: 0.5rem;">
                            <span style="color: var(--gray-600);">New Participants</span>
                            <strong><?= $monthlyStats['new_participants'] ?></strong>
                        </div>
                        <div style="display: flex; justify-content: space-between; margin-bottom: 0.5rem;">
                            <span style="color: var(--gray-600);">Completion Rate</span>
                            <strong><?= $monthlyStats['completion_rate'] ?>%</strong>
                        </div>
                    </div>

                    <div class="revenue-card">
                        <div class="card-header" style="border-bottom: none; padding-left: 0; padding-right: 0;">
                            <h3>Event Revenue</h3>
                        </div>
                        <div class="card-content" style="padding-top: 0;">
                            <?php if (!empty($eventsWithRevenue)): ?>
                                <?php foreach ($eventsWithRevenue as $event): ?>
                                    <div class="revenue-item">
                                        <div>
                                            <h4><?= htmlspecialchars($event['title']) ?></h4>
                                            <p>Status: <?= ucfirst(str_replace('_', ' ', $event['capacity_status'])) ?></p>
                                        </div>
                                        <div>
                                            <strong>$<?= number_format($event['revenue'], 2) ?></strong>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                                <div class="revenue-total">
                                    Total Revenue: $<?= number_format($totalRevenue, 2) ?>
                                </div>
                            <?php else: ?>
                                <div class="empty-state" style="padding: 1rem;">
                                    <i class="fas fa-dollar-sign" style="font-size: 2rem; margin-bottom: 0.5rem;"></i>
                                    <p>No revenue data yet.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <a href="create_event.php" class="btn btn-primary" style="width: 100%; justify-content: center; margin-top: 2rem;">
                        <i class="fas fa-plus"></i> Create New Event
                    </a>
                </div>
            </div>
        </div>
    </main>

    <script>
        // Simple interactions
        document.querySelectorAll('.action-card').forEach(card => {
            card.addEventListener('mouseenter', function() {
                this.style.borderColor = '#6366f1';
            });

            card.addEventListener('mouseleave', function() {
                this.style.borderColor = '#e5e7eb';
            });
        });

        // Auto refresh stats every 30 seconds (optional)
        setInterval(() => {
            // Could add AJAX refresh here if needed
        }, 30000);

        // Copy meeting link functionality
        function copyMeetingLink(link) {
            navigator.clipboard.writeText(link).then(() => {
                // Could show a toast notification here
                console.log('Meeting link copied!');
            });
        }
    </script>
</body>
</html>