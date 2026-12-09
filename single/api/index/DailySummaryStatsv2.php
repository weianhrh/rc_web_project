<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../venue/IncomeRevenueChannels.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');
// api/index/DailySummaryStatsv2.php
// Check for session token in cookie
if (!isset($_COOKIE['session_token'])) {
    header("Location: login.html");
    exit;
}

// Create database connection
$database = new Database();
$session_token = $_COOKIE['session_token'] ?? null;

// Validate session token
if (!$session_token) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或会话已过期', 'data' => []]);
    exit;
}

$user = $database->getUserBySessionToken($session_token);

// Validate user and role
if (!$user || !$user['role_id']) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或无权访问', 'data' => []]);
    exit;
}

$role_id = $user['role_id'];
$today = date('Y-m-d');
// $today = date('Y-m-d', strtotime('-1 day'));
// 当天时间范围
$todayStart = $today . ' 00:00:00';
$tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));
$venue_id = (int)($user['venue_id'] ?? 0);
$platformTrafficIncome = null;
try {
    if (!incomeIsMcnAccount($user) && in_array((int)$role_id, [1, 2], true)) {
        $scope = incomeRevenueScope($database, $user);
        $platformTrafficIncome = number_format(
            incomeDashboardTrafficEstimate($database, $todayStart, $tomorrowStart, $scope, $role_id),
            2,
            '.',
            ''
        );
    } else {
        // The venue dashboard reads its selected venue only.
        incomeRevenueScope($database, $user, true);
    }
} catch (Throwable $e) {
    $code = $e instanceof RuntimeException && (int)$e->getCode() === 403 ? 403 : 500;
    $message = $code === 403 ? $e->getMessage() : '推广流量收益查询失败';
    if ($code === 500) {
        error_log('DailySummaryStatsv2 traffic scope error: ' . $e->getMessage());
    }
    echo json_encode(['code' => $code, 'msg' => $message, 'data' => []], JSON_UNESCAPED_UNICODE);
    $database->close();
    exit;
}

if ($venue_id <= 0) {
    echo json_encode([
        'code' => 0,
        'msg' => '',
        'data' => [
            'traffic_only' => true,
            'traffic_scope' => 'platform',
            'trafficPromotionIncome' => $platformTrafficIncome,
        ],
    ], JSON_UNESCAPED_UNICODE);
    $database->close();
    exit;
}
$venue_name = null; // Default value
$venue_invite_code = '';

// Get venue name and queue length
$queue_length = 0;
if ($venue_id) {
    $venue_level = 'A';
    $withdraw_ratio = 80;
    
    if ($venue_id) {
        $venueNameSql = "SELECT venue_name, queue_length, venue_level, invite_code FROM venues WHERE id = ?";
        $venueNameResult = $database->query($venueNameSql, [$venue_id]);
        if ($venueNameResult) {
            $venue_name = $venueNameResult[0]['venue_name'] ?? null;
            $queue_length = $venueNameResult[0]['queue_length'] ?? 0;
            $venue_invite_code = trim((string)($venueNameResult[0]['invite_code'] ?? ''));
    
            $venue_level = strtoupper(trim($venueNameResult[0]['venue_level'] ?? 'A'));
            if (!in_array($venue_level, ['S', 'A', 'B', 'C', 'D'], true)) {
                $venue_level = 'A';
            }
    
            // 当前只启用 A / C
            if ($venue_level === 'C') {
                $withdraw_ratio = 60;
            } else {
                $withdraw_ratio = 80;
            }
        }
    }
    $venueNameResult = $database->query($venueNameSql, [$venue_id]);
    if ($venueNameResult) {
        $venue_name = $venueNameResult[0]['venue_name'] ?? null;
        $queue_length = $venueNameResult[0]['queue_length'] ?? 0;
        $venue_invite_code = trim((string)($venueNameResult[0]['invite_code'] ?? ''));
    }
}

// Order count query
$orderCountSql = "SELECT COUNT(*) AS order_count FROM orders WHERE end_time >= ? AND end_time < ?" .
    ($venue_id ? " AND reservation_id = ?" : "");

$orderParams = [$todayStart, $tomorrowStart];
if ($venue_id) {
    $orderParams[] = $venue_id;
}
$orderCount = $database->query($orderCountSql, $orderParams)[0]['order_count'];
// Reservation count query
$reservationCountSql = "SELECT COUNT(*) AS reservation_count FROM Reservations WHERE reservation_time >= ? AND reservation_time < ?" .
    ($venue_id ? " AND reservation_id = ?" : "");
$reservationParams = [$todayStart, $tomorrowStart];
if ($venue_id) {
    $reservationParams[] = $venue_id;
}
$reservationCount = $database->query($reservationCountSql, $reservationParams)[0]['reservation_count'];



// 首页和渠道明细按设备订单的同一口径计算预估收益。
$channelRows = incomeDeviceChannelRows(
    $database,
    "WHERE o.end_time >= ? AND o.end_time < ?
       AND o.status = '已完成'
       AND o.pays_type != '能量'
       AND (o.note <> 'gift' OR o.note IS NULL)
       AND o.reservation_id = ?",
    [$todayStart, $tomorrowStart, $venue_id]
);
if ($channelRows === false) {
    echo json_encode(['code' => 500, 'msg' => '设备收益查询失败', 'data' => []], JSON_UNESCAPED_UNICODE);
    $database->close();
    exit;
}
$deviceEstimates = incomeDashboardDeviceEstimates(incomeChannelSummary($channelRows), $role_id);
$devicePaymentBeforeDeductionRaw = $deviceEstimates['device_before_deduction'];
$promotionDeduction = $deviceEstimates['deduction'];
$devicePaymentRaw = $deviceEstimates['device_income'];
$devicePaymentBeforeDeduction = number_format($devicePaymentBeforeDeductionRaw, 2, '.', '');
$devicePayment = number_format($devicePaymentRaw, 2, '.', '');

// 礼物收益：从 gift_orders 按 send_time 当天统计
$giftPaymentSql = "SELECT COALESCE(SUM(payment_amount), 0) AS venue_gift_total
                   FROM gift_orders
                   WHERE send_time >= ?
                     AND send_time < ?" .
                   ($venue_id ? " AND reservation_id = ?" : "");

$giftPaymentParams = [$todayStart, $tomorrowStart];

if ($venue_id) {
    $giftPaymentParams[] = $venue_id;
}

$venueGiftTotal = $database->query($giftPaymentSql, $giftPaymentParams)[0]['venue_gift_total'] ?? '0.00';

// 礼物收益 = 礼物金币 / 10 * 60%
$giftPayment = number_format(((float)$venueGiftTotal / 10) * 0.6, 2, '.', '');


// 预估今日收益包含两个设备渠道的预估收益与礼物收益。
$totalPaymentBeforeDeductionRaw = $devicePaymentBeforeDeductionRaw + (float)$giftPayment;
$totalPaymentBeforeDeduction = number_format($totalPaymentBeforeDeductionRaw, 2, '.', '');
$totalPayment = number_format($devicePaymentRaw + (float)$giftPayment, 2, '.', '');

// 当天推广收益动态预估：
// 当前场地邀请码推广来的历史用户，今天在其他场地完成真实驾驶消费，按 payment_amount * 10% 预估。
$promotionIncomeSql = "SELECT COALESCE(SUM(ROUND(o.payment_amount * 0.10, 2)), 0) AS promotion_income
                       FROM orders o
                       INNER JOIN users u
                               ON u.uid = o.uid
                       INNER JOIN venues promotion_venue
                               ON promotion_venue.invite_code = u.invitation_code
                       WHERE o.end_time >= ? AND o.end_time < ?
                         AND o.status = '已完成'
                         AND o.pays_type != '能量'
                         AND (o.note <> 'gift' OR o.note IS NULL)
                         AND u.invitation_code IS NOT NULL
                         AND u.invitation_code <> ''
                         AND u.invitation_code <> '0000'
                         AND o.reservation_id IS NOT NULL
                         AND o.reservation_id > 0
                         AND promotion_venue.id <> o.reservation_id" .
                      ($venue_id ? " AND promotion_venue.id = ?" : "");

$promotionIncomeParams = [$todayStart, $tomorrowStart];
if ($venue_id) {
    $promotionIncomeParams[] = $venue_id;
}

$promotionIncomeResult = $database->query($promotionIncomeSql, $promotionIncomeParams);
$promotionIncome = number_format((float)($promotionIncomeResult[0]['promotion_income'] ?? 0), 2, '.', '');

// 今天有效引流用户：当天通过本场邀请码完成注册。
$todayInviteUsers = 0;
$inviteBaseTarget = 5;
$inviteExcellentTarget = 10;
$zeroInviteStreakDays = 0;
$zeroInviteStreakCapped = false;
if ($venue_id) {
    $todayInviteUsersSql = "SELECT COUNT(DISTINCT u.uid) AS invite_user_count
                            FROM users u
                            INNER JOIN venues v
                                    ON v.invite_code = u.invitation_code
                            WHERE u.created_at >= ?
                              AND u.created_at < ?
                              AND u.invitation_code IS NOT NULL
                              AND u.invitation_code <> ''
                              AND u.invitation_code <> '0000'
                              AND v.id = ?";
    $todayInviteUsersResult = $database->query(
        $todayInviteUsersSql,
        [$todayStart, $tomorrowStart, $venue_id]
    );
    $todayInviteUsers = (int)($todayInviteUsersResult[0]['invite_user_count'] ?? 0);

    if ($venue_invite_code !== '' && $venue_invite_code !== '0000') {
        $recentInviteRows = $database->query(
            "SELECT DATE(created_at) AS invite_date, COUNT(*) AS invite_count
             FROM users
             WHERE created_at >= CURDATE() - INTERVAL 5 DAY
               AND created_at < CURDATE()
               AND invitation_code = ?
             GROUP BY DATE(created_at)",
            [$venue_invite_code]
        );
        $inviteDates = [];
        foreach ($recentInviteRows ?: [] as $recentInviteRow) {
            $inviteDates[(string)$recentInviteRow['invite_date']] = (int)$recentInviteRow['invite_count'];
        }
        for ($daysAgo = 1; $daysAgo <= 5; $daysAgo++) {
            $date = date('Y-m-d', strtotime('-' . $daysAgo . ' day'));
            if (($inviteDates[$date] ?? 0) > 0) {
                break;
            }
            $zeroInviteStreakDays++;
        }
        $zeroInviteStreakCapped = $zeroInviteStreakDays >= 5;
    }
}
// Report count
$reportCountSql = "SELECT COUNT(r.device_id) AS report_count
                   FROM Reports r
                   JOIN vehicles v ON r.device_id = v.serial_number  
                   WHERE v.bind_site = ? AND (r.status  = '未处理' OR r.status  = '处理中')";
$reportCountResult = $database->query($reportCountSql, [$venue_id]);

// Output data as JSON
echo json_encode([
    'code' => 0,
    'msg' => '',
    'data' => [
        'venue_level' => $venue_level,
        'withdraw_ratio' => $withdraw_ratio,
        'orderCount' => $orderCount,
        'reservationCount' => $reservationCount,
        'venue_id' => $venue_id,
        'venue_name' => $venue_name,
        'queue_length' => 0,
        'totalPayment' => $totalPayment,
        'totalPaymentBeforeDeduction' => $totalPaymentBeforeDeduction,
        'promotionDeduction' => number_format($promotionDeduction, 2, '.', ''),
        'promotionIncome' => $promotionIncome,
        'todayInviteUsers' => $todayInviteUsers,
        'inviteBaseTarget' => $inviteBaseTarget,
        'inviteExcellentTarget' => $inviteExcellentTarget,
        'zeroInviteStreakDays' => $zeroInviteStreakDays,
        'zeroInviteStreakCapped' => $zeroInviteStreakCapped,
        'devicePaymentBeforeDeduction' => $devicePaymentBeforeDeduction,
        'devicePayment' => $devicePayment,
        'rcDeviceIncome' => number_format($deviceEstimates['rc_income'], 2, '.', ''),
        'trafficPromotionIncome' => $platformTrafficIncome ?? number_format($deviceEstimates['traffic_income'], 2, '.', ''),
        'traffic_scope' => $platformTrafficIncome !== null ? 'platform' : 'venue',
        'giftPayment' => $giftPayment,
        'reportCount' => $reportCountResult[0]['report_count']
    ]
]);

// Close database connection
$database->close();
?>
