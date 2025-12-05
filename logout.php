<?php
session_start();
require_once "db.php"; // Include db to check for admin status

// Determine where to send the user if they click "Cancel"
$cancelLink = "homepage.php"; // Default for users
if (isset($_SESSION['username']) && function_exists('isAdmin')) {
    if (isAdmin($_SESSION['username'])) {
        $cancelLink = "admin_dashboard.php";
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Logout - AY.ai</title>
        <link rel="stylesheet" href="logout.css">
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
    </head>
    <body>
        <div class="logout-wrapper">
            <div class="logout-container">
                <div class="icon-circle">
                    <div class="logout-icon">👋</div>
                </div>
                <h2>Ready to Leave?</h2>
                <p>Are you sure you want to log out of your account? <br>You'll need to sign in again to access your files.</p>
                
                <div class="button-group">
                    <a href="<?php echo $cancelLink; ?>" class="btn btn-cancel">Cancel</a>
                    
                    <form method="POST" style="flex: 1;">
                        <button type="submit" class="btn btn-logout">Yes, Logout</button>
                    </form>
                </div>
            </div>
            <div class="copyright">© <?php echo date("Y"); ?> AY.ai Security</div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// --- ACTUAL LOGOUT LOGIC ---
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