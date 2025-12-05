<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

// Initialize CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$username = $_SESSION["username"];
$error = '';
$success = '';

// Fetch current user data
$stmt = $conn->prepare("SELECT profile_icon FROM users WHERE username = ?");
$stmt->bind_param("s", $username);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();
$stmt->close();
$current_profile_icon = $user['profile_icon'] ?? null;

// Handle Form Submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Security validation failed. Please try again.";
    } else {
    
    // --- 1. Handle Profile Picture Upload ---
    if (isset($_FILES["profile_icon"]) && $_FILES["profile_icon"]["error"] == 0) {
        $uploadDir = "uploads/profile_pics/";
        if (!file_exists($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
        $fileType = mime_content_type($_FILES["profile_icon"]["tmp_name"]);
        $fileSize = $_FILES["profile_icon"]["size"];

        if (!in_array($fileType, $allowedTypes)) {
            $error = "Error: Only JPG, PNG, and GIF files are allowed.";
        } elseif ($fileSize > 5 * 1024 * 1024) { // 5MB limit
            $error = "Error: File size must be less than 5MB.";
        } else {
            $extension = pathinfo($_FILES["profile_icon"]["name"], PATHINFO_EXTENSION);
            $newFileName = $username . '.' . $extension;
            $targetPath = $uploadDir . $newFileName;
            
            if (move_uploaded_file($_FILES["profile_icon"]["tmp_name"], $targetPath)) {
                $stmt = $conn->prepare("UPDATE users SET profile_icon = ? WHERE username = ?");
                $stmt->bind_param("ss", $targetPath, $username);
                if ($stmt->execute()) {
                    $success = "Profile picture updated successfully!";
                    $current_profile_icon = $targetPath; // Update for immediate display
                } else {
                    $error = "Error updating database.";
                }
                $stmt->close();
            } else {
                $error = "Error uploading file.";
            }
        }
    }

    // --- 2. Handle Username Change ---
    if (!empty($_POST['new_username']) && $_POST['new_username'] !== $username) {
        $new_username = trim($_POST['new_username']);
        
        // Validate username format
        if (strlen($new_username) < 3 || strlen($new_username) > 64) {
            $error = "Username must be between 3 and 64 characters.";
        } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $new_username)) {
            $error = "Username can only contain letters, numbers, and underscores.";
        } else {
        
        $stmt = $conn->prepare("SELECT username FROM users WHERE username = ?");
        $stmt->bind_param("s", $new_username);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            $error = "Error: This username is already taken.";
        } else {
            $stmt = $conn->prepare("UPDATE users SET username = ? WHERE username = ?");
            $stmt->bind_param("ss", $new_username, $username);
            if ($stmt->execute()) {
                $_SESSION["username"] = $new_username; // IMPORTANT: Update session
                $username = $new_username;
                $success = "Username updated successfully!";
            } else {
                $error = "Error updating username.";
            }
        }
        $stmt->close();
        }
    }

    // --- 3. Handle Password Change ---
    if (!empty($_POST['current_password']) && !empty($_POST['new_password'])) {
        $current_password = $_POST['current_password'];
        $new_password = $_POST['new_password'];
        $confirm_password = $_POST['confirm_password'] ?? '';

        if (strlen($new_password) < 6) {
            $error = "New password must be at least 6 characters long.";
        } elseif ($new_password !== $confirm_password) {
            $error = "Error: New passwords do not match.";
        } else {
            $stmt = $conn->prepare("SELECT password FROM users WHERE username = ?");
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $result = $stmt->get_result();
            $user_row = $result->fetch_assoc();
            
            if (password_verify($current_password, $user_row['password'])) {
                $hashedPassword = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("UPDATE users SET password = ? WHERE username = ?");
                $stmt->bind_param("ss", $hashedPassword, $username);
                if ($stmt->execute()) {
                    $success = "Password changed successfully!";
                } else {
                    $error = "Error changing password.";
                }
            } else {
                $error = "Error: Incorrect current password.";
            }
            $stmt->close();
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
    <title>User Profile - AY.ai</title>
    <link rel="stylesheet" href="profile.css">
    <link rel="stylesheet" href="footer.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
</head>
<body>
    <div class="container">
        <header class="page-header">
            <div class="header-content">
                <h2 class="card-title">Profile Settings</h2>
                <p>Manage your account details and preferences.</p>
            </div>
            <a href="homepage.php" class="back-link">
                <span class="material-symbols-outlined">arrow_back</span>
                Back to Dashboard
            </a>
        </header>

        <div class="profile-card card">
            
            <?php if (!empty($error)): ?>
                <div class="error"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
            
            <?php if (!empty($success)): ?>
                <div class="success"><?php echo htmlspecialchars($success); ?></div>
            <?php endif; ?>

            <form action="profile.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                
                <h3>Profile Picture</h3>
                <div class="form-group profile-pic-group">
                    <div class="profile-pic-preview">
                        <?php if (!empty($current_profile_icon) && file_exists($current_profile_icon)): ?>
                            <img src="<?php echo htmlspecialchars($current_profile_icon); ?>?t=<?php echo time(); ?>" alt="Profile">
                        <?php else: ?>
                            <span class="material-symbols-outlined">account_circle</span>
                        <?php endif; ?>
                    </div>
                    <div class="file-upload-wrapper">
                        <label for="profile_icon_input" class="file-upload-btn">
                            <span class="material-symbols-outlined">upload</span>
                            Upload New Picture
                        </label>
                        <input type="file" name="profile_icon" id="profile_icon_input" accept="image/png, image/jpeg, image/gif">
                        <small>Max 5MB. (JPG, PNG, GIF)</small>
                    </div>
                </div>

                <h3>Account Details</h3>
                <div class="form-group">
                    <label for="new_username">Username</label>
                    <input type="text" id="new_username" name="new_username" value="<?php echo htmlspecialchars($username); ?>" required>
                </div>

                <h3>Change Password</h3>
                <div class="form-group">
                    <label for="current_password">Current Password</label>
                    <input type="password" id="current_password" name="current_password" placeholder="Enter your current password">
                </div>
                <div class="form-group">
                    <label for="new_password">New Password</label>
                    <input type="password" id="new_password" name="new_password" placeholder="Enter a new password">
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm New Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" placeholder="Confirm your new password">
                </div>

                <div class="form-actions">
                    <button type="submit" class="save-btn">
                        <span class="material-symbols-outlined">save</span>
                        Save Changes
                    </button>
                </div>

            </form>
        </div>
    </div>
    <footer class="site-footer">
        <div class="footer-container">
            <div class="footer-brand">
                <div class="footer-logo-circle">
                    <img src="AY.png" alt="AY.ai Logo" class="footer-logo-img">
                </div>
                <div class="footer-brand-text">
                    <div class="footer-title">AY.ai</div>
                    <div class="footer-subtitle">Intelligent Multimedia Authenticity Checker</div>
                </div>
            </div>
            <div class="footer-links">
                <a href="#">Terms of Service</a>
                <span class="footer-divider"></span>
                <a href="#">Contact Support</a>
            </div>
        </div>
    </footer>
</body>
</html>