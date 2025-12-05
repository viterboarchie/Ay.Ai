<?php
// config.php - Enhanced configuration file
define('APP_NAME', 'Media Verification System');
define('APP_VERSION', '2.0.0');

// Detection thresholds
define('DETECT_SCORE_HIGH', 0.70);     // at/above => flagged
define('DETECT_SCORE_REVIEW', 0.55);   // in [REVIEW, HIGH) => review

// Upload size limits per type (bytes)
$UPLOAD_MAX_SIZES = [
    'image' => 15 * 1024 * 1024,   // 15MB
    'video' => 500 * 1024 * 1024,  // 500MB
    'audio' => 80 * 1024 * 1024,   // 80MB
];

// Model version tag to store alongside detections
define('MODEL_VERSION', 'heuristic_v2');

// File type configurations
$FILE_CONFIG = [
    'image' => [
        'extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
        'mime_prefix' => 'image/',
        'icon' => '📸',
        'color' => '#4CAF50'
    ],
    'video' => [
        'extensions' => ['mp4', 'webm', 'mov', 'avi'],
        'mime_prefix' => 'video/',
        'icon' => '🎥',
        'color' => '#2196F3'
    ],
    'audio' => [
        'extensions' => ['mp3', 'webm', 'wav', 'ogg'],
        'mime_prefix' => 'audio/',
        'icon' => '🔊',
        'color' => '#FF9800'
    ]
];

// Status configurations
$STATUS_CONFIG = [
    'pending' => ['color' => '#FFC107', 'label' => 'Pending', 'icon' => '⏳'],
    'processing' => ['color' => '#2196F3', 'label' => 'Processing', 'icon' => '⚙️'],
    'clean' => ['color' => '#4CAF50', 'label' => 'Clean', 'icon' => '✅'],
    'review' => ['color' => '#FF9800', 'label' => 'Review', 'icon' => '⚠️'],
    'flagged' => ['color' => '#F44336', 'label' => 'Flagged', 'icon' => '🚩']
];

// Theme configuration
$THEME_CONFIG = [
    'primary' => '#667eea',
    'secondary' => '#764ba2',
    'success' => '#4CAF50',
    'warning' => '#FFC107',
    'danger' => '#F44336',
    'background' => 'linear-gradient(135deg, #667eea 0%, #764ba2 100%)'
];

// Function to get human-readable file size
function format_file_size($bytes) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, 2) . ' ' . $units[$pow];
}

// Function to get status badge HTML
function get_status_badge($status) {
    global $STATUS_CONFIG;
    $config = $STATUS_CONFIG[$status] ?? ['color' => '#666', 'label' => ucfirst($status), 'icon' => '❓'];
    
    return sprintf(
        '<span style="background: %s; color: white; padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600;">%s %s</span>',
        $config['color'],
        $config['icon'],
        $config['label']
    );
}
?>