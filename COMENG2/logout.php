<?php
session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Logout - Media Verification System</title>
    </head>
    <body>
        <div class="logout-container">
            <div class="logout-icon">👋</div>
            <h2>Ready to Leave?</h2>
            <p>Are you sure you want to log out of your account? You'll need to sign in again to access your files.</p>
            <div class="button-group">
                <form method="POST" style="flex: 1;">
                    <button type="submit" class="btn btn-logout">Yes, Logout</button>
                </form>
                <a href="homepage.php" class="btn btn-cancel">Cancel</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

$_SESSION = array();

if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

session_destroy();

header("Location: Login.php?logout=1");
exit;
?>