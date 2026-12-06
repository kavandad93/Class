<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/guest.php';
require_once __DIR__ . '/presets.php';
header('Content-Type: application/json; charset=utf-8');
$user=require_auth();$pdo=db();
try{$pdo->exec('ALTER TABLE class_participants ADD COLUMN can_media TINYINT(1) NOT NULL DEFAULT 0');}catch(Throwable $e){}
try{$pdo->exec('ALTER TABLE class_participants ADD COLUMN permission_version BIGINT UNSIGNED NOT NULL DEFAULT 1');}catch(Throwable $e){}
ensure_guest_tables($pdo);
$requestStartedAt=microtime(true);
$classId=(int)($_POST['class_id']??$_GET['class_id']??0);
$key=trim((string)($_POST['participant_key']??$_GET['participant_key']??''));
if($classId<1||!preg_match('/^(user|guest):[1-9][0-9]{0,18}$/',$key)){http_response_code(400);echo json_encode(['error'=>'شناسه نامعتبر است'],JSON_UNESCAPED_UNICODE);exit;}
try{
 $q=$pdo->prepare('SELECT id,teacher_id,realtime_meeting_id FROM classes WHERE id=? LIMIT 1');$q->execute([$classId]);$class=$q->fetch();
 if(!$class)throw new RuntimeException('کلاس پیدا نشد');
 if($user['role']!=='admin'&&(int)$class['teacher_id']!==(int)$user['id']){http_response_code(403);throw new RuntimeException('فقط مدرس یا مدیر می‌تواند مجوزها را تغییر دهد');}
 $guest=strpos($key,'guest:')===0;$targetId=(int)substr($key,strpos($key,':')+1);
 if($guest){$q=$pdo->prepare("SELECT id,guest_name AS name,can_audio,can_video,can_screen_share,can_media,status FROM class_guest_requests WHERE id=? AND class_id=? AND status='approved' LIMIT 1");$q->execute([$targetId,$classId]);$target=$q->fetch();}
 else{$q=$pdo->prepare("SELECT cp.user_id AS id,u.name,cp.role,cp.can_audio,cp.can_video,cp.can_screen_share,cp.can_media FROM class_participants cp JOIN users u ON u.id=cp.user_id WHERE cp.class_id=? AND cp.user_id=? AND cp.left_at IS NULL LIMIT 1");$q->execute([$classId,$targetId]);$target=$q->fetch();if($target&&$target['role']!=='student')throw new RuntimeException('مجوزهای مدرس قابل تغییر نیست');}
 if(!$target)throw new RuntimeException('شرکت‌کننده پیدا نشد');
 $permissions=['audio'=>(bool)$target['can_audio'],'video'=>(bool)$target['can_video'],'screen_share'=>(bool)$target['can_screen_share'],'media'=>(bool)$target['can_media'],'chat'=>true];
 if($_SERVER['REQUEST_METHOD']==='GET'){echo json_encode(['user'=>['id'=>$targetId,'name'=>$target['name']],'permissions'=>$permissions],JSON_UNESCAPED_UNICODE);exit;}
 verify_csrf();$permission=(string)($_POST['permission']??'');if(!in_array($permission,['audio','video','screen_share','media'],true))throw new InvalidArgumentException('مجوز نامعتبر است');
 $flags=['audio'=>(int)$target['can_audio'],'video'=>(int)$target['can_video'],'screen_share'=>(int)$target['can_screen_share'],'media'=>(int)$target['can_media']];$flags[$permission]=!empty($_POST['value'])?1:0;
 $pdo->beginTransaction();
 if($guest){$pdo->prepare('UPDATE class_guest_requests SET can_audio=?,can_video=?,can_screen_share=?,can_media=?,permissions_updated_at=NOW(),permission_version=permission_version+1 WHERE id=? AND class_id=?')->execute([$flags['audio'],$flags['video'],$flags['screen_share'],$flags['media'],$targetId,$classId]);}
 else{$pdo->prepare('UPDATE class_participants SET can_audio=?,can_video=?,can_screen_share=?,can_media=?,updated_at=NOW(),permission_version=permission_version+1 WHERE class_id=? AND user_id=?')->execute([$flags['audio'],$flags['video'],$flags['screen_share'],$flags['media'],$classId,$targetId]);}
 $updatedCount=0;
 if(!empty($class['realtime_meeting_id'])){
  [$accountId,$appId,$apiToken]=rtk_api_config();
  $api='https://api.cloudflare.com/client/v4/accounts/'.rawurlencode($accountId).'/realtime/kit/'.rawurlencode($appId);
  $presetStartedAt=microtime(true);
  $preset=rtk_ensure_permission_preset($api,$apiToken,$flags['audio'],$flags['video'],$flags['screen_share'],false);
  $presetElapsedMs=(int)round((microtime(true)-$presetStartedAt)*1000);
  $participantStartedAt=microtime(true);
  $rtkKey='kadad-'.($guest?'guest-':'user-').$targetId;
  $updatedCount=rtk_apply_participant_preset($api,$apiToken,(string)$class['realtime_meeting_id'],$rtkKey,$preset);
  $participantElapsedMs=(int)round((microtime(true)-$participantStartedAt)*1000);
  error_log('[KADAD-PERF] participant_permissions preset_ms='.$presetElapsedMs.' participant_ms='.$participantElapsedMs.' total_ms='.(int)round((microtime(true)-$requestStartedAt)*1000));
 }
 $pdo->commit();
 echo json_encode(['ok'=>true,'user_id'=>$targetId,'participant_updated'=>$updatedCount>0,'permissions'=>['audio'=>(bool)$flags['audio'],'video'=>(bool)$flags['video'],'screen_share'=>(bool)$flags['screen_share'],'media'=>(bool)$flags['media'],'chat'=>true]],JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){
 if($pdo->inTransaction())$pdo->rollBack();
 $message='تغییر مجوز انجام نشد. دوباره تلاش کنید.';
 $errorCode='KADAD-99';
 if($e instanceof PDOException){
  $sqlState=(string)$e->getCode();
  if($sqlState==='42S02'||$sqlState==='42S22'){$errorCode='KADAD-82';$message='ساختار پایگاه داده آماده نیست. با پشتیبانی تماس بگیرید.';}
  else{$errorCode='KADAD-81';$message='ارتباط با پایگاه داده برقرار نشد. دوباره تلاش کنید.';}
 }elseif($e instanceof InvalidArgumentException){
  $errorCode='KADAD-84';$message='درخواست تغییر مجوز معتبر نیست.';
 }elseif(stripos($e->getMessage(),'realtimekit')!==false||stripos($e->getMessage(),'cloudflare')!==false){
  $errorCode='KADAD-83';$message='سرویس کلاس پاسخ نداد. چند لحظه دیگر تلاش کنید.';
 }
 $elapsedMs=(int)round((microtime(true)-$requestStartedAt)*1000);
 error_log('[KADAD '.$errorCode.'] participant_permissions class='.$classId.' participant='.$key.' elapsed_ms='.$elapsedMs.' exception='.get_class($e).' message='.$e->getMessage());
 if(http_response_code()<400)http_response_code(500);
 echo json_encode(['ok'=>false,'error'=>$message,'code'=>$errorCode],JSON_UNESCAPED_UNICODE);
}
