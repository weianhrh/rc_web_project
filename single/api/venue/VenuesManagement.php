<?php 
//  /api/venue/VenuesManagement.php
require_once '../Database.php';  
require_once '../RedisHelper.php';
require_once __DIR__ . '/../lib/vehicle_deletion.php';
 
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
 function genInviteCode($venueId) {
    $n = intval($venueId);
    if ($n <= 0) return "----";
    if ($n < 10) return "100" . $n;       // 5 => 1005
    if ($n < 100) return "10" . $n;       // 55 => 1055
    if ($n < 1000) return "1" . $n;       // 555 => 1555
    return substr(strval($n), -4);        // >=1000 取后4位
}

// ================================
// 同步 DR 海外场地配置
// ================================
define('DR_SYNC_VENUE_URL', 'https://open.nodistanceco.com/api/venue/receive_rc_venue.php');
define('DR_SYNC_TOKEN', 'd051cddb5a8ca9792b30bdddda431abb572a32638f9b36e2e90503e1535ecefd');

function calcVenueStatusNum($venueStatus)
{
    $venueStatus = trim((string)$venueStatus);

    if ($venueStatus === '休息中') {
        return 1;
    }

    if ($venueStatus === '直播中') {
        return 2;
    }

    return 0; // 默认营业中
}

function normalizeVenueLevel($level)
{
    $level = strtoupper(trim((string)$level));
    $allowed = ['S', 'A', 'B', 'C', 'D'];

    return in_array($level, $allowed, true) ? $level : 'A';
}

function syncVenueToDr($payload)
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => DR_SYNC_VENUE_URL,
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json; charset=utf-8',
            'Authorization: Bearer ' . DR_SYNC_TOKEN,
        ],
        CURLOPT_POSTFIELDS => $json,
    ]);

    $response = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErr) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'error' => $curlErr,
            'response' => $response,
        ];
    }

    $decoded = json_decode($response, true);

    if ($httpCode !== 200) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'error' => 'DR接口HTTP状态异常',
            'response' => $response,
        ];
    }

    if (!is_array($decoded)) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'error' => 'DR接口返回不是JSON',
            'response' => $response,
        ];
    }

    return [
        'ok' => isset($decoded['code']) && intval($decoded['code']) === 0,
        'http_code' => $httpCode,
        'msg' => $decoded['msg'] ?? '',
        'data' => $decoded['data'] ?? null,
        'response' => $decoded,
    ];
}

function removeVenueFromUserVenueListCaches($venueId)
{
    $venueId = intval($venueId);

    $result = [
        'ok' => false,
        'checked_keys' => 0,
        'changed_keys' => 0,
        'removed_items' => 0,
        'error' => ''
    ];

    if ($venueId <= 0) {
        $result['error'] = 'venueId无效';
        return $result;
    }

    if (!class_exists('Redis')) {
        $result['error'] = 'Redis扩展不存在';
        return $result;
    }

    try {
        $redis = new Redis();

        $ok = @$redis->connect('127.0.0.1', 6379, 1.5);
        if (!$ok) {
            $result['error'] = 'Redis连接失败';
            return $result;
        }

        $redis->select(0);

        $pattern = 'venue_info:list:v2:uid:*';
        $keys = $redis->keys($pattern);

        if (!is_array($keys)) {
            $keys = [];
        }

        foreach ($keys as $key) {
            $result['checked_keys']++;

            $raw = $redis->get($key);
            if ($raw === false || $raw === '') {
                continue;
            }

            $json = json_decode($raw, true);
            if (!is_array($json) || !isset($json['data']) || !is_array($json['data'])) {
                continue;
            }

            $oldCount = count($json['data']);

            $json['data'] = array_values(array_filter($json['data'], function ($item) use ($venueId) {
                return intval($item['id'] ?? 0) !== $venueId;
            }));

            $newCount = count($json['data']);
            $removed = $oldCount - $newCount;

            if ($removed > 0) {
                $ttl = $redis->ttl($key);
                $newRaw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if ($ttl > 0) {
                    $redis->setex($key, $ttl, $newRaw);
                } else {
                    $redis->set($key, $newRaw);
                }

                $result['changed_keys']++;
                $result['removed_items'] += $removed;
            }
        }

        $redis->close();

        $result['ok'] = true;
        return $result;

    } catch (Exception $e) {
        $result['error'] = $e->getMessage();
        return $result;
    }
}

$role_id = $user['role_id']; 
header('Content-Type: application/json; charset=utf-8'); 
 
// 获取请求方法 
$method = $_SERVER['REQUEST_METHOD']; 
if ($method === 'POST') { 
    // 获取 action 参数 
    $action = $_POST['action'] ?? ''; 
 
    // 场地置顶：复用 APP 的 pinned_at 微秒时间排序，仅管理员可操作。
    if ($action === 'set_venue_pin') {
        if (!in_array((int)$role_id, [1, 2], true)) {
            echo json_encode(['code' => 403, 'msg' => '仅管理员可以设置场地置顶']);
            exit;
        }
        $venueId = filter_var($_POST['venue_id'] ?? null, FILTER_VALIDATE_INT);
        $pin = $_POST['is_pinned'] ?? null;
        if (!$venueId || $venueId < 1 || !in_array($pin, ['0', '1'], true)) {
            echo json_encode(['code' => 400, 'msg' => '场地ID或置顶参数无效']);
            exit;
        }
        try {
            $venue = $database->query('SELECT id FROM venues WHERE id = ? LIMIT 1', [$venueId]);
            if ($venue === false) {
                throw new Exception('venue lookup failed');
            }
            if (!$venue) {
                echo json_encode(['code' => 404, 'msg' => '场地不存在']);
                exit;
            }
            $sql = $pin === '1'
                ? 'UPDATE venues SET is_pinned = 1, pinned_at = CURRENT_TIMESTAMP(6) WHERE id = ? LIMIT 1'
                : 'UPDATE venues SET is_pinned = 0, pinned_at = NULL WHERE id = ? LIMIT 1';
            $result = $database->query($sql, [$venueId], true);
            if ($result === false) {
                throw new Exception('venue pin update failed');
            }
            echo json_encode(['code' => 200, 'msg' => $pin === '1' ? '已置顶，将排在置顶场地最前面' : '已取消置顶']);
        } catch (Throwable $e) {
            error_log('set_venue_pin: ' . $e->getMessage());
            echo json_encode(['code' => 500, 'msg' => '置顶设置失败，请确认已导入置顶升级SQL后重试']);
        }
        exit;
    }

    if ($action === 'addvenues') { 
        // 获取请求参数 
        $venue_name = $_POST['venue_name'] ?? ''; 
        $image_url = $_POST['image_url'] ?? ''; 
        $venue_description = $_POST['venue_description'] ?? null; 
        $venue_tags = $_POST['venue_tags'] ?? null; 
        $venue_type = $_POST['venue_type'] ?? 1; 
        $event_id = 0; // 默认活动id为0 
        $start_time = $_POST['start_time'] ?? '10:00 - 21:00'; 
        $queue_length = 0; // 默认排队人数为0 
        $venue_status = $_POST['venue_status'] ?? '营业中'; 
        $live_stream_url = $_POST['live_stream_url'] ?? null; 
        $show_live_stream = $_POST['show_live_stream'] ?? 0; 
        $is_claw_machine_venue = isset($_POST['is_claw_machine_venue']) ? intval($_POST['is_claw_machine_venue']) : 0;
        $venue_level = normalizeVenueLevel($_POST['venue_level'] ?? 'A');
        
        
        $sync_overseas = isset($_POST['sync_overseas']) && strval($_POST['sync_overseas']) === '1';

        // 这些字段当前添加表单里没有，就给默认值
        $venue_status_num = calcVenueStatusNum($venue_status);
        $is_banned = 0;
        $is_pinned = 0;
        $zone_id = 1;
        $image_status = 'approved';
        
        // 注意：RC 的 venue_room_id 是主播房ID，DR 那边你之前是竖屏roomID。
        // 如果老板确认就同步，否则建议传 null。
        $venue_room_id = isset($_POST['venue_room_id']) && $_POST['venue_room_id'] !== ''
            ? intval($_POST['venue_room_id'])
            : null;
        
        // 自动生成场地id（当前最大id + 1） 
        $getMaxIdSql = "SELECT MAX(id) as max_id FROM venues"; 
        $result = $database->query($getMaxIdSql);
        if (!$result) {
            echo json_encode(['code' => 1, 'msg' => '读取场地编号失败', 'data' => []], JSON_UNESCAPED_UNICODE);
            $database->close();
            exit;
        }
        $maxId = (int)$result[0]['max_id'];
        $id = $maxId + 1; 
         // 新增场地默认房间ID：120000 + 主键id
        $venue_room_id = 120000 + intval($id);
        // 插入新场地数据 
        $insertSql = "INSERT INTO venues (
            id,
            venue_name,
            image_url,
            venue_description,
            venue_tags,
            venue_type,
            event_id,
            start_time,
            queue_length,
            venue_status,
            venue_room_id,
            live_stream_url,
            show_live_stream,
            is_claw_machine_venue,
            venue_level
       ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        $params = [
            $id,
            $venue_name,
            $image_url,
            $venue_description,
            $venue_tags,
            $venue_type,
            $event_id,
            $start_time,
            $queue_length,
            $venue_status,
            $venue_room_id,
            $live_stream_url,
            $show_live_stream,
            $is_claw_machine_venue,
            $venue_level
        ];
        $conn = $database->getConnection();
        $transactionStarted = false;
        try {
            if (!$conn->begin_transaction()) {
                throw new RuntimeException('无法开启场地创建事务');
            }
            $transactionStarted = true;
            if ($database->query($insertSql, $params, true) !== 1) {
                throw new RuntimeException('场地写入失败');
            }

            $invite_code = genInviteCode($id);
            if ($database->query(
                "UPDATE venues SET invite_code = ? WHERE id = ? LIMIT 1",
                [$invite_code, (string)$id],
                true
            ) === false) {
                throw new RuntimeException('场地邀请码写入失败');
            }
            if ($database->query(
                "INSERT INTO venue_invite_codes (venue_id, invite_code, is_enabled)
                 VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE invite_code = VALUES(invite_code), is_enabled = 1",
                [(string)$id, $invite_code],
                true
            ) === false) {
                throw new RuntimeException('场地邀请码关联失败');
            }

            if (!$conn->commit()) {
                throw new RuntimeException('场地创建事务提交失败');
            }
        } catch (Throwable $e) {
            if ($transactionStarted) {
                $conn->rollback();
            }
            error_log('新建场地失败：' . $e->getMessage());
            echo json_encode(['code' => 1, 'msg' => '场地创建失败，请查看后台日志', 'data' => []], JSON_UNESCAPED_UNICODE);
            $database->close();
            exit;
        }

    $syncResult = null;
    
    if ($sync_overseas) {
        $syncPayload = [
            // 不建议同步 id，避免 DR 主键冲突，让 DR 自己自增
            'rc_venue_id' => intval($id),
    
            'venue_name' => $venue_name,
            'image_url' => $image_url,
            'venue_description' => $venue_description,
            'venue_tags' => $venue_tags,
            'venue_type' => intval($venue_type),
            'event_id' => intval($event_id),
            'start_time' => $start_time,
    
            'venue_status' => $venue_status,
            'venue_status_num' => intval($venue_status_num),
            'live_stream_url' => $live_stream_url,
            'show_live_stream' => intval($show_live_stream),
            'is_banned' => intval($is_banned),
            'is_pinned' => intval($is_pinned),
            'zone_id' => intval($zone_id),
            'image_status' => $image_status,
            'venue_room_id' => $venue_room_id,
        ];
    
        $syncResult = syncVenueToDr($syncPayload);
        
        if ($syncResult && !empty($syncResult['ok'])) {
            $drVenueId = 0;
        
            if (isset($syncResult['data']['dr_venue_id'])) {
                $drVenueId = intval($syncResult['data']['dr_venue_id']);
            } elseif (isset($syncResult['data']['id'])) {
                $drVenueId = intval($syncResult['data']['id']);
            }
        
            if ($drVenueId > 0) {
                $writeBackOk = $database->query(
                    "UPDATE venues SET dr_venue_id = ? WHERE id = ? LIMIT 1",
                    [$drVenueId, $id],
                    true
                );
        
                $syncResult['dr_venue_id'] = $drVenueId;
                $syncResult['rc_write_back'] = $writeBackOk ? 1 : 0;
        
                if (!$writeBackOk) {
                    $syncResult['ok'] = false;
                    $syncResult['error'] = 'DR创建成功，但RC写回dr_venue_id失败';
                }
            } else {
                $syncResult['ok'] = false;
                $syncResult['error'] = 'DR创建成功，但没有返回dr_venue_id';
            }
        }
    }
    
    $drVenueIdForReturn = 0;
    
    if ($syncResult && isset($syncResult['dr_venue_id'])) {
        $drVenueIdForReturn = intval($syncResult['dr_venue_id']);
    }
    
    echo json_encode([
        'code' => 0,
        'msg' => $sync_overseas
            ? ($syncResult && !empty($syncResult['ok']) ? '场地添加成功，海外同步成功' : '场地添加成功，但海外同步失败')
            : '场地添加成功',
        'id' => $id,
        'venue_room_id' => $venue_room_id,
        'invite_code' => $invite_code,
        'venue_level' => $venue_level,
        'dr_venue_id' => $drVenueIdForReturn,
        'sync_overseas' => $syncResult
    ], JSON_UNESCAPED_UNICODE);


        // 关闭数据库连接 
        $database->close(); 
        }
elseif ($action === 'unban_venue') {

    $venue_id = $_POST['venue_id'] ?? null;
    $unban_reason = trim($_POST['unban_reason'] ?? '');

    if (!$venue_id || !is_numeric($venue_id)) {
        echo json_encode(['code' => 1, 'msg' => '非法场地ID']);
        exit;
    }

    if ($unban_reason === '' || mb_strlen($unban_reason) < 5) {
        echo json_encode(['code' => 2, 'msg' => '请填写解封原因（至少5个字）']);
        exit;
    }

    $admin_id = $user['uid']; // 当前操作人

    $conn = $database->getConnection();
    $conn->begin_transaction();

    try {
        // 1️⃣ 查找当前生效封禁
        $banSql = "SELECT id FROM venue_bans WHERE venue_id = ? AND status = 1 ORDER BY id DESC LIMIT 1";
        $stmt = $conn->prepare($banSql);
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();
        $ban = $stmt->get_result()->fetch_assoc();

        if (!$ban) {
            throw new Exception('未找到可解封的封禁记录');
        }

        $ban_id = $ban['id'];

        // 解封前记录该场地当前绑定的全部车辆，用于提交后清理 Redis 封禁缓存
        $vehicleSerialNumbers = [];
        $vehicleSql = "SELECT serial_number FROM vehicles WHERE bind_site = ?";
        $stmt = $conn->prepare($vehicleSql);
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();
        $vehicleResult = $stmt->get_result();

        while ($vehicle = $vehicleResult->fetch_assoc()) {
            $serialNumber = trim((string)($vehicle['serial_number'] ?? ''));
            if ($serialNumber !== '') {
                $vehicleSerialNumbers[] = $serialNumber;
            }
        }

        // 2️⃣ 写入解封留存表
        $logSql = "
            INSERT INTO venue_unban_logs 
            (venue_id, ban_id, unban_reason, unban_status, unban_by)
            VALUES (?, ?, ?, 1, ?)
        ";
        $stmt = $conn->prepare($logSql);
        $stmt->bind_param('iisi', $venue_id, $ban_id, $unban_reason, $admin_id);
        $stmt->execute();

        // 3️⃣ 更新封禁记录
        $updateBanSql = "
            UPDATE venue_bans 
            SET status = 2, ban_end_time = NOW() 
            WHERE id = ?
        ";
        $stmt = $conn->prepare($updateBanSql);
        $stmt->bind_param('i', $ban_id);
        $stmt->execute();

        // 4️⃣ 更新场地状态
        $updateVenueSql = "
            UPDATE venues 
            SET is_banned = 0, venue_status = '营业中'
            WHERE id = ?
        ";
        $stmt = $conn->prepare($updateVenueSql);
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();

        // 5️⃣ 解封该场地当前绑定的全部车辆
        $activeVehicle = rc_vehicle_active_sql();
        $updateVehiclesSql = "
            UPDATE vehicles
            SET is_banned = 0,
                sharing_status = '正在共享',
                start_status = 'true'
            WHERE bind_site = ? AND {$activeVehicle}
        ";
        $stmt = $conn->prepare($updateVehiclesSql);
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();
        $unbannedVehicleCount = $stmt->affected_rows;

        // 6️⃣ 结束这些车辆仍在生效的封禁记录
        $updateDeviceBansSql = "
            UPDATE device_bans db
            INNER JOIN vehicles v ON v.serial_number = db.serial_number
            SET db.status = 2,
                db.ban_end_time = NOW()
            WHERE v.bind_site = ?
              AND db.status = 1
        ";
        $stmt = $conn->prepare($updateDeviceBansSql);
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();
        $closedDeviceBanCount = $stmt->affected_rows;

        $conn->commit();

        // 数据库事务成功后再清理封禁缓存，缓存异常不回滚已经完成的数据库解封
        $cacheWarning = null;
        try {
            $redisHelper = new RedisHelper();
            $redisHelper->connect();
            $redisHelper->selectDb(1);
            $redisHelper->delete('venue_ban:' . $venue_id);

            foreach ($vehicleSerialNumbers as $serialNumber) {
                $redisHelper->delete('device_ban:' . $serialNumber);
            }

            $redisHelper->close();
        } catch (Throwable $redisException) {
            $cacheWarning = '数据库已解封，但 Redis 封禁缓存清理失败';
            error_log($cacheWarning . ': venue_id=' . $venue_id . ', error=' . $redisException->getMessage());
        }

        echo json_encode([
            'code' => 0,
            'msg' => '解封成功，已同步解封场地下全部车辆',
            'data' => [
                'venue_id' => intval($venue_id),
                'vehicle_total' => count($vehicleSerialNumbers),
                'vehicles_updated' => $unbannedVehicleCount,
                'device_bans_closed' => $closedDeviceBanCount,
                'cache_warning' => $cacheWarning
            ]
        ], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['code' => 500, 'msg' => $e->getMessage()]);
    }

    exit;
    
}
elseif ($action === 'set_venue_status') {

    $venue_id = intval($_POST['venue_id'] ?? 0);
    $venue_status = trim($_POST['venue_status'] ?? '');
    // $allowedStatuses = ['营业中', '休息中', '建设中'];
    $allowedStatuses = ['营业中', '休息中'];

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($venue_status, $allowedStatuses, true)) {
        echo json_encode(['code' => 2, 'msg' => '场地状态参数错误'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 改成休息中时，顺手取消直播推荐位，避免状态不一致
    if ($venue_status === '营业中') {
        $sql = "UPDATE venues 
                SET venue_status = ?
                WHERE id = ?
                LIMIT 1";
        $params = [$venue_status, $venue_id];
    } else {
        $sql = "UPDATE venues 
                SET venue_status = ?,
                    is_live = 0,
                    is_recommend = 0,
                    live_marked_at = NULL
                WHERE id = ?
                LIMIT 1";
        $params = [$venue_status, $venue_id];
    }

    $ok = $database->query($sql, $params, true);

    if ($ok) {
        echo json_encode([
            'code' => 0,
            'msg' => '场地状态已修改为：' . $venue_status
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['code' => 3, 'msg' => '场地状态修改失败'], JSON_UNESCAPED_UNICODE);
    }

    exit;

}
elseif ($action === 'set_live_stream_flag') {

    $venue_id = intval($_POST['venue_id'] ?? 0);
    // 兼容现有前端参数名：1=管理员允许该场地主播开播，0=管理员关闭开播权限
    $anchor_live_enabled = intval($_POST['show_live_stream'] ?? 0);

    if (!in_array(intval($user['role_id'] ?? 0), [1, 2], true)) {
        echo json_encode(['code' => 403, 'msg' => '仅管理员可设置开播或关播'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($anchor_live_enabled, [0, 1], true)) {
        echo json_encode(['code' => 2, 'msg' => '直播授权参数错误'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $conn = $database->getConnection();

    try {
        $stmt = $conn->prepare("
            SELECT id, venue_name, venue_room_id, is_live, venue_status_num,
                   is_voice_room_banned, anchor_live_enabled
            FROM venues
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();
        $venue = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$venue) {
            throw new Exception('场地不存在');
        }

        if ($anchor_live_enabled === 1 && intval($venue['is_voice_room_banned'] ?? 0) === 1) {
            echo json_encode(['code' => 403, 'msg' => '该场地语音房已封禁，无法允许主播开播'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $oldAnchorLiveEnabled = intval($venue['anchor_live_enabled'] ?? 0);
        $oldIsLive = intval($venue['is_live'] ?? 0);
        $oldVenueStatusNum = intval($venue['venue_status_num'] ?? 0);
        $newIsLive = $oldIsLive;
        $operatorUid = intval($user['uid'] ?? 0);
        $remark = '管理员开播授权';

        // 管理员关闭总开关时，如果主播当前正在直播，复用 close_voice_room 的关房信令踢出主播。
        // 这里只撤销管理员授权并处理实际直播状态，不修改 venue_status_num。
        $adminCloseSendResult = null;
        $adminCloseRedisKey = '';
        $adminCloseRedisDeleteCount = null;

        if ($anchor_live_enabled === 0 && $oldIsLive === 1) {
            $roomId = trim((string)($venue['venue_room_id'] ?? ''));

            if ($roomId === '') {
                throw new Exception('该场地未配置语音房room_id，无法踢出正在直播的主播');
            }

            $sendUrl = 'https://open.rcwulian.cn/api/devMgr/send_voice_room_close_message.php';
            $payload = json_encode([
                'room_id' => $roomId,
                'ban_reason' => '已被管理员关播',
                'from_user_id' => 'server_bot_1'
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $sendUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json'
                ],
            ]);

            $sendRaw = curl_exec($ch);
            $sendError = curl_error($ch);
            $sendHttpCode = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            curl_close($ch);

            if ($sendError !== '') {
                throw new Exception('发送管理员关播信令失败：' . $sendError);
            }

            if ($sendHttpCode !== 200) {
                throw new Exception(
                    '管理员关播接口HTTP状态异常：' . $sendHttpCode .
                    '，响应：' . $sendRaw
                );
            }

            $adminCloseSendResult = json_decode((string)$sendRaw, true);

            if (!is_array($adminCloseSendResult)) {
                throw new Exception('管理员关播接口返回的不是合法JSON：' . $sendRaw);
            }

            if (intval($adminCloseSendResult['code'] ?? -1) !== 0) {
                throw new Exception(
                    '管理员关播信令发送失败：' .
                    ($adminCloseSendResult['msg'] ?? '未知错误')
                );
            }

            $newIsLive = 0;

            // 与 close_voice_room 保持一致，尽量清理 Redis DB7 的房间在线缓存。
            // Redis 清理失败不阻断管理员关播后的数据库更新。
            $adminCloseRedisKey = 'zego_room_alive_' . $roomId;
            if (class_exists('Redis')) {
                try {
                    $redis = new Redis();
                    if (@$redis->connect('127.0.0.1', 6379, 1.5)) {
                        $redis->select(7);
                        $adminCloseRedisDeleteCount = intval($redis->del($adminCloseRedisKey));
                        $redis->close();
                    }
                } catch (Throwable $redisError) {
                    $adminCloseRedisDeleteCount = null;
                }
            }
        }

        $conn->begin_transaction();

        if ($anchor_live_enabled === 1) {
            // 管理员“开播”只是开启主播开播权限，不代表主播已经在直播。
            $stmt = $conn->prepare("
                UPDATE venues
                SET anchor_live_enabled = 1
                WHERE id = ?
                LIMIT 1
            ");
        } else {
            // 管理员“关播”关闭主播开播权限；若当前正在直播，同时清掉实际直播展示状态。
            // 明确不修改 venue_status_num，仍由主播 update_live_status.php 原逻辑维护。
            $stmt = $conn->prepare("
                UPDATE venues
                SET anchor_live_enabled = 0,
                    is_live = 0,
                    is_recommend = 0,
                    live_marked_at = NULL,
                    need_live_review = 0,
                    live_review_priority = 0
                WHERE id = ?
                LIMIT 1
            ");
        }

        $stmt->bind_param('i', $venue_id);
        if (!$stmt->execute()) {
            throw new Exception('更新主播开播权限失败');
        }
        $stmt->close();

        $ip = '';
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ipParts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($ipParts[0]);
        } elseif (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $ip = trim($_SERVER['HTTP_X_REAL_IP']);
        } else {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        }
        $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

        // 继续复用现有直播日志表。管理员日志记录的是“授权开/关”，
        // old/new venue_status_num 保持一致，证明管理员没有改这个字段。
        $stmt = $conn->prepare("
            INSERT INTO venue_live_status_logs
            (
                venue_id,
                action,
                old_is_live,
                new_is_live,
                old_venue_status_num,
                new_venue_status_num,
                operator_uid,
                remark,
                ip,
                user_agent
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param(
            'iiiiiiisss',
            $venue_id,
            $anchor_live_enabled,
            $oldIsLive,
            $newIsLive,
            $oldVenueStatusNum,
            $oldVenueStatusNum,
            $operatorUid,
            $remark,
            $ip,
            $userAgent
        );
        if (!$stmt->execute()) {
            throw new Exception('写入开播授权日志失败');
        }
        $stmt->close();

        $conn->commit();

        echo json_encode([
            'code' => 0,
            'msg' => $anchor_live_enabled === 1 ? '已允许该场地主播开播' : '已关闭该场地主播开播权限',
            'data' => [
                'venue_id' => $venue_id,
                'anchor_live_enabled' => $anchor_live_enabled,
                'is_live' => $newIsLive,
                'venue_status_num' => $oldVenueStatusNum,
                'previous_anchor_live_enabled' => $oldAnchorLiveEnabled,
                'send_result' => $adminCloseSendResult,
                'redis_key' => $adminCloseRedisKey,
                'redis_delete_count' => $adminCloseRedisDeleteCount
            ]
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        if ($conn) {
            try {
                $conn->rollback();
            } catch (Throwable $rollbackError) {
            }
        }
        echo json_encode(['code' => 500, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'set_live_mark_flag') {

    $venue_id = intval($_POST['venue_id'] ?? 0);
    $is_live = intval($_POST['is_live'] ?? 0);

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($is_live, [0, 1], true)) {
        echo json_encode(['code' => 2, 'msg' => '直播标记参数错误'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 保留原版“标记直播中 / 取消直播中”逻辑。
    // 该操作只负责人工维护直播展示/推荐状态，不修改 anchor_live_enabled 管理员授权总开关。
    if ($is_live === 1) {
        $sql = "UPDATE venues
                SET is_live = 1,
                    is_recommend = 1,
                    live_marked_at = NOW(),
                    venue_status = '营业中',
                    need_live_review = 0,
                    live_review_priority = 0,
                    last_live_cleared_at = NULL
                WHERE id = ?
                LIMIT 1";
        $ok = $database->query($sql, [$venue_id], true);
    } else {
        $sql = "UPDATE venues
                SET is_live = 0,
                    is_recommend = 0,
                    live_marked_at = NULL,
                    need_live_review = 0,
                    live_review_priority = 0
                WHERE id = ?
                LIMIT 1";
        $ok = $database->query($sql, [$venue_id], true);
    }

    if ($ok) {
        echo json_encode([
            'code' => 0,
            'msg' => $is_live === 1 ? '已标记为直播推荐位' : '已取消直播推荐位'
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['code' => 3, 'msg' => '更新失败'], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'set_venue_sound_disabled') {

    $venue_id = intval($_POST['venue_id'] ?? 0);
    $is_disabled_sound = intval($_POST['is_disabled_sound'] ?? 0);

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($is_disabled_sound, [0, 1], true)) {
        echo json_encode(['code' => 2, 'msg' => '参数错误'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $sql = "UPDATE venues 
            SET is_disabled_sound = ?
            WHERE id = ?
            LIMIT 1";

    $ok = $database->query($sql, [$is_disabled_sound, $venue_id], true);

    if ($ok) {
        echo json_encode([
            'code' => 0,
            'msg' => $is_disabled_sound === 1 ? '已封禁场地喇叭麦克风' : '已解除场地喇叭麦克风封禁'
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['code' => 3, 'msg' => '更新失败'], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'set_user_mic_enabled') {

    $venue_id = intval($_POST['venue_id'] ?? 0);
    $is_user_mic_enabled = intval($_POST['is_user_mic_enabled'] ?? 0);

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($is_user_mic_enabled, [0, 1], true)) {
        echo json_encode(['code' => 2, 'msg' => '用户上麦参数错误'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $sql = "UPDATE venues
            SET is_user_mic_enabled = ?
            WHERE id = ?
            LIMIT 1";

    $ok = $database->query($sql, [$is_user_mic_enabled, $venue_id], true);

    if ($ok) {
        // 清用户端场地列表缓存，避免 App 侧仍看到旧状态
        if (function_exists('removeVenueFromUserVenueListCaches')) {
            removeVenueFromUserVenueListCaches($venue_id);
        }

        echo json_encode([
            'code' => 0,
            'msg'  => $is_user_mic_enabled === 1 ? '已开启用户上麦' : '已关闭用户上麦',
            'data' => [
                'venue_id' => $venue_id,
                'is_user_mic_enabled' => $is_user_mic_enabled
            ]
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['code' => 3, 'msg' => '用户上麦状态修改失败'], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'set_voice_room_scene_type') {

    if (!in_array((int)$role_id, [1, 2], true)) {
        echo json_encode([
            'code' => 1003,
            'msg'  => '权限不足，仅 role_id=1/2 可修改语音房场景'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $venue_id = intval($_POST['venue_id'] ?? 0);
    $voice_room_scene_type = intval($_POST['voice_room_scene_type'] ?? 0);

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($voice_room_scene_type, [1, 2], true)) {
        echo json_encode(['code' => 2, 'msg' => '场景参数错误，只能是 1=室内 或 2=户外'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $sql = "UPDATE venues 
            SET voice_room_scene_type = ?
            WHERE id = ?
            LIMIT 1";

    $ok = $database->query($sql, [$voice_room_scene_type, $venue_id], true);

    if ($ok) {
        // 清用户端场地列表缓存，避免 App 侧仍看到旧场景
        if (function_exists('removeVenueFromUserVenueListCaches')) {
            removeVenueFromUserVenueListCaches($venue_id);
        }

        echo json_encode([
            'code' => 0,
            'msg'  => $voice_room_scene_type === 1 ? '已切换为室内' : '已切换为户外',
            'data' => [
                'venue_id' => $venue_id,
                'voice_room_scene_type' => $voice_room_scene_type
            ]
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['code' => 3, 'msg' => '语音房场景修改失败'], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'set_voice_room_ban') {

    $venue_id = intval($_POST['venue_id'] ?? 0);
    $ban_duration = intval($_POST['ban_duration'] ?? 0);
    $ban_reason = trim($_POST['ban_reason'] ?? '');

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($ban_duration <= 0) {
        echo json_encode(['code' => 2, 'msg' => '请选择封禁时长'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($ban_reason === '') {
        $ban_reason = '直播内容存在违规，已关闭语音房功能';
    }

    $operator = intval($user['uid'] ?? 0);

    $conn = $database->getConnection();
    $conn->begin_transaction();

    try {
        // 1. 查询场地和房间号
        $stmt = $conn->prepare("
            SELECT id, venue_name, venue_room_id, is_voice_room_banned
            FROM venues
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();
        $venue = $stmt->get_result()->fetch_assoc();

        if (!$venue) {
            throw new Exception('场地不存在');
        }

        // 2. 防止重复封禁
        $stmt = $conn->prepare("
            SELECT id
            FROM voice_room_ban_records
            WHERE venue_id = ?
              AND status = 1
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();
        $activeBan = $stmt->get_result()->fetch_assoc();

        if ($activeBan) {
            throw new Exception('该语音房已处于封禁中');
        }

        // 3. 更新 venues 封禁状态
        $stmt = $conn->prepare("
            UPDATE venues
            SET is_voice_room_banned = 1
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();

        // 4. 写入封禁记录
        $sql = "
            INSERT INTO voice_room_ban_records
                (venue_id, ban_duration, ban_start_time, ban_end_time, status, operator, ban_reason)
            VALUES
                (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL {$ban_duration} SECOND), 1, ?, ?)
        ";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('iiis', $venue_id, $ban_duration, $operator, $ban_reason);
        $stmt->execute();

        $recordId = $conn->insert_id;

        $conn->commit();
        $cacheResult = removeVenueFromUserVenueListCaches($venue_id);
        // 5. 提交成功后再发 ZEGO 自定义信令
        $roomId = trim((string)($venue['venue_room_id'] ?? ''));
        $sendResult = null;

        if ($roomId !== '') {
            $sendUrl = 'https://open.rcwulian.cn/api/devMgr/send_voice_room_ban_message.php';

            $payload = json_encode([
                'room_id' => $roomId,
                'ban_reason' => $ban_reason,
                'from_user_id' => 'server_bot_1'
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $sendUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json'
                ],
            ]);

            $sendRaw = curl_exec($ch);
            $sendErr = curl_error($ch);
            curl_close($ch);

            $sendResult = [
                'raw' => $sendRaw,
                'error' => $sendErr
            ];
        }

        echo json_encode([
            'code' => 0,
            'msg' => '语音房已封禁',
            'data' => [
                'record_id' => $recordId,
                'venue_id' => $venue_id,
                'room_id' => $roomId,
                'ban_duration' => $ban_duration,
                'ban_reason' => $ban_reason,
                'send_result' => $sendResult,
                'cache_result' => $cacheResult,
            ]
        ], JSON_UNESCAPED_UNICODE);

    } catch (Exception $e) {
        $conn->rollback();

        echo json_encode([
            'code' => 500,
            'msg' => $e->getMessage()
        ], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'close_voice_room') {

    $venue_id = intval($_POST['venue_id'] ?? 0);

    if ($venue_id <= 0) {
        echo json_encode([
            'code' => 1,
            'msg' => '场地ID无效'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 建议只允许超级管理员和管理员操作
    if (!in_array(intval($user['role_id'] ?? 0), [1, 2], true)) {
        echo json_encode([
            'code' => 403,
            'msg' => '权限不足'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $conn = $database->getConnection();

    try {
        // 1. 查询场地对应的语音房 room_id
        $stmt = $conn->prepare("
            SELECT id, venue_name, venue_room_id, is_live, venue_status_num
            FROM venues
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();

        $venue = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$venue) {
            throw new Exception('场地不存在');
        }

        $roomId = trim((string)($venue['venue_room_id'] ?? ''));

        if ($roomId === '') {
            throw new Exception('该场地未配置语音房room_id');
        }

        /*
         * 2. 发送关播信令
         *
         * 当前Android只识别：
         * VOICE_ROOM_BAN#1#原因
         *
         * send_voice_room_close_message.php 会负责拼接这个格式，
         * 这里传 ban_reason=房间存在违规，已关闭。
         */
        $sendUrl = 'https://open.rcwulian.cn/api/devMgr/send_voice_room_close_message.php';

        $payload = json_encode([
            'room_id' => $roomId,
            'ban_reason' => '房间存在违规，已关闭',
            'from_user_id' => 'server_bot_1'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL => $sendUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json'
            ],
        ]);

        $sendRaw = curl_exec($ch);
        $sendError = curl_error($ch);
        $sendHttpCode = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));

        curl_close($ch);

        if ($sendError !== '') {
            throw new Exception('发送关播信令失败：' . $sendError);
        }

        if ($sendHttpCode !== 200) {
            throw new Exception(
                '关播接口HTTP状态异常：' . $sendHttpCode .
                '，响应：' . $sendRaw
            );
        }

        $sendJson = json_decode((string)$sendRaw, true);

        if (!is_array($sendJson)) {
            throw new Exception('关播接口返回的不是合法JSON：' . $sendRaw);
        }

        if (intval($sendJson['code'] ?? -1) !== 0) {
            throw new Exception(
                '关播信令发送失败：' .
                ($sendJson['msg'] ?? '未知错误')
            );
        }

        /*
         * 3. 信令发送成功后更新MySQL直播状态。
         * 注意：这里不修改 is_voice_room_banned。
         */
        $stmt = $conn->prepare("
            UPDATE venues
            SET is_live = 0,
                venue_status_num = 0
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $venue_id);

        if (!$stmt->execute()) {
            throw new Exception('更新场地直播状态失败');
        }

        $stmt->close();

        // 4. 删除Redis DB7的房间在线缓存
        if (!class_exists('Redis')) {
            throw new Exception('关播信令已发送，但服务器未安装Redis扩展');
        }

        $redis = new Redis();

        if (!@$redis->connect('127.0.0.1', 6379, 1.5)) {
            throw new Exception('关播信令已发送，但Redis连接失败');
        }

        $redis->select(7);

        $redisKey = 'zego_room_alive_' . $roomId;
        $deleteCount = intval($redis->del($redisKey));

        $redis->close();

        echo json_encode([
            'code' => 0,
            'msg' => '语音房已关播',
            'data' => [
                'venue_id' => $venue_id,
                'room_id' => $roomId,
                'is_voice_room_banned' => 0,
                'is_live' => 0,
                'venue_status_num' => 0,
                'redis_key' => $redisKey,
                'redis_delete_count' => $deleteCount,
                'send_result' => $sendJson
            ]
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    } catch (Throwable $e) {
        echo json_encode([
            'code' => 500,
            'msg' => $e->getMessage()
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    exit;
}
elseif ($action === 'set_voice_room_unban') {

    $venue_id = intval($_POST['venue_id'] ?? 0);

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $conn = $database->getConnection();
    $conn->begin_transaction();

    try {
        // 1. 结束当前进行中的语音房封禁记录
        $stmt = $conn->prepare("
            UPDATE voice_room_ban_records
            SET status = 2,
                ban_end_time = NOW()
            WHERE venue_id = ?
              AND status = 1
        ");
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();

        // 2. 恢复 venues 状态
        $stmt = $conn->prepare("
            UPDATE venues
            SET is_voice_room_banned = 0
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $venue_id);
        $stmt->execute();

        $conn->commit();

        echo json_encode([
            'code' => 0,
            'msg' => '语音房已解除封禁'
        ], JSON_UNESCAPED_UNICODE);

    } catch (Exception $e) {
        $conn->rollback();

        echo json_encode([
            'code' => 500,
            'msg' => $e->getMessage()
        ], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'set_venue_level') {

    $venue_id = intval($_POST['venue_id'] ?? 0);
    $venue_level = normalizeVenueLevel($_POST['venue_level'] ?? '');

    if ($venue_id <= 0) {
        echo json_encode(['code' => 1, 'msg' => '场地ID无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($venue_level, ['S', 'A', 'B', 'C', 'D'], true)) {
        echo json_encode(['code' => 2, 'msg' => '评级参数错误'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $venueRows = $database->query(
        "SELECT venue_name, invite_code, COALESCE(NULLIF(UPPER(TRIM(venue_level)), ''), 'A') AS venue_level
         FROM venues WHERE id = ? LIMIT 1",
        [$venue_id]
    );
    if (!$venueRows) {
        echo json_encode(['code' => 3, 'msg' => '场地不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $oldLevel = $venueRows[0]['venue_level'];
    if ($oldLevel === $venue_level) {
        echo json_encode(['code' => 0, 'msg' => '场地评级未发生变化'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $database->beginTransaction();
        $ok = $database->query(
            "UPDATE venues SET venue_level = ? WHERE id = ? AND UPPER(TRIM(venue_level)) = ? LIMIT 1",
            [$venue_level, $venue_id, $oldLevel],
            true
        );
        if ($ok !== 1) {
            throw new Exception('评级修改失败，数据可能已被其他管理员更新');
        }

        $operatorUid = intval($user['uid'] ?? 0);
        $operatorName = trim((string)($user['username'] ?? ''));
        $runId = 'manual-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $reason = '管理员手动调整场地等级';
        $logged = $database->query(
            "INSERT INTO venue_level_auto_change_logs
                (run_id, venue_id, invite_code, old_level, new_level, change_source,
                 operator_uid, operator_name, stat_start_date, stat_end_date, invite_count, reason)
             VALUES (?, ?, ?, ?, ?, 'manual', ?, ?, CURDATE(), CURDATE(), 0, ?)",
            [
                $runId,
                $venue_id,
                (string)($venueRows[0]['invite_code'] ?? ''),
                $oldLevel,
                $venue_level,
                $operatorUid ?: null,
                $operatorName,
                $reason,
            ],
            true
        );
        if ($logged !== 1) {
            throw new Exception('等级已修改但审计记录写入失败');
        }

        $database->commit();
        echo json_encode([
            'code' => 0,
            'msg' => '场地评级已修改为 ' . $venue_level
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        $database->rollBack();
        error_log('set_venue_level failed: ' . $e->getMessage());
        echo json_encode(['code' => 3, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }

    exit;
}
elseif ($action === 'loadingdata') {
        try { 
            // 查询 venues 表中的数据 列出已有场地list 
            $query = "SELECT 
                        v.id, 
                        v.dr_venue_id,
                        v.is_pinned,
                        v.pinned_at,
                        v.venue_name,  
                        v.invite_code,
                        COALESCE(NULLIF(TRIM(v.venue_level), ''), 'A') AS venue_level,
                        v.is_disabled_sound,
                        v.is_user_mic_enabled,
                        v.venue_room_id,
                        v.is_voice_room_banned,
                        v.voice_room_scene_type,
                        (
                            SELECT vr.ban_end_time
                            FROM voice_room_ban_records vr
                            WHERE vr.venue_id = v.id
                              AND vr.status = 1
                            ORDER BY vr.id DESC
                            LIMIT 1
                        ) AS voice_room_ban_end_time,
                        v.is_spending_alert,
                        v.image_url, 
                        v.venue_description, 
                        v.venue_tags, 
                        v.venue_type,  
                        v.event_id, 
                        v.start_time, 
                        v.queue_length, 
                        v.venue_status, 
                        v.live_stream_url, 
                        v.show_live_stream,
                        v.is_live,
                        v.anchor_live_enabled,
                        v.venue_status_num,
                        v.is_recommend,
                        v.live_marked_at,
                        v.need_live_review,
                        v.live_review_priority,
                        v.last_live_cleared_at,
                        EXISTS (
                            SELECT 1 FROM venue_bans vb 
                            WHERE vb.venue_id = v.id AND vb.status = 1
                        ) AS is_banned_venue
                    FROM 
                        venues v";

            $stmt = $database->getConnection()->prepare($query); 
            $stmt->execute(); 
            // 获取查询结果 
            $result = $stmt->get_result(); 
 
            // 如果有查询结果 
            $list = []; 
            if ($result->num_rows > 0) { 
                while ($row = $result->fetch_assoc()) { 
                    $list[] = $row; 
                } 
            } 
 
            // 返回成功响应 
            echo json_encode(['code' => 200, 'msg' => '数据加载成功', 'data' => $list,'role' => $role_id]); 
        } catch (PDOException $e) { 
            // 处理数据库查询错误 
            echo json_encode(['code' => 500, 'msg' => '数据库查询出错: ' . $e->getMessage(), 'data' => []]); 
        } 
    } 
} 
?>
