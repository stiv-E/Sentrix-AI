<?php

declare(strict_types=1);

function sentrixCreateEvidenceUrl(int $imageId): string
{
    $baseUrl = rtrim(trim(getenv('APP_BASE_URL') ?: ''), '/');
    $signingKey = trim(getenv('EVIDENCE_SIGNING_KEY') ?: '');
    if ($baseUrl === '' || strlen($signingKey) < 32) {
        throw new RuntimeException('Evidence link settings are not configured.');
    }

    $parts = parse_url($baseUrl);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
        throw new RuntimeException('Evidence links require an HTTPS application URL.');
    }

    $expires = time() + 3600;
    $signature = hash_hmac('sha256', $imageId . ':' . $expires, $signingKey);
    return $baseUrl . '/api/evidence.php?image=' . $imageId
        . '&expires=' . $expires . '&signature=' . $signature;
}

function sentrixIsEvidenceSignatureValid(int $imageId, int $expires, string $signature): bool
{
    $signingKey = trim(getenv('EVIDENCE_SIGNING_KEY') ?: '');
    if (strlen($signingKey) < 32 || $expires < time() || $expires > time() + 3600) {
        return false;
    }

    $expected = hash_hmac('sha256', $imageId . ':' . $expires, $signingKey);
    return hash_equals($expected, $signature);
}
