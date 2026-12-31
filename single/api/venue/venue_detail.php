<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/PerformanceIncome.php';
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');

$venue_id = filter_var($_GET['venue_id'] ?? 0, FILTER_VALIDATE_INT);
$period = $_GET['period'] ?? 'day';
if (!$venue_id || $venue_id <= 0) {
    http_response_code(400);
    exit('请选择场地');
}
if (!in_array($period, ['day', 'week', 'month'], true)) $period = 'day';

$database = new Database();
$token = $_COOKIE['session_token'] ?? '';
$user = is_string($token) && $token !== '' ? $database->getUserBySessionToken($token) : null;
if (!$user || empty($user['role_id'])) {
    http_response_code(401);
    exit('请先登录后台');
}
if ((!in_array((int)$user['role_id'], [1, 2], true) || !empty($user['is_mcn']))
    && (int)($user['venue_id'] ?? 0) !== $venue_id) {
    http_response_code(403);
    exit('请切换到有权限的场地');
}
$venueInfo = $database->query("SELECT venue_name FROM venues WHERE id = ?", [$venue_id]);
if (!$venueInfo) {
    http_response_code($venueInfo === false ? 500 : 404);
    exit($venueInfo === false ? '场地读取失败，请稍后重试' : '场地不存在');
}
$venue_name = $venueInfo[0]['venue_name'];
$data = rcPerformanceRows($database, $period, $venue_id);
$database->close();
if ($data === false) {
    http_response_code(500);
    exit('业绩读取失败，请稍后重试');
}
function rcPerformanceMoney($amount) {
    return number_format((float)$amount, 2, '.', '');
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
  <title>场地收益详情</title>
  <style>
    :root{
      --primary:#5b8cff;
      --primary-dark:#2a66e0;
      --bg1:#f8f9ff;
      --bg2:#f0f3ff;
      --text:#111827;
      --muted:#6b7280;
      --card:#ffffff;
      --shadow: 0 8px 24px rgba(17,24,39,.08);
      --radius: 14px;
    }

    *{ box-sizing:border-box; }
    body{
      margin:0;
      font-family: -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,"PingFang SC","Microsoft YaHei",sans-serif;
      background: linear-gradient(180deg,var(--bg1),var(--bg2));
      color: var(--text);
      padding: 18px 14px 28px;
    }

    .wrap{
      width: min(1280px, calc(100vw - 32px));
      margin: 0 auto;
    }

    h2{
      margin: 10px 0 14px;
      font-size: 20px;
      font-weight: 800;
      text-align:center;
      letter-spacing: .5px;
    }

    /* 胶囊按钮组 */
    .toolbar{
      display:flex;
      gap:10px;
      justify-content:center;
      width: 100%;
      padding: 10px;
      background: rgba(255,255,255,.7);
      border: 1px solid rgba(0,0,0,.06);
      border-radius: 999px;
      box-shadow: 0 6px 18px rgba(17,24,39,.06);
      position: sticky;
      top: 10px;
      backdrop-filter: blur(10px);
      -webkit-backdrop-filter: blur(10px);
      z-index: 10;
      margin-bottom: 14px;
    }

    .toolbar button{
      flex:1;
      min-width: 0;
      border:none;
      border-radius: 999px;
      padding: 10px 0;
      font-size: 14px;
      font-weight: 700;
      background: rgba(91,140,255,.12);
      color: var(--primary-dark);
      cursor:pointer;
      transition: .2s;
    }
    .toolbar button.active{
      background: var(--primary);
      color:#fff;
      box-shadow: 0 10px 20px rgba(91,140,255,.25);
    }
    .toolbar button:active{
      transform: scale(.98);
    }

    .card-container{
      display:grid;
      grid-template-columns: 1fr;
      gap: 14px;
    }

    .card{
      background: var(--card);
      border-radius: var(--radius);
      padding: 14px 16px;
      box-shadow: var(--shadow);
      border: 1px solid rgba(0,0,0,.05);
    }

    .card-label{
      font-size: 13px;
      color: var(--muted);
      margin-bottom: 8px;
      text-align:center;
    }

    .card-value{
      font-size: 22px;
      font-weight: 900;
      text-align:center;
      color: #0f172a;
    }

    /* 平板两列，桌面三列，大屏四列，尽量铺开页面 */
    @media (min-width: 640px){
      .card-container{
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
    }

    @media (min-width: 1100px){
      .wrap{
        width: min(1320px, calc(100vw - 40px));
      }
      .card-container{
        grid-template-columns: repeat(3, minmax(0, 1fr));
      }
    }

    @media (min-width: 1500px){
      .wrap{
        width: min(1480px, calc(100vw - 48px));
      }
      .card-container{
        grid-template-columns: repeat(4, minmax(0, 1fr));
      }
    }
    .income-lines{
      margin:10px 0 0;
      padding-top:9px;
      border-top:1px solid #ebeff6;
      color:#56657b;
      font-size:13px;
      font-variant-numeric:tabular-nums;
    }
    .income-lines div{display:flex; justify-content:space-between; gap:8px; line-height:1.8}
    .income-lines dd{margin:0; color:#253d65; font-weight:600}
    .income-note{margin:12px 0 16px; color:#586981; font-size:13px; line-height:1.6; text-align:center}
  </style>
</head>

<body>
  <div class="wrap">
    <h2><?= htmlspecialchars($venue_name, ENT_QUOTES, 'UTF-8') ?> 收益趋势</h2>

    <div class="toolbar">
      <button onclick="changePeriod('day')" class="<?= $period == 'day' ? 'active' : '' ?>">按天</button>
      <button onclick="changePeriod('week')" class="<?= $period == 'week' ? 'active' : '' ?>">按周</button>
      <button onclick="changePeriod('month')" class="<?= $period == 'month' ? 'active' : '' ?>">按月</button>
    </div>

    <p class="income-note">业绩合计为驾驶实付加金币礼物分成，未扣推广费。</p>
    <?php if (!$data): ?><p class="income-note">暂无有效业绩记录</p><?php endif; ?>
    <div class="card-container">
      <?php foreach ($data as $row):
          if ($period === 'week') {
              $label = date('Y年m月d日', strtotime($row['start_date'])) . ' ~ ' . date('Y年m月d日', strtotime($row['end_date']));
          } elseif ($period === 'month') {
              $label = date('Y年m月', strtotime($row['label'] . '-01'));
          } else {
              $label = date('Y年m月d日', strtotime($row['label']));
          }
      ?>
        <div class="card">
          <div class="card-label"><?= $label ?></div>
          <div class="card-value"><?= rcPerformanceMoney($row['total']) ?> 元</div>
          <dl class="income-lines">
            <div><dt>驾驶实付</dt><dd><?= rcPerformanceMoney($row['drive_income']) ?> 元</dd></div>
            <div><dt>金币礼物分成</dt><dd><?= rcPerformanceMoney($row['gold_gift_income']) ?> 元</dd></div>
          </dl>
        </div>
      <?php endforeach; ?>
    </div>

    <script>
        function changePeriod(period) {
            window.location.href = `venue_detail.php?venue_id=<?= $venue_id ?>&period=${period}`;
        }
    </script>
    </div>
</body>
</html>
