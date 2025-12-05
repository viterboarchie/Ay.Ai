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
            // Save a temporary file to reuse the same detector interface
            $tmpDir = sys_get_temp_dir();
            $tmpPath = tempnam($tmpDir, 'txtdet_');
            file_put_contents($tmpPath, $rawText);

            // Call enhanced sentence detector using virtual environment
            $detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'sentence_detector.py';
            $venvPython = __DIR__ . DIRECTORY_SEPARATOR . '.venv' . DIRECTORY_SEPARATOR . 'Scripts' . DIRECTORY_SEPARATOR . 'python.exe';
            $pythonCmds = [
                $venvPython, // Use virtual environment first
                "py", "py -3", "python", "python3" // Fallbacks
            ];
            $label = 'processing';
            $score = null;
            $modelVersion = defined('MODEL_VERSION') ? MODEL_VERSION : 'sentence_analyzer_v1.0';
            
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

            @unlink($tmpPath);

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
                // Fallback based on label when score is missing
                $lab = strtolower((string)$label);
                if (strpos($lab, 'ai_suspected') !== false) {
                    $detection_origin = 'Likely AI-generated';
                } elseif (strpos($lab, 'ai_not_suspected') !== false) {
                    $detection_origin = 'Likely human-written';
                } elseif (strpos($lab, 'generated') !== false) {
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

            // Log detection with a pseudo filename
            $pseudoFilename = 'pasted_' . date('Ymd_His') . '.txt';
            if (function_exists('add_detection') && $label !== 'processing') {
                $scoreVal = $score !== null ? floatval($score) : null;
                @add_detection($username, $pseudoFilename, 'text', $label, $scoreVal, $modelVersion);
            }

            if (function_exists('add_notification')) {
                $message = 'AI check for pasted text: ' . $apiResult . ' => ' . $verdictStatus;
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
    <title>Upload <?php echo ucfirst($type); ?> - Media Verification System</title>
	<link rel="stylesheet" href="upload.css">
</head>
<body>
    <div class="upload-container">
        <h2>Upload <?php echo ucfirst($type); ?></h2>
        <div class="file-type-badge"><?php echo strtoupper($type); ?> FILE</div>
        
        <?php if (!empty($error)): ?>
            <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        
        <?php 
            // Compute AI percent if score present
            $ai_percent = ($detection_score !== null && is_numeric($detection_score)) ? round(floatval($detection_score) * 100, 2) : null;
        ?>
        <?php if ($ai_percent !== null): ?>
            <?php 
                if ($ai_percent >= 80) { $ai_headline = 'Your Text is AI/GPT Generated'; $gauge_class = 'ai-very-high'; }
                elseif ($ai_percent >= 60) { $ai_headline = 'Your Text is Likely AI-Generated'; $gauge_class = 'ai-high'; }
                elseif ($ai_percent >= 40) { $ai_headline = 'AI-like Patterns Detected'; $gauge_class = 'ai-medium'; }
                else { $ai_headline = 'Likely Human-written'; $gauge_class = 'ai-low'; }
            ?>
            <div class="ai-result-card">
                <div class="ai-result-header"><?php echo htmlspecialchars($ai_headline); ?></div>
                <div class="ai-gauge-wrap">
                    <div class="ai-gauge <?php echo $gauge_class; ?>" style="--percent: <?php echo $ai_percent; ?>;" aria-label="AI Probability Gauge" role="img">
                        <div class="ai-gauge-center">
                            <div class="ai-percent"><?php echo $ai_percent; ?>%</div>
                            <div class="ai-percent-sub">AI Probability</div>
                        </div>
                    </div>
                </div>
                <?php if (!empty($detection_label)): ?>
                    <?php 
                        $display_label = $detection_label;
                        if ($detection_label === 'ai_suspected') $display_label = 'AI suspected';
                        if ($detection_label === 'ai_not_suspected') $display_label = 'No AI suspected';
                    ?>
                    <div class="ai-meta">Model verdict: <strong><?php echo htmlspecialchars($display_label); ?></strong><?php if(!empty($modelVersion)) { echo ' · Version: <span>' . htmlspecialchars($modelVersion) . '</span>'; } ?></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($ai_percent === null && $detection_origin !== null): ?>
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
        <?php endif; ?>

        <?php if (!empty($success)): ?>
            <div class="success"><?php echo $success; ?></div>
        <?php endif; ?>

        <?php if ($detection_origin !== null): ?>
            <div class="detection-details">
                <div class="detail-row">
                    <div>Label:</div>
                    <div><strong><?php echo htmlspecialchars($detection_label ?? ''); ?></strong></div>
                </div>
                <?php if ($ai_percent !== null): ?>
                <div class="detail-row">
                    <div>AI Probability:</div>
                    <div><strong><?php echo round($ai_percent); ?>%</strong></div>
                </div>
                <?php endif; ?>
                <div class="detail-row">
                    <div>Analysis:</div>
                    <div>
                        <?php echo intval($detected_word_count); ?> words • 
                        <?php echo intval($detected_char_count); ?> characters • 
                        <?php echo max(1, round($detected_word_count / 200)); ?> min read
                    </div>
                </div>

                <!-- AI Detection Insights -->
                <?php if ($detection_score !== null && $detection_score >= 0.55): ?>
                <div class="ai-insights">
                    <h4>🔍 Detection Insights</h4>
                    <div class="insight-grid">
                        <?php if ($detection_score >= 0.7): ?>
                            <div class="insight-item high">
                                <span class="insight-icon">⚠️</span>
                                <span>High AI probability detected</span>
                            </div>
                        <?php endif; ?>
                        
                        <?php if (strpos($detected_text, 'as an ai') !== false || strpos($detected_text, 'i cannot') !== false): ?>
                            <div class="insight-item medium">
                                <span class="insight-icon">🤖</span>
                                <span>Contains AI-specific phrases</span>
                            </div>
                        <?php endif; ?>
                        
                        <?php if ($detected_word_count > 0 && ($detected_char_count / $detected_word_count) > 6): ?>
                            <div class="insight-item low">
                                <span class="insight-icon">📊</span>
                                <span>Formal vocabulary pattern detected</span>
                            </div>
                        <?php endif; ?>
                        
                        <?php if ($detected_word_count > 100): ?>
                            <div class="insight-item low">
                                <span class="insight-icon">📝</span>
                                <span>Substantial text length analyzed</span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Sentence-by-Sentence Analysis -->
                <?php if ($sentence_analysis && isset($sentence_analysis['sentence_analysis'])): ?>
                <div class="sentence-analysis-section">
                    <h4>📝 Sentence-by-Sentence Analysis</h4>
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
                    <button type="button" class="small-btn" id="copyTextBtn">Copy Text</button>
                    <a class="small-btn" id="downloadTextBtn" href="#" download="detected_text.txt">Download Text</a>
                    <button type="button" class="small-btn" id="toggleRawBtn">View Raw JSON</button>
                </div>

                <pre id="rawJson" style="display:none;background:#f8f9fa;padding:12px;border-radius:8px;margin-top:12px;overflow:auto;"><?php echo htmlspecialchars($detector_raw ?? ''); ?></pre>
            </div>
        <?php endif; ?>

        <form action="upload.php?type=<?php echo htmlspecialchars($type); ?>" method="POST" enctype="multipart/form-data" id="uploadForm">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
            
            <?php if ($type === 'text'): ?>
            <div class="form-group">
                <div class="text-input-area">
                    <div class="upload-icon">📝</div>

                    <!-- Mode toggle: Paste vs Upload -->
                    <div class="text-mode-toggle" role="tablist" aria-label="Text upload mode">
                        <button type="button" class="mode-btn mode-active" data-mode="paste">Paste Text</button>
                        <button type="button" class="mode-btn" data-mode="file">Upload File</button>
                    </div>

                    <!-- Paste panel -->
                    <div class="paste-panel">
                        <h3>Paste your text here</h3>
                        <div class="keyboard-hints">
                            <small>💡 <strong>Tip:</strong> Use Ctrl+Enter to analyze</small>
                        </div>
                        <textarea name="text_content" id="textInput" class="text-input" rows="10" placeholder="Paste your text here to check if it's AI-generated..."></textarea>
                        
                        <!-- Text Statistics -->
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
                        
                        <!-- Text Quality Indicator -->
                        <div class="text-quality" id="textQuality" style="display: none;">
                            <div class="quality-item" id="lengthIndicator">
                                <span class="quality-icon">📏</span>
                                <span class="quality-text">Minimum 50 characters recommended for accurate detection</span>
                            </div>
                        </div>
                    </div>

                    <!-- File upload panel for documents (.txt, .pdf, .doc, .docx) -->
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
                        <?php 
                            switch($type) {
                                case 'image': echo '📸'; break;
                                case 'video': echo '🎥'; break;
                                case 'audio': echo '🔊'; break;
                                case 'text': echo '📝'; break;
                                default: echo '📁';
                            }
                        ?>
                    </div>
                    <h3>Drop your <?php echo $type; ?> file here</h3>
                    <p>or</p>
                    <button type="button" class="browse-btn" onclick="document.getElementById('fileInput').click()">
                        Browse Files
                    </button>
                    <input type="file" name="file" id="fileInput" class="file-input" required 
                           accept="<?php 
                               $validTypes = [
                                   "image" => ".jpg,.jpeg,.png,.gif,.webp",
                                   "video" => ".mp4,.webm,.mov,.avi",
                                   "audio" => ".mp3,.wav,.ogg,.m4a",
                                   "text" => ".txt"
                               ];
                               echo ($type === 'text') ? '' : ($validTypes[$type] ?? '');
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

                    <button type="submit" class="upload-btn" id="submitBtn" disabled><?php echo $type === 'text' ? 'Detect Text' : 'Upload File'; ?></button>
        </form>
                <div id="overlaySpinner" class="detection-overlay" style="display:none;">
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
                            <h3 id="detectionTitle">🔍 Analyzing Text</h3>
                            <p id="detectionMessage">Running AI detection algorithms...</p>
                            <div class="detection-progress">
                                <div class="progress-bar">
                                    <div class="progress-fill" id="progressFill"></div>
                                </div>
                                <span class="progress-text" id="progressText">0%</span>
                            </div>
                        </div>
                        
                        <div class="detection-tips">
                            <small>💡 Our AI detector analyzes patterns, vocabulary, and writing style</small>
                        </div>
                    </div>
                </div>
        
        <a href="homepage.php" class="back-link">← Back to Home</a>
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
                    lengthIndicator.innerHTML = '<span class="quality-icon">⚠️</span><span class="quality-text">Text too short for reliable detection. Add more content for better results.</span>';
                } else if (chars < 200) {
                    qualityDiv.style.display = 'block';
                    qualityDiv.className = 'text-quality';
                    lengthIndicator.innerHTML = '<span class="quality-icon">📏</span><span class="quality-text">Good length for detection. More text can improve accuracy.</span>';
                } else {
                    qualityDiv.style.display = 'block';
                    qualityDiv.className = 'text-quality success';
                    lengthIndicator.innerHTML = '<span class="quality-icon">✅</span><span class="quality-text">Optimal text length for accurate AI detection analysis.</span>';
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
        // Async submit + polling for text detection
        (function(){
            const form = document.getElementById('uploadForm');
            const overlay = document.getElementById('overlaySpinner');

            if (!form) return;

            form.addEventListener('submit', function(e){
                if (type !== 'text') return; // default behaviour for non-text
                
                // Use synchronous submission for now - disable async
                return;
                
                e.preventDefault();
                // build formdata: either text_content or file
                const fd = new FormData();
                fd.append('csrf_token', '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>');
                const activeMode = document.querySelector('.mode-btn.mode-active').dataset.mode;
                if (activeMode === 'paste') {
                    const txt = document.getElementById('textInput').value || '';
                    if (!txt.trim()) return alert('Please paste some text');
                    fd.append('text_content', txt);
                } else {
                    const fileInput = document.getElementById('fileInput');
                    if (!fileInput.files.length) return alert('Please select a file');
                    fd.append('file', fileInput.files[0]);
                }

                overlay.style.display = 'flex';
                
                // Start progress simulation
                let progress = 0;
                const progressBar = document.getElementById('progressFill');
                const progressText = document.getElementById('progressText');
                const detectionTitle = document.getElementById('detectionTitle');
                const detectionMessage = document.getElementById('detectionMessage');
                
                const updateProgress = (percent, title, message) => {
                    progress = percent;
                    progressBar.style.width = percent + '%';
                    progressText.textContent = Math.round(percent) + '%';
                    if (title) detectionTitle.textContent = title;
                    if (message) detectionMessage.textContent = message;
                };
                
                updateProgress(10, '🔍 Analyzing Text', 'Initializing AI detection...');

                fetch('detect_text_async.php', { method: 'POST', body: fd })
                .then(r => {
                    if (!r.ok) {
                        throw new Error('HTTP ' + r.status + ': ' + r.statusText);
                    }
                    return r.json();
                })
                .then(data => {
                    if (data.error) {
                        overlay.style.display = 'none';
                        alert('Error: ' + data.error);
                        return;
                    }
                    const filename = data.filename;
                    updateProgress(30, '🤖 Processing Text', 'Running pattern analysis...');
                    
                    // poll for status
                    let attempts = 0;
                    const maxAttempts = 60; // ~2 minutes
                    const interval = setInterval(() => {
                        attempts++;
                        
                        // Update progress based on attempts
                        const progressPercent = Math.min(90, 30 + (attempts * 10));
                        const messages = [
                            'Analyzing writing patterns...',
                            'Checking AI indicators...',
                            'Evaluating sentence structure...',
                            'Calculating confidence score...',
                            'Finalizing results...'
                        ];
                        const messageIndex = Math.min(Math.floor(attempts / 2), messages.length - 1);
                        updateProgress(progressPercent, '🧠 AI Analysis', messages[messageIndex]);
                        
                        fetch('get_detection_status.php?filename=' + encodeURIComponent(filename))
                        .then(r => {
                            if (!r.ok) {
                                throw new Error('HTTP ' + r.status);
                            }
                            return r.json();
                        })
                        .then(st => {
                            if (st.error) {
                                clearInterval(interval);
                                overlay.style.display = 'none';
                                alert('Status check error: ' + st.error);
                                return;
                            }
                            if (st.status && st.status !== 'processing') {
                                clearInterval(interval);
                                updateProgress(100, '✅ Analysis Complete', 'Results ready!');
                                
                                // Brief success animation before redirect
                                setTimeout(() => {
                                    overlay.style.display = 'none';
                                    window.location = window.location.pathname + '?type=text';
                                }, 1000);
                            } else if (attempts >= maxAttempts) {
                                clearInterval(interval);
                                updateProgress(0, '⚠️ Timeout', 'Detection took too long');
                                setTimeout(() => {
                                    overlay.style.display = 'none';
                                    alert('Detection timed out. Please try again.');
                                }, 2000);
                                alert('Detection timed out. Please check later.');
                            }
                        }).catch(err => {
                            clearInterval(interval);
                            overlay.style.display = 'none';
                            alert('Polling error: ' + err.message);
                        });
                    }, 1000);  // Poll every 1 second instead of 2
                }).catch(err => { 
                    overlay.style.display = 'none'; 
                    alert('Network error: ' + err.message); 
                });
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
                    setTimeout(() => copyBtn.textContent = 'Copy Text', 1500);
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
                    toggleRaw.textContent = 'Hide Raw JSON';
                } else {
                    rawPre.style.display = 'none';
                    toggleRaw.textContent = 'View Raw JSON';
                }
            });

            // Animate AI gauge if present
            const gauge = document.querySelector('.ai-gauge');
            if (gauge) {
                const target = parseFloat(getComputedStyle(gauge).getPropertyValue('--percent')) || 0;
                let current = 0;
                const step = Math.max(0.5, target / 60); // ~1s animation
                const timer = setInterval(() => {
                    current += step;
                    if (current >= target) { current = target; clearInterval(timer); }
                    gauge.style.setProperty('--percent', current);
                }, 16);
            }
        });
    </script>
</body>
</html>