<?php
session_start();
require_once "db.php";

if (!isset($_SESSION["username"]) || !isAdmin($_SESSION["username"])) {
    header("Location: homepage.php");
    exit;
}

// Mark feedback as read if viewed (optional logic, kept simple here)
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Feedback - Admin Console</title>
    <link rel="stylesheet" href="admin_dashboard.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
    <style>
        .feedback-list { display: flex; flex-direction: column; gap: 1rem; }
        .feedback-item { background: white; padding: 1.5rem; border-radius: 8px; border: 1px solid #e5e7eb; }
        .fb-header { display: flex; justify-content: space-between; margin-bottom: 0.5rem; }
        .fb-user { font-weight: 700; color: #111827; display: flex; align-items: center; gap: 8px; }
        .fb-date { font-size: 0.8rem; color: #6b7280; }
        .fb-subject { font-size: 0.9rem; color: #2563eb; font-weight: 600; margin-bottom: 0.5rem; display: block; }
        .fb-message { color: #4b5563; line-height: 1.5; font-size: 0.95rem; }
    </style>
</head>
<body>
<div class="admin-wrapper">
    <?php include 'admin_sidebar.php'; ?>
    
    <main class="main-content">
        <header class="top-bar">
            <div class="page-title">
                <h2>User Feedback</h2>
                <p>Read inquiries and bug reports from users.</p>
            </div>
        </header>

        <div class="dashboard-content">
            <div class="feedback-list">
                <?php
                $query = "SELECT * FROM feedback ORDER BY created_at DESC";
                $result = $conn->query($query);

                if ($result->num_rows > 0) {
                    while ($row = $result->fetch_assoc()) {
                        echo '<div class="feedback-item">';
                        echo '<div class="fb-header">';
                        echo '<span class="fb-user"><span class="material-symbols-outlined" style="font-size:18px">person</span> ' . htmlspecialchars($row['username']) . '</span>';
                        echo '<span class="fb-date">' . date("M d, Y H:i", strtotime($row['created_at'])) . '</span>';
                        echo '</div>';
                        echo '<span class="fb-subject">' . htmlspecialchars($row['subject']) . '</span>';
                        echo '<p class="fb-message">' . nl2br(htmlspecialchars($row['message'])) . '</p>';
                        echo '</div>';
                    }
                } else {
                    echo '<div class="panel" style="text-align:center; color:#6b7280;">No feedback received yet.</div>';
                }
                ?>
            </div>
        </div>
    </main>
</div>
</body>
</html>