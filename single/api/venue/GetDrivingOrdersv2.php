<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/IncomeRevenueChannels.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function replyIncomeError($database, $code, $message) {
    echo json_encode(['code' => $code, 'msg' => $message, 'data' => []], JSON_UNESCAPED_UNICODE);
    $database->close();
    exit;
}

$database = new Database();
$session_token = $_COOKIE['session_token'] ?? null;

if (!$session_token) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或会话已过期', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$user = $database->getUserBySessionToken($session_token);
if (!$user || !isset($user['role_id'])) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或无权访问', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$role_id = (int)$user['role_id'];
$username = trim($user['username'] ?? '');

$page  = max(1, (int)($_GET['page'] ?? 1));
$limit = (int)($_GET['limit'] ?? 20);
if ($limit <= 0) {
    $limit = 20;
}
if ($limit > 100) {
    $limit = 100;
}
$offset = ($page - 1) * $limit;

// order_type=device：设备订单；order_type=gift：礼物订单
$order_type = $_GET['order_type'] ?? 'device';
$order_type = ($order_type === 'gift') ? 'gift' : 'device';

$order_number   = trim($_GET['order_number'] ?? '');
$uid            = trim($_GET['uid'] ?? '');
$serial_number  = trim($_GET['serial_number'] ?? '');

// 兼容旧参数 start_date/end_date，同时支持 start_time/end_time
$start_time     = trim($_GET['start_time'] ?? ($_GET['start_date'] ?? ''));
$end_time       = trim($_GET['end_time'] ?? ($_GET['end_date'] ?? ''));

$status         = trim($_GET['status'] ?? '');
$exclude_energy = $_GET['exclude_energy'] ?? 'off';

$revenueChannel = $_GET['revenue_channel'] ?? 'all';
if (!in_array($revenueChannel, ['all', 'rc', 'promotion'], true)) {
    replyIncomeError($database, 400, '收益渠道无效');
}

$dashboardScope = ($_GET['scope'] ?? '') === 'dashboard';
try {
    $revenueScope = incomeRevenueScope($database, $user);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode() === 403 ? 403 : 500;
    replyIncomeError($database, $code, $code === 403 ? $e->getMessage() : '收益查询失败');
}
$venueIds = $revenueScope['venue_ids'];
$venuePlaceholders = implode(',', array_fill(0, count($venueIds), '?'));

/**
 * 针对指定后台账号隐藏 2026 年 7 月之前的收入明细
 * 账号：cc0123456
 * 生效逻辑：
 * 1. 查询结束时间早于 2026-07-01，直接返回空数据。
 * 2. 查询开始时间为空或早于 2026-07-01，强制改成 2026-07-01 00:00:00。
 * 3. 前端就算手动改参数，也查不到 2026-07-01 之前的收入明细。
 */
$incomeLimitUsers = ['cc0123456'];
$incomeVisibleFrom = '2026-07-01 00:00:00';
$isIncomeLimitedUser = in_array($username, $incomeLimitUsers, true);

function normalizeIncomeDateTime($value) {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }

    // 兼容 datetime-local 传来的 2026-07-01T00:00
    $value = str_replace('T', ' ', $value);

    // 如果只有到分钟，补秒
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
        $value .= ':00';
    }

    // 如果只有日期，补当天开始
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        $value .= ' 00:00:00';
    }

    return $value;
}

function isBeforeIncomeVisibleFrom($value, $incomeVisibleFrom) {
    $value = normalizeIncomeDateTime($value);
    if ($value === '') {
        return false;
    }

    $time = strtotime($value);
    $limit = strtotime($incomeVisibleFrom);

    if ($time === false || $limit === false) {
        return false;
    }

    return $time < $limit;
}

if ($isIncomeLimitedUser) {
    $start_time = normalizeIncomeDateTime($start_time);
    $end_time   = normalizeIncomeDateTime($end_time);

    // 如果结束时间都在 2026-07-01 之前，直接返回空数据
    if ($end_time !== '' && isBeforeIncomeVisibleFrom($end_time, $incomeVisibleFrom)) {
        echo json_encode([
            'code' => 0,
            'msg'  => '',
            'order_type' => $order_type,
            'role_id' => $role_id,
            'count' => 0,
            'data'  => [],
            'total_income' => 0.00,
            'total_payment_amount' => 0.00,
            'channel_summary' => incomeChannelSummary(),
            'traffic_scope' => $revenueScope['kind'],
            'income_visible_from' => $incomeVisibleFrom
        ], JSON_UNESCAPED_UNICODE);

        $database->close();
        exit;
    }

    // 没传开始时间，或者开始时间早于 2026-07-01，都强制从 2026-07-01 开始查
    if ($start_time === '' || isBeforeIncomeVisibleFrom($start_time, $incomeVisibleFrom)) {
        $start_time = $incomeVisibleFrom;
    }
}

$endComparison = '<=';
if ($dashboardScope && $end_time !== '') {
    $dateTime = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $end_time,
        new DateTimeZone('Asia/Shanghai')
    );
    if ($dateTime !== false && $dateTime->format('Y-m-d H:i:s') === $end_time) {
        // 在首页跳转范围内，包含最后一秒内的全部订单。
        $end_time = $dateTime->modify('+1 second')->format('Y-m-d H:i:s');
        $endComparison = '<';
    }
}

if ($order_type === 'gift') {
    // =========================
    // 礼物订单：gift_orders
    // =========================
    $whereSql = " WHERE 1=1";
    $params = [];

    if ($uid !== '') {
        $whereSql .= " AND g.uid = ?";
        $params[] = $uid;
    }

    // 礼物订单按 send_time 过滤
    if ($start_time !== '') {
        $whereSql .= " AND g.send_time >= ?";
        $params[] = $start_time;
    }

    if ($end_time !== '') {
        $whereSql .= " AND g.send_time $endComparison ?";
        $params[] = $end_time;
    }

    if ($status !== '') {
        $whereSql .= " AND g.status = ?";
        $params[] = $status;
    }

    if ($exclude_energy === 'on') {
        $whereSql .= " AND g.pays_type != '能量'";
    }

    if ($venueIds) {
        $whereSql .= " AND g.reservation_id IN ($venuePlaceholders)";
        $params = array_merge($params, $venueIds);
    }

    $sql = "SELECT
                g.id,
                g.id AS order_id,
                g.reservation_id,
                COALESCE(order_venue.venue_name, '') AS venue_name,
                g.gift_id,
                g.uid,
                COALESCE(u.nickname, '') AS nickname,
                g.status,
                g.payment_amount,
                ROUND((g.payment_amount / 10) * 0.6, 2) AS venue_income,
                g.send_time,
                g.pays_type,
                g.note,
                'rc' AS revenue_channel,
                'gift' AS order_type
            FROM gift_orders g
            LEFT JOIN users u ON g.uid = u.uid
            LEFT JOIN venues order_venue ON order_venue.id = g.reservation_id
            $whereSql
            ORDER BY g.send_time DESC
            LIMIT ?, ?";

    $paramsForData = $params;
    $paramsForData[] = (int)$offset;
    $paramsForData[] = (int)$limit;

    $data = $revenueChannel === 'promotion' ? [] : $database->query($sql, $paramsForData);

    // 礼物收益口径：sum(payment_amount) / 10 * 60%
    $sumSql = "SELECT COUNT(*) AS total_records,
                      ROUND((COALESCE(SUM(g.payment_amount), 0) / 10) * 0.6, 2) AS total_income,
                      COALESCE(SUM(g.payment_amount), 0) AS total_payment_amount
               FROM gift_orders g
               $whereSql";
    $sumResult = $database->query($sumSql, $params);
    if ($data === false || $sumResult === false) {
        replyIncomeError($database, 500, '礼物收益查询失败');
    }

    $giftTotal = $sumResult[0];
    $channels = incomeChannelSummary([[
        'revenue_channel' => 'rc',
        'total_records' => $giftTotal['total_records'],
        'total_amount' => $giftTotal['total_income'],
        'deduction_amount' => 0,
    ]]);
    $selectedTotals = $channels[$revenueChannel === 'promotion' ? 'promotion' : 'rc'];
    $totalPaymentAmount = $revenueChannel === 'promotion'
        ? 0.0
        : round((float)$giftTotal['total_payment_amount'], 2);

    echo json_encode([
        'code' => 0,
        'msg'  => '',
        'order_type' => 'gift',
        'role_id' => $role_id,
        'count' => $selectedTotals['total_records'],
        'data'  => $data,
        'total_income' => $selectedTotals['total_amount'],
        'total_payment_amount' => $totalPaymentAmount,
        'channel_summary' => $channels,
        'traffic_scope' => $revenueScope['kind'],
        'income_visible_from' => $isIncomeLimitedUser ? $incomeVisibleFrom : ''
    ], JSON_UNESCAPED_UNICODE);

    $database->close();
    exit;
}

// =========================
// 设备订单：orders
// =========================
$whereSql = " WHERE 1=1";
$params = [];

// 模糊查询订单号
if ($order_number !== '') {
    $whereSql .= " AND o.order_id LIKE ?";
    $params[] = "%$order_number%";
}

// 指定 UID
if ($uid !== '') {
    $whereSql .= " AND o.uid = ?";
    $params[] = $uid;
}

// 设备号模糊查询
if ($serial_number !== '') {
    $whereSql .= " AND o.serial_number LIKE ?";
    $params[] = "%$serial_number%";
}

// 设备订单按 end_time 过滤
if ($start_time !== '') {
    $whereSql .= " AND o.end_time >= ?";
    $params[] = $start_time;
}

if ($end_time !== '') {
    $whereSql .= " AND o.end_time $endComparison ?";
    $params[] = $end_time;
}

// 状态筛选
if ($status !== '') {
    $whereSql .= " AND o.status = ?";
    $params[] = $status;
}

// 排除能量支付类型
if ($exclude_energy === 'on') {
    $whereSql .= " AND o.pays_type != '能量'";
}

// 分成设备订单/礼物订单后，设备订单不再展示 orders 里历史 note=gift 的记录，避免和 gift_orders 重复
$whereSql .= " AND (o.note <> 'gift' OR o.note IS NULL)";

if ($venueIds) {
    $whereSql .= " AND o.reservation_id IN ($venuePlaceholders)";
    $params = array_merge($params, $venueIds);
} elseif ($dashboardScope) {
    $whereSql .= ' AND o.reservation_id > 0';
}

$channelSql = incomeDeviceChannelSql();
$deductionSql = incomeDeviceDeductionSql();
$joins = incomeDeviceOrderJoins();
$listWhereSql = $whereSql;
$paramsForData = $params;
if ($revenueChannel !== 'all') {
    $listWhereSql .= " AND ($channelSql) = ?";
    $paramsForData[] = $revenueChannel;
}
$paramsForData[] = $offset;
$paramsForData[] = $limit;

$sql = "SELECT
            o.*,
            COALESCE(u.nickname, '') AS nickname,
            COALESCE(order_venue.venue_name, '') AS venue_name,
            o.payment_amount AS venue_income,
            $deductionSql AS promotion_amount,
            ROUND(COALESCE(o.payment_amount, 0) - ($deductionSql), 2) AS actual_arrival_amount,
            $channelSql AS revenue_channel,
            'device' AS order_type
        FROM orders o
        $joins
        LEFT JOIN venues order_venue ON order_venue.id = o.reservation_id
        $listWhereSql
        ORDER BY o.start_time DESC, o.order_id DESC
        LIMIT ?, ?";
$data = $database->query($sql, $paramsForData);
$channelRows = incomeDeviceChannelRows($database, $whereSql, $params);
if ($data === false || $channelRows === false) {
    replyIncomeError($database, 500, '设备收益查询失败');
}

$channels = incomeChannelSummary($channelRows);
if ($dashboardScope && $role_id === 4) {
    $estimates = incomeDashboardDeviceEstimates($channels, $role_id);
    $channels['rc']['actual_total_amount'] = $estimates['rc_income'];
    $channels['promotion']['actual_total_amount'] = $estimates['traffic_income'];
}
$selectedChannels = $revenueChannel === 'all' ? $channels : [$channels[$revenueChannel]];
echo json_encode([
    'code' => 0,
    'msg'  => '',
    'order_type' => 'device',
    'role_id' => $role_id,
    'count' => array_sum(array_column($selectedChannels, 'total_records')),
    'data'  => $data,
    'total_income' => round(array_sum(array_column($selectedChannels, 'total_amount')), 2),
    'total_promotion_amount' => round(array_sum(array_column($selectedChannels, 'deduction_amount')), 2),
    'total_actual_income' => round(array_sum(array_column($selectedChannels, 'actual_total_amount')), 2),
    'channel_summary' => $channels,
    'traffic_scope' => $revenueScope['kind'],
    'income_visible_from' => $isIncomeLimitedUser ? $incomeVisibleFrom : ''
], JSON_UNESCAPED_UNICODE);

$database->close();
