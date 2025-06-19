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
$hostName = $_SESSION['host_name'];
$hostCompany = $_SESSION['host_company'] ?? '';

$message = '';
$messageType = '';
if ($_POST && isset($_POST['action'])) {
    header('Content-Type: application/json');
    
    switch ($_POST['action']) {
        case 'export_participants':
            $eventId = intval($_POST['event_id']);
            $stmt = $pdo->prepare("SELECT title FROM events WHERE id = ? AND host_id = ?");
            $stmt->execute([$eventId, $hostId]);
            $event = $stmt->fetch();
            
            if (!$event) {
                echo json_encode(['success' => false, 'message' => 'Event not found']);
                exit;
            }
            $stmt = $pdo->prepare("
                SELECT p.*, t.ticket_code, t.joined_at, t.status as ticket_status
                FROM participants p
                JOIN tickets t ON p.id = t.participant_id
                WHERE p.event_id = ? AND p.registration_status = 'confirmed'
                ORDER BY p.registered_at DESC
            ");
            $stmt->execute([$eventId]);
            $participants = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $csv = "Name,Email,Phone,Company,Ticket Code,Registration Date,Joined At,Status\n";
            foreach ($participants as $participant) {
                $csv .= sprintf(
                    '"%s","%s","%s","%s","%s","%s","%s","%s"' . "\n",
                    $participant['full_name'],
                    $participant['email'],
                    $participant['phone'] ?? '',
                    $participant['company'] ?? '',
                    $participant['ticket_code'],
                    date('Y-m-d H:i', strtotime($participant['registered_at'])),
                    $participant['joined_at'] ? date('Y-m-d H:i', strtotime($participant['joined_at'])) : 'Not joined',
                    ucfirst($participant['ticket_status'])
                );
            }
            
            echo json_encode([
                'success' => true, 
                'csv' => $csv,
                'filename' => sanitize_filename($event['title']) . '_participants.csv'
            ]);
            exit;
            
        case 'cancel_registration':
            $participantId = intval($_POST['participant_id']);
            
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("
                    SELECT p.event_id, e.title, e.current_participants
                    FROM participants p
                    JOIN events e ON p.event_id = e.id
                    WHERE p.id = ? AND e.host_id = ?
                ");
                $stmt->execute([$participantId, $hostId]);
                $result = $stmt->fetch();
                
                if (!$result) {
                    throw new Exception('Participant not found');
                }
                $stmt = $pdo->prepare("UPDATE participants SET registration_status = 'cancelled' WHERE id = ?");
                $stmt->execute([$participantId]);
                
                $stmt = $pdo->prepare("UPDATE tickets SET status = 'cancelled' WHERE participant_id = ?");
                $stmt->execute([$participantId]);
                
                // Update event participant count
                $stmt = $pdo->prepare("UPDATE events SET current_participants = current_participants - 1 WHERE id = ?");
                $stmt->execute([$result['event_id']]);
                
                $pdo->commit();
                
                echo json_encode(['success' => true, 'message' => 'Registration cancelled successfully']);
                exit;
                
            } catch (Exception $e) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => 'Failed to cancel registration']);
                exit;
            }
    }
}

// Get filter parameters
$eventFilter = $_GET['event'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$searchFilter = $_GET['search'] ?? '';

// Get host's events for filter dropdown
$hostEvents = [];
try {
    $stmt = $pdo->prepare("SELECT id, title, event_date FROM events WHERE host_id = ? ORDER BY event_date DESC");
    $stmt->execute([$hostId]);
    $hostEvents = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    // Handle error silently
}

// Build participants query
$sql = "
    SELECT 
        p.*,
        e.id as event_id,
        e.title as event_title,
        e.event_date,
        e.event_type,
        t.ticket_code,
        t.joined_at,
        t.join_count,
        t.status as ticket_status,
        CASE 
            WHEN e.event_date > NOW() THEN 'upcoming'
            WHEN NOW() BETWEEN e.event_date AND DATE_ADD(e.event_date, INTERVAL e.duration_hours HOUR) THEN 'live'
            ELSE 'completed'
        END as event_status
    FROM participants p
    JOIN events e ON p.event_id = e.id
    JOIN tickets t ON p.id = t.participant_id
    WHERE e.host_id = ?
";

$params = [$hostId];

if ($eventFilter) {
    $sql .= " AND e.id = ?";
    $params[] = $eventFilter;
}

if ($statusFilter) {
    $sql .= " AND p.registration_status = ?";
    $params[] = $statusFilter;
}

if ($searchFilter) {
    $sql .= " AND (p.full_name LIKE ? OR p.email LIKE ? OR p.company LIKE ?)";
    $params[] = "%$searchFilter%";
    $params[] = "%$searchFilter%";
    $params[] = "%$searchFilter%";
}

$sql .= " ORDER BY p.registered_at DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $participants = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $participants = [];
}

// Get statistics
$stats = [
    'total_participants' => 0,
    'confirmed_participants' => 0,
    'cancelled_participants' => 0,
    'active_tickets' => 0
];

try {
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN p.registration_status = 'confirmed' THEN 1 ELSE 0 END) as confirmed,
            SUM(CASE WHEN p.registration_status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
            SUM(CASE WHEN t.status = 'active' THEN 1 ELSE 0 END) as active_tickets
        FROM participants p
        JOIN events e ON p.event_id = e.id
        JOIN tickets t ON p.id = t.participant_id
        WHERE e.host_id = ?
    ");
    $stmt->execute([$hostId]);
    $result = $stmt->fetch();
    
    if ($result) {
        $stats['total_participants'] = $result['total'];
        $stats['confirmed_participants'] = $result['confirmed'];
        $stats['cancelled_participants'] = $result['cancelled'];
        $stats['active_tickets'] = $result['active_tickets'];
    }
} catch(PDOException $e) {
    // Handle error silently
}

function sanitize_filename($filename) {
    return preg_replace('/[^A-Za-z0-9_\-]/', '_', $filename);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Participants - Evently v2.0</title>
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

        .btn-success {
            background: #10b981;
            color: white;
        }

        .btn-success:hover {
            background: #059669;
            transform: translateY(-1px);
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
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 3rem;
        }

        .stat-card {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
            transition: transform 0.3s ease;
        }

        .stat-card:hover {
            transform: translateY(-5px);
        }

        .stat-icon {
            width: 50px;
            height: 50px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 1rem;
            font-size: 1.5rem;
            color: white;
        }

        .stat-icon.total {
            background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%);
        }

        .stat-icon.confirmed {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        }

        .stat-icon.cancelled {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
        }

        .stat-icon.active {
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

        /* Filters */
        .filters {
            background: white;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
        }

        .filters-row {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr auto;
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

        /* Participants Table */
        .participants-container {
            background: white;
            border-radius: 15px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .table-header {
            padding: 2rem 2rem 1rem 2rem;
            border-bottom: 1px solid var(--gray-200);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .table-header h3 {
            font-size: 1.3rem;
            font-weight: 600;
            color: var(--dark);
        }

        .table-actions {
            display: flex;
            gap: 1rem;
        }

        .participants-table {
            width: 100%;
            border-collapse: collapse;
        }

        .participants-table th,
        .participants-table td {
            padding: 1rem;
            text-align: left;
            border-bottom: 1px solid var(--gray-200);
        }

        .participants-table th {
            background: var(--gray-50);
            font-weight: 600;
            color: var(--dark);
            font-size: 0.9rem;
        }

        .participants-table tr:hover {
            background: var(--gray-50);
        }

        .participant-info {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .participant-avatar {
            width: 40px;
            height: 40px;
            background: var(--gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 600;
            font-size: 0.9rem;
        }

        .participant-details h4 {
            font-size: 1rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 0.25rem;
        }

        .participant-details p {
            font-size: 0.8rem;
            color: var(--gray-600);
        }

        .event-info {
            font-size: 0.9rem;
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

        .ticket-code {
            font-family: monospace;
            background: var(--gray-100);
            padding: 0.5rem;
            border-radius: 5px;
            font-size: 0.8rem;
            font-weight: 600;
        }

        .status-badge {
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .status-badge.confirmed {
            background: rgba(34, 197, 94, 0.1);
            color: #16a34a;
        }

        .status-badge.cancelled {
            background: rgba(239, 68, 68, 0.1);
            color: #dc2626;
        }

        .status-badge.pending {
            background: rgba(245, 158, 11, 0.1);
            color: #d97706;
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
        }

        .event-status.completed {
            background: rgba(107, 114, 128, 0.1);
            color: #6b7280;
        }

        .action-buttons {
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

        /* Responsive */
        @media (max-width: 768px) {
            .main-content {
                padding: 1rem;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .filters-row {
                grid-template-columns: 1fr;
                gap: 1rem;
            }

            .participants-table {
                font-size: 0.8rem;
            }

            .participants-table th,
            .participants-table td {
                padding: 0.75rem 0.5rem;
            }

            .table-actions {
                flex-direction: column;
                gap: 0.5rem;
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
                <span>Participants</span>
            </div>
            <a href="dashboard.php" class="btn btn-outline">
                <i class="fas fa-arrow-left"></i> Back
            </a>
        </div>
    </header>

    <!-- Main Content -->
    <main class="main-content">
        <div class="page-header">
            <h1>Participants Management</h1>
            <p>View and manage participants across all your events</p>
        </div>

        <!-- Stats Cards -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon total">
                    <i class="fas fa-users"></i>
                </div>
                <div class="stat-number"><?= $stats['total_participants'] ?></div>
                <div class="stat-label">Total Participants</div>
            </div>

            <div class="stat-card">
                <div class="stat-icon confirmed">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="stat-number"><?= $stats['confirmed_participants'] ?></div>
                <div class="stat-label">Confirmed</div>
            </div>

            <div class="stat-card">
                <div class="stat-icon cancelled">
                    <i class="fas fa-times-circle"></i>
                </div>
                <div class="stat-number"><?= $stats['cancelled_participants'] ?></div>
                <div class="stat-label">Cancelled</div>
            </div>

            <div class="stat-card">
                <div class="stat-icon active">
                    <i class="fas fa-ticket-alt"></i>
                </div>
                <div class="stat-number"><?= $stats['active_tickets'] ?></div>
                <div class="stat-label">Active Tickets</div>
            </div>
        </div>

        <!-- Filters -->
        <div class="filters">
            <form method="GET" id="filterForm">
                <div class="filters-row">
                    <div class="filter-group">
                        <label for="search">Search Participants</label>
                        <input type="text" id="search" name="search" 
                               value="<?= htmlspecialchars($searchFilter) ?>"
                               placeholder="Search by name, email, or company...">
                    </div>
                    <div class="filter-group">
                        <label for="event">Event</label>
                        <select id="event" name="event">
                            <option value="">All Events</option>
                            <?php foreach ($hostEvents as $event): ?>
                                <option value="<?= $event['id'] ?>" <?= $eventFilter == $event['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($event['title']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            <option value="">All Status</option>
                            <option value="confirmed" <?= $statusFilter === 'confirmed' ? 'selected' : '' ?>>Confirmed</option>
                            <option value="cancelled" <?= $statusFilter === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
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

        <!-- Participants Table -->
        <div class="participants-container">
            <div class="table-header">
                <h3>Participants (<?= count($participants) ?>)</h3>
                <div class="table-actions">
                    <button class="btn btn-success btn-sm" onclick="exportParticipants()">
                        <i class="fas fa-download"></i> Export CSV
                    </button>
                    <button class="btn btn-outline btn-sm" onclick="refreshData()">
                        <i class="fas fa-refresh"></i> Refresh
                    </button>
                </div>
            </div>

            <?php if (empty($participants)): ?>
                <div class="empty-state">
                    <i class="fas fa-users"></i>
                    <h3>No Participants Found</h3>
                    <p>No participants match your current filters. Try adjusting your search criteria.</p>
                </div>
            <?php else: ?>
                <table class="participants-table">
                    <thead>
                        <tr>
                            <th>Participant</th>
                            <th>Event</th>
                            <th>Ticket</th>
                            <th>Registration</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($participants as $participant): ?>
                            <tr>
                                <td>
                                    <div class="participant-info">
                                        <div class="participant-avatar">
                                            <?= strtoupper(substr($participant['full_name'], 0, 1)) ?>
                                        </div>
                                        <div class="participant-details">
                                            <h4><?= htmlspecialchars($participant['full_name']) ?></h4>
                                            <p><?= htmlspecialchars($participant['email']) ?></p>
                                            <?php if ($participant['company']): ?>
                                                <p><?= htmlspecialchars($participant['company']) ?></p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="event-info">
                                        <div class="event-title"><?= htmlspecialchars($participant['event_title']) ?></div>
                                        <div class="event-meta">
                                            <?= date('M j, Y g:i A', strtotime($participant['event_date'])) ?>
                                            <span class="event-status <?= $participant['event_status'] ?>">
                                                <?= ucfirst($participant['event_status']) ?>
                                            </span>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="ticket-code"><?= htmlspecialchars($participant['ticket_code']) ?></div>
                                    <?php if ($participant['joined_at']): ?>
                                        <div style="font-size: 0.8rem; color: var(--gray-600); margin-top: 0.5rem;">
                                            Joined: <?= date('M j, g:i A', strtotime($participant['joined_at'])) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="font-size: 0.9rem; color: var(--gray-700);">
                                        <?= date('M j, Y', strtotime($participant['registered_at'])) ?>
                                    </div>
                                    <div style="font-size: 0.8rem; color: var(--gray-600);">
                                        <?= date('g:i A', strtotime($participant['registered_at'])) ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="status-badge <?= $participant['registration_status'] ?>">
                                        <?= ucfirst($participant['registration_status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <button class="btn btn-outline btn-sm" 
                                                onclick="viewParticipant(<?= $participant['id'] ?>)"
                                                title="View Details">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                        <?php if ($participant['registration_status'] === 'confirmed'): ?>
                                            <button class="btn btn-danger btn-sm" 
                                                    onclick="cancelRegistration(<?= $participant['id'] ?>, '<?= htmlspecialchars($participant['full_name'], ENT_QUOTES) ?>')"
                                                    title="Cancel Registration">
                                                <i class="fas fa-times"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </main>

    <script>
        // Auto-submit form on filter change
        document.getElementById('search').addEventListener('input', debounce(function() {
            document.getElementById('filterForm').submit();
        }, 500));

        document.getElementById('event').addEventListener('change', function() {
            document.getElementById('filterForm').submit();
        });

        document.getElementById('status').addEventListener('change', function() {
            document.getElementById('filterForm').submit();
        });

        function debounce(func, wait) {
            let timeout;
            return function executedFunction(...args) {
                const later = () => {
                    clearTimeout(timeout);
                    func(...args);
                };
                clearTimeout(timeout);
                timeout = setTimeout(later, wait);
            };
        }

        // Export participants
        function exportParticipants() {
            const eventId = document.getElementById('event').value;
            
            if (!eventId) {
                showNotification('Please select a specific event to export participants', 'error');
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'export_participants');
            formData.append('event_id', eventId);
            
            fetch('participants.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Create and download CSV file
                    const blob = new Blob([data.csv], { type: 'text/csv' });
                    const url = window.URL.createObjectURL(blob);
                    const link = document.createElement('a');
                    link.href = url;
                    link.download = data.filename;
                    link.click();
                    window.URL.revokeObjectURL(url);
                    
                    showNotification('Participants exported successfully!', 'success');
                } else {
                    showNotification(data.message, 'error');
                }
            })
            .catch(error => {
                showNotification('Export failed. Please try again.', 'error');
            });
        }

        // Cancel registration
        function cancelRegistration(participantId, participantName) {
            if (!confirm(`Are you sure you want to cancel ${participantName}'s registration?\n\nThis action cannot be undone.`)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'cancel_registration');
            formData.append('participant_id', participantId);
            
            fetch('participants.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showNotification(data.message, 'success');
                    setTimeout(() => {
                        window.location.reload();
                    }, 1500);
                } else {
                    showNotification(data.message, 'error');
                }
            })
            .catch(error => {
                showNotification('Failed to cancel registration. Please try again.', 'error');
            });
        }

        // View participant details (placeholder)
        function viewParticipant(participantId) {
            showNotification('Participant detail view coming soon!', 'info');
        }

        // Refresh data
        function refreshData() {
            window.location.reload();
        }

        // Notification system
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
            
            // Add notification styles if not exist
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
                    .notification.info {
                        background: rgba(59, 130, 246, 0.95);
                        color: white;
                        border: 1px solid rgba(59, 130, 246, 0.3);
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