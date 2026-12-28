<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'self'; base-uri 'none'");
header('X-Content-Type-Options: nosniff');
ini_set('display_errors', '0');
$db = review_db();
$current = review_current_user($db);
if ($current) {
    $db->close();
    header('Location: /review/');
    exit;
}

// This cookie holds a pre-login session ID only. Business endpoints never read it.
$sessionDir = '/www/secure/rc-parts/review-step-v1';
session_name('__Host-rcReviewStep');
session_cache_limiter('');
session_save_path($sessionDir);
session_set_cookie_params(['lifetime'=>0,'path'=>'/','domain'=>'','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
function step_unavailable(): void {
    http_response_code(503);
    exit('登录服务暂不可用，请稍后重试。');
}
function step_reset(): void {
    $_SESSION = ['form'=>bin2hex(random_bytes(32))];
}
function step_fingerprint(array $u): string {
    return hash('sha256', serialize([(int)$u['id'], $u['username'], $u['password_hash'],
        $u['rc_admin_username'], $u['kwx_admin_username']]));
}
function step_active(array $u): bool {
    return (int)$u['status']===1 && (empty($u['locked_until']) || strtotime($u['locked_until'])<=time());
}
function step_redirect(): void {
    if (!session_write_close()) step_unavailable();
    header('Location: /review/login.php', true, 303);
    exit;
}
$post = $_SERVER['REQUEST_METHOD']==='POST';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
if (!review_is_https() || ($post && (!in_array($origin, ['', 'null', 'https://open.rcwulian.cn'], true)
    || in_array($site, ['cross-site','same-site'], true)))) {
    http_response_code(403);
    exit('请在统一审核工作台内提交登录。');
}
if (!session_start(['use_strict_mode'=>1,'use_only_cookies'=>1,'use_trans_sid'=>0,
    'gc_maxlifetime'=>1800,'gc_probability'=>1,'gc_divisor'=>100])) step_unavailable();
if (!isset($_SESSION['form'])) step_reset();
$error = '';
$username = '';
$pending = $_SESSION['pending'] ?? null;
$action = is_string($_POST['step'] ?? null) ? $_POST['step'] : '';
$csrf = is_string($_POST['form'] ?? null) ? $_POST['form'] : '';
if ($pending && time() >= $pending['expires']) {
    step_reset();
    $error = '本次验证已超时，请重新登录。';
} elseif ($post && !hash_equals($_SESSION['form'], $csrf)) {
    http_response_code(403);
    $error = '登录页已更新，请在本页重新提交。若反复出现，请允许本站使用 Cookie。';
} elseif ($post && $action==='cancel') {
    step_reset();
    step_redirect();
} elseif ($post && !$pending && $action==='login') {
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if ($username==='' || $password==='') {
        $error='请填写审核账号和密码。';
    } else {
        $rows=$db->query('SELECT * FROM audit_review_users WHERE username = ? LIMIT 1', [$username]);
        $user=$rows[0] ?? null;
        $dummy='$2y$10$usesomesaltystringforequaldelay123456789012345678901234';
        $ok=password_verify($password, $user['password_hash'] ?? $dummy);
        if ($user && step_active($user) && $ok) {
            if (!session_regenerate_id(true)) step_unavailable();
            step_reset();
            $_SESSION['pending']=['id'=>(int)$user['id'], 'proof'=>step_fingerprint($user),
                'expires'=>time()+120, 'tries'=>0];
            $db->close();
            step_redirect();
        }
        if ($user && step_active($user)) {
            $db->query('UPDATE audit_review_users SET locked_until = IF(failed_attempts >= 4, DATE_ADD(NOW(), INTERVAL 10 MINUTE), locked_until), failed_attempts = IF(failed_attempts >= 4, 0, failed_attempts + 1) WHERE id = ? AND status = 1 AND (locked_until IS NULL OR locked_until <= NOW())', [(int)$user['id']], true);
        }
        $error='账号或密码错误，请核对后重试。';
    }
} elseif ($post && $pending && $action==='confirm') {
    $otp=is_string($_POST['otp'] ?? null) ? trim($_POST['otp']) : '';
    $rows=$db->query('SELECT * FROM audit_review_users WHERE id = ? LIMIT 1', [$pending['id']]);
    $user=$rows[0] ?? null;
    if (!$user || !step_active($user) || !hash_equals($pending['proof'], step_fingerprint($user))) {
        step_reset();
        $error='账号状态已变化，请重新登录。';
    } elseif (!preg_match('/^[0-9]{6}$/D', $otp)) {
        $error='请输入 6 位动态码。';
    } else {
        try {
            $state='';
            $error=review_start_session($db, $user, $otp, $state);
            if ($error==='') {
                $_SESSION=[];
                session_destroy();
                setcookie(session_name(), '', ['expires'=>time()-3600,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
                $db->query('UPDATE audit_review_users SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?', [(int)$user['id']], true);
                $db->close();
                header('Location: /review/', true, 303);
                exit;
            }
            if ($state==='limited' || ($state==='invalid' && ++$_SESSION['pending']['tries']>=5)) {
                step_reset();
                $error='验证错误次数过多，请稍后重新登录。';
            } elseif ($state==='verified' || $state==='unprovisioned') {
                step_reset();
                $error='登录未完成，请联系管理员核对账号状态。';
            }
        } catch (Throwable $e) {
            error_log(sprintf('[review-login] failed reviewer=%d line=%d', (int)$user['id'], $e->getLine()));
            if (session_status()!==PHP_SESSION_ACTIVE) {
                header('Location: /review/', true, 303);
                exit;
            }
            step_reset();
            $error='登录未完成，请联系管理员核对账号映射及服务状态。';
        }
    }
} elseif ($post) {
    $error='请按页面提示重新提交。';
}
$confirm=isset($_SESSION['pending']);
$form=$_SESSION['form'];
if (!session_write_close()) step_unavailable();
$db->close();
?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <title>审核工作台登录</title>
  <style>
    *{box-sizing:border-box}html,body{height:100%}body{margin:0;font-family:Inter,"PingFang SC","Microsoft YaHei",sans-serif;background:#eef3fb;color:#172033;display:grid;place-items:center;padding:20px;overflow:hidden}
    body:before,body:after{content:"";position:fixed;border-radius:999px;filter:blur(3px);pointer-events:none}body:before{width:480px;height:480px;left:-180px;top:-220px;background:radial-gradient(circle,#b8d5ff 0,rgba(184,213,255,0) 70%)}body:after{width:520px;height:520px;right:-240px;bottom:-280px;background:radial-gradient(circle,#cde9ff 0,rgba(205,233,255,0) 70%)}
    .login-card{position:relative;z-index:1;width:min(430px,100%);background:rgba(255,255,255,.94);border:1px solid rgba(213,224,241,.9);border-radius:22px;padding:34px 34px 30px;box-shadow:0 24px 70px rgba(33,72,128,.16);backdrop-filter:blur(14px)}
    .brand{display:flex;align-items:center;gap:12px;margin-bottom:28px}.brand-icon{width:46px;height:46px;border-radius:14px;display:grid;place-items:center;color:#fff;font-size:23px;font-weight:800;background:linear-gradient(135deg,#2f7df6,#22a6f2);box-shadow:0 10px 22px rgba(47,125,246,.28)}h1{margin:0;font-size:22px}.sub{margin:4px 0 0;color:#7b879b;font-size:13px}
    label{display:block;margin:0 0 7px;font-size:13px;font-weight:650;color:#445066}.field{margin-bottom:17px}.input{width:100%;height:47px;border:1px solid #d9e1ef;border-radius:11px;background:#f9fbff;padding:0 14px;font-size:15px;outline:none;transition:.18s}.input:focus{border-color:#4d8df6;box-shadow:0 0 0 4px rgba(47,125,246,.11);background:#fff}
    .error{margin:0 0 16px;padding:10px 12px;border:1px solid #ffd4d4;border-radius:10px;background:#fff2f2;color:#c63c3c;font-size:13px}.submit{width:100%;height:48px;border:0;border-radius:11px;color:#fff;background:linear-gradient(135deg,#2f7df6,#208ee8);font-size:15px;font-weight:700;cursor:pointer;box-shadow:0 10px 22px rgba(47,125,246,.24)}.submit:hover{filter:brightness(1.03)}.hint{text-align:center;color:#9aa4b3;font-size:12px;margin:18px 0 0}
    @media(max-width:520px){body{align-items:start;padding-top:12vh}.login-card{padding:28px 22px;border-radius:18px}}
    html,body{height:auto;min-height:100%;overflow:auto}
    body{min-height:100vh;min-height:100dvh;padding:20px}
    .hint{line-height:1.65}
    @media(max-height:660px){body{align-items:start;padding:12px}.login-card{padding:20px 22px}.brand{margin-bottom:16px}.field{margin-bottom:13px}}
  </style>
</head>
<body>
  <main class="login-card">
    <div class="brand"><div class="brand-icon">审</div><div><h1><?= $confirm ? '身份验证' : '统一审核工作台' ?></h1><?php if ($confirm): ?><p class="sub">请在两分钟内完成验证</p><?php endif; ?></div></div>
    <?php if ($error !== ''): ?><div class="error" role="alert"><?= review_escape($error) ?></div><?php endif; ?>
    <form method="post" action="/review/login.php" autocomplete="on">
      <input type="hidden" name="form" value="<?= review_escape($form) ?>">
      <?php if (!$confirm): ?>
      <input type="hidden" name="step" value="login">
      <div class="field"><label for="username">审核账号</label><input class="input" id="username" name="username" value="<?= review_escape($username) ?>" autocomplete="username" maxlength="64" required autofocus></div>
      <div class="field"><label for="password">密码</label><input class="input" id="password" name="password" type="password" autocomplete="current-password" required></div>
      <button class="submit" type="submit">登录</button>
      <?php else: ?>
      <input type="hidden" name="step" value="confirm">
      <div class="field"><label for="otp">验证器中的 6 位动态码</label><input class="input" style="font-size:24px;letter-spacing:.35em;text-align:center;font-variant-numeric:tabular-nums" id="otp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus></div>
      <button class="submit" type="submit">验证并进入工作台</button>
      <?php endif; ?>
    </form>
    <?php if ($confirm): ?>
    <form method="post" action="/review/login.php" class="hint">
      <input type="hidden" name="form" value="<?= review_escape($form) ?>">
      <input type="hidden" name="step" value="cancel">
      <button type="submit" style="cursor:pointer;background:none;border:0;color:#3063a0;font-size:14px;padding:6px 12px">返回登录</button>
    </form>
    <?php endif; ?>
  </main>
</body>
</html>
