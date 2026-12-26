<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'FaceRecognitionService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'AuditLog.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';

sentrixStartSession();

function faceProfileRedirect(string $message, bool $isError = false): never
{
    $_SESSION['face_registry_flash'] = ['message' => $message, 'error' => $isError];
    header('Location: ../index.php?page=faces', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    error_log('SENTRIX face registry database connection failed: ' . $exception->getMessage());
    faceProfileRedirect('Face profiles are temporarily unavailable.', true);
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    http_response_code(401);
    exit('Sign in is required.');
}
if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
    faceProfileRedirect('Your request expired. Refresh the page and try again.', true);
}

$action = (string) ($_POST['action'] ?? '');
try {
    if ($action === 'create') {
        $propertyId = filter_var($_POST['property_id'] ?? null, FILTER_VALIDATE_INT);
        $displayName = trim((string) ($_POST['display_name'] ?? ''));
        if (
            $propertyId === false
            || $propertyId === null
            || !sentrixCanManageProperty($pdo, $currentUser, (int) $propertyId)
        ) {
            http_response_code(403);
            faceProfileRedirect('You cannot manage face profiles for that property.', true);
        }
        if (
            $displayName === ''
            || mb_strlen($displayName) > 120
            || !isset($_POST['consent'])
            || $_POST['consent'] !== '1'
        ) {
            faceProfileRedirect('Enter a name and confirm that the person consented to face enrollment.', true);
        }

        $upload = $_FILES['face_image'] ?? [];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)) {
            faceProfileRedirect('Choose a clear face photo to enroll.', true);
        }
        if ((int) ($upload['size'] ?? 0) < 1 || (int) $upload['size'] > 10 * 1024 * 1024) {
            faceProfileRedirect('The photo must be between 1 byte and 10 MB.', true);
        }

        $embeddingResult = (new FaceRecognitionService())->createEmbedding((string) $upload['tmp_name']);
        if ($embeddingResult['status'] === 'no_face') {
            faceProfileRedirect('No face was found. Choose a clear, front-facing photo.', true);
        }
        if ($embeddingResult['status'] === 'multiple_faces') {
            faceProfileRedirect('More than one face was found. Use a photo containing only the consenting person.', true);
        }
        if ($embeddingResult['status'] !== 'ok') {
            throw new RuntimeException('The face service returned an unsupported result.');
        }

        $encrypted = sentrixEncryptFaceEmbedding($embeddingResult['embedding']);
        SentrixDatabase::prepare(
            $pdo,
            'INSERT INTO face_profiles
                (property_id, display_name, encrypted_embedding, embedding_nonce, embedding_tag,
                 consent_at, enrolled_by)
             VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP, ?)',
            [
                (int) $propertyId,
                $displayName,
                $encrypted['ciphertext'],
                $encrypted['nonce'],
                $encrypted['tag'],
                (int) $currentUser['id'],
            ]
        );
        $profileId = (int) $pdo->lastInsertId();
        sentrixWriteAuditLog(
            $pdo,
            (int) $currentUser['id'],
            (int) $propertyId,
            'face_profile.created',
            'face_profile',
            $profileId
        );
        faceProfileRedirect('Face profile enrolled. The uploaded photo was not retained.');
    }

    if ($action === 'delete') {
        $profileId = filter_var($_POST['profile_id'] ?? null, FILTER_VALIDATE_INT);
        $profile = $profileId
            ? SentrixDatabase::fetchOne(
                $pdo,
                'SELECT id, property_id FROM face_profiles WHERE id = ?',
                [(int) $profileId]
            )
            : null;
        if (
            $profile === null
            || !sentrixCanManageProperty($pdo, $currentUser, (int) $profile['property_id'])
        ) {
            http_response_code(403);
            faceProfileRedirect('You cannot delete that face profile.', true);
        }

        SentrixDatabase::prepare($pdo, 'DELETE FROM face_profiles WHERE id = ?', [(int) $profile['id']]);
        sentrixWriteAuditLog(
            $pdo,
            (int) $currentUser['id'],
            (int) $profile['property_id'],
            'face_profile.deleted',
            'face_profile',
            (int) $profile['id']
        );
        faceProfileRedirect('Face profile and its encrypted template were deleted.');
    }

    faceProfileRedirect('Choose a supported face profile action.', true);
} catch (InvalidArgumentException | LengthException | UnexpectedValueException $exception) {
    faceProfileRedirect($exception->getMessage(), true);
} catch (Throwable $exception) {
    error_log('SENTRIX face profile operation failed: ' . $exception->getMessage());
    faceProfileRedirect('The face profile could not be saved. Check the local face service and database migration.', true);
}
