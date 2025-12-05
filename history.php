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
// Check if user is admin
$is_admin = isAdmin($username);

// Sanitize and validate type parameter
$allowed_types = ['all', 'image', 'video', 'audio', 'text'];
$type = isset($_GET['type']) && in_array($_GET['type'], $allowed_types) ? $_GET['type'] : 'all';
$historyTitle = "";
$queryFilter = "";

switch ($type) {
    case 'image': $historyTitle = "Image History"; $queryFilter = " AND file_type = 'image'"; break;
    case 'video': $historyTitle = "Video History"; $queryFilter = " AND file_type = 'video'"; break;
    case 'audio': $historyTitle = "Audio History"; $queryFilter = " AND file_type = 'audio'"; break;
    case 'text': $historyTitle = "Text History"; $queryFilter = " AND file_type = 'text'"; break;
    default: $historyTitle = "Upload History"; break;
}

// --- LOGIC UPDATE FOR ADMINS ---
if ($is_admin) {
    // Admin sees ALL files
    $query = "SELECT id, username, filename, file_type, upload_time, status FROM uploads WHERE 1=1 " . $queryFilter . " ORDER BY upload_time DESC";
    $stmt = $conn->prepare($query);
} else {
    // Regular users see only THEIR files
    $query = "SELECT id, username, filename, file_type, upload_time, status FROM uploads WHERE username = ? " . $queryFilter . " ORDER BY upload_time DESC";
    $stmt = $conn->prepare($query);
    $stmt->bind_param("s", $username);
}

$stmt->execute();
$result = $stmt->get_result();

$uploadedFiles = [];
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
    <title><?php echo htmlspecialchars($historyTitle); ?> - AY.ai</title>
    
    <link rel="stylesheet" href="history.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />

    <?php if ($is_admin): ?>
    <link rel="stylesheet" href="admin_dashboard.css">
    <?php endif; ?>
    <link rel="stylesheet" href="footer.css">
</head>
<body>

    <?php if ($is_admin): ?>
    <div class="admin-wrapper">
        <?php include 'admin_sidebar.php'; ?>
        <main class="main-content">
    <?php endif; ?>
    <div class="container <?php echo $is_admin ? 'admin-container' : ''; ?>">
        
        <header class="page-header">
            <div class="header-content">
                <h2 class="card-title"><?php echo htmlspecialchars($historyTitle); ?></h2>
                <p><?php echo $is_admin ? "Viewing GLOBAL upload history." : "Review, manage, and delete your past uploads."; ?></p>
            </div>
            
            <a href="homepage.php" class="back-link">
                <span class="material-symbols-outlined">arrow_back</span>
                Back
            </a>
        </header>

        <div class="nav-tabs card">
            <a href="history.php?type=all" class="nav-tab <?php echo $type === 'all' ? 'active' : ''; ?>">
                <span class="material-symbols-outlined">folder</span> All Files
            </a>
            <a href="history.php?type=image" class="nav-tab <?php echo $type === 'image' ? 'active' : ''; ?>">
                <span class="material-symbols-outlined">image</span> Images
            </a>
            <a href="history.php?type=video" class="nav-tab <?php echo $type === 'video' ? 'active' : ''; ?>">
                <span class="material-symbols-outlined">videocam</span> Videos
            </a>
            <a href="history.php?type=audio" class="nav-tab <?php echo $type === 'audio' ? 'active' : ''; ?>">
                <span class="material-symbols-outlined">graphic_eq</span> Audio
            </a>
            <a href="history.php?type=text" class="nav-tab <?php echo $type === 'text' ? 'active' : ''; ?>">
                <span class="material-symbols-outlined">article</span> Text
            </a>
        </div>

        <div class="accordion-container card">
            <?php if (empty($uploadedFiles)): ?>
                <div class="empty-state">
                    <span class="material-symbols-outlined empty-icon">folder_off</span>
                    <h3>No files found</h3>
                </div>
            <?php else: ?>
                <?php foreach ($uploadedFiles as $file): ?>
                    <div class="accordion-item">
                        <button class="accordion-header">
                            <span class="file-icon material-symbols-outlined">
                                <?php 
                                    switch($file['file_type']) {
                                        case 'image': echo 'image'; break;
                                        case 'video': echo 'videocam'; break;
                                        case 'audio': echo 'graphic_eq'; break;
                                        default: echo 'article';
                                    }
                                ?>
                            </span>
                            <div class="file-info-main">
                                <span class="file-name"><?php echo htmlspecialchars($file['filename']); ?></span>
                                <?php if($is_admin): ?>
                                    <span class="file-user" style="font-size:0.8em; color:#666;">(<?php echo htmlspecialchars($file['username']); ?>)</span>
                                <?php endif; ?>
                            </div>
                            <span class="file-status status-<?php echo htmlspecialchars(preg_replace('/[^a-z0-9_\-]/', '', strtolower($file['status']))); ?>">
                                <?php echo htmlspecialchars($file['status']); ?>
                            </span>
                            <span class="file-time"><?php echo date("M d, Y", strtotime($file['upload_time'])); ?></span>
                            <span class="material-symbols-outlined chevron-icon">expand_more</span>
                        </button>
                        
                        <div class="accordion-content">
                            <div class="content-details">
                                <div class="detail-row"><strong>File:</strong> <span><?php echo htmlspecialchars($file['filename']); ?></span></div>
                                <div class="detail-row"><strong>Type:</strong> <span><?php echo strtoupper($file['file_type']); ?></span></div>
                                <div class="detail-row"><strong>Status:</strong> <span><?php echo htmlspecialchars($file['status']); ?></span></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($is_admin): ?>
        </main>
    </div>
    <?php endif; ?>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const accordionHeaders = document.querySelectorAll('.accordion-header');
            accordionHeaders.forEach(header => {
                header.addEventListener('click', function() {
                    const content = this.nextElementSibling;
                    this.classList.toggle('active');
                    if (content.style.maxHeight) { content.style.maxHeight = null; } 
                    else { content.style.maxHeight = content.scrollHeight + "px"; }
                });
            });
        });
    </script>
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