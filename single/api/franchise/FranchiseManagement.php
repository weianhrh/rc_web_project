<?php
// 开启会话
session_start();

require_once __DIR__.'/../Database.php';
header('Cache-Control: no-store');
// 创建数据库连接
$database = new Database();

// 获取 session_token
$session_token = $_COOKIE['session_token'] ?? null;

if (!$session_token) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或会话已过期', 'data' => []]);
    exit;
}

// 验证用户信息
$user = $database->getUserBySessionToken($session_token);
if (!$user || !$user['role_id']) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或无权访问', 'data' => []]);
    exit;
}

$role_id = $user['role_id'];
if (!in_array((int)$role_id, [1, 2], true)) {
    echo json_encode(['code' => 1003, 'msg' => '没有权限管理后台账号', 'data' => []]);
    exit;
}

// 获取请求方法
$method = $_SERVER['REQUEST_METHOD'];
$canFranchise = (int)$role_id===1 && (int)$user['id']!==206 &&
    ($user['account_type']??'')==='single' && empty($user['mcn_id']) &&
    !defined('RC_JOINT_REVIEW') && !defined('KWX_JOINT_REVIEW');

if ($method === 'POST') {
    // 获取 action 参数
    $action = $_POST['action'] ?? '';

    // ===== 1) 新增用户 =====
    $createFranchise = $action==='adduser' && ($_POST['role']??'')==='3';
    if ($action === 'adduser' && !$createFranchise) {
        if (($_POST['role']??'')!=='4') {
            echo json_encode(['code'=>1003,'msg'=>'此处仅可新增加盟商或主播','data'=>[]],JSON_UNESCAPED_UNICODE);
            exit;
        }
        // 获取请求参数
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        $role     = $_POST['role'] ?? '3';      // 默认为加盟商
        $venue_id = $_POST['venue_id'] ?? null; // 场地 ID
        $uid      = $_POST['uid'] ?? null;      // 绑定的用户 uid

        if (!$username || !$password) {
            echo json_encode(['code' => 1, 'msg' => '用户名或密码不能为空', 'data' => []]);
            exit;
        }

        // 密码加密
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $roleInt        = (int)$role;
        if ((int)$role_id !== 1 && !in_array($roleInt, [3, 4], true)) {
            echo json_encode(['code' => 1003, 'msg' => '当前账号无权创建该角色', 'data' => []]);
            exit;
        }

        try {




            // 获取数据库连接
            $conn = $database->getConnection();
            if (!$conn) {
                throw new Exception("数据库连接失败");
            }

            // ===== 先根据 venue_id 查出 venue_name =====
            $venue_name = null;
            if (!empty($venue_id)) {
                $vs = $conn->prepare("SELECT venue_name FROM venues WHERE id = ? LIMIT 1");
                if ($vs) {
                    $vs->bind_param("i", $venue_id);
                    $vs->execute();
                    $res = $vs->get_result();
                    if ($row = $res->fetch_assoc()) {
                        $venue_name = $row['venue_name'];
                    }
                    $vs->close();
                }
            }








            // 把 venue_name 一起写入
            $insertSql = "INSERT INTO admin_users (
                username,
                password,
                role_id,
                venue_id,
                venue_name,
                uid,
                created_at,
                updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())";

            $params = [
                $username,
                $hashedPassword,
                $roleInt,
                $venue_id,
                $venue_name,
                $uid
            ];



            $stmt = $conn->prepare($insertSql);
            if (!$stmt) {
                throw new Exception("SQL准备失败: " . $conn->error);
            }

            // s(s) s(s) i(i) s(venue_id 当字符串) s(venue_name) s(uid)
            $stmt->bind_param("ssisss", $username, $hashedPassword, $roleInt, $venue_id, $venue_name, $uid);

            if (!$stmt->execute()) {
                throw new RuntimeException('insert failed', $stmt->errno);
            }

            echo json_encode(['code' => 0, 'msg' => '添加成功', 'data' => []]);
            exit;

        } catch (Throwable $e) {
            error_log(sprintf('[rc-account] create failed actor=%d errno=%d', $user['id'], $e->getCode()));
            $msg = (int)$e->getCode()===1062 ? '用户名已存在，请更换用户名' : '未能创建账号，请检查角色、主播 UID 和所属场地';
            echo json_encode(['code'=>1,'msg'=>$msg,'data'=>[]],JSON_UNESCAPED_UNICODE);
            exit;
        }
    } elseif ($action === 'updateuser' || $createFranchise) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        require_once __DIR__.'/../AuthSecurity.php';
        $reply = static function($code,$msg) {
            echo json_encode(['code'=>$code,'msg'=>$msg,'data'=>[]],JSON_UNESCAPED_UNICODE);
            exit;
        };
        if (!authSecuritySameOrigin() || (empty($_SERVER['HTTP_ORIGIN']) && ($_SERVER['HTTP_SEC_FETCH_SITE']??'')!=='same-origin')
            || ($_SERVER['HTTP_X_RC_EDIT']??'')!=='1') {
            $reply(1003,'请从 RC 后台刷新账号管理页面后再提交');
        }
        if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') $reply(1003,'请从安全登录页提交。');
        if (($createFranchise || ($_POST['role']??'')==='3') && !$canFranchise) $reply(1003,'只有超级管理员可以操作加盟商。');
        $keys=$createFranchise?['role','username','uid','venue_id']:['id','revision','role','username','uid','venue_id'];
        foreach ($keys as $field) {
            if (!isset($_POST[$field]) || !is_string($_POST[$field])) $reply(1,'编辑资料不完整，请刷新后重试');
        }
        $pw=$_POST['password']??'';
        $otp=$_POST['otp']??'';
        if (!is_string($pw) || !is_string($otp) || strlen($otp)>6) $reply(1,'输入格式无效');
        if ($createFranchise && (strlen($pw)<12 || trim($pw)!==$pw || !preg_match('/[a-zA-Z]/',$pw)
            || !preg_match('/[0-9]/',$pw) || $pw===$_POST['username'])) {
            $reply(1,'请设置至少 12 位、包含字母和数字的独立密码，首尾不留空格。');
        }
        if ($pw!=='' && (strlen($pw)<8 || strlen($pw)>72 || strpos($pw,chr(0))!==false)) {
            $reply(1,'新密码长度须为 8 至 72 字节');
        }
        $request=['actor'=>(int)$user['id'],'proof'=>hash('sha256',$session_token),'otp'=>$otp];
        $request['operation']=$createFranchise?'create_franchise':'edit';
        $request['peer']=authSecurityIp($_SERVER);
        foreach ($keys as $key) $request[$key]=$_POST[$key];
        if ($pw!=='') {
            $request['pw']=password_hash($pw,PASSWORD_BCRYPT,['cost'=>10]);
            if (!$request['pw']) $reply(500,'密码处理失败，请重试');
        }
        $line=json_encode($request,JSON_UNESCAPED_UNICODE);
        if ($line===false || strlen($line)>4096) $reply(1,'表单内容超出限制或格式无效');
        session_write_close();
        $socket=@stream_socket_client('unix:///run/rc-acct/edit.sock',$errno,$error,2);
        if (!$socket) $reply(500,'账号保存服务暂不可用，请稍后重试');
        stream_set_timeout($socket,10);
        $ok=@fwrite($socket,$line."\n")===strlen($line)+1;
        $raw=$ok ? @fgets($socket,4096) : false;
        fclose($socket);
        $result=json_decode((string)$raw,true);
        if (!is_array($result) || !isset($result['code'],$result['msg'])) $reply(500,'未收到保存结果，请刷新列表核对后重试');
        $reply((int)$result['code'],$result['msg']);

    } elseif ($action === 'loadingdata') {
        try {
            $query = "SELECT
                id,
                username,
                role_id,
                venue_name,
                venue_id,
                uid,
                created_at,
                updated_at,
                account_type,
                SHA2(JSON_ARRAY(id,username,role_id,venue_id,uid,account_type,mcn_id,updated_at),256) AS edit_version
            FROM admin_users" . ((int)$role_id === 1 ? "" : " WHERE account_type <> 'mcn' AND role_id IN (3,4)");

            $stmt = $database->getConnection()->prepare($query);
            $stmt->execute();
            $result = $stmt->get_result();

            $list = [];
            if ($result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $list[] = $row;
                }
            }

            echo json_encode(['code' => 200, 'msg' => '数据加载成功', 'data' => $list, 'franchise_write'=>$canFranchise]);
        } catch (Exception $e) {
            echo json_encode(['code' => 500, 'msg' => '读取失败，请刷新后重试', 'data' => []]);
        }

    // ===== 4) 场地列表 =====
    } elseif ($action === 'get_venues') {
        try {
            $query = "SELECT id, venue_name FROM venues";
            $stmt = $database->getConnection()->prepare($query);
            $stmt->execute();
            $result = $stmt->get_result();

            $list = [];
            if ($result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $list[] = $row;
                }
            }

            echo json_encode(['code' => 200, 'msg' => '场地数据加载成功', 'data' => $list]);
        } catch (Exception $e) {
            echo json_encode(['code' => 500, 'msg' => '读取失败，请刷新后重试', 'data' => []]);
        }

    // ===== 5) 角色列表 =====
    } elseif ($action === 'get_role') {
        try {
            $query = "SELECT id, role_name FROM roles";
            $stmt = $database->getConnection()->prepare($query);
            $stmt->execute();
            $result = $stmt->get_result();

            $list = [];
            if ($result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $list[] = $row;
                }
            }

            echo json_encode(['code' => 200, 'msg' => '角色数据加载成功', 'data' => $list]);
        } catch (Exception $e) {
            echo json_encode(['code' => 500, 'msg' => '读取失败，请刷新后重试', 'data' => []]);
        }

    } else {
        echo json_encode(['code' => 1, 'msg' => '无效的 action 参数', 'data' => []]);
    }

} else {
    echo json_encode(['code' => 1, 'msg' => '无效请求，仅支持 POST 请求', 'data' => []]);
}
?>
