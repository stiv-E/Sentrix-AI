<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'LoginThrottle.php';
sentrixStartSession();

if (isset($_SESSION['user_id'])) {
    try {
        $user = sentrixAuthenticatedUser(sentrixDatabase());
        if ($user !== null) {
            header('Location: index.php');
            exit;
        }
    } catch (Throwable $exception) {
        error_log('SENTRIX login session check failed: ' . $exception->getMessage());
    }
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = 'Your sign-in request expired. Refresh the page and try again.';
    } else {
        $emailInput = trim((string) ($_POST['email'] ?? ''));
        $email = filter_var($emailInput, FILTER_VALIDATE_EMAIL);
        $password = (string) ($_POST['password'] ?? '');

        try {
            $pdo = sentrixDatabase();
            $throttleKeys = sentrixLoginThrottleKeys(
                $emailInput,
                (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
            );
            if (sentrixLoginIsThrottled($pdo, $throttleKeys)) {
                http_response_code(429);
                $error = 'Too many unsuccessful attempts. Wait a few minutes before trying again.';
            } else {
                $user = $email === false ? null : SentrixDatabase::fetchOne(
                    $pdo,
                    "SELECT id, name, email, password_hash, role
                     FROM users
                     WHERE email = ? AND status = 'active' AND deleted_at IS NULL",
                    [$email]
                );

                if ($user !== null && password_verify($password, (string) $user['password_hash'])) {
                    SentrixDatabase::prepare(
                        $pdo,
                        'UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?',
                        [(int) $user['id']]
                    );
                    sentrixClearLoginFailures($pdo, $throttleKeys);
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int) $user['id'];
                    $_SESSION['last_activity'] = time();
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: index.php');
                    exit;
                }

                sentrixRecordLoginFailure($pdo, $throttleKeys);
                $error = 'Email or password is incorrect.';
            }
        } catch (Throwable $exception) {
            error_log('SENTRIX sign-in failed: ' . $exception->getMessage());
            $error = 'Sign-in is temporarily unavailable. Check the database configuration and try again.';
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
    <title>Sign in — SENTRIX AI</title>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-page">
    <main class="auth-card">
        <a class="auth-brand" href="login.php"><span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span><strong>SENTRIX <span>AI</span></strong></a>
        <h1>Welcome back</h1>
        <p>Sign in to your security operations workspace.</p>
        <?php if ($error !== ''): ?><div class="auth-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <form method="post" action="login.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <label class="auth-field"><span>Email</span><input type="email" name="email" autocomplete="username" required value="<?= htmlspecialchars((string) ($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
            <label class="auth-field"><span>Password</span><input type="password" name="password" autocomplete="current-password" required></label>
            <button class="button primary auth-submit" type="submit">Sign in</button>
        </form>
        <a class="auth-setup-link" href="owner_setup.php">Set up the initial owner account</a>
    </main>
    <script src="assets/js/app.js"></script>
</body>
</html>
