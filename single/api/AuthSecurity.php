<?php
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    return;
}

function authSecurityIp($server) {
    $ip=$server['REMOTE_ADDR'] ?? '';
    if (!is_string($ip) || filter_var($ip,FILTER_VALIDATE_IP)===false) return 'unknown';
    $packed=inet_pton($ip);
    if (strlen($packed)===16 && substr($packed,0,12)===str_repeat("\0",10)."\xff\xff") $packed=substr($packed,12);
    return inet_ntop($packed);
}

class PasswordAttemptGuard {
    private $redis;
    private $prefix;
    private $limits;
    public function __construct($realm,$redis=null,$prefix='password_auth_guard:v1:') {
        if ($redis===null) {
            $redis=new Redis();
            if (!$redis->connect('127.0.0.1',6379,2)) throw new RuntimeException('Limiter unavailable');
            $redis->setOption(Redis::OPT_READ_TIMEOUT,2);
            $redis->select(3);
        }
        $this->redis=$redis;$this->prefix=$prefix.$realm.':';
        // Account failures / window, IP failures / window, request budgets.
        $this->limits=$realm==='admin'?[3,300,10,600,30,120,300]:[10,900,30,900,60,240,1000];
    }
    public function begin($identity,$ip) {
        $name=function_exists('mb_strtolower')?mb_strtolower(trim($identity),'UTF-8'):strtolower(trim($identity));
        $packed=@inet_pton($ip);$ipScope=$packed!==false && strlen($packed)===16?bin2hex(substr($packed,0,8)).'/64':$ip;
        $p=$this->prefix;$a=hash('sha256',$name);$i=hash('sha256',$ipScope);
        $keys=[$p.'fail-account:'.$a,$p.'fail-ip:'.$i,$p.'inflight:'.$a,$p.'requests-ip-minute:'.$i,$p.'requests-global-minute',$p.'requests-ip-hour:'.$i];
        $token=bin2hex(random_bytes(16));
        $lua=<<<'LUA'
local periods={60,60,3600}
local maxwait=0
for k=4,6 do
    local n=redis.call('INCR',KEYS[k])
    if n==1 then redis.call('EXPIRE',KEYS[k],periods[k-3]) end
    if n>tonumber(ARGV[k+2]) then maxwait=math.max(maxwait,math.max(redis.call('TTL',KEYS[k]),1)) end
end
if maxwait>0 then return {0,maxwait,'request_limit'} end
if tonumber(redis.call('GET',KEYS[1]) or '0')>=tonumber(ARGV[2]) then return {0,math.max(redis.call('TTL',KEYS[1]),1),'account_failures'} end
if tonumber(redis.call('GET',KEYS[2]) or '0')>=tonumber(ARGV[4]) then return {0,math.max(redis.call('TTL',KEYS[2]),1),'ip_failures'} end
if not redis.call('SET',KEYS[3],ARGV[1],'NX','EX',30) then return {0,math.max(redis.call('TTL',KEYS[3]),1),'inflight'} end
return {1,0,'allowed'}
LUA;
        $args=array_merge($keys,[$token],$this->limits);
        $r=$this->redis->eval($lua,$args,count($keys));
        if (!is_array($r) || count($r)!==3) throw new RuntimeException('Limiter protocol failure');
        return ['allowed'=>(int)$r[0]===1,'retry_after'=>(int)$r[1],'reason'=>$r[2],'token'=>$token,'keys'=>array_slice($keys,0,3)];
    }
    public function stepStore() {return $this->redis;}
    // Password accepted, second step outstanding. Release only the in-flight
    // marker and retain all failure counters until full authentication.
    public function defer($ticket) {
        return (int)$this->redis->eval("if redis.call('GET',KEYS[1])==ARGV[1] then return redis.call('DEL',KEYS[1]) end return 0",[$ticket['keys'][2],$ticket['token']],1)===1;
    }
    public function finish($ticket,$success) {
        $lua=<<<'LUA'
if redis.call('GET',KEYS[3])~=ARGV[1] then return 0 end
if ARGV[2]=='1' then
    redis.call('DEL',KEYS[1])
else
    local a=redis.call('INCR',KEYS[1]);if a==1 then redis.call('EXPIRE',KEYS[1],ARGV[3]) end
    local i=redis.call('INCR',KEYS[2]);if i==1 then redis.call('EXPIRE',KEYS[2],ARGV[4]) end
end
redis.call('DEL',KEYS[3])
return 1
LUA;
        return (int)$this->redis->eval($lua,array_merge($ticket['keys'],[$ticket['token'],$success?'1':'0',$this->limits[1],$this->limits[3]]),3)===1;
    }
}

function authSecurityToken() {return bin2hex(random_bytes(32));}
function authSecurityLog($event,$identity,$extra=[]) {
    error_log('password_security '.json_encode(array_merge(['event'=>$event,'identity_hash'=>substr(hash('sha256',strtolower(trim((string)$identity))),0,16),'ip'=>authSecurityIp($_SERVER),'route'=>parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)],$extra),JSON_UNESCAPED_UNICODE));
}
function authSecurityQuery($connection,$sql,$params=[],$write=false) {
    $stmt=$connection->prepare($sql);
    if (!$stmt) throw new RuntimeException('Database prepare failed');
    try {
        if ($params) {$types=str_repeat('s',count($params));$stmt->bind_param($types,...$params);}
        if (!$stmt->execute()) throw new RuntimeException('Database operation failed');
        if ($write) return $stmt->affected_rows;
        $result=$stmt->get_result();
        if (!$result) throw new RuntimeException('Database result failed');
        return $result->fetch_all(MYSQLI_ASSOC);
    } finally {$stmt->close();}
}
function authSecuritySessionUid($connection,$token) {
    if (!is_string($token) || $token==='' || strlen($token)>255) return 0;
    $rows=authSecurityQuery($connection,'SELECT uid, deleted FROM users WHERE token = ? LIMIT 2',[$token]);
    return count($rows)===1 && (int)$rows[0]['deleted']===0 ? (int)$rows[0]['uid'] : 0;
}
function authSecuritySqlTokenAllowed($connection,$sql,$params) {
    // Legacy handlers perform their own token lookups. Validate their token before
    // returning rows, without changing their SQL or their JSON response contracts.
    if (!preg_match('/^\s*SELECT\b/i',$sql) || !preg_match('/\bFROM\s+`?users`?\b/i',$sql)) return true;
    if (!preg_match('/\b(?:WHERE|AND|OR)\s*\(*\s*(?:[a-z_][a-z0-9_]*\.)?`?token`?\s*=\s*/i',$sql,$m,PREG_OFFSET_CAPTURE)) return true;
    $start=$m[0][1]+strlen($m[0][0]);$rest=substr($sql,$start);
    if (substr($rest,0,1)==='?') {
        $index=substr_count(substr($sql,0,$start),'?');$values=array_values($params);$token=$values[$index]??null;
    } elseif (preg_match('/^[\'"]([A-Za-z0-9_.|:=+\/-]{1,255})[\'"]/',$rest,$literal)) {$token=$literal[1];}
    else {return false;}
    return authSecuritySessionUid($connection,$token)>0;
}
class AuthSecurityGuardedStatement extends mysqli_stmt {
    private $securityConnection;
    private $securitySql;
    private $securityParams=[];
    private $securityDenied=false;
    public function __construct($connection,$sql) {
        $this->securityConnection=$connection;$this->securitySql=$sql;
        parent::__construct($connection,$sql);
    }
    public function bind_param($types,&...$params) {
        $this->securityParams=&$params;
        return parent::bind_param($types,...$params);
    }
    public function execute() {
        if (!$this->securityDenied && !authSecuritySqlTokenAllowed($this->securityConnection,$this->securitySql,$this->securityParams)) {
            // Legacy callers expect a native result even for an invalid token.
            // A zero-row SELECT preserves that contract without exposing users.
            $this->securityDenied=true;
            if (!parent::prepare('SELECT 1 FROM DUAL WHERE 1 = 0')) return false;
        }
        return parent::execute();
    }
}
function authSecurityPrepare($connection,$sql) {
    if (preg_match('/^\s*SELECT\b/i',$sql) && preg_match('/\bFROM\s+`?users`?\b/i',$sql) && preg_match('/`?token`?\s*=/i',$sql)) {
        $stmt=new AuthSecurityGuardedStatement($connection,$sql);
        return $stmt->errno ? false : $stmt;
    }
    return $connection->prepare($sql);
}
function authSecurityPasswordMatches($submitted,$stored,$mode='plain') {
    if (!is_string($submitted) || !is_string($stored) || $stored==='') return false;
    if (preg_match('/^[a-f0-9]{32}$/i',$stored)) {
        if ($mode==='legacy_hash') return preg_match('/^[a-f0-9]{32}$/i',$submitted) && hash_equals(strtolower($stored),strtolower($submitted));
        return hash_equals(strtolower($stored),md5($submitted));
    }
    return $mode==='plain' && password_verify($submitted,$stored);
}
function authSecurityAppReply($profile,$success,$message,$extra=[],$code=null) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if ($profile==='ios') {
        $body=['code'=>$code??($success?0:1003),'success'=>$success,'msg'=>$message,'data'=>$extra?:new stdClass()];
    } elseif ($success) {$body=array_merge(['code'=>0,'success'=>true,'message'=>$message],$extra);}
    else {$body=array_merge(['status'=>'error','success'=>false,'message'=>$message],$extra);}
    echo json_encode($body,JSON_UNESCAPED_UNICODE);
}
function authSecurityAppLogin($db,$profile,$input,$mode='plain') {
    $identity=is_array($input)?($input[$profile==='ios'?'phone':'phone_number']??''):'';
    $password=is_array($input)?($input['password']??''):'';
    if (!is_string($identity) && !is_int($identity)) $identity='';$identity=(string)$identity;
    if ($identity==='' || strlen($identity)>128 || preg_match('/[\x00-\x1f\x7f]/',$identity) || !is_string($password) || $password==='' || strlen($password)>1024) {
        authSecurityAppReply($profile,false,'手机号或密码错误');return;
    }
    if ($profile==='ios' && !preg_match('/^1\d{10}$/D',$identity)) {authSecurityAppReply($profile,false,'手机号格式不正确',[],1002);return;}
    $guard=null;$ticket=null;
    try {
        $guard=new PasswordAttemptGuard('app');$ticket=$guard->begin($identity,authSecurityIp($_SERVER));
        if (!$ticket['allowed']) {authSecurityLog('blocked',$identity,['reason'=>$ticket['reason']]);authSecurityAppReply($profile,false,'登录尝试过于频繁，请稍后重试',['retry_after'=>$ticket['retry_after']]);return;}
        $connection=$db->getConnection();
        $rows=authSecurityQuery($connection,'SELECT * FROM users WHERE phone_number = ? AND unionid IS NULL AND deleted = 0 LIMIT 2',[$identity]);
        $user=count($rows)===1?$rows[0]:null;
        if (!$user || (int)$user['deleted']!==0 || !authSecurityPasswordMatches($password,(string)$user['password'],$mode)) {
            $guard->finish($ticket,false);authSecurityLog('failure',$identity);authSecurityAppReply($profile,false,'手机号或密码错误');return;
        }
        $token=authSecurityToken();
        $changed=authSecurityQuery($connection,'UPDATE users SET token = ?, last_login = NOW(), last_login_ip = ? WHERE uid = ? AND password = ? AND deleted = 0',[$token,authSecurityIp($_SERVER),$user['uid'],$user['password']],true);
        if ($changed!==1) throw new RuntimeException('Concurrent account change');
        $guard->finish($ticket,true);authSecurityLog('success',$identity);
        if ($profile==='ios') {
            setcookie('session_token',$token,['expires'=>time()+604800,'path'=>'/','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Lax']);
            authSecurityAppReply($profile,true,'登录成功',['uid'=>$user['uid'],'phone'=>$user['phone_number'],'nickname'=>$user['nickname']??'','role_id'=>$user['role_id']??null]);
        } else {authSecurityAppReply($profile,true,'登录成功',['token'=>$token]);}
    } catch (Throwable $e) {
        if ($guard && $ticket && $ticket['allowed']) {try{$guard->finish($ticket,false);}catch(Throwable $ignored){}}
        authSecurityLog('unavailable',$identity,['error_type'=>get_class($e)]);authSecurityAppReply($profile,false,'登录服务暂时繁忙，请稍后重试');
    }
}

function authSecurityAdminReply($success,$message,$data=[],$extra=[]) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    echo json_encode(array_merge(['code'=>$success?0:1,'msg'=>$message,'data'=>$data],$extra),JSON_UNESCAPED_UNICODE);
}
function rcAdminOtpCheck($id,$code) {
    if(!is_string($code) || strlen($code)>6) return 'invalid';
    $s=@stream_socket_client('unix:///run/rc-otp/check.sock',$errno,$err,1);
    if (!$s) return 'error';
    stream_set_timeout($s,2);
    $req=json_encode(['id'=>(int)$id,'code'=>$code]);
    if ($req===false || @fwrite($s,$req."\n")!==strlen($req)+1) { fclose($s); return 'error'; }
    $state=trim((string)@fgets($s,64));
    fclose($s);
    return in_array($state,['verified','invalid','required','unprovisioned','reused','limited'],true)?$state:'error';
}
function authSecurityAdminLogin($db,$input) {
    $guard=null;$ticket=null;$username='';
    try {
        require_once '/www/secure/rc-parts/admin-step-20261225.php';
        $guard=new PasswordAttemptGuard('admin');
        $step=new AdminLoginStep($guard->stepStore(),'rc',$input);
        $username=$step->pending()?$step->name():($input['username']??'');
        $password=$step->pending()?'':($input['password']??'');
        if (!is_scalar($username) || !is_string($password) || (string)$username==='' || (!$step->pending() && $password==='') || strlen((string)$username)>128 || strlen($password)>1024) {authSecurityAdminReply(false,'用户名或密码错误');return;}
        $username=(string)$username;
        $ticket=$guard->begin($username,authSecurityIp($_SERVER));
        if (!$ticket['allowed']) {authSecurityLog('blocked',$username,['reason'=>$ticket['reason']]);authSecurityAdminReply(false,'登录尝试过于频繁，请稍后重试',[],['retry_after'=>$ticket['retry_after']]);return;}
        $c=$db->getConnection();
        $rows=authSecurityQuery($c,"SELECT au.id,au.role_id,au.username,au.password,au.account_type,CASE WHEN au.account_type='mcn' THEN COALESCE(mo.status,0) ELSE 1 END account_status FROM admin_users au LEFT JOIN mcn_organizations mo ON mo.id=au.mcn_id WHERE au.username=? LIMIT 2",[$username]);
        $user=count($rows)===1?$rows[0]:null;
        $dummy='$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid=$step->pending() ? $step->matches($user) : password_verify($password,$user['password']??$dummy);
        if (!$user || !$valid || (int)$user['account_status']!==1) {$guard->finish($ticket,false);authSecurityLog('failure',$username);authSecurityAdminReply(false,'用户名或密码错误');return;}
        if (!isset($user['role_id'])) throw new RuntimeException('Admin role unavailable');
        if ((int)$user['role_id']===1) {
            if (!$step->pending()) {
                if (!$guard->defer($ticket)) throw new RuntimeException('Login guard unavailable');
                $step->issue($user);
            }
            $state=rcAdminOtpCheck($user['id'],$input['verification']??'');
            authSecurityLog('mfa_'.$state,$username,['admin_id'=>(int)$user['id']]);
            if ($state!=='verified') {
                $guard->finish($ticket,false);
                $messages=['invalid'=>'动态码错误，请核对账号和手机时间','required'=>'超级管理员必须输入六位动态码','unprovisioned'=>'请先联系运维领取独立绑定二维码','reused'=>'请等待下一组动态码','limited'=>'动态码错误次数过多，请稍后重试'];
                AdminLoginStep::reply($messages[$state]??'动态码验证暂不可用，请稍后重试',[],in_array($state,['invalid','reused','required'],true)?4601:4603);
            }
        }
        if ($step->pending()) $step->consume();
        // Existing backend endpoints use one token per account. Keep it while any current session is valid.
        $account = [$user['id'], $user['password'], (int)$user['role_id']];
        authSecurityQuery(
            $c,
            "UPDATE admin_users
                SET session_token = CASE
                        WHEN session_token IS NULL OR TRIM(session_token) = '' OR session_expires <= NOW()
                        THEN ? ELSE session_token
                    END,
                    session_expires = GREATEST(COALESCE(session_expires, NOW()), DATE_ADD(NOW(), INTERVAL 30 DAY))
              WHERE id = ? AND password = ? AND role_id = ?",
            array_merge([authSecurityToken()], $account),
            true
        );
        // Read the token selected by the atomic update, including concurrent or same-second logins.
        $sessionRows = authSecurityQuery(
            $c,
            'SELECT session_token FROM admin_users WHERE id = ? AND password = ? AND role_id = ? AND session_expires > NOW()',
            $account
        );
        $token = $sessionRows[0]['session_token'] ?? '';
        if (!is_string($token) || trim($token) === '') throw new RuntimeException('Concurrent admin change');
        if (session_status()!==PHP_SESSION_ACTIVE) session_start();session_regenerate_id(true);$_SESSION['user_id']=$user['username'];
        $cookie=['expires'=>time()+2592000,'path'=>'/','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Lax'];
        setcookie('session_token',$token,$cookie);$cookie['httponly']=false;
        setcookie('venue_scope',$user['account_type']==='mcn'?'all':'single',$cookie);$cookie['expires']=time()-3600;setcookie('selected_venue_id','',$cookie);
        $guard->finish($ticket,true);authSecurityLog('success',$username);authSecurityAdminReply(true,'登录成功',['access_token'=>$token]);
    } catch(Throwable $e) {
        if($guard && $ticket && $ticket['allowed']) {try{$guard->finish($ticket,false);}catch(Throwable $ignored){}}
        authSecurityLog('unavailable',(string)$username,['error_type'=>get_class($e)]);authSecurityAdminReply(false,'登录服务暂时繁忙，请稍后重试');
    }
}

function authSecuritySameOrigin() {
    if (strtolower($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site') return false;
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    if ($origin==='') return true;
    $parts=parse_url($origin);$host=strtolower($_SERVER['HTTP_HOST']??'');
    if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme']??''),['http','https'],true)) return false;
    $originHost=strtolower($parts['host']).(isset($parts['port'])?':'.$parts['port']:'');
    return hash_equals($host,$originHost);
}
function authSecurityAdminChange($db,$input) {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !authSecuritySameOrigin()) {authSecurityAdminReply(false,'请求无效');return;}
    $session=$_COOKIE['session_token']??'';$user=is_string($session)&&$session!==''?$db->getUserBySessionToken($session):null;
    if (!$user || empty($user['id'])) {authSecurityAdminReply(false,'登录已失效，请重新登录');return;}
    $old=$input['oldPassword']??'';$new=$input['password']??'';
    if (!is_string($old) || !is_string($new) || $old==='' || strlen($old)>1024 || strlen($new)<8 || strlen($new)>128) {authSecurityAdminReply(false,'新密码需为8至128个字符');return;}
    if (isset($input['repassword']) && $input['repassword']!==$new) {authSecurityAdminReply(false,'新密码和确认密码不匹配');return;}
    $guard=null;$ticket=null;
    try {
        $guard=new PasswordAttemptGuard('admin');$ticket=$guard->begin('change:'.$user['id'],authSecurityIp($_SERVER));
        if(!$ticket['allowed']) {authSecurityAdminReply(false,'尝试过于频繁，请稍后重试',[],['retry_after'=>$ticket['retry_after']]);return;}
        if(!password_verify($old,(string)$user['password'])) {$guard->finish($ticket,false);authSecurityAdminReply(false,'当前密码错误');return;}
        $token=authSecurityToken();$hash=password_hash($new,PASSWORD_DEFAULT);
        $n=authSecurityQuery($db->getConnection(),'UPDATE admin_users SET password=?, session_token=?, session_expires=DATE_ADD(NOW(),INTERVAL 30 DAY) WHERE id=? AND password=?',[$hash,$token,$user['id'],$user['password']],true);
        if($n!==1)throw new RuntimeException('Concurrent password change');
        setcookie('session_token',$token,['expires'=>time()+2592000,'path'=>'/','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Lax']);
        $guard->finish($ticket,true);authSecurityLog('admin_password_changed',(string)$user['id']);authSecurityAdminReply(true,'密码修改成功，其他旧会话已失效');
    } catch(Throwable $e) {
        if($guard&&$ticket&&$ticket['allowed']){try{$guard->finish($ticket,false);}catch(Throwable $ignored){}}
        authSecurityLog('password_change_unavailable',(string)$user['id'],['error_type'=>get_class($e)]);authSecurityAdminReply(false,'修改失败，请稍后重试');
    }
}
function authSecurityAppChange($db,$input,$token) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    $out=function($code,$message){echo json_encode(['code'=>$code,'msg'=>$message],JSON_UNESCAPED_UNICODE);};
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){$out(405,'Method Not Allowed');return;}
    $guard=null;$ticket=null;$uid=0;
    try {
        $c=$db->getConnection();$uid=authSecuritySessionUid($c,$token);
        if(!$uid){$out(400,'登录已失效，请重新登录');return;}
        $new=$input['new_password']??'';$old=$input['old_password']??'';
        if(!is_string($old)||!is_string($new)||strlen($old)>1024||strlen($new)>128||$new===''){$out(400,'密码格式无效');return;}
        $hashed=preg_match('/^[a-f0-9]{32}$/i',$new)===1;
        if(!$hashed&&strlen($new)<8){$out(400,'新密码至少8个字符');return;}
        $newHash=$hashed?strtolower($new):md5($new);
        if(in_array($newHash,[md5('123456'),md5('12345678'),md5('password')],true)){$out(400,'请勿使用常见弱密码');return;}
        $guard=new PasswordAttemptGuard('app');$ticket=$guard->begin('change:'.$uid,authSecurityIp($_SERVER));
        if(!$ticket['allowed']){$out(400,'尝试过于频繁，请稍后重试');return;}
        $rows=authSecurityQuery($c,'SELECT password FROM users WHERE uid=? AND deleted=0 LIMIT 1',[$uid]);
        if(!$rows)throw new RuntimeException('Account unavailable');
        $stored=(string)$rows[0]['password'];
        if($stored!==''&&!authSecurityPasswordMatches($old,$stored,'legacy_hash')&&!authSecurityPasswordMatches($old,$stored,'plain')){$guard->finish($ticket,false);$out(400,'旧密码不正确');return;}
        $n=authSecurityQuery($c,'UPDATE users SET password=?,token=? WHERE uid=? AND password <=> ? AND deleted=0',[$newHash,authSecurityToken(),$uid,$rows[0]['password']],true);
        if($n!==1)throw new RuntimeException('Concurrent password change');
        $guard->finish($ticket,true);authSecurityLog('app_password_changed',(string)$uid);$out(200,'密码更改成功，请重新登录');
    }catch(Throwable $e){
        if($guard&&$ticket&&$ticket['allowed']){try{$guard->finish($ticket,false);}catch(Throwable $ignored){}}
        authSecurityLog('password_change_unavailable',(string)$uid,['error_type'=>get_class($e)]);$out(500,'修改失败，请稍后重试');
    }
}
