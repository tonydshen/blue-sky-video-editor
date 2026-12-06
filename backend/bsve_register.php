<?php
// bsve_register.php - Blue Sky Video Editor registration (adds a row to bluesky.customers)
// Created: 11/28/2026
//
// The app links here, with the user's profile prefilled
// (?fname=&lname=&email=&phone=), when test3.php can't find them.
// Served from /var/www/html/scripts/bsve_register.php.

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . "/bsve_config.php";
$appCode = BSVE_APP_CODE; // Blue Sky Video Editor
$docRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '/var/www/html';
$dbConfigPath = BSVE_DB_CONFIG;

// field => [label, max length, required]
$fields = [
    'first_name' => ['First name', 50, true],
    'last_name'  => ['Last name', 50, true],
    'email'      => ['Email', 255, true],
    'phone'      => ['Phone', 30, true],
    'address1'   => ['Address line 1', 100, false],
    'address2'   => ['Address line 2', 100, false],
    'city'       => ['City', 60, false],
    'state'      => ['State / Province', 60, false],
    'country'    => ['Country', 60, false],
    'zip_code'   => ['Zip code', 20, false],
];

$values = array_fill_keys(array_keys($fields), '');
// Prefill from the app's link
$values['first_name'] = $_GET['fname'] ?? '';
$values['last_name']  = $_GET['lname'] ?? '';
$values['email']      = $_GET['email'] ?? '';
$values['phone']      = $_GET['phone'] ?? '';

$errors = [];
$done = null; // 'registered' | 'exists'

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($fields as $key => [$label, $max, $required]) {
        $v = trim(preg_replace('/\s+/u', ' ', (string)($_POST[$key] ?? '')));
        $values[$key] = $v;
        if ($required && $v === '') {
            $errors[] = "$label is required.";
        } elseif (strlen($v) > $max) {
            $errors[] = "$label is too long.";
        }
    }
    if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }
    // Hidden field that people never fill in; bots often do
    if (!empty($_POST['website'])) {
        $errors[] = "Registration failed.";
    }

    if (!$errors) {
        try {
            $c = include $dbConfigPath;
            $pdo = new PDO(
                "mysql:host={$c['host']};dbname={$c['dbname']};charset=utf8mb4",
                $c['user'], $c['pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
            );
            $cols = array_keys($fields);
            $stmt = $pdo->prepare(
                "INSERT INTO customers (" . implode(', ', $cols) . ", app_code) VALUES (" .
                implode(', ', array_fill(0, count($cols), '?')) . ", ?)"
            );
            $params = array_values($values);
            $params[] = $appCode;
            $stmt->execute($params);
            $done = 'registered';
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') { // duplicate (email, app_code)
                $done = 'exists';
            } else {
                error_log("bsve_register.php: " . $e->getMessage());
                $errors[] = "Sorry, we couldn't register you right now. Please try again later.";
            }
        } catch (Throwable $e) {
            error_log("bsve_register.php: " . $e->getMessage());
            $errors[] = "Sorry, we couldn't register you right now. Please try again later.";
        }
    }
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Register - Blue Sky Video Editor</title>
    <style>
        body { font-family: sans-serif; line-height: 1.5; padding: 20px; background: #f4f4f4; margin: 0; }
        .card { max-width: 480px; margin: auto; background: white; padding: 24px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        h1 { color: #007bff; font-size: 24px; margin-top: 0; }
        label { display: block; font-weight: bold; margin: 14px 0 4px; font-size: 14px; }
        label .opt { font-weight: normal; color: #888; }
        input { width: 100%; box-sizing: border-box; padding: 10px; font-size: 16px; border: 1px solid #ccc; border-radius: 6px; }
        button { margin-top: 22px; width: 100%; padding: 12px; font-size: 17px; font-weight: bold; color: white; background: #007bff; border: 0; border-radius: 6px; }
        .errors { background: #fdecea; color: #a12622; padding: 10px 14px; border-radius: 6px; }
        .errors p { margin: 4px 0; }
        .ok { background: #e8f5e9; color: #1e6b2a; padding: 14px; border-radius: 6px; }
        .hp { position: absolute; left: -10000px; }
        .footer { font-size: 12px; color: #888; text-align: center; margin-top: 20px; }
    </style>
</head>
<body>
<div class="card">
<?php if ($done === 'registered'): ?>
    <h1>You're registered</h1>
    <p class="ok">Thank you, <?= h($values['first_name']) ?>. Go back to the Blue Sky Video Editor app and tap <b>Done — make my video</b> again.</p>
    <p>Make sure the email in your app profile is <b><?= h($values['email']) ?></b>.</p>
<?php elseif ($done === 'exists'): ?>
    <h1>Already registered</h1>
    <p class="ok"><b><?= h($values['email']) ?></b> is already registered with Blue Sky Video Editor. Go back to the app and tap <b>Done — make my video</b> again.</p>
    <p>Make sure the email in your app profile is exactly this address.</p>
<?php else: ?>
    <h1>Register for Blue Sky Video Editor</h1>
    <p>Register once to make videos. Use the same email as in your app profile.</p>
    <?php if ($errors): ?>
        <div class="errors"><?php foreach ($errors as $e) echo '<p>' . h($e) . '</p>'; ?></div>
    <?php endif; ?>
    <form method="post" action="">
        <?php foreach ($fields as $key => [$label, $max, $required]): ?>
            <label for="<?= $key ?>"><?= h($label) ?><?= $required ? '' : ' <span class="opt">(optional)</span>' ?></label>
            <input id="<?= $key ?>" name="<?= $key ?>" value="<?= h($values[$key]) ?>" maxlength="<?= $max ?>"
                <?= $key === 'email' ? 'type="email" autocomplete="email"' : ($key === 'phone' ? 'type="tel" autocomplete="tel"' : 'type="text"') ?>
                <?= $required ? 'required' : '' ?>>
        <?php endforeach; ?>
        <div class="hp" aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>
        <button type="submit">Register</button>
    </form>
<?php endif; ?>
    <div class="footer">Data Communications Lab - Blue Sky Video Editor</div>
</div>
</body>
</html>
