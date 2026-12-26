<?php

declare(strict_types=1);

function sentrixParseCaptureTimestamp(?string $capturedAt): ?string
{
    if ($capturedAt === null || $capturedAt === '') {
        return null;
    }
    if (!preg_match(
        '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',
        $capturedAt
    )) {
        throw new InvalidArgumentException('The capture timestamp must be ISO 8601 with a timezone.');
    }

    try {
        $parsed = new DateTimeImmutable($capturedAt);
    } catch (Exception $exception) {
        throw new InvalidArgumentException('The capture timestamp is invalid.', 0, $exception);
    }

    $captureTime = $parsed->getTimestamp();
    if ($captureTime < time() - 86400 || $captureTime > time() + 300) {
        throw new InvalidArgumentException('The capture timestamp is outside the accepted time window.');
    }
    return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
