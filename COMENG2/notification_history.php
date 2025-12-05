<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}
$username = $_SESSION["username"];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notification History - Media Verification System</title>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🔔 Notification History</h1>
            <a href="homepage.php" class="back-home">← Back to Home</a>
        </div>

        <div class="notification-list">
            <?php
            $stmt = $conn->prepare("SELECT * FROM notifications WHERE username = ? ORDER BY created_at DESC");
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows > 0): ?>
                <?php while ($row = $result->fetch_assoc()): ?>
                    <div class="notification-item <?php echo $row['is_read'] ? '' : 'unread'; ?>">
                        <div class="notification-icon">
                            <?php echo $row['is_read'] ? '✓' : '🔔'; ?>
                        </div>
                        <div class="notification-header">
                            <div class="notification-date">
                                <?php echo htmlspecialchars($row['created_at']); ?>
                            </div>
                            <?php if (!$row['is_read']): ?>
                                <span class="notification-badge">NEW</span>
                            <?php endif; ?>
                        </div>
                        <div class="notification-message">
                            <?php echo htmlspecialchars($row['message']); ?>
                        </div>
                    </div>
                <?php endwhile; ?>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-icon">📭</div>
                    <h3>No notifications yet</h3>
                    <p>Your notification history will appear here once you start using the system.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const notifications = document.querySelectorAll('.notification-item');
            notifications.forEach((notification, index) => {
                notification.style.animationDelay = `${index * 0.1}s`;
                notification.style.animation = 'slideUp 0.5s ease forwards';
            });
        });
    </script>
</body>
</html>
<?php
$stmt->close();
$conn->close();
?>