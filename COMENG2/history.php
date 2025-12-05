<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$username = $_SESSION["username"];
$uploadDir = "uploads/" . $username . "/";

$type = $_GET['type'] ?? 'all';
$historyTitle = "";
$queryFilter = "";

switch ($type) {
    case 'image': $historyTitle = "Image History"; $queryFilter = "AND file_type = 'image'"; break;
    case 'video': $historyTitle = "Video History"; $queryFilter = "AND file_type = 'video'"; break;
    case 'audio': $historyTitle = "Audio History"; $queryFilter = "AND file_type = 'audio'"; break;
    default: $historyTitle = "All Upload History"; break;
}

$uploadedFiles = [];
$query = "SELECT filename, file_type, upload_time, status FROM uploads WHERE username = ? " . $queryFilter . " ORDER BY upload_time DESC";
$stmt = $conn->prepare($query);
$stmt->bind_param("s", $username);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $uploadedFiles[] = $row;
}
$stmt->close();
$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($historyTitle); ?> - Media Verification System</title>
    <link rel="stylesheet" href="history.css">
</head>
<body>
    <div class="container">
        <div class="header">
            <h1><?php echo htmlspecialchars($historyTitle); ?></h1>
            <a href="homepage.php" class="back-home">← Back to Home</a>
        </div>

        <div class="nav-tabs">
            <a href="history.php?type=all" class="nav-tab <?php echo $type === 'all' ? 'active' : ''; ?>">All Files</a>
            <a href="history.php?type=image" class="nav-tab <?php echo $type === 'image' ? 'active' : ''; ?>">📸 Images</a>
            <a href="history.php?type=video" class="nav-tab <?php echo $type === 'video' ? 'active' : ''; ?>">🎥 Videos</a>
            <a href="history.php?type=audio" class="nav-tab <?php echo $type === 'audio' ? 'active' : ''; ?>">🔊 Audio</a>
            <a href="notification_history.php" class="nav-tab">🔔 Notifications</a>
            <a href="detections_history.php" class="nav-tab">🔍 Detections</a>
        </div>

        <?php if (empty($uploadedFiles)): ?>
            <div class="empty-state">
                <div class="empty-icon">📁</div>
                <h3>No files found</h3>
                <p>You haven't uploaded any <?php echo $type === 'all' ? 'files' : $type . 's'; ?> yet.</p>
                <a href="upload.php?type=<?php echo $type === 'all' ? 'image' : $type; ?>" class="nav-tab active empty-upload-link">
                    Upload Your First File
                </a>
            </div>
        <?php else: ?>
            <div class="files-grid">
                <?php foreach ($uploadedFiles as $file): ?>
                    <div class="file-card">
                        <div class="file-preview">
                            <?php 
                                switch($file['file_type']) {
                                    case 'image': echo '📸'; break;
                                    case 'video': echo '🎥'; break;
                                    case 'audio': echo '🔊'; break;
                                    default: echo '📁';
                                }
                            ?>
                        </div>
                        
                        <div class="file-header">
                            <div class="file-info">
                                <div class="file-name">
                                    <?php 
                                        $filePath = $uploadDir . basename($file['filename']);
                                        if (file_exists($filePath)) {
                                            echo "<a href='" . htmlspecialchars($filePath) . "' target='_blank' style='color: #333; text-decoration: none;'>" . 
                                                 htmlspecialchars($file['filename']) . "</a>";
                                        } else {
                                            echo htmlspecialchars($file['filename']);
                                        }
                                    ?>
                                </div>
                                <div class="file-meta">
                                    <span class="file-type"><?php echo strtoupper($file['file_type']); ?></span>
                                    <span class="file-status status-<?php echo htmlspecialchars($file['status']); ?>">
                                        <?php echo htmlspecialchars($file['status']); ?>
                                    </span>
                                </div>
                                <div class="upload-time">
                                    Uploaded: <?php echo htmlspecialchars($file['upload_time']); ?>
                                </div>
                            </div>
                        </div>

                        <div class="file-actions">
                            <button onclick="deleteFile('<?php echo htmlspecialchars($file['filename']); ?>')" 
                                    class="action-btn delete-btn">Delete</button>
                            <button onclick="renameFile('<?php echo htmlspecialchars($file['filename']); ?>')" 
                                    class="action-btn rename-btn">Rename</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <script>
        const csrfToken = "<?php echo $_SESSION['csrf_token']; ?>";

        function deleteFile(fileName) {
            if (confirm(`Are you sure you want to delete "${fileName}"?`)) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('filename', fileName);
                formData.append('csrf_token', csrfToken);
                
                fetch('manage_file.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.text())
                .then(result => {
                    alert(result);
                    location.reload();
                })
                .catch(error => {
                    alert('An error occurred. Please try again.');
                    console.error('Error:', error);
                });
            }
        }

        function renameFile(fileName) {
            const newName = prompt("Enter a new name for the file (keep the original extension):", fileName);
            if (newName && newName !== fileName) {
                const formData = new FormData();
                formData.append('action', 'rename');
                formData.append('filename', fileName);
                formData.append('newname', newName);
                formData.append('csrf_token', csrfToken);
                
                fetch('manage_file.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.text())
                .then(result => {
                    alert(result);
                    location.reload();
                })
                .catch(error => {
                    alert('An error occurred. Please try again.');
                    console.error('Error:', error);
                });
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.file-card');
            cards.forEach((card, index) => {
                card.style.animationDelay = `${index * 0.1}s`;
                card.style.animation = 'slideUp 0.5s ease forwards';
            });
        });
    </script>
</body>
</html>