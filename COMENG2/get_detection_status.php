<?php
header('Content-Type: application/json');
session_start();
require_once 'db.php';

if (!isset($_SESSION['username'])) {
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

$username = $_SESSION['username'];
$filename = $_GET['filename'] ?? null;

if (!$filename) {
    echo json_encode(['error' => 'Missing filename']);
    exit;
}

$stmt = $conn->prepare("SELECT status, detection_label, detection_score FROM uploads WHERE username = ? AND filename = ? LIMIT 1");
$stmt->bind_param('ss', $username, $filename);
$stmt->execute();
$res = $stmt->get_result();
$row = $res->fetch_assoc();
$stmt->close();

if (!$row) {
    echo json_encode(['error' => 'Not found']);
    exit;
}

echo json_encode(['status' => $row['status'], 'label' => $row['detection_label'], 'score' => $row['detection_score']]);

?>
