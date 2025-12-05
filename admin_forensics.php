<?php
session_start();
require_once "db.php";
require_once "config.php";

// Security check
if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

$username = $_SESSION["username"];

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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Validate and sanitize type parameter
$allowed_types = ['image', 'video', 'audio', 'text'];
$type = isset($_GET["type"]) && in_array($_GET["type"], $allowed_types) ? $_GET["type"] : "image";
$uploadDir = "uploads/" . $username . "/";

$error = '';
$success = '';
$detection_label = null;
$detection_score = null;
$detection_origin = null;
$detector_raw = null;
$detected_text = null;
$sentence_analysis = null;
$modelVersion = defined('MODEL_VERSION') ? MODEL_VERSION : 'heuristic_v2';

// Handle file upload
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Security error. Please try again.";
    } else {
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $originalFileName = basename($_FILES['file']['name']);
        $fileExtension = strtolower(pathinfo($originalFileName, PATHINFO_EXTENSION));
        
        // Validate file type
        $allowedExtensions = [
            'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'],
            'video' => ['mp4', 'webm', 'mov', 'avi', 'mkv'],
            'audio' => ['mp3', 'wav', 'ogg', 'webm', 'm4a']
        ];
        
        if (!isset($allowedExtensions[$type]) || !in_array($fileExtension, $allowedExtensions[$type])) {
            $error = "Invalid file type for " . $type . ". Please upload a valid file.";
        } else {
            $timestamp = time();
            $safeFileName = $timestamp . '_' . preg_replace('/[^a-zA-Z0-9\.\-_]/', '_', $originalFileName);
            $uploadPath = $uploadDir . $safeFileName;

            if (move_uploaded_file($_FILES['file']['tmp_name'], $uploadPath)) {
            // Insert into uploads table
            $stmt = $conn->prepare("INSERT INTO uploads (username, filename, file_type, upload_time, status) VALUES (?, ?, ?, NOW(), 'processing')");
            $stmt->bind_param('sss', $username, $safeFileName, $type);
            $stmt->execute();
            $stmt->close();

            // Run detection
            $detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'detector.py';
            $pythonCmds = [
                __DIR__ . DIRECTORY_SEPARATOR . '.venv' . DIRECTORY_SEPARATOR . 'Scripts' . DIRECTORY_SEPARATOR . 'python.exe',
                "py", "python", "python3"
            ];
            
                $label = 'processing';
                $score = null;
                
                if (file_exists($detectorPath)) {
                $escapedPath = escapeshellarg($detectorPath);
                $escapedFile = escapeshellarg($uploadPath);
                $escapedType = escapeshellarg($type);
                
                foreach ($pythonCmds as $py) {
                    $cmd = $py . " " . $escapedPath . " --path " . $escapedFile . " --type " . $escapedType;
                    $descriptorspec = [0 => ["pipe","r"], 1 => ["pipe","w"], 2 => ["pipe","w"]];
                    $process = proc_open($cmd, $descriptorspec, $pipes, null, null);
                    
                    if (is_resource($process)) {
                        $stdout = stream_get_contents($pipes[1]);
                        $stderr = stream_get_contents($pipes[2]);
                        fclose($pipes[1]);
                        fclose($pipes[2]);
                        $code = proc_close($process);
                        
                        if ($code === 0 && $stdout) {
                            $data = json_decode(trim($stdout), true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($data) && isset($data['label'])) {
                                $label = $data['label'];
                                $score = isset($data['score']) ? floatval($data['score']) : null;
                                if (isset($data['model_version'])) $modelVersion = $data['model_version'];
                                $detector_raw = $stdout;
                                break;
                            }
                        }
                    }
                }
                } else {
                    $error = "Detector script not found. Please check ML configuration.";
                }

                // Determine status based on score
                $status = 'clean';
                if ($score !== null) {
                    if (defined('DETECT_SCORE_HIGH') && $score >= DETECT_SCORE_HIGH) {
                        $status = 'flagged';
                    } elseif (defined('DETECT_SCORE_REVIEW') && $score >= DETECT_SCORE_REVIEW) {
                        $status = 'review';
                    }
                }

                    // Update upload status
                $stmt = $conn->prepare("UPDATE uploads SET status = ?, detection_label = ?, detection_score = ? WHERE username = ? AND filename = ?");
                if ($stmt) {
                    $stmt->bind_param('ssdss', $status, $label, $score, $username, $safeFileName);
                    $stmt->execute();
                    $stmt->close();
                }

                // Insert detection record
                $stmt = $conn->prepare("INSERT INTO detections (username, filename, file_type, label, score, model_version, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
                if ($stmt) {
                    $stmt->bind_param('ssssds', $username, $safeFileName, $type, $label, $score, $modelVersion);
                    $stmt->execute();
                    $stmt->close();
                }

                // Send notification to admin
                $notifMsg = "AI check for " . htmlspecialchars($safeFileName) . ": " . $label . " (" . round($score * 100, 2) . "%) => " . $status;
                $stmt = $conn->prepare("INSERT INTO notifications (username, message, is_read, created_at) VALUES (?, ?, 0, NOW())");
                if ($stmt) {
                    $stmt->bind_param('ss', $username, $notifMsg);
                    $stmt->execute();
                    $stmt->close();
                }

                $detection_label = $label;
                $detection_score = $score;
                $success = "File analyzed successfully!";
                
                // Set detection origin for display
                if (strpos($label, 'ai') !== false) {
                    $detection_origin = 'AI-generated';
                } else {
                    $detection_origin = 'Human-generated';
                }
            } else {
                $error = "Failed to upload file.";
            }
        }
    }
}

// Handle text submission
if ($_SERVER["REQUEST_METHOD"] == "POST" && $type === "text" && isset($_POST['text_content'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Security error. Please try again.";
    } else {
        $rawText = trim($_POST['text_content']);
        if ($rawText === '') {
            $error = "Please enter some text.";
        } elseif (strlen($rawText) > 50000) {
            $error = "Text is too long. Maximum 50,000 characters allowed.";
        } else {
            // Save pasted text as permanent file in uploads directory
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            
            $timestamp = time();
            $pastedFileName = $timestamp . '_pasted_' . $timestamp . '.txt';
            $pastedFilePath = $uploadDir . $pastedFileName;
            file_put_contents($pastedFilePath, $rawText);
            
            // Insert into uploads table
            $stmt = $conn->prepare("INSERT INTO uploads (username, filename, file_type, upload_time, status) VALUES (?, ?, 'text', NOW(), 'processing')");
            if ($stmt) {
                $stmt->bind_param('ss', $username, $pastedFileName);
                $stmt->execute();
                $stmt->close();
            }
            
            // Use the permanent file for detection
            $tmpPath = $pastedFilePath;

            $detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'sentence_detector.py';
            $pythonCmds = ["py", "py -3", "python", "python3"];
            $label = 'processing';
            $score = null;
            
            if (file_exists($detectorPath)) {
                $escapedPath = escapeshellarg($detectorPath);
                $escapedFile = escapeshellarg($tmpPath);
                $escapedType = escapeshellarg('text');
                
                foreach ($pythonCmds as $py) {
                    $cmd = $py . " " . $escapedPath . " --path " . $escapedFile . " --type " . $escapedType . " --detailed";
                    $descriptorspec = [0 => ["pipe","r"], 1 => ["pipe","w"], 2 => ["pipe","w"]];
                    $process = proc_open($cmd, $descriptorspec, $pipes, null, null);
                    
                    if (is_resource($process)) {
                        stream_set_blocking($pipes[1], true);
                        stream_set_blocking($pipes[2], true);
                        $start = microtime(true);
                        $stdout = '';
                        $stderr = '';
                        $timeout = 10;
                        
                        while (true) {
                            $stdout .= stream_get_contents($pipes[1]);
                            $stderr .= stream_get_contents($pipes[2]);
                            $status_check = proc_get_status($process);
                            if (!$status_check['running']) break;
                            if ((microtime(true) - $start) > $timeout) {
                                proc_terminate($process, 9);
                                break;
                            }
                            usleep(100000);
                        }
                        
                        foreach ($pipes as $p) fclose($p);
                        $code = proc_close($process);
                        
                        if ($code === 0 && $stdout) {
                            $detector_raw = trim($stdout);
                            $lines = array_filter(array_map('trim', explode("\n", $stdout)));
                            $last = end($lines);
                            $data = json_decode($last, true);
                            
                            if (json_last_error() === JSON_ERROR_NONE && is_array($data) && isset($data['label'])) {
                                $label = $data['label'];
                                $score = isset($data['score']) ? floatval($data['score']) : null;
                                if (isset($data['model_version'])) {
                                    $modelVersion = $data['model_version'];
                                } else {
                                    $modelVersion = 'sentence_analyzer_v1.0';
                                }
                                if (isset($data['sentence_analysis'])) {
                                    $sentence_analysis = $data['sentence_analysis'];
                                }
                                break;
                            }
                        }
                    }
                }
            } else {
                $error = "Text detector script not found. Please check ML configuration.";
            }

            if (!$error) {
                $detected_text = $rawText;
                $detection_label = $label;
                $detection_score = $score;
                $success = "Text analyzed successfully!";
                
                if (strpos($label, 'ai') !== false) {
                    $detection_origin = 'AI-generated';
                } else {
                    $detection_origin = 'Human-generated';
                }
                
                // Determine status based on score
                $status = 'clean';
                if ($score !== null) {
                    if (defined('DETECT_SCORE_HIGH') && $score >= DETECT_SCORE_HIGH) {
                        $status = 'flagged';
                    } elseif (defined('DETECT_SCORE_REVIEW') && $score >= DETECT_SCORE_REVIEW) {
                        $status = 'review';
                    }
                }
                
                // Update uploads table
                $stmt = $conn->prepare("UPDATE uploads SET status = ?, detection_label = ?, detection_score = ? WHERE username = ? AND filename = ?");
                if ($stmt) {
                    $stmt->bind_param('ssdss', $status, $label, $score, $username, $pastedFileName);
                    $stmt->execute();
                    $stmt->close();
                }
                
                // Insert detection record
                $stmt = $conn->prepare("INSERT INTO detections (username, filename, file_type, label, score, model_version, created_at) VALUES (?, ?, 'text', ?, ?, ?, NOW())");
                if ($stmt) {
                    $stmt->bind_param('sssds', $username, $pastedFileName, $label, $score, $modelVersion);
                    $stmt->execute();
                    $stmt->close();
                }
                
                // Send notification
                $notifMsg = "AI check for " . htmlspecialchars($pastedFileName) . ": " . $label . " (" . round($score * 100, 2) . "%) => " . $status;
                $stmt = $conn->prepare("INSERT INTO notifications (username, message, is_read, created_at) VALUES (?, ?, 0, NOW())");
                if ($stmt) {
                    $stmt->bind_param('ss', $username, $notifMsg);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Live Forensics - AY.ai Admin</title>
    <link rel="stylesheet" href="admin_dashboard.css">
    <link rel="stylesheet" href="upload.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
</head>
<body>

<div class="admin-wrapper">
    <?php include 'admin_sidebar.php'; ?>
    
    <main class="main-content">
        <header class="top-bar">
            <div class="page-title">
                <h2>Live Forensics Detection</h2>
                <p>Upload and analyze media content for AI detection.</p>
            </div>
        </header>

        <div class="dashboard-content">
            <!-- Media Type Selection -->
            <div class="panel" style="margin-bottom: 20px;">
                <div class="panel-header">
                    <h3>Select Media Type</h3>
                </div>
                <div style="padding: 20px;">
                    <div class="media-buttons" style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px;">
                        <a href="?type=image" class="media-btn <?php echo $type === 'image' ? 'active' : ''; ?>" style="text-decoration: none; padding: 20px; border-radius: 8px; text-align: center; background: <?php echo $type === 'image' ? '#667eea' : '#f8f9fa'; ?>; color: <?php echo $type === 'image' ? 'white' : '#1e293b'; ?>; border: 2px solid <?php echo $type === 'image' ? '#667eea' : '#e2e8f0'; ?>; transition: all 0.2s;">
                            <span class="material-symbols-outlined" style="font-size: 32px; display: block; margin-bottom: 8px;">image</span>
                            <span style="font-weight: 600;">Image</span>
                        </a>
                        <a href="?type=video" class="media-btn <?php echo $type === 'video' ? 'active' : ''; ?>" style="text-decoration: none; padding: 20px; border-radius: 8px; text-align: center; background: <?php echo $type === 'video' ? '#667eea' : '#f8f9fa'; ?>; color: <?php echo $type === 'video' ? 'white' : '#1e293b'; ?>; border: 2px solid <?php echo $type === 'video' ? '#667eea' : '#e2e8f0'; ?>; transition: all 0.2s;">
                            <span class="material-symbols-outlined" style="font-size: 32px; display: block; margin-bottom: 8px;">videocam</span>
                            <span style="font-weight: 600;">Video</span>
                        </a>
                        <a href="?type=audio" class="media-btn <?php echo $type === 'audio' ? 'active' : ''; ?>" style="text-decoration: none; padding: 20px; border-radius: 8px; text-align: center; background: <?php echo $type === 'audio' ? '#667eea' : '#f8f9fa'; ?>; color: <?php echo $type === 'audio' ? 'white' : '#1e293b'; ?>; border: 2px solid <?php echo $type === 'audio' ? '#667eea' : '#e2e8f0'; ?>; transition: all 0.2s;">
                            <span class="material-symbols-outlined" style="font-size: 32px; display: block; margin-bottom: 8px;">graphic_eq</span>
                            <span style="font-weight: 600;">Audio</span>
                        </a>
                        <a href="?type=text" class="media-btn <?php echo $type === 'text' ? 'active' : ''; ?>" style="text-decoration: none; padding: 20px; border-radius: 8px; text-align: center; background: <?php echo $type === 'text' ? '#667eea' : '#f8f9fa'; ?>; color: <?php echo $type === 'text' ? 'white' : '#1e293b'; ?>; border: 2px solid <?php echo $type === 'text' ? '#667eea' : '#e2e8f0'; ?>; transition: all 0.2s;">
                            <span class="material-symbols-outlined" style="font-size: 32px; display: block; margin-bottom: 8px;">article</span>
                            <span style="font-weight: 600;">Text</span>
                        </a>
                    </div>
                </div>
            </div>

            <?php if ($error): ?>
                <div style="background: #fee2e2; border-left: 4px solid #dc2626; padding: 15px; border-radius: 8px; margin-bottom: 20px; color: #991b1b;">
                    <strong>Error:</strong> <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div style="background: #dcfce7; border-left: 4px solid #16a34a; padding: 15px; border-radius: 8px; margin-bottom: 20px; color: #166534;">
                    <strong>Success:</strong> <?php echo htmlspecialchars($success); ?>
                </div>
            <?php endif; ?>

            <!-- Upload Form -->
            <?php if ($type !== 'text'): ?>
            <div class="panel">
                <div class="panel-header">
                    <h3>Upload <?php echo ucfirst($type); ?> File</h3>
                </div>
                <div style="padding: 30px;">
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        
                        <div style="border: 2px dashed #cbd5e1; border-radius: 12px; padding: 40px; text-align: center; background: #f8f9fa; margin-bottom: 20px;">
                            <span class="material-symbols-outlined" style="font-size: 64px; color: #94a3b8; margin-bottom: 15px; display: block;">cloud_upload</span>
                            <input type="file" name="file" id="fileInput" accept="<?php 
                                echo $type === 'image' ? 'image/*' : ($type === 'video' ? 'video/*' : 'audio/*'); 
                            ?>" required style="display: none;">
                            <label for="fileInput" style="background: #667eea; color: white; padding: 12px 24px; border-radius: 8px; cursor: pointer; display: inline-block; font-weight: 600;">
                                Choose File
                            </label>
                            <p style="margin-top: 10px; color: #64748b; font-size: 14px;">or drag and drop</p>
                            <p id="fileName" style="margin-top: 10px; color: #1e293b; font-weight: 600;"></p>
                        </div>
                        
                        <button type="submit" style="width: 100%; background: #667eea; color: white; padding: 15px; border: none; border-radius: 8px; font-size: 16px; font-weight: 600; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 10px;">
                            <span class="material-symbols-outlined">send</span>
                            Analyze <?php echo ucfirst($type); ?>
                        </button>
                    </form>
                </div>
            </div>
            <?php else: ?>
            <!-- Text Input Form -->
            <div class="panel">
                <div class="panel-header">
                    <h3>Enter Text for Analysis</h3>
                </div>
                <div style="padding: 30px;">
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        
                        <textarea name="text_content" rows="10" placeholder="Paste or type your text here for AI detection analysis..." required style="width: 100%; padding: 15px; border: 2px solid #e2e8f0; border-radius: 8px; font-size: 14px; font-family: inherit; resize: vertical;"><?php echo $detected_text ? htmlspecialchars($detected_text) : ''; ?></textarea>
                        
                        <button type="submit" style="width: 100%; margin-top: 15px; background: #667eea; color: white; padding: 15px; border: none; border-radius: 8px; font-size: 16px; font-weight: 600; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 10px;">
                            <span class="material-symbols-outlined">send</span>
                            Analyze Text
                        </button>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Detection Results -->
            <?php if ($detection_label !== null): ?>
            <div class="panel" style="margin-top: 20px;">
                <div class="panel-header">
                    <h3>Detection Results</h3>
                </div>
                <div style="padding: 30px;">
                    <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-bottom: 20px;">
                        <div style="background: <?php echo strpos($detection_label, 'ai') !== false ? '#fee2e2' : '#dcfce7'; ?>; padding: 20px; border-radius: 8px; text-align: center;">
                            <div style="font-size: 14px; color: #64748b; margin-bottom: 8px;">Classification</div>
                            <div style="font-size: 24px; font-weight: 700; color: <?php echo strpos($detection_label, 'ai') !== false ? '#dc2626' : '#16a34a'; ?>;">
                                <?php echo htmlspecialchars($detection_origin ?? 'Unknown'); ?>
                            </div>
                        </div>
                        
                        <div style="background: #f8f9fa; padding: 20px; border-radius: 8px; text-align: center;">
                            <div style="font-size: 14px; color: #64748b; margin-bottom: 8px;">Confidence Score</div>
                            <div style="font-size: 24px; font-weight: 700; color: #1e293b;">
                                <?php echo $detection_score !== null ? round($detection_score * 100, 2) . '%' : 'N/A'; ?>
                            </div>
                        </div>
                        
                        <div style="background: #f8f9fa; padding: 20px; border-radius: 8px; text-align: center;">
                            <div style="font-size: 14px; color: #64748b; margin-bottom: 8px;">Model</div>
                            <div style="font-size: 16px; font-weight: 600; color: #1e293b;">
                                <?php echo htmlspecialchars($modelVersion ?? 'heuristic_v2'); ?>
                            </div>
                        </div>
                    </div>

                    <?php if ($sentence_analysis): ?>
                    <div style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin-top: 20px;">
                        <h4 style="margin-bottom: 15px;">Sentence Analysis</h4>
                        <?php if (isset($sentence_analysis['sentence_analysis'])): ?>
                            <?php foreach ($sentence_analysis['sentence_analysis'] as $sent): ?>
                                <?php
                                $prob = $sent['ai_probability'] ?? 0;
                                $color = $prob > 0.6 ? '#dc2626' : ($prob > 0.4 ? '#f59e0b' : '#16a34a');
                                ?>
                                <div style="background: white; padding: 12px; border-left: 4px solid <?php echo $color; ?>; margin-bottom: 10px; border-radius: 4px;">
                                    <div style="font-size: 14px; color: #1e293b; margin-bottom: 5px;">
                                        <?php echo htmlspecialchars($sent['sentence'] ?? 'N/A'); ?>
                                    </div>
                                    <div style="font-size: 12px; color: #64748b;">
                                        AI Probability: <?php echo round($prob * 100, 1); ?>%
                                        <?php if (!empty($sent['indicators'])): ?>
                                            | Indicators: <?php echo htmlspecialchars(implode(', ', $sent['indicators'])); ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<script>
document.getElementById('fileInput')?.addEventListener('change', function(e) {
    const fileName = e.target.files[0]?.name || '';
    document.getElementById('fileName').textContent = fileName ? 'Selected: ' + fileName : '';
});
</script>

</body>
</html>
