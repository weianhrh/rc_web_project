<?php
// RC 推广收益。原明细保留 pending，申请中由独占的关联记录表示，实付后才写 settled。
function rcPromoSource($state) {
    if ($state === 'settled') {
        return "(SELECT * FROM venue_promotion_reward_logs WHERE reward_status='settled')";
    }
    if ($state !== 'pending' && $state !== 'held') {
        throw new InvalidArgumentException('Unknown reward state');
    }
    $test = $state === 'held' ? 'IS NOT NULL' : 'IS NULL';
    return "(SELECT l.id,l.order_id,l.reward_date,l.invite_code,l.promotion_venue_id,
                    l.consumer_venue_id,l.invitee_uid,l.order_amount,l.reward_rate,l.reward_amount,
                    '{$state}' AS reward_status,l.generated_at,l.settled_at,l.updated_at,
                    l.settlement_batch_id,l.cancelled_at,l.remark
             FROM venue_promotion_reward_logs l
             LEFT JOIN rc_promo_withdrawal_items i ON i.log_id=l.id AND i.active=1
             WHERE l.reward_status='pending' AND i.log_id {$test})";
}

function rcPromoQuery($db, $sql, $args = [], $expected = null) {
    $result = $db->query($sql, $args, $expected !== null);
    if ($result === false || ($expected !== null && $result !== $expected)) {
        throw new RuntimeException('Unexpected database result in promo ledger');
    }
    return $result;
}

function rcPromoCheckTables($db) {
    $rows = rcPromoQuery($db, "SELECT COUNT(*) AS n FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN
        ('venue_promotion_reward_logs','venue_promotion_reward_settlements',
         'rc_promo_withdrawals','rc_promo_withdrawal_items')");
    if ((int)$rows[0]['n'] !== 4) {
        throw new DomainException('推广结算表未就绪，请管理员核对安装和 InnoDB 表引擎', 503);
    }
}

// 写入前在事务内按相同顺序锁定原始明细和占用关系。日期含起止日。
function rcPromoAvailableRows($db, $venueId, $endDate, $startDate = null, $lock = false) {
    $args = [$venueId, $endDate];
    $from = '';
    if ($startDate !== null) {
        $from = ' AND l.reward_date >= ?';
        $args[] = $startDate;
    }
    return rcPromoQuery($db, "SELECT l.id,l.order_id,l.reward_date,l.order_amount,l.reward_amount
        FROM venue_promotion_reward_logs l
        LEFT JOIN rc_promo_withdrawal_items i ON i.log_id=l.id AND i.active=1
        WHERE l.promotion_venue_id=? AND l.reward_status='pending' AND l.reward_date<=?
          {$from} AND i.log_id IS NULL ORDER BY l.reward_date,l.id" . ($lock ? ' FOR UPDATE' : ''), $args);
}

// 只接受精确到分的非负 DECIMAL。额外的 0 兼容 DECIMAL(...,4) 列。
function rcPromoCents($value) {
    if (!preg_match('/^([0-9]{1,15})(?:\.([0-9]{1,2})0*)?$/D', (string)$value, $m)) {
        throw new DomainException('推广金额异常，请先核对明细', 409);
    }
    $cents = (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    if (!is_int($cents)) throw new RuntimeException('Amount overflow');
    return $cents;
}

function rcPromoMoney($cents) {
    if (!is_int($cents) || $cents < 0) throw new RuntimeException('Amount overflow');
    return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
}

function rcPromoTotals($rows) {
    $orders = $rewards = 0;
    $start = $end = null;
    $seen = [];
    foreach ($rows as $row) {
        $order = trim((string)$row['order_id']);
        if ($order === '' || isset($seen[$order])) {
            throw new DomainException('存在空订单号或重复推广订单，请管理员核对明细', 409);
        }
        $seen[$order] = true;
        $orders += rcPromoCents($row['order_amount']);
        $rewards += rcPromoCents($row['reward_amount']);
        $day = $row['reward_date'];
        if ($start === null || $day < $start) $start = $day;
        if ($end === null || $day > $end) $end = $day;
    }
    return ['order_count'=>count($rows), 'start_date'=>$start, 'end_date'=>$end,
            'order_amount'=>rcPromoMoney($orders), 'reward_amount'=>rcPromoMoney($rewards)];
}

// 仅用于已实际打款确认。调用方负责开启事务、锁行及校验申请。
function rcPromoSettleLocked($db, $venueId, $operatorUid, $rows, $remark, $requestId = null) {
    $t = rcPromoTotals($rows);
    if (!$t['order_count']) throw new DomainException('没有可结算的推广订单', 409);
    $no = 'PRS' . date('YmdHis') . sprintf('%04d', $venueId) . random_int(1000, 9999);
    rcPromoQuery($db, "INSERT INTO venue_promotion_reward_settlements
        (settlement_no,promotion_venue_id,settlement_start_date,settlement_end_date,order_count,
         order_amount,reward_amount,settlement_status,operator_uid,settled_at,remark,created_at,updated_at)
        VALUES (?,?,?,?,?,?,?,'settled',?,NOW(),?,NOW(),NOW())",
        [$no,$venueId,$t['start_date'],$t['end_date'],$t['order_count'],$t['order_amount'],
         $t['reward_amount'],$operatorUid,$remark], 1);
    $batch = (int)rcPromoQuery($db, 'SELECT LAST_INSERT_ID() AS id')[0]['id'];
    if (!$batch) throw new RuntimeException('Missing settlement id');

    // 仅写回已锁定的确切 ID，绝不按整段日期扫入申请之后产生的新收益。
    foreach (array_chunk(array_column($rows, 'id'), 400) as $ids) {
        $holders = implode(',', array_fill(0, count($ids), '?'));
        $params = [$batch, $operatorUid, $remark, $remark, $venueId];
        $match = 'i.log_id IS NULL';
        if ($requestId !== null) {
            $match = 'i.withdrawal_id=?';
            $params[] = $requestId;
        }
        rcPromoQuery($db, "UPDATE venue_promotion_reward_logs l
            LEFT JOIN rc_promo_withdrawal_items i ON i.log_id=l.id AND i.active=1
            SET l.reward_status='settled',l.settlement_batch_id=?,l.settled_at=NOW(),
                l.operator_uid=?,l.remark=CASE WHEN ?='' THEN l.remark ELSE ? END
            WHERE l.promotion_venue_id=? AND l.reward_status='pending'
              AND {$match} AND l.id IN ({$holders})", array_merge($params, $ids), count($ids));
    }
    return $t + ['batch_id'=>$batch, 'settlement_no'=>$no, 'venue_id'=>$venueId];
}

// 全平台统一门槛。新申请保持共享锁直到提交，修改门槛取写锁，旧申请不受影响。
function rcPromoThreshold($db, $mode = 'read') {
    $suffix = ['read'=>'', 'apply'=>' LOCK IN SHARE MODE', 'edit'=>' FOR UPDATE'][$mode];
    try {
        $r = rcPromoQuery($db, 'SELECT threshold_amount,revision,updated_by,updated_at
            FROM rc_promo_withdrawal_settings WHERE id=1' . $suffix);
    } catch (Throwable $e) {
        error_log('RC promotion threshold unavailable: ' . $e->getMessage());
        $r = [];
    }
    if (count($r) !== 1 || (int)$r[0]['revision'] < 1 ||
        !preg_match('/^(?:0|[1-9][0-9]{0,8})\.[0-9]{2}$/D', (string)$r[0]['threshold_amount'])) {
        if ($mode === 'read') return null;
        throw new DomainException('未能读取推广提现门槛，暂时不能提交。请管理员检查配置表', 503);
    }
    return [
        'threshold'=>(string)$r[0]['threshold_amount'], 'revision'=>(int)$r[0]['revision'],
        'updated_by'=>(string)$r[0]['updated_by'], 'updated_at'=>$r[0]['updated_at']
    ];
}

function rcPromoThresholdRule($amount, $setting) {
    if (!$setting) {
        return ['threshold'=>null, 'threshold_met'=>false,
            'threshold_hint'=>'暂时无法读取推广提现门槛，请稍后刷新或联系管理员。'];
    }
    $threshold = $setting['threshold'];
    $cents = rcPromoCents($amount);
    // 包含门槛本身。配置为零时，仍至少需要一分钱的收益。
    $minimum = max(1, rcPromoCents($threshold));
    $met = $cents >= $minimum;
    $hint = $threshold === '0.00' ? '有正收益即可申请。' : "未申请收益满 {$threshold} 元即可申请。";
    if (!$met && $cents > 0) {
        $hint .= '还差 ' . rcPromoMoney($minimum - $cents) . ' 元即可提现。';
    }
    return ['threshold'=>$threshold, 'threshold_met'=>$met, 'threshold_hint'=>$hint];
}
