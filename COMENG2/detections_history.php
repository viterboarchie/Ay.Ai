<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

$username = $_SESSION["username"];

$stmt = $conn->prepare("SELECT filename, file_type, label, score, model_version, created_at FROM detections WHERE username = ? ORDER BY created_at DESC");
if ($stmt === false) {
    die("Database error: " . $conn->error);
}
$stmt->bind_param("s", $username);
if (!$stmt->execute()) {
    $err = $stmt->error;
    $stmt->close();
    die("Database error: " . $err);
}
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
    <title>AI Detections History - Media Verification System</title>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🔍 AI Detection History</h1>
            <a href="homepage.php" class="back-home">← Back to Home</a>
        </div>

        <?php if (empty($rows)): ?>
            <div class="empty-state">
                <div class="empty-icon">🤖</div>
                <h3>No AI detections recorded</h3>
                <p>AI detection results will appear here after you upload and analyze files.</p>
                <a href="upload.php?type=image" class="back-home" style="margin-top: 20px; display: inline-block;">
                    Start Analyzing Files
                </a>
            </div>
        <?php else: ?>
            <div class="detections-grid">
                <?php foreach ($rows as $r): ?>
                    <?php
                    $score = $r['score'] !== null ? floatval($r['score']) : 0;
                    $confidenceClass = $score >= 0.7 ? 'confidence-high' : ($score >= 0.4 ? 'confidence-medium' : 'confidence-low');
                    $labelClass = 'label-' . strtolower($r['label']);
                    ?>
                    
                    <div class="detection-card">
                        <div class="detection-header">
                            <div class="file-icon">
                                <?php 
                                    switch($r['file_type']) {
                                        case 'image': echo '📸'; break;
                                        case 'video': echo '🎥'; break;
                                        case 'audio': echo '🔊'; break;
                                        default: echo '📁';
                                    }
                                ?>
                            </div>
                            <div class="detection-info">
                                <div class="file-name"><?php echo htmlspecialchars($r['filename']); ?></div>
                                <div class="detection-meta">
                                    <span class="file-type"><?php echo strtoupper($r['file_type']); ?></span>
                                    <span class="model-info">Model: <?php echo htmlspecialchars($r['model_version']); ?></span>
                                </div>
                            </div>
                        </div>

                        <div class="detection-result">
                            <div class="label <?php echo $labelClass; ?>">
                                <?php 
                                    $labelIcon = '';
                                    if (stripos($r['label'], 'real') !== false) $labelIcon = '✅';
                                    elseif (stripos($r['label'], 'fake') !== false) $labelIcon = '❌';
                                    else $labelIcon = '⚠️';
                                    echo $labelIcon . ' ' . htmlspecialchars($r['label']);
                                ?>
                            </div>
                            
                            <?php if ($r['score'] !== null): ?>
                                <div class="score">Confidence: <?php echo number_format($score * 100, 1); ?>%</div>
                                <div class="score-bar">
                                    <div class="score-fill <?php echo $confidenceClass; ?>" 
                                         style="width: <?php echo $score * 100; ?>%"></div>
                                </div>
                            <?php else: ?>
                                <div class="score">Confidence: Not available</div>
                            <?php endif; ?>
                        </div>

                        <div class="detection-date">
                            Analyzed: <?php echo htmlspecialchars($r['created_at']); ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const scoreBars = document.querySelectorAll('.score-fill');
            scoreBars.forEach(bar => {
                const width = bar.style.width;
                bar.style.width = '0';
                setTimeout(() => {
                    bar.style.width = width;
                }, 100);
            });

            const cards = document.querySelectorAll('.detection-card');
            cards.forEach((card, index) => {
                card.style.animationDelay = `${index * 0.1}s`;
                card.style.animation = 'slideUp 0.5s ease forwards';
            });
        });
    </script>
</body>
</html>