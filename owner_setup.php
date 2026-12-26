<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
sentrixStartSession();

$error = '';
$success = false;
$setupToken = trim(getenv('OWNER_SETUP_TOKEN') ?: '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($setupToken === '') {
        $error = 'Owner setup is disabled. Configure OWNER_SETUP_TOKEN on the server first.';
    } elseif (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = 'Your setup request expired. Refresh the page and try again.';
    } elseif (!hash_equals($setupToken, (string) ($_POST['setup_token'] ?? ''))) {
        http_response_code(403);
        $error = 'The setup token is invalid.';
    } else {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = filter_var(trim((string) ($_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $password = (string) ($_POST['password'] ?? '');

        if ($name === '' || strlen($name) > 120 || $email === false || strlen($password) < 12) {
            $error = 'Enter a valid name and email address, and use a password of at least 12 characters.';
        } else {
            $setupLockHeld = false;
            try {
                $pdo = sentrixDatabase();
                $lock = SentrixDatabase::fetchOne(
                    $pdo,
                    'SELECT GET_LOCK(?, 5) AS acquired',
                    ['sentrix_owner_setup']
                );
                if ((int) ($lock['acquired'] ?? 0) !== 1) {
                    throw new RuntimeException('Owner setup is busy. Please retry.');
                }
                $setupLockHeld = true;
                $ownerExists = SentrixDatabase::fetchOne(
                    $pdo,
                    "SELECT id FROM users WHERE role = 'owner' AND deleted_at IS NULL LIMIT 1"
                );

                if ($ownerExists !== null) {
                    http_response_code(409);
                    $error = 'An owner account already exists. Sign in or ask the owner to invite you.';
                } else {
                    SentrixDatabase::prepare(
                        $pdo,
                        "INSERT INTO users (name, email, password_hash, role, status, email_verified_at)
                         VALUES (?, ?, ?, 'owner', 'active', CURRENT_TIMESTAMP)",
                        [$name, $email, password_hash($password, PASSWORD_DEFAULT)]
                    );
                    SentrixDatabase::fetchOne($pdo, 'SELECT RELEASE_LOCK(?) AS released', ['sentrix_owner_setup']);
                    $setupLockHeld = false;
                    unset($_ENV['OWNER_SETUP_TOKEN']);
                    putenv('OWNER_SETUP_TOKEN=');
                    session_regenerate_id(true);
                    $userId = (int) $pdo->lastInsertId();
                    $_SESSION['user_id'] = $userId;
                    $_SESSION['last_activity'] = time();
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: index.php');
                    exit;
                }
            } catch (Throwable $exception) {
                error_log('SENTRIX owner setup failed: ' . $exception->getMessage());
                $error = 'Owner setup could not be completed. Confirm the database schema and server configuration.';
            } finally {
                if ($setupLockHeld && isset($pdo) && $pdo instanceof PDO) {
                    SentrixDatabase::fetchOne($pdo, 'SELECT RELEASE_LOCK(?) AS released', ['sentrix_owner_setup']);
                }
            }
        }
    }
}

$csrfToken = sentrixCsrfToken();
?>
<!doctype html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#08111f">
    <title>Initial owner setup — SENTRIX AI</title>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-page">
    <main class="auth-card">
        <a class="auth-brand" href="login.php"><span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span><strong>SENTRIX <span>AI</span></strong></a>
        <h1>Initial owner setup</h1>
        <p>Create the first owner account using the one-time setup token configured on the server.</p>
        <?php if ($error !== ''): ?><div class="auth-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <form method="post" action="owner_setup.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <label class="auth-field"><span>Setup token</span><input type="password" name="setup_token" autocomplete="off" required></label>
            <label class="auth-field"><span>Name</span><input type="text" name="name" maxlength="120" autocomplete="name" required></label>
            <label class="auth-field"><span>Email</span><input type="email" name="email" autocomplete="email" required></label>
            <label class="auth-field"><span>Password (12 characters minimum)</span><input type="password" name="password" minlength="12" autocomplete="new-password" required></label>
            <button class="button primary auth-submit" type="submit">Create owner account</button>
        </form>
        <a class="auth-setup-link" href="login.php">Back to sign in</a>
    </main>
    <script src="assets/js/app.js"></script>
</body>
</html>
