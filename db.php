<?php
// db.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$DB_HOST = "localhost";
$DB_USER = "root";
$DB_PASS = "";
$DB_NAME = "comeng";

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

    // Ensure required tables exist
    $schemaSql = [
        // 1. Users table
        "CREATE TABLE IF NOT EXISTS users (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL UNIQUE,
          password VARCHAR(255) NOT NULL,
          profile_icon VARCHAR(255) NULL,
          role ENUM('user','admin') DEFAULT 'user',
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 2. Uploads table
        "CREATE TABLE IF NOT EXISTS uploads (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL,
          filename VARCHAR(255) NOT NULL,
          file_type ENUM('image','video','audio','text') NOT NULL, 
          upload_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          status VARCHAR(255) NOT NULL DEFAULT 'pending',
          detection_label VARCHAR(128) NULL,
          detection_score DECIMAL(6,4) NULL,
          UNIQUE KEY uniq_user_file (username, filename),
          INDEX idx_uploads_user_time (username, upload_time)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 3. Notifications table
        "CREATE TABLE IF NOT EXISTS notifications (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL,
          message TEXT NOT NULL,
          is_read BOOLEAN NOT NULL DEFAULT 0,
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX idx_notif_user_read (username, is_read, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 4. Detections table
        "CREATE TABLE IF NOT EXISTS detections (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL,
          filename VARCHAR(255) NOT NULL,
          file_type ENUM('image','video','audio','text') NOT NULL,
          label VARCHAR(64) NOT NULL,
          score DECIMAL(5,4) NULL,
          model_version VARCHAR(32) NOT NULL DEFAULT 'heuristic_v1',
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX idx_detect_user_time (username, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 5. AI Jobs table
        "CREATE TABLE IF NOT EXISTS ai_jobs (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          job_id VARCHAR(64) NOT NULL UNIQUE,
          username VARCHAR(64) NOT NULL,
          filename VARCHAR(255) NOT NULL,
          file_type ENUM('image','video','audio','text') NOT NULL,
          status ENUM('queued','processing','completed','failed') NOT NULL DEFAULT 'queued',
          attempts INT NOT NULL DEFAULT 0,
          max_attempts INT NOT NULL DEFAULT 3,
          result TEXT NULL,
          error_message TEXT NULL,
          started_at TIMESTAMP NULL,
          completed_at TIMESTAMP NULL,
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 6. Feedback table (THIS WAS MISSING IN YOUR VERSION)
        "CREATE TABLE IF NOT EXISTS feedback (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(64) NOT NULL,
          subject VARCHAR(255) NOT NULL,
          message TEXT NOT NULL,
          status ENUM('new', 'read', 'replied') DEFAULT 'new',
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

// Function to add a notification
function add_notification($username, $message) {
    global $conn;
    $stmt = $conn->prepare("INSERT INTO notifications (username, message) VALUES (?, ?)");
    $stmt->bind_param("ss", $username, $message);
    $stmt->execute();
    $stmt->close();
}

// Function to add a detection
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

// Check admin privileges
function isAdmin($username) {
    global $conn;
    
    // Check from database role column
    $stmt = $conn->prepare("SELECT role FROM users WHERE username = ?");
    if ($stmt) {
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $stmt->close();
            return ($row['role'] === 'admin');
        }
        $stmt->close();
    }
    
    // Fallback to hardcoded list for legacy support
    $admin_users = ['admin', 'root', 'Administrator'];
    return in_array($username, $admin_users);
}

// Ensure uploads table has detection columns (for legacy updates)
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
        
        // Fix ENUMs for existing tables
        $conn->query("ALTER TABLE uploads MODIFY COLUMN file_type ENUM('image','video','audio','text') NOT NULL");
        $conn->query("ALTER TABLE detections MODIFY COLUMN file_type ENUM('image','video','audio','text') NOT NULL");
        $conn->query("ALTER TABLE ai_jobs MODIFY COLUMN file_type ENUM('image','video','audio','text') NOT NULL");

        $colStmt->close();
    }
} catch (Exception $e) {
    // non-fatal
}

// Ensure users table has profile_icon
try {
    $checkUserCol = $conn->prepare("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'users' AND COLUMN_NAME = 'profile_icon'");
    if ($checkUserCol) {
        $checkUserCol->bind_param('s', $DB_NAME);
        $checkUserCol->execute();
        $res = $checkUserCol->get_result();
        $row = $res->fetch_assoc();
        
        if (intval($row['cnt']) === 0) {
            $conn->query("ALTER TABLE users ADD COLUMN profile_icon VARCHAR(255) NULL AFTER password");
        }
        $checkUserCol->close();
    }
} catch (Exception $e) {
    // Ignore error if already exists
}

// Ensure users table has role column
try {
    $checkRoleCol = $conn->prepare("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'");
    if ($checkRoleCol) {
        $checkRoleCol->bind_param('s', $DB_NAME);
        $checkRoleCol->execute();
        $res = $checkRoleCol->get_result();
        $row = $res->fetch_assoc();
        
        if (intval($row['cnt']) === 0) {
            $conn->query("ALTER TABLE users ADD COLUMN role ENUM('user','admin') DEFAULT 'user' AFTER profile_icon");
        }
        $checkRoleCol->close();
    }
} catch (Exception $e) {
    // Ignore error if already exists
}
?>