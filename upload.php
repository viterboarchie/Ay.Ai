<?php
session_start();
require_once "db.php";
require_once "config.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$type = $_GET["type"] ?? "file";
$username = $_SESSION["username"];
$is_admin = function_exists('isAdmin') ? isAdmin($username) : false;
$uploadDir = "uploads/" . $username . "/";

$error = '';
$success = '';
$detection_origin = null; // 'AI-generated', 'Human-generated', 'Likely AI-generated', etc.
$detection_label = null;
$detection_score = null;
// additional debug / UI fields
$detector_raw = null; // raw JSON produced by detector (if any)
$detected_text = null; // extracted plain text used for detection
$detected_word_count = 0;
$detected_char_count = 0;
$detected_read_time_min = 0;
$sentence_analysis = null; // sentence-by-sentence analysis

// Handle text submission
if ($_SERVER["REQUEST_METHOD"] == "POST" && $type === "text" && isset($_POST['text_content'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Security error. Please try again.";
    } else {
        $rawText = trim($_POST['text_content']);
        if ($rawText === '') {
            $error = "Please enter some text.";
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

            // Call enhanced sentence detector
            $detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'sentence_detector.py';
            $pythonCmds = ["py", "py -3", "python", "python3"];
            $label = 'processing';
            $score = null;
            $modelVersion = defined('MODEL_VERSION') ? MODEL_VERSION : 'text_heuristic_v1';
            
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
                            $status = proc_get_status($process);
                            if (!$status['running']) break;
                            if ((microtime(true) - $start) > $timeout) {
                                proc_terminate($process, 9);
                                break;
                            }
                            usleep(100000);
                        }
                        foreach ($pipes as $p) fclose($p);
                        $code = proc_close($process);
                        if ($code === 0 && $stdout) {
                            // store raw stdout for debugging/UI
                            $detector_raw = trim($stdout);
                            $lines = array_filter(array_map('trim', explode("\n", $stdout)));
                            $last = end($lines);
                            $data = json_decode($last, true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($data) && isset($data['label'])) {
                                $label = $data['label'];
                                $score = isset($data['score']) ? $data['score'] : null;
                                if (isset($data['model_version'])) $modelVersion = $data['model_version'];
                                
                                // Store sentence analysis if available
                                if (isset($data['sentence_analysis'])) {
                                    $sentence_analysis = $data['sentence_analysis'];
                                }
                                break;
                            }
                        }
                    }
                }
            }

            // set detected text counts for pasted content
            $detected_text = $rawText;
            $detected_char_count = mb_strlen($detected_text);
            $detected_word_count = str_word_count(strip_tags($detected_text));
            $detected_read_time_min = max(1, round($detected_word_count / 200));

            // Compute verdict
            $apiResult = $score !== null ? ($label . ' (' . $score . ')') : $label;
            $verdictStatus = $apiResult;

            // Compute detection origin for UI (simple heuristic)
            $detection_label = $label;
            $detection_score = is_numeric($score) ? floatval($score) : null;
            if ($detection_score !== null) {
                if ($detection_score >= 0.70) {
                    $detection_origin = 'AI-generated';
                } elseif ($detection_score <= 0.45) {
                    $detection_origin = 'Human-generated';
                } else {
                    $detection_origin = 'Possibly AI-generated';
                }
            } else {
                // try keyword-based fallback
                $lab = strtolower($label);
                if (strpos($lab, 'ai') !== false || strpos($lab, 'generated') !== false) {
                    $detection_origin = 'Likely AI-generated';
                } else {
                    $detection_origin = 'Unknown';
                }
            }
            if (is_numeric($score)) {
                $high = defined('DETECT_SCORE_HIGH') ? floatval(DETECT_SCORE_HIGH) : 0.70;
                $review = defined('DETECT_SCORE_REVIEW') ? floatval(DETECT_SCORE_REVIEW) : 0.55;
                $scoreF = floatval($score);
                if ($scoreF >= $high) $verdictStatus = 'flagged';
                elseif ($scoreF >= $review) $verdictStatus = 'review';
                else $verdictStatus = 'clean';
            }

            // Update uploads table with detection results
            $stmt = $conn->prepare("UPDATE uploads SET status = ?, detection_label = ?, detection_score = ? WHERE username = ? AND filename = ?");
            if ($stmt) {
                $stmt->bind_param('ssdss', $verdictStatus, $label, $score, $username, $pastedFileName);
                $stmt->execute();
                $stmt->close();
            }

            // Log detection with the actual filename
            if (function_exists('add_detection') && $label !== 'processing') {
                $scoreVal = $score !== null ? floatval($score) : null;
                @add_detection($username, $pastedFileName, 'text', $label, $scoreVal, $modelVersion);
            }

            if (function_exists('add_notification')) {
                $message = 'AI check for ' . $pastedFileName . ': ' . $apiResult . ' => ' . $verdictStatus;
                add_notification($username, $message);
            }

            // Set display variables for the UI
            $detection_label = $label;
            $detection_score = $score;
            $detected_text = $rawText;
            $detected_word_count = str_word_count($rawText);
            $detected_char_count = mb_strlen($rawText);
            $detected_read_time_min = max(1, round($detected_word_count / 200));

            $success = "Text analyzed successfully. Result: " . htmlspecialchars($apiResult) . " (Verdict: " . htmlspecialchars($verdictStatus) . ")";
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_FILES["file"])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Security error. Please try again.";
    } else {
        if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $errorMessages = [
                UPLOAD_ERR_INI_SIZE => "File exceeds upload_max_filesize directive in php.ini",
                UPLOAD_ERR_FORM_SIZE => "File exceeds MAX_FILE_SIZE directive in HTML form",
                UPLOAD_ERR_PARTIAL => "File was only partially uploaded",
                UPLOAD_ERR_NO_FILE => "No file was uploaded",
                UPLOAD_ERR_NO_TMP_DIR => "Missing temporary folder",
                UPLOAD_ERR_CANT_WRITE => "Failed to write file to disk",
                UPLOAD_ERR_EXTENSION => "File upload stopped by extension"
            ];
            $error = $errorMessages[$_FILES['file']['error']] ?? "Unknown upload error";
        } else {
            if (!file_exists($uploadDir)) {
                if (!mkdir($uploadDir, 0755, true)) {
                    $error = "Error: Could not create upload directory.";
                }
            }

            if (empty($error)) {
                $originalFileName = basename($_FILES["file"]["name"]);
                $fileName = time() . '_' . preg_replace('/[^a-zA-Z0-9\.\-_]/', '_', $originalFileName);
                $targetFile = $uploadDir . $fileName;

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeType = finfo_file($finfo, $_FILES["file"]["tmp_name"]);
                finfo_close($finfo);

                $fileSize = $_FILES["file"]["size"];
                $fileExtension = strtolower(pathinfo($originalFileName, PATHINFO_EXTENSION));

                $validTypes = [
                    "image" => ["jpg", "jpeg", "png", "gif", "webp"],
                    "video" => ["mp4", "webm", "mov", "avi"],
                    "audio" => ["mp3", "wav", "ogg", "m4a"],
                    // allow documents for text type
                    "text" => ["txt", "pdf", "doc", "docx"]
                ];

                $isValidFile = false;
                if (isset($validTypes[$type]) && in_array($fileExtension, $validTypes[$type])) {
                    $isValidFile = true;
                }

                $mimeOk = true;
                if ($type === 'image' && strpos($mimeType, 'image/') !== 0) $mimeOk = false;
                if ($type === 'video' && strpos($mimeType, 'video/') !== 0) $mimeOk = false;
                if ($type === 'audio' && strpos($mimeType, 'audio/') !== 0) $mimeOk = false;
                // For document types, accept common document MIME types or fallback to extension check
                if ($type === 'text') {
                    $allowedDocMimes = ['text/plain', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
                    if (!in_array($mimeType, $allowedDocMimes) && !in_array($fileExtension, $validTypes['text'])) {
                        $mimeOk = false;
                    }
                }
                
                $sizeOk = isset($UPLOAD_MAX_SIZES[$type]) ? ($fileSize <= $UPLOAD_MAX_SIZES[$type]) : true;

                if ($isValidFile && $mimeOk && $sizeOk && move_uploaded_file($_FILES["file"]["tmp_name"], $targetFile)) {
                    
                    $stmt = $conn->prepare("INSERT INTO uploads (username, filename, file_type, upload_time, status) VALUES (?, ?, ?, NOW(), 'pending')");
                    
                    if ($stmt === false) {
                        $error = "Database error: " . $conn->error;
                    } else {
                        $stmt->bind_param("sss", $username, $fileName, $type);
                        
                        if (!$stmt->execute()) {
                            $error = "Error saving file record: " . $stmt->error;
                            $stmt->close();
                            unlink($targetFile);
                        } else {
                            $stmt->close();
                            
                            $success = "File uploaded successfully: " . htmlspecialchars($fileName);

                            // ML DETECTION INTEGRATION
                            $detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'detector.py';
                            $pythonCmds = ["py -3", "python", "python3"];
                            $label = 'processing';
                            $score = null;
                            $modelVersion = defined('MODEL_VERSION') ? MODEL_VERSION : 'heuristic_v2';
                            $apiResult = 'processing';

                            // For text uploads, try to extract plain text first for better detection
                            $detectorInput = $targetFile;
                            $extractedTmp = null;
                            if ($type === 'text') {
                                if (in_array($fileExtension, ['txt'])) {
                                    // already plain text
                                    $detectorInput = $targetFile;
                                } elseif ($fileExtension === 'docx' && class_exists('ZipArchive')) {
                                    // extract document.xml and strip tags
                                    $zip = new ZipArchive();
                                    if ($zip->open($targetFile) === true) {
                                        $idx = $zip->locateName('word/document.xml');
                                        if ($idx !== false) {
                                            $xml = $zip->getFromIndex($idx);
                                            // replace line breaks and strip tags
                                            $text = preg_replace('/<w:br\s*\/?'.'>/i', "\n", $xml);
                                            $text = preg_replace('/<[^>]+>/', '', $text);
                                            $tmpPath = tempnam(sys_get_temp_dir(), 'det_txt_');
                                            file_put_contents($tmpPath, $text);
                                            $detectorInput = $tmpPath;
                                            $extractedTmp = $tmpPath;
                                        }
                                        $zip->close();
                                    }
                                } elseif ($fileExtension === 'pdf') {
                                    // try pdftotext if available
                                    $pdftxtCmd = 'pdftotext ' . escapeshellarg($targetFile) . ' -';
                                    $out = null; $rcode = null;
                                    @exec($pdftxtCmd, $out, $rcode);
                                    if ($rcode === 0 && !empty($out)) {
                                        $text = implode("\n", $out);
                                        $tmpPath = tempnam(sys_get_temp_dir(), 'det_txt_');
                                        file_put_contents($tmpPath, $text);
                                        $detectorInput = $tmpPath;
                                        $extractedTmp = $tmpPath;
                                    }
                                } elseif ($fileExtension === 'doc') {
                                    // try antiword if available
                                    $antiCmd = 'antiword ' . escapeshellarg($targetFile);
                                    $out = null; $rcode = null;
                                    @exec($antiCmd, $out, $rcode);
                                    if ($rcode === 0 && !empty($out)) {
                                        $text = implode("\n", $out);
                                        $tmpPath = tempnam(sys_get_temp_dir(), 'det_txt_');
                                        file_put_contents($tmpPath, $text);
                                        $detectorInput = $tmpPath;
                                        $extractedTmp = $tmpPath;
                                    }
                                }
                            }

                            if (file_exists($detectorPath)) {
                                $escapedPath = escapeshellarg($detectorPath);
                                $escapedFile = escapeshellarg($detectorInput);
                                $escapedType = escapeshellarg($type);
                                foreach ($pythonCmds as $py) {
                                    $cmd = $py . " " . $escapedPath . " --path " . $escapedFile . " --type " . $escapedType;
                                    $descriptorspec = [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]];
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
                                            $status = proc_get_status($process);
                                            if (!$status['running']) break;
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
                                                $score = isset($data['score']) ? $data['score'] : null;
                                                if (isset($data['model_version'])) $modelVersion = $data['model_version'];
                                                break;
                                            }
                                        }
                                    }
                                }
                                if ($label !== 'processing') {
                                    $apiResult = $score !== null ? ($label . ' (' . $score . ')') : $label;
                                } else {
                                    $apiResult = 'processing';
                                }
                                // set detection origin for UI
                                $detection_label = $label;
                                $detection_score = is_numeric($score) ? floatval($score) : null;
                                if ($detection_score !== null) {
                                    if ($detection_score >= 0.70) {
                                        $detection_origin = 'AI-generated';
                                    } elseif ($detection_score <= 0.45) {
                                        $detection_origin = 'Human-generated';
                                    } else {
                                        $detection_origin = 'Possibly AI-generated';
                                    }
                                } else {
                                    $lab = strtolower($label);
                                    if (strpos($lab, 'ai') !== false || strpos($lab, 'generated') !== false) {
                                        $detection_origin = 'Likely AI-generated';
                                    } else {
                                        $detection_origin = 'Unknown';
                                    }
                                }
                            } else {
                                $apiResult = 'detector_missing';
                            }

                            // clean up extracted temp file if any
                            if ($extractedTmp && file_exists($extractedTmp)) {
                              // capture detected_text and counts from extracted tmp if available
                              if (empty($detected_text) && file_exists($extractedTmp)) {
                                 $detected_text = file_get_contents($extractedTmp);
                                 $detected_char_count = mb_strlen($detected_text);
                                 $detected_word_count = str_word_count(strip_tags($detected_text));
                                 $detected_read_time_min = max(1, round($detected_word_count / 200));
                              }
                              @unlink($extractedTmp);
                            }

                            $verdictStatus = $apiResult;
                            if (is_numeric($score)) {
                                $high = defined('DETECT_SCORE_HIGH') ? floatval(DETECT_SCORE_HIGH) : 0.70;
                                $review = defined('DETECT_SCORE_REVIEW') ? floatval(DETECT_SCORE_REVIEW) : 0.55;
                                $scoreF = floatval($score);
                                if ($scoreF >= $high) {
                                    $verdictStatus = 'flagged';
                                } elseif ($scoreF >= $review) {
                                    $verdictStatus = 'review';
                                } else {
                                    $verdictStatus = 'clean';
                                }
                            }

                            $stmt = $conn->prepare("UPDATE uploads SET status = ? WHERE username = ? AND filename = ?");
                            $stmt->bind_param("sss", $verdictStatus, $username, $fileName);
                            $stmt->execute();
                            $stmt->close();

                            if (function_exists('add_detection') && $label !== 'processing') {
                                $scoreVal = $score !== null ? floatval($score) : null;
                                @add_detection($username, $fileName, $type, $label, $scoreVal, $modelVersion);
                            }

                            if (function_exists('add_notification')) {
                                $message = 'AI check for ' . $fileName . ': ' . $apiResult . ' => ' . $verdictStatus;
                                add_notification($username, $message);
                            }
                        }
                    }
                } else {
                    $error = "Error: File type not supported, invalid MIME/size, or upload error.";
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
    <title>Upload <?php echo ucfirst($type); ?> - AY.ai</title>
	<link rel="stylesheet" href="upload.css">
    <link rel="stylesheet" href="footer.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
    <?php if ($is_admin): ?>
        <link rel="stylesheet" href="admin_dashboard.css">
        <style>
            .back-link { display: none !important; } /* Hide back link for admin */
            .container { max-width: 100% !important; margin: 0 !important; }
            .upload-grid { padding: 0; }
        </style>
    <?php endif; ?>
</head>
<body>
    <?php if ($is_admin): ?>
    <div class="admin-wrapper">
        <?php include 'admin_sidebar.php'; ?>
        <main class="main-content">
    <?php endif; ?>
    
    <div class="container">
        <header class="upload-header">
            <div class="header-content">
                <span class="file-type-badge"><?php echo strtoupper($type); ?></span>
                <h2>Upload <?php echo htmlspecialchars(ucfirst($type)); ?></h2>
                <p>Upload your media file or paste text to check for AI generation.</p>
            </div>
            <a href="homepage.php" class="back-link">
                <span class="material-symbols-outlined">arrow_back</span>
                Back to Dashboard
            </a>
        </header>

        <main class="upload-grid">

            <div class="upload-panel card">
                
                <?php if (!empty($error) && empty($success)): ?>
                    <div class="error"><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>
                
                <?php if (!empty($success)): ?>
                    <div class="success"><?php echo $success; ?></div>
                <?php endif; ?>

                <form action="upload.php?type=<?php echo htmlspecialchars($type); ?>" method="POST" enctype="multipart/form-data" id="uploadForm">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    
                    <?php if ($type === 'text'): ?>
                    <div class="form-group">
                        <div class="text-input-area">
                            <div class="upload-icon">
                                <span class="material-symbols-outlined">article</span>
                            </div>

                            <div class="text-mode-toggle" role="tablist" aria-label="Text upload mode">
                                <button type="button" class="mode-btn mode-active" data-mode="paste">Paste Text</button>
                                <button type="button" class="mode-btn" data-mode="file">Upload File</button>
                            </div>

                            <div class="paste-panel">
                                <h3>Paste your text here</h3>
                                <div class="sample-texts">
                                    <small>Quick test samples:</small>
                                    <div class="sample-buttons">
                                        <button type="button" class="sample-btn" data-sample="ai" title="Ctrl+1">AI Sample</button>
                                        <button type="button" class="sample-btn" data-sample="human" title="Ctrl+2">Human Sample</button>
                                        <button type="button" class="sample-btn" data-sample="clear" title="Ctrl+3">Clear</button>
                                    </div>
                                </div>
                                <div class="keyboard-hints">
                                    <small>💡 <strong>Tip:</strong> Use Ctrl+Enter to analyze, Ctrl+1/2/3 for samples</small>
                                </div>
                                <textarea name="text_content" id="textInput" class="text-input" rows="10" placeholder="Paste your text here to check if it's AI-generated..."></textarea>
                                
                                <div class="text-stats" id="textStats">
                                    <div class="stat-item">
                                        <span>Words</span>
                                        <strong id="wordCount">0</strong>
                                    </div>
                                    <div class="stat-item">
                                        <span>Characters</span>
                                        <strong id="charCount">0</strong>
                                    </div>
                                    <div class="stat-item">
                                        <span>Reading time</span>
                                        <strong id="readTime">0 min</strong>
                                    </div>
                                </div>
                                
                                <div class="text-quality" id="textQuality" style="display: none;">
                                    <div class="quality-item" id="lengthIndicator">
                                        <span class="quality-icon material-symbols-outlined">straighten</span>
                                        <span class="quality-text">Minimum 50 characters recommended for accurate detection</span>
                                    </div>
                                </div>
                            </div>

                            <div class="file-panel" style="display:none;">
                                <h3>Upload a document</h3>
                                <p class="muted">Supported: .txt, .pdf, .doc, .docx</p>
                                <button type="button" class="browse-btn" onclick="document.getElementById('fileInput').click()">
                                    Select File
                                </button>
                                <input type="file" name="file" id="fileInput" class="file-input" accept=".txt,.pdf,.doc,.docx">
                            </div>
                        </div>
                        <div id="fileInfo" class="file-info"></div>
                    </div>

                    <?php else: ?>
                    <div class="form-group">
                        <div class="file-upload-area" id="dropArea">
                            <div class="upload-icon">
                                <span class="material-symbols-outlined">
                                <?php 
                                    switch($type) {
                                        case 'image': echo 'image'; break;
                                        case 'video': echo 'videocam'; break;
                                        case 'audio': echo 'graphic_eq'; break;
                                        default: echo 'upload_file';
                                    }
                                ?>
                                </span>
                            </div>
                            <h3>Drop your <?php echo $type; ?> file here</h3>
                            <p class="muted-text">or</p>
                            <button type="button" class="browse-btn" onclick="document.getElementById('fileInput').click()">
                                Browse Files
                            </button>
                            <input type="file" name="file" id="fileInput" class="file-input" required 
                                   accept="<?php 
                                       $validTypes = [
                                           "image" => ".jpg,.jpeg,.png,.gif,.webp",
                                           "video" => ".mp4,.webm,.mov,.avi",
                                           "audio" => ".mp3,.wav,.ogg,.m4a"
                                       ];
                                       echo ($validTypes[$type] ?? '');
                                   ?>">
                            <div id="fileInfo" class="file-info"></div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="file-requirements">
                        <strong>Requirements:</strong><br>
                        <?php 
                            $requirements = [
                                "image" => "JPG, JPEG, PNG, GIF, WEBP files • Max 15MB",
                                "video" => "MP4, WebM, MOV, AVI files • Max 500MB", 
                                "audio" => "MP3, WAV, OGG, M4A files • Max 80MB",
                                "text" => "Paste text or upload .txt, .pdf, .doc, .docx for AI verification"
                            ];
                            echo $requirements[$type] ?? 'Please select a valid file type';
                        ?>
                    </div>

                    <button type="submit" class="upload-btn" id="submitBtn" disabled>
                        <span class="material-symbols-outlined">
                            <?php echo $type === 'text' ? 'manage_search' : 'upload'; ?>
                        </span>
                        <?php echo $type === 'text' ? 'Detect Text' : 'Upload & Analyze'; ?>
                    </button>
                </form>
            </div><?php if ($detection_origin !== null): ?>
            <div class="results-panel card">
                <h2 class="card-title">Analysis Results</h2>
                
                <?php
                    $cls = 'detection-possible';
                    if ($detection_origin === 'AI-generated' || strpos($detection_origin, 'AI') !== false) $cls = 'detection-ai';
                    if ($detection_origin === 'Human-generated') $cls = 'detection-human';
                ?>
                <div class="detection-banner <?php echo $cls; ?>">
                    <?php echo htmlspecialchars($detection_origin); ?>
                    <?php if ($detection_label !== null || $detection_score !== null) : ?>
                        &nbsp;•&nbsp; <span style="font-weight:600;opacity:0.95;"><?php echo htmlspecialchars($detection_label ?? ''); ?></span>
                        <?php if ($detection_score !== null) echo ' (' . htmlspecialchars(number_format($detection_score, 2)) . ')'; ?>
                    <?php endif; ?>
                </div>

                <div class="detection-details">
                    <div class="detail-row">
                        <span>Label:</span>
                        <strong><?php echo htmlspecialchars($detection_label ?? ''); ?></strong>
                    </div>
                    <div class="detail-row">
                        <span>Confidence:</span>
                        <?php 
                        $score = $detection_score !== null ? floatval($detection_score) : 0;
                        $percentage = round($score * 100);
                        $confidence_class = $score >= 0.7 ? 'high' : ($score >= 0.55 ? 'medium' : 'low');
                        ?>
                        <div class="detection-confidence">
                            <span class="confidence-text"><?php echo $percentage; ?>%</span>
                            <div class="confidence-bar">
                                <div class="confidence-fill <?php echo $confidence_class; ?>" style="width: <?php echo $percentage; ?>%;"></div>
                            </div>
                        </div>
                    </div>
                    <?php if($type === 'text'): ?>
                    <div class="detail-row">
                        <span>Analysis:</span>
                        <div>
                            <?php echo intval($detected_word_count); ?> words • 
                            <?php echo intval($detected_char_count); ?> characters • 
                            <?php echo max(1, round($detected_word_count / 200)); ?> min read
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($type === 'text' && !empty($detected_text) && $detection_score !== null && $detection_score >= 0.55): ?>
                    <div class="ai-insights">
                        <h4><span class="material-symbols-outlined">psychology</span> Detection Insights</h4>
                        <div class="insight-grid">
                            <?php if ($detection_score >= 0.7): ?>
                                <div class="insight-item high">
                                    <span class="insight-icon material-symbols-outlined">warning</span>
                                    <span>High AI probability detected</span>
                                </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($detected_text) && (strpos($detected_text, 'as an ai') !== false || strpos($detected_text, 'i cannot') !== false)): ?>
                                <div class="insight-item medium">
                                    <span class="insight-icon material-symbols-outlined">smart_toy</span>
                                    <span>Contains AI-specific phrases</span>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($detected_word_count > 0 && ($detected_char_count / $detected_word_count) > 6): ?>
                                <div class="insight-item low">
                                    <span class="insight-icon material-symbols-outlined">text_format</span>
                                    <span>Formal vocabulary pattern detected</span>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($detected_word_count > 100): ?>
                                <div class="insight-item low">
                                    <span class="insight-icon material-symbols-outlined">article</span>
                                    <span>Substantial text length analyzed</span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($sentence_analysis && isset($sentence_analysis['sentence_analysis'])): ?>
                    <div class="sentence-analysis-section">
                        <h4><span class="material-symbols-outlined">segment</span> Sentence-by-Sentence Analysis</h4>
                        <p class="analysis-description">Each sentence is color-coded based on AI detection confidence:</p>
                        
                        <div class="confidence-legend">
                            <span class="legend-item high-ai">High AI probability</span>
                            <span class="legend-item medium-ai">Medium AI probability</span>
                            <span class="legend-item low-ai">Low AI probability</span>
                        </div>
                        
                        <div class="sentence-breakdown">
                            <?php foreach ($sentence_analysis['sentence_analysis'] as $sentence): ?>
                                <?php 
                                $ai_prob = $sentence['ai_probability'];
                                $css_class = $ai_prob > 0.7 ? 'high-ai' : ($ai_prob > 0.4 ? 'medium-ai' : 'low-ai');
                                ?>
                                <div class="sentence-item <?php echo $css_class; ?>" 
                                     data-probability="<?php echo round($ai_prob * 100, 1); ?>%"
                                     title="AI Probability: <?php echo round($ai_prob * 100, 1); ?>% | Words: <?php echo $sentence['word_count']; ?><?php if (!empty($sentence['indicators'])): ?> | Indicators: <?php echo implode(', ', $sentence['indicators']); ?><?php endif; ?>">
                                    
                                    <span class="sentence-text"><?php echo htmlspecialchars($sentence['sentence_text']); ?></span>
                                    <span class="sentence-score"><?php echo round($ai_prob * 100); ?>%</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        
                        <?php if (isset($sentence_analysis['document_metrics'])): ?>
                        <div class="document-summary">
                            <strong>Document Summary:</strong>
                            <?php echo $sentence_analysis['document_metrics']['high_ai_sentences']; ?> high-AI sentences, 
                            <?php echo $sentence_analysis['document_metrics']['low_ai_sentences']; ?> human-like sentences out of 
                            <?php echo $sentence_analysis['document_metrics']['total_sentences']; ?> total
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div class="detail-actions">
                        <?php if($type === 'text'): ?>
                        <button type="button" class="small-btn" id="copyTextBtn">
                            <span class="material-symbols-outlined">content_copy</span> Copy Text
                        </button>
                        <a class="small-btn" id="downloadTextBtn" href="#" download="detected_text.txt">
                            <span class="material-symbols-outlined">download</span> Download
                        </a>
                        <?php endif; ?>
                        <button type="button" class="small-btn" id="toggleRawBtn">
                            <span class="material-symbols-outlined">code</span> View Raw JSON
                        </button>
                    </div>
                    <pre id="rawJson" style="display:none;"><?php echo htmlspecialchars($detector_raw ?? ''); ?></pre>
                </div>
            </div><?php endif; ?>

        </main></div><div id="overlaySpinner" class="detection-overlay" style="display:none;">
        <div class="detection-modal">
            <div class="detection-animation">
                <div class="ai-scanner">
                    <div class="scanner-line"></div>
                    <div class="scanner-dots">
                        <span></span><span></span><span></span>
                    </div>
                </div>
            </div>
            
            <div class="detection-status">
                <h3 id="detectionTitle">🔍 Analyzing File</h3>
                <p id="detectionMessage">Running AI detection algorithms...</p>
                <div class="detection-progress">
                    <div class="progress-bar">
                        <div class="progress-fill" id="progressFill"></div>
                    </div>
                    <span class="progress-text" id="progressText">0%</span>
                </div>
            </div>
            
            <div class="detection-tips">
                <small>💡 Our AI detector analyzes patterns, metadata, and file structure.</small>
            </div>
        </div>
    </div>
        
    <script>
        const submitBtn = document.getElementById('submitBtn');
        const type = '<?php echo $type; ?>';
        const detectedText = <?php echo json_encode($detected_text ?? ''); ?>;
        const detectorRaw = <?php echo json_encode($detector_raw ?? ''); ?>;

        if (type === 'text') {
            const textInput = document.getElementById('textInput');
            const fileInput = document.getElementById('fileInput');
            const modeButtons = document.querySelectorAll('.mode-btn');
            const pastePanel = document.querySelector('.paste-panel');
            const filePanel = document.querySelector('.file-panel');

            function updateTextStats() {
                const text = textInput.value || '';
                const words = text.trim() ? text.trim().split(/\s+/).length : 0;
                const chars = text.length;
                const readTime = Math.max(1, Math.round(words / 200)); // Average reading speed
                
                document.getElementById('wordCount').textContent = words.toLocaleString();
                document.getElementById('charCount').textContent = chars.toLocaleString();
                document.getElementById('readTime').textContent = readTime + ' min';
                
                // Update text quality indicators
                const qualityDiv = document.getElementById('textQuality');
                const lengthIndicator = document.getElementById('lengthIndicator');
                
                if (chars === 0) {
                    qualityDiv.style.display = 'none';
                } else if (chars < 50) {
                    qualityDiv.style.display = 'block';
                    qualityDiv.className = 'text-quality warning';
                    lengthIndicator.innerHTML = '<span class="quality-icon material-symbols-outlined">warning</span><span class="quality-text">Text too short for reliable detection. Add more content for better results.</span>';
                } else if (chars < 200) {
                    qualityDiv.style.display = 'block';
                    qualityDiv.className = 'text-quality';
                    lengthIndicator.innerHTML = '<span class="quality-icon material-symbols-outlined">straighten</span><span class="quality-text">Good length for detection. More text can improve accuracy.</span>';
                } else {
                    qualityDiv.style.display = 'block';
                    qualityDiv.className = 'text-quality success';
                    lengthIndicator.innerHTML = '<span class="quality-icon material-symbols-outlined">check_circle</span><span class="quality-text">Optimal text length for accurate AI detection analysis.</span>';
                }
            }

            function updateSubmitState() {
                const activeMode = document.querySelector('.mode-btn.mode-active').dataset.mode;
                if (activeMode === 'paste') {
                    submitBtn.disabled = !textInput.value.trim();
                    updateTextStats(); // Update stats when checking submit state
                } else {
                    submitBtn.disabled = !fileInput.files.length;
                }
                // show selected file info for file-panel when present
                const fileInfo = document.getElementById('fileInfo');
                if (fileInput && fileInput.files.length) {
                    const f = fileInput.files[0];
                    const sizeMB = (f.size / (1024*1024)).toFixed(2);
                    fileInfo.innerHTML = `Selected: <strong>${f.name}</strong> (${sizeMB} MB)`;
                } else if (activeMode === 'paste') {
                    fileInfo.innerHTML = '';
                }
            }

            modeButtons.forEach(btn => {
                btn.addEventListener('click', function() {
                    modeButtons.forEach(b => b.classList.remove('mode-active'));
                    this.classList.add('mode-active');
                    const m = this.dataset.mode;
                    if (m === 'paste') {
                        pastePanel.style.display = '';
                        filePanel.style.display = 'none';
                    } else {
                        pastePanel.style.display = 'none';
                        filePanel.style.display = '';
                    }
                    updateSubmitState();
                });
            });

            // Sample text functionality
            const sampleTexts = {
                ai: "As an AI language model, I cannot provide personal opinions. However, it's important to note that this is a comprehensive analysis of the given topic. Furthermore, I'm not able to access real-time information. In conclusion, this demonstrates typical AI-generated text patterns that our system should detect effectively.",
                human: "I woke up this morning feeling pretty good about the day ahead. My coffee tasted better than usual, and I actually remembered to water my plants for once. Sometimes it's the little things that make a difference, you know?"
            };
            
            document.querySelectorAll('.sample-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    const sampleType = this.dataset.sample;
                    if (sampleType === 'clear') {
                        textInput.value = '';
                    } else if (sampleTexts[sampleType]) {
                        textInput.value = sampleTexts[sampleType];
                    }
                    updateSubmitState();
                    updateTextStats();
                });
            });

            textInput.addEventListener('input', function() {
                updateSubmitState();
                updateTextStats();
            });
            if (fileInput) fileInput.addEventListener('change', updateSubmitState);
            updateSubmitState();
            updateTextStats(); // Initialize stats on load
            
            // Keyboard shortcuts
            document.addEventListener('keydown', function(e) {
                // Ctrl+Enter or Cmd+Enter to submit
                if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                    e.preventDefault();
                    if (!submitBtn.disabled) {
                        document.getElementById('uploadForm').dispatchEvent(new Event('submit'));
                    }
                }
                
                // Ctrl+1 for AI sample, Ctrl+2 for human sample, Ctrl+3 to clear
                if (e.ctrlKey || e.metaKey) {
                    switch(e.key) {
                        case '1':
                            e.preventDefault();
                            textInput.value = sampleTexts.ai;
                            updateSubmitState();
                            updateTextStats();
                            break;
                        case '2':
                            e.preventDefault();
                            textInput.value = sampleTexts.human;
                            updateSubmitState();
                            updateTextStats();
                            break;
                        case '3':
                            e.preventDefault();
                            textInput.value = '';
                            updateSubmitState();
                            updateTextStats();
                            break;
                    }
                }
            });
        } else {
            const dropArea = document.getElementById('dropArea');
            const fileInput = document.getElementById('fileInput');
            const fileInfo = document.getElementById('fileInfo');
            const maxSize = <?php echo $UPLOAD_MAX_SIZES[$type] ?? 15 * 1024 * 1024; ?>;

            ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
                dropArea.addEventListener(eventName, preventDefaults, false);
            });

            function preventDefaults(e) {
                e.preventDefault();
                e.stopPropagation();
            }

            ['dragenter', 'dragover'].forEach(eventName => {
                dropArea.addEventListener(eventName, highlight, false);
            });

            ['dragleave', 'drop'].forEach(eventName => {
                dropArea.addEventListener(eventName, unhighlight, false);
            });

            function highlight() {
                dropArea.classList.add('dragover');
            }

            function unhighlight() {
                dropArea.classList.remove('dragover');
            }

            dropArea.addEventListener('drop', handleDrop, false);

            function handleDrop(e) {
                const dt = e.dataTransfer;
                const files = dt.files;
                fileInput.files = files;
                handleFiles(files);
            }

            fileInput.addEventListener('change', function() {
                handleFiles(this.files);
            });

            function handleFiles(files) {
                if (files.length > 0) {
                    const file = files[0];
                    const fileSize = (file.size / (1024 * 1024)).toFixed(2);
                    
                    if (file.size > maxSize) {
                        fileInfo.innerHTML = `<span style="color: #d9534f;">File too large (${fileSize} MB). Maximum: ${(maxSize / (1024 * 1024)).toFixed(0)}MB</span>`;
                        submitBtn.disabled = true;
                    } else {
                        fileInfo.innerHTML = `Selected: <strong>${file.name}</strong> (${fileSize} MB)`;
                        submitBtn.disabled = false;
                    }
                }
            }
        }
    </script>
    <script>
        // Form Submission & Spinner Logic
        (function(){
            const form = document.getElementById('uploadForm');
            const overlay = document.getElementById('overlaySpinner');

            if (!form) return;

            form.addEventListener('submit', function(e){
                // Show spinner overlay
                overlay.style.display = 'flex';

                // Simulate progress for file uploads
                if (type !== 'text') {
                    document.getElementById('detectionTitle').textContent = '🔍 Analyzing File';
                    document.getElementById('detectionMessage').textContent = 'Running AI detection algorithms...';
                    const progressBar = document.getElementById('progressFill');
                    const progressText = document.getElementById('progressText');
                    let progress = 0;
                    const interval = setInterval(() => {
                        progress += Math.random() * 10;
                        if (progress >= 95) {
                            clearInterval(interval);
                        }
                        progressBar.style.width = progress + '%';
                        progressText.textContent = Math.round(progress) + '%';
                    }, 300);
                } else {
                     // For text, just show a simple "Analyzing"
                    document.getElementById('detectionTitle').textContent = '🔍 Analyzing Text';
                    document.getElementById('detectionMessage').textContent = 'Running AI detection algorithms...';
                    document.getElementById('progressFill').style.width = '50%';
                    document.getElementById('progressText').textContent = '50%';
                }
                
                // Let the form submit normally
                return;
            });
        })();
    </script>
    <script>
        // Copy / Download / Raw JSON handlers
        document.addEventListener('DOMContentLoaded', function() {
            const copyBtn = document.getElementById('copyTextBtn');
            const downloadBtn = document.getElementById('downloadTextBtn');
            const toggleRaw = document.getElementById('toggleRawBtn');
            const rawPre = document.getElementById('rawJson');

            if (copyBtn) copyBtn.addEventListener('click', function() {
                if (!detectedText) return alert('No detected text available to copy.');
                navigator.clipboard.writeText(detectedText).then(() => {
                    copyBtn.textContent = 'Copied!';
                    setTimeout(() => {
                        copyBtn.innerHTML = '<span class="material-symbols-outlined">content_copy</span> Copy Text';
                    }, 1500);
                }).catch(() => alert('Copy failed.'));
            });

            if (downloadBtn) {
                if (detectedText) {
                    const blob = new Blob([detectedText], {type: 'text/plain'});
                    const url = URL.createObjectURL(blob);
                    downloadBtn.href = url;
                } else {
                    downloadBtn.style.opacity = '0.4';
                    downloadBtn.addEventListener('click', function(e){ e.preventDefault(); alert('No detected text to download.'); });
                }
            }

            if (toggleRaw) toggleRaw.addEventListener('click', function() {
                if (!detectorRaw) return alert('No raw JSON available.');
                if (rawPre.style.display === 'none' || rawPre.style.display === '') {
                    rawPre.style.display = 'block';
                    toggleRaw.innerHTML = '<span class="material-symbols-outlined">code_off</span> Hide Raw JSON';
                } else {
                    rawPre.style.display = 'none';
                    toggleRaw.innerHTML = '<span class="material-symbols-outlined">code</span> View Raw JSON';
                }
            });
        });
    </script>

    <?php if ($is_admin): ?>
        </main>
    </div>
    <?php endif; ?>

    <!-- Footer -->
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