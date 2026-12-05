<?php
require_once __DIR__.'/../Database.php';
require_once __DIR__.'/MCNFinanceTrendModel.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');
$db=null;$conn=null;$transaction=false;
function mcnTrendQuery($db,$sql,$params=[]) {
    $rows=$db->query($sql,$params);
    if ($rows===false) throw new RuntimeException('Trend query failed');
    return $rows;
}
try {
    $db=new Database();$token=$_COOKIE['session_token'] ?? '';
    $actor=is_string($token) && $token!=='' ? $db->getUserBySessionToken($token) : null;
    if (!$actor || empty($actor['id'])) throw new RuntimeException('请先登录',1001);
    if ((int)$actor['role_id']!==1) throw new RuntimeException('仅超级管理员可查看MCN财务趋势',403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET')!=='GET') throw new RuntimeException('仅支持查询',405);
    $id=$_GET['mcn_id'] ?? '';
    if (!is_string($id) || !preg_match('/^[1-9]\d{0,8}$/D',$id)) throw new RuntimeException('机构参数无效',400);
    $today=new DateTimeImmutable('today');$yesterday=$today->modify('-1 day');
    $end=$_GET['end'] ?? $yesterday->format('Y-m-d');
    $start=$_GET['start'] ?? $yesterday->modify('-29 days')->format('Y-m-d');
    $days=mcnFinanceTrendDays($start,$end);
    if ($end>$today->format('Y-m-d')) throw new RuntimeException('结束日期不可晚于今天',400);
    $until=mcnFinanceTrendDate($end)->modify('+1 day')->format('Y-m-d');
    $conn=$db->getConnection();
    if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$conn->query('SET TRANSACTION READ ONLY') || !$conn->begin_transaction()) throw new RuntimeException('Snapshot failed');
    $transaction=true;
    $asof=mcnTrendQuery($db,'SELECT NOW() t')[0]['t'];
    $org=mcnTrendQuery($db,'SELECT id,mcn_name,status FROM mcn_organizations WHERE id=?',[$id]);
    if (!$org) throw new RuntimeException('机构不存在',404);
    $members=mcnTrendQuery($db,'SELECT DISTINCT v.id FROM mcn_venues mv JOIN venues v ON v.id=mv.venue_id WHERE mv.mcn_id=? AND mv.status=1 ORDER BY v.id',[$id]);
    $ids=$members ? implode(',',array_map(function($r){return (int)$r['id'];},$members)) : '0';
    $bills=mcnTrendQuery($db,"SELECT r.venue_id,r.date,r.total_revenue,r.is_checked,v.venue_level FROM DailyVenueRevenue r JOIN venues v ON v.id=r.venue_id WHERE r.venue_id IN ($ids) AND r.date>=? AND r.date<? ORDER BY r.date,r.venue_id",[$start,$until]);
    mcnFinanceTrendBills($days,$bills);
    $type="(withdrawal_type IS NULL OR withdrawal_type IN ('','account','gift'))";
    $applications=mcnTrendQuery($db,"SELECT DATE(application_time) day,COUNT(*) n,COALESCE(SUM(actual_amount),0) amount,SUM(CASE WHEN payout_status=1 AND payout_time IS NULL THEN 1 ELSE 0 END) unknown_count,COALESCE(SUM(CASE WHEN payout_status=1 AND payout_time IS NULL THEN actual_amount ELSE 0 END),0) unknown_amount FROM withdrawal_requests WHERE venue_id IN ($ids) AND $type AND application_time>=? AND application_time<? GROUP BY DATE(application_time)",[$start.' 00:00:00',$until.' 00:00:00']);
    $undatedCount=0;$undatedAmount=0;
    foreach ($applications as $r) {
        $days[$r['day']]['withdrawal_requested']=mcnFinanceCents($r['amount']);
        $days[$r['day']]['application_count']=(int)$r['n'];
        $undatedCount+=(int)$r['unknown_count'];$undatedAmount+=mcnFinanceCents($r['unknown_amount']);
    }
    $payouts=mcnTrendQuery($db,"SELECT DATE(payout_time) day,COUNT(*) n,COALESCE(SUM(actual_amount),0) amount FROM withdrawal_requests WHERE venue_id IN ($ids) AND $type AND payout_status=1 AND payout_time>=? AND payout_time<? GROUP BY DATE(payout_time)",[$start.' 00:00:00',$until.' 00:00:00']);
    foreach ($payouts as $r) {$days[$r['day']]['paid']=mcnFinanceCents($r['amount']);$days[$r['day']]['payout_count']=(int)$r['n'];}
    $conn->rollback();$transaction=false;
    $keys=['bill_amount','bill_net','unchecked','withdrawal_requested','paid'];$totals=array_fill_keys($keys,0);$billDays=0;
    foreach ($days as &$row) {
        if ($row['bill_count']>0) $billDays++;
        foreach ($keys as $key) {$totals[$key]+=$row[$key] ?? 0;$row[$key]=$row[$key]===null ? null : mcnFinanceAmount($row[$key]);}
    }
    unset($row);
    foreach ($totals as &$value) $value=mcnFinanceAmount($value);
    unset($value);
    echo json_encode(['code'=>0,'msg'=>'ok','data'=>['organization'=>$org[0],'venue_count'=>count($members),'start'=>$start,'end'=>$end,'as_of'=>$asof,'days'=>array_values($days),'totals'=>$totals,'bill_days'=>$billDays,'undated_paid_count'=>$undatedCount,'undated_paid_amount'=>mcnFinanceAmount($undatedAmount)]],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($transaction && $conn) $conn->rollback();
    $code=in_array($e->getCode(),[400,403,404,405,1001],true)?$e->getCode():500;
    if ($code===500) error_log('MCNFinanceTrend: '.$e->getMessage());
    echo json_encode(['code'=>$code,'msg'=>$code===500?'流水趋势读取失败，请稍后重试':$e->getMessage(),'data'=>null],JSON_UNESCAPED_UNICODE);
}
