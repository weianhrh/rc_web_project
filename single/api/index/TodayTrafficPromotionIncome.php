<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../venue/IncomeRevenueChannels.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function replyTrafficIncome($code, $message, $data = []) {
    echo json_encode(['code' => $code, 'msg' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE);
}

$token = $_COOKIE['session_token'] ?? '';
if (!is_string($token) || $token === '') {
    replyTrafficIncome(1001, '用户未登录或会话已过期');
    return;
}

$database = new Database();
try {
    $user = $database->getUserBySessionToken($token);
    if (!$user) {
        replyTrafficIncome(1001, '用户未登录或会话已过期');
        return;
    }

    $scope = incomeRevenueScope($database, $user);
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Shanghai'));
    $amount = incomeDashboardTrafficEstimate(
        $database,
        $today->format('Y-m-d H:i:s'),
        $today->modify('+1 day')->format('Y-m-d H:i:s'),
        $scope,
        $user['role_id']
    );
    replyTrafficIncome(0, 'ok', [
        'trafficPromotionIncome' => number_format($amount, 2, '.', ''),
        'traffic_scope' => $scope['kind'],
        'role_id' => (int)$user['role_id'],
    ]);
} catch (Throwable $e) {
    if ($e instanceof RuntimeException && (int)$e->getCode() === 403) {
        replyTrafficIncome(403, $e->getMessage());
    } else {
        error_log('TodayTrafficPromotionIncome error: ' . $e->getMessage());
        replyTrafficIncome(500, '推广流量收益查询失败');
    }
} finally {
    $database->close();
}
