<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

$username = $_SESSION["username"];
$is_admin = isAdmin($username);

$type = $_GET['type'] ?? 'all';
$historyTitle = "AI Detection History";
$queryFilter = "";

switch ($type) {
    case 'image': $queryFilter = " AND file_type = 'image'"; break;
    case 'video': $queryFilter = " AND file_type = 'video'"; break;
    case 'audio': $queryFilter = " AND file_type = 'audio'"; break;
    case 'text': $queryFilter = " AND file_type = 'text'"; break;
    default: $type = 'all'; break;
}

// --- LOGIC UPDATE FOR ADMINS ---
if ($is_admin) {
    $query = "SELECT username, filename, file_type, label, score, model_version, created_at FROM detections WHERE 1=1 " . $queryFilter . " ORDER BY created_at DESC";
    $stmt = $conn->prepare($query);
} else {
    $query = "SELECT username, filename, file_type, label, score, model_version, created_at FROM detections WHERE username = ? " . $queryFilter . " ORDER BY created_at DESC";
    $stmt = $conn->prepare($query);
    $stmt->bind_param("s", $username);
}

$stmt->execute();
$result = $stmt->get_result();

$rows = [];
while ($row = $result->fetch_assoc()) {
    $rows[] = $row;
}
$stmt->close();
$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI Detections - AY.ai</title>
    <link rel="stylesheet" href="detections_history.css">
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
                <p><?php echo $is_admin ? "Global Model Analysis Logs" : "Review your AI analysis results."; ?></p>
            </div>
            <a href="<?php echo $is_admin ? 'admin_dashboard.php' : 'homepage.php'; ?>" class="back-link">
                <span class="material-symbols-outlined">arrow_back</span>
                Back
            </a>
        </header>

        <div class="nav-tabs">
            <a href="detections_history.php?type=all" class="nav-tab <?php echo $type === 'all' ? 'active' : ''; ?>">All</a>
            <a href="detections_history.php?type=image" class="nav-tab <?php echo $type === 'image' ? 'active' : ''; ?>">Images</a>
            <a href="detections_history.php?type=video" class="nav-tab <?php echo $type === 'video' ? 'active' : ''; ?>">Videos</a>
            <a href="detections_history.php?type=audio" class="nav-tab <?php echo $type === 'audio' ? 'active' : ''; ?>">Audio</a>
            <a href="detections_history.php?type=text" class="nav-tab <?php echo $type === 'text' ? 'active' : ''; ?>">Text</a>
        </div>

        <div class="accordion-container">
            <?php if (empty($rows)): ?>
                <div class="empty-state card">
                    <span class="material-symbols-outlined empty-icon">manage_search</span>
                    <h3>No Detections Found</h3>
                </div>
            <?php else: ?>
                <?php foreach ($rows as $r): ?>
                    <?php
                        $score = $r['score'] !== null ? floatval($r['score']) : 0;
                        $percentage = round($score * 100);
                        $statusText = 'Unknown';
                        $statusClass = 'medium';
                        if ($score >= 0.70) { $statusText = 'AI Suspected'; $statusClass = 'high'; } 
                        elseif ($score < 0.45) { $statusText = 'Human Suspected'; $statusClass = 'low'; } 
                        else { $statusText = 'Review Suggested'; $statusClass = 'medium'; }
                    ?>
                    <div class="accordion-item card">
                        <button class="accordion-header">
                            <span class="file-icon material-symbols-outlined">
                                <?php 
                                    switch($r['file_type']) {
                                        case 'image': echo 'image'; break;
                                        case 'video': echo 'videocam'; break;
                                        case 'audio': echo 'graphic_eq'; break;
                                        case 'text': echo 'article'; break;
                                        default: echo 'description'; break;
                                    }
                                ?>
                            </span>
                            <div class="file-info-main">
                                <span class="file-name"><?php echo htmlspecialchars($r['filename']); ?></span>
                                <?php if($is_admin): ?>
                                    <span class="file-user">(<?php echo htmlspecialchars($r['username']); ?>)</span>
                                <?php endif; ?>
                            </div>
                            <span class="file-status <?php echo $statusClass; ?>"><?php echo $statusText; ?></span>
                            <span class="file-score <?php echo $statusClass; ?>"><?php echo $percentage; ?>%</span>
                            <span class="material-symbols-outlined chevron-icon">expand_more</span>
                        </button>
                        
                        <div class="accordion-content">
                            <div class="content-wrapper">
                                <div class="content-details">
                                    <div class="detail-row"><span>Format</span> <strong><?php echo strtoupper($r['file_type']); ?></strong></div>
                                    <div class="detail-row"><span>Timestamp</span> <strong><?php echo htmlspecialchars($r['created_at']); ?></strong></div>
                                    <div class="detail-row"><span>Model</span> <strong><?php echo htmlspecialchars($r['model_version']); ?></strong></div>
                                </div>
                                <div class="content-score">
                                    <div class="score-circle <?php echo $statusClass; ?>" style="--p:<?php echo $percentage; ?>">
                                        <div class="score-circle-text"><?php echo $percentage; ?>%</div>
                                    </div>
                                </div>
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
                    this.parentElement.classList.toggle('active');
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