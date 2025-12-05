<?php
header('Content-Type: application/json');
session_start();
require_once 'db.php';

if (!isset($_SESSION['username'])) {
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

// Validate CSRF token
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    echo json_encode(['error' => 'Security check failed']);
    exit;
}

$username = $_SESSION['username'];
$type = 'text';

// Accept pasted text or file upload
if (isset($_POST['text_content']) && trim($_POST['text_content']) !== '') {
    $raw = trim($_POST['text_content']);
    $tmp = tempnam(sys_get_temp_dir(), 'det_');
    if ($tmp === false) {
        echo json_encode(['error' => 'Failed to create temporary file']);
        exit;
    }
    
    if (file_put_contents($tmp, $raw) === false) {
        echo json_encode(['error' => 'Failed to write to temporary file']);
        exit;
    }
    
    $originalFileName = 'pasted_' . time() . '.txt';
    $destDir = 'uploads/' . $username . '/';
    $dest = $destDir . time() . '_' . preg_replace('/[^a-zA-Z0-9\.\-_]/','_', $originalFileName);
    
    if (!is_dir($destDir)) {
        if (!mkdir($destDir, 0755, true)) {
            echo json_encode(['error' => 'Failed to create upload directory']);
            exit;
        }
    }
    
    if (!rename($tmp, $dest)) {
        echo json_encode(['error' => 'Failed to move file to destination']);
        exit;
    }
} elseif (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
    if (!is_array($_FILES['file']['name'])) {
        $originalFileName = basename($_FILES['file']['name']);
        $destDir = 'uploads/' . $username . '/';
        
        if (!is_dir($destDir)) {
            if (!mkdir($destDir, 0755, true)) {
                echo json_encode(['error' => 'Failed to create upload directory']);
                exit;
            }
        }
        
        $dest = $destDir . time() . '_' . preg_replace('/[^a-zA-Z0-9\.\-_]/','_', $originalFileName);
        
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $dest)) {
            echo json_encode(['error' => 'Failed to move uploaded file']);
            exit;
        }
    }
} else {
    echo json_encode(['error' => 'No text or file provided']);
    exit;
}

// insert uploads record with status processing
$stmt = $conn->prepare("INSERT INTO uploads (username, filename, file_type, upload_time, status) VALUES (?, ?, ?, NOW(), 'processing')");
if (!$stmt) {
    echo json_encode(['error' => 'DB prepare failed: ' . $conn->error]);
    exit;
}

$filename = basename($dest);
$stmt->bind_param('sss', $username, $filename, $type);

if (!$stmt->execute()) {
    echo json_encode(['error' => 'DB execute failed: ' . $stmt->error]);
    $stmt->close();
    exit;
}
$stmt->close();

// spawn worker_detect.php as a background process
$worker = __DIR__ . DIRECTORY_SEPARATOR . 'worker_detect.php';

// Try to find PHP executable - XAMPP specific paths
$possiblePhpPaths = [
    PHP_BINARY,
    'C:\\xampp\\php\\php.exe',
    'C:\\xampp\\php7\\php.exe',
    'C:\\xampp\\php8\\php.exe',
    'php.exe',
    'php'
];

$php = null;
foreach ($possiblePhpPaths as $path) {
    if (!empty($path) && (file_exists($path) || (strpos($path, ':') === false && shell_exec("where $path 2>nul")))) {
        $php = $path;
        break;
    }
}

if (!$php) {
    echo json_encode(['error' => 'PHP executable not found']);
    exit;
}

if (!file_exists($worker)) {
    echo json_encode(['error' => 'Worker script not found']);
    exit;
}

if (!file_exists($dest)) {
    echo json_encode(['error' => 'Uploaded file not found']);
    exit;
}

$realDest = realpath($dest);
if ($realDest === false) {
    echo json_encode(['error' => 'Cannot resolve file path']);
    exit;
}

$cmd = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . escapeshellarg($username) . ' ' . escapeshellarg($realDest) . ' ' . escapeshellarg($type) . ' ' . escapeshellarg($filename);

// cross-platform background start
if (stripos(PHP_OS, 'WIN') === 0) {
    // Windows: use start /B
    $result = pclose(popen('start /B "" ' . $cmd, 'r'));
} else {
    // *nix
    exec($cmd . ' > /dev/null 2>&1 &', $output, $result);
}

echo json_encode(['status' => 'processing', 'filename' => $filename]);
?>
