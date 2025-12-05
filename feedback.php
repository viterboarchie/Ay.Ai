<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"])) {
    header("Location: Login.php");
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$username = $_SESSION["username"];
$success = "";
$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // CSRF validation
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Security validation failed. Please try again.";
    } else {
    
    $subject = trim($_POST['subject'] ?? '');
    $message = trim($_POST['message'] ?? '');

    if (empty($subject) || empty($message)) {
        $error = "Please fill in all fields.";
    } elseif (strlen($message) > 5000) {
        $error = "Message is too long. Maximum 5000 characters allowed.";
    } elseif (strlen($message) < 10) {
        $error = "Message is too short. Please provide more details.";
    } else {
        $stmt = $conn->prepare("INSERT INTO feedback (username, subject, message) VALUES (?, ?, ?)");
        $stmt->bind_param("sss", $username, $subject, $message);
        
        if ($stmt->execute()) {
            $success = "Feedback sent successfully! We appreciate your input.";
            
            // Notify the user
            add_notification($username, "Thank you for your feedback! Reference ID: #" . $stmt->insert_id);
            
            // Notify Admin (optional, assumes admin username is 'admin')
            add_notification('admin', "New feedback received from $username: $subject");
        } else {
            $error = "Error sending feedback.";
        }
        $stmt->close();
    }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Send Feedback - AY.ai</title>
    <link rel="stylesheet" href="feedback.css">
    <link rel="stylesheet" href="footer.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
</head>
<body>
    <div class="container">
        <header class="page-header">
            <div class="header-content">
                <h2 class="card-title">Send Feedback</h2>
                <p>Found a bug or have a suggestion? We'd love to hear from you.</p>
            </div>
            <a href="homepage.php" class="back-link">
                <span class="material-symbols-outlined">arrow_back</span>
                Back to Dashboard
            </a>
        </header>

        <div class="feedback-card card">
            <?php if ($success): ?>
                <div class="alert success">
                    <span class="material-symbols-outlined">check_circle</span>
                    <?php echo $success; ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert error">
                    <span class="material-symbols-outlined">error</span>
                    <?php echo $error; ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="feedback.php">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <div class="form-group">
                    <label for="subject">Subject</label>
                    <select name="subject" id="subject" required>
                        <option value="" disabled selected>Select a topic...</option>
                        <option value="Bug Report">Bug Report</option>
                        <option value="Feature Request">Feature Request</option>
                        <option value="Detection Issue">Detection Accuracy Issue</option>
                        <option value="Other">Other</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="message">Message</label>
                    <textarea name="message" id="message" rows="6" placeholder="Describe your issue or suggestion..." required></textarea>
                </div>

                <button type="submit" class="submit-btn">
                    <span class="material-symbols-outlined">send</span> Send Feedback
                </button>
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