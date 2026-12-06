<?php
declare(strict_types=1);

/**
 * Guest requests are tied directly to a class code; no guest-link token is used.
 * The legacy link_id column is retained for installations that already have
 * the previous table schema. New requests store 0 in that unused column.
 */
function ensure_guest_tables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS class_guest_requests (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        class_id BIGINT UNSIGNED NOT NULL,
        link_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        guest_name VARCHAR(100) NOT NULL,
        guest_key_hash CHAR(64) NOT NULL,
        status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        requested_at DATETIME NOT NULL,
        decided_at DATETIME NULL,
        decided_by BIGINT UNSIGNED NULL,
        UNIQUE KEY uq_guest_key_hash (guest_key_hash),
        KEY idx_guest_class_status (class_id, status, requested_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    foreach (['can_audio','can_video','can_screen_share','can_media'] as $column) {
        try { $pdo->exec('ALTER TABLE class_guest_requests ADD COLUMN '.$column.' TINYINT(1) NOT NULL DEFAULT 0'); } catch (Throwable $e) {}
    }

    try { $pdo->exec('ALTER TABLE class_guest_requests ADD COLUMN permissions_updated_at DATETIME NULL'); } catch (Throwable $e) {}
    try { $pdo->exec('ALTER TABLE class_guest_requests ADD COLUMN permission_version BIGINT UNSIGNED NOT NULL DEFAULT 1'); } catch (Throwable $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS class_guest_messages (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        class_id BIGINT UNSIGNED NOT NULL,
        request_id BIGINT UNSIGNED NOT NULL,
        guest_name VARCHAR(100) NOT NULL,
        message VARCHAR(1000) NOT NULL,
        created_at DATETIME NOT NULL,
        KEY idx_guest_messages_class (class_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function current_guest_request(PDO $pdo, int $classId): ?array
{
    $requestId = (int)($_SESSION['guest_request_id'] ?? 0);
    $sessionClassId = (int)($_SESSION['guest_class_id'] ?? 0);
    $guestKey = (string)($_SESSION['guest_key'] ?? '');
    if ($requestId < 1 || $sessionClassId !== $classId || strlen($guestKey) !== 64) return null;

    $q = $pdo->prepare("SELECT r.*,c.room_code,c.status AS class_status,c.expires_at
                        FROM class_guest_requests r
                        JOIN classes c ON c.id=r.class_id
                        WHERE r.id=? AND r.class_id=? AND r.guest_key_hash=? LIMIT 1");
    $q->execute([$requestId, $classId, hash('sha256', $guestKey)]);
    $row = $q->fetch();
    if (!$row || $row['status'] !== 'approved') return null;
    if (!in_array($row['class_status'], ['scheduled','active'], true)) return null;
    if ($row['expires_at'] !== null && strtotime((string)$row['expires_at']) <= time()) return null;
    return $row;
}
