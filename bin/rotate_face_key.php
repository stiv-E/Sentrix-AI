<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'FaceRecognitionService.php';

$oldEncodedKey = trim(getenv('FACE_TEMPLATE_ENCRYPTION_KEY') ?: '');
$newEncodedKey = trim(getenv('FACE_TEMPLATE_ENCRYPTION_KEY_NEW') ?: '');
$oldKey = base64_decode($oldEncodedKey, true);
$newKey = base64_decode($newEncodedKey, true);
if (
    !is_string($oldKey)
    || strlen($oldKey) !== 32
    || !is_string($newKey)
    || strlen($newKey) !== 32
    || hash_equals($oldKey, $newKey)
) {
    fwrite(STDERR, "Both face encryption keys must be distinct base64 values for 32 random bytes.\n");
    exit(2);
}

$pdo = null;
try {
    $pdo = sentrixDatabase();
    $pdo->beginTransaction();
    $profiles = SentrixDatabase::fetchAll(
        $pdo,
        'SELECT id, encrypted_embedding, embedding_nonce, embedding_tag
         FROM face_profiles ORDER BY id FOR UPDATE'
    );

    foreach ($profiles as $profile) {
        $embedding = sentrixDecryptFaceEmbedding(
            (string) $profile['encrypted_embedding'],
            (string) $profile['embedding_nonce'],
            (string) $profile['embedding_tag']
        );
        putenv('FACE_TEMPLATE_ENCRYPTION_KEY=' . $newEncodedKey);
        $encrypted = sentrixEncryptFaceEmbedding($embedding);
        putenv('FACE_TEMPLATE_ENCRYPTION_KEY=' . $oldEncodedKey);
        SentrixDatabase::prepare(
            $pdo,
            'UPDATE face_profiles
             SET encrypted_embedding = ?, embedding_nonce = ?, embedding_tag = ?
             WHERE id = ?',
            [
                $encrypted['ciphertext'],
                $encrypted['nonce'],
                $encrypted['tag'],
                (int) $profile['id'],
            ]
        );
    }

    $pdo->commit();
    fwrite(STDOUT, 'Re-encrypted ' . count($profiles) . " face templates. Promote the new key in configuration before resuming web/worker traffic.\n");
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Face template key rotation failed (' . get_class($exception) . "). No partial database changes were committed.\n");
    exit(1);
} finally {
    if ($oldEncodedKey !== '') {
        putenv('FACE_TEMPLATE_ENCRYPTION_KEY=' . $oldEncodedKey);
    }
}
