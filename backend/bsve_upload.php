<?php
/**
 * bsve_upload.php - Blue Sky Video Editor upload receiver.
 *
 * Accepts the clips, captions, transition, sound track, cover and ending from
 * the mobile app, writes them into a job directory, and queues the job. The
 * render itself happens in bsve_worker.php, because it takes minutes; the app
 * gets an immediate acknowledgement and the finished link arrives by email.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json');

require_once __DIR__ . '/bsve_config.php';
require_once __DIR__ . '/bsve_lib.php';

function bsve_fail(string $message, int $status = 400): never
{
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

/** Strip anything that isn't a safe filename character. */
function bsve_safe_name(string $name): string
{
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? 'file';
    return substr(ltrim($name, '.'), 0, 100) ?: 'file';
}

function bsve_post(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    bsve_fail('POST required.', 405);
}

// --- Profile and registration. ---
// Only registered users can make videos (same bluesky.customers table as Blue
// Sky Post, under this app's own code). The user is found by the email in
// their app profile; anyone else gets a link to the registration page.
// action=check_user only answers "is this user registered?" so the app can
// ask before sending any large files.
$fname = bsve_post('fname');
$lname = bsve_post('lname');
$email = trim(bsve_post('email'));
$phone = bsve_post('phone');

if ($fname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    bsve_fail('A first name and a valid email address are required.');
}

try {
    $customer = bsve_find_customer(bsve_pdo(), $email);
} catch (Throwable $e) {
    error_log('bsve_upload.php: customer lookup failed: ' . $e->getMessage());
    bsve_fail("We couldn't check your registration right now. Please try again later.", 500);
}

$registerLink = BSVE_REGISTER_URL . '?' . http_build_query([
    'fname' => $fname, 'lname' => $lname, 'email' => $email, 'phone' => $phone,
]);

if (bsve_post('action', 'upload') === 'check_user') {
    echo json_encode(['ok' => true, 'registered' => (bool) $customer, 'register_url' => $registerLink]);
    exit;
}
if (!$customer) {
    echo json_encode([
        'ok'           => false,
        'registered'   => false,
        'register_url' => $registerLink,
        'error'        => "Please register before making a video. No Blue Sky Video Editor account uses the email \"{$email}\".",
    ]);
    exit;
}
// Videos and records use the registered name.
$fname = $customer['first_name'];
$lname = $customer['last_name'];
$userDir = bsve_user_dir_name($customer);

// --- Clips. ---
$clipCount = (int) bsve_post('clip_count', '0');
if ($clipCount < 1) {
    bsve_fail('Add at least one video clip.');
}
if ($clipCount > BSVE_MAX_CLIPS) {
    bsve_fail('Too many clips. The limit is ' . BSVE_MAX_CLIPS . '.');
}

// --- Create the job directory. ---
// This lives under BSVE_WORK_DIR, outside the web root: it holds the raw
// uploads and job.json (name, email, phone, IP), none of which may be served
// over HTTP. Only the finished MP4 is published, by the worker.
$jobId  = date('Ymd-His') . '-' . bin2hex(random_bytes(8));
$jobDir = BSVE_WORK_DIR . $jobId;
$srcDir = $jobDir . '/src';

if (!mkdir($srcDir, 0750, true) && !is_dir($srcDir)) {
    bsve_fail('Could not create the job directory on the server.', 500);
}

$maxBytes = BSVE_MAX_FILE_MB * 1024 * 1024;

$clips = [];
for ($i = 0; $i < $clipCount; $i++) {
    $field = "clip_{$i}";
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        bsve_fail("Clip {$i} did not upload correctly.");
    }
    if ($_FILES[$field]['size'] > $maxBytes) {
        bsve_fail("Clip {$i} is larger than " . BSVE_MAX_FILE_MB . ' MB.');
    }

    $dest = $srcDir . '/' . sprintf('clip_%02d_', $i) . bsve_safe_name($_FILES[$field]['name']);
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], $dest)) {
        bsve_fail("Could not store clip {$i}.", 500);
    }

    $position = bsve_post("clip_pos_{$i}", 'bottom');
    if (!in_array($position, ['top', 'bottom', 'left', 'right'], true)) {
        $position = 'bottom';
    }

    // The user's transition into the NEXT clip; empty = the default style.
    $transitionAfter = bsve_post("clip_transition_{$i}");
    if (!in_array($transitionAfter, BSVE_TRANSITIONS, true)) {
        $transitionAfter = '';
    }

    $clips[] = [
        'index'        => $i,
        'transition_after' => $transitionAfter,
        'path'         => $dest,
        'text'         => bsve_cut(bsve_post("clip_text_{$i}"), 200),
        'position'     => $position,
        'duration_sec' => 0.0,   // measured by the worker
    ];
}

// --- Optional sound track: music, a song, or a recording. ---
$soundtrack = null;
if (isset($_FILES['soundtrack']) && $_FILES['soundtrack']['error'] === UPLOAD_ERR_OK) {
    if ($_FILES['soundtrack']['size'] > $maxBytes) {
        bsve_fail('The sound track is larger than ' . BSVE_MAX_FILE_MB . ' MB.');
    }
    $dest = $srcDir . '/audio_' . bsve_safe_name($_FILES['soundtrack']['name']);
    if (!move_uploaded_file($_FILES['soundtrack']['tmp_name'], $dest)) {
        bsve_fail('Could not store the sound track.', 500);
    }
    $soundtrack = ['path' => $dest, 'name' => $_FILES['soundtrack']['name']];
}

// --- Find or create the project. ---
// A title that matches one of this user's projects updates it (same folder,
// same link); any other title starts a new project.
$projectTitle = bsve_cut(bsve_post('project_title'), 100);
try {
    $project = bsve_claim_project($userDir, $projectTitle !== '' ? $projectTitle : 'My Video');
} catch (Throwable $e) {
    error_log('bsve_upload.php: project lookup failed: ' . $e->getMessage());
    bsve_fail('Could not save your project. Please try again.', 500);
}

// --- The job record the worker will pick up. ---
$job = [
    'job_id'        => $jobId,
    'customer_id'   => (int) $customer['id'],
    'user_dir'      => $userDir,
    'project_folder' => $project['folder'],
    'is_update'     => $project['is_update'],
    'status'        => 'queued',
    'created_at'    => date('c'),
    'project_title' => $projectTitle,
    'transition'    => in_array(bsve_post('transition'), BSVE_TRANSITIONS, true) ? bsve_post('transition') : 'wipeleft',
    'description'   => bsve_cut(bsve_post('project_description'), 1000),
    'clips'         => $clips,
    'soundtrack'    => $soundtrack,
    'cover'         => [
        'title'    => bsve_cut(bsve_post('cover_title'), 100),
        'subtitle' => bsve_cut(bsve_post('cover_subtitle'), 120),
    ],
    'ending' => [
        'message'    => bsve_cut(bsve_post('ending_message', 'Thanks for watching!'), 120),
        'credits'    => bsve_cut(bsve_post('ending_credits'), 120),
        'copyright'  => bsve_cut(bsve_post('ending_copyright'), 120),
        'disclaimer' => bsve_cut(bsve_post('ending_disclaimer'), 200),
    ],
    'profile' => [
        'fname' => $fname,
        'lname' => $lname,
        'email' => $email,
        'phone' => $phone,
    ],
    'client_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
];

if ($job['cover']['title'] === '') {
    $job['cover']['title'] = $job['project_title'] !== '' ? $job['project_title'] : 'My Video';
}

file_put_contents(
    $jobDir . '/job.json',
    json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);

echo json_encode([
    'ok'      => true,
    'job_id'  => $jobId,
    'url'     => bsve_video_url($job),
    'action'  => $project['is_update'] ? 'updated' : 'created',
    'message' => 'Your video is being edited. The link works once editing finishes.',
]);
