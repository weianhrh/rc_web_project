<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/PromotionLedger.php';

date_default_timezone_set('Asia/Shanghai');
header('Cache-Control: no-store');

header('Content-Type: application/json; charset=utf-8');

function jsonOut($code, $msg, $data = []) {
    echo json_encode(
        ['code' => $code, 'msg' => $msg, 'data' => $data],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

function isValidDateYmd($value) {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
}

function rewardRatePercent($amount, $reward) {
    $amount = (float)$amount;
    if ($amount <= 0) {
        return 0.0;
    }
    return round(((float)$reward / $amount) * 100, 2);
}

// 各状态均按当前登录场地和收益归属日汇总。
function rewardHistory($database, $venueId, $today, $type, $detailDate = null) {
    $source = rcPromoSource($type);
    $from = "FROM {$source} vpr";
    $where = 'WHERE vpr.promotion_venue_id = ?';
    $params = [$venueId];
    if ($type === 'pending') {
        $where .= ' AND vpr.reward_date < ?';
        $params[] = $today;
    }
    if ($detailDate !== null) {
        $where .= ' AND vpr.reward_date = ?';
        $params[] = $detailDate;
    }

    // 金额由数据库使用十进制求和，汇总不受分页或列表长度影响。
    $totals = 'COUNT(*) AS order_count,
               ROUND(COALESCE(SUM(vpr.order_amount), 0), 2) AS order_amount,
               ROUND(COALESCE(SUM(vpr.reward_amount), 0), 2) AS reward_amount';
    $byDate = [];
    if ($detailDate === null) {
        $extra = $type === 'settled' ? ',
            MIN(vpr.settled_at) AS first_settled_at,
            MAX(vpr.settled_at) AS last_settled_at,
            GROUP_CONCAT(DISTINCT vpr.settlement_batch_id ORDER BY vpr.settlement_batch_id) AS settlement_batch_ids' : '';
        $days = $database->query(
            "SELECT vpr.reward_date, {$totals}{$extra} {$from} {$where}
             GROUP BY vpr.reward_date WITH ROLLUP", $params
        );
        if ($days === false) {
            throw new RuntimeException('按天汇总推广收益失败');
        }
        // WITH ROLLUP 的最后一行是全部日期的合计。没有记录时返回空数组。
        $total = array_pop($days);
        $byDate = $days;
        usort($byDate, static function ($a, $b) {
            return strcmp($b['reward_date'], $a['reward_date']);
        });
    } else {
        $rows = $database->query("SELECT {$totals} {$from} {$where}", $params);
        if (!$rows) {
            throw new RuntimeException('推广收益明细汇总失败');
        }
        $total = $rows[0];
    }
    $summary = [
        'order_count' => (int)($total['order_count'] ?? 0),
        'order_amount' => (float)($total['order_amount'] ?? 0),
        'reward_amount' => (float)($total['reward_amount'] ?? 0),
    ];
    $summary['reward_rate_percent'] = rewardRatePercent($summary['order_amount'], $summary['reward_amount']);
    $result = ['summary' => $summary, 'by_date' => $byDate, 'list' => []];
    // 兼容旧版默认返回的最近明细，新页面只在点击日期后加载。
    if ($detailDate === null && ($_GET['include_list'] ?? '') === '0') {
        return $result;
    }
    $limit = $detailDate === null ? 500 : 2000;
    $page = $detailDate === null ? 1 : max(1, min(1000000, (int)($_GET['page'] ?? 1)));
    $offset = ($page - 1) * $limit;
    $sort = $type === 'settled' ? 'vpr.settled_at DESC,' : '';
    $rows = $database->query(
        "SELECT vpr.id, vpr.order_id, vpr.reward_date, vpr.invite_code, vpr.invitee_uid,
                vpr.order_amount, vpr.reward_amount, vpr.reward_rate, vpr.reward_status,
                vpr.generated_at, vpr.settled_at, vpr.settlement_batch_id,
                u.nickname AS invitee_nickname
         {$from} LEFT JOIN users u ON u.uid = vpr.invitee_uid
         {$where}
         ORDER BY {$sort} vpr.reward_date DESC, vpr.generated_at DESC, vpr.id DESC
         LIMIT {$limit} OFFSET {$offset}", $params
    );
    if ($rows === false) {
        throw new RuntimeException('查询推广收益明细失败');
    }
    foreach ($rows as $row) {
        $result['list'][] = [
            'id' => (int)$row['id'],
            'order_id' => (string)$row['order_id'],
            'reward_date' => (string)$row['reward_date'],
            'invitee_uid' => (int)$row['invitee_uid'],
            'invitee_nickname' => (string)($row['invitee_nickname'] ?? ''),
            'invitation_code' => (string)$row['invite_code'],
            'order_amount' => number_format((float)$row['order_amount'], 2, '.', ''),
            'reward_amount' => number_format((float)$row['reward_amount'], 2, '.', ''),
            'reward_rate_percent' => round((float)$row['reward_rate'] * 100, 2),
            'generated_status' => (string)$row['reward_status'],
            'recorded_at' => (string)$row['generated_at'],
            'settled_at' => (string)($row['settled_at'] ?? ''),
            'settlement_batch_id' => (string)($row['settlement_batch_id'] ?? ''),
        ];
    }
    $result['page'] = $page;
    $result['has_more'] = $offset + $limit < $summary['order_count'];
    return $result;
}

// 确保申请或打款恰好发生在读取过程中时，各状态也来自同一时点。
function readRewardHistory($database, $venueId, $today, $types, $detailDate = null) {
    $conn = $database->getConnection();
    if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$conn->begin_transaction()) {
        throw new RuntimeException('读取推广收益失败');
    }
    try {
        $history = [];
        foreach ($types as $type) {
            $history[$type] = rewardHistory($database, $venueId, $today, $type, $detailDate);
        }
        $conn->commit();
        return $history;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

$database = new Database();

try {
    $sessionToken = $_COOKIE['session_token'] ?? null;
    if (!$sessionToken) {
        jsonOut(1001, '用户未登录或会话已过期');
    }

    $user = $database->getUserBySessionToken($sessionToken);
    if (!$user || empty($user['role_id'])) {
        jsonOut(1001, '用户未登录或无权访问');
    }

    // 推广收益按当前后台账号绑定的场地归属，与首页 DailySummaryStatsv2.php 保持一致。
    $venueId = (int)($user['venue_id'] ?? 0);
    if ($venueId <= 0) {
        jsonOut(1002, '当前账号未绑定有效场地');
    }

    $date = trim($_GET['date'] ?? date('Y-m-d'));
    if (!isValidDateYmd($date)) {
        jsonOut(400, '日期格式不正确');
    }
    $today = date('Y-m-d');
    $mode = trim($_GET['mode'] ?? 'summary');
    $detailType = trim($_GET['detail_type'] ?? '');
    $detailDate = trim($_GET['detail_date'] ?? $date);
    if ($mode === 'detail') {
        if (!in_array($detailType, ['dynamic', 'pending', 'held', 'settled'], true)) {
            jsonOut(400, '明细类型不正确');
        }
        if (!isValidDateYmd($detailDate)) {
            jsonOut(400, '明细日期格式不正确');
        }
        $date = $detailDate;
    }

    $startAt = $date . ' 00:00:00';
    $endAt = $date . ' 23:59:59';

    $venueRows = $database->query(
        "SELECT venue_name, invite_code FROM venues WHERE id = ? LIMIT 1",
        [$venueId]
    );
    if ($venueRows === false || count($venueRows) === 0) {
        jsonOut(1003, '当前绑定场地不存在');
    }

    $venueName = (string)($venueRows[0]['venue_name'] ?? '');
    $venueInviteCode = (string)($venueRows[0]['invite_code'] ?? '');

    if ($mode === 'detail' && $detailType !== 'dynamic') {
        $history = readRewardHistory($database, $venueId, $today, [$detailType], $detailDate);
        jsonOut(200, 'ok', [
            'mode' => 'detail',
            'detail_type' => $detailType,
            'date' => $detailDate,
            'venue_id' => $venueId,
            'venue_name' => $venueName,
            'invite_code' => $venueInviteCode,
        ] + $history[$detailType]);
    }

    // 动态预估口径：
    // 当前场地邀请码推广来的历史用户，所选日期在其他场地完成的真实消费，
    // 按 orders.payment_amount * 10% 预估推广收益，排除能量/礼物订单。
    $dynamicSql = "SELECT
                o.order_id,
                o.reservation_id,
                o.uid,
                o.payment_amount,
                o.start_time,
                o.end_time,
                u.invitation_code,
                u.nickname AS invitee_nickname,
                consumer_venue.venue_name AS consumer_venue_name
            FROM orders o
            INNER JOIN users u
                   ON u.uid = o.uid
            LEFT JOIN venues consumer_venue
                   ON consumer_venue.id = o.reservation_id
            WHERE u.invitation_code = ?
              AND o.reservation_id IS NOT NULL
              AND o.reservation_id > 0
              AND o.reservation_id <> ?
              AND o.status = '已完成'
              AND o.end_time >= ?
              AND o.end_time <= ?
              AND COALESCE(o.payment_amount, 0) > 0
              AND (o.pays_type IS NULL OR o.pays_type <> '能量')
              AND (o.note IS NULL OR o.note <> 'gift')
            ORDER BY o.end_time DESC, o.order_id DESC";

    $dynamicRows = $database->query($dynamicSql, [$venueInviteCode, $venueId, $startAt, $endAt]);
    if ($dynamicRows === false) {
        jsonOut(500, '推广收益动态预估查询失败');
    }

    $dynamicOrderAmount = 0.0;
    $dynamicRewardAmount = 0.0;
    $dynamicList = [];
    $rewardRate = 0.10;

    foreach ($dynamicRows as $row) {
        $paymentAmount = (float)($row['payment_amount'] ?? 0);
        $promotionAmount = round($paymentAmount * $rewardRate, 2);
        $rewardRatePercent = 10.0;

        $dynamicOrderAmount += $paymentAmount;
        $dynamicRewardAmount += $promotionAmount;

        $dynamicList[] = [
            'order_id' => (string)$row['order_id'],
            'venue_id' => (int)$row['reservation_id'],
            'consumer_venue_name' => (string)($row['consumer_venue_name'] ?? ''),
            'invitee_uid' => (int)$row['uid'],
            'invitee_nickname' => (string)($row['invitee_nickname'] ?? ''),
            'order_amount' => number_format($paymentAmount, 2, '.', ''),
            'reward_amount' => number_format($promotionAmount, 2, '.', ''),
            'reward_rate_percent' => $rewardRatePercent,
            'invitation_code' => (string)($row['invitation_code'] ?? ''),
            'invitation_venue_id' => $venueId,
            'start_time' => $row['start_time'],
            'end_time' => $row['end_time'],
            'recorded_at' => date('Y-m-d H:i:s'),

            // 兼容旧页面字段，防止前端缓存未及时更新时显示异常。
            'estimated_reward_amount' => number_format($promotionAmount, 2, '.', ''),
            'generated_status' => 'dynamic_preview',
            'pays_type' => '',
        ];
    }

    $dynamicRatePercent = rewardRatePercent($dynamicOrderAmount, $dynamicRewardAmount);

    if ($mode === 'detail' && $detailType === 'dynamic') {
        jsonOut(200, 'ok', [
            'mode' => 'detail',
            'detail_type' => 'dynamic',
            'date' => $detailDate,
            'venue_id' => $venueId,
            'venue_name' => $venueName,
            'invite_code' => $venueInviteCode,
            'summary' => [
                'reward_amount' => round($dynamicRewardAmount, 2),
                'order_count' => count($dynamicList),
                'order_amount' => round($dynamicOrderAmount, 2),
                'reward_rate_percent' => $dynamicRatePercent,
            ],
            'list' => $dynamicList,
        ]);
    }

    $history = readRewardHistory($database, $venueId, $today, ['pending', 'held', 'settled']);
    $unsettledCents = (int)round($history['pending']['summary']['reward_amount'] * 100)
                    + (int)round($history['held']['summary']['reward_amount'] * 100);

    jsonOut(200, 'ok', [
        'date' => $date,
        'venue_id' => $venueId,
        'venue_name' => $venueName,
        'invite_code' => $venueInviteCode,
        'today_preview' => [
            'summary' => [
                'reward_amount' => round($dynamicRewardAmount, 2),
                'order_count' => count($dynamicList),
                'order_amount' => round($dynamicOrderAmount, 2),
                'reward_rate_percent' => $dynamicRatePercent,
            ],
            'list' => $dynamicList,
        ],
        'withdrawal_rule' => rcPromoThresholdRule(
            number_format($history['pending']['summary']['reward_amount'], 2, '.', ''), rcPromoThreshold($database)
        ),
        'pending_history' => $history['pending'],
        'held_history' => $history['held'],
        'settled_history' => $history['settled'],
        'unsettled_reward_amount' => $unsettledCents / 100,
        'show_withdrawal_link' => (int)$user['role_id'] === 3
            && (empty($user['is_mcn']) || ($_COOKIE['venue_scope'] ?? 'all') !== 'all'),
        'summary' => [
            'settled_reward_amount' => round($dynamicRewardAmount, 2),
            'settled_order_count' => count($dynamicList),
            'settled_order_amount' => round($dynamicOrderAmount, 2),
            'reward_rate_percent' => $dynamicRatePercent,
            'dynamic_reward_rate' => $rewardRate,
            'dynamic_reward_rate_percent' => 10,

            // 兼容旧页面字段。
            'estimated_reward_amount' => round($dynamicRewardAmount, 2),
            'valid_order_count' => count($dynamicList),
            'valid_order_amount' => round($dynamicOrderAmount, 2),
        ],
        'list' => $dynamicList,
    ]);
} catch (Throwable $e) {
    error_log('GetInviteRewardPreview error: ' . $e->getMessage());
    jsonOut(500, '服务器内部错误');
} finally {
    $database->close();
}
