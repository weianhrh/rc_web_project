<?php
ini_set('display_errors','0');
require_once __DIR__.'/../Database.php';
header('Cache-Control: private, no-store');

header('Content-Type: application/json; charset=utf-8');

function respond($code, $msg, $data = []) {
    echo json_encode([
        'code' => $code,
        'msg' => $msg,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 只有已登记的原订单进入账单。金额取冲正登记快照，实际抵扣取本场地资金流水。
// 明细不跟随下方流水的分页和日期条件，否则尚未扣款的订单会消失。
function rcBillDetails($conn, int $venue): array {
    $details = ['status'=>'ok', 'venue_id'=>$venue, 'rows'=>[]];
    $bills = rc165295Q($conn, 'SELECT venue_id,bill_id,bill_date,order_id,original_fund_id,created_at,
           gross,promo,net,old_net,immediate,deferred,remaining
        FROM rc_bill_fix_165295 WHERE venue_id=? ORDER BY bill_date,bill_id', [$venue]);
    if (!$bills) return $details;

    // 本批共 10 单。订单号作为绑定参数，保留订单表索引，避免两表排序规则冲突。
    rc165295Check(count($bills)<=10, '登记异常');
    $marks = implode(',', array_fill(0, count($bills), '?'));
    $orders = rc165295Q($conn, "SELECT order_id,start_time,end_time
        FROM orders WHERE reservation_id=? AND uid=165295 AND order_id IN ($marks)",
        array_merge([$venue], array_column($bills,'order_id')));
    $times = [];
    foreach ($orders as $order) $times[$order['order_id']][] = $order;

    $changes = rc165295Q($conn, "SELECT id,source_id,change_date,change_amount,balance_after_change,change_reason,remarks
        FROM fund_changes WHERE venue_id=? AND change_type='revenue' AND source_type='存在问题订单'
          AND source_id IN ($marks) AND remarks LIKE 'RC165295 / %' ORDER BY id",
        array_merge([$venue], array_column($bills,'bill_id')));
    $byBill = [];
    foreach ($changes as $change) $byBill[(int)$change['source_id']][] = $change;

    foreach ($bills as $b) {
        $bill = (int)$b['bill_id'];
        $oid = $b['order_id'];
        rc165295Check($venue === (int)$b['venue_id'] && $bill>0 && preg_match('/^A'.$venue.'_[0-9]+_[0-9]+$/D', $oid), '场地或原订单不符');
        $t = $times[$oid] ?? [];
        $time = count($t)===1 && substr((string)$t[0]['end_time'],0,10)===$b['bill_date'] ? $t[0] : [];
        $gross = rc165295Cents($b['gross']);
        $promo = rc165295Cents($b['promo']);
        $net = rc165295Cents($b['net']);
        $old = rc165295Cents($b['old_net']);
        $immediate = rc165295Cents($b['immediate']);
        $deferred = rc165295Cents($b['deferred']);
        $pending = rc165295Cents($b['remaining']);
        $uncredited = $b['original_fund_id']===null ? $net : 0;
        $ok = $gross-$promo===$net && $net>0 && $old>=$net && $deferred>=$pending
            && $immediate+$deferred+$uncredited===$net;

        $paid = $first = 0;
        $events = [];
        foreach ($byBill[$bill] ?? [] as $e) {
            $remark = (string)$e['remarks'];
            $reason = $e['change_reason'];
            $id = null;
            // 提现单号来自旧接口的固定格式备注。核实原日账及原单号后才关联。
            if ($reason==='异常订单提现抵扣'
                && preg_match('~^RC165295 / 提现单 ([1-9][0-9]*) / 原日账 '.$bill.' / '.$oid.' / ~D', $remark, $m)) {
                $kind = 'withdraw';
                $id = (int)$m[1];
            } elseif ($reason==='异常订单收益冲正' && $remark==="RC165295 / $oid / 原日账 $bill / 首次冲正") {
                $kind = 'immediate';
            } elseif ($reason==='异常订单收益抵扣'
                && preg_match('~^RC165295 / '.$oid.' / 原日账 '.$bill.' / 本次核对 [1-9][0-9]*$~D', $remark)) {
                $kind = 'credit';
            } else {
                $ok = false;
                continue;
            }
            $raw = (string)$e['change_amount'];
            if (substr($raw,0,1)!=='-') { $ok=false; continue; }
            $amount = rc165295Cents(substr($raw,1));
            $after = rc165295Cents((string)$e['balance_after_change']);
            if ($amount<=0) { $ok=false; continue; }
            $paid += $amount;
            if ($kind==='immediate') $first += $amount;
            $events[] = [
                'id'=>(int)$e['id'], 'time'=>$e['change_date'], 'kind'=>$kind,
                'withdrawal_id'=>$id, 'amount'=>rc165295Money($amount),
                'before'=>rc165295Money($after+$amount), 'after'=>rc165295Money($after)
            ];
        }
        if (!$ok || $first!==$immediate || $paid+$pending+$uncredited!==$net) {
            $state = 'review';
        } elseif ($uncredited>0) {
            $state = 'uncredited';
        } else {
            $state = $pending===0 ? 'cleared' : ($paid>0 ? 'partial' : 'pending');
        }
        $details['rows'][] = [
            'venue_id'=>$venue, 'bill_id'=>$bill, 'bill_date'=>$b['bill_date'], 'order_id'=>$oid,
            'start_time'=>$time['start_time']??null, 'end_time'=>$time['end_time']??null,
            'registered_at'=>$b['created_at'], 'state'=>$state,
            'gross'=>rc165295Money($gross), 'promo'=>rc165295Money($promo), 'net'=>rc165295Money($net),
            'old_net'=>rc165295Money($old), 'new_net'=>$ok ? rc165295Money($old-$net) : null,
            'paid'=>$state==='review'?null:rc165295Money($paid),
            'pending'=>$state==='review'?null:rc165295Money($pending),
            'uncredited'=>$state==='review'?null:rc165295Money($uncredited),
            'events'=>$state==='review'?[]:$events
        ];
    }
    return $details;
}

$database = new Database();

try {
    $session_token = $_COOKIE['session_token'] ?? null;
    if (!$session_token) {
        respond(1001, '用户未登录或会话已过期');
    }

    $user = $database->getUserBySessionToken($session_token);
    if (!$user || empty($user['role_id'])) {
        respond(1001, '用户未登录或无权访问');
    }

    $venue_id = $user['venue_id'] ?? null;
    if (!is_scalar($venue_id) || !preg_match('/^[1-9][0-9]*$/D',(string)$venue_id)) {
        respond(1002, '当前账号未绑定场地，无法查看流水');
    }

    $page = max(1, (int)($_GET['page'] ?? 1));
    $page_size = (int)($_GET['page_size'] ?? 20);
    $page_size = min(100, max(10, $page_size));
    $offset = ($page - 1) * $page_size;

    $change_type = $_GET['change_type'] ?? '';
    $start_date = $_GET['start_date'] ?? '';
    $end_date = $_GET['end_date'] ?? '';
    $abnormal = $_GET['abnormal'] ?? '';
    $problem_source_sql = "CONVERT(UNHEX('E5AD98E59CA8E997AEE9A298E8AEA2E58D95') USING utf8mb4)";

    // 普通流水延用原有查询。异常视图用一个只读快照读取原单、登记、抵扣流水。
    $snapshot = null;
    if ($abnormal === '1') {
        $snapshot = $database->getConnection();
        if (!$snapshot->set_charset('utf8mb4') || !$snapshot->begin_transaction(MYSQLI_TRANS_START_READ_ONLY)) {
            throw new RuntimeException('snapshot');
        }
    }
    $where = ['venue_id = ?'];
    $params = [$venue_id];

    if (in_array($change_type, ['revenue', 'withdrawal'], true)) {
        $where[] = 'change_type = ?';
        $params[] = $change_type;
    }

    if ($abnormal === '1') {
        $where[] = "source_type = {$problem_source_sql}";
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
        $where[] = 'change_date >= ?';
        $params[] = $start_date . ' 00:00:00';
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
        $where[] = 'change_date <= ?';
        $params[] = $end_date . ' 23:59:59';
    }

    $where_sql = implode(' AND ', $where);

    $count_sql = "SELECT COUNT(*) AS total FROM fund_changes WHERE {$where_sql}";
    $count_result = $database->query($count_sql, $params);
    if ($count_result === false) {
        respond(500, '查询流水总数失败');
    }
    $total = (int)($count_result[0]['total'] ?? 0);

    $summary_sql = "
        SELECT
            COALESCE(SUM(CASE WHEN change_type = 'revenue' THEN change_amount ELSE 0 END), 0) AS revenue_total,
            COALESCE(SUM(CASE WHEN change_type = 'withdrawal' THEN change_amount ELSE 0 END), 0) AS withdrawal_total,
            COALESCE(SUM(CASE WHEN source_type = {$problem_source_sql} THEN 1 ELSE 0 END), 0) AS abnormal_total,
            COALESCE(SUM(CASE WHEN source_type = {$problem_source_sql} AND change_type='revenue' AND change_amount<0 THEN -change_amount ELSE 0 END),0) AS abnormal_deducted
        FROM fund_changes
        WHERE {$where_sql}
    ";
    $summary_result = $database->query($summary_sql, $params);
    if ($summary_result === false) {
        respond(500, '查询流水汇总失败');
    }

    $rows_sql = "
        SELECT
            id,
            venue_id,
            change_type,
            change_amount,
            balance_after_change,
            change_date,
            change_reason,
            operator_id,
            remarks,
            revenue_date,
            source_type,
            source_id
        FROM fund_changes
        WHERE {$where_sql}
        ORDER BY change_date DESC, id DESC
        LIMIT {$page_size} OFFSET {$offset}
    ";
    $rows = $database->query($rows_sql, $params);
    if ($rows === false) {
        respond(500, '查询流水列表失败');
    }

    // 资金流水的内部批次前缀与操作员标识不作为加盟商的展示字段。
    foreach ($rows as &$row) {
        if ($row['source_type']==='存在问题订单' && strpos((string)$row['remarks'],'RC165295 / ')===0) {
            $row['is_bill_adjustment'] = true;
            $row['remarks'] = substr($row['remarks'],strlen('RC165295 / '));
            unset($row['operator_id']);
        }
    }
    unset($row);

    $data = [
        'venue_id' => (int)$venue_id,
        'page' => $page,
        'page_size' => $page_size,
        'total' => $total,
        'summary' => [
            'revenue_total' => $summary_result[0]['revenue_total'] ?? '0.00',
            'withdrawal_total' => $summary_result[0]['withdrawal_total'] ?? '0.00',
            'abnormal_deducted' => $summary_result[0]['abnormal_deducted'] ?? '0.00',
            'abnormal_total' => (int)($summary_result[0]['abnormal_total'] ?? 0),
        ],
        'rows' => $rows,
    ];
    if ($snapshot) {
        try {
            require_once __DIR__.'/RC165295Credit.php';
            $data['bill_details'] = rcBillDetails($snapshot,(int)$venue_id);
        } catch (Throwable $e) {
            // 加载失败和正常空账单区分展示，不能将失败误报成 0 元。
            error_log('RC_BILL_DETAIL '.get_class($e).' line='.$e->getLine());
            $data['bill_details'] = ['status'=>'error','rows'=>[]];
        } finally {
            $snapshot->rollback();
        }
    }
    respond(0, 'success', $data);
} catch (Throwable $e) {
    error_log('GetVenueFundChanges error: ' . $e->getMessage());
    respond(500, '服务器异常');
} finally {
    $database->close();
}
