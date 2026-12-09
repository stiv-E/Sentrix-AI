<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = sentrixDatabase();
    sentrixRequireAuthentication($pdo);
    if (!sentrixCanManageUsers(sentrixAuthenticatedUser($pdo) ?? [])) {
        http_response_code(403);
        exit("Owner access required\n");
    }

    SentrixDatabase::fetchOne($pdo, 'SELECT 1 AS connection_ok');
    echo "Connection successful\n";
} catch (Throwable $exception) {
    http_response_code(503);
    error_log('SENTRIX database test failed: ' . $exception->getMessage());
    echo "Database connection failed\n";
    echo "Verify .env credentials and confirm sentrix_ai was imported.\n";
}
