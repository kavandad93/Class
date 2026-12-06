<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/guest.php';
header('Content-Type: application/json; charset=utf-8');
function media_json(array $d,int $s=200):void{http_response_code($s);echo json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
try{
 $pdo=db();$cid=(int)($_POST['class_id']??$_GET['class_id']??0);if($cid<1)media_json(['ok'=>false,'error'=>'کلاس نامعتبر است'],400);
 $q=$pdo->prepare('SELECT id,teacher_id,status,expires_at FROM classes WHERE id=? LIMIT 1');$q->execute([$cid]);$class=$q->fetch();if(!$class)media_json(['ok'=>false,'error'=>'کلاس پیدا نشد'],404);
 if(!in_array($class['status'],['scheduled','active'],true)||($class['expires_at']!==null&&strtotime((string)$class['expires_at'])<=time()))media_json(['ok'=>false,'error'=>'کلاس فعال نیست'],403);
 $user=current_user();$guest=null;$manager=$user&&($user['role']==='admin'||(int)$class['teacher_id']===(int)$user['id']);$canView=$manager;
 if(!$user){$guest=current_guest_request($pdo,$cid);if(!$guest)media_json(['ok'=>false,'error'=>'دسترسی مهمان معتبر نیست'],403);ensure_guest_tables($pdo);$q=$pdo->prepare('SELECT can_media FROM class_guest_requests WHERE id=?');$q->execute([(int)$guest['id']]);$canView=(bool)$q->fetchColumn();}
 elseif(!$manager){try{$pdo->exec('ALTER TABLE class_participants ADD COLUMN can_media TINYINT(1) NOT NULL DEFAULT 0');}catch(Throwable $e){}$q=$pdo->prepare('SELECT can_media FROM class_participants WHERE class_id=? AND user_id=? AND left_at IS NULL');$q->execute([$cid,$user['id']]);$canView=(bool)$q->fetchColumn();}
 $pdo->exec("CREATE TABLE IF NOT EXISTS class_media_sessions(class_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,playlist_json LONGTEXT NOT NULL,current_index INT NOT NULL DEFAULT 0,status VARCHAR(16) NOT NULL DEFAULT 'stopped',updated_by BIGINT UNSIGNED NULL,updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 if($_SERVER['REQUEST_METHOD']==='GET'){
  if(!$canView)media_json(['ok'=>true,'active'=>false,'items'=>[]]);
  $q=$pdo->prepare('SELECT playlist_json,current_index,status,updated_at FROM class_media_sessions WHERE class_id=?');$q->execute([$cid]);$s=$q->fetch();if(!$s)media_json(['ok'=>true,'active'=>false,'items'=>[]]);
  $items=json_decode((string)$s['playlist_json'],true);if(!is_array($items))$items=[];
  media_json(['ok'=>true,'active'=>$s['status']!=='stopped'&&isset($items[(int)$s['current_index']]),'items'=>$items,'index'=>(int)$s['current_index'],'status'=>$s['status'],'updated_at'=>$s['updated_at']]);
 }
 if(!$manager)media_json(['ok'=>false,'error'=>'فقط مدرس می‌تواند مدیا را مدیریت کند'],403);
 verify_csrf();$action=(string)($_POST['action']??'');$q=$pdo->prepare('SELECT playlist_json,current_index,status FROM class_media_sessions WHERE class_id=?');$q->execute([$cid]);$s=$q->fetch();
 $items=$s?json_decode((string)$s['playlist_json'],true):[];if(!is_array($items))$items=[];$index=$s?(int)$s['current_index']:0;$status=$s?(string)$s['status']:'stopped';
 if($action==='upload'){
  if(empty($_FILES['media'])||!is_array($_FILES['media']['name']))media_json(['ok'=>false,'error'=>'فایلی انتخاب نشده است'],422);
  $dir=dirname(__DIR__).'/uploads/class-media/'.$cid;if(!is_dir($dir)&&!mkdir($dir,0755,true)&&!is_dir($dir))throw new RuntimeException('ساخت پوشه مدیا ناموفق بود');
  $finfo=new finfo(FILEINFO_MIME_TYPE);$allowed=['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp','audio/mpeg'=>'mp3','audio/mp4'=>'m4a','audio/ogg'=>'ogg','audio/wav'=>'wav','audio/x-wav'=>'wav','video/mp4'=>'mp4','video/webm'=>'webm','video/ogg'=>'ogv'];$new=[];$count=count($_FILES['media']['name']);if($count>10)media_json(['ok'=>false,'error'=>'حداکثر ۱۰ فایل مجاز است'],422);
  for($i=0;$i<$count;$i++){if($_FILES['media']['error'][$i]!==UPLOAD_ERR_OK)continue;$tmp=$_FILES['media']['tmp_name'][$i];$size=(int)$_FILES['media']['size'][$i];if($size<1||$size>30*1024*1024)continue;$mime=$finfo->file($tmp)?:'';if(!isset($allowed[$mime]))continue;$name=bin2hex(random_bytes(16)).'.'.$allowed[$mime];if(!move_uploaded_file($tmp,$dir.'/'.$name))continue;$kind=str_starts_with($mime,'image/')?'image':(str_starts_with($mime,'audio/')?'audio':'video');$new[]=['name'=>basename((string)$_FILES['media']['name'][$i]),'url'=>'/uploads/class-media/'.$cid.'/'.$name,'mime'=>$mime,'kind'=>$kind];}
  if(!$new)media_json(['ok'=>false,'error'=>'فایل معتبر تصویری، صوتی یا ویدیویی پیدا نشد'],422);$items=$new;$index=0;$status='playing';
 }elseif($action==='next'){$index=min($index+1,max(0,count($items)-1));$status='playing';}
 elseif($action==='prev'){$index=max(0,$index-1);$status='playing';}
 elseif($action==='stop'){$status='stopped';}
 elseif($action==='play'){$status='playing';}
 elseif($action==='pause'){$status='paused';}
 elseif($action==='ended'){if($index+1<count($items)){$index++;$status='playing';}else{$status='stopped';}}
 else media_json(['ok'=>false,'error'=>'عملیات نامعتبر است'],422);
 $json=json_encode($items,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$pdo->prepare('INSERT INTO class_media_sessions(class_id,playlist_json,current_index,status,updated_by,updated_at) VALUES(?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE playlist_json=VALUES(playlist_json),current_index=VALUES(current_index),status=VALUES(status),updated_by=VALUES(updated_by),updated_at=NOW()')->execute([$cid,$json,$index,$status,(int)$user['id']]);
 media_json(['ok'=>true]);
}catch(Throwable $e){media_json(['ok'=>false,'error'=>'خطا در مدیریت مدیا','detail'=>$e->getMessage()],500);}
