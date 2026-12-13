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
require_once __DIR__ . "/bsve_lib.php";   // name helpers (display name, same-name number)
$appCode = BSVE_APP_CODE; // Blue Sky Video Editor
$docRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '/var/www/html';
$dbConfigPath = BSVE_DB_CONFIG;

// field => [label, max length, required]
$fields = [
    'first_name'  => ['First name', 50, true],
    'middle_name' => ['Middle name', 50, false],
    'last_name'   => ['Last name', 50, true],
    'suffix'      => ['Suffix (Sr., Jr., I, II, III ...)', 20, false],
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
$values['middle_name'] = $_GET['mname'] ?? '';
$values['last_name']  = $_GET['lname'] ?? '';
$values['suffix']     = $_GET['suffix'] ?? '';
$values['email']      = $_GET['email'] ?? '';
$values['phone']      = $_GET['phone'] ?? '';

$errors = [];
$done = null; // 'registered' | 'exists'
$shownName = '';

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
            // middle_name, suffix and name_seq exist only after customers_name_columns.sql has been run.
            $have = bsve_name_cols($pdo);
            $row = $values;
            foreach (['middle_name', 'suffix'] as $optional) {
                if (!isset($have[$optional])) {
                    unset($row[$optional]);
                }
            }
            $row['app_code'] = $appCode;
            $pdo->beginTransaction();
            try {
                if (isset($have['middle_name'], $have['suffix'], $have['name_seq'])) {
                    // Same name as an earlier customer of this app? Add a two-digit number to tell them apart.
                    $seq = bsve_next_name_seq($pdo, $values['first_name'], $values['middle_name'], $values['last_name'], $values['suffix']);
                    if ($seq === false) {
                        throw new RuntimeException('Too many customers share that exact name. Please add a middle name or suffix.');
                    }
                    $row['name_seq'] = $seq;
                }
                foreach (['middle_name', 'suffix'] as $optional) {
                    if (array_key_exists($optional, $row) && $row[$optional] === '') {
                        $row[$optional] = null;
                    }
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO customers (" . implode(', ', array_keys($row)) . ") VALUES (" .
                    implode(', ', array_fill(0, count($row), '?')) . ")"
                );
                $stmt->execute(array_values($row));
                bsve_start_subscription($pdo, (int) $pdo->lastInsertId());
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            $shownName = bsve_display_name($values + ['name_seq' => $row['name_seq'] ?? null]);
            $done = 'registered';
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') { // duplicate (email, app_code)
                $done = 'exists';
            } else {
                error_log("bsve_register.php: " . $e->getMessage());
                $errors[] = "Sorry, we couldn't register you right now. Please try again later.";
            }
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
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
        .hint { font-size: 12px; color: #888; }
        .footer { font-size: 12px; color: #888; text-align: center; margin-top: 20px; }
    </style>
</head>
<body>
<div class="card">
<?php if ($done === 'registered'): ?>
    <h1>You're registered</h1>
    <p class="ok">Thank you, <?= h($values['first_name']) ?>. You are registered as <b><?= h($shownName) ?></b>. Go back to the Blue Sky Video Editor app and tap <b>Done — make my video</b> again.</p>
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
                <?= $key === 'suffix' ? 'list="suffixes"' : '' ?>
                <?= $key === 'email' ? 'type="email" autocomplete="email"' : ($key === 'phone' ? 'type="tel" autocomplete="tel"' : 'type="text"') ?>
                <?= $required ? 'required' : '' ?>>
        <?php endforeach; ?>
        <datalist id="suffixes"><?php foreach (['Sr.', 'Jr.', 'I', 'II', 'III', 'IV', 'V'] as $x) echo '<option value="' . h($x) . '">'; ?></datalist>
        <p class="hint">Middle name and suffix help tell apart customers who share a common name.</p>
        <div class="hp" aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>
        <button type="submit">Register</button>
    </form>
<?php endif; ?>
    <div class="footer">Data Communications Lab - Blue Sky Video Editor</div>
</div>
</body>
</html>
