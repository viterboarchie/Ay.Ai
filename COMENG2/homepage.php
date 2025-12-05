<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

$username = $_SESSION["username"];

$totalUploads = 0;
$processingCount = 0;
$verifiedCount = 0;
$rejectedCount = 0;

$statsStmt = $conn->prepare("SELECT status, COUNT(*) as count FROM uploads WHERE username = ? GROUP BY status");
if ($statsStmt) {
    $statsStmt->bind_param("s", $username);
    $statsStmt->execute();
    $result = $statsStmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        switch($row['status']) {
            case 'pending':
            case 'processing':
                $processingCount += $row['count'];
                break;
            case 'completed':
            case 'clean':
            case 'ai_verified':
            case 'ai_detected_real':
                $verifiedCount += $row['count'];
                break;
            case 'failed':
            case 'rejected':
            case 'ai_rejected':
            case 'ai_detected_fake':
                $rejectedCount += $row['count'];
                break;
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
    <title>Home - Media Verification System</title>
    <link rel="stylesheet" href="homepage.css">
</head>
<body>
    <div class="container">
        <header>
            <div class="welcome-section">
                <h1>Welcome, <?php echo htmlspecialchars($username); ?>! 👋</h1>
                <p>Media Verification System</p>
            </div>
            <form action="logout.php" method="POST">
                <button type="submit" class="logout-btn">Logout</button>
            </form>
        </header>

        <div id="notification-area"></div>

        <div class="main-content">
            <div class="card">
                <h3 class="section-title">Quick Stats</h3>
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-number"><?php echo $totalUploads; ?></div>
                        <div class="stat-label">Total Uploads</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-number"><?php echo $processingCount; ?></div>
                        <div class="stat-label">Processing</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-number"><?php echo $verifiedCount; ?></div>
                        <div class="stat-label">Verified</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-number"><?php echo $rejectedCount; ?></div>
                        <div class="stat-label">Rejected</div>
                    </div>
                </div>
            </div>

            <div class="card">
                <h3 class="section-title">Quick Actions</h3>
                <div class="history-links">
                    <a href="history.php?type=all" class="history-link">All History</a>
                    <a href="notification_history.php" class="history-link">Notifications</a>
                    <a href="detections_history.php" class="history-link">Detections</a>
                    <a href="upload.php?type=image" class="history-link">Upload Image</a>
                </div>
            </div>
        </div>

        <div class="card upload-section">
            <h3 class="section-title">Upload Media</h3>
            <p>Select what you want to upload:</p>
            <div class="upload-buttons">
                <a href="upload.php?type=image" class="upload-btn">📸 Imageeee</a>
                <a href="upload.php?type=video" class="upload-btn">🎥 Video</a>
                <a href="upload.php?type=audio" class="upload-btn">🔊 Audio</a>
                <a href="upload.php?type=text" class="upload-btn">📝 Text</a>
            </div>
        </div>
    </div>

    <script>
        function fetchNotifications() {
            fetch('get_notifications.php')
                .then(response => response.json())
                .then(data => {
                    const notificationArea = document.getElementById('notification-area');
                    if (data.length > 0) {
                        let html = '<div class="notification-panel">';
                        html += '<h3>📢 New Notifications</h3>';
                        data.forEach(notif => {
                            html += `<div class="notification-item">${notif.message}</div>`;
                        });
                        html += '</div>';
                        notificationArea.innerHTML = html;
                    } else {
                        notificationArea.innerHTML = '';
                    }
                })
                .catch(error => console.error('Error fetching notifications:', error));
        }

        setInterval(fetchNotifications, 30000);
        fetchNotifications();
    </script>
</body>
</html>