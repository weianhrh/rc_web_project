<?php
// RC_PENDING_ON_WITHDRAW_V3. 仅在已验证会话后，由普通提现或其预览调用。金额按分计算。
require_once __DIR__.'/RC165295Credit.php';

function rc3Frozen(int $v): array {
    $redis=new RedisHelper();
    $redis->connect();
    try {
        $native=$redis->getNative();
        $it=null;$seen=[];$n=0;$ttl=0;$cycles=0;
        if (method_exists($native,'clearLastError')) $native->clearLastError();
        rc165295Check($native->select(1)===true,'无法连接冻结记录');
        do {
            $keys=$native->scan($it,"venue:{$v}:frozen:*",200);
            rc165295Check($it!==null && ++$cycles<=100000,'冻结金额读取未完成，请稍后重试');
            foreach ($keys?:[] as $k) {
                if (isset($seen[$k])) continue;
                $seen[$k]=true;
                $val=$redis->get($k);
                $t=$redis->ttl($k);
                if ($t===-2) continue;
                rc165295Check($val!==false && $val!==null && is_int($t),'无法核对冻结金额');
                $n+=rc165295Cents((string)$val);
                if ($ttl!==-1) $ttl=$t===-1?-1:max($ttl,$t);
            }
        } while ((int)$it!==0);
        if (method_exists($native,'getLastError')) rc165295Check(!$native->getLastError(),'冻结金额读取失败');
        return [$n,$ttl];
    } finally { $redis->close(); }
}

function rc3Pending($c,int $v,bool $lock): array {
    $known=[121=>[67879=>['A121_20261229221636_8333',6300],68069=>['A121_20261230044153_8471',2340]],
            185=>[67942=>['A185_20261229222255_1903',540]]];
    rc165295Check(isset($known[$v]),'场地不符');
    $rows=rc165295Q($c,'SELECT venue_id,bill_id,order_id,deferred,remaining FROM rc_bill_fix_165295 WHERE venue_id=? ORDER BY bill_id'.($lock?' FOR UPDATE':''),[$v]);
    if (!$rows) {
        $any=rc165295Q($c,'SELECT bill_id FROM rc_bill_fix_165295 LIMIT 1'.($lock?' FOR UPDATE':''));
        rc165295Check(!$any,'冲正登记不完整，请联系管理员');
        return [0,[]];
    }
    rc165295Check(count($rows)===count($known[$v]),'待扣明细不完整');
    $pending=[];$sum=0;
    foreach($rows as $r){
        $bill=(int)$r['bill_id'];$original=rc165295Cents($r['deferred']);$left=rc165295Cents($r['remaining']);
        rc165295Check(($known[$v][$bill]??null)===[$r['order_id'],$original] && $left<=$original,'待扣明细需复核');
        // 兼容升级前的分次抵扣，防止按原额重复扣减。
        $prior=rc165295Q($c,"SELECT change_amount FROM fund_changes WHERE venue_id=? AND source_id=?
            AND change_type='revenue' AND source_type='存在问题订单' AND remarks LIKE 'RC165295 / %'",[$v,$bill]);
        $paid=0;
        foreach ($prior as $entry) {
            $a=(string)$entry['change_amount'];
            rc165295Check(substr($a,0,1)==='-','历史冲正方向异常');
            $paid+=rc165295Cents(substr($a,1));
        }
        rc165295Check($paid+$left===$original,'历史冲正与待扣余额不符，请联系管理员');
        if (!$left) continue;
        $sum+=$left;$pending[$bill]=[$r['order_id'],$left];
    }
    return [$sum,$pending];
}
function rc3Sum(array $rows,string $key):int {
    $sum=0;
    foreach ($rows as $r) $sum+=rc165295Cents((string)$r[$key]);
    return $sum;
}
// 提现预览和提交使用同一口径。提交时加锁并重新计算，场地、经办人来自服务端会话。
function rc3Snapshot($c,int $v,int $uid,bool $lock,?callable $readFrozen=null): array {
    $l=$lock?' FOR UPDATE':'';
    $w=rc165295One(rc165295Q($c,'SELECT id,account_balance,account_name,account_type,withdrawal_account FROM venue_funds WHERE venue_id=?'.$l,[$v]),'场地账户缺失或不唯一');
    $balance=rc165295Cents($w['account_balance']);
    [$due,$items]=rc3Pending($c,$v,$lock);
    $refunds=rc165295Q($c,'SELECT id,refund_amount FROM refund_records WHERE reservation_id=? AND is_reduced!=1 ORDER BY id'.$l,[$v]);
    $locks=rc165295Q($c,'SELECT id,lock_amount FROM order_lock_records WHERE venue_id=? AND status=1 ORDER BY id'.$l,[$v]);
    $images=rc165295Q($c,'SELECT id,image_transmission_fee FROM image_transmission_fee_daily WHERE reservation_id=? AND is_settlement=0 ORDER BY id'.$l,[$v]);
    $venue=rc165295One(rc165295Q($c,'SELECT venue_level FROM venues WHERE id=?'.$l,[$v]),'场地不存在');
    $grade=strtoupper(trim((string)$venue['venue_level']));
    if (!in_array($grade,['A','B','C','D','S'],true)) $grade='A';
    $rate=$grade==='C'?40:20;
    [$frozen,$ttl]=($readFrozen??'rc3Frozen')($v);
    $refund=rc3Sum($refunds,'refund_amount');$held=rc3Sum($locks,'lock_amount');$image=rc3Sum($images,'image_transmission_fee');
    $available=max(0,$balance-$refund-$held-$image-$frozen);
    $version=hash('sha256',serialize(['RC3',$v,$uid,$w,$items,$refunds,$locks,$images,$grade,$frozen]));
    return compact('v','uid','w','balance','items','due','refunds','images','locks','grade','rate','frozen','ttl','refund','held','image','available','version');
}
function rc3Preview(array $s):array {
    $w=$s['w'];$n=(string)$w['withdrawal_account'];
    return ['pending_deduction'=>rc165295Money($s['due']),'deduction_version'=>$s['version'],'technical_rate_percent'=>$s['rate'],
        'allow_offset_only'=>false,'available_balance'=>rc165295Money($s['available']),'account_balance'=>rc165295Money($s['balance']),
        'total_refund'=>rc165295Money($s['refund']),'lock_amount'=>rc165295Money($s['held']),'lock_order_count'=>count($s['locks']),
        'frozen_amount'=>rc165295Money($s['frozen']),'unsettled_image_transmission_fee'=>rc165295Money($s['image']),
        'unsettled_image_ids'=>array_map('intval',array_column($s['images'],'id')),
        'account_number'=>str_repeat('*',max(0,strlen($n)-4)).substr($n,-4),'account_pay'=>$w['account_type'],'account_name'=>$w['account_name']];
}
function rc3Quote(array $s,array $post):array {
    rc165295Check(($post['deduction_mode']??'')==='withdraw' && is_string($post['deduction_version']??null) &&
        hash_equals($s['version'],$post['deduction_version']),'余额或待扣信息已变化，请刷新提现页重新确认');
    rc165295Check(is_string($post['amount']??null) && preg_match('/^[0-9]{1,10}(?:[.][0-9]{1,2})?$/D',$post['amount']),'申请金额最多保留两位小数');
    $gross=rc165295Cents($post['amount']);$due=$s['due'];
    rc165295Check($due>0 && is_string($post['expected_cut']??null) && $post['expected_cut']===rc165295Money($due),'待扣款已变化，请刷新后再确认');
    rc165295Check($gross>$due && $s['available']>$due,'可提现额度和申请金额都须大于待扣款，本次未扣款也未提交');
    rc165295Check($gross<=$s['available'],'申请金额超过扣除冻结、锁定、退款及图传费用后的额度');
    $base=$gross-$due;
    $service=intdiv($base*$s['rate']+50,100);
    $fee=intdiv($base*2+50,100);
    $actual=$base-$service-$fee;
    $ordinary=$base+$s['refund']+$s['image'];$total=$ordinary+$due;
    $after=$s['balance']-$total;
    rc165295Check($actual>0 && $after>=$s['held']+$s['frozen'],'预计到账或保留金额有误');
    return compact('gross','due','base','service','fee','actual','ordinary','total','after');
}
function rc3Write($c,array $s,array $q):array {
    $v=$s['v'];$uid=$s['uid'];$w=$s['w'];$m='rc165295Money';
    rc165295Check($uid>0 && trim((string)$w['account_name'])!=='' && trim((string)$w['withdrawal_account'])!=='' && trim((string)$w['account_type'])!=='','请先绑定完整提现账户');
    $note='提现评级快照：场地评级='.$s['grade'].'级，提现比例='.(100-$s['rate']).'%，技术服务费率='.$s['rate'].'%，提现手续费率=2%'.
        '，提现金额='.$m($q['base']+$s['image']).'，图传费用扣减='.$m($s['image']).'，参与提现结算金额='.$m($q['base']).
        '，退款扣减='.$m($s['refund']).'，账户余额扣减='.$m($q['total']).'，技术服务费='.$m($q['service']).'，提现手续费='.$m($q['fee']).
        '，实际到账='.$m($q['actual']).'，抵扣前申请='.$m($q['gross']).'，异常订单抵扣='.$m($q['due']).'，图传IDs='.implode(',',array_column($s['images'],'id'));
    rc165295Q($c,"INSERT INTO withdrawal_requests
        (account_name,account_type,withdrawal_amount,technical_service_fee,withdrawal_fee,actual_amount,application_time,payout_time,
        application_status,venue_id,uid,payout_person,auditor,payout_status,withdrawal_type,remarks)
        VALUES (?,?,?,?,?,?,NOW(),NULL,0,?,?,NULL,NULL,0,'account',?)",
        [$w['account_name'],$w['account_type'],$m($q['base']),$m($q['service']),$m($q['fee']),$m($q['actual']),$v,$uid,$note],true);
    $id=(int)(rc165295Q($c,'SELECT LAST_INSERT_ID() AS id')[0]['id']??0);
    rc165295Check($id>0,'缺少提现编号');
    $left=$q['due'];$now=$s['balance'];
    foreach ($s['items'] as $bill=>[$oid,$cut]){
        $before=$now;$now-=$cut;$left-=$cut;
        rc165295Check($now>=0 && $left>=0,'异常订单抵扣金额不符');
        rc165295Q($c,'UPDATE venue_funds SET account_balance=? WHERE id=? AND venue_id=? AND account_balance=?',[$m($now),$w['id'],$v,$m($before)],true);
        rc165295Q($c,'UPDATE rc_bill_fix_165295 SET remaining=0 WHERE bill_id=? AND order_id=? AND venue_id=? AND remaining=?',[$bill,$oid,$v,$m($cut)],true);
        $detail="RC165295 / 提现单 $id / 原日账 $bill / $oid / 扣前 ".$m($before).' / 本笔抵扣 '.$m($cut).' / 扣后 '.$m($now).' / 场地剩余待扣 '.$m($left);
        rc165295Q($c,"INSERT INTO fund_changes (venue_id,change_type,change_amount,balance_after_change,change_reason,operator_id,remarks,revenue_date,source_type,source_id)
            VALUES (?,'revenue',?,?,'异常订单提现抵扣',?,?,NULL,'存在问题订单',?)",[$v,$m(-$cut),$m($now),$uid,$detail,$bill],true);
    }
    rc165295Check($left===0 && $now-$q['ordinary']===$q['after'],'提现金额合计异常');
    rc165295Q($c,'UPDATE venue_funds SET account_balance=? WHERE id=? AND venue_id=? AND account_balance=?',
        [$m($q['after']),$w['id'],$v,$m($now)],true);
    foreach ($s['refunds'] as $r)
        rc165295Q($c,'UPDATE refund_records SET is_reduced=1 WHERE id=? AND reservation_id=? AND is_reduced!=1',[$r['id'],$v],true);
    if ($s['image']>0) foreach($s['images'] as $i)
        rc165295Q($c,'UPDATE image_transmission_fee_daily SET is_settlement=1 WHERE id=? AND reservation_id=? AND is_settlement=0',[$i['id'],$v],true);
    // 旧后台按正数保存提现出账、展示时加负号。这里只记非异常部分，不能再算一遍异常抵扣。
    $text="提现单 $id / 申请前余额 ".$m($s['balance']).' / 抵扣前申请 '.$m($q['gross']).' / 异常订单抵扣 '.$m($q['due']).
        '（另列） / 参与结算 '.$m($q['base']).' / 退款 '.$m($s['refund']).' / 图传 '.$m($s['image']).' / 合计扣款 '.$m($q['total']).
        ' / 剩余余额 '.$m($q['after']).' / 预计到账 '.$m($q['actual']);
    rc165295Q($c,"INSERT INTO fund_changes (venue_id,change_type,change_amount,balance_after_change,change_reason,operator_id,remarks,revenue_date,source_type,source_id)
        VALUES (?,'withdrawal',?,?,'提现申请出账',?,?,NULL,'RC165295Withdraw',?)",[$v,$m($q['ordinary']),$m($q['after']),$uid,$text,$id],true);
    $final=rc165295Wallet($c,$v,true);
    rc165295Check(rc165295Cents($final['account_balance'])===$q['after'] && rc3Pending($c,$v,true)[0]===0,'扣后复核未通过');
    return ['withdrawal_id'=>$id,'venue_id'=>$v,'deduction_amount'=>$m($q['due']),'remaining_due'=>'0.00','offset_only'=>false,
        'withdrawal_amount'=>$m($q['base']),'actual_amount'=>$m($q['actual']),'new_balance'=>$m($q['after']),
        'technical_service_fee'=>$m($q['service']),'withdrawal_fee'=>$m($q['fee']),'total_debit'=>$m($q['total']),'requested_amount'=>$m($q['gross']),
        'venue_level'=>$s['grade'],'technical_service_rate'=>$s['rate']/100,'withdraw_ratio'=>(100-$s['rate'])/100];
}
function rc3Storage($c):void {
    $tables=['withdrawal_requests','venue_funds','fund_changes','refund_records','image_transmission_fee_daily','order_lock_records','rc_bill_fix_165295'];
    $rows=rc165295Q($c,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_SCHEMA='5grc'
        AND TABLE_NAME IN ('".implode("','",$tables)."')");
    $by=array_column($rows,'ENGINE','TABLE_NAME');
    foreach($tables as $t) rc165295Check(($by[$t]??'')==='InnoDB','请管理员检查 RC 资金表 '.$t);
}
function rc3Error(Throwable $e,bool $uncertain=false):void {
    error_log('RC165295_WITHDRAW '.get_class($e).' code='.(int)$e->getCode().' file='.basename($e->getFile()).' line='.$e->getLine());
    $msg=$uncertain?'提交状态未确认，请先查提现记录和异常数据，切勿重复提交':
        ($e instanceof DomainException?$e->getMessage():'核对失败，请联系管理员检查资金表和权限');
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['code'=>$uncertain?500:1016,'msg'=>$msg,'data'=>[]],JSON_UNESCAPED_UNICODE);
    exit;
}
// 礼物和推广不走这里。未登记或已扣清时使用原有普通提现，并在其资金行锁内再次确认。
function rc3Dispatch($c,int $venue,int $uid,array $post):void {
    $started=$committing=false;
    try {
        $expected=$post['expected_cut']??'0.00';
        $tracked=in_array($venue,[121,185],true);
        if (!$tracked) {
            rc165295Check($expected==='0.00' && ($post['deduction_version']??'')==='','场地已切换，请重新打开提现页');
            return;
        }
        if (!$c->set_charset('utf8mb4')) throw new RuntimeException('charset');
        [$due]=rc3Pending($c,$venue,false);
        if (!$due) {
            rc165295Check($expected==='0.00','待扣已处理或场地已切换，请核对提现记录');
            // 切换场地或使用了上一份预览时不提交；老客户端在确实没有待扣时保留原流程。
            if (($post['deduction_version']??'')!=='') {
                $fresh=rc3Snapshot($c,$venue,$uid,false);
                rc165295Check(is_string($post['deduction_version']) && hash_equals($fresh['version'],$post['deduction_version']),'场地或额度已变化，请刷新后重新提交');
            }
            return;
        }
        rc165295Check(($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_SERVER['HTTP_ORIGIN']??'')==='https://open.rcwulian.cn',
           '请在 RC 后台当前场地的提现页重新确认');
        rc3Storage($c);
        if (!$c->begin_transaction()) throw new RuntimeException('begin');
        $started=true;
        $state=rc3Snapshot($c,$venue,$uid,true);
        $quote=rc3Quote($state,$post);
        $result=rc3Write($c,$state,$quote);
        $committing=true;
        if (!$c->commit()) throw new RuntimeException('commit');
        $started=false;
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['code'=>0,'msg'=>'普通提现申请已提交，待扣款已抵扣','data'=>$result],JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($started) { try { if (!$c->rollback()) $committing=true; } catch (Throwable $ignored) { $committing=true; } }
        rc3Error($e,$committing);
    }
}
