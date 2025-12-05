<?php
// process_ai_verification.php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Forbidden");
}

if (!isset($argv[1])) {
    exit("Usage: php process_ai_verification.php <job_id>\n");
}

$jobId = $argv[1];
require_once __DIR__ . "/db.php";

try {
    // Get job details
    $stmt = $conn->prepare("SELECT * FROM ai_jobs WHERE job_id = ? AND status = 'queued'");
    $stmt->bind_param("s", $jobId);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        exit("Job not found or already processed\n");
    }
    
    $job = $result->fetch_assoc();
    $username = $job['username'];
    $filename = $job['filename'];
    $fileType = $job['file_type'];
    
    // Update job status to processing
    $conn->prepare("UPDATE ai_jobs SET status = 'processing', started_at = NOW() WHERE job_id = ?")
         ->execute([$jobId]);
    
    // Update upload status
    $conn->prepare("UPDATE uploads SET status = 'processing' WHERE username = ? AND filename = ?")
         ->execute([$username, $filename]);
    
    // Simulate AI processing (5-15 seconds)
    $processingTime = rand(5, 15);
    sleep($processingTime);
    
    // Simulate AI results
    $results = [
        ['status' => 'ai_verified', 'label' => 'Authentic', 'score' => 0.92, 'message' => 'File verified as authentic'],
        ['status' => 'ai_detected_real', 'label' => 'Real', 'score' => 0.87, 'message' => 'AI detected real content'],
        ['status' => 'ai_detected_fake', 'label' => 'Potential Fake', 'score' => 0.65, 'message' => 'Potential fake detected'],
        ['status' => 'ai_rejected', 'label' => 'Rejected', 'score' => 0.35, 'message' => 'Content rejected by AI']
    ];
    
    $result = $results[array_rand($results)];
    
    // Update database with results
    $conn->prepare("UPDATE uploads SET status = ? WHERE username = ? AND filename = ?")
         ->execute([$result['status'], $username, $filename]);
    
    // Record detection
    add_detection($username, $filename, $fileType, $result['label'], $result['score']);
    
    // Update AI job
    $conn->prepare("UPDATE ai_jobs SET status = 'completed', result = ?, completed_at = NOW() WHERE job_id = ?")
         ->execute([json_encode($result), $jobId]);
    
    // Add notification
    add_notification($username, "AI verification completed for {$filename}: {$result['message']}");
    
    echo "AI verification completed for job {$jobId}\n";
    
} catch (Exception $e) {
    error_log("AI verification error: " . $e->getMessage());
    
    if (isset($conn, $username, $filename)) {
        $conn->prepare("UPDATE ai_jobs SET status = 'failed', error_message = ? WHERE job_id = ?")
             ->execute([$e->getMessage(), $jobId]);
        
        $conn->prepare("UPDATE uploads SET status = 'failed' WHERE username = ? AND filename = ?")
             ->execute([$username, $filename]);
        
        add_notification($username, "AI verification failed for {$filename}");
    }
    
    exit("Error: " . $e->getMessage() . "\n");
}
?>