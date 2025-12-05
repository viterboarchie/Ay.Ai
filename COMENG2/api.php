<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

require_once 'db.php';
require_once 'config.php';

// Handle OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// API Authentication
function authenticate() {
    $headers = getallheaders();
    $apiKey = $headers['Authorization'] ?? $_GET['api_key'] ?? null;
    
    if (!$apiKey || $apiKey !== 'your_api_key_here') {
        http_response_code(401);
        echo json_encode(['error' => 'Invalid API key']);
        exit;
    }
}

// Rate limiting (simple implementation)
function checkRateLimit($ip) {
    global $conn;
    
    // Allow 100 requests per hour per IP
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM api_requests WHERE ip_address = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $stmt->bind_param("s", $ip);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    if ($result['count'] >= 100) {
        http_response_code(429);
        echo json_encode(['error' => 'Rate limit exceeded. Maximum 100 requests per hour.']);
        exit;
    }
    
    // Log this request
    $stmt = $conn->prepare("INSERT INTO api_requests (ip_address, endpoint, created_at) VALUES (?, ?, NOW())");
    $endpoint = $_SERVER['REQUEST_URI'];
    $stmt->bind_param("ss", $ip, $endpoint);
    $stmt->execute();
    $stmt->close();
}

// Main API handler
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$clientIP = $_SERVER['REMOTE_ADDR'];

// Routes
switch ($path) {
    case '/api/detect':
        if ($method !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit;
        }
        
        authenticate();
        checkRateLimit($clientIP);
        
        $input = json_decode(file_get_contents('php://input'), true);
        $text = $input['text'] ?? '';
        
        if (empty($text)) {
            http_response_code(400);
            echo json_encode(['error' => 'Text parameter is required']);
            exit;
        }
        
        if (mb_strlen($text) > 10000) {
            http_response_code(400);
            echo json_encode(['error' => 'Text too long. Maximum 10,000 characters.']);
            exit;
        }
        
        // Run detection
        $result = runDetection($text);
        echo json_encode($result);
        break;
        
    case '/api/stats':
        if ($method !== 'GET') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit;
        }
        
        authenticate();
        
        // Return API usage stats
        $stats = getAPIStats($clientIP);
        echo json_encode($stats);
        break;
        
    default:
        http_response_code(404);
        echo json_encode(['error' => 'Endpoint not found']);
}

function runDetection($text) {
    $tmpDir = sys_get_temp_dir();
    $tmpPath = tempnam($tmpDir, 'api_det_');
    file_put_contents($tmpPath, $text);
    
    $detectorPath = __DIR__ . DIRECTORY_SEPARATOR . 'ml' . DIRECTORY_SEPARATOR . 'detector.py';
    $pythonCmds = ["py", "python3", "python"];
    
    $result = [
        'success' => false,
        'ai_probability' => 0.0,
        'human_probability' => 1.0,
        'classification' => 'unknown',
        'confidence' => 'low',
        'word_count' => str_word_count($text),
        'processing_time' => 0
    ];
    
    $startTime = microtime(true);
    
    if (file_exists($detectorPath)) {
        foreach ($pythonCmds as $py) {
            $cmd = "$py " . escapeshellarg($detectorPath) . " --path " . escapeshellarg($tmpPath) . " --type text";
            $output = [];
            $returnCode = 0;
            exec($cmd . " 2>&1", $output, $returnCode);
            
            if ($returnCode === 0 && !empty($output)) {
                $lines = array_filter(array_map('trim', $output));
                $last = end($lines);
                $data = json_decode($last, true);
                
                if (json_last_error() === JSON_ERROR_NONE && isset($data['score'])) {
                    $score = floatval($data['score']);
                    $result = [
                        'success' => true,
                        'ai_probability' => $score,
                        'human_probability' => 1.0 - $score,
                        'classification' => $score > 0.7 ? 'AI-generated' : ($score > 0.5 ? 'Possibly AI' : 'Human-like'),
                        'confidence' => $score > 0.8 || $score < 0.2 ? 'high' : ($score > 0.6 || $score < 0.4 ? 'medium' : 'low'),
                        'word_count' => str_word_count($text),
                        'character_count' => mb_strlen($text),
                        'processing_time' => round((microtime(true) - $startTime) * 1000, 2) . 'ms',
                        'model_version' => $data['model_version'] ?? 'v1.0'
                    ];
                    break;
                }
            }
        }
    }
    
    @unlink($tmpPath);
    return $result;
}

function getAPIStats($ip) {
    global $conn;
    
    $stmt = $conn->prepare("SELECT COUNT(*) as total_requests FROM api_requests WHERE ip_address = ?");
    $stmt->bind_param("s", $ip);
    $stmt->execute();
    $totalRequests = $stmt->get_result()->fetch_assoc()['total_requests'];
    $stmt->close();
    
    $stmt = $conn->prepare("SELECT COUNT(*) as recent_requests FROM api_requests WHERE ip_address = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $stmt->bind_param("s", $ip);
    $stmt->execute();
    $recentRequests = $stmt->get_result()->fetch_assoc()['recent_requests'];
    $stmt->close();
    
    return [
        'total_requests' => $totalRequests,
        'requests_last_hour' => $recentRequests,
        'rate_limit' => '100 requests per hour',
        'remaining_requests' => max(0, 100 - $recentRequests)
    ];
}
?>