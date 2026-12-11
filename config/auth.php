<?php

declare(strict_types=1);

function sentrixStartSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('SENTRIX_SESSION');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function sentrixCsrfToken(): string
{
    sentrixStartSession();
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function sentrixVerifyCsrfToken(?string $token): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? null;
    return is_string($token)
        && is_string($sessionToken)
        && hash_equals($sessionToken, $token);
}

function sentrixAuthenticatedUser(PDO $pdo): ?array
{
    sentrixStartSession();
    $userId = $_SESSION['user_id'] ?? null;
    if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
        return null;
    }

    $user = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT id, name, email, role, status
         FROM users
         WHERE id = ? AND status = 'active' AND deleted_at IS NULL",
        [(int) $userId]
    );

    if ($user === null) {
        $_SESSION = [];
        session_regenerate_id(true);
        return null;
    }

    $_SESSION['last_activity'] = time();
    return $user;
}

function sentrixRequireAuthentication(?PDO $pdo): array
{
    sentrixStartSession();
    if ($pdo instanceof PDO) {
        $lastActivity = $_SESSION['last_activity'] ?? null;
        if (is_int($lastActivity) && time() - $lastActivity > 1800) {
            $_SESSION = [];
            session_regenerate_id(true);
        }

        $user = sentrixAuthenticatedUser($pdo);
        if ($user !== null) {
            return $user;
        }
    }

    header('Location: login.php');
    exit;
}

function sentrixCanManageUsers(array $user): bool
{
    return in_array($user['role'] ?? '', ['owner', 'system_admin'], true);
}

function sentrixCanManageSettings(array $user): bool
{
    return in_array($user['role'] ?? '', ['owner', 'system_admin'], true);
}

function sentrixPropertyScope(array $user, string $alias = 'p'): array
{
    $userId = (int) ($user['id'] ?? 0);
    if (($user['role'] ?? '') === 'system_admin') {
        return ["{$alias}.data_source = 'live'", []];
    }

    if (($user['role'] ?? '') === 'owner') {
        return [
            "({$alias}.data_source = 'live' AND ({$alias}.owner_user_id = ? OR EXISTS (
                SELECT 1
                FROM property_members scoped_member
                WHERE scoped_member.property_id = {$alias}.id
                    AND scoped_member.user_id = ?
                    AND scoped_member.accepted_at IS NOT NULL
            )))",
            [$userId, $userId],
        ];
    }

    return [
        "({$alias}.data_source = 'live' AND EXISTS (
            SELECT 1
            FROM property_members scoped_member
            WHERE scoped_member.property_id = {$alias}.id
                AND scoped_member.user_id = ?
                AND scoped_member.accepted_at IS NOT NULL
        ))",
        [$userId],
    ];
}

function sentrixCanManageProperty(PDO $pdo, array $user, int $propertyId): bool
{
    if (($user['role'] ?? '') === 'system_admin') {
        return SentrixDatabase::fetchOne(
            $pdo,
            "SELECT id FROM properties WHERE id = ? AND deleted_at IS NULL AND data_source = 'live'",
            [$propertyId]
        ) !== null;
    }

    $membership = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT p.owner_user_id, pm.permission_level
         FROM properties p
         LEFT JOIN property_members pm
            ON pm.property_id = p.id AND pm.user_id = ? AND pm.accepted_at IS NOT NULL
         WHERE p.id = ? AND p.deleted_at IS NULL AND p.data_source = 'live'
            AND (p.owner_user_id = ? OR pm.user_id = ?)",
        [(int) $user['id'], $propertyId, (int) $user['id'], (int) $user['id']]
    );

    if ($membership === null) {
        return false;
    }

    if (($user['role'] ?? '') === 'owner' && (int) $membership['owner_user_id'] === (int) $user['id']) {
        return true;
    }

    return in_array($membership['permission_level'] ?? '', ['owner', 'manager'], true);
}

function sentrixCanReviewProperty(PDO $pdo, array $user, int $propertyId): bool
{
    if (($user['role'] ?? '') === 'system_admin') {
        return SentrixDatabase::fetchOne(
            $pdo,
            "SELECT id FROM properties WHERE id = ? AND deleted_at IS NULL AND data_source = 'live'",
            [$propertyId]
        ) !== null;
    }

    $membership = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT p.owner_user_id, pm.permission_level
         FROM properties p
         LEFT JOIN property_members pm
            ON pm.property_id = p.id AND pm.user_id = ? AND pm.accepted_at IS NOT NULL
         WHERE p.id = ? AND p.deleted_at IS NULL AND p.data_source = 'live'
            AND (p.owner_user_id = ? OR pm.user_id = ?)",
        [(int) $user['id'], $propertyId, (int) $user['id'], (int) $user['id']]
    );
    if ($membership === null) {
        return false;
    }

    if (($user['role'] ?? '') === 'owner' && (int) $membership['owner_user_id'] === (int) $user['id']) {
        return true;
    }

    return in_array($membership['permission_level'] ?? '', ['owner', 'manager', 'operator'], true);
}

function sentrixManagedProperties(PDO $pdo, array $user): array
{
    if (($user['role'] ?? '') === 'system_admin') {
        return SentrixDatabase::fetchAll(
            $pdo,
            "SELECT id, name FROM properties WHERE deleted_at IS NULL AND data_source = 'live' ORDER BY name"
        );
    }

    return SentrixDatabase::fetchAll(
        $pdo,
        "SELECT DISTINCT p.id, p.name
         FROM properties p
         LEFT JOIN property_members pm
            ON pm.property_id = p.id AND pm.user_id = ? AND pm.accepted_at IS NOT NULL
         WHERE p.deleted_at IS NULL AND p.data_source = 'live'
            AND (p.owner_user_id = ? OR pm.permission_level IN ('owner', 'manager'))
         ORDER BY p.name",
        [(int) $user['id'], (int) $user['id']]
    );
}
