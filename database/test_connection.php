<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = sentrixDatabase();
    $database = SentrixDatabase::fetchOne(
        $pdo,
        'SELECT DATABASE() AS database_name, VERSION() AS server_version'
    );

    echo "Connection successful\n";
    echo 'Database: ' . ($database['database_name'] ?? 'unknown') . "\n";
    echo 'Server: ' . ($database['server_version'] ?? 'unknown') . "\n";
} catch (Throwable $exception) {
    http_response_code(503);
    error_log('SENTRIX database test failed: ' . $exception->getMessage());
    echo "Database connection failed\n";
    echo "Verify .env credentials and confirm sentrix_ai was imported.\n";
}
