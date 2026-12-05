<?php
require_once __DIR__.'/../Database.php';
require_once __DIR__.'/MCNFinanceModel.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');
$db = null; $conn = null; $transaction = false;
function mcnFinanceQuery($db, $sql) {
    $rows = $db->query($sql);
    if ($rows === false) throw new RuntimeException('Database read failed');
    return $rows;
}
try {
    $db = new Database();
    $token = $_COOKIE['session_token'] ?? '';
    $actor = is_string($token) && $token !== '' ? $db->getUserBySessionToken($token) : null;
    if (!$actor || empty($actor['id'])) throw new RuntimeException('请先登录', 1001);
    if ((int)$actor['role_id'] !== 1) throw new RuntimeException('仅超级管理员可查看MCN财务汇总', 403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') throw new RuntimeException('仅支持查询', 405);
    $conn = $db->getConnection();
    if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$conn->query('SET TRANSACTION READ ONLY') || !$conn->begin_transaction()) throw new RuntimeException('Snapshot failed');
    $transaction = true;
    $asof = mcnFinanceQuery($db, 'SELECT NOW() t')[0]['t'];
    $orgs = mcnFinanceQuery($db, 'SELECT id,mcn_name,status FROM mcn_organizations ORDER BY id');
    $members = mcnFinanceQuery($db, "SELECT mv.mcn_id,mv.venue_id,v.venue_name,v.venue_level,COALESCE(v.gift_balance,0) gift_balance FROM mcn_venues mv JOIN venues v ON v.id=mv.venue_id WHERE mv.status=1 ORDER BY mv.mcn_id,mv.venue_id");
    $venueRows = []; $owner = [];
    foreach ($members as $member) {
        $id = (int)$member['venue_id'];
        if (isset($owner[$id])) throw new RuntimeException('场地存在重复的有效MCN归属，请先核查', 409);
        $owner[$id] = (int)$member['mcn_id'];
        $venueRows[$id] = ['venue_id'=>$id,'venue_name'=>$member['venue_name'],'level'=>$member['venue_level'] ?? 'A','has_funds'=>false,'balance'=>0,'gift_available'=>mcnFinanceCents($member['gift_balance']),'unchecked'=>0,'unchecked_count'=>0,'settled'=>0,'settled_gift'=>0,'settled_applied'=>0,'settled_count'=>0,'pending'=>0,'pending_count'=>0,'refund'=>0,'locked'=>0,'image_fee'=>0];
    }
    $ids = $venueRows ? implode(',', array_keys($venueRows)) : '0';
    foreach (mcnFinanceQuery($db, "SELECT venue_id,account_balance FROM venue_funds WHERE venue_id IN ($ids)") as $r) {
        $id=(int)$r['venue_id'];
        if ($venueRows[$id]['has_funds']) throw new RuntimeException('场地存在多个资金账户，请先核查',409);
        $venueRows[$id]['has_funds']=true; $venueRows[$id]['balance']=mcnFinanceCents($r['account_balance']);
    }
    foreach (mcnFinanceQuery($db, "SELECT venue_id,COUNT(*) n,COALESCE(SUM(total_revenue),0) amount FROM DailyVenueRevenue WHERE venue_id IN ($ids) AND is_checked=0 GROUP BY venue_id") as $r) {
        $venueRows[(int)$r['venue_id']]['unchecked']=mcnFinanceCents($r['amount']);
        $venueRows[(int)$r['venue_id']]['unchecked_count']=(int)$r['n'];
    }
    foreach (mcnFinanceQuery($db, "SELECT venue_id,payout_status,withdrawal_type,COUNT(*) n,COALESCE(SUM(withdrawal_amount),0) applied,COALESCE(SUM(actual_amount),0) amount FROM withdrawal_requests WHERE venue_id IN ($ids) AND payout_status IN (0,1) AND (withdrawal_type IS NULL OR withdrawal_type IN ('','account','gift')) GROUP BY venue_id,payout_status,withdrawal_type") as $r) {
        $id=(int)$r['venue_id']; $paid=(int)$r['payout_status']===1; $amount=mcnFinanceCents($r['amount']);
        $key=$paid?'settled':'pending'; $venueRows[$id][$key]+=$amount; $venueRows[$id][$key.'_count']+=(int)$r['n'];
        if ($paid) {
            $venueRows[$id]['settled_applied']+=mcnFinanceCents($r['applied']);
            if ($r['withdrawal_type']==='gift') $venueRows[$id]['settled_gift']+=$amount;
        }
    }
    foreach ([['refund_records','reservation_id','refund_amount','is_reduced != 1','refund'],['order_lock_records','venue_id','lock_amount','status=1','locked'],['image_transmission_fee_daily','reservation_id','image_transmission_fee','is_settlement=0','image_fee']] as $spec) {
        list($table,$column,$amount,$where,$key)=$spec;
        foreach (mcnFinanceQuery($db,"SELECT $column venue_id,COALESCE(SUM($amount),0) amount FROM $table WHERE $column IN ($ids) AND $where GROUP BY $column") as $r) $venueRows[(int)$r['venue_id']][$key]=mcnFinanceCents($r['amount']);
    }
    $conn->rollback(); $transaction=false;
    $frozen=array_fill_keys(array_keys($venueRows),0); $freezeError=null; $redis=null;
    try {
        $redis=new Redis();
        if (!$redis->connect('127.0.0.1',6379,2) || !$redis->select(1)) throw new RuntimeException('Redis unavailable');
        $redis->setOption(Redis::OPT_READ_TIMEOUT,2);
        $cursor=null; $seen=[]; $iterations=0;
        do {
            $keys=$redis->scan($cursor,'venue:*:frozen:*',500);
            if (++$iterations>20000) throw new RuntimeException('Freeze scan exceeded limit');
            foreach ($keys ?: [] as $key) {
                if (isset($seen[$key]) || !preg_match('/^venue:(\d+):frozen:/',$key,$match)) continue;
                $seen[$key]=true; $id=(int)$match[1];
                if (!array_key_exists($id,$frozen)) continue;
                $value=$redis->get($key);
                if ($value!==false) $frozen[$id]+=mcnFinanceCents($value);
            }
        } while ($cursor!==0);
    } catch (Throwable $e) {
        error_log('MCNFinance freeze: '.$e->getMessage());
        $freezeError='冻结数据读取失败，可提现及预计到账暂不可用';
    } finally { if ($redis) { try {$redis->close();} catch (Throwable $ignore) {} } }
    $moneyKeys=['balance','gift_available','unchecked','unchecked_net','settled','settled_gift','settled_applied','pending','refund','locked','image_fee','frozen','available','estimated_net'];
    $countKeys=['unchecked_count','settled_count','pending_count'];
    $result=[];
    foreach ($orgs as $org) {
        $id=(int)$org['id']; $row=['id'=>$id,'mcn_name'=>$org['mcn_name'],'status'=>(int)$org['status'],'venue_count'=>0,'venues'=>[]];
        foreach (array_merge($moneyKeys,$countKeys) as $key) $row[$key]=0;
        if ($freezeError) foreach (['frozen','available','estimated_net'] as $key) $row[$key]=null;
        $result[$id]=$row;
    }
    foreach ($venueRows as $id=>$row) {
        $row['unchecked_net']=mcnFinanceUncheckedNet($row['unchecked'],$row['level']);
        $row['frozen']=$freezeError ? null : $frozen[$id];
        $row=array_merge($row,mcnFinanceAvailability($row,$row['frozen']));
        $orgId=$owner[$id];
        if (!isset($result[$orgId])) throw new RuntimeException('Invalid MCN binding');
        $result[$orgId]['venue_count']++;
        foreach (array_merge($moneyKeys,$countKeys) as $key) if ($row[$key]!==null) $result[$orgId][$key]+=$row[$key];
        foreach ($moneyKeys as $key) $row[$key]=$row[$key]===null ? null : mcnFinanceAmount($row[$key]);
        $result[$orgId]['venues'][]=$row;
    }
    foreach ($result as &$row) foreach ($moneyKeys as $key) $row[$key]=$row[$key]===null ? null : mcnFinanceAmount($row[$key]);
    unset($row);
    echo json_encode(['code'=>0,'msg'=>'ok','data'=>['as_of'=>$asof,'frozen_as_of'=>date('Y-m-d H:i:s'),'warning'=>$freezeError,'organizations'=>array_values($result)]],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($transaction && $conn) $conn->rollback();
    $code=in_array($e->getCode(),[1001,403,405,409],true)?$e->getCode():500;
    if ($code===500) error_log('MCNFinance: '.$e->getMessage());
    echo json_encode(['code'=>$code,'msg'=>$code===500?'财务数据读取失败，请稍后重试':$e->getMessage(),'data'=>null],JSON_UNESCAPED_UNICODE);
}
