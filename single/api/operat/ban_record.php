<?php
require_once '../Database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function violationMediaReply($code, $message, $data = []) {
    echo json_encode(['code' => $code, 'msg' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function violationMediaSignature($user, $sessionToken, $venueId, $nonce) {
    $scope = implode(':', [
        'rc-mcn-violation-media-v1',
        (int)$user['id'],
        (int)$user['mcn_id'],
        $venueId,
        hash('sha256', $sessionToken),
        $nonce,
    ]);
    // The server-held login hash signs the grant and changing the password invalidates it.
    return hash_hmac('sha256', $scope, $user['password']);
}

function violationMediaIsUnlocked($user, $sessionToken, $venueId, $token) {
    if (empty($user['password']) || !is_string($token)
        || !preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/', $token, $parts)) {
        return false;
    }

    return hash_equals(violationMediaSignature($user, $sessionToken, $venueId, $parts[1]), $parts[2]);
}

function violationMediaCheckPassword($user, $password) {
    require_once __DIR__ . '/../RedisHelper.php';
    $redis = new RedisHelper();
    try {
        $redis->connect('127.0.0.1', 6379, 2);
        $redis->selectDb(3);
        $client = $redis->getNative();
        $key = 'rc:mcn:violation-media:attempts:' . (int)$user['id'];
        $script = <<<'LUA'
local attempts = redis.call('incr', KEYS[1])
if attempts == 1 then redis.call('expire', KEYS[1], 300) end
return attempts
LUA;
        $attempts = (int)$client->eval($script, [$key], 1);
        if ($attempts <= 0) {
            throw new RuntimeException('Violation media attempt counter unavailable');
        }
        if ($attempts > 5) {
            return 429;
        }
        if (!password_verify($password, (string)($user['password'] ?? ''))) {
            return 403;
        }
        $client->del($key);
        return 0;
    } finally {
        $redis->close();
    }
}

function violationMediaDetails($rows) {
    if (!$rows) {
        return [];
    }
    foreach ($rows as &$row) {
        $row['has_violation_media'] = (bool)$row['has_violation_media'];
    }
    unset($row);
    return $rows;
}

function logSql($sql, $params = []) {
    $logFile = __DIR__ . '/sql_log.txt';
    $timestamp = date('Y-m-d H:i:s');
    $param_str = json_encode($params, JSON_UNESCAPED_UNICODE);
    $logEntry = "[$timestamp] SQL: $sql\nParams: $param_str\n\n";
    file_put_contents($logFile, $logEntry, FILE_APPEND);
}

function normalizeLimitDateTime($value, $isEnd = false) {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }

    // 兼容 datetime-local 传来的 2026-07-01T00:00
    $value = str_replace('T', ' ', $value);

    // 只有日期时，开始时间补 00:00:00，结束时间补 23:59:59
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $value . ($isEnd ? ' 23:59:59' : ' 00:00:00');
    }

    // 只有到分钟时补秒
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
        return $value . ':00';
    }

    return $value;
}

function isBeforeLimitDateTime($value, $limitDateTime) {
    $value = normalizeLimitDateTime($value, false);
    if ($value === '') {
        return false;
    }

    $time = strtotime($value);
    $limit = strtotime($limitDateTime);

    if ($time === false || $limit === false) {
        return false;
    }

    return $time < $limit;
}

$database = new Database();
$session_token = defined('RC_AUDIT_USER') ? platform_csrf() : ($_COOKIE['session_token'] ?? null);

if (!defined('RC_AUDIT_USER') && (!is_string($session_token) || $session_token === '')) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或会话已过期', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$user = defined('RC_AUDIT_USER') ? RC_AUDIT_USER : $database->getUserBySessionToken($session_token);

if (!$user || !$user['role_id']) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或无权访问', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * venue_id 支持：
 * - 不传：非 get_default 时默认查当前用户场地
 * - all / 空字符串：查全部场地
 * - 数字：查指定场地
 */
$role_id = intval($user['role_id'] ?? 0);
$user_venue_id = intval($user['venue_id'] ?? 0);
$username = trim($user['username'] ?? '');
// MCN identity comes only from the authenticated account, never query parameters.
$isMcnAccount = !empty($user['is_mcn']) || ($user['account_type'] ?? 'single') === 'mcn';
$isVenueLimited = $isMcnAccount || $role_id === 3 || $role_id === 4;
if ($isVenueLimited && $user_venue_id <= 0) {
    violationMediaReply(403, '当前账号未绑定场地，无法查看违规记录');
}
if ($isMcnAccount) {
    $mcnId = (int)($user['mcn_id'] ?? 0);
    if ($mcnId <= 0 || empty($user['id'])) {
        violationMediaReply(403, 'MCN机构不存在或已停用');
    }
    try {
        $membership = $database->query(
            "SELECT mv.venue_id FROM mcn_venues mv
             INNER JOIN mcn_organizations mo ON mo.id = mv.mcn_id AND mo.status = 1
             WHERE mv.mcn_id = ? AND mv.venue_id = ? AND mv.status = 1
             LIMIT 1",
            [$mcnId, $user_venue_id]
        );
        if ($membership === false) {
            throw new RuntimeException('MCN venue query failed');
        }
    } catch (Throwable $e) {
        error_log('Violation media MCN venue lookup failed: ' . $e->getMessage());
        violationMediaReply(500, '场地权限查询失败，请稍后重试');
    }
    if (!$membership) {
        violationMediaReply(403, '无权查看当前场地的违规记录');
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$isMcnAccount) {
        violationMediaReply(403, '当前账号无需进行此验证');
    }
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($contentType !== 'application/json' || ($origin !== '' && $origin !== 'https://open.rcwulian.cn')) {
        violationMediaReply(403, '请求来源无效，请从违规记录页面操作');
    }
    $input = json_decode(file_get_contents('php://input'), true);
    $password = $input['password'] ?? null;
    if (!is_string($password) || $password === '' || strlen($password) > 4096) {
        violationMediaReply(400, '请输入当前 MCN 机构的登录密码');
    }
    try {
        $result = violationMediaCheckPassword($user, $password);
        if ($result === 429) {
            violationMediaReply(429, '尝试次数过多，请稍后再试');
        }
        if ($result === 403) {
            violationMediaReply(403, '登录密码不正确，请重试');
        }
        $nonce = bin2hex(random_bytes(16));
        $signature = violationMediaSignature($user, $session_token, $user_venue_id, $nonce);
        violationMediaReply(0, '验证成功', ['violation_media_token' => $nonce . '.' . $signature]);
    } catch (Throwable $e) {
        error_log('Violation media password validation unavailable: ' . get_class($e));
        violationMediaReply(500, '暂时无法验证密码，请稍后重试');
    }
}

$canViewViolationMedia = !$isMcnAccount || violationMediaIsUnlocked(
    $user,
    $session_token,
    $user_venue_id,
    $_SERVER['HTTP_X_VIOLATION_MEDIA_TOKEN'] ?? ''
);
$deviceImageSelect = $canViewViolationMedia ? 'db.image_url' : 'NULL AS image_url';
$venueImageSelect = $canViewViolationMedia
    ? 'vb.image_url, vb.image_url_2, vb.image_url_3, vb.image_url AS image1, vb.image_url_2 AS image2, vb.image_url_3 AS image3'
    : 'NULL AS image_url, NULL AS image_url_2, NULL AS image_url_3, NULL AS image1, NULL AS image2, NULL AS image3';

/**
 * 针对指定后台账号隐藏 2026 年 7 月之前的违规记录数据
 * 账号：cc0123456
 */
$limitUsers = ['cc0123456'];
$visibleFrom = '2026-07-01 00:00:00';
$isDateLimitedUser = in_array($username, $limitUsers, true);

$raw_venue_id = $_GET['venue_id'] ?? null;
$venue_id = null;

if ($raw_venue_id !== null && $raw_venue_id !== '' && $raw_venue_id !== 'all') {
    $venue_id = intval($raw_venue_id);
}

$get_default = isset($_GET['get_default']) && $_GET['get_default'] == '1';

if ($isVenueLimited) {
    $venue_id = $user_venue_id;
}

$start_date = $_GET['start_date'] ?? null;
$end_date = $_GET['end_date'] ?? null;

// ✅ 默认时间区间：近一周，含今天在内 7 天
if (!$start_date) {
    $start_date = date('Y-m-d 00:00:00', strtotime('-6 days'));
}
if (!$end_date) {
    $end_date = date('Y-m-d 23:59:59');
}

$start_date = normalizeLimitDateTime($start_date, false);
$end_date = normalizeLimitDateTime($end_date, true);

if ($isDateLimitedUser) {
    // 如果查询结束时间早于 2026-07-01，直接返回空数据
    if ($end_date !== '' && isBeforeLimitDateTime($end_date, $visibleFrom)) {
        echo json_encode([
            'code' => 0,
            'msg' => '查询成功',
            'data' => [
                'total_bans' => 0,
                'device_count' => 0,
                'venue_count' => 0,
                'voice_room_count' => 0,
                'device_bans' => [],
                'venue_bans' => [],
                'voice_room_bans' => [],
                'venue_stats' => [],
                'start_date' => $start_date,
                'end_date' => $end_date,
                'selected_venue_id' => null,
                'role_id' => $role_id,
                'is_venue_limited' => $isVenueLimited,
                'requires_violation_media_password' => $isMcnAccount,
                'can_view_violation_media' => $canViewViolationMedia,
                'visible_from' => $visibleFrom
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 没传开始时间，或者开始时间早于 2026-07-01，都强制从 2026-07-01 开始查
    if ($start_date === '' || isBeforeLimitDateTime($start_date, $visibleFrom)) {
        $start_date = $visibleFrom;
    }
}

/**
 * 查询范围：
 * - get_default=1 且 venue_id=all/不传：查全部场地
 * - get_default=1 且 venue_id=数字：查指定场地
 * - 不传 get_default 但传 venue_id：查指定场地
 * - 都不传：查当前登录用户绑定场地
 */
$selectedVenueId = null;

if ($isVenueLimited) {
    // ✅ 场地方永远只能看自己的场地
    $selectedVenueId = $user_venue_id;
} else {
    if ($get_default) {
        // 管理员等角色：venue_id 为空表示全部场地
        $selectedVenueId = $venue_id;
    } elseif ($venue_id !== null) {
        $selectedVenueId = $venue_id;
    } else {
        $selectedVenueId = intval($user['venue_id'] ?? 0);
    }

    // 非 role_id=3 or 4，如果没有有效场地 ID，则表示全部场地
    if ($selectedVenueId <= 0) {
        $selectedVenueId = null;
    }
}

$device_details = [];
$venue_details = [];
$voice_room_details = [];
$venue_stats = [];
$device_count = 0;
$venue_count = 0;
$voice_room_count = 0;

try {
    // =========================
    // 设备封禁记录
    // =========================
    $deviceWhere = "db.created_at BETWEEN ? AND ?";
    $deviceParams = [$start_date, $end_date];

    if ($selectedVenueId !== null) {
        $deviceWhere .= " AND db.venue_id = ?";
        $deviceParams[] = $selectedVenueId;
    }

    $sql_device_detail = "
        SELECT 
            v.venue_name,
            vh.name,
            db.venue_id,
            db.serial_number,
            db.created_at,
            {$deviceImageSelect},
            LOWER(TRIM(COALESCE(db.image_url, ''))) NOT IN ('', 'null') AS has_violation_media,
            db.ban_duration,
            db.ban_end_time,
            db.ban_reason
        FROM device_bans db
        LEFT JOIN vehicles vh ON db.serial_number = vh.serial_number
        LEFT JOIN venues v ON v.id = db.venue_id
        WHERE {$deviceWhere}
        ORDER BY db.created_at DESC
    ";
    logSql($sql_device_detail, $deviceParams);
    $device_details = $database->query($sql_device_detail, $deviceParams);

    $sql_device_count = "
        SELECT COUNT(*) AS total
        FROM device_bans db
        WHERE {$deviceWhere}
    ";
    $device_count_result = $database->query($sql_device_count, $deviceParams);
    $device_count = intval($device_count_result[0]['total'] ?? 0);

    // =========================
    // 场地封禁记录
    // =========================
    $venueWhere = "vb.created_at BETWEEN ? AND ?";
    $venueParams = [$start_date, $end_date];

    if ($selectedVenueId !== null) {
        $venueWhere .= " AND vb.venue_id = ?";
        $venueParams[] = $selectedVenueId;
    }

    $sql_venue_detail = "
        SELECT 
            v.venue_name,
            vb.venue_id,
            NULL AS serial_number,
            vb.created_at,

            {$venueImageSelect},
            (LOWER(TRIM(COALESCE(vb.image_url, ''))) NOT IN ('', 'null')
                OR LOWER(TRIM(COALESCE(vb.image_url_2, ''))) NOT IN ('', 'null')
                OR LOWER(TRIM(COALESCE(vb.image_url_3, ''))) NOT IN ('', 'null')) AS has_violation_media,

            vb.ban_duration,
            vb.ban_end_time,
            vb.ban_reason
        FROM venue_bans vb
        LEFT JOIN venues v ON vb.venue_id = v.id
        WHERE {$venueWhere}
        ORDER BY vb.created_at DESC
    ";
    logSql($sql_venue_detail, $venueParams);
    $venue_details = $database->query($sql_venue_detail, $venueParams);

    $sql_venue_count = "
        SELECT COUNT(*) AS total
        FROM venue_bans vb
        WHERE {$venueWhere}
    ";
    $venue_count_result = $database->query($sql_venue_count, $venueParams);
    $venue_count = intval($venue_count_result[0]['total'] ?? 0);

    // =========================
    // 语音房封禁记录
    // voice_room_ban_records 字段：
    // venue_id、ban_duration、ban_start_time、ban_end_time、status、operator、ban_reason
    // =========================
    $voiceRoomWhere = "vr.ban_start_time BETWEEN ? AND ?";
    $voiceRoomParams = [$start_date, $end_date];

    if ($selectedVenueId !== null) {
        $voiceRoomWhere .= " AND vr.venue_id = ?";
        $voiceRoomParams[] = $selectedVenueId;
    }

    $sql_voice_room_detail = "
        SELECT
            v.venue_name,
            NULL AS name,
            vr.venue_id,
            NULL AS serial_number,
            vr.ban_start_time AS created_at,
            NULL AS image_url,
            0 AS has_violation_media,
            vr.ban_duration,
            vr.ban_end_time,
            vr.ban_reason,
            vr.status AS ban_status,
            vr.operator AS operator_uid
        FROM voice_room_ban_records vr
        LEFT JOIN venues v ON vr.venue_id = v.id
        WHERE {$voiceRoomWhere}
        ORDER BY vr.ban_start_time DESC
    ";
    logSql($sql_voice_room_detail, $voiceRoomParams);
    $voice_room_details = $database->query($sql_voice_room_detail, $voiceRoomParams);

    $sql_voice_room_count = "
        SELECT COUNT(*) AS total
        FROM voice_room_ban_records vr
        WHERE {$voiceRoomWhere}
    ";
    $voice_room_count_result = $database->query($sql_voice_room_count, $voiceRoomParams);
    $voice_room_count = intval($voice_room_count_result[0]['total'] ?? 0);

    // =========================
    // 当前时间区间内，每个场地违规次数
    // 统计：设备封禁 + 场地封禁 + 语音房封禁
    // =========================
    $statsDeviceWhere = "db.created_at BETWEEN ? AND ?";
    $statsVenueWhere = "vb.created_at BETWEEN ? AND ?";
    $statsVoiceRoomWhere = "vr.ban_start_time BETWEEN ? AND ?";
    $statsDeviceParams = [$start_date, $end_date];
    $statsVenueParams = [$start_date, $end_date];
    $statsVoiceRoomParams = [$start_date, $end_date];

    if ($selectedVenueId !== null) {
        $statsDeviceWhere .= " AND db.venue_id = ?";
        $statsVenueWhere .= " AND vb.venue_id = ?";
        $statsVoiceRoomWhere .= " AND vr.venue_id = ?";
        $statsDeviceParams[] = $selectedVenueId;
        $statsVenueParams[] = $selectedVenueId;
        $statsVoiceRoomParams[] = $selectedVenueId;
    }

    $sql_venue_stats = "
        SELECT
            x.venue_id,
            COALESCE(v.venue_name, '未知场地') AS venue_name,
            SUM(CASE WHEN x.ban_type = 'device' THEN 1 ELSE 0 END) AS device_count,
            SUM(CASE WHEN x.ban_type = 'venue' THEN 1 ELSE 0 END) AS venue_count,
            SUM(CASE WHEN x.ban_type = 'voice_room' THEN 1 ELSE 0 END) AS voice_room_count,
            COUNT(*) AS total_count
        FROM (
            SELECT
                db.venue_id,
                'device' AS ban_type
            FROM device_bans db
            WHERE {$statsDeviceWhere}

            UNION ALL

            SELECT
                vb.venue_id,
                'venue' AS ban_type
            FROM venue_bans vb
            WHERE {$statsVenueWhere}

            UNION ALL

            SELECT
                vr.venue_id,
                'voice_room' AS ban_type
            FROM voice_room_ban_records vr
            WHERE {$statsVoiceRoomWhere}
        ) x
        LEFT JOIN venues v ON v.id = x.venue_id
        GROUP BY x.venue_id, v.venue_name
        ORDER BY total_count DESC
    ";
    $statsParams = array_merge($statsDeviceParams, $statsVenueParams, $statsVoiceRoomParams);
    logSql($sql_venue_stats, $statsParams);
    $venue_stats = $database->query($sql_venue_stats, $statsParams);

    $total_count = $device_count + $venue_count + $voice_room_count;

    echo json_encode([
        'code' => 0,
        'msg' => '查询成功',
        'data' => [
            'total_bans' => $total_count,
            'device_count' => $device_count,
            'venue_count' => $venue_count,
            'voice_room_count' => $voice_room_count,
            'device_bans' => violationMediaDetails($device_details),
            'venue_bans' => violationMediaDetails($venue_details),
            'voice_room_bans' => violationMediaDetails($voice_room_details),
            'venue_stats' => $venue_stats ?: [],
            'start_date' => $start_date,
            'end_date' => $end_date,
            'selected_venue_id' => $selectedVenueId,
            'role_id' => $role_id,
            'is_venue_limited' => $isVenueLimited,
            'requires_violation_media_password' => $isMcnAccount,
            'can_view_violation_media' => $canViewViolationMedia,
            'visible_from' => $isDateLimitedUser ? $visibleFrom : ''
        ]
    ], JSON_UNESCAPED_UNICODE);
    exit;

} catch (Exception $e) {
    echo json_encode([
        'code' => 500,
        'msg' => '服务器异常：' . $e->getMessage(),
        'data' => []
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
