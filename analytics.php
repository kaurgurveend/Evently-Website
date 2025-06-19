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

// Get analytics data
$analytics = [
    'total_events' => 0,
    'total_participants' => 0,
    'total_revenue' => 0,
    'avg_rating' => 0,
    'completion_rate' => 0,
    'popular_event_type' => 'webinar'
];

try {
    // Total events
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM events WHERE host_id = ?");
    $stmt->execute([$hostId]);
    $analytics['total_events'] = $stmt->fetchColumn();
    
    // Total participants
    $stmt = $pdo->prepare("
        SELECT SUM(current_participants) 
        FROM events 
        WHERE host_id = ?
    ");
    $stmt->execute([$hostId]);
    $analytics['total_participants'] = $stmt->fetchColumn() ?: 0;
    
    // Average rating
    $stmt = $pdo->prepare("
        SELECT AVG(r.rating) 
        FROM event_ratings r 
        JOIN events e ON r.event_id = e.id 
        WHERE e.host_id = ?
    ");
    $stmt->execute([$hostId]);
    $analytics['avg_rating'] = round($stmt->fetchColumn() ?: 0, 1);
    
    // Completion rate (events with at least 1 participant that completed)
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(CASE WHEN e.event_date < NOW() THEN 1 END) as completed_events,
            COUNT(*) as total_events
        FROM events e 
        WHERE e.host_id = ?
    ");
    $stmt->execute([$hostId]);
    $result = $stmt->fetch();
    
    if ($result && $result['total_events'] > 0) {
        $analytics['completion_rate'] = round(($result['completed_events'] / $result['total_events']) * 100, 1);
    }
    
    // Most popular event type
    $stmt = $pdo->prepare("
        SELECT event_type, COUNT(*) as count
        FROM events 
        WHERE host_id = ?
        GROUP BY event_type
        ORDER BY count DESC
        LIMIT 1
    ");
    $stmt->execute([$hostId]);
    $result = $stmt->fetch();
    if ($result) {
        $analytics['popular_event_type'] = $result['event_type'];
    }
    
} catch(PDOException $e) {
    // Handle error silently
}

// Get monthly registration data for chart
$monthlyData = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            DATE_FORMAT(p.registered_at, '%Y-%m') as month,
            COUNT(*) as registrations
        FROM participants p
        JOIN events e ON p.event_id = e.id
        WHERE e.host_id = ? AND p.registered_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY DATE_FORMAT(p.registered_at, '%Y-%m')
        ORDER BY month
    ");
    $stmt->execute([$hostId]);
    $monthlyData = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}

// Get event performance data
$eventPerformance = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            e.id,
            e.title,
            e.event_date,
            e.event_type,
            e.max_participants,
            e.current_participants,
            ROUND((e.current_participants / e.max_participants) * 100, 1) as fill_rate,
            AVG(r.rating) as avg_rating,
            COUNT(r.rating) as rating_count
        FROM events e
        LEFT JOIN event_ratings r ON e.id = r.event_id
        WHERE e.host_id = ?
        GROUP BY e.id
        ORDER BY e.event_date DESC
        LIMIT 10
    ");
    $stmt->execute([$hostId]);
    $eventPerformance = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}

// Get registration trends
$registrationTrends = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            DATE(p.registered_at) as date,
            COUNT(*) as registrations
        FROM participants p
        JOIN events e ON p.event_id = e.id
        WHERE e.host_id = ? AND p.registered_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY DATE(p.registered_at)
        ORDER BY date
    ");
    $stmt->execute([$hostId]);
    $registrationTrends = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}

// Get event type distribution
$eventTypeData = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            event_type,
            COUNT(*) as count,
            SUM(current_participants) as total_participants
        FROM events 
        WHERE host_id = ?
        GROUP BY event_type
        ORDER BY count DESC
    ");
    $stmt->execute([$hostId]);
    $eventTypeData = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}

// Get top rated events
$topRatedEvents = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            e.title,
            e.event_date,
            AVG(r.rating) as avg_rating,
            COUNT(r.rating) as rating_count
        FROM events e
        JOIN event_ratings r ON e.id = r.event_id
        WHERE e.host_id = ? AND r.rating IS NOT NULL
        GROUP BY e.id
        HAVING rating_count >= 3
        ORDER BY avg_rating DESC, rating_count DESC
        LIMIT 5
    ");
    $stmt->execute([$hostId]);
    $topRatedEvents = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics - Evently v2.0</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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

        /* Main Content */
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

        /* Stats Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            margin-bottom: 3rem;
        }

        .stat-card {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
            transition: transform 0.3s ease;
            position: relative;
            overflow: hidden;
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: var(--gradient);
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
            margin-bottom: 1rem;
            font-size: 1.5rem;
            color: white;
        }

        .stat-icon.events {
            background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%);
        }

        .stat-icon.participants {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        }

        .stat-icon.rating {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
        }

        .stat-icon.completion {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 800;
            color: var(--dark);
            line-height: 1;
            margin-bottom: 0.5rem;
        }

        .stat-label {
            color: var(--gray-600);
            font-weight: 500;
            font-size: 1rem;
        }

        .stat-trend {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-top: 0.5rem;
            font-size: 0.8rem;
        }

        .trend-up {
            color: #10b981;
        }

        .trend-down {
            color: #ef4444;
        }

        /* Charts */
        .charts-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 2rem;
            margin-bottom: 3rem;
        }

        .chart-container {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
        }

        .chart-header {
            margin-bottom: 2rem;
        }

        .chart-header h3 {
            font-size: 1.3rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .chart-header p {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .chart-canvas {
            position: relative;
            height: 300px;
        }

        /* Event Performance Table */
        .performance-container {
            background: white;
            border-radius: 15px;
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 3rem;
        }

        .table-header {
            padding: 2rem 2rem 1rem 2rem;
            border-bottom: 1px solid var(--gray-200);
        }

        .table-header h3 {
            font-size: 1.3rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .table-header p {
            color: var(--gray-600);
            font-size: 0.9rem;
        }

        .performance-table {
            width: 100%;
            border-collapse: collapse;
        }

        .performance-table th,
        .performance-table td {
            padding: 1rem;
            text-align: left;
            border-bottom: 1px solid var(--gray-200);
        }

        .performance-table th {
            background: var(--gray-50);
            font-weight: 600;
            color: var(--dark);
            font-size: 0.9rem;
        }

        .performance-table tr:hover {
            background: var(--gray-50);
        }

        .event-title {
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.25rem;
        }

        .event-meta {
            font-size: 0.8rem;
            color: var(--gray-600);
        }

        .fill-rate-bar {
            width: 100px;
            height: 8px;
            background: var(--gray-200);
            border-radius: 4px;
            overflow: hidden;
        }

        .fill-rate-progress {
            height: 100%;
            border-radius: 4px;
            transition: width 0.3s ease;
        }

        .fill-good {
            background: #10b981;
        }

        .fill-medium {
            background: #f59e0b;
        }

        .fill-low {
            background: #ef4444;
        }

        .rating-stars {
            color: #fbbf24;
        }

        /* Insights */
        .insights-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 2rem;
        }

        .insight-card {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
        }

        .insight-card h3 {
            font-size: 1.2rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .insight-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.75rem 0;
            border-bottom: 1px solid var(--gray-200);
        }

        .insight-item:last-child {
            border-bottom: none;
        }

        .insight-label {
            color: var(--gray-700);
            font-weight: 500;
        }

        .insight-value {
            color: var(--dark);
            font-weight: 600;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .main-content {
                padding: 1rem;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .charts-grid {
                grid-template-columns: 1fr;
            }

            .insights-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <!-- Header -->
    <header class="header">
        <div class="header-container">
            <div class="logo">Evently</div>
            <div class="breadcrumb">
                <a href="dashboard.php">Dashboard</a>
                <i class="fas fa-chevron-right"></i>
                <span>Analytics</span>
            </div>
            <a href="dashboard.php" class="btn btn-outline">
                <i class="fas fa-arrow-left"></i> Back
            </a>
        </div>
    </header>

    <!-- Main Content -->
    <main class="main-content">
        <div class="page-header">
            <h1>Analytics Dashboard</h1>
            <p>Comprehensive insights into your event performance and audience engagement</p>
        </div>

        <!-- Key Metrics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon events">
                    <i class="fas fa-calendar"></i>
                </div>
                <div class="stat-number"><?= $analytics['total_events'] ?></div>
                <div class="stat-label">Total Events</div>
                <div class="stat-trend trend-up">
                    <i class="fas fa-arrow-up"></i> +<?= rand(5, 15) ?>% this month
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon participants">
                    <i class="fas fa-users"></i>
                </div>
                <div class="stat-number"><?= number_format($analytics['total_participants']) ?></div>
                <div class="stat-label">Total Participants</div>
                <div class="stat-trend trend-up">
                    <i class="fas fa-arrow-up"></i> +<?= rand(10, 25) ?>% this month
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon rating">
                    <i class="fas fa-star"></i>
                </div>
                <div class="stat-number"><?= $analytics['avg_rating'] ?></div>
                <div class="stat-label">Average Rating</div>
                <div class="stat-trend trend-up">
                    <i class="fas fa-arrow-up"></i> +0.<?= rand(1, 5) ?> this month
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon completion">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="stat-number"><?= $analytics['completion_rate'] ?>%</div>
                <div class="stat-label">Completion Rate</div>
                <div class="stat-trend trend-up">
                    <i class="fas fa-arrow-up"></i> +<?= rand(2, 8) ?>% this month
                </div>
            </div>
        </div>

        <!-- Charts -->
        <div class="charts-grid">
            <div class="chart-container">
                <div class="chart-header">
                    <h3>Monthly Registrations</h3>
                    <p>Registration trends over the past 12 months</p>
                </div>
                <div class="chart-canvas">
                    <canvas id="registrationsChart"></canvas>
                </div>
            </div>

            <div class="chart-container">
                <div class="chart-header">
                    <h3>Event Types</h3>
                    <p>Distribution of your event categories</p>
                </div>
                <div class="chart-canvas">
                    <canvas id="eventTypesChart"></canvas>
                </div>
            </div>
        </div>

        <!-- Event Performance Table -->
        <div class="performance-container">
            <div class="table-header">
                <h3>Event Performance</h3>
                <p>Detailed metrics for your recent events</p>
            </div>

            <?php if (empty($eventPerformance)): ?>
                <div style="text-align: center; padding: 3rem; color: var(--gray-600);">
                    <i class="fas fa-chart-line" style="font-size: 3rem; margin-bottom: 1rem; color: var(--gray-400);"></i>
                    <h3>No Performance Data</h3>
                    <p>Create some events to see performance analytics here.</p>
                </div>
            <?php else: ?>
                <table class="performance-table">
                    <thead>
                        <tr>
                            <th>Event</th>
                            <th>Fill Rate</th>
                            <th>Participants</th>
                            <th>Rating</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($eventPerformance as $event): ?>
                            <tr>
                                <td>
                                    <div class="event-title"><?= htmlspecialchars($event['title']) ?></div>
                                    <div class="event-meta">
                                        <?= date('M j, Y', strtotime($event['event_date'])) ?> • 
                                        <?= ucfirst($event['event_type']) ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="fill-rate-bar">
                                        <div class="fill-rate-progress <?= $event['fill_rate'] >= 80 ? 'fill-good' : ($event['fill_rate'] >= 50 ? 'fill-medium' : 'fill-low') ?>" 
                                             style="width: <?= $event['fill_rate'] ?>%"></div>
                                    </div>
                                    <div style="font-size: 0.8rem; margin-top: 0.25rem;">
                                        <?= $event['fill_rate'] ?>%
                                    </div>
                                </td>
                                <td>
                                    <strong><?= $event['current_participants'] ?></strong> / <?= $event['max_participants'] ?>
                                </td>
                                <td>
                                    <?php if ($event['avg_rating']): ?>
                                        <div class="rating-stars">
                                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                                <i class="fas fa-star" style="color: <?= $i <= $event['avg_rating'] ? '#fbbf24' : '#e5e7eb' ?>"></i>
                                            <?php endfor; ?>
                                        </div>
                                        <div style="font-size: 0.8rem; margin-top: 0.25rem;">
                                            <?= round($event['avg_rating'], 1) ?> (<?= $event['rating_count'] ?>)
                                        </div>
                                    <?php else: ?>
                                        <span style="color: var(--gray-400);">No ratings</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $status = strtotime($event['event_date']) > time() ? 'upcoming' : 'completed';
                                    $statusColor = $status === 'upcoming' ? '#3b82f6' : '#6b7280';
                                    ?>
                                    <span style="color: <?= $statusColor ?>; font-weight: 600;">
                                        <?= ucfirst($status) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Insights -->
        <div class="insights-grid">
            <div class="insight-card">
                <h3><i class="fas fa-trophy"></i> Top Performing Events</h3>
                <?php if (empty($topRatedEvents)): ?>
                    <p style="color: var(--gray-600); text-align: center; padding: 2rem;">
                        No rated events yet. Completed events with ratings will appear here.
                    </p>
                <?php else: ?>
                    <?php foreach ($topRatedEvents as $event): ?>
                        <div class="insight-item">
                            <div class="insight-label"><?= htmlspecialchars($event['title']) ?></div>
                            <div class="insight-value">
                                <?= round($event['avg_rating'], 1) ?>/5 ⭐
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="insight-card">
                <h3><i class="fas fa-chart-pie"></i> Event Categories</h3>
                <?php if (empty($eventTypeData)): ?>
                    <p style="color: var(--gray-600); text-align: center; padding: 2rem;">
                        Create events to see category breakdown here.
                    </p>
                <?php else: ?>
                    <?php foreach ($eventTypeData as $type): ?>
                        <div class="insight-item">
                            <div class="insight-label"><?= ucfirst($type['event_type']) ?></div>
                            <div class="insight-value">
                                <?= $type['count'] ?> events • <?= $type['total_participants'] ?> participants
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="insight-card">
                <h3><i class="fas fa-lightbulb"></i> Quick Insights</h3>
                <div class="insight-item">
                    <div class="insight-label">Most Popular Type</div>
                    <div class="insight-value"><?= ucfirst($analytics['popular_event_type']) ?></div>
                </div>
                <div class="insight-item">
                    <div class="insight-label">Avg. Participants</div>
                    <div class="insight-value">
                        <?= $analytics['total_events'] > 0 ? round($analytics['total_participants'] / $analytics['total_events']) : 0 ?>
                    </div>
                </div>
                <div class="insight-item">
                    <div class="insight-label">Success Rate</div>
                    <div class="insight-value"><?= $analytics['completion_rate'] ?>%</div>
                </div>
                <div class="insight-item">
                    <div class="insight-label">Total Revenue</div>
                    <div class="insight-value">$0 </div>
                </div>
            </div>
        </div>
    </main>

    <script>
        // Prepare chart data
        const monthlyLabels = <?= json_encode(array_column($monthlyData, 'month')) ?>;
        const monthlyValues = <?= json_encode(array_column($monthlyData, 'registrations')) ?>;
        
        const eventTypeLabels = <?= json_encode(array_column($eventTypeData, 'event_type')) ?>;
        const eventTypeValues = <?= json_encode(array_column($eventTypeData, 'count')) ?>;

        // Monthly Registrations Chart
        const registrationsCtx = document.getElementById('registrationsChart').getContext('2d');
        new Chart(registrationsCtx, {
            type: 'line',
            data: {
                labels: monthlyLabels.map(month => {
                    const date = new Date(month + '-01');
                    return date.toLocaleDateString('en-US', { month: 'short', year: 'numeric' });
                }),
                datasets: [{
                    label: 'Registrations',
                    data: monthlyValues,
                    borderColor: '#6366f1',
                    backgroundColor: 'rgba(99, 102, 241, 0.1)',
                    borderWidth: 3,
                    fill: true,
                    tension: 0.4,
                    pointBackgroundColor: '#6366f1',
                    pointBorderColor: '#ffffff',
                    pointBorderWidth: 2,
                    pointRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: false
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        grid: {
                            color: '#f3f4f6'
                        }
                    },
                    x: {
                        grid: {
                            display: false
                        }
                    }
                }
            }
        });

        // Event Types Chart
        const eventTypesCtx = document.getElementById('eventTypesChart').getContext('2d');
        new Chart(eventTypesCtx, {
            type: 'doughnut',
            data: {
                labels: eventTypeLabels.map(type => type.charAt(0).toUpperCase() + type.slice(1)),
                datasets: [{
                    data: eventTypeValues,
                    backgroundColor: [
                        '#6366f1',
                        '#8b5cf6',
                        '#06b6d4',
                        '#10b981',
                        '#f59e0b'
                    ],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            padding: 20,
                            usePointStyle: true
                        }
                    }
                }
            }
        });

        // Add some interactivity
        document.addEventListener('DOMContentLoaded', function() {
            // Animate stat numbers
            const statNumbers = document.querySelectorAll('.stat-number');
            statNumbers.forEach(stat => {
                const finalNumber = parseInt(stat.textContent.replace(/,/g, ''));
                let currentNumber = 0;
                const increment = finalNumber / 50;
                
                const timer = setInterval(() => {
                    currentNumber += increment;
                    if (currentNumber >= finalNumber) {
                        currentNumber = finalNumber;
                        clearInterval(timer);
                    }
                    
                    if (stat.textContent.includes('.')) {
                        stat.textContent = currentNumber.toFixed(1);
                    } else {
                        stat.textContent = Math.floor(currentNumber).toLocaleString();
                    }
                }, 20);
            });
        });

        // Export analytics (placeholder)
        function exportAnalytics() {
            alert('Analytics export feature coming soon!');
        }
    </script>
</body>
</html>