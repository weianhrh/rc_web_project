<?php

function reviewOperatorFail($httpStatus, $code, $message, $endpoint)
{
    $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: 'unknown';
    error_log('[review_auth] denied status=' . $httpStatus . ' endpoint=' . basename($endpoint) . ' ip=' . $ip);
    http_response_code($httpStatus);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode(['code'=>$code, 'success'=>false, 'ok'=>false, 'msg'=>$message, 'message'=>$message, 'data'=>[]], JSON_UNESCAPED_UNICODE);
    exit;
}

function reviewRequireOperator($method, $endpoint)
{
    if (defined('RC_AUDIT_USER')) {
        // Valid only inside the authenticated, allowlisted workbench dispatcher.
        $user = RC_AUDIT_USER;
        $allowed = ['fetch_vuln.php'=>'GET','get_device_violation_review_list.php'=>'GET',
            'handle_device_ban.php'=>'POST','clear_device_violation.php'=>'POST',
            'append_device_ban.php'=>'POST','clear_device_violation_review_ignore.php'=>'POST'];
        if (($user['role_id'] ?? 0)!==6 || !in_array($user['id'] ?? 0,[1800000007,1800000008],true)
            || ($allowed[basename($endpoint)] ?? '')!==$method || ($_SERVER['SCRIPT_NAME'] ?? '')!=='/api/pop/'.basename($endpoint)) {
            reviewOperatorFail(403,1002,'独立审核身份或操作不匹配',$endpoint);
        }
    } else {
        $token = $_COOKIE['session_token'] ?? null;
        if (!is_string($token) || $token === '' || strlen($token) > 2048) {
            reviewOperatorFail(401, 1001, '请先登录有审核权限的平台管理账号', $endpoint);
        }
        require_once __DIR__ . '/../Database.php';
        $db = null;
        try {
            $db = new Database();
            $rows = $db->query('SELECT id, uid, username, role_id, account_type, mcn_id, CASE WHEN session_expires IS NULL OR session_expires > NOW() THEN 1 ELSE 0 END AS session_is_valid FROM admin_users WHERE session_token = ? LIMIT 2', [$token]);
            if ($rows === false) {
                throw new RuntimeException('Review authentication query failed');
            }
            $db->close();
            $db = null;
        } catch (Throwable $e) {
            if ($db !== null) { $db->close(); }
            reviewOperatorFail(503, 503, '审核权限校验暂不可用，请稍后重试', $endpoint);
        }
        if (count($rows) !== 1) {
            reviewOperatorFail(401, 1001, '登录已失效，请重新登录', $endpoint);
        }
        $user = $rows[0];
        // Use database time, and preserve the existing NULL-expiry admin sessions.
        if ((int)($user['session_is_valid'] ?? 0) !== 1) {
            reviewOperatorFail(401, 1001, '登录已过期，请重新登录', $endpoint);
        }
        if (!in_array((int)($user['role_id'] ?? 0), [1, 2], true)
            || ($user['account_type'] ?? 'single') === 'mcn') {
            reviewOperatorFail(403, 1002, '仅平台管理员可执行违规审核', $endpoint);
        }
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $fetchSite = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if (($origin !== '' && $origin !== 'https://open.rcwulian.cn') || $fetchSite === 'cross-site') {
        reviewOperatorFail(403, 1002, '不允许的审核请求来源', $endpoint);
    }
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer !== '') {
        $parts = parse_url($referer);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'open.rcwulian.cn'
            || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
            reviewOperatorFail(403, 1002, '不允许的审核页面来源', $endpoint);
        }
    }
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== $method) {
        header('Allow: ' . $method);
        reviewOperatorFail(405, 405, '不支持的审核请求方法', $endpoint);
    }
    header('Cache-Control: private, no-store');
    return $user;
}
