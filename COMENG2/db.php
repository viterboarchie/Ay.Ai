<?php
// db.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$DB_HOST = "localhost";
$DB_USER = "root";
$DB_PASS = "";
$DB_NAME = "comeng1";

try {
    $serverConn = new mysqli($DB_HOST, $DB_USER, $DB_PASS);
    if ($serverConn->connect_errno) {
        throw new Exception("MySQL server connection failed: " . $serverConn->connect_error);
    }

    // Create database if it does not exist
    $createDbSql = "CREATE DATABASE IF NOT EXISTS `" . $DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";
    if (!$serverConn->query($createDbSql)) {
        throw new Exception("Failed creating database: " . $serverConn->error);
    }

    // Now connect to the specific database
    $conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
    if ($conn->connect_errno) {
        throw new Exception("Database connection failed: " . $conn->connect_error);
    }

    // Ensure required tables exist (INCLUDING AI_JOBS TABLE)
    $schemaSql = [
        // users table
        "CREATE TABLE IF NOT EXISTS users (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL UNIQUE,
          password VARCHAR(255) NOT NULL,
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // uploads table
        "CREATE TABLE IF NOT EXISTS uploads (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL,
          filename VARCHAR(255) NOT NULL,
          file_type ENUM('image','video','audio') NOT NULL,
          upload_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          status VARCHAR(255) NOT NULL DEFAULT 'pending',
          UNIQUE KEY uniq_user_file (username, filename),
          INDEX idx_uploads_user_time (username, upload_time)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // notifications table
        "CREATE TABLE IF NOT EXISTS notifications (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL,
          message TEXT NOT NULL,
          is_read BOOLEAN NOT NULL DEFAULT 0,
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX idx_notif_user_read (username, is_read, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // detections table
        "CREATE TABLE IF NOT EXISTS detections (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL,
          filename VARCHAR(255) NOT NULL,
          file_type ENUM('image','video','audio') NOT NULL,
          label VARCHAR(64) NOT NULL,
          score DECIMAL(5,4) NULL,
          model_version VARCHAR(32) NOT NULL DEFAULT 'heuristic_v1',
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX idx_detect_user_time (username, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // ADD AI_JOBS TABLE (CRITICAL FOR AI PROCESSING)
        "CREATE TABLE IF NOT EXISTS ai_jobs (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          job_id VARCHAR(64) NOT NULL UNIQUE,
          username VARCHAR(64) NOT NULL,
          filename VARCHAR(255) NOT NULL,
          file_type ENUM('image','video','audio') NOT NULL,
          status ENUM('queued','processing','completed','failed') NOT NULL DEFAULT 'queued',
          attempts INT NOT NULL DEFAULT 0,
          max_attempts INT NOT NULL DEFAULT 3,
          result TEXT NULL,
          error_message TEXT NULL,
          started_at TIMESTAMP NULL,
          completed_at TIMESTAMP NULL,
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // Add to the $schemaSql array in db.php:
        "CREATE TABLE IF NOT EXISTS ai_jobs (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            job_id VARCHAR(64) NOT NULL UNIQUE,
            username VARCHAR(64) NOT NULL,
            filename VARCHAR(255) NOT NULL,
            file_type ENUM('image','video','audio') NOT NULL,
            status ENUM('queued','processing','completed','failed') NOT NULL DEFAULT 'queued',
            attempts INT NOT NULL DEFAULT 0,
            max_attempts INT NOT NULL DEFAULT 3,
            result TEXT NULL,
            error_message TEXT NULL,
            started_at TIMESTAMP NULL,
            completed_at TIMESTAMP NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];

    foreach ($schemaSql as $sql) {
        if (!$conn->query($sql)) {
            throw new Exception("Schema creation failed: " . $conn->error);
        }
    }

} catch (Exception $e) {
    die($e->getMessage());
}

// Function to add a notification to the database
function add_notification($username, $message) {
    global $conn;
    $stmt = $conn->prepare("INSERT INTO notifications (username, message) VALUES (?, ?)");
    $stmt->bind_param("ss", $username, $message);
    $stmt->execute();
    $stmt->close();
}

// Function to record a detection result
function add_detection($username, $filename, $file_type, $label, $score, $model_version = 'heuristic_v1') {
    global $conn;
    $stmt = $conn->prepare("INSERT INTO detections (username, filename, file_type, label, score, model_version) VALUES (?, ?, ?, ?, ?, ?)");
    if ($stmt === false) {
        return false;
    }
    $stmt->bind_param("ssssds", $username, $filename, $file_type, $label, $score, $model_version);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

// Ensure uploads table has detection columns used by async processing
try {
    $checkSql = "SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'uploads' AND COLUMN_NAME = ?";
    $colStmt = $conn->prepare($checkSql);
    if ($colStmt) {
        // detection_label
        $colName = 'detection_label';
        $colStmt->bind_param('ss', $DB_NAME, $colName);
        $colStmt->execute();
        $res = $colStmt->get_result();
        $row = $res->fetch_assoc();
        if (intval($row['cnt']) === 0) {
            $conn->query("ALTER TABLE uploads ADD COLUMN detection_label VARCHAR(128) NULL AFTER status");
        }

        // detection_score
        $colName = 'detection_score';
        $colStmt->bind_param('ss', $DB_NAME, $colName);
        $colStmt->execute();
        $res = $colStmt->get_result();
        $row = $res->fetch_assoc();
        if (intval($row['cnt']) === 0) {
            $conn->query("ALTER TABLE uploads ADD COLUMN detection_score DECIMAL(6,4) NULL AFTER detection_label");
        }

        $colStmt->close();
    }
} catch (Exception $e) {
    // non-fatal: ignore
}
?>