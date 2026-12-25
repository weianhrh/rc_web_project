<?php
require_once __DIR__.'/../lib/PlatformFundsStep.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') PlatformFundsStep::enforce('venue_debit');
require_once '../Database.php';
require_once '../RedisHelper.php';

// 创建数据库连接
$database = new Database();

// 从会话中获取 session_token
$session_token = $_COOKIE['session_token'] ?? null;

// 验证 session_token 并获取用户信息
if (!$session_token) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或会话已过期', 'data' => []]);
    exit;
}

$user = $database->getUserBySessionToken($session_token);

// 检查用户是否存在和权限获取
if (!$user || !$user['role_id']) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或无权访问', 'data' => []]);
    exit;
}

$role_id  = (int)$user['role_id'];
$venue_id = $user['venue_id'];
$username = $user['username'];


// ✅ 处理 POST 请求：清除能量（支持指定数量）
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId       = $_POST['uid'] ?? null;
    $amountProvided = array_key_exists('amount', $_POST);
    $rawEnergyAmount = $amountProvided ? $_POST['amount'] : null;
    $energyAmount = null;

    if (!$userId) {
        echo json_encode(['code' => 1003, 'msg' => '缺少用户ID']);
        exit;
    }

    // 指定清除数量时，只允许大于 0 的有限数字。
    // 必须在后端校验，避免通过抓包提交负数导致“减负数反而增加能量”。
    if ($amountProvided) {
        if (!is_scalar($rawEnergyAmount)
            || trim((string)$rawEnergyAmount) === ''
            || !is_numeric($rawEnergyAmount)) {
            echo json_encode(['code' => 1004, 'msg' => '清除能量必须是大于0的数字']);
            exit;
        }

        $energyAmount = (float)$rawEnergyAmount;
        if (!is_finite($energyAmount) || $energyAmount <= 0) {
            echo json_encode(['code' => 1004, 'msg' => '清除能量必须是大于0的数字']);
            exit;
        }
    }

    // 清除余额和写入能量变动记录必须同时成功。
    $database->beginTransaction();
    try {
        $sql = "SELECT energy FROM energy_records WHERE user_uid = ? AND venue_id = ? FOR UPDATE";
        $result = $database->query($sql, [$userId, $venue_id]);
        if ($result === false) {
            throw new Exception('查询当前能量失败');
        }

        $currentEnergy = $result ? floatval($result[0]['energy']) : 0.0;
        $newEnergy = $amountProvided
            ? max(0, $currentEnergy - $energyAmount)
            : 0.0;

        if ($result) {
            $updateSql = "UPDATE energy_records SET energy = ? WHERE user_uid = ? AND venue_id = ?";
            $updateResult = $database->query($updateSql, [$newEnergy, $userId, $venue_id], true);
            if ($updateResult === false) {
                throw new Exception('更新能量失败');
            }
        }

        // energy_change 使用负数表示减少，并记录准确的变动前后余额。
        $removedEnergy = $currentEnergy - $newEnergy;
        if ($removedEnergy > 0) {
            $reason = '场地清除能量，操作人员：' . $username;
            $changeSql = "INSERT INTO energy_changes
                (user_uid, venue_id, energy_change, balance_after_change, reason, balance_before_change)
                VALUES (?, ?, ?, ?, ?, ?)";
            $changeResult = $database->query(
                $changeSql,
                [$userId, $venue_id, -$removedEnergy, $newEnergy, $reason, $currentEnergy],
                true
            );
            if ($changeResult === false) {
                throw new Exception('写入能量变动记录失败');
            }
        }

        $database->commit();
    } catch (Throwable $e) {
        $database->rollBack();
        error_log('getUserList clear energy failed: ' . $e->getMessage());
        echo json_encode(['code' => 1005, 'msg' => '清除能量失败']);
        exit;
    }

    if ($amountProvided) {
        $msg = '已减少 ' . ($currentEnergy - $newEnergy) . ' 单位能量';
    } else {
        $msg = '已清空能量，本次实际减少 ' . ($currentEnergy - $newEnergy) . ' 单位';
    }

    echo json_encode(['code' => 0, 'msg' => '清除能量成功', 'detail' => $msg]);
    exit;
}


// 获取搜索条件和分页参数
$id       = $_GET['id'] ?? '';
$username = $_GET['username'] ?? '';
$phone    = $_GET['phone'] ?? '';
$page     = isset($_GET['page']) ? (int)$_GET['page'] : 1;   // 当前页码，默认为第一页
$limit    = isset($_GET['limit']) ? (int)$_GET['limit'] : 20; // 每页显示条数，默认为20
$invitation_code = $_GET['invitation_code'] ?? '';
$is_streamer     = $_GET['is_streamer'] ?? '';
$streamer_venue = trim($_GET['streamer_venue'] ?? '');
$ip = $_GET['ip'] ?? '';
if (!is_string($ip)) {
    echo json_encode(['code' => 400, 'msg' => 'IP格式不正确']);
    exit;
}
$ip = trim($ip);
if ($ip !== '') {
    if (!in_array($role_id, [1, 2], true)) {
        echo json_encode(['code' => 403, 'msg' => '仅管理员可以按IP查询用户']);
        exit;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        echo json_encode(['code' => 400, 'msg' => 'IP格式不正确']);
        exit;
    }
    $ip = inet_ntop(inet_pton($ip));
}
// 计算分页的起始位置
$offset = ($page - 1) * $limit;

// 构造基础 SQL（不再限制 deleted）
if (!in_array($role_id, [1, 2], true)) {
    // 非管理员
    $sql = "SELECT uid AS id,
                   (unionid IS NULL) AS can_reset_password,
                   nickname AS username,
                   IFNULL(headimgurl, 'https://rcwulian.cn/img/logo.png') AS avatar,
                   created_at,
                   wallet,
                   gold_balance,
                   last_login AS jointime,
                   deleted,
               IFNULL(is_mute, 0) AS is_mute
            FROM users
            WHERE 1=1";
} else {
    // 管理员
    $sql = "SELECT uid AS id,
                   (unionid IS NULL) AS can_reset_password,
                   nickname AS username,
                   IFNULL(headimgurl, 'https://rcwulian.cn/img/logo.png') AS avatar,
                   phone_number AS phone,
                   sex,
                   wallet,
                   gold_balance,
                   invitation_code,
                   register_ip,
                   last_login_ip,
                   created_at,
                   last_login AS jointime,
                   deleted,
                   terrace,
                   IFNULL(is_streamer, 0) AS is_streamer,
                   streamer_venue,
               IFNULL(is_mute, 0) AS is_mute
            FROM users
            WHERE 1=1";
}

// 条件查询
$params = [];
$filterSql = '';
if ($ip !== '') {
    $filterSql .= ' AND (register_ip = ? OR last_login_ip = ?)';
    $params[] = $ip;
    $params[] = $ip;
}

if ($id !== '') {
    $filterSql .= " AND uid = ?";
    $params[] = $id;
}

if ($username !== '') {
    $filterSql .= " AND nickname LIKE ?";
    $params[] = "%$username%";
}

if ($phone !== '') {
    $filterSql .= " AND phone_number LIKE ?";
    $params[] = "%$phone%";
}

if ($invitation_code !== '') {
    $filterSql .= " AND invitation_code LIKE ?";
    $params[] = "%$invitation_code%";
}

if ($is_streamer !== '') {
    if ($is_streamer === '1,2') {
        $filterSql .= " AND IFNULL(is_streamer, 0) IN (1,2)";
    } elseif ($is_streamer === '0' || $is_streamer === '1' || $is_streamer === '2') {
        $filterSql .= " AND IFNULL(is_streamer, 0) = ?";
        $params[] = (int)$is_streamer;
    }
}

if ($streamer_venue !== '' && ctype_digit($streamer_venue)) {
    $filterSql .= " AND streamer_venue = ?";
    $params[] = (int)$streamer_venue;
}

// 拼接筛选条件
$sql .= $filterSql;

// 先准备 count，注意要在 LIMIT 参数加入前复制 params
$countSql = "SELECT COUNT(*) AS count FROM users WHERE 1=1" . $filterSql;
$countParams = $params;

// 添加排序和分页
$sql .= " ORDER BY created_at DESC LIMIT ?, ?";
$params[] = $offset;
$params[] = $limit;

// 执行列表查询
$result = $database->query($sql, $params);

// 执行总数查询
$countResult = $database->query($countSql, $countParams);
$totalCount  = $countResult ? $countResult[0]['count'] : 0;

// 为每个用户查询能量（不区分管理员 / 非管理员，统一加上 energy 字段）
if ($result) {
    foreach ($result as $key => $u) {
        if (is_array($u) && array_key_exists('id', $u)) {
            $queryBalance = "SELECT energy FROM energy_records WHERE user_uid = ? AND venue_id = ?";
            $energyResult = $database->query($queryBalance, [$u['id'], $venue_id]);
            $u['energy']  = $energyResult ? $energyResult[0]['energy'] : '0.00';  // 没记录默认为0
            $result[$key] = $u;
        }
    }
}

if ($result !== false) {
    echo json_encode([
        'code'  => 0,
        'msg'   => '',
        'count' => $totalCount,
        'can_view_login_ip' => in_array($role_id, [1, 2], true),
        'can_reset_password' => in_array($role_id, [1, 2], true),
        'can_reset_nickname' => in_array($role_id, [1, 2], true),
        'data'  => $result
    ]);
} else {
    echo json_encode([
        'code'  => 1,
        'msg'   => '获取用户列表失败',
        'count' => 0,
        'data'  => []
    ]);
}

$database->close();
?>
