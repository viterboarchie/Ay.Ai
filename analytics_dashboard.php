<?php
session_start();
require_once "db.php";

// Admin dashboard for analytics
if (!isset($_SESSION["username"]) || $_SESSION["username"] !== 'admin') {
    header("Location: Login.php");
    exit;
}

// Get analytics data
$totalDetections = 0;
$aiDetected = 0;
$humanDetected = 0;
$dailyStats = [];
$popularFileTypes = [];

// Total detections
$stmt = $conn->prepare("SELECT COUNT(*) as total FROM detections");
$stmt->execute();
$totalDetections = $stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

// AI vs Human breakdown
$stmt = $conn->prepare("SELECT 
    SUM(CASE WHEN label LIKE '%ai%' OR label LIKE '%generated%' THEN 1 ELSE 0 END) as ai_count,
    SUM(CASE WHEN label LIKE '%human%' OR label LIKE '%real%' THEN 1 ELSE 0 END) as human_count
    FROM detections");
$stmt->execute();
$result = $stmt->get_result()->fetch_assoc();
$aiDetected = $result['ai_count'];
$humanDetected = $result['human_count'];
$stmt->close();

// Daily stats for last 30 days
$stmt = $conn->prepare("SELECT 
    DATE(created_at) as date, 
    COUNT(*) as count,
    AVG(score) as avg_score
    FROM detections 
    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    GROUP BY DATE(created_at)
    ORDER BY date DESC");
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $dailyStats[] = $row;
}
$stmt->close();

// File type popularity
$stmt = $conn->prepare("SELECT file_type, COUNT(*) as count FROM detections GROUP BY file_type ORDER BY count DESC");
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $popularFileTypes[] = $row;
}
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics Dashboard - Media Verification System</title>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            padding: 20px;
            background: #f5f5f5;
        }
        .dashboard {
            max-width: 1200px;
            margin: 0 auto;
        }
        .header {
            background: white;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: white;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            text-align: center;
        }
        .stat-number {
            font-size: 36px;
            font-weight: bold;
            color: #333;
            margin-bottom: 8px;
        }
        .stat-label {
            color: #666;
            font-size: 14px;
        }
        .chart-container {
            background: white;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        .chart-title {
            font-size: 18px;
            font-weight: 600;
            margin-bottom: 16px;
            color: #333;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            text-align: left;
            padding: 12px;
            border-bottom: 1px solid #eee;
        }
        th {
            background: #f8f9fa;
            font-weight: 600;
        }
        .ai-detected { color: #dc3545; }
        .human-detected { color: #28a745; }
    </style>
</head>
<body>
    <div class="dashboard">
        <div class="header">
            <h1>📊 Analytics Dashboard</h1>
            <p>Comprehensive AI detection statistics and insights</p>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?php echo number_format($totalDetections); ?></div>
                <div class="stat-label">Total Detections</div>
            </div>
            <div class="stat-card">
                <div class="stat-number ai-detected"><?php echo number_format($aiDetected); ?></div>
                <div class="stat-label">AI Content Detected</div>
            </div>
            <div class="stat-card">
                <div class="stat-number human-detected"><?php echo number_format($humanDetected); ?></div>
                <div class="stat-label">Human Content Detected</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?php echo $totalDetections > 0 ? round(($aiDetected / $totalDetections) * 100, 1) : 0; ?>%</div>
                <div class="stat-label">AI Detection Rate</div>
            </div>
        </div>

        <div class="chart-container">
            <div class="chart-title">📈 Daily Detection Activity (Last 30 Days)</div>
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Detections</th>
                        <th>Average Score</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dailyStats as $stat): ?>
                    <tr>
                        <td><?php echo date('M d, Y', strtotime($stat['date'])); ?></td>
                        <td><?php echo $stat['count']; ?></td>
                        <td><?php echo round($stat['avg_score'], 3); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="chart-container">
            <div class="chart-title">📁 File Type Distribution</div>
            <table>
                <thead>
                    <tr>
                        <th>File Type</th>
                        <th>Count</th>
                        <th>Percentage</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($popularFileTypes as $fileType): ?>
                    <tr>
                        <td><?php echo ucfirst($fileType['file_type']); ?></td>
                        <td><?php echo $fileType['count']; ?></td>
                        <td><?php echo round(($fileType['count'] / $totalDetections) * 100, 1); ?>%</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</body>
</html>