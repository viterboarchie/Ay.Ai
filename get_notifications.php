<?php
// get_notifications.php
session_start();
require_once "db.php";

header('Content-Type: application/json');

if (!isset($_SESSION["username"])) {
    echo json_encode(["error" => "Unauthorized"]);
    exit;
}

$username = $_SESSION["username"];

// Fetch unread notifications
$stmt = $conn->prepare("SELECT message FROM notifications WHERE username = ? AND is_read = FALSE ORDER BY created_at DESC");
if ($stmt === false) {
    echo json_encode(["error" => "Database error: " . $conn->error]);
    exit;
}
$stmt->bind_param("s", $username);
if (!$stmt->execute()) {
    echo json_encode(["error" => "Database error: " . $stmt->error]);
    $stmt->close();
    exit;
}
$result = $stmt->get_result();

$notifications = [];
while ($row = $result->fetch_assoc()) {
    $notifications[] = $row;
}
$stmt->close();

// Mark notifications as read after fetching
$updateStmt = $conn->prepare("UPDATE notifications SET is_read = TRUE WHERE username = ? AND is_read = FALSE");
$updateStmt->bind_param("s", $username);
$updateStmt->execute();
$updateStmt->close();

echo json_encode($notifications);
$conn->close();
?>
?>