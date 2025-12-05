<?php
$current_page = basename($_SERVER['PHP_SELF']);
?>
<aside class="sidebar">
    <div class="sidebar-header">
        <div class="logo-icon"><span class="material-symbols-outlined">visibility</span></div>
        <div class="logo-text"><h1>AY.ai</h1><span>Admin Console</span></div>
    </div>
    
    <nav class="sidebar-nav">
        <a href="admin_dashboard.php" class="nav-item <?php echo $current_page == 'admin_dashboard.php' ? 'active' : ''; ?>">
            <span class="material-symbols-outlined">dashboard</span> Dashboard
        </a>
        
        <a href="admin_forensics.php" class="nav-item <?php echo $current_page == 'admin_forensics.php' ? 'active' : ''; ?>">
            <span class="material-symbols-outlined">manage_search</span> Live Forensics
        </a>
        
        <a href="history.php" class="nav-item <?php echo $current_page == 'history.php' ? 'active' : ''; ?>">
            <span class="material-symbols-outlined">history</span> Upload History
        </a>
        
        <a href="detections_history.php" class="nav-item <?php echo $current_page == 'detections_history.php' ? 'active' : ''; ?>">
            <span class="material-symbols-outlined">science</span> Model Lab
        </a>
        
        <!-- NEW FEEDBACK SECTION -->
        <a href="admin_feedback.php" class="nav-item <?php echo $current_page == 'admin_feedback.php' ? 'active' : ''; ?>">
            <span class="material-symbols-outlined">forum</span> User Feedback
        </a>
    </nav>

    <a href="logout.php" class="sidebar-footer">
        <div class="avatar-circle">AD</div>
        <div class="footer-info">
            <span class="footer-name">Admin</span>
            <span class="footer-role">Administrator</span>
        </div>
        <span class="material-symbols-outlined" style="font-size: 18px; color: rgba(255,255,255,0.7);">logout</span>
    </a>
</aside>