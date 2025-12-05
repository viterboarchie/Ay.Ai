<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

// Session validation
if (isset($_SESSION['user_agent']) && $_SESSION['user_agent'] !== ($_SERVER['HTTP_USER_AGENT'] ?? '')) {
    session_destroy();
    header("Location: Login.php");
    exit;
}

$username = $_SESSION["username"];
$profile_icon = null; 

// Fetch user's profile icon
$stmt_user = $conn->prepare("SELECT profile_icon FROM users WHERE username = ?");
if ($stmt_user) {
    $stmt_user->bind_param("s", $username);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();
    if ($result_user->num_rows > 0) {
        $user_row = $result_user->fetch_assoc();
        $profile_icon = $user_row['profile_icon'];
    }
    $stmt_user->close();
}

// --- NEW: FETCH UNREAD NOTIFICATION COUNT ---
$notifCount = 0;
$stmt_notif = $conn->prepare("SELECT COUNT(*) as count FROM notifications WHERE username = ? AND is_read = 0");
if ($stmt_notif) {
    $stmt_notif->bind_param("s", $username);
    $stmt_notif->execute();
    $res_notif = $stmt_notif->get_result();
    $row_notif = $res_notif->fetch_assoc();
    $notifCount = $row_notif['count'];
    $stmt_notif->close();
}

// Fetch Stats
$totalUploads = 0;
$toReviewCount = 0;
$verifiedCount = 0;
$flaggedCount = 0;

$statsStmt = $conn->prepare("SELECT status, COUNT(*) as count FROM uploads WHERE username = ? GROUP BY status");
if ($statsStmt) {
    $statsStmt->bind_param("s", $username);
    $statsStmt->execute();
    $result = $statsStmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        switch($row['status']) {
            case 'pending': case 'processing': case 'review': $toReviewCount += $row['count']; break;
            case 'completed': case 'clean': case 'ai_verified': case 'ai_detected_real': $verifiedCount += $row['count']; break;
            case 'failed': case 'rejected': case 'ai_rejected': case 'ai_detected_fake': case 'flagged': $flaggedCount += $row['count']; break;
        }
        $totalUploads += $row['count'];
    }
    $statsStmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - AY.ai</title>
    <link rel="stylesheet" href="homepage.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
    <style>
        /* Badge style for notifications */
        .notif-badge {
            background-color: #ef4444;
            color: white;
            font-size: 0.75rem;
            padding: 2px 6px;
            border-radius: 10px;
            margin-left: 8px;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="container">
        
        <header>
            <div class="logo-area">
                <a href="homepage.php" class="logo">
                    <img src="AY_Colored.png" alt="AY.ai Logo">
                </a>
            </div>
            
            <div class="welcome-area">
                <h1>Welcome back, <?php echo htmlspecialchars($username); ?>!</h1>
                <p class="welcome-subtitle">Intelligent Multimedia Authenticity Checker</p>
            </div>

            <div class="header-actions">
                <div class="credits-section">
                    <span class="credit-icon">💳</span>
                    <span class="credit-value">300</span>
                    <span class="credit-divider">|</span>
                    <a href="profile.php" class="subscribe-link">Subscribe</a>
                </div>
                
                <a href="profile.php" class="profile-link" title="Profile Settings">
                    <?php if (!empty($profile_icon) && file_exists($profile_icon)): ?>
                        <img src="<?php echo htmlspecialchars($profile_icon); ?>" alt="Profile" class="profile-pic-header">
                    <?php else: ?>
                        <span class="material-symbols-outlined">account_circle</span>
                    <?php endif; ?>
                </a>
                
                <a href="logout.php" class="logout-btn-link">
                    <button type="button" class="logout-btn">Logout</button>
                </a>
            </div>
        </header>

        <main class="dashboard-grid">
            <div class="card quick-stats-card">
                <div class="stats-container">
                    <a href="history.php?type=all" class="stat-item">
                        <span class="stat-label">Total Uploads</span>
                        <span class="stat-number green"><?php echo $totalUploads; ?></span>
                    </a>
                    <a href="detections_history.php?status=pending" class="stat-item">
                        <span class="stat-label">To Review</span>
                        <span class="stat-number orange"><?php echo $toReviewCount; ?></span>
                    </a>
                    <a href="detections_history.php?status=flagged" class="stat-item">
                        <span class="stat-label">Flagged</span>
                        <span class="stat-number red"><?php echo $flaggedCount; ?></span>
                    </a>
                    <a href="detections_history.php?status=verified" class="stat-item">
                        <span class="stat-label">Verified</span>
                        <span class="stat-number blue"><?php echo $verifiedCount; ?></span>
                    </a>
                </div>
            </div>

            <div class="content-split-row">
                <div class="card select-media-card">
                    <h2 class="card-title">Select Media Format</h2>
                    <div class="media-buttons">
                        <a href="upload.php?type=image" class="media-btn">
                            <span class="material-symbols-outlined">image</span><span>Image</span>
                        </a>
                        <a href="upload.php?type=video" class="media-btn">
                            <span class="material-symbols-outlined">videocam</span><span>Video</span>
                        </a>
                        <a href="upload.php?type=audio" class="media-btn">
                            <span class="material-symbols-outlined">graphic_eq</span><span>Audio</span>
                        </a>
                         <a href="upload.php?type=text" class="media-btn">
                            <span class="material-symbols-outlined">article</span><span>Text (Beta)</span>
                        </a>
                    </div>
                </div>

                <div class="card quick-actions-card">
                    <h2 class="card-title">Quick Actions</h2>
                    <div class="action-buttons">
                        <a href="notification_history.php" class="action-btn notifications-btn">
                            <span class="material-symbols-outlined">notifications</span>
                            <span class="action-label">Notifications</span>
                            <?php if($notifCount > 0): ?>
                                <span class="notif-badge"><?php echo $notifCount; ?></span>
                            <?php endif; ?>
                        </a>
                        
                        <a href="detections_history.php" class="action-btn detections-btn">
                            <span class="material-symbols-outlined">history</span>
                            <span class="action-label">Detections</span>
                        </a>

                        <a href="history.php?type=all" class="action-btn uploads-btn">
                            <span class="material-symbols-outlined">image</span>
                            <span class="action-label">Uploads</span>
                        </a>
                        
                        <a href="feedback.php" class="action-btn feedback-btn">
                            <span class="material-symbols-outlined">chat</span>
                            <span class="action-label">Feedback</span>
                        </a>
                    </div>
                </div>
            </div>
            
        </main>
    </div>
    <footer class="site-footer">
        <div class="footer-container">
            <div class="footer-brand">
                <div class="footer-logo-circle">
                    <img src="AY.png" alt="AY.ai Logo" class="footer-logo-img">
                </div>
                <div class="footer-brand-text">
                    <div class="footer-title">AY.ai</div>
                    <div class="footer-subtitle">Intelligent Multimedia Authenticity Checker</div>
                </div>
            </div>
            <div class="footer-links">
                <a href="#">Terms of Service</a>
                <span class="footer-divider" aria-hidden="true"></span>
                <a href="#">Contact Support</a>
            </div>
        </div>
    </footer>
</body>
</html>