<?php
require_once 'db.php';
echo "<body style='font-family: sans-serif; padding: 2rem; line-height: 1.6; background:#f0f2f5;'>";
echo "<div style='background:white; padding:2rem; border-radius:10px; max-width:600px; margin:0 auto; box-shadow:0 4px 6px rgba(0,0,0,0.1);'>";
echo "<h1 style='color:#2563eb'>🛠️ Database Repair Tool</h1>";

// 1. Check/Add 'role' column
echo "<h3>1. Checking Users Table...</h3>";
$checkCol = $conn->query("SHOW COLUMNS FROM users LIKE 'role'");
if ($checkCol->num_rows == 0) {
    echo "❌ Column 'role' is missing.<br>";
    try {
        $conn->query("ALTER TABLE users ADD COLUMN role ENUM('user', 'admin') DEFAULT 'user'");
        echo "✅ <span style='color:green; font-weight:bold'>Fixed: Added 'role' column.</span><br>";
    } catch (Exception $e) {
        die("❌ Error adding column: " . $e->getMessage());
    }
} else {
    echo "✅ <span style='color:green'>Column 'role' already exists.</span><br>";
}

// 2. Create/Fix Admin User
echo "<h3>2. Setting up Admin Account...</h3>";
$username = 'admin';
$password = 'password123'; 
$hash = password_hash($password, PASSWORD_DEFAULT);

// Check if user exists
$checkUser = $conn->prepare("SELECT id, role FROM users WHERE username = ?");
$checkUser->bind_param("s", $username);
$checkUser->execute();
$res = $checkUser->get_result();

if ($res->num_rows > 0) {
    $row = $res->fetch_assoc();
    // Force update to ensure role is admin
    $update = $conn->prepare("UPDATE users SET role='admin', password=? WHERE username=?");
    $update->bind_param("ss", $hash, $username);
    $update->execute();
    echo "✅ <span style='color:green'>User 'admin' updated to Admin role.</span><br>";
} else {
    // Create new admin
    $insert = $conn->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'admin')");
    $insert->bind_param("ss", $username, $hash);
    $insert->execute();
    echo "✅ <span style='color:green'>User 'admin' created.</span><br>";
}

echo "<hr style='margin: 1.5rem 0; border:0; border-top:1px solid #eee;'>";
echo "<div style='background:#eff6ff; padding:1rem; border-radius:8px; border-left:4px solid #2563eb;'>";
echo "<strong>Next Steps:</strong><br>";
echo "1. <a href='logout.php' style='color:#2563eb; font-weight:bold'>Click here to Log Out</a> (Important!)<br>";
echo "2. Log in with: <strong>admin</strong> / <strong>password123</strong>";
echo "</div>";
echo "</div></body>";
?>