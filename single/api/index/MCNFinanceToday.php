<?php
require_once __DIR__.'/../Database.php';
require_once __DIR__.'/MCNFinanceModel.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');
$db=null;$conn=null;$transaction=false;
function mcnTodayQuery($db,$sql,$params=[]) {
    $rows=$db->query($sql,$params);
    if ($rows===false) throw new RuntimeException('Today query failed');
    return $rows;
}
function mcnTodayId($value,$label) {
    if (!is_string($value) || !preg_match('/^[1-9]\d{0,8}$/D',$value)) throw new RuntimeException($label.'参数无效',400);
    return (int)$value;
}
try {
    $db=new Database();$token=$_COOKIE['session_token'] ?? '';
    $actor=is_string($token) && $token!=='' ? $db->getUserBySessionToken($token) : null;
    if (!$actor || empty($actor['id'])) throw new RuntimeException('请先登录',1001);
    if ((int)$actor['role_id']!==1) throw new RuntimeException('仅超级管理员可查看MCN今日流水',403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET')!=='GET') throw new RuntimeException('仅支持查询',405);
    $orgId=mcnTodayId($_GET['mcn_id'] ?? null,'机构');
    $venueId=isset($_GET['venue_id']) ? mcnTodayId($_GET['venue_id'],'场地') : null;
    $page=mcnTodayId($_GET['page'] ?? '1','页码');$limit=20;
    $conn=$db->getConnection();
    if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$conn->query('SET TRANSACTION READ ONLY') || !$conn->begin_transaction()) throw new RuntimeException('Snapshot failed');
    $transaction=true;
    $asof=mcnTodayQuery($db,'SELECT NOW() t')[0]['t'];$date=substr($asof,0,10);$start=$date.' 00:00:00';
    $org=mcnTodayQuery($db,'SELECT id,mcn_name,status FROM mcn_organizations WHERE id=?',[$orgId]);
    if (!$org) throw new RuntimeException('机构不存在',404);
    $members=mcnTodayQuery($db,'SELECT DISTINCT v.id,v.venue_name,v.venue_level FROM mcn_venues mv JOIN venues v ON v.id=mv.venue_id WHERE mv.mcn_id=? AND mv.status=1 ORDER BY v.id',[$orgId]);
    $venues=[];
    foreach ($members as $v) $venues[(int)$v['id']]=['venue_id'=>(int)$v['id'],'venue_name'=>$v['venue_name'],'level'=>$v['venue_level'] ?? 'A','anchors'=>[],'orders'=>0,'payers'=>0,'gross'=>'0.00','promotion_deduction'=>'0.00','after_promotion'=>'0.00','estimated_net'=>'0.00','average_order'=>'0.00'];
    if ($venueId!==null && !isset($venues[$venueId])) throw new RuntimeException('场地不属于该机构当前绑定范围',403);
    $ids=$venues ? implode(',',array_keys($venues)) : '0';
    $promotion="CASE WHEN pv.id IS NOT NULL AND pv.id<>o.reservation_id THEN ROUND(o.payment_amount*0.10,2) ELSE 0 END";
    $joins=" FROM orders o LEFT JOIN users u ON u.uid=o.uid LEFT JOIN (SELECT invite_code,MIN(id) id FROM venues WHERE invite_code IS NOT NULL AND invite_code<>'' AND invite_code<>'0000' GROUP BY invite_code HAVING COUNT(*)=1) pv ON pv.invite_code=u.invitation_code ";
    $where=" WHERE o.reservation_id IN ($ids) AND o.end_time>=? AND o.end_time<=? AND o.status='已完成' AND o.payment_amount>0 AND o.pays_type NOT IN ('能量','礼物') AND (o.note IS NULL OR TRIM(o.note)<>'gift')";
    $params=[$start,$asof];
    if ($venueId===null) {
        foreach (mcnTodayQuery($db,"SELECT uid,nickname,streamer_venue FROM users WHERE is_streamer=1 AND deleted=0 AND streamer_venue IN ($ids) ORDER BY uid") as $anchor) $venues[(int)$anchor['streamer_venue']]['anchors'][]=['uid'=>(int)$anchor['uid'],'nickname'=>$anchor['nickname']];
        $rows=mcnTodayQuery($db,"SELECT o.reservation_id,COUNT(*) orders,COUNT(DISTINCT o.uid) payers,SUM(o.payment_amount) gross,SUM($promotion) promotion_deduction,SUM(o.payment_amount-($promotion)) after_promotion,ROUND(AVG(o.payment_amount),2) average_order".$joins.$where.' GROUP BY o.reservation_id',$params);
        $totals=['orders'=>0,'payers'=>0,'gross'=>0,'promotion_deduction'=>0,'after_promotion'=>0,'estimated_net'=>0];
        foreach ($rows as $r) {
            $id=(int)$r['reservation_id'];
            foreach (['orders','payers'] as $key) $venues[$id][$key]=(int)$r[$key];
            foreach (['gross','promotion_deduction','after_promotion','average_order'] as $key) $venues[$id][$key]=$r[$key];
            $venues[$id]['estimated_net']=mcnFinanceAmount(mcnFinanceUncheckedNet(mcnFinanceCents($r['after_promotion']),$venues[$id]['level']));
            $totals['orders']+=(int)$r['orders'];
            foreach (['gross','promotion_deduction','after_promotion','estimated_net'] as $key) $totals[$key]+=mcnFinanceCents($venues[$id][$key]);
        }
        $totals['payers']=(int)mcnTodayQuery($db,'SELECT COUNT(DISTINCT o.uid) n'.$joins.$where,$params)[0]['n'];
        foreach (['gross','promotion_deduction','after_promotion','estimated_net'] as $key) $totals[$key]=mcnFinanceAmount($totals[$key]);
        $data=['organization'=>$org[0],'venues'=>array_values($venues),'totals'=>$totals];
    } else {
        $where.=' AND o.reservation_id=?';$params[]=$venueId;
        $count=(int)mcnTodayQuery($db,'SELECT COUNT(*) n'.$joins.$where,$params)[0]['n'];
        $pages=max(1,(int)ceil($count/$limit));$page=min($page,$pages);$offset=($page-1)*$limit;
        $rows=mcnTodayQuery($db,"SELECT o.order_id,o.uid,o.serial_number,o.start_time,o.end_time,o.pays_type,o.payment_amount,$promotion promotion_deduction,o.payment_amount-($promotion) after_promotion".$joins.$where." ORDER BY o.end_time DESC,o.order_id DESC LIMIT $limit OFFSET $offset",$params);
        $data=['organization'=>$org[0],'venue'=>$venues[$venueId],'orders'=>$rows,'page'=>$page,'pages'=>$pages,'total'=>$count,'limit'=>$limit];
    }
    $conn->rollback();$transaction=false;
    $data['date']=$date;$data['as_of']=$asof;
    echo json_encode(['code'=>0,'msg'=>'ok','data'=>$data],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($transaction && $conn) $conn->rollback();
    $code=in_array($e->getCode(),[400,403,404,405,1001],true)?$e->getCode():500;
    if ($code===500) error_log('MCNFinanceToday: '.$e->getMessage());
    echo json_encode(['code'=>$code,'msg'=>$code===500?'今日流水读取失败，请稍后重试':$e->getMessage(),'data'=>null],JSON_UNESCAPED_UNICODE);
}
