<?php
session_start();
require_once "db.php"; // Include the database connection file

if (!isset($_SESSION["username"])) {
    header("HTTP/1.1 401 Unauthorized");
    exit;
}

// Check for CSRF token to prevent unauthorized requests
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    header("HTTP/1.1 403 Forbidden");
    echo "Security check failed. Please refresh the page.";
    exit;
}

$username = $_SESSION["username"];
$uploadDir = "uploads/" . $username . "/";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (isset($_POST['action']) && isset($_POST['filename'])) {
        $action = $_POST['action'];
        $fileName = basename($_POST['filename']);
        $filePath = $uploadDir . $fileName;

        // Check if the file exists and belongs to the user's directory
        if (file_exists($filePath) && strpos(realpath($filePath), realpath($uploadDir)) === 0) {
            if ($action === 'delete') {
                // Also remove from the database (both uploads and detections tables)
                $stmt = $conn->prepare("DELETE FROM uploads WHERE username = ? AND filename = ?");
                $stmt->bind_param("ss", $username, $fileName);
                $stmt->execute();
                $stmt->close();
                
                // Also delete from detections table
                $stmt = $conn->prepare("DELETE FROM detections WHERE username = ? AND filename = ?");
                $stmt->bind_param("ss", $username, $fileName);
                $stmt->execute();
                $stmt->close();

                if (unlink($filePath)) {
                    echo "File deleted successfully.";
                } else {
                    echo "Error deleting file.";
                }
            } elseif ($action === 'rename' && isset($_POST['newname'])) {
                $newFileName = basename($_POST['newname']);
                
                // Sanitize new filename and ensure it has a valid extension
                if (empty($newFileName) || preg_match('/[\/\\\\]/', $newFileName)) {
                    echo "Error: The new filename is invalid.";
                    exit;
                }

                $fileExtension = pathinfo($fileName, PATHINFO_EXTENSION);
                $newFileExtension = pathinfo($newFileName, PATHINFO_EXTENSION);

                // Ensure the file extension is not changed during rename
                if ($fileExtension !== $newFileExtension) {
                    echo "Error: You cannot change the file extension.";
                    exit;
                }
                
                $newFilePath = $uploadDir . $newFileName;
                
                // Update the database entry in uploads table
                $stmt = $conn->prepare("UPDATE uploads SET filename = ? WHERE username = ? AND filename = ?");
                $stmt->bind_param("sss", $newFileName, $username, $fileName);
                $stmt->execute();
                $stmt->close();
                
                // Also update the filename in detections table
                $stmt = $conn->prepare("UPDATE detections SET filename = ? WHERE username = ? AND filename = ?");
                $stmt->bind_param("sss", $newFileName, $username, $fileName);
                $stmt->execute();
                $stmt->close();

                if (rename($filePath, $newFilePath)) {
                    echo "File renamed successfully.";
                } else {
                    echo "Error renaming file.";
                }
            } else {
                echo "Invalid action or new filename.";
            }
        } else {
            echo "File not found or access denied.";
        }
    } else {
        echo "Missing required parameters.";
    }
} else {
    echo "Invalid request method.";
}
?>