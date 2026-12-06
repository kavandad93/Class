<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/guest.php';
header('Content-Type: application/json; charset=utf-8');

function hand_json(array $data, int $status=200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db();
    ensure_guest_tables($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS class_hand_raises (
        class_id BIGINT UNSIGNED NOT NULL,
        participant_key VARCHAR(80) NOT NULL,
        raised_at DATETIME NOT NULL,
        PRIMARY KEY (class_id, participant_key),
        KEY idx_hand_class_raised (class_id, raised_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $classId = (int)($_POST['class_id'] ?? $_GET['class_id'] ?? 0);
    if ($classId < 1) hand_json(['ok'=>false,'error'=>'کلاس نامعتبر است'], 400);

    $q = $pdo->prepare('SELECT id,teacher_id,status,expires_at FROM classes WHERE id=? LIMIT 1');
    $q->execute([$classId]);
    $class = $q->fetch();
    if (!$class) hand_json(['ok'=>false,'error'=>'کلاس پیدا نشد'], 404);
    if (!in_array($class['status'], ['scheduled','active'], true) ||
        ($class['expires_at'] !== null && strtotime((string)$class['expires_at']) <= time())) {
        hand_json(['ok'=>false,'error'=>'این کلاس فعال نیست'], 403);
    }

    $user = current_user();
    $guest = null;
    $isManager = $user && ($user['role'] === 'admin' || (int)$class['teacher_id'] === (int)$user['id']);
    $ownKey = '';
    if ($user) {
        $ownKey = 'user:'.(int)$user['id'];
        if (!$isManager) {
            $m = $pdo->prepare('SELECT 1 FROM class_participants WHERE class_id=? AND user_id=? AND left_at IS NULL LIMIT 1');
            $m->execute([$classId, $user['id']]);
            if (!$m->fetchColumn()) hand_json(['ok'=>false,'error'=>'شما عضو این کلاس نیستید'], 403);
        }
    } else {
        $guest = current_guest_request($pdo, $classId);
        if (!$guest) hand_json(['ok'=>false,'error'=>'دسترسی مهمان معتبر نیست'], 403);
        $ownKey = 'guest:'.(int)$guest['id'];
    }

    // Discard stale raised hands left behind by disconnected browsers.
    $pdo->prepare('DELETE FROM class_hand_raises WHERE class_id=? AND raised_at < DATE_SUB(NOW(), INTERVAL 4 HOUR)')->execute([$classId]);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'raise_self') {
            $pdo->prepare('INSERT INTO class_hand_raises(class_id,participant_key,raised_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE raised_at=NOW()')
                ->execute([$classId, $ownKey]);
        } elseif ($action === 'lower_self') {
            $pdo->prepare('DELETE FROM class_hand_raises WHERE class_id=? AND participant_key=?')->execute([$classId, $ownKey]);
        } elseif ($action === 'lower') {
            if (!$isManager) hand_json(['ok'=>false,'error'=>'فقط مدرس می‌تواند دست شرکت‌کنندگان را پایین بیاورد'], 403);
            $target = trim((string)($_POST['participant_key'] ?? ''));
            if (!preg_match('/^(user|guest):[1-9][0-9]{0,18}$/', $target)) {
                hand_json(['ok'=>false,'error'=>'شرکت‌کننده نامعتبر است'], 422);
            }
            $pdo->prepare('DELETE FROM class_hand_raises WHERE class_id=? AND participant_key=?')->execute([$classId, $target]);
        } else {
            hand_json(['ok'=>false,'error'=>'عملیات نامعتبر است'], 422);
        }
    }

    $q = $pdo->prepare('SELECT participant_key FROM class_hand_raises WHERE class_id=? ORDER BY raised_at ASC');
    $q->execute([$classId]);
    $raised = array_map(static fn($r) => (string)$r['participant_key'], $q->fetchAll());
    hand_json(['ok'=>true,'raised'=>$raised,'own_raised'=>in_array($ownKey,$raised,true)]);
} catch (Throwable $e) {
    hand_json(['ok'=>false,'error'=>'خطا در مدیریت دست بلندشده'], 500);
}
