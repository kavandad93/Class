<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/guest.php';
header('Content-Type: application/json; charset=utf-8');

$pdo = db();
ensure_guest_tables($pdo);
$classId = (int)($_POST['class_id'] ?? $_GET['class_id'] ?? 0);
if ($classId < 1) {
    http_response_code(400);
    echo json_encode(['error' => 'کلاس نامعتبر است'], JSON_UNESCAPED_UNICODE);
    exit;
}

$q = $pdo->prepare('SELECT id, teacher_id FROM classes WHERE id=? LIMIT 1');
$q->execute([$classId]);
$class = $q->fetch();
if (!$class) {
    http_response_code(404);
    echo json_encode(['error' => 'کلاس پیدا نشد'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ((bool)$pdo->query("SHOW COLUMNS FROM classes LIKE 'show_chat'")->fetch()) {
    $show = $pdo->prepare('SELECT show_chat FROM classes WHERE id=? LIMIT 1');
    $show->execute([$classId]);
    if (!(bool)$show->fetchColumn()) {
    http_response_code(403);
    echo json_encode(['error' => 'چت این کلاس توسط مدرس غیرفعال شده است'], JSON_UNESCAPED_UNICODE);
    exit;
    }
}

$user = current_user();
$guest = null;
$teacher = $user && ((int)$class['teacher_id'] === (int)$user['id'] || $user['role'] === 'admin');
if (!$user) {
    ensure_guest_tables($pdo);
    $guest = current_guest_request($pdo, $classId);
}
if (!$guest && !$user) {
    http_response_code(403);
    echo json_encode(['error' => 'دسترسی ندارید'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($user) {
    $member = $pdo->prepare('SELECT 1 FROM class_participants WHERE class_id=? AND user_id=? AND left_at IS NULL LIMIT 1');
    $member->execute([$classId, $user['id']]);
    if (!$member->fetchColumn() && !$teacher) {
        http_response_code(403);
        echo json_encode(['error' => 'دسترسی ندارید'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $message = trim((string)($_POST['message'] ?? ''));
    if ($message === '' || mb_strlen($message) > 1000) {
        http_response_code(422);
        echo json_encode(['error' => 'پیام نامعتبر است'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($guest) {
        $pdo->prepare('INSERT INTO class_guest_messages(class_id,request_id,guest_name,message,created_at) VALUES(?,?,?,?,NOW())')
            ->execute([$classId,(int)$guest['id'],(string)$guest['guest_name'],$message]);
    } else {
        $pdo->prepare('INSERT INTO messages(class_id,user_id,message,created_at) VALUES(?,?,?,NOW())')
            ->execute([$classId, $user['id'], $message]);
    }
}

$stmt = $pdo->prepare("SELECT id,message,created_at,name FROM (
    SELECT m.id,m.message,m.created_at,u.name
    FROM messages m JOIN users u ON u.id=m.user_id WHERE m.class_id=?
    UNION ALL
    SELECT gm.id,gm.message,gm.created_at,gm.guest_name AS name
    FROM class_guest_messages gm WHERE gm.class_id=?
) chat_rows ORDER BY created_at DESC,id DESC LIMIT 100");
$stmt->execute([$classId,$classId]);
$messages = array_reverse($stmt->fetchAll());

echo json_encode(['ok' => true, 'messages' => $messages], JSON_UNESCAPED_UNICODE);
