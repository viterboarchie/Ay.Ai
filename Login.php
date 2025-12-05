<?php
session_start();
include "db.php";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST["username"] ?? '');
    $password = $_POST["password"] ?? '';

    $error = '';

    // Input validation
    if (empty($username) || empty($password)) {
        $error = "Please enter both username and password.";
    } elseif (strlen($username) > 64) {
        $error = "Username is too long.";
    } else {
        // --- UPDATED QUERY: Fetch 'role' as well ---
        $stmt = $conn->prepare("SELECT password, role FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $hashedPassword = $row['password'];
            $role = $row['role'] ?? 'user'; // Default to user if null

            if (password_verify($password, $hashedPassword)) {
                // Regenerate session ID to prevent session fixation
                session_regenerate_id(true);
                
                $_SESSION["username"] = $username;
                $_SESSION['role'] = $role;
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['login_time'] = time();
                $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
                
                // Redirect based on role
                if ($role === 'admin') {
                    header("Location: admin_dashboard.php");
                } else {
                    header("Location: homepage.php");
                }
                exit;
            } else {
                $error = "Invalid username or password.";
            }
        } else {
            $error = "Invalid username or password.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - AY.ai</title>
    <link rel="stylesheet" href="login.css">
</head>
<body>

    <div class="container">
        
        <div class="info-panel">
            <div>
                <div class="logo-main">AY.ai</div>
                <div class="subtitle">Intelligent Multimedia Authenticity Checker</div>
                <p class="mission">
                    Our mission is to develop trustworthy, innovative and user-friendly AI-powered tools
                    that help protect society from misinformation.
                </p>
            </div>
            
            <a href="homepage.php" class="logo-footer">
                <img src="AY.png" alt="AY.ai Logo">
            </a>
        </div>

        <div class="login-panel">
            <div class="login-box">
                <h2>Login to your account</h2>
                
                <?php if (!empty($error)): ?>
                    <div class="error"><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>
                
                <form method="POST">
                    <div class="form-group">
                        <label for="username">Username</label>
                        <input type="text" id="username" name="username" placeholder="Enter your username" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password" placeholder="Enter your password" required>
                    </div>
                    
                    <button type="submit" class="login-button">Login</button>
                </form>
                
                <div class="register-link">
                    <p>Don't have an account? <a href="Register.php">Register here</a></p>
                </div>
            </div>
        </div>

    </div>

</body>
</html>