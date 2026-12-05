<?php
/**
 * bsve_status.php - Blue Sky Video Editor job status.
 *
 * GET ?job=<job id>  ->  {"ok":true,"status":"queued|rendering|done|failed","url":"..."}
 *
 * Returns the status and, once done, the public video URL. Nothing else from
 * job.json (name, email, phone, IP, clip paths) is ever exposed here.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json');
header('Cache-Control: no-store');

require_once __DIR__ . '/bsve_config.php';
require_once __DIR__ . '/bsve_lib.php';

// Job ids look like 20261205-013048-d8a87ecf90f9ab9e. Reject anything else so
// the value can never walk out of the work directory.
$jobId = $_GET['job'] ?? '';
if (!is_string($jobId) || !preg_match('/^\d{8}-\d{6}-[0-9a-f]{16}$/', $jobId)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid job id.']);
    exit;
}

$file = BSVE_WORK_DIR . $jobId . '/job.json';
$job = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
if (!is_array($job)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Job not found.']);
    exit;
}

$status = in_array($job['status'] ?? '', ['queued', 'rendering', 'done', 'failed'], true)
    ? $job['status'] : 'queued';

$out = ['ok' => true, 'status' => $status];
if ($status === 'done') {
    $out['url'] = bsve_video_url($job);
}
echo json_encode($out);
