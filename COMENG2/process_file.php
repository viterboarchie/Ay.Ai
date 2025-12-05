<?php
// process_file.php
// This script is meant to be run in the background.
// It performs the "heavy" work and updates the database.
if (php_sapi_name() !== 'cli') {
    // This script should only be executed via the command line
    http_response_code(403);
    echo "Forbidden";
    exit;
}

// Ensure the necessary parameters are passed
if (!isset($argv[1]) || !isset($argv[2])) {
    exit;
}

// Get parameters from the command line arguments
$username = $argv[1];
$fileName = $argv[2];

// Include the database connection and notification function
require_once __DIR__ . "/db.php";

// Simulate a long-running process (e.g., file conversion, virus scan, etc.)
sleep(10); // Pauses the script for 10 seconds

// Update the file status in the database
$stmt = $conn->prepare("UPDATE uploads SET status = 'processed' WHERE username = ? AND filename = ?");
$stmt->bind_param("ss", $username, $fileName);
$stmt->execute();
$stmt->close();

// Add a notification for the user
$message = "Your file '{$fileName}' has finished processing and is now available.";
add_notification($username, $message);

$conn->close();
?>