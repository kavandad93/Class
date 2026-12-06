<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/guest.php';
header('Content-Type: application/json; charset=utf-8');
try{
 $pdo=db();$cid=(int)($_GET['class_id']??0);if($cid<1)throw new RuntimeException('کلاس نامعتبر است.');
 $user=current_user();
 if(!$user){
  ensure_guest_tables($pdo);$guest=current_guest_request($pdo,$cid);if(!$guest)throw new RuntimeException('دسترسی مهمان معتبر نیست.');
  $q=$pdo->prepare('SELECT can_audio,can_video,can_screen_share,can_media,permission_version FROM class_guest_requests WHERE id=? AND class_id=? LIMIT 1');$q->execute([(int)$guest['id'],$cid]);$p=$q->fetch();if(!$p)throw new RuntimeException('مجوزهای مهمان پیدا نشد.');
  echo json_encode(['ok'=>true,'permissions'=>['audio'=>(bool)$p['can_audio'],'video'=>(bool)$p['can_video'],'screen_share'=>(bool)$p['can_screen_share'],'media'=>(bool)$p['can_media'],'chat'=>true],'revision'=>(string)($p['permission_version']??'1')],JSON_UNESCAPED_UNICODE);exit;
 }
 try{$pdo->exec('ALTER TABLE class_participants ADD COLUMN can_media TINYINT(1) NOT NULL DEFAULT 0');}catch(Throwable $e){}
 try{$pdo->exec('ALTER TABLE class_participants ADD COLUMN permission_version BIGINT UNSIGNED NOT NULL DEFAULT 1');}catch(Throwable $e){}
 $q=$pdo->prepare('SELECT c.teacher_id,cp.can_audio,cp.can_video,cp.can_screen_share,cp.can_media,cp.permission_version FROM classes c LEFT JOIN class_participants cp ON cp.class_id=c.id AND cp.user_id=? AND cp.left_at IS NULL WHERE c.id=? LIMIT 1');$q->execute([$user['id'],$cid]);$r=$q->fetch();if(!$r)throw new RuntimeException('کلاس پیدا نشد.');
 $teacher=(int)$r['teacher_id']===(int)$user['id']||$user['role']==='admin';
 echo json_encode(['ok'=>true,'permissions'=>['audio'=>$teacher||!empty($r['can_audio']),'video'=>$teacher||!empty($r['can_video']),'screen_share'=>$teacher||!empty($r['can_screen_share']),'media'=>$teacher||!empty($r['can_media']),'chat'=>true],'revision'=>(string)($r['permission_version']??'1')],JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){http_response_code(400);echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);}
