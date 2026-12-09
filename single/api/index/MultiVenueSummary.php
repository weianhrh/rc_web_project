<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../venue/IncomeRevenueChannels.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');

function respond($code, $msg, $data = []) {
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function placeholders($values) {
    return implode(',', array_fill(0, count($values), '?'));
}

$database = new Database();

try {
    $sessionToken = $_COOKIE['session_token'] ?? null;
    if (!$sessionToken) {
        respond(1001, '用户未登录或会话已过期');
    }

    $user = $database->getUserBySessionToken($sessionToken);
    if (!$user || empty($user['id']) || empty($user['role_id'])) {
        respond(1001, '用户未登录或无权访问');
    }

    if (empty($user['is_mcn']) || empty($user['mcn_id'])) {
        respond(1003, '仅MCN账号可以查看全部场地汇总');
    }

    $authorizedVenues = incomeAuthorizedMcnVenues($database, $user['mcn_id']);
    if (!$authorizedVenues) {
        respond(1002, '当前账号没有可管理场地');
    }

    $venueIds = array_map(function ($venue) {
        return (int)$venue['id'];
    }, $authorizedVenues);
    $in = placeholders($venueIds);
    $period = $_GET['period'] ?? 'today';
    if (!is_string($period) || !in_array($period, ['today', 'yesterday'], true)) {
        respond(1004, '请选择今天或昨天');
    }
    $reportDate = new DateTimeImmutable($period === 'yesterday' ? 'yesterday' : 'today');
    $todayStart = $reportDate->format('Y-m-d 00:00:00');
    $todayEnd = $reportDate->modify('+1 day')->format('Y-m-d 00:00:00');

    $orderParams = array_merge([$todayStart, $todayEnd], $venueIds);
    $channelRows = incomeDeviceChannelRows(
        $database,
        "WHERE o.end_time >= ? AND o.end_time < ?
           AND o.status = '已完成'
           AND o.pays_type != '能量'
           AND (o.note <> 'gift' OR o.note IS NULL)
           AND o.reservation_id IN ($in)",
        $orderParams,
        true
    );
    if ($channelRows === false) {
        throw new RuntimeException('MCN device income query failed');
    }
    $channels = incomeChannelSummary($channelRows);
    $deviceEstimates = incomeDashboardDeviceEstimates($channels, $user['role_id']);
    $channelRowsByVenue = [];
    foreach ($channelRows as $row) {
        $channelRowsByVenue[(int)$row['reservation_id']][] = $row;
    }

    $giftParams = array_merge([$todayStart, $todayEnd], $venueIds);
    $giftRows = $database->query(
        "SELECT COALESCE(SUM(payment_amount), 0) AS gift_total
         FROM gift_orders
         WHERE send_time >= ? AND send_time < ?
           AND reservation_id IN ($in)",
        $giftParams
    );
    $giftPayment = ((float)($giftRows[0]['gift_total'] ?? 0) / 10) * 0.6;

    $promotionParams = array_merge([$todayStart, $todayEnd], $venueIds);
    $promotionRows = $database->query(
        "SELECT COALESCE(SUM(ROUND(o.payment_amount * 0.10, 2)), 0) AS promotion_income
         FROM orders o
         INNER JOIN users u ON u.uid = o.uid
         INNER JOIN venues promotion_venue ON promotion_venue.invite_code = u.invitation_code
         WHERE o.end_time >= ? AND o.end_time < ?
           AND o.status = '已完成'
           AND o.pays_type != '能量'
           AND (o.note <> 'gift' OR o.note IS NULL)
           AND o.reservation_id IS NOT NULL
           AND o.reservation_id > 0
           AND promotion_venue.id <> o.reservation_id
           AND promotion_venue.id IN ($in)",
        $promotionParams
    );
    $promotionIncome = (float)($promotionRows[0]['promotion_income'] ?? 0);

    $inviteParams = array_merge([$todayStart, $todayEnd], $venueIds);
    $inviteRows = $database->query(
        "SELECT COUNT(DISTINCT u.uid) AS invite_user_count
         FROM users u
         INNER JOIN venues v ON v.invite_code = u.invitation_code
         WHERE u.created_at >= ? AND u.created_at < ?
           AND v.id IN ($in)",
        $inviteParams
    );
    $todayInviteUsers = (int)($inviteRows[0]['invite_user_count'] ?? 0);

    $breakdownParams = array_merge(
        [$todayStart, $todayEnd], $venueIds,
        [$todayStart, $todayEnd], $venueIds
    );
    $breakdownRows = $database->query(
        "SELECT v.id AS venue_id,
                v.venue_name,
                COALESCE(g.gift_total, 0) AS gift_total,
                COALESCE(i.invite_count, 0) AS invite_count
         FROM venues v
         LEFT JOIN (
             SELECT reservation_id, SUM(payment_amount) AS gift_total
             FROM gift_orders
             WHERE send_time >= ? AND send_time < ?
               AND reservation_id IN ($in)
             GROUP BY reservation_id
         ) g ON g.reservation_id = v.id
         LEFT JOIN (
             SELECT iv.id AS venue_id, COUNT(DISTINCT u.uid) AS invite_count
             FROM venues iv
             LEFT JOIN users u
                    ON u.invitation_code = iv.invite_code
                   AND u.created_at >= ? AND u.created_at < ?
             WHERE iv.id IN ($in)
             GROUP BY iv.id
         ) i ON i.venue_id = v.id
         WHERE v.id IN ($in)
         ORDER BY v.id ASC",
        array_merge($breakdownParams, $venueIds)
    );

    foreach ([$giftRows, $promotionRows, $inviteRows, $breakdownRows] as $rows) {
        if ($rows === false) {
            throw new RuntimeException('MCN summary query failed');
        }
    }

    $venueSummaries = [];
    foreach ($breakdownRows as $row) {
        $venueId = (int)$row['venue_id'];
        $venueChannels = incomeChannelSummary($channelRowsByVenue[$venueId] ?? []);
        $venueEstimate = incomeDashboardDeviceEstimates($venueChannels, $user['role_id']);
        $orderTotal = array_sum(array_column($venueChannels, 'total_amount'));
        $venueGift = ((float)$row['gift_total'] / 10) * 0.6;
        $venueSummaries[] = [
            'venue_id' => $venueId,
            'venue_name' => $row['venue_name'],
            'order_count' => array_sum(array_column($venueChannels, 'total_records')),
            'order_total' => number_format($orderTotal, 2, '.', ''),
            'promotion_deduction' => number_format($venueEstimate['deduction'], 2, '.', ''),
            'gift_payment' => number_format($venueGift, 2, '.', ''),
            'estimated_income' => number_format($venueEstimate['device_income'] + $venueGift, 2, '.', ''),
            'invite_count' => (int)$row['invite_count'],
        ];
    }
    usort($venueSummaries, function ($left, $right) {
        return (float)$right['order_total'] <=> (float)$left['order_total']
            ?: $left['venue_id'] <=> $right['venue_id'];
    });

    respond(0, 'ok', [
        'period' => $period,
        'report_date' => $reportDate->format('Y-m-d'),
        'is_estimate' => true,
        'is_all' => true,
        'venue_count' => count($venueIds),
        'venue_id' => null,
        'venue_name' => '全部场地汇总',
        'venue_level' => 'MULTI',
        'withdraw_ratio' => null,
        'orderCount' => array_sum(array_column($channels, 'total_records')),
        'reservationCount' => 0,
        'queue_length' => 0,
        'totalPayment' => number_format($deviceEstimates['device_income'] + $giftPayment, 2, '.', ''),
        'totalPaymentBeforeDeduction' => number_format($deviceEstimates['device_before_deduction'] + $giftPayment, 2, '.', ''),
        'promotionDeduction' => number_format($deviceEstimates['deduction'], 2, '.', ''),
        'promotionIncome' => number_format($promotionIncome, 2, '.', ''),
        'devicePaymentBeforeDeduction' => number_format($deviceEstimates['device_before_deduction'], 2, '.', ''),
        'devicePayment' => number_format($deviceEstimates['device_income'], 2, '.', ''),
        'rcDeviceIncome' => number_format($deviceEstimates['rc_income'], 2, '.', ''),
        'traffic_scope' => 'mcn',
        'trafficPromotionIncome' => number_format($deviceEstimates['traffic_income'], 2, '.', ''),
        'giftPayment' => number_format($giftPayment, 2, '.', ''),
        'todayInviteUsers' => $todayInviteUsers,
        'venues' => $venueSummaries,
    ]);
} catch (Throwable $e) {
    error_log('MultiVenueSummary error: ' . $e->getMessage());
    respond(500, '服务器内部错误');
} finally {
    $database->close();
}

