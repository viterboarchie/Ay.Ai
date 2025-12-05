<?php
session_start();
require_once 'db.php';
require_once 'config.php';

if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit;
}

// Validate CSRF token
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    $error = "Security check failed";
} else {
    $username = $_SESSION['username'];
    $rawText = trim($_POST['text_content'] ?? '');
    
    if ($rawText === '') {
        $error = "Please enter some text.";
    } else {
        // Save text to temporary file
        $tmpDir = sys_get_temp_dir();
        $tmpPath = tempnam($tmpDir, 'txtdet_');
        file_put_contents($tmpPath, $rawText);

        // Call detector directly
        $detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'detector.py';
        
        // Try different Python commands
        $pythonCmds = [
            "C:\\xampp\\python\\python.exe", // XAMPP Python if exists
            "python",
            "python3",
            "py -3",
            "py"
        ];
        
        $label = 'processing';
        $score = null;
        $modelVersion = defined('MODEL_VERSION') ? MODEL_VERSION : 'text_heuristic_v1';
        
        if (file_exists($detectorPath)) {
            $escapedPath = escapeshellarg($detectorPath);
            $escapedFile = escapeshellarg($tmpPath);
            
            foreach ($pythonCmds as $py) {
                $cmd = "$py $escapedPath --path $escapedFile --type text";
                $output = [];
                $returnCode = 0;
                exec($cmd . " 2>&1", $output, $returnCode);
                
                if ($returnCode === 0 && !empty($output)) {
                    $lines = array_filter(array_map('trim', $output));
                    $last = end($lines);
                    $data = json_decode($last, true);
                    if (json_last_error() === JSON_ERROR_NONE && isset($data['label'])) {
                        $label = $data['label'];
                        $score = isset($data['score']) ? floatval($data['score']) : null;
                        break;
                    }
                }
            }
        } else {
            $label = 'detector_missing';
        }

        // Clean up temp file
        @unlink($tmpPath);

        // Determine verdict
        $verdictStatus = $label;
        if (is_numeric($score)) {
            $high = defined('DETECT_SCORE_HIGH') ? floatval(DETECT_SCORE_HIGH) : 0.70;
            $review = defined('DETECT_SCORE_REVIEW') ? floatval(DETECT_SCORE_REVIEW) : 0.55;
            $scoreF = floatval($score);
            if ($scoreF >= $high) $verdictStatus = 'flagged';
            elseif ($scoreF >= $review) $verdictStatus = 'review';
            else $verdictStatus = 'clean';
        }

        // Store detection results for display
        $_SESSION['detection_result'] = [
            'label' => $label,
            'score' => $score,
            'verdict' => $verdictStatus,
            'text' => $rawText,
            'word_count' => str_word_count($rawText),
            'char_count' => mb_strlen($rawText),
            'model_version' => $modelVersion
        ];

        $success = "Text analyzed successfully. Result: " . htmlspecialchars($label) . " (Verdict: " . htmlspecialchars($verdictStatus) . ")";
    }
}

// Redirect back to upload page
$redirectUrl = "upload.php?type=text";
if (!empty($error)) {
    $redirectUrl .= "&error=" . urlencode($error);
} elseif (!empty($success)) {
    $redirectUrl .= "&success=" . urlencode($success);
}

header("Location: $redirectUrl");
exit;
?>