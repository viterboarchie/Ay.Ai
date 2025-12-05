<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}
$username = $_SESSION["username"];

// --- ADD THIS CHECK ---
$is_admin = isAdmin($username); 
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notification History - AY.ai</title>
    <link rel="stylesheet" href="notification_history.css">
    <link rel="stylesheet" href="footer.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
</head>
<body>
    <div class="container">
        <header class="page-header">
            <div class="header-content">
                <h2 class="card-title">Notification History</h2>
                <p>Review all system and file analysis notifications.</p>
            </div>
            <a href="<?php echo $is_admin ? 'admin_dashboard.php' : 'homepage.php'; ?>" class="back-link">
                <span class="material-symbols-outlined">arrow_back</span>
                Back to Dashboard
            </a>
        </header>

        <div class="notification-card card">
            <?php
            $stmt = $conn->prepare("SELECT * FROM notifications WHERE username = ? ORDER BY created_at DESC");
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows > 0): ?>
                <div class="notification-list">
                    <?php while ($row = $result->fetch_assoc()): ?>
                        <div class="notification-item <?php echo $row['is_read'] ? 'read' : 'unread'; ?>">
                            
                            <div class="notification-icon">
                                <span class="material-symbols-outlined">
                                    <?php echo $row['is_read'] ? 'task_alt' : 'notifications_active'; ?>
                                </span>
                            </div>
                            
                            <div class="notification-body">
                                <p class="notification-message">
                                    <?php echo htmlspecialchars($row['message']); ?>
                                </p>
                                <span class="notification-date">
                                    <?php echo htmlspecialchars($row['created_at']); ?>
                                </span>
                            </div>

                        </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <span class="material-symbols-outlined empty-icon">notifications_off</span>
                    <h3>No notifications yet</h3>
                    <p>Your notifications will appear here once you start using the system.</p>
                </div>
            <?php endif; ?>
        </div>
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
                <span class="footer-divider"></span>
                <a href="#">Contact Support</a>
            </div>
        </div>
    </footer>
</body>
</html>
<?php
$stmt->close();
$conn->close();
?>