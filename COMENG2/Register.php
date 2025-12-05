<?php
session_start();
include "db.php";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = $_POST["username"];
    $password = $_POST["password"];
    $confirm_password = $_POST["confirm_password"] ?? '';

    $error = '';
    $success = '';

    if (empty($username) || empty($password) || empty($confirm_password)) {
        $error = "Please enter both username and password.";
    } elseif ($password !== $confirm_password) {
        $error = "Passwords do not match.";
    } else {
        $checkStmt = $conn->prepare("SELECT username FROM users WHERE username = ?");
        $checkStmt->bind_param("s", $username);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();

        if ($checkResult->num_rows > 0) {
            $error = "Error: This username is already taken. Please choose another one.";
            $checkStmt->close();
        } else {
            $checkStmt->close();
            
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("INSERT INTO users (username, password) VALUES (?, ?)");
            $stmt->bind_param("ss", $username, $hashedPassword);

            if ($stmt->execute()) {
                $uploadDir = "uploads/" . $username . "/";
                if (!file_exists($uploadDir)) {
                    if (mkdir($uploadDir, 0755, true)) {
                        $success = "Registration successful! You can now <a href='Login.php'>log in</a>.";
                    } else {
                        $error = "Registration successful, but an error occurred creating your upload directory. Please contact support.";
                    }
                } else {
                    $success = "Registration successful! You can now <a href='Login.php'>log in</a>.";
                }
            } else {
                $error = "Error: Could not register user. " . $stmt->error;
            }
            $stmt->close();
        }
    }
    $conn->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - Media Verification System</title>
    <link rel="stylesheet" href="register.css">
</head>
<body>
    <div class="register-container">
        <div class="form-header">
            <h2>Create Account</h2>
        </div>
        
        <?php if (!empty($error)): ?>
            <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        
        <?php if (!empty($success)): ?>
            <div class="success"><?php echo $success; ?></div>
        <?php endif; ?>
        
        <form method="POST" onsubmit="return validatePasswords()">
            <div class="form-group">
                <label for="username">Username:</label>
                <input type="text" id="username" name="username" value="<?php echo isset($username) ? htmlspecialchars($username) : ''; ?>" 
                       placeholder="Enter your username" required>
            </div>
            
            <div class="form-group">
                <label for="password">Password:</label>
                <input type="password" id="password" name="password" 
                       onkeyup="checkPasswordStrength(this.value)" 
                       placeholder="Enter your password" required>
                <div id="password-strength" class="password-strength"></div>
            </div>
            
            <div class="form-group">
                <label for="confirm_password">Confirm Password:</label>
                <input type="password" id="confirm_password" name="confirm_password" 
                       placeholder="Confirm your password" required>
                <div id="password-error" style="color: #d9534f; font-size: 12px; margin-top: 5px;"></div>
            </div>
            
            <button type="submit">Create Account</button>
        </form>
        
        <div class="login-link">
            <p>Already have an account? <a href="Login.php">Sign in here</a></p>
        </div>
    </div>

    <script>
        function checkPasswordStrength(password) {
            const strength = document.getElementById('password-strength');
            if (password.length === 0) {
                strength.textContent = '';
                return;
            }
            
            let score = 0;
            if (password.length >= 8) score++;
            if (/[A-Z]/.test(password)) score++;
            if (/[0-9]/.test(password)) score++;
            if (/[^A-Za-z0-9]/.test(password)) score++;
            
            if (score <= 1) {
                strength.textContent = 'Weak';
                strength.className = 'password-strength weak';
            } else if (score <= 3) {
                strength.textContent = 'Medium';
                strength.className = 'password-strength medium';
            } else {
                strength.textContent = 'Strong';
                strength.className = 'password-strength strong';
            }
        }
        
        function validatePasswords() {
            const password = document.getElementById('password').value;
            const confirmPassword = document.getElementById('confirm_password').value;
            const errorElement = document.getElementById('password-error');
            
            if (password !== confirmPassword) {
                errorElement.textContent = 'Passwords do not match';
                return false;
            } else {
                errorElement.textContent = '';
                return true;
            }
        }
    </script>
</body>
</html>