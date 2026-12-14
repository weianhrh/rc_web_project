<?php
// APP用户密码重置；不修改后台管理员密码。
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function resetPasswordOut($code, $msg, $data = null) {
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}
try {
    require_once __DIR__ . '/../Database.php';
    require_once __DIR__ . '/../AuthSecurity.php';
    $database = new Database();
    $token = $_COOKIE['session_token'] ?? '';
    $operator = $token ? $database->getUserBySessionToken($token) : null;
    if (!$operator) resetPasswordOut(1001, '未登录或会话已过期');
    if (!in_array((int)($operator['role_id'] ?? 0), [1, 2], true)) {
        resetPasswordOut(1002, '无权限恢复用户密码');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') resetPasswordOut(0, 'ok', ['can_reset' => true]);
    if ($method !== 'POST') resetPasswordOut(1003, '仅支持POST操作');
    // 仅接受同源页面的JSON请求，不接受跨站表单提交。
    if (!authSecuritySameOrigin() || strtolower($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site' ||
        strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        resetPasswordOut(1003, '请求格式错误');
    }
    $input = json_decode(file_get_contents('php://input'), true);
    $uid = filter_var($input['uid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$uid || ($input['confirmed'] ?? false) !== true) resetPasswordOut(1003, '缺少有效UID或确认信息');
    $rows = $database->query('SELECT uid, unionid, deleted FROM users WHERE uid = ? LIMIT 1', [$uid]);
    if ($rows === false) resetPasswordOut(1005, '查询失败，请稍后重试');
    if (!$rows) resetPasswordOut(1004, '用户不存在');
    if ($rows[0]['unionid'] !== null || (int)$rows[0]['deleted'] !== 0) resetPasswordOut(1006, '仅正常状态且unionid为NULL的用户可重置密码');
    // 与现有APP手机号密码登录的MD5格式保持一致。
    $temporary = 'R' . bin2hex(random_bytes(8)) . '9a';
    $result = $database->query('UPDATE users SET password = ?, token = ? WHERE uid = ? AND unionid IS NULL AND deleted = 0', [md5($temporary), authSecurityToken(), $uid], true);
    if ($result === false) resetPasswordOut(1005, '恢复失败，请稍后重试');
    if ($result !== 1) resetPasswordOut(1006, '用户状态已变化，未重置密码');
    authSecurityLog('admin_reset_app_password', (string)$operator['id'], ['target_uid'=>(int)$uid]);
    resetPasswordOut(0, '用户 UID ' . $uid . ' 的临时密码：' . $temporary . '。仅本次显示，请安全告知用户；旧会话已失效。', ['temporary_password'=>$temporary]);
} catch (Throwable $e) {
    error_log('resetUserPassword: ' . $e->getMessage());
    resetPasswordOut(1005, '恢复失败，请稍后重试');
}
