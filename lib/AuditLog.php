<?php

declare(strict_types=1);

function sentrixWriteAuditLog(
    PDO $pdo,
    ?int $userId,
    ?int $propertyId,
    string $action,
    string $entityType,
    ?int $entityId,
    array $details = []
): void {
    $encodedDetails = json_encode($details, JSON_UNESCAPED_SLASHES);
    if ($encodedDetails === false) {
        throw new RuntimeException('Audit details could not be encoded.');
    }

    SentrixDatabase::prepare(
        $pdo,
        'INSERT INTO audit_logs (user_id, property_id, action, entity_type, entity_id, details)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$userId, $propertyId, $action, $entityType, $entityId, $encodedDetails]
    );
}
