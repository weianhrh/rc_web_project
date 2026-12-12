<?php
require_once __DIR__.'/DeviceDebugProfiles.php';
require_once __DIR__.'/../lib/vehicle_deletion.php';
require_once __DIR__.'/../index/McnVehicleTransferState.php';
function debugQuery($db,$sql,$params=[],$write=false){$r=$db->query($sql,$params,$write);if($r===false)throw new RuntimeException('Debug database operation failed');return $r;}
function debugContext($db,$user,$serial,$lock=false){
    if(!in_array((int)($user['role_id']??0),[1,2,3,4],true))throw new RuntimeException('无设备查看权限',403);
    $rows=debugQuery($db,'SELECT v.id,v.serial_number,v.name,v.bind_site,v.status,v.vehicle_status,v.sharing_status,v.driver_id,v.Reservation_lock,v.is_banned,v.image_transmission_type,v.image_device_serial,v.bk_image_device_serial,venue.venue_name,venue.is_banned venue_banned,c.car_type,c.direction_min,c.direction_mid,c.direction_max,c.throttle_min,c.throttle_mid,c.throttle_max FROM vehicles v LEFT JOIN venues venue ON venue.id=v.bind_site LEFT JOIN vehicle_control_settings c ON c.serial_number=v.serial_number WHERE v.serial_number=? AND '.rc_vehicle_active_sql('v').($lock?' FOR UPDATE':''),[$serial]);
    if(count($rows)!==1)throw new RuntimeException('设备不存在或已删除',404);$v=$rows[0];
    $isMcn=($user['account_type']??'')==='mcn'||!empty($user['is_mcn']);
    if($isMcn){$members=debugQuery($db,'SELECT mv.venue_id FROM mcn_venues mv JOIN mcn_organizations m ON m.id=mv.mcn_id AND m.status=1 WHERE mv.mcn_id=? AND mv.status=1',[(int)$user['mcn_id']]);$allowed=array_map('intval',array_column($members,'venue_id'));if(!in_array((int)$v['bind_site'],$allowed,true))throw new RuntimeException('该设备不在本机构管理范围',403);}
    if((int)$user['role_id']>=3&&(int)$v['bind_site']!==(int)($user['venue_id']??0))throw new RuntimeException('请先切换到设备所属场地',403);
    $v['scope_readonly']=$isMcn&&($_COOKIE['venue_scope']??'all')==='all';
    $camera=debugQuery($db,'SELECT id,room_id FROM device_information WHERE CAST(id AS CHAR)=? LIMIT 2',[(string)$v['image_device_serial']]);
    if(!$camera)$camera=debugQuery($db,'SELECT id,room_id FROM device_information WHERE room_id=? LIMIT 2',[(string)$v['image_device_serial']]);
    $v['room_id']=count($camera)===1?(string)$camera[0]['room_id']:'';$v['camera_id']=count($camera)===1?(string)$camera[0]['id']:'';
    $v['profile']=deviceDebugProfile($v);return $v;
}
function debugRoomSingle($db,$v){
    if($v['room_id']===''||!preg_match('/^[A-Za-z0-9_.-]{1,32}$/D',$v['room_id']))throw new RuntimeException('没有有效前图传房间',409);
    $rows=debugQuery($db,"SELECT v.id FROM vehicles v WHERE ".rc_vehicle_active_sql('v')." AND (v.image_device_serial=? OR v.bk_image_device_serial=? OR (v.image_device_serial=? AND NOT EXISTS(SELECT 1 FROM device_information di WHERE CAST(di.id AS CHAR)=v.image_device_serial)) OR (v.bk_image_device_serial=? AND NOT EXISTS(SELECT 1 FROM device_information di WHERE CAST(di.id AS CHAR)=v.bk_image_device_serial)))",[$v['camera_id'],$v['camera_id'],$v['room_id'],$v['room_id']]);
    if(count($rows)!==1||(int)$rows[0]['id']!==(int)$v['id'])throw new RuntimeException('该图传房间关联多台设备，不能单独调试',409);
}
function debugLease($row,$v,$user,$token=null){
    if(!$row)return null;$states=json_decode($row['vehicle_states'],true);$state=is_array($states)?($states[0]??null):null;
    if(!is_array($state)||empty($state['debug_session'])||count($states)!==1||(int)$state['id']!==(int)$v['id']||(int)$row['operator_id']!==(int)$user['id'])return null;
    if($token!==null&&(!is_string($token)||!hash_equals($row['lock_token'],$token)))return null;
    $row['state']=$state;return $row;
}
function debugSafety($db,$redis,$v,$ownLease=false){
    if((int)$v['venue_banned']===1)throw new RuntimeException('场地封禁中，不能调试',409);
    if($v['status']==='离线'||$v['status']===null)throw new RuntimeException('设备不在线，不能开始调试',409);
    $state=transferState($db,[$v]);if($ownLease)unset($state['automation'][(int)$v['id']]);
    $reason=transferReason($redis,$v,$state);if($reason!=='')throw new RuntimeException($reason,409);
}
function debugAudit($user,$serial,$action,$result){error_log(json_encode(['time'=>date('Y-m-d H:i:s'),'admin_id'=>(int)$user['id'],'serial'=>$serial,'action'=>$action,'result'=>$result],JSON_UNESCAPED_UNICODE).PHP_EOL,3,__DIR__.'/device_debug.log');}
function debugSend($send,$room,$commands){
    $errors=[];
    foreach($commands as $command){try{list($raw,$error,$http)=$send('SendCustomCommand',['RoomId'=>$room,'FromUserId'=>'server_bot_1','MessageContent'=>$command],[],2);$data=json_decode((string)$raw,true);if($error||(int)$http!==200||!is_array($data)||(int)($data['Code']??-1)!==0||!empty($data['Data']['FailUsers']))throw new RuntimeException('指令发送未确认');}catch(Throwable $e){$errors[]=$command;}}
    if($errors)throw new RuntimeException('部分指令发送失败，设备实际停止状态未确认，请现场检查',502);
}
function handleDeviceDebug($db,$user,$session,$input,$method,$send,$openRedis=null){
    date_default_timezone_set('Asia/Shanghai');$redis=null;$transaction=false;$conn=$db->getConnection();$mutex=null;$mutexValue=null;
    $serial=$input['serial_number']??'';
    if(!is_string($serial)||!preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D',$serial))throw new RuntimeException('设备序列号无效',400);
    $csrf=hash_hmac('sha256','device_debug:'.$serial,$session);
    $open=function()use($openRedis){return $openRedis?$openRedis():transferOpenRedis();};
    try{
        if($method==='GET'){
            $v=debugContext($db,$user,$serial);$reason='';$lease=null;$canEdit=in_array((int)$user['role_id'],[1,2,3],true)&&!$v['scope_readonly'];
            try{debugRoomSingle($db,$v);$locks=debugQuery($db,'SELECT * FROM excavator_auto_run_locks WHERE room_id=?',[$v['room_id']]);$lease=debugLease($locks[0]??null,$v,$user);
                if(!$v['profile'])$reason='当前车型或控制参数未接入调试，仅展示设备信息';
                elseif((int)$v['image_transmission_type']!==1)$reason='当前图传类型未接入此调试通道';
                else{$redis=$open();debugSafety($db,$redis,$v,$lease!==null);if($locks&&!$lease)$reason='设备已有自动运行或其他账号的调试会话';elseif($lease&&($lease['state']['profile']??null)!==$v['profile'])$reason='调试配置已更新，请先结束原会话后重新开始';}
            }catch(Throwable $e){$reason=$e->getCode()===409?$e->getMessage():'设备安全状态读取失败';}
            return ['device'=>['serial_number'=>$serial,'name'=>$v['name'],'venue_id'=>(int)$v['bind_site'],'venue_name'=>$v['venue_name'],'status'=>$v['status'],'sharing_status'=>$v['sharing_status'],'car_type'=>$v['car_type']===null?null:(int)$v['car_type'],'room_id'=>$v['room_id']],'profile'=>$v['profile'],'can_begin'=>$canEdit&&$reason===''&&$lease===null,'blocked_reason'=>!$canEdit?'当前账号或全部场地汇总不可操作':$reason,'session'=>$lease?['lock_token'=>$lease['lock_token'],'expires_at'=>$lease['expires_at'],'expired'=>strtotime($lease['expires_at'])<=time()]:null,'csrf_token'=>$csrf,'server_time'=>date('Y-m-d H:i:s')];
        }
        if($method!=='POST')throw new RuntimeException('请求方式不支持',405);
        if(($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site'||!is_string($input['csrf_token']??null)||!hash_equals($csrf,$input['csrf_token']))throw new RuntimeException('请求校验失败，请刷新页面',403);
        $action=$input['action']??'';if(!in_array($action,['begin','heartbeat','pulse','hold','release','stop','finish'],true))throw new RuntimeException('调试操作无效',400);
        if(!in_array((int)$user['role_id'],[1,2,3],true))throw new RuntimeException('当前账号无设备调试权限',403);
        if(!$conn->begin_transaction())throw new RuntimeException('Transaction failed');$transaction=true;
        $actors=debugQuery($db,'SELECT role_id,account_type,mcn_id FROM admin_users WHERE id=? AND session_token=? FOR UPDATE',[(int)$user['id'],$session]);if(!$actors||(int)$actors[0]['role_id']!==(int)$user['role_id']||($actors[0]['account_type']??'single')!==($user['account_type']??'single')||(int)$actors[0]['mcn_id']!==(int)($user['mcn_id']??0))throw new RuntimeException('账号权限已变化，请重新登录',403);
        $v=debugContext($db,$user,$serial,true);if($v['scope_readonly'])throw new RuntimeException('请先切换到具体场地',403);debugRoomSingle($db,$v);
        $locks=debugQuery($db,'SELECT * FROM excavator_auto_run_locks WHERE room_id=? FOR UPDATE',[$v['room_id']]);
        if($action==='begin'){
            if(!$v['profile']||(int)$v['image_transmission_type']!==1)throw new RuntimeException('当前设备类型暂不支持调试',409);
            if($locks)throw new RuntimeException('设备已有运行或调试会话，请先结束原会话',409);
            $redis=$open();debugSafety($db,$redis,$v);
            $token=bin2hex(random_bytes(24));$states=[['id'=>(int)$v['id'],'sharing_status'=>$v['sharing_status'],'debug_session'=>true,'serial_number'=>$serial,'profile'=>$v['profile']]];
            debugQuery($db,"UPDATE vehicles SET sharing_status='未共享',updated_at=updated_at WHERE id=?",[(int)$v['id']],true);
            if(debugQuery($db,'INSERT INTO excavator_auto_run_locks (room_id,device_id,lock_token,operator_id,vehicle_states,acquired_at,heartbeat_at,expires_at) VALUES (?,?,?,?,?,NOW(),NOW(),DATE_ADD(NOW(),INTERVAL 2 MINUTE))',[$v['room_id'],$v['camera_id'],$token,(int)$user['id'],json_encode($states,JSON_UNESCAPED_UNICODE)],true)!==1)throw new RuntimeException('Debug lease creation failed');
            if(!$conn->commit())throw new RuntimeException('Commit failed');$transaction=false;debugAudit($user,$serial,'begin','unshared');return ['lock_token'=>$token,'expires_in_seconds'=>120,'message'=>'调试会话已开启，设备已切换为未共享'];
        }
        $lease=debugLease($locks[0]??null,$v,$user,$input['lock_token']??'');if(!$lease)throw new RuntimeException('调试会话凭证无效，未发送任何指令',409);
        $profile=$lease['state']['profile']??null;if(!is_array($profile)||empty($profile['stops']))throw new RuntimeException('会话控制参数异常，请联系管理员',409);
        if(in_array($action,['pulse','hold','heartbeat'],true)){
            if(strtotime($lease['expires_at'])<=time())throw new RuntimeException('调试会话已过期，请先结束调试',409);
            if($v['sharing_status']!=='未共享'||$profile!==$v['profile'])throw new RuntimeException('设备配置或共享状态已变化，请先结束调试',409);
        }
        if($action==='heartbeat'){
            debugQuery($db,'UPDATE excavator_auto_run_locks SET heartbeat_at=NOW(),expires_at=DATE_ADD(NOW(),INTERVAL 2 MINUTE) WHERE room_id=? AND lock_token=?',[$v['room_id'],$lease['lock_token']],true);if(!$conn->commit())throw new RuntimeException('Commit failed');$transaction=false;return ['message'=>'调试会话已续期'];
        }
        $redis=$open();$pulse=null;$duration=0;$releaseKey=null;
        if($action==='hold'||$action==='release'){
            $key=$input['action_key']??'';$press=$input['press_id']??'';
            if(!is_string($key)||!isset($profile['actions'][$key])||($profile['actions'][$key]['interaction']??'pulse')!=='hold'||!is_string($press)||!preg_match('/^[a-f0-9]{32}$/D',$press))throw new RuntimeException('长按调试参数无效',400);
            $pulse=$profile['actions'][$key];$releaseKey='device_debug:release:'.$lease['lock_token'].':'.$press;
            $redis->select(0);
            if($action==='release'){
                if(!$redis->set($releaseKey,'1',['ex'=>120]))throw new RuntimeException('松开信号保存失败，设备保持未共享',502);
                if(!$conn->commit())throw new RuntimeException('Commit failed');$transaction=false;
                debugSend($send,$v['room_id'],$pulse['stops']);debugAudit($user,$serial,'release:'.$key,'close_command_accepted');
                return ['message'=>'松开关闭指令已被发送接口接收','stops'=>$pulse['stops']];
            }
        }
        if($action==='pulse'||$action==='hold'){
            $key=$input['action_key']??'';$ms=$input['duration_ms']??'200';
            if($action==='pulse'&&(!is_string($key)||!isset($profile['actions'][$key])||($profile['actions'][$key]['interaction']??'pulse')==='hold'||!is_string($ms)||!ctype_digit($ms)||(int)$ms<100||(int)$ms>500))throw new RuntimeException('点动指令或时长无效',400);
            $pulse=$profile['actions'][$key];$duration=$action==='hold'?2000:(int)$ms;debugSafety($db,$redis,$v,true);$redis->select(0);$mutex='device_debug:pulse:'.$v['room_id'];$mutexValue=bin2hex(random_bytes(16));if(!$redis->set($mutex,$mutexValue,['nx','ex'=>30])){$mutex=null;throw new RuntimeException('上一条动作尚未结束，请稍后重试',409);}
            if($action==='hold'&&!$redis->set('device_debug:press:'.$lease['lock_token'].':'.$press,'1',['nx','ex'=>120]))throw new RuntimeException('该次按压已处理，请松开后重试',409);
        }
        if(!$conn->commit())throw new RuntimeException('Commit failed');$transaction=false;
        if($action==='pulse'||$action==='hold'){
            $failure=null;$autoStopped=false;$activated=false;
            try{
                if($action==='hold'){
                    if(!$redis->get($releaseKey)){
                        $deadline=microtime(true)+$duration/1000;debugSend($send,$v['room_id'],$pulse['commands']);$activated=true;
                        while(!$redis->get($releaseKey)&&microtime(true)<$deadline)usleep(25000);
                        $autoStopped=!$redis->get($releaseKey);
                    }
                }else{debugSend($send,$v['room_id'],$pulse['commands']);$activated=true;usleep($duration*1000);}
            }catch(Throwable $e){$failure=$e;}
            finally{try{debugSend($send,$v['room_id'],$pulse['stops']);}catch(Throwable $e){$failure=$e;}if($releaseKey!==null){try{$redis->set($releaseKey,'1',['ex'=>120]);}catch(Throwable $ignore){}}}
            debugAudit($user,$serial,$action.':'.$key,$failure?'unconfirmed':'accepted_with_stop');if($failure)throw $failure;
            return ['message'=>$autoStopped?'已达到2秒调试上限，关闭指令已补发，请松开按钮':(!$activated?'已收到松开信号，本次未发送开启指令，关闭指令已补发':'动作及关闭指令已被发送接口接收，设备执行状态以现场观察为准'),'commands'=>$activated?$pulse['commands']:[],'stops'=>$pulse['stops'],'auto_stopped'=>$autoStopped];
        }
        debugSend($send,$v['room_id'],$profile['stops']);debugAudit($user,$serial,$action,'stop_commands_accepted');
        if($action==='stop')return ['message'=>'全部停止指令已被发送接口接收，设备保持未共享'];
        $redis->select(0);if($redis->exists('device_debug:pulse:'.$v['room_id']))throw new RuntimeException('停止指令已发送，点动请求仍在收尾，请稍后再次结束调试',409);
        if(!$conn->begin_transaction())throw new RuntimeException('Transaction failed');$transaction=true;
        debugContext($db,$user,$serial,true);
        $current=debugQuery($db,'SELECT * FROM excavator_auto_run_locks WHERE room_id=? FOR UPDATE',[$v['room_id']]);$current=debugLease($current[0]??null,$v,$user,$lease['lock_token']);if(!$current)throw new RuntimeException('会话已变化，未恢复共享',409);
        if($redis->exists('device_debug:pulse:'.$v['room_id']))throw new RuntimeException('点动仍在收尾，设备继续保持未共享，请稍后结束调试',409);
        $vehicles=debugQuery($db,'SELECT id,is_banned,sharing_status,bind_site FROM vehicles WHERE id=? AND '.rc_vehicle_active_sql().' FOR UPDATE',[(int)$v['id']]);if(count($vehicles)!==1)throw new RuntimeException('设备已删除，未恢复共享',409);
        $now=$vehicles[0];$restore=(int)$now['is_banned']===0&&$now['sharing_status']==='未共享'&&(string)$now['bind_site']===(string)$v['bind_site']?$current['state']['sharing_status']:$now['sharing_status'];
        debugQuery($db,'UPDATE vehicles SET sharing_status=?,updated_at=updated_at WHERE id=?',[$restore,(int)$v['id']],true);debugQuery($db,'DELETE FROM excavator_auto_run_locks WHERE room_id=? AND lock_token=?',[$v['room_id'],$lease['lock_token']],true);if(!$conn->commit())throw new RuntimeException('Commit failed');$transaction=false;return ['message'=>'停止指令已发送，调试会话已结束','sharing_status'=>$restore];
    }finally{if($transaction)$conn->rollback();if($redis){if($mutex!==null){try{$redis->select(0);$redis->eval("if redis.call('GET',KEYS[1])==ARGV[1] then return redis.call('DEL',KEYS[1]) end return 0",[$mutex,$mutexValue],1);}catch(Throwable $ignore){}}$redis->close();}}
}
