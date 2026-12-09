<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../RedisHelper.php';
require_once __DIR__ . '/_external_driving_orders.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');

function replyExternalDrivingEnd($code, $message, $data = []) {
    echo json_encode(['code' => $code, 'msg' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE);
}

function sendExternalOrderRoomBan(string $roomId): bool {
    $url = 'https://open.rcwulian.cn/api/orders/send_room_ban_message.php';
    $body = http_build_query([
        'room_id' => $roomId,
        'ban_reason' => '订单已结束,请换车驾驶!',
    ]);
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    $key = getenv('RC_ORDER_ROOM_BAN_INTERNAL_KEY');
    if (is_string($key) && $key !== '') {
        $headers[] = 'X-Internal-Key: ' . $key;
    }

    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
        ]);
        $response = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($status < 200 || $status >= 300) {
            return false;
        }
    } else {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => 5,
            'follow_location' => 0,
        ]]);
        $response = @file_get_contents($url, false, $context);
    }

    $result = is_string($response) ? json_decode($response, true) : null;
    return ($result['code'] ?? null) === 0;
}

function externalOrderStoppingVehicle($database, array $order): array {
    if ($order['note'] !== 'xhyk订单' || $order['pay_type'] !== 'a'
        || !preg_match('/\Axhyk:(XR[0-9a-f]{30})\z/', $order['order_id'], $matches)) {
        return [$order['serial_number'], $order['order_id']];
    }

    // A Star River package can move to another car after its original order starts.
    $rows = $database->query(
        "SELECT s.session_id, s.serial_number
         FROM dr_xhyk_packages p
         INNER JOIN dr_xhyk_sessions s ON s.session_id = p.current_session AND s.order_no = p.order_no
         WHERE p.order_no = ? AND p.venue_id = ? AND p.uid = ?
           AND p.state = 'driving' AND s.state IN ('prepared', 'driving')
         LIMIT 1",
        [$matches[1], $order['reservation_id'], $order['uid']]
    );
    if ($rows === false) {
        throw new RuntimeException('Active package session lookup failed');
    }
    if (!$rows) {
        throw new DomainException('星河套餐当前没有正在占用的车辆，请刷新订单', 409);
    }

    return [$rows[0]['serial_number'], 'xhyk-session:' . $rows[0]['session_id']];
}

function externalOrderOwnsVehicle(string $serial, string $owner): bool {
    $redis = new RedisHelper();
    try {
        $redis->connect('127.0.0.1', 6379, 2);
        $redis->selectDb(12);
        $native = $redis->getNative();
        $record = $native->get($serial);
        $ownership = $native->hGet('rc:dr:vehicle_orders', $serial);
        return is_string($record) && is_string($ownership) && hash_equals($owner . "\n" . $record, $ownership);
    } finally {
        $redis->close();
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    replyExternalDrivingEnd(405, '仅支持 POST');
    return;
}
$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($contentType !== 'application/json' || ($origin !== '' && $origin !== 'https://open.rcwulian.cn')) {
    replyExternalDrivingEnd(403, '请求来源无效，请从 RC 驾驶管理页面操作');
    return;
}

$input = json_decode(file_get_contents('php://input'), true);
$orderNumber = $input['order_number'] ?? null;
$table = $input['order_table'] ?? null;
if (!is_string($orderNumber) || !preg_match('/\A[^\x00-\x1f\x7f]{1,128}\z/u', $orderNumber)
    || !in_array($table, ['orders', 'dn_orders'], true)) {
    replyExternalDrivingEnd(400, '订单参数无效');
    return;
}

$token = $_COOKIE['session_token'] ?? '';
if (!is_string($token) || $token === '') {
    replyExternalDrivingEnd(1001, '用户未登录或会话已过期');
    return;
}

$manualEndTime = date('Y-m-d H:i:s');
$database = new Database();
$transaction = false;
$notified = false;
try {
    $venueId = externalDrivingVenueScope($database, $database->getUserBySessionToken($token));
    if ($table === 'dn_orders' && !externalDrivingHasLegacyTable($database)) {
        throw new DomainException('订单不存在或无权操作', 403);
    }

    $connection = $database->getConnection();
    if (!$connection->begin_transaction()) {
        throw new RuntimeException('Could not start transaction');
    }
    $transaction = true;
    $venueFilter = $venueId === null ? '' : ' AND reservation_id = ?';
    $params = $venueId === null ? [$orderNumber, $orderNumber] : [$orderNumber, $orderNumber, $venueId];
    $rows = $database->query(
        "SELECT order_id, serial_number, reservation_id, uid, status, end_time, note, pay_type
         FROM $table
         WHERE order_id = ? AND CAST(order_id AS BINARY) = CAST(? AS BINARY)$venueFilter
         LIMIT 1 FOR UPDATE",
        $params
    );
    if ($rows === false) {
        throw new RuntimeException('External order lookup failed');
    }

    $order = $rows[0] ?? null;
    $platform = $order ? substr((string)$order['note'], 0, -strlen('订单')) : '';
    if (!$order || !isset(EXTERNAL_DRIVING_PLATFORMS[$platform]) || $order['note'] !== $platform . '订单'
        || ($table === 'dn_orders' && $platform !== 'dn')) {
        throw new DomainException('订单不存在或无权操作', 403);
    }
    if ($table === 'orders' && $platform === 'dn' && externalDrivingHasLegacyTable($database)) {
        $legacyOrder = $database->query(
            "SELECT 1 FROM dn_orders
             WHERE order_id = ? AND CAST(order_id AS BINARY) = CAST(? AS BINARY)
               AND reservation_id = ? AND CAST(note AS BINARY) = CAST('dn订单' AS BINARY)
             LIMIT 1",
            [$orderNumber, $orderNumber, $order['reservation_id']]
        );
        if ($legacyOrder === false) {
            throw new RuntimeException('Legacy order lookup failed');
        }
        if ($legacyOrder) {
            throw new DomainException('订单存储位置已变更，请刷新列表', 409);
        }
    }

    if (in_array($order['status'], ['待结算', '已完成'], true)) {
        $message = $order['status'] === '已完成' ? '订单已结算' : '订单已结束，等待自动结算';
        replyExternalDrivingEnd(200, $message, ['status' => $order['status']]);
        return;
    }
    if ($order['status'] !== $platform . '驾驶中' || $order['end_time'] !== null) {
        throw new DomainException('订单已不是正在驾驶状态，请刷新列表', 409);
    }

    [$serial, $owner] = externalOrderStoppingVehicle($database, $order);
    if (!is_string($serial) || $serial === '' || !externalOrderOwnsVehicle($serial, $owner)) {
        throw new DomainException('车辆当前已不由此订单占用，请刷新列表', 409);
    }
    $rooms = $database->query(
        "SELECT COALESCE(NULLIF(TRIM(main.room_id), ''), NULLIF(TRIM(backup.room_id), '')) AS room_id
         FROM vehicles v
         LEFT JOIN device_information main ON main.id = CAST(
             CASE WHEN TRIM(v.image_device_serial) REGEXP '^[0-9]{1,7}$'
             THEN TRIM(v.image_device_serial) END AS UNSIGNED)
            AND TRIM(main.playing_stream_id) <> ''
         LEFT JOIN device_information backup ON backup.id = CAST(
             CASE WHEN TRIM(v.bk_image_device_serial) REGEXP '^[0-9]{1,7}$'
             THEN TRIM(v.bk_image_device_serial) END AS UNSIGNED)
            AND TRIM(backup.playing_stream_id) <> ''
         WHERE v.serial_number = ? AND v.bind_site = ?
         LIMIT 1",
        [$serial, $order['reservation_id']]
    );
    if ($rooms === false) {
        throw new RuntimeException('ZEGO room lookup failed');
    }
    $roomId = (string)($rooms[0]['room_id'] ?? '');
    if ($roomId === '') {
        throw new DomainException('该车辆没有可用的 ZEGO 房间号', 409);
    }

    // Stage the change under the row lock. Other readers only see it once ZEGO accepts the notice.
    $updated = $database->query(
        "UPDATE $table SET status = '待结算', end_time = ?
         WHERE order_id = ? AND status = ? AND end_time IS NULL",
        [$manualEndTime, $order['order_id'], $order['status']],
        true
    );
    if ($updated !== 1) {
        throw new RuntimeException('Could not mark the external order pending');
    }
    $pending = $database->query(
        "SELECT 1 FROM $table
         WHERE order_id = ? AND status = '待结算' AND end_time = ? LIMIT 1",
        [$order['order_id'], $manualEndTime]
    );
    if (!$pending) {
        throw new RuntimeException('Pending settlement was not stored');
    }
    $notified = sendExternalOrderRoomBan($roomId);
    if (!$notified) {
        throw new DomainException('停驾通知发送失败，订单状态未提交', 502);
    }
    if (!$connection->commit()) {
        throw new RuntimeException('Could not commit pending settlement');
    }
    $transaction = false;

    replyExternalDrivingEnd(200, '已发送停驾通知，订单待结算', [
        'status' => '待结算',
        'end_time' => $manualEndTime,
    ]);
} catch (DomainException $e) {
    replyExternalDrivingEnd($e->getCode(), $e->getMessage());
} catch (Throwable $e) {
    error_log('EndExternalDrivingOrder error: ' . $e->getMessage());
    replyExternalDrivingEnd(500, $notified ? '停驾通知已发送，订单状态提交失败' : '结束订单失败，请稍后重试');
} finally {
    if ($transaction) {
        try {
            $connection->rollback();
        } catch (Throwable $e) {
            error_log('EndExternalDrivingOrder rollback failed: ' . $e->getMessage());
        }
    }
    $database->close();
}
