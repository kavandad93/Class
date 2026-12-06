<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/guest.php';

$pdo = db();
ensure_guest_tables($pdo);

function h(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }

if (isset($_GET['status'])) {
    header('Content-Type: application/json; charset=utf-8');
    $requestId = (int)($_SESSION['guest_request_id'] ?? 0);
    $classId = (int)($_SESSION['guest_class_id'] ?? 0);
    $guestKey = (string)($_SESSION['guest_key'] ?? '');
    if ($requestId < 1 || $classId < 1 || strlen($guestKey) !== 64) {
        http_response_code(403);
        echo json_encode(['ok'=>false,'status'=>'invalid'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $q = $pdo->prepare("SELECT r.status,c.room_code,l.active,c.allow_guest,c.status AS class_status,c.expires_at
        FROM class_guest_requests r JOIN classes c ON c.id=r.class_id
        JOIN class_guest_links l ON l.id=r.link_id
        WHERE r.id=? AND r.class_id=? AND r.guest_key_hash=? LIMIT 1");
    $q->execute([$requestId,$classId,hash('sha256',$guestKey)]);
    $r = $q->fetch();
    if (!$r || !(int)$r['active'] || empty($r['allow_guest']) ||
        !in_array($r['class_status'],['scheduled','active'],true) ||
        ($r['expires_at'] !== null && strtotime((string)$r['expires_at']) <= time())) {
        echo json_encode(['ok'=>false,'status'=>'closed'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok'=>true,'status'=>$r['status'],
        'redirect'=>$r['status']==='approved'?'/realtime/?code='.rawurlencode((string)$r['room_code']):null],
        JSON_UNESCAPED_UNICODE);
    exit;
}

$token = trim((string)($_GET['token'] ?? ''));
$class = null;
if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $q = $pdo->prepare("SELECT c.*,u.name AS teacher_name,l.id AS guest_link_id
        FROM class_guest_links l JOIN classes c ON c.id=l.class_id
        JOIN users u ON u.id=c.teacher_id
        WHERE l.token_hash=? AND l.active=1 LIMIT 1");
    $q->execute([hash('sha256',$token)]);
    $class = $q->fetch() ?: null;
}
$error = null;
$info = null;
if (!$class) {
    $error = 'این لینک مهمان معتبر نیست یا توسط مدرس غیرفعال شده است.';
} elseif (empty($class['allow_guest']) || !in_array($class['status'],['scheduled','active'],true) ||
    ($class['expires_at'] !== null && strtotime((string)$class['expires_at']) <= time())) {
    $error = 'این کلاس در حال حاضر پذیرای مهمان نیست.';
}

if ($class && !$error && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf();
        $name = trim((string)($_POST['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            throw new InvalidArgumentException('نام باید بین ۲ تا ۶۰ نویسه باشد.');
        }
        $last = (int)($_SESSION['guest_request_created_at'] ?? 0);
        if ($last > time() - 15) throw new InvalidArgumentException('لطفاً چند لحظه بعد دوباره تلاش کنید.');

        $guestKey = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO class_guest_requests
            (class_id,link_id,guest_name,guest_key_hash,status,requested_at)
            VALUES(?,?,?,?,'pending',NOW())")
            ->execute([(int)$class['id'],(int)$class['guest_link_id'],$name,hash('sha256',$guestKey)]);
        session_regenerate_id(true);
        $_SESSION['guest_request_id'] = (int)$pdo->lastInsertId();
        $_SESSION['guest_class_id'] = (int)$class['id'];
        $_SESSION['guest_key'] = $guestKey;
        $_SESSION['guest_request_created_at'] = time();
        $info = 'درخواست ورود برای مدرس ارسال شد. پس از تأیید، به کلاس هدایت می‌شوید.';
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException ? $e->getMessage() : 'ارسال درخواست ممکن نشد. دوباره تلاش کنید.';
    }
}

$pending = false;
if ($class && !$error && isset($_SESSION['guest_request_id'])) {
    $q = $pdo->prepare('SELECT status FROM class_guest_requests WHERE id=? AND class_id=? AND guest_key_hash=? LIMIT 1');
    $q->execute([(int)$_SESSION['guest_request_id'],(int)$class['id'],hash('sha256',(string)($_SESSION['guest_key']??''))]);
    $status = $q->fetchColumn();
    $pending = in_array($status,['pending','approved'],true);
    if ($status === 'approved') redirect('/realtime/?code='.rawurlencode((string)$class['room_code']));
}
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ورود مهمان | کاداد کلاس</title>
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:20px;background:linear-gradient(145deg,#f8f9ff,#eef2ff);font-family:Vazirmatn,Tahoma,sans-serif;color:#101828}.card{width:min(460px,100%);background:#fff;border:1px solid #e4e7ec;border-radius:24px;padding:30px;box-shadow:0 20px 60px #10182814}.logo{text-align:center;font-size:22px;font-weight:900;margin-bottom:22px}.mark{display:inline-grid;place-items:center;width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#766cff,#5148e8);color:white;margin-left:9px}h1{font-size:25px;margin:0 0 8px}.muted{color:#667085;font-size:13px;line-height:1.9;margin:0 0 20px}.class{background:#f7f8ff;border:1px solid #e4e7ec;border-radius:13px;padding:12px 14px;margin-bottom:18px}.class b{display:block}.class small{color:#667085}label{display:block;font-weight:800;font-size:13px;margin-bottom:7px}input{width:100%;height:52px;border:1px solid #d0d5dd;border-radius:12px;padding:0 14px;font:inherit;margin-bottom:15px}button{width:100%;height:52px;border:0;border-radius:13px;background:linear-gradient(135deg,#6d63ff,#5148e8);color:white;font:800 15px Vazirmatn;cursor:pointer}.msg{padding:12px;border-radius:12px;font-size:13px;margin-bottom:15px}.err{background:#fff1f2;color:#be123c}.info{background:#eff6ff;color:#1d4ed8}.waiting{text-align:center;padding:15px 0}.spinner{width:32px;height:32px;border:3px solid #e4e7ec;border-top-color:#635bff;border-radius:50%;margin:0 auto 14px;animation:spin .8s linear infinite}@keyframes spin{to{transform:rotate(360deg)}}
</style></head><body><main class="card">
<div class="logo"><span class="mark">ک</span> کاداد کلاس</div>
<?php if($class):?><div class="class"><b><?=h((string)$class['title'])?></b><small>مدرس: <?=h((string)$class['teacher_name'])?></small></div><?php endif;?>
<?php if($error):?><div class="msg err"><?=h($error)?></div><?php else:?>
<h1>ورود به‌عنوان مهمان</h1><p class="muted">نامت را وارد کن. درخواست برای مدرس این کلاس ارسال می‌شود و پس از تأیید می‌توانی وارد شوی.</p>
<?php if($info):?><div class="msg info"><?=h($info)?></div><?php endif;?>
<?php if($pending):?><div class="waiting"><div class="spinner"></div><b>در انتظار تأیید مدرس…</b><p class="muted">این صفحه را نبند؛ پس از تأیید خودکار وارد کلاس می‌شوی.</p></div>
<?php else:?><form method="post"><input type="hidden" name="_csrf" value="<?=h(csrf_token())?>"><label for="name">نام شما</label><input id="name" name="name" maxlength="60" minlength="2" required autocomplete="name" placeholder="مثلاً علی رضایی"><button type="submit">ارسال درخواست ورود</button></form><?php endif;?>
<?php endif;?>
</main>
<?php if($pending):?><script>
(async()=>{const poll=async()=>{try{const r=await fetch(location.pathname+'?status=1',{credentials:'same-origin',cache:'no-store'});const d=await r.json();if(d.status==='approved'&&d.redirect){location.href=d.redirect;return}if(d.status==='rejected'){document.querySelector('.waiting').innerHTML='<b>درخواست ورود رد شد.</b><p class="muted">برای اطلاعات بیشتر با مدرس کلاس تماس بگیر.</p>';return}if(d.status==='closed'||!d.ok){document.querySelector('.waiting').innerHTML='<b>لینک یا کلاس دیگر فعال نیست.</b>';return}}catch(e){}setTimeout(poll,4000)};setTimeout(poll,1200)})();
</script><?php endif;?>
</body></html>