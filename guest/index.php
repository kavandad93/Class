<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/guest.php';

header('Content-Type: application/json; charset=utf-8');
$pdo = db();
ensure_guest_tables($pdo);

$requestId = (int)($_SESSION['guest_request_id'] ?? 0);
$classId = (int)($_SESSION['guest_class_id'] ?? 0);
$guestKey = (string)($_SESSION['guest_key'] ?? '');
if ($requestId < 1 || $classId < 1 || strlen($guestKey) !== 64) {
    http_response_code(403);
    echo json_encode(['ok'=>false,'status'=>'invalid'], JSON_UNESCAPED_UNICODE);
    exit;
}

$q = $pdo->prepare("SELECT r.status,c.room_code,c.allow_guest,c.status AS class_status,c.expires_at
    FROM class_guest_requests r JOIN classes c ON c.id=r.class_id
    WHERE r.id=? AND r.class_id=? AND r.guest_key_hash=? LIMIT 1");
$q->execute([$requestId,$classId,hash('sha256',$guestKey)]);
$r = $q->fetch();
if (!$r || empty($r['allow_guest']) ||
    !in_array($r['class_status'],['scheduled','active'],true) ||
    ($r['expires_at'] !== null && strtotime((string)$r['expires_at']) <= time())) {
    echo json_encode(['ok'=>false,'status'=>'closed'], JSON_UNESCAPED_UNICODE);
    exit;
}
echo json_encode(['ok'=>true,'status'=>$r['status'],
    'redirect'=>$r['status']==='approved'?'/realtime/?code='.rawurlencode((string)$r['room_code']):null],
    JSON_UNESCAPED_UNICODE);
