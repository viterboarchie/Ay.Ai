<?php
// worker_detect.php
// Usage (CLI): php worker_detect.php <username> <filepath> <type> <filename>

// Enable error logging
error_log("Worker started: " . date('Y-m-d H:i:s') . " Args: " . implode(' ', $argv));

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Forbidden";
    error_log("Worker error: Not CLI mode");
    exit;
}

if ($argc < 5) {
    error_log("Worker error: Not enough arguments. Got: " . ($argc - 1));
    exit;
}

$username = $argv[1];
$filepath = $argv[2];
$type = $argv[3];
$filename = $argv[4];

require_once __DIR__ . '/db.php';

$detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'detector.py';
$pythonCmds = ["py -3", "python", "python3"];
$label = 'processing';
$score = null;

if (file_exists($detectorPath)) {
    $escapedPath = escapeshellarg($detectorPath);
    $escapedFile = escapeshellarg($filepath);
    $escapedType = escapeshellarg($type);
    foreach ($pythonCmds as $py) {
        $cmd = $py . " " . $escapedPath . " --path " . $escapedFile . " --type " . $escapedType;
        error_log("Worker executing: $cmd");
        exec($cmd . " 2>&1", $out, $rc);
        error_log("Worker result: RC=$rc, Output=" . implode('|', $out));
        if ($rc === 0 && !empty($out)) {
            $lines = array_filter(array_map('trim', $out));
            $last = end($lines);
            $data = json_decode($last, true);
            if (json_last_error() === JSON_ERROR_NONE && isset($data['label'])) {
                $label = $data['label'];
                $score = isset($data['score']) ? $data['score'] : null;
                error_log("Worker success: label=$label, score=$score");
                break;
            } else {
                error_log("Worker JSON error: " . json_last_error_msg() . " Data: $last");
            }
        }
    }
} else {
    $label = 'detector_missing';
    error_log("Worker error: Detector not found at $detectorPath");
}

// compute verdict/status
$apiResult = $score !== null ? ($label . ' (' . $score . ')') : $label;
$verdictStatus = $apiResult;
if (is_numeric($score)) {
    $high = defined('DETECT_SCORE_HIGH') ? floatval(DETECT_SCORE_HIGH) : 0.70;
    $review = defined('DETECT_SCORE_REVIEW') ? floatval(DETECT_SCORE_REVIEW) : 0.55;
    $scoreF = floatval($score);
    if ($scoreF >= $high) $verdictStatus = 'flagged';
    elseif ($scoreF >= $review) $verdictStatus = 'review';
    else $verdictStatus = 'clean';
}

// update database
$stmt = $conn->prepare("UPDATE uploads SET status = ?, detection_label = ?, detection_score = ? WHERE username = ? AND filename = ?");
if ($stmt) {
    $stmt->bind_param('ssiss', $verdictStatus, $label, $score, $username, $filename);
    $stmt->execute();
    $stmt->close();
}

// add notification
if (function_exists('add_notification')) {
    add_notification($username, 'AI check complete for ' . $filename . ': ' . $apiResult . ' => ' . $verdictStatus);
}

$conn->close();

?>
