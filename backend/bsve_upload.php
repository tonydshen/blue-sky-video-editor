<?php
/**
 * bsve_upload.php - Blue Sky Video Editor upload receiver.
 *
 * The app uploads in steps, so no single request has to carry (or hold in
 * memory) hundreds of megabytes of video:
 *
 *   action=check_user  is this email registered?
 *   action=start       create the job from the profile, titles, captions and
 *                      transitions; returns job_id, token and the video's URL
 *   action=file        one request per file (a clip or the sound track),
 *                      streamed from the phone; fields: job_id, token, kind,
 *                      index, name, and the file itself in the "file" part
 *   action=finish      verify every file arrived, then queue the job
 *
 * The render itself happens in bsve_worker.php, because it takes minutes.
 * The worker only picks up jobs whose status is "queued", so a job that is
 * still uploading (or was abandoned) is never rendered.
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

// --- Steps that continue an existing job (identified by job_id + token). ---
$action = bsve_post('action', 'start');

/** Loads a job that is still uploading; fails unless the token matches. */
function bsve_open_upload_job(string $jobId, string $token): array
{
    if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{16}$/', $jobId)) {
        bsve_fail('Invalid job id.');
    }
    $file = BSVE_WORK_DIR . $jobId . '/job.json';
    $job = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($job)) {
        bsve_fail('Upload not found. Please start again.', 404);
    }
    if (!hash_equals((string) ($job['upload_token'] ?? ''), $token)) {
        bsve_fail('Upload not authorized.', 403);
    }
    if (($job['status'] ?? '') !== 'uploading') {
        bsve_fail('This upload is already complete.', 409);
    }
    return $job;
}

if ($action === 'file' || $action === 'finish') {
    $jobId = bsve_post('job_id');
    $jobDir = BSVE_WORK_DIR . $jobId;

    // post_max_size / upload_max_filesize exceeded: PHP drops the whole body.
    if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        bsve_fail('That file is larger than this server accepts. Try a shorter or smaller video.', 413);
    }

    // One request at a time per job, so the job.json updates never overlap.
    $job = bsve_open_upload_job($jobId, bsve_post('token'));
    $lock = fopen($jobDir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        bsve_fail('Could not lock the upload.', 500);
    }
    $job = bsve_open_upload_job($jobId, bsve_post('token'));   // re-read under the lock

    if ($action === 'file') {
        $kind  = bsve_post('kind');
        $index = (int) bsve_post('index', '0');
        $name  = bsve_post('name', 'file');
        $upload = $_FILES['file'] ?? null;

        if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
            $code = $upload['error'] ?? -1;
            bsve_fail(
                in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'That file is larger than this server accepts. Try a shorter or smaller video.'
                    : "The file did not upload correctly (code {$code}). Please try again.",
                $code === UPLOAD_ERR_INI_SIZE ? 413 : 400
            );
        }
        if ($upload['size'] > BSVE_MAX_FILE_MB * 1024 * 1024) {
            bsve_fail('That file is larger than ' . BSVE_MAX_FILE_MB . ' MB.', 413);
        }

        $srcDir = $jobDir . '/src';
        if ($kind === 'clip' && $index >= 0 && $index < count($job['clips'])) {
            $dest = $srcDir . '/' . sprintf('clip_%02d_', $index) . bsve_safe_name($name);
            if (!move_uploaded_file($upload['tmp_name'], $dest)) {
                bsve_fail("Could not store clip {$index}.", 500);
            }
            $job['clips'][$index]['path'] = $dest;
            $job['clips'][$index]['name'] = $name;
        } elseif ($kind === 'sound' && !empty($job['expect_soundtrack'])) {
            $dest = $srcDir . '/audio_' . bsve_safe_name($name);
            if (!move_uploaded_file($upload['tmp_name'], $dest)) {
                bsve_fail('Could not store the sound track.', 500);
            }
            $job['soundtrack'] = ['path' => $dest, 'name' => $name];
        } else {
            bsve_fail('Unexpected file.');
        }

        bsve_save($job);
        echo json_encode(['ok' => true]);
        exit;
    }

    // action === 'finish': everything announced at "start" must have arrived.
    foreach ($job['clips'] as $i => $clip) {
        if (empty($clip['path']) || !is_file($clip['path'])) {
            bsve_fail('Clip ' . ($i + 1) . ' did not arrive. Please try again.');
        }
    }
    if (!empty($job['expect_soundtrack']) && empty($job['soundtrack'])) {
        bsve_fail('The sound track did not arrive. Please try again.');
    }
    unset($job['upload_token'], $job['expect_soundtrack']);
    $job['status'] = 'queued';
    $job['queued_at'] = date('c');
    bsve_save($job);
    echo json_encode([
        'ok'      => true,
        'job_id'  => $job['job_id'],
        'url'     => bsve_video_url($job),
        'action'  => !empty($job['is_update']) ? 'updated' : 'created',
        'message' => 'Your video is being edited. The link works once editing finishes.',
    ]);
    exit;
}

// --- Profile and registration. ---
// Only registered users can make videos (same bluesky.customers table as Blue
// Sky Post, under this app's own code). The user is found by the email in
// their app profile; anyone else gets a link to the registration page.
// action=check_user only answers "is this user registered?" so the app can
// ask before sending any large files.
$fname = bsve_post('fname');
$lname = bsve_post('lname');
$mname = bsve_post('mname');
$suffix = bsve_post('suffix');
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
    'fname' => $fname, 'mname' => $mname, 'lname' => $lname, 'suffix' => $suffix, 'email' => $email, 'phone' => $phone,
]);

// Registered is not enough: the subscription to this app must be Active (not Unsubscribed or Suspended).
// Checked for both the pre-upload check and the real upload.
if ($customer) {
    try {
        $blocked = bsve_subscription_block(bsve_pdo(), (int) $customer['id']);
    } catch (Throwable $e) {
        error_log('bsve_upload.php: subscription check failed: ' . $e->getMessage());
        bsve_fail("We couldn't check your subscription right now. Please try again later.", 500);
    }
    if ($blocked !== null) {
        echo json_encode(['ok' => false, 'registered' => true, 'subscription' => 'inactive', 'error' => $blocked]);
        exit;
    }
}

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
$mname = (string) ($customer['middle_name'] ?? '');
$lname = $customer['last_name'];
$suffix = (string) ($customer['suffix'] ?? '');
$userDir = bsve_user_dir_name($customer);

// --- action=start: create the job. The files follow, one request each. ---
$clipCount = (int) bsve_post('clip_count', '0');
if ($clipCount < 1) {
    bsve_fail('Add at least one video clip.');
}
if ($clipCount > BSVE_MAX_CLIPS) {
    bsve_fail('Too many clips. The limit is ' . BSVE_MAX_CLIPS . '.');
}

// The job directory lives under BSVE_WORK_DIR, outside the web root: it holds
// the raw uploads and job.json (name, email, phone, IP), none of which may be
// served over HTTP. Only the finished MP4 is published, by the worker.
$jobId  = date('Ymd-His') . '-' . bin2hex(random_bytes(8));
$jobDir = BSVE_WORK_DIR . $jobId;
if (!mkdir($jobDir . '/src', 0750, true) && !is_dir($jobDir . '/src')) {
    bsve_fail('Could not create the job directory on the server.', 500);
}

$clips = [];
for ($i = 0; $i < $clipCount; $i++) {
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
        'index'            => $i,
        'name'             => bsve_cut(bsve_post("clip_name_{$i}"), 150),
        'transition_after' => $transitionAfter,
        'path'             => null,   // set when the file arrives
        'text'             => bsve_cut(bsve_post("clip_text_{$i}"), 200),
        'position'         => $position,
        'duration_sec'     => 0.0,    // measured by the worker
    ];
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

$uploadToken = bin2hex(random_bytes(16));

// --- The job record. Status stays "uploading" until action=finish. ---
$job = [
    'job_id'         => $jobId,
    'customer_id'    => (int) $customer['id'],
    'user_dir'       => $userDir,
    'project_folder' => $project['folder'],
    'is_update'      => $project['is_update'],
    'status'         => 'uploading',
    'upload_token'   => $uploadToken,
    'created_at'     => date('c'),
    'project_title'  => $projectTitle,
    'transition'     => in_array(bsve_post('transition'), BSVE_TRANSITIONS, true) ? bsve_post('transition') : 'wipeleft',
    'description'    => bsve_cut(bsve_post('project_description'), 1000),
    'clips'          => $clips,
    'expect_soundtrack' => bsve_post('has_soundtrack') === '1',
    'soundtrack'     => null,
    'cover'          => [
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
        'mname' => $mname,
        'lname' => $lname,
        'suffix' => $suffix,
        'display_name' => bsve_display_name($customer),
        'email' => $email,
        'phone' => $phone,
    ],
    'client_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
];

if ($job['cover']['title'] === '') {
    $job['cover']['title'] = $job['project_title'] !== '' ? $job['project_title'] : 'My Video';
}

bsve_save($job);

echo json_encode([
    'ok'     => true,
    'job_id' => $jobId,
    'token'  => $uploadToken,
    'url'    => bsve_video_url($job),
    'action' => $project['is_update'] ? 'updated' : 'created',
]);
