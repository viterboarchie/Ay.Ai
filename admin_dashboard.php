<?php
session_start();
require_once "db.php";

// 1. SECURITY CHECK
if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

$username = $_SESSION["username"];

// Ensure the helper function exists in db.php
if (!function_exists('isAdmin')) {
    die("Error: isAdmin function missing in db.php");
}

if (!isAdmin($username)) {
    die("<div style='font-family:sans-serif;padding:20px;color:#721c24;background:#f8d7da;text-align:center;'>
            <h1>Access Denied</h1>
            <p>You do not have permission to access this page.</p>
            <a href='homepage.php'>Return to User Dashboard</a>
         </div>");
}

// 2. FETCH DATA

// --- START: NEW SORTING LOGIC ---
$valid_sort_columns = ['username', 'filename', 'file_type', 'status', 'upload_time'];
$default_sort = 'upload_time';
$default_order = 'DESC';

$sort_col = $default_sort;
$sort_order = $default_order;

if (isset($_GET['sort']) && in_array($_GET['sort'], $valid_sort_columns)) {
    $sort_col = $_GET['sort'];
    
    // Check if the current sort column is being re-sorted
    if (isset($_SESSION['last_sort_col']) && $_SESSION['last_sort_col'] === $sort_col) {
        $sort_order = ($_SESSION['last_sort_order'] === 'ASC') ? 'DESC' : 'ASC';
    } else {
        // If sorting a new column, default to ASC, except for time which defaults to DESC
        $sort_order = ($sort_col === 'upload_time') ? 'DESC' : 'ASC';
    }
}

// Store the current sort state in session
$_SESSION['last_sort_col'] = $sort_col;
$_SESSION['last_sort_order'] = $sort_order;
// --- END: NEW SORTING LOGIC ---

// --- START: NEW FILTER LOGIC ---
$filter_category = $_GET['filter'] ?? 'all';
$filter_where_clause = '';
$valid_filter_categories = ['all', 'review', 'flagged', 'verified'];

if (!in_array($filter_category, $valid_filter_categories)) {
    $filter_category = 'all';
}

if ($filter_category === 'review') {
    // pending, processing, review
    $filter_where_clause = "WHERE status IN ('pending', 'processing', 'review')";
} elseif ($filter_category === 'flagged') {
    // failed, rejected, ai_detected_fake, flagged, fake
    $filter_where_clause = "WHERE status IN ('failed', 'rejected', 'ai_detected_fake', 'flagged', 'fake')";
} elseif ($filter_category === 'verified') {
    // completed, clean, ai_verified, real
    $filter_where_clause = "WHERE status IN ('completed', 'clean', 'ai_verified', 'real')";
} else {
    // filter_category is 'all' - no WHERE clause needed
    $filter_where_clause = "";
}
// --- END: NEW FILTER LOGIC ---


$stats = [
    'total_uploads' => 0,
    'to_review' => 0,
    'flagged' => 0,
    'verified' => 0
];

// Get Counts
$statRes = $conn->query("SELECT status, COUNT(*) as count FROM uploads GROUP BY status");
if ($statRes) {
    while ($row = $statRes->fetch_assoc()) {
        $s = strtolower($row['status']);
        $count = $row['count'];
        
        if (in_array($s, ['pending', 'processing', 'review'])) {
            $stats['to_review'] += $count;
        } elseif (in_array($s, ['completed', 'clean', 'ai_verified', 'real'])) {
            $stats['verified'] += $count;
        } elseif (in_array($s, ['failed', 'rejected', 'ai_detected_fake', 'flagged', 'fake'])) {
            $stats['flagged'] += $count;
        }
        $stats['total_uploads'] += $count;
    }
}

// Get Recent Uploads Stream - MODIFIED QUERY to include filter
$recentUploads = [];
$streamQuery = "SELECT id, username, filename, file_type, status, upload_time FROM uploads 
                {$filter_where_clause}
                ORDER BY {$sort_col} {$sort_order} LIMIT 10"; 

$streamRes = $conn->query($streamQuery);
if ($streamRes) {
    while ($row = $streamRes->fetch_assoc()) {
        $recentUploads[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Console - AY.ai</title>
    <link rel="stylesheet" href="admin_dashboard.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
</head>
<body>

<div class="admin-wrapper">

    <?php include 'admin_sidebar.php'; ?>
    <main class="main-content">
        <header class="top-bar">
            <div class="page-title">
                <h2>Dashboard Overview</h2>
                <p>Real-time system monitoring and content verification.</p>
            </div>
            <div class="header-tools">
                <div class="system-status">
                    <span class="status-dot pulse"></span> System Operational
                </div>
            </div>
        </header>

        <div class="dashboard-content">
            <div class="stats-grid">
                <a href="?filter=all" class="stat-card <?php echo $filter_category === 'all' ? 'active-filter' : ''; ?>">
                    <div class="stat-icon green"><span class="material-symbols-outlined">cloud_upload</span></div>
                    <div class="stat-data">
                        <h3><?php echo number_format($stats['total_uploads']); ?></h3>
                        <p>Total Uploads</p>
                    </div>
                </a>
                
                <a href="?filter=review" class="stat-card <?php echo $filter_category === 'review' ? 'active-filter' : ''; ?>">
                    <div class="stat-icon orange"><span class="material-symbols-outlined">pending</span></div>
                    <div class="stat-data">
                        <h3><?php echo number_format($stats['to_review']); ?></h3>
                        <p>To Review</p>
                    </div>
                </a>
                
                <a href="?filter=flagged" class="stat-card <?php echo $filter_category === 'flagged' ? 'active-filter' : ''; ?>">
                    <div class="stat-icon red"><span class="material-symbols-outlined">flag</span></div>
                    <div class="stat-data">
                        <h3><?php echo number_format($stats['flagged']); ?></h3>
                        <p>Flagged Content</p>
                    </div>
                </a>
                
                <a href="?filter=verified" class="stat-card <?php echo $filter_category === 'verified' ? 'active-filter' : ''; ?>">
                    <div class="stat-icon blue"><span class="material-symbols-outlined">verified</span></div>
                    <div class="stat-data">
                        <h3><?php echo number_format($stats['verified']); ?></h3>
                        <p>Verified Real</p>
                    </div>
                </a>
            </div>

            <div class="content-split">
                <div class="panel table-panel">
                    <div class="panel-header">
                        <h3>Global Upload Stream (<?php echo htmlspecialchars(ucfirst($filter_category)); ?>)</h3>
                    </div>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th>
                                        <a href="?sort=username&filter=<?php echo $filter_category; ?>">
                                            User
                                        </a>
                                    </th>
                                    <th>File</th>
                                    <th>Type</th>
                                    
                                    <th>
                                        <a href="?sort=status&filter=<?php echo $filter_category; ?>">
                                            Status
                                        </a>
                                    </th>
                                    
                                    <th>
                                        <a href="?sort=upload_time&filter=<?php echo $filter_category; ?>">
                                            Time
                                        </a>
                                    </th>
                                    
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($recentUploads) > 0): ?>
                                    <?php foreach ($recentUploads as $row): ?>
                                    <tr>
                                        <td class="user-cell">
                                            <span class="material-symbols-outlined user-icon">person</span>
                                            <?php echo htmlspecialchars($row['username']); ?>
                                        </td>
                                        <td><?php echo htmlspecialchars(substr($row['filename'], 0, 15)) . '...'; ?></td>
                                        <td><span class="type-badge"><?php echo strtoupper($row['file_type']); ?></span></td>
                                        <td>
                                            <?php 
                                            $st = strtolower($row['status']);
                                            $badgeClass = 'neutral';
                                            
                                            if (in_array($st, ['flagged', 'fake', 'ai_detected_fake', 'failed'])) {
                                                $badgeClass = 'danger';
                                            } elseif (in_array($st, ['clean', 'real', 'ai_detected_real', 'completed'])) {
                                                $badgeClass = 'success';
                                            } elseif (in_array($st, ['review', 'pending', 'processing'])) {
                                                $badgeClass = 'warning';
                                            }
                                            ?>
                                            <span class="status-badge <?php echo $badgeClass; ?>">
                                                <?php echo htmlspecialchars(ucfirst($st)); ?>
                                            </span>
                                        </td>
                                        <td class="time-cell"><?php echo date('M d, H:i', strtotime($row['upload_time'])); ?></td>
                                        <td><button class="action-icon"><span class="material-symbols-outlined">visibility</span></button></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" style="text-align:center;padding:20px;">No uploads found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="side-widgets">
                    <div class="panel health-panel">
                        <h3>System Health</h3>
                        <div class="health-item">
                            <div class="health-info"><span class="material-symbols-outlined">dns</span> API Server</div>
                            <span class="health-status good">Healthy</span>
                        </div>
                        <div class="health-item">
                            <div class="health-info"><span class="material-symbols-outlined">memory</span> GPU Inference</div>
                            <span class="health-status warning">High Load (89%)</span>
                        </div>
                        <div class="health-item">
                            <div class="health-info"><span class="material-symbols-outlined">database</span> Database</div>
                            <span class="health-status good">Healthy</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>
</div>
</body>
</html>