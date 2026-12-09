<?php
require_once __DIR__ . '/../Database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function replyActiveDrivingOrders($code, $message, $data = [], $count = 0, $page = 1) {
    echo json_encode([
        'code' => $code,
        'msg' => $message,
        'count' => $count,
        'page' => $page,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE);
}

$token = $_COOKIE['session_token'] ?? '';
if (!is_string($token) || $token === '') {
    replyActiveDrivingOrders(1001, '用户未登录或会话已过期');
    return;
}

$database = new Database();
try {
    $user = $database->getUserBySessionToken($token);
    $roleId = (int)($user['role_id'] ?? 0);
    if (!in_array($roleId, [1, 2, 3, 4], true)) {
        replyActiveDrivingOrders(1001, '用户未登录或无权访问');
        return;
    }

    $venueId = (int)($user['venue_id'] ?? 0);
    $isMcn = ($user['account_type'] ?? 'single') === 'mcn';
    $limitToVenue = $isMcn || !in_array($roleId, [1, 2], true);
    if ($limitToVenue && $venueId <= 0) {
        replyActiveDrivingOrders(403, '当前账号没有可查看的场地');
        return;
    }
    if ($isMcn) {
        $membership = $database->query(
            "SELECT mv.venue_id FROM mcn_venues mv
             INNER JOIN mcn_organizations mo ON mo.id = mv.mcn_id AND mo.status = 1
             WHERE mv.mcn_id = ? AND mv.venue_id = ? AND mv.status = 1
             LIMIT 1",
            [(int)($user['mcn_id'] ?? 0), $venueId]
        );
        if ($membership === false) {
            throw new RuntimeException('MCN venue lookup failed');
        }
        if (!$membership) {
            replyActiveDrivingOrders(403, '无权查看当前场地');
            return;
        }
    }

    $platformLabels = [
        'dn' => 'DriveNet',
        'xhyk' => '星河远控',
        'kwx' => '酷玩星',
        'xhq' => '小红七',
        'xxyk' => '小熊远控',
    ];
    $legacyTable = $database->query(
        "SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dn_orders' LIMIT 1"
    );
    if ($legacyTable === false) {
        throw new RuntimeException('Legacy order table check failed');
    }

    // RC orders continue to follow the reservation's status and driving details.
    $selects = [
        "SELECT CONVERT(r.order_number USING utf8mb4) COLLATE utf8mb4_bin AS order_number,
                r.reservation_id,
                r.user_id,
                u.nickname,
                COALESCE(r.driving_start_time, r.reservation_time) AS driving_start_time,
                r.driving_duration,
                CONVERT(r.pay_type USING utf8mb4) COLLATE utf8mb4_bin AS pay_type,
                CONVERT((
                    SELECT v.name FROM vehicles v
                    WHERE v.driver_id = r.user_id AND v.bind_site = r.reservation_id
                    ORDER BY v.id LIMIT 1
                ) USING utf8mb4) COLLATE utf8mb4_bin AS vehicle_name,
                'rc' AS order_source
         FROM Reservations r
         LEFT JOIN users u ON u.uid = r.user_id
         WHERE r.order_status = '正在驾驶'" . ($limitToVenue ? ' AND r.reservation_id = ?' : ''),
    ];
    $params = $limitToVenue ? [$venueId] : [];

    $platformsByTable = ['orders' => array_keys($platformLabels)];
    if ($legacyTable) {
        $platformsByTable['dn_orders'] = ['dn'];
    }
    foreach ($platformsByTable as $table => $platforms) {
        $matches = [];
        foreach ($platforms as $platform) {
            $matches[] = '(CAST(o.note AS BINARY) = CAST(? AS BINARY)
                         AND CAST(o.status AS BINARY) = CAST(? AS BINARY))';
            $params[] = $platform . '订单';
            $params[] = $platform . '驾驶中';
        }
        $statuses = implode(' OR ', $matches);
        $venueFilter = $limitToVenue ? ' AND o.reservation_id = ?' : '';
        if ($limitToVenue) {
            $params[] = $venueId;
        }

        // DR resolves existing DN orders in the legacy table first.
        $legacyFilter = '';
        if ($table === 'orders' && $legacyTable) {
            $legacyFilter = " AND NOT EXISTS (
                SELECT 1 FROM dn_orders legacy_order
                WHERE CAST(o.note AS BINARY) = CAST('dn订单' AS BINARY)
                  AND CAST(legacy_order.note AS BINARY) = CAST('dn订单' AS BINARY)
                  AND legacy_order.reservation_id = o.reservation_id
                  AND CAST(legacy_order.order_id AS BINARY) = CAST(o.order_id AS BINARY)
            )";
        }

        $selects[] = "SELECT CONVERT(o.order_id USING utf8mb4) COLLATE utf8mb4_bin AS order_number,
                             o.reservation_id,
                             o.uid AS user_id,
                             NULL AS nickname,
                             o.start_time AS driving_start_time,
                             o.billing_rules AS driving_duration,
                             CONVERT(o.pays_type USING utf8mb4) COLLATE utf8mb4_bin AS pay_type,
                             CONVERT(COALESCE(NULLIF(v.name, ''), o.serial_number) USING utf8mb4)
                                 COLLATE utf8mb4_bin AS vehicle_name,
                             CONVERT(o.note USING utf8mb4) AS order_source
                      FROM $table o
                      LEFT JOIN vehicles v ON v.serial_number = o.serial_number
                      WHERE o.end_time IS NULL AND ($statuses)$venueFilter$legacyFilter";
    }

    $combinedSql = implode(' UNION ALL ', $selects);
    $countRows = $database->query("SELECT COUNT(*) AS count FROM ($combinedSql) active_orders", $params);
    if ($countRows === false) {
        throw new RuntimeException('Active order count failed');
    }
    $count = (int)$countRows[0]['count'];
    $limit = max(1, min(100, (int)($_GET['limit'] ?? 100)));
    $page = max(1, min((int)($_GET['page'] ?? 1), (int)ceil($count / $limit)));
    $offset = ($page - 1) * $limit;

    $rows = $database->query(
        "SELECT * FROM ($combinedSql) active_orders
         ORDER BY driving_start_time DESC, order_number DESC, order_source
         LIMIT ?, ?",
        array_merge($params, [$offset, $limit])
    );
    if ($rows === false) {
        throw new RuntimeException('Active order list failed');
    }

    foreach ($rows as &$row) {
        $source = $row['order_source'];
        $row['order_status'] = '正在驾驶';
        $row['can_complete'] = $source === 'rc';
        $platform = substr($source, 0, -strlen('订单'));
        $row['order_source_label'] = $platformLabels[$platform] ?? '';
        unset($row['order_source']);
    }
    unset($row);
    replyActiveDrivingOrders(0, '', $rows, $count, $page);
} catch (Throwable $e) {
    error_log('GetActiveDrivingOrders error: ' . $e->getMessage());
    replyActiveDrivingOrders(500, '驾驶订单加载失败，请稍后重试');
} finally {
    $database->close();
}
