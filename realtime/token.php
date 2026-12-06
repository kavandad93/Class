<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/guest.php';
require_once __DIR__ . '/presets.php';
header('Content-Type: application/json; charset=utf-8');

function cloudflare_error_message(string $raw, int $status): string
{
    $data=json_decode($raw,true);$parts=[];
    foreach(($data['errors']??[]) as $err){if(is_array($err)&&!empty($err['message']))$parts[]=(isset($err['code'])?'['.$err['code'].'] ':'').$err['message'];}
    if(!$parts&&is_array($data)&&isset($data['message']))$parts[]=(string)$data['message'];
    return 'HTTP '.$status.'.'.($parts?' '.implode(' | ',$parts):'');
}
function cloudflare_get(string $url,string $apiToken):array{return rtk_request('GET',$url,$apiToken);}

try{
 $user=current_user();$guest=null;$pdo=db();$classId=(int)($_GET['class_id']??$_POST['class_id']??0);if($classId<1)throw new RuntimeException('کلاس نامعتبر است.');
 $q=$pdo->prepare('SELECT c.*,u.name AS teacher_name FROM classes c JOIN users u ON u.id=c.teacher_id WHERE c.id=? LIMIT 1');$q->execute([$classId]);$class=$q->fetch();if(!$class)throw new RuntimeException('کلاس پیدا نشد.');
 if($class['expires_at']!==null&&strtotime((string)$class['expires_at'])<=time())throw new RuntimeException('زمان کلاس تمام شده است.');
 if(!in_array($class['status'],['scheduled','active'],true))throw new RuntimeException('این کلاس قابل ورود نیست.');
 if(!$user){ensure_guest_tables($pdo);$guest=current_guest_request($pdo,$classId);if(!$guest)throw new RuntimeException('درخواست مهمان تأیید نشده یا اعتبار آن تمام شده است.');}
 $isTeacher=$user&&((int)$class['teacher_id']===(int)$user['id']||$user['role']==='admin');$allowed=(bool)$guest;$permissionRevision='';$media=['can_audio'=>0,'can_video'=>0,'can_screen_share'=>0,'can_media'=>0];
 if($guest){$q=$pdo->prepare('SELECT can_audio,can_video,can_screen_share,can_media,permission_version FROM class_guest_requests WHERE id=? AND class_id=? LIMIT 1');$q->execute([(int)$guest['id'],$classId]);$gp=$q->fetch();if($gp){$media=['can_audio'=>(int)$gp['can_audio'],'can_video'=>(int)$gp['can_video'],'can_screen_share'=>(int)$gp['can_screen_share'],'can_media'=>(int)$gp['can_media']];$permissionRevision=(string)($gp['permission_version']??'1');}}
 if($isTeacher){$allowed=true;$media=['can_audio'=>1,'can_video'=>1,'can_screen_share'=>1,'can_media'=>1];}elseif($user){
  try{$pdo->exec('ALTER TABLE class_participants ADD COLUMN can_media TINYINT(1) NOT NULL DEFAULT 0');}catch(Throwable $e){}
  try{$pdo->exec('ALTER TABLE class_participants ADD COLUMN permission_version BIGINT UNSIGNED NOT NULL DEFAULT 1');}catch(Throwable $e){}
  $q=$pdo->prepare('SELECT can_audio,can_video,can_screen_share,can_media,permission_version FROM class_participants WHERE class_id=? AND user_id=? AND left_at IS NULL LIMIT 1');$q->execute([$classId,$user['id']]);$cp=$q->fetch();
  if($cp){$allowed=true;$media=['can_audio'=>(int)$cp['can_audio'],'can_video'=>(int)$cp['can_video'],'can_screen_share'=>(int)$cp['can_screen_share'],'can_media'=>(int)$cp['can_media']];$permissionRevision=(string)($cp['permission_version']??'1');}
  if(!$allowed&&(bool)$pdo->query("SHOW TABLES LIKE 'class_allowed_users'")->fetch()){$q=$pdo->prepare('SELECT 1 FROM class_allowed_users WHERE class_id=? AND user_id=? LIMIT 1');$q->execute([$classId,$user['id']]);$allowed=(bool)$q->fetchColumn();if($allowed)$permissionRevision='1';}
 }
 if(!$allowed)throw new RuntimeException('دسترسی شما به این کلاس تأیید نشده است.');
 [$accountId,$appId,$apiToken]=rtk_api_config();$api='https://api.cloudflare.com/client/v4/accounts/'.rawurlencode($accountId).'/realtime/kit/'.rawurlencode($appId);
 $meetingId=trim((string)($class['realtime_meeting_id']??''));
 if($meetingId===''){
  $data=rtk_request('POST',$api.'/meetings',$apiToken,['title'=>$class['title']]);$meetingId=(string)($data['data']['id']??'');if($meetingId==='')throw new RuntimeException('شناسه Meeting از Cloudflare دریافت نشد.');
  $pdo->prepare('UPDATE classes SET realtime_meeting_id=?,updated_at=NOW() WHERE id=?')->execute([$meetingId,$classId]);
 }
 if($isTeacher){
  $presetName=rtk_ensure_permission_preset($api,$apiToken,1,1,1,true);
 }else{
  $presetName=rtk_ensure_permission_preset($api,$apiToken,$media['can_audio'],$media['can_video'],$media['can_screen_share'],false);
 }
 $participantKey=$guest?'kadad-guest-'.$guest['id']:'kadad-user-'.$user['id'];
 $participantName=$guest?(string)$guest['guest_name']:(string)$user['name'];
 $participants=rtk_request('GET',$api.'/meetings/'.rawurlencode($meetingId).'/participants?per_page=100',$apiToken);
 $matches=array_values(array_filter(($participants['data']??[]),static fn($p)=>is_array($p)&&($p['custom_participant_id']??'')===$participantKey&&!empty($p['id'])));
 $token='';
 if($matches){
  foreach($matches as $existing){
   $updated=rtk_request('PATCH',$api.'/meetings/'.rawurlencode($meetingId).'/participants/'.rawurlencode((string)$existing['id']),$apiToken,['preset_name'=>$presetName,'name'=>$participantName]);
   if($token===''&&!empty($updated['data']['token']))$token=(string)$updated['data']['token'];
  }
 }else{
  $body=['custom_participant_id'=>$participantKey,'preset_name'=>$presetName,'name'=>$participantName];
  $created=rtk_request('POST',$api.'/meetings/'.rawurlencode($meetingId).'/participants',$apiToken,$body);
  $token=(string)($created['data']['token']??'');
 }
 if($token==='')throw new RuntimeException('توکن RealtimeKit دریافت نشد.');
  echo json_encode(['ok'=>true,'token'=>$token,'meeting_id'=>$meetingId,'permission_revision'=>$permissionRevision,'permissions'=>['audio'=>(bool)$media['can_audio'],'video'=>(bool)$media['can_video'],'screen_share'=>(bool)$media['can_screen_share'],'media'=>(bool)$media['can_media'],'chat'=>true]],JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){http_response_code(400);echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);}
