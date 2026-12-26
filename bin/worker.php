<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'BackgroundJobs.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceEventProcessor.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'NotificationService.php';

$once = in_array('--once', $argv, true);
$lastNonceCleanup = 0;

do {
    try {
        $pdo = sentrixDatabase();
        if (time() - $lastNonceCleanup >= 3600) {
            sentrixCleanupDeviceRequestNonces($pdo);
            $lastNonceCleanup = time();
        }
        $job = sentrixClaimBackgroundJob($pdo);
    } catch (Throwable $exception) {
        error_log('SENTRIX worker could not claim a job (' . get_class($exception) . ').');
        if ($once) {
            exit(1);
        }
        sleep(5);
        continue;
    }

    if ($job === null) {
        if ($once) {
            break;
        }
        sleep(1);
        continue;
    }

    try {
        if ($job['job_type'] === 'analyze_device_image') {
            sentrixProcessDeviceImageJob($pdo, $job['payload']);
        } elseif ($job['job_type'] === 'analyze_manual_image') {
            sentrixProcessManualImageJob($pdo, $job['payload']);
        } elseif ($job['job_type'] === 'dispatch_alert') {
            sentrixDispatchAlertJob($pdo, $job['payload']);
        } else {
            throw new UnexpectedValueException('Unsupported background job type.');
        }
        sentrixCompleteBackgroundJob($pdo, (int) $job['id']);
    } catch (Throwable $exception) {
        error_log(
            'SENTRIX worker job ' . (int) $job['id'] . ' failed (' . get_class($exception) . ').'
        );
        $permanentlyFailed = sentrixFailBackgroundJob($pdo, $job, $exception);
        if ($permanentlyFailed && in_array($job['job_type'], ['analyze_device_image', 'analyze_manual_image'], true)) {
            $analysisId = filter_var($job['payload']['analysis_id'] ?? null, FILTER_VALIDATE_INT);
            if ($analysisId !== false && $analysisId !== null) {
                SentrixDatabase::prepare(
                    $pdo,
                    "UPDATE image_analyses
                     SET status = 'failed', processing_error = 'Image analysis failed after retries.',
                         completed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND status <> 'completed'",
                    [(int) $analysisId]
                );
            }
        }
        if ($permanentlyFailed && $job['job_type'] === 'dispatch_alert') {
            $alertId = filter_var($job['payload']['alert_id'] ?? null, FILTER_VALIDATE_INT);
            if ($alertId !== false && $alertId !== null) {
                sentrixUpdateAlertDeliveryStatus($pdo, (int) $alertId);
            }
        }
    }
} while (!$once);
