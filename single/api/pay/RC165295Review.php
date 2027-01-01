<?php
ini_set('display_errors','0');
if (PHP_SAPI==='cli') { exit(1); }
require_once __DIR__.'/RC165295Credit.php';
// 固定清单。金额以分存储。禁止扩大到整日、整场地或该用户的其他订单。
function rc165295Expected(): array {
    return [
    [67840,80, 'A80_20261229222606_3257', 500,14600,14550,48470,1,'2026-12-30 17:32:11','2026-12-29 22:28:20'],
    [67841,81, 'A81_20261229043610_7143',1200,22900,22290,48449,1,'2026-12-30 01:58:44','2026-12-29 04:40:10'],
    [68031,81, 'A81_20261230043823_1419', 600,22900,22350,48691,1,'2026-12-31 10:34:06','2026-12-30 04:39:46'],
    [67879,121,'A121_20261229221636_8333',7000,34300,33390,48474,1,'2026-12-30 00:25:13','2026-12-29 22:47:24'],
    [68069,121,'A121_20261230044153_8471',2600,37400,36420,48692,1,'2026-12-31 00:03:28','2026-12-30 04:52:18'],
    [67885,128,'A128_20261229043414_6659', 400,42800,42500,48448,1,'2026-12-30 00:03:22','2026-12-29 04:35:44'],
    [68075,128,'A128_20261230043211_6763',1000,47400,46270,48690,1,'2026-12-31 00:09:27','2026-12-30 04:37:51'],
    [67915,158,'A158_20261229222008_1673', 700,32900,32560,48468,0,'2026-12-30 00:02:01','2026-12-29 22:22:31'],
    [67942,185,'A185_20261229222255_1903', 600,27000,26840,48469,1,'2026-12-31 11:08:49','2026-12-29 22:25:31'],
    [67945,188,'A188_20261229222838_6466', 400,43100,41150,48471,1,'2026-12-30 01:23:36','2026-12-29 22:30:05']
    ];
}
function rc165295Row(array $x, int $left): array {
    [$bill,$venue,$order,$gross,$old,$orig,$log,$checked,$mtime,$end]=$x;
    $promo=intdiv($gross,10);$net=$gross-$promo;
    return ['date'=>substr($end,0,10),'venue'=>$venue,'bill'=>$bill,'order'=>$order,'gross'=>rc165295Money($gross),
       'net'=>rc165295Money($net),'promo'=>rc165295Money($promo),'new_net'=>rc165295Money($orig-$net),
       'debit'=>rc165295Money($checked?$net-$left:0),'due'=>rc165295Money($left),'mode'=>$checked?'已入账':'未入账'];
}
function rc165295Totals(array $rows): array {
    $sum=['gross'=>0,'promo'=>0,'net'=>0,'debit'=>0,'due'=>0];$pending=0;
    foreach ($rows as $r) {
        foreach ($sum as $k=>$_) $sum[$k]+=rc165295Cents($r[$k]);
        if ($r['mode']==='未入账') $pending+=rc165295Cents($r['net']);
    }
    rc165295Check(count($rows)===10 && $sum['gross']===15000 && $sum['promo']===1500 && $sum['net']===13500 &&
       $sum['debit']+$sum['due']===12870 && $pending===630,'清单合计与原始凭证不符');
    $sum['uncredited']=$pending;
    return ['rows'=>$rows]+array_map('rc165295Money',$sum);
}
function rc165295Report($c,bool $write): ?array {
    $saved=rc165295Q($c,'SELECT * FROM rc_bill_fix_165295 ORDER BY venue_id,bill_id'.($write?' FOR UPDATE':''));
    if (!$saved) return null;
    rc165295Check(!$write,'已登记或存在历史记录，不会再次冲正');
    rc165295Check(count($saved)===10,'已存在部分记录，须人工核对');
    $rows=[];
    foreach (rc165295Expected() as $i=>$x) {
        $r=$saved[$i];$due=rc165295Cents($r['remaining']);
        rc165295Check((int)$r['bill_id']===$x[0] && (int)$r['venue_id']===$x[1] && $r['order_id']===$x[2] &&
            rc165295Cents($r['gross'])===$x[3] && rc165295Cents($r['net'])===intdiv(9*$x[3],10)
            && (int)$r['promo_log_id']===$x[6] && $due<=rc165295Cents($r['deferred']),'冲正记录与清单不符');
        $rows[]=rc165295Row($x,$due);
    }
    return rc165295Totals($rows)+['state'=>'applied','digest'=>'','message'=>'这批订单已处理。下表按冲正记录显示，待扣余额随 121、185 号场地成功提交普通提现申请而减少。'];
}
function rc165295Plan($c,bool $lock,int $actor): array {
    $l=$lock?' FOR UPDATE':'';
    $wallets=[];$todo=[];$rows=[];$key=[$actor];
    if (!$lock && ($report=rc165295Report($c,false))) return [$report,[]];
    foreach ([80,81,121,128,185,188] as $v) {
        $wallets[$v]=rc165295Wallet($c,$v,$lock);
        $key[]=$wallets[$v];
    }
    if ($lock) rc165295Report($c,true);
    foreach(rc165295Expected() as $x) {
        [$b,$v,$oid,$gross,$old,$orig,$lid,$checked,$mtime,$end]=$x;
        $date=substr($end,0,10);$promo=intdiv($gross,10);$net=$gross-$promo;
        $hint='日账 '.$b.' ／ 场地 '.$v.' ';
        $d=rc165295One(rc165295Q($c,'SELECT id,revenue_before_deduction,total_revenue,is_checked,is_settled,updated_at FROM DailyVenueRevenue WHERE venue_id=? AND `date`=?'.$l,[$v,$date]),$hint.'日账缺失或不唯一');
        rc165295Check((int)$d['id']===$b && rc165295Cents($d['revenue_before_deduction'])===$old &&
           rc165295Cents($d['total_revenue'])===$orig && (string)$d['is_checked']===(string)$checked &&
           (string)$d['is_settled']==='0' && $d['updated_at']===$mtime,$hint.'金额、时间或核对状态已变，请复核');
        $o=rc165295One(rc165295Q($c,'SELECT order_id,uid,reservation_id,payment_amount,status,pays_type,note,end_time FROM orders WHERE order_id=?'.$l,[$oid]),$hint.'订单缺失或重复');
        rc165295Check($o['order_id']===$oid && (int)$o['uid']===165295 && (int)$o['reservation_id']===$v && $o['status']==='已完成' &&
             $o['pays_type']==='余额' && trim((string)$o['note'])==='' && $o['end_time']===$end && rc165295Cents($o['payment_amount'])===$gross,$hint.'原始驾驶单已变化');
        foreach (["SELECT order_id FROM refund_records WHERE order_id=?","SELECT order_id FROM order_lock_records WHERE order_id=? AND status=1"] as $s) {
            rc165295Check(!rc165295Q($c,$s.$l,[$oid]),$hint.'已有退款记录或订单锁定');
        }
        $p=rc165295One(rc165295Q($c,"SELECT id,order_id,promotion_venue_id,consumer_venue_id,invitee_uid,reward_date,order_amount,
             reward_rate,reward_amount,reward_status,settlement_batch_id,operator_uid,remark,cancelled_at,settled_at,updated_at
             FROM venue_promotion_reward_logs WHERE order_id=?".$l,[$oid]),$hint.'推广明细缺失或不唯一');
        rc165295Check((int)$p['id']===$lid && $p['order_id']===$oid && (int)$p['promotion_venue_id']===90 &&
           (int)$p['consumer_venue_id']===$v && (int)$p['invitee_uid']===165295 && $p['reward_date']===$date &&
           rc165295Cents($p['order_amount'])===$gross && rc165295Cents($p['reward_rate'])===10 &&
           rc165295Cents($p['reward_amount'])===$promo && $p['reward_status']==='pending' && $p['settlement_batch_id']===null &&
           $p['cancelled_at']===null && $p['settled_at']===null,$hint.'推广归属、金额或状态已变');
        foreach (['log_id'=>$lid,'order_id'=>$oid] as $field=>$value)
           rc165295Check(!rc165295Q($c,"SELECT log_id FROM rc_promo_withdrawal_items WHERE $field=? AND active=1".$l,[$value]),$hint.'推广收益已被申请或结算');
        $funds=rc165295Q($c,"SELECT id,venue_id,revenue_date,source_id,source_type,change_type,change_amount FROM fund_changes
              WHERE (venue_id=? AND change_type='revenue' AND revenue_date=?) OR (source_id=? AND source_type IN ('DailyVenueRevenue','存在问题订单'))".$l,[$v,$date,$b]);
        rc165295Check(count($funds)===$checked,$hint.'原入账流水与核对状态不符或已经冲正');
        if ($checked) {
            $f=$funds[0];
            rc165295Check((int)$f['venue_id']===$v && $f['change_type']==='revenue' && $f['revenue_date']===$date &&
               $f['source_type']==='DailyVenueRevenue' && (int)$f['source_id']===$b && rc165295Cents($f['change_amount'])===$orig,
               $hint.'原始收益入账凭证不匹配');
        }
        $due=in_array($v,[121,185],true)?$net:0;
        $now=$checked?$net-$due:0;
        $row=rc165295Row($x,$due);
        $wallet=$wallets[$v]??null;
        if ($now>0) {
            $before=rc165295Cents($wallet['account_balance']);
            rc165295Check($before>=$now,$hint.'当前可用账面余额不足');
            $wallets[$v]['account_balance']=rc165295Money($before-$now);
        }
        $todo[]=[$x,$row,$p,$funds[0]['id']??null,$wallet,$now];
        $key[]=[$x,$row,$p,$funds,$d];
        $rows[]=$row;
    }
    $info=rc165295Totals($rows);
    rc165295Check($info['debit']==='36.90' && $info['due']==='91.80','冲正拆分不符');
    $info+=['state'=>'preview','message'=>'UID 165295 · 2026 年 12 月 29 日至 30 日。121 号待扣 86.40 元，185 号待扣 5.40 元。两家在普通提现成功提交时一次抵扣。可提现额度或申请金额未超过待扣款时不扣不提交，日账核对不抵扣。','digest'=>hash('sha256',serialize($key))];
    return [$info,$todo];
}
function rc165295Execute($c,array $todo,int $actor,int $admin):void {
    rc165295Check(count($todo)===10 && $actor>0 && $admin>0,'操作员或明细无效');
    foreach ($todo as [$x,$r,$p,$original,$wallet,$now]) {
        [$b,$v,$oid,$gross,$old,$orig,$lid,$checked,$mtime,$end]=$x;
        rc165295Q($c,"INSERT INTO rc_bill_fix_165295
          (order_id,bill_id,venue_id,bill_date,promo_log_id,original_fund_id,old_gross,old_net,old_bill_time,old_promo_remark,
          old_promo_operator,old_promo_time,gross,promo,net,immediate,deferred,remaining,admin_uid,admin_id)
          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
          [$oid,$b,$v,$r['date'],$lid,$original,rc165295Money($old),rc165295Money($orig),$mtime,$p['remark'],$p['operator_uid'],
           $p['updated_at'],$r['gross'],$r['promo'],$r['net'],$r['debit'],$r['due'],$r['due'],$actor,$admin],true);
        rc165295Q($c,"UPDATE DailyVenueRevenue SET revenue_before_deduction=?, total_revenue=?, updated_at=NOW()
              WHERE id=? AND venue_id=? AND `date`=? AND is_checked=? AND is_settled=0 AND revenue_before_deduction=?
                AND total_revenue=? AND updated_at=?",
             [rc165295Money($old-$gross),$r['new_net'],$b,$v,$r['date'],$checked,rc165295Money($old),rc165295Money($orig),$mtime],true);
        rc165295Q($c,"UPDATE venue_promotion_reward_logs SET reward_status='cancelled',cancelled_at=NOW(),updated_at=NOW(),
          operator_uid=?,remark=? WHERE id=? AND order_id=? AND reward_status='pending' AND settlement_batch_id IS NULL
          AND settled_at IS NULL AND cancelled_at IS NULL",[$actor,'RC165295 异常电池订单收益冲正 #'.$b,$lid,$oid],true);
        if ($now>0) rc165295Debit($c,$wallet,$v,$b,$oid,$now,$actor,0);
    }
    $endBalances=[];
    foreach ($todo as [$x,$r,$p,$original,$wallet,$now]) {
        if ($now>0) $endBalances[$x[1]]=rc165295Cents($wallet['account_balance'])-$now;
    }
    foreach ($endBalances as $vid=>$n)
        rc165295Check(rc165295Cents(rc165295Wallet($c,$vid,true)['account_balance'])===$n,'资金账户写后核对不符');
    $after=rc165295Report($c,false);
    rc165295Check($after && $after['debit']==='36.90' && $after['due']==='91.80','冲正明细写后复核失败');
    $ok=rc165295Q($c,"SELECT f.bill_id FROM rc_bill_fix_165295 f
         JOIN DailyVenueRevenue d ON d.id=f.bill_id AND d.venue_id=f.venue_id AND d.`date`=f.bill_date
         JOIN venue_promotion_reward_logs p ON p.id=f.promo_log_id
         WHERE d.revenue_before_deduction=f.old_gross-f.gross AND ROUND(d.total_revenue,2)=ROUND(f.old_net-f.net,2)
         AND p.reward_status='cancelled' AND p.cancelled_at IS NOT NULL AND p.operator_uid=?",[$actor]);
    rc165295Check(count($ok)===10,'写入后日账或推广结果不符');
    $movements=rc165295Q($c,"SELECT c.id,c.change_amount,f.immediate FROM fund_changes c JOIN rc_bill_fix_165295 f ON c.source_id=f.bill_id AND c.venue_id=f.venue_id
            WHERE c.source_type='存在问题订单' AND c.change_type='revenue' AND c.revenue_date IS NULL AND c.operator_id=?",[$actor]);
    rc165295Check(count($movements)===6,'首批冲正资金流水笔数有误');
    foreach ($movements as $m) rc165295Check((string)$m['change_amount']==='-'.(string)$m['immediate'],'冲正流水金额不一致');
}
function rcPage(array $data, string $nonce): void
{
    $e = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $n = $e($nonce);
    $state = $data['state'] ?? 'blocked';
    if (!in_array($state, ['preview', 'applied', 'blocked'], true)) $state = 'blocked';
    $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
    $done = $state === 'applied';
    $digest = (string)($data['digest'] ?? '');
    $canApply = $state === 'preview' && preg_match('/\A[0-9A-Fa-f]{64}\z/', $digest) && count($rows) > 0;
    $status = ['preview'=>'待核对', 'applied'=>'冲正已登记', 'blocked'=>'已阻止操作'][$state];
    $hasTotals = true;
    foreach (['gross','net','promo','uncredited','debit','due'] as $key) {
        if (!isset($data[$key]) || !is_numeric($data[$key])) $hasTotals = false;
    }
    $canApply = $canApply && $hasTotals;
    echo <<<'HTML'
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>异常电池消费冲正 · RC 财务</title>
HTML;
    echo '<style nonce="'.$n.'">';
    echo <<<'HTML'
*{box-sizing:border-box}
body{margin:0;background:#f4f6fa;color:#142941;font:14px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;font-variant-numeric:tabular-nums}
main{max-width:1172px;margin:0 auto;padding:34px 24px 56px}
header,.row{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.brand{font-weight:650;color:#245bc1;letter-spacing:.07em;font-size:13px}
h1,h2,p{margin:0} h1{font-size:clamp(21px,3vw,28px);line-height:1.45;margin:5px 0} h2{font-size:17px}
.muted,small{color:#546983}small{font-size:13px}strong{font-weight:650}
.tag{color:#2359b4;background:#e4edff;padding:5px 13px;border-radius:30px;font-size:13px;font-weight:600}
.applied .tag{color:#006946;background:#d8f5e9}.blocked .tag{color:#a1261e;background:#ffe2dd}
.card{background:#fff;border:1px solid #e0e5ed;border-radius:14px;margin-top:18px;overflow:hidden;box-shadow:0 4px 12px #213c5a04}
.pad{padding:20px 22px}.notice{padding:12px 16px;margin-top:16px;border-left:3px solid #3e74db;background:#ebf2ff;white-space:pre-wrap;overflow-wrap:anywhere;border-radius:4px}
.applied .notice{border-color:#008659;background:#e1f6ed}.blocked .notice{border-color:#c73623;background:#ffebe8;color:#8e281d}
.totals{display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px}
.metric{display:flex;flex-direction:column;padding:3px 14px;border-left:1px solid #e2e8f0}.metric:first-child{border:none;padding-left:0}
.metric span,.metric b{display:block}.metric b{margin-top:auto;font-size:clamp(22px,3vw,30px);line-height:1.4}.metric:first-child b{color:#245bc1}
.split{display:flex;flex-wrap:wrap;gap:6px 20px;margin-top:16px;background:#f4f7fc;padding:12px 14px;border-radius:8px}
.split strong{font-size:16px}.due{color:#985007}.note{margin-top:12px}
table{border-collapse:collapse;width:100%;text-align:right;font-size:13px}th,td{padding:12px 11px;border-top:1px solid #e9edf3;white-space:nowrap}
th{font-weight:600;color:#455974;background:#f7f9fc}td:first-child,th:first-child{padding-left:22px;text-align:left}td:last-child,th:last-child{padding-right:22px}
td:first-child small{display:block;font:12px/1.7 ui-monospace,monospace}tbody tr:hover{background:#f8faff}
.review{display:flex;align-items:flex-start;gap:8px;margin:16px 0;cursor:pointer}
input,button{font:inherit}input[type=checkbox]{width:17px;height:17px;margin:3px 0 0;accent-color:#245bc1;flex:none}
.otp{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
input[type=password],button{height:44px;border-radius:7px;padding:0 14px}
input[type=password]{border:1px solid #b5c2d5;letter-spacing:.16em;font-size:16px;width:155px}
button{font-weight:600;border:0;background:#1f57bc;color:#fff;cursor:pointer}
button:hover{background:#174593}button:disabled{background:#dae3f3;color:#526680;cursor:not-allowed}
:focus-visible{outline:3px solid #7aaeff;outline-offset:3px}
#result:not(:empty){margin-top:12px;font-weight:600;color:#953122;white-space:pre-wrap;overflow-wrap:anywhere}
@media(max-width:940px){
 main{padding:22px 14px 40px}.pad{padding:16px}
 table,tbody{display:block}thead{display:none}
 tbody{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:1px;background:#e5ebf3;border-top:1px solid #e5ebf3}
 tr{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));background:white;padding:12px 15px;gap:7px 16px}
 td,td:first-child,td:last-child{border:0;padding:0;text-align:right;display:flex;flex-wrap:wrap;justify-content:space-between;gap:3px}
 td:before{content:attr(data-title);color:#546983}td:first-child{grid-column:1/-1;border-bottom:1px solid #edf0f5;padding-bottom:8px;text-align:left}
 td:first-child:before{display:none}td:first-child small{overflow-wrap:anywhere;white-space:normal}
}
@media(max-width:740px){tbody{grid-template-columns:1fr}}
@media(max-width:540px){
 .totals{gap:6px;grid-template-columns:1fr 1fr}.metric:first-child{grid-column:1/-1;padding-bottom:10px;border-bottom:1px solid #e2e8f0}
 .metric:nth-child(2){padding-left:0;border:0}.metric{padding-right:0}.metric:first-child b{font-size:29px}
 .split{display:grid}.split span{display:flex;justify-content:space-between;align-items:center;gap:8px}
 .otp label{width:100%}.otp input[type=password],.otp button{flex:1 1 118px;min-width:0}
}
</style></head>
HTML;
    echo '<body class="'.$state.'"><main><header><div><div class="brand">RC · 财务核对</div><h1>异常电池消费冲正</h1>';
    echo '<p class="muted">用户 165295 · 2026 年 12 月 29 日至 30 日</p></div><span class="tag">'.$status.'</span></header>';
    if (trim((string)($data['message'] ?? '')) !== '') echo '<p class="notice" role="status">'.$e($data['message']).'</p>';
    if ($hasTotals) {
        echo '<section class="card pad"><div class="totals">';
        foreach (['gross'=>'订单实付合计','net'=>'消费场地收益','promo'=>'90 号场地推广收益'] as $key=>$label) {
            echo '<div class="metric"><span class="muted">'.$label.'（元）</span><b>'.$e($data[$key]).'</b></div>';
        }
        echo '</div><div class="split"><b>消费场地收益明细</b>';
        foreach (['debit'=>$done?'已冲回':'本次冲回','due'=>'剩余待扣','uncredited'=>'未入账调减'] as $key=>$label) {
            echo '<span>'.$label.' <strong'.($key==='due'?' class="due"':'').'>'.$e($data[$key]).' 元</strong></span>';
        }
        echo '</div><p class="note muted">订单实付合计已包含两部分收益。未核对的日账只调减账单金额。已入账的部分按场地列出冲回金额和剩余待扣金额。</p></section>';
    }
    if ($rows) {
        $fields = ['bill'=>'日账号','mode'=>'原状态','gross'=>'实付','promo'=>'推广','net'=>'场地净额','new_net'=>'调整后日账','debit'=>$done?'已冲回':'本次冲回','due'=>'待扣'];
        echo '<section class="card"><div class="row pad"><h2>逐单核对</h2><small>'.count($rows).' 笔订单 · 单位为元</small></div><table aria-label="订单及场地日账调整"><thead><tr><th>账期 · 场地 / 订单号</th>';
        foreach ($fields as $label) echo '<th scope="col">'.$label.'</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td><strong>'.$e($r['date']).' · 场地 '.$e($r['venue']).'</strong><small>'.$e($r['order']).'</small></td>';
            foreach ($fields as $k=>$label) {
                echo '<td data-title="'.$label.'"'.($k==='due' && (float)($r[$k] ?? 0)>0?' class="due"':'').'>'.$e($r[$k] ?? '—').'</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></section>';
    }
    echo '<section class="card pad"><h2>'.($canApply?'确认冲正':'处理范围').'</h2>';
    echo '<p class="note">保留原始订单和用户消费流水，不再扣用户电池。仅调整表内订单对应的加盟商日账，并取消这些订单对应的待结推广收益。已提交的提现申请和历史打款记录保持不变。</p>';
    if ($canApply) {
        echo '<label class="review"><input type="checkbox" id="ack"><span>我已核对上表 '.count($rows).' 笔订单，确认场地收益调减 '.$e($data['net']).' 元，取消待结推广收益 '.$e($data['promo']).' 元。</span></label>';
        echo '<div class="otp"><label for="otp">超管动态码</label><input id="otp" type="password" maxlength="6" autocomplete="one-time-code" inputmode="numeric" placeholder="6 位数字"><button type="button" id="apply" disabled data-digest="'.$e($digest).'">确认并执行冲正</button></div>';
        echo '<p id="result" role="status" aria-live="polite"></p><noscript>请开启 JavaScript 后重新核对。</noscript>';
    }
    echo '</section></main>';
    if ($canApply) {
        echo '<script nonce="'.$n.'">';
        echo <<<'HTML'
(function(){
  "use strict";
  const byId=id=>document.getElementById(id);
  const otp=byId("otp"),ack=byId("ack"),button=byId("apply"),out=byId("result");
  let sent=false;
  function refresh(){button.disabled=sent||!ack.checked||!/^[0-9]{6}$/.test(otp.value)}
  ack.addEventListener("change",refresh);
  otp.addEventListener("input",refresh);
  refresh();
  button.addEventListener("click",async function(){
    refresh();
    if(sent||button.disabled||!window.confirm("确认一次性执行上表所列的日账冲正、余额处理和推广取消？"))return;
    const code=otp.value;
    sent=true;button.disabled=true;ack.disabled=true;otp.disabled=true;otp.value="";
    button.textContent="正在核对…";
    try{
      const response=await fetch(location.pathname,{
        method:"POST",mode:"same-origin",credentials:"same-origin",cache:"no-store",redirect:"error",
        headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8","X-RC-OTP":code},
        body:new URLSearchParams({action:"apply",digest:button.dataset.digest}).toString()
      });
      const body=await response.json();
      if(response.ok&&body.ok===true){button.textContent="已登记";location.replace(location.pathname);return}
      out.textContent=(typeof body.message==="string"?body.message:"未确认执行结果。")+" 请刷新页面核对记录，不要重复提交。";
    }catch(e){
      out.textContent="未收到明确结果，请刷新页面核对冲正记录，不要重复提交。";
    }
    button.textContent="请刷新核对";
  });
})();
</script>
HTML;
    }
    echo '</body></html>';
}
function rc165295Admin($c,bool $lock):array {
    $t=$_COOKIE['session_token']??'';
    rc165295Check(is_string($t) && $t!=='' && strlen($t)<=255,'请先登录 RC 超级管理员账号');
    $r=rc165295One(rc165295Q($c,'SELECT id,uid,role_id FROM admin_users WHERE BINARY session_token=BINARY ? AND (session_expires IS NULL OR session_expires>NOW()) LIMIT 2'.($lock?' FOR UPDATE':''),[$t]),'请重新登录 RC 超级管理员账号');
    rc165295Check((int)$r['role_id']===1 && (int)$r['uid']>0 && (int)$r['id']>0,'仅限 RC 超级管理员本人操作');
    return [(int)$r['id'],(int)$r['uid']];
}
function rc165295Prereq($c):void {
    rc165295Check(hash_file('sha256',__DIR__.'/RC165295Withdraw.php')==='8516e3181bef9d139ffd597c6ff998bc2ac900d225e51c6305de0d1df8c54891','核对提现组件版本失败');
    require_once __DIR__.'/RC165295Withdraw.php';
    rc3Storage($c);
    $tables=['DailyVenueRevenue','fund_changes','venue_funds','venue_promotion_reward_logs','rc_promo_withdrawal_items','rc_bill_fix_165295','orders','order_lock_records','refund_records'];
    rc165295Check(rc165295Q($c,'SELECT DATABASE() AS db')[0]['db']==='5grc','必须使用 RC 的 5grc 库');
    $rows=rc165295Q($c,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA='5grc' AND TABLE_NAME IN ('".implode("','",$tables)."')");
    $found=array_column($rows,'ENGINE','TABLE_NAME');
    foreach($tables as $t) rc165295Check(($found[$t]??'')==='InnoDB','请核对表是否已安装且为 InnoDB · '.$t);
    foreach ([__DIR__.'/CheckDailyVenueRevenue.php'=>'RC_ACCOUNT_ONLY_V3',__DIR__.'/ApplyWithdrawal.php'=>'RC_PENDING_ON_WITHDRAW_V3',__DIR__.'/CalculateSettlements.php'=>'RC_PENDING_ON_WITHDRAW_V3',__DIR__.'/../venue/script.php'=>'RC_BILL_EXCLUDE_165295_V1'] as $file=>$tag)
        rc165295Check(is_readable($file)&&strpos(file_get_contents($file),$tag)!==false,'请先安装提现抵扣及日账保护');
    rc165295Check(hash_file('sha256',__DIR__.'/RC165295Credit.php')==='f39367dcdf2e5b53eb3c3cb6c27cd70e1e25411dd880e68525d9291f31ba0369','抵扣程序文件版本不匹配');
}
function rc165295Main():void {
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    $nonce=base64_encode(random_bytes(18));
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".$nonce."'; style-src 'nonce-".$nonce."'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
    $method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,['GET','POST'],true)) {http_response_code(405);return;}
    $write=$method==='POST';
    header($write?'Content-Type: application/json; charset=UTF-8':'Content-Type: text/html; charset=UTF-8');
    $active=$committing=false;
    $c=null;
    try {
        if ($write) {
            rc165295Check(($_SERVER['HTTP_ORIGIN']??'')==='https://open.rcwulian.cn' && ($_POST['action']??'')==='apply' &&
               is_string($_POST['digest']??null) && preg_match('/^[0-9a-f]{64}$/D',$_POST['digest']),'请从本站重新打开预览页面');
            require_once __DIR__.'/../lib/PlatformFundsStep.php';
            PlatformFundsStep::enforce('rc_bill_fix_165295');
        }
        require_once __DIR__.'/../Database.php';
        require_once __DIR__.'/RC165295Credit.php';
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db=new Database();
        $c=$db->getConnection();
        if (!$c->set_charset('utf8mb4')) throw new RuntimeException('charset');
        $who=rc165295Admin($c,false);
        rc165295Prereq($c);
        $c->query("SET SESSION innodb_lock_wait_timeout=5");
        $c->query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        if (!$c->begin_transaction($write?0:MYSQLI_TRANS_START_READ_ONLY)) throw new RuntimeException('begin');
        $active=true;
        if ($write) rc165295Check(rc165295Admin($c,true)===$who,'操作员会话发生变化');
        [$data,$todo]=rc165295Plan($c,$write,$who[1]);
        if (!$write) {
            $c->rollback();$active=false;
            rcPage($data,$nonce);return;
        }
        rc165295Check(hash_equals($data['digest'],$_POST['digest']),'预览之后余额或关联数据已变化，请刷新后重新核对');
        rc165295Execute($c,$todo,$who[1],$who[0]);
        $committing=true;
        if (!$c->commit()) throw new RuntimeException('commit');
        $active=false;
        echo json_encode(['ok'=>true,'message'=>'已登记'],JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        $uncertain=$committing;
        if ($active) {
            try { if (!$c->rollback()) $uncertain=true; } catch (Throwable $other) { $uncertain=true; }
        }
        error_log('RC165295 '.get_class($e).' code='.(int)$e->getCode().' line='.$e->getLine().' file='.basename($e->getFile()));
        $msg=$uncertain?'提交状态不确定，先查 02_verify.sql，切勿重复操作':($e instanceof DomainException?$e->getMessage():'无法完成校验，检查文件、表结构与权限。错误编号 '.(int)$e->getCode().'，位置 '.$e->getLine());
        if ($write) { echo json_encode(['ok'=>false,'message'=>$msg],JSON_UNESCAPED_UNICODE);return; }
        rcPage(['state'=>'blocked','message'=>$msg],$nonce);
    }
}
rc165295Main();
