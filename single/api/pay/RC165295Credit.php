<?php
// 仅由日账核对事务和本次管理员冲正共用。无独立路由，无提交或回滚。
function rc165295Check($pass, string $message): void {
    if (!$pass) throw new DomainException($message);
}
function rc165295Cents($v): int {
    rc165295Check(is_string($v)||is_int($v), '金额类型异常');
    rc165295Check((bool)preg_match('/^([0-9]{1,12})(?:[.]([0-9]{1,2})0*)?$/D',(string)$v,$m),'金额为空、为负或精度不符');
    return (int)$m[1]*100 + (int)str_pad($m[2]??'',2,'0');
}
function rc165295Money(int $n): string {
    return ($n<0?'-':'').intdiv(abs($n),100).'.'.str_pad((string)(abs($n)%100),2,'0',STR_PAD_LEFT);
}
function rc165295Q($conn,string $sql,array $args=[],bool $write=false): array {
    $stmt=$conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('SQL prepare');
    try {
        if ($args && !$stmt->bind_param(str_repeat('s',count($args)),...$args)) throw new RuntimeException('SQL bind');
        if (!$stmt->execute() || $conn->warning_count) throw new RuntimeException('SQL execute');
        if ($write) {
            rc165295Check($stmt->affected_rows===1,'变动行数不符，已停止');
            return [];
        }
        $r=$stmt->get_result();
        if (!$r) throw new RuntimeException('SQL read');
        $out=$r->fetch_all(MYSQLI_ASSOC);$r->free();
        return $out;
    } finally { $stmt->close(); }
}
function rc165295One(array $rows,string $hint): array {
    rc165295Check(count($rows)===1,$hint);
    return $rows[0];
}
// 精确锁定场地。原表没有 venue_id 唯一索引，重复记录一律停止。
function rc165295Wallet($c,int $venue,bool $lock): array {
    return rc165295One(rc165295Q($c,'SELECT id,account_balance FROM venue_funds WHERE venue_id=?'.($lock?' FOR UPDATE':''),[$venue]),'场地'.$venue.'资金账户缺失或不唯一');
}
function rc165295Debit($c,array $wallet,int $venue,int $bill,string $oid,int $cut,int $operator,int $trigger): string {
    $before=rc165295Cents($wallet['account_balance']);
    rc165295Check($cut>0 && $before>=$cut && $operator>0,'余额不足或操作员无效');
    $after=rc165295Money($before-$cut);
    rc165295Q($c,'UPDATE venue_funds SET account_balance=? WHERE id=? AND venue_id=? AND account_balance=?',
        [$after,$wallet['id'],$venue,$wallet['account_balance']],true);
    $message='RC165295 / '.$oid.' / 原日账 '.$bill.($trigger?' / 本次核对 '.$trigger:' / 首次冲正');
    // 原入账保留。冲正为单独的负收益，原账期由 source_id/专用表关联，不争用原日账唯一键。
    rc165295Q($c,"INSERT INTO fund_changes
       (venue_id,change_type,change_amount,balance_after_change,change_reason,operator_id,remarks,revenue_date,source_type,source_id)
       VALUES (?,'revenue',?,?,?,?,?,NULL,'存在问题订单',?)",
       [$venue,rc165295Money(-$cut),$after,$trigger?'异常订单收益抵扣':'异常订单收益冲正',$operator,$message,$bill],true);
    return $after;
}
// RC_ACCOUNT_ONLY_V3。旧缓存不得再在核对入账时抵扣。
function rc165295Credit($c,int $v,int $bill,string $after,string $amount,int $operator):string {
    return $after;
}
