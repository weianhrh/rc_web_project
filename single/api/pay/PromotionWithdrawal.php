<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../promotion/PromotionLedger.php';

date_default_timezone_set('Asia/Shanghai');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function rcPwSetting($db, $user, $input, $save) {
    $current = rcPromoThreshold($db, $save ? 'edit' : 'read');
    if (!$current) throw new DomainException('门槛设置未就绪，请检查是否已执行 03_threshold_RC.sql', 503);
    if (!$save) return $current;
    $raw = $input['threshold'] ?? null;
    if (!is_string($raw) || !preg_match('/^(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,2}))?$/D', $raw, $m)) {
        throw new DomainException('请输入 0 至 999999999.99 元，最多两位小数', 400);
    }
    $value = $m[1] . '.' . str_pad($m[2] ?? '', 2, '0');
    if (($input['expected_revision'] ?? null) !== $current['revision']) {
        throw new DomainException('其他管理员已修改门槛，请重新读取后再保存', 409);
    }
    if ($value === $current['threshold']) return $current;
    rcPromoQuery($db, 'UPDATE rc_promo_withdrawal_settings
        SET threshold_amount=?,revision=revision+1,updated_by_id=?,updated_by=?,updated_at=NOW()
        WHERE id=1 AND revision=?', [$value,$user['id'],$user['username'],$current['revision']], 1);
    return rcPromoThreshold($db, 'edit');
}

function rcPwVenue($db, $user, $lock) {
    if ((int)$user['role_id'] !== 3) throw new DomainException('仅加盟商可以申请推广提现', 403);
    $venue = (int)($user['venue_id'] ?? 0);
    $suffix = $lock ? ' FOR UPDATE' : '';
    if (!empty($user['is_mcn'])) {
        if (($_COOKIE['venue_scope'] ?? 'all') !== 'single') {
            throw new DomainException('请先切换到具体场地，再申请推广提现', 1010);
        }
        $selected = (string)($_COOKIE['selected_venue_id'] ?? $venue);
        if ($selected !== (string)$venue || !rcPromoQuery($db,
            "SELECT venue_id FROM mcn_venues WHERE mcn_id=? AND venue_id=? AND status=1" . $suffix,
            [(int)$user['mcn_id'], $venue])) {
            throw new DomainException('当前场地授权已变更，请刷新工作台', 1010);
        }
    }
    $rows = rcPromoQuery($db, 'SELECT id,venue_name FROM venues WHERE id=?' . $suffix, [$venue]);
    if ($venue <= 0 || count($rows) !== 1) throw new DomainException('请先绑定有效场地', 1010);
    return $rows[0];
}

function rcPwList($db, $venueId, $status = 'all') {
    $args = [];
    $filter = '1=1';
    $account = '';
    if ($venueId !== null) {
        $filter = 'w.venue_id=?';
        $args[] = $venueId;
    } else {
        $account = ',w.account_type,w.account_name,w.bank_name,w.withdrawal_account';
        if ($status === 'open') {
            $filter = "w.status IN ('pending','approved')";
        } elseif (in_array($status, ['pending','approved','paid','rejected'], true)) {
            $filter = 'w.status=?';
            $args[] = $status;
        } elseif ($status !== 'all') {
            throw new DomainException('申请状态不正确', 400);
        }
    }
    return rcPromoQuery($db, "SELECT w.id,w.venue_id,v.venue_name,w.order_count,w.order_amount,
        w.reward_amount,w.actual_amount,w.start_date,w.end_date,w.status,w.remarks,w.created_at,
        w.reviewed_at,w.reviewer_name,w.rejected_name,w.rejected_at,w.reject_reason,
        w.paid_at,w.payer_name,w.settlement_batch_id,s.settlement_no {$account}
        FROM rc_promo_withdrawals w
        LEFT JOIN venues v ON v.id=w.venue_id
        LEFT JOIN venue_promotion_reward_settlements s ON s.id=w.settlement_batch_id
        WHERE {$filter} ORDER BY w.id DESC", $args);
}

function rcPwDetail($db, $user, $input) {
    $args = [rcPwId($input)];
    $where = 'id=?';
    if (!in_array((int)$user['role_id'], [1,2], true)) {
        $args[] = rcPwVenue($db, $user, false)['id'];
        $where .= ' AND venue_id=?';
    }
    $row = rcPromoQuery($db, "SELECT order_count FROM rc_promo_withdrawals WHERE {$where}", $args);
    if (!$row) throw new DomainException('找不到本场地的申请', 404);
    $total = (int)$row[0]['order_count'];
    $pages = max(1, (int)ceil($total/30));
    $page = max(1, min((int)($input['page'] ?? 1), $pages));
    $offset = ($page - 1) * 30;
    $list = rcPromoQuery($db, "SELECT order_id,reward_date,order_amount,reward_amount
        FROM rc_promo_withdrawal_items WHERE withdrawal_id=?
        ORDER BY reward_date,log_id LIMIT 30 OFFSET {$offset}", [$args[0]]);
    return compact('list','page','pages','total');
}

function rcPwId($input) {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) throw new DomainException('申请编号不正确', 400);
    return $id;
}

function rcPwPreviewOrApply($db, $user, $input, $apply) {
    $site = rcPwVenue($db, $user, $apply);
    $venueId = (int)$site['id'];
    if ($apply && (string)($input['venue_id'] ?? '') !== (string)$venueId) {
        throw new DomainException('场地已切换，请刷新后确认', 409);
    }
    $funds = rcPromoQuery($db, 'SELECT account_name,account_type,withdrawal_account,bank_name
        FROM venue_funds WHERE venue_id=?' . ($apply ? ' FOR UPDATE' : ''), [$venueId]);
    $acc = $funds[0] ?? [];
    $account = trim((string)($acc['withdrawal_account'] ?? ''));
    $name = trim((string)($acc['account_name'] ?? ''));
    $type = trim((string)($acc['account_type'] ?? ''));
    $bank = trim((string)($acc['bank_name'] ?? ''));
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
    $day = $now->modify('-1 day')->format('Y-m-d');
    $setting = rcPromoThreshold($db, $apply ? 'apply' : 'read');
    $rows = rcPromoAvailableRows($db, $venueId, $day, null, $apply);
    $totals = rcPromoTotals($rows);
    $amount = $totals['reward_amount'];
    $rule = rcPromoThresholdRule($amount, $setting);
    // 金额相同、订单集合不同或收款资料发生变化，也必须重新确认。
    $snapshot = hash('sha256', json_encode([$venueId,$name,$type,$account,$bank,$setting['revision'] ?? 0,$rows], JSON_THROW_ON_ERROR));
    $blocked = '';
    if (!$setting) {
        $blocked = $rule['threshold_hint'];
    } elseif (count($funds) !== 1 || $account === '' || $name === '' || $type === '') {
        $blocked = '请先核对并绑定唯一有效的收款账号';
    } elseif ($amount === '0.00') {
        $blocked = '暂无可提现的历史推广收益';
    } elseif (!$rule['threshold_met']) {
        $blocked = $rule['threshold_hint'];
    } elseif ((int)$now->format('N') === 3 && (int)$now->format('G') >= 18) {
        // 与 RC ApplyWithdrawal.php 的实际配置一致。
        $blocked = '每周三18:00至周四00:00（北京时间）暂停提现申请';
    }

    if (!$apply) {
        $held = rcPromoSource('held');
        $sums = rcPromoQuery($db, "SELECT
            (SELECT COALESCE(SUM(reward_amount),0) FROM {$held} h WHERE h.promotion_venue_id=?) AS held,
            (SELECT COALESCE(SUM(reward_amount),0) FROM venue_promotion_reward_logs
             WHERE promotion_venue_id=? AND reward_status='settled') AS paid", [$venueId,$venueId])[0];
        $masked = '';
        if ($account !== '') {
            $masked = '****';
            if (preg_match('/^.+(.{4})$/usD', $account, $last)) $masked .= $last[1];
        }
        return $rule + [
            'venue_id'=>$venueId, 'venue_name'=>$site['venue_name'], 'account_name'=>$name,
            'account_type'=>$type,'masked_account'=>$masked, 'blocked_reason'=>$blocked,
            'available_amount'=>$amount, 'available_count'=>$totals['order_count'],
            'start_date'=>$totals['start_date'], 'end_date'=>$totals['end_date'],
            'held_amount'=>rcPromoMoney(rcPromoCents($sums['held'])),
            'settled_amount'=>rcPromoMoney(rcPromoCents($sums['paid'])),
            'snapshot'=>$snapshot, 'request_key'=>bin2hex(random_bytes(16)),
            'list'=>rcPwList($db, $venueId)
        ];
    }

    if ($blocked !== '') throw new DomainException($blocked, 409);
    if (array_diff(array_keys($input), ['action','venue_id','expected_amount','request_key','snapshot']) || ($input['expected_amount'] ?? null) !== $amount ||
        ($input['snapshot'] ?? null) !== $snapshot) {
        throw new DomainException('须一次性提取全部可用收益。门槛、金额、明细或收款资料有变化，请刷新核对', 409);
    }
    $key = $input['request_key'] ?? null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        throw new DomainException('请刷新后重新确认', 400);
    }
    if (rcPromoQuery($db,'SELECT id FROM rc_promo_withdrawals WHERE request_key=? FOR UPDATE',[$key])) {
        throw new DomainException('该申请已提交，请刷新查看记录', 409);
    }

    rcPromoQuery($db, "INSERT INTO rc_promo_withdrawals
        (request_key,venue_id,applicant_id,account_name,account_type,withdrawal_account,bank_name,
         start_date,end_date,order_count,order_amount,reward_amount,actual_amount,remarks,status,created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'推广提现申请','pending',NOW())",
        [$key,$venueId,$user['id'],$name,$type,$account,$bank,$totals['start_date'],$totals['end_date'],
         $totals['order_count'],$totals['order_amount'],$amount,$amount], 1);
    $id = (int)rcPromoQuery($db, 'SELECT LAST_INSERT_ID() AS id')[0]['id'];
    if (!$id) throw new RuntimeException('Missing request id');
    foreach (array_chunk($rows, 250) as $chunk) {
        $groups = [];
        $args = [];
        foreach ($chunk as $row) {
            $groups[] = '(?,?,?,?,?,?,1)';
            array_push($args,$id,$row['id'],$row['order_id'],$row['reward_date'],$row['order_amount'],$row['reward_amount']);
        }
        rcPromoQuery($db, "INSERT INTO rc_promo_withdrawal_items
            (withdrawal_id,log_id,order_id,reward_date,order_amount,reward_amount,active) VALUES " .
            implode(',', $groups), $args, count($chunk));
    }
    return ['id'=>$id,'actual_amount'=>$amount,'order_count'=>count($rows)];
}

function rcPwDecide($db, $user, $input, $action) {
    $id = rcPwId($input);
    $w = rcPromoQuery($db, 'SELECT * FROM rc_promo_withdrawals WHERE id=? FOR UPDATE', [$id])[0] ?? null;
    if (!$w) throw new DomainException('找不到这笔推广申请', 404);
    $status = $w['status'];
    $allowed = ['approve'=>['pending'],'reject'=>['pending','approved'],'pay'=>['approved']];
    if (!in_array($status, $allowed[$action], true) || ($input['expected_status'] ?? null) !== $status ||
        $w['paid_at'] !== null || $w['settlement_batch_id'] !== null) {
        throw new DomainException('申请状态已变化或不允许此操作，请刷新核实', 409);
    }
    $amount = rcPromoMoney(rcPromoCents($w['actual_amount']));
    if ($amount !== ($input['expected_amount'] ?? '') || $amount === '0.00' ||
        $amount !== rcPromoMoney(rcPromoCents($w['reward_amount']))) {
        throw new DomainException('申请金额不一致，请核实', 409);
    }
    $admin = (int)$user['id'];
    $name = (string)$user['username'];
    $count = (int)$w['order_count'];
    if ($action === 'reject') {
        $reason = $input['reject_reason'] ?? '';
        $reason = is_string($reason) ? trim($reason) : '';
        if (!preg_match('/^.{1,200}$/usD', $reason)) throw new DomainException('驳回原因须为1至200字', 400);
        rcPromoQuery($db, 'UPDATE rc_promo_withdrawal_items SET active=NULL WHERE withdrawal_id=? AND active=1',
            [$id], $count);
        rcPromoQuery($db, "UPDATE rc_promo_withdrawals SET status='rejected',reject_reason=?,
            rejected_by=?,rejected_name=?,rejected_at=NOW() WHERE id=? AND status=?",
            [$reason,$admin,$name,$id,$status], 1);
        return ['id'=>$id, 'status'=>'rejected'];
    }

    $rows = rcPromoQuery($db, "SELECT l.id,l.order_id,l.reward_date,l.order_amount,l.reward_amount
        FROM rc_promo_withdrawal_items i
        JOIN venue_promotion_reward_logs l ON l.id=i.log_id
        WHERE i.withdrawal_id=? AND i.active=1 AND l.promotion_venue_id=? AND l.reward_status='pending'
          AND BINARY l.order_id=BINARY i.order_id AND l.reward_date=i.reward_date
          AND l.reward_amount=i.reward_amount AND l.order_amount=i.order_amount
        ORDER BY l.reward_date,l.id FOR UPDATE", [$id,$w['venue_id']]);
    $totals = rcPromoTotals($rows);
    if (count($rows) !== $count || $totals['reward_amount'] !== $amount ||
        $totals['order_amount'] !== rcPromoMoney(rcPromoCents($w['order_amount'])) ||
        $totals['start_date'] !== $w['start_date'] || $totals['end_date'] !== $w['end_date']) {
        throw new DomainException('原始明细与申请快照不一致，已停止处理。请核实订单及银行流水', 409);
    }
    if ($action === 'approve') {
        rcPromoQuery($db, "UPDATE rc_promo_withdrawals SET status='approved',reviewed_at=NOW(),
            reviewer_id=?,reviewer_name=? WHERE id=? AND status='pending'", [$admin,$name,$id], 1);
        return ['id'=>$id, 'status'=>'approved'];
    }

    $batch = rcPromoSettleLocked($db, (int)$w['venue_id'], (int)$user['uid'], $rows,
        '推广提现申请 TG' . $id, $id);
    rcPromoQuery($db, "UPDATE rc_promo_withdrawals SET status='paid',paid_at=NOW(),payer_id=?,
        payer_name=?,settlement_batch_id=? WHERE id=? AND status='approved' AND settlement_batch_id IS NULL",
        [$admin,$name,$batch['batch_id'],$id], 1);
    return ['id'=>$id,'status'=>'paid','settlement_no'=>$batch['settlement_no']];
}

$db = new Database();
$conn = $db->getConnection();
$started = false;
try {
    $token = $_COOKIE['session_token'] ?? '';
    $user = $token ? $db->getUserBySessionToken($token) : null;
    if (!$user || empty($user['id'])) throw new DomainException('请重新登录', 1001);
    $admin = in_array((int)$user['role_id'], [1,2], true);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'POST') {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest' ||
            stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0 ||
            (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin')) {
            throw new DomainException('请从本站页面操作', 403);
        }
        $input = json_decode(file_get_contents('php://input'), true);
        $actions = ['apply','approve','reject','pay','set_threshold'];
    } elseif ($method === 'GET') {
        $input = $_GET;
        $actions = ['preview','queue','detail','threshold'];
    } else throw new DomainException('请求方式不正确', 405);
    $action = $input['action'] ?? '';
    if (!in_array($action, $actions, true)) throw new DomainException('操作类型不正确', 400);
    if (in_array($action, ['queue','approve','reject','pay','threshold','set_threshold'], true) && !$admin) {
        throw new DomainException('仅管理员可审批推广提现', 403);
    }
    if ($method === 'POST') rcPromoCheckTables($db);
    if ($action === 'preview' && !$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')) {
        throw new RuntimeException('Cannot start consistent read');
    }
    if (!$conn->begin_transaction()) throw new RuntimeException('Transaction failed');
    $started = true;
    if ($action === 'preview' || $action === 'apply') {
        $data = rcPwPreviewOrApply($db, $user, $input, $action === 'apply');
    } elseif ($action === 'threshold' || $action === 'set_threshold') {
        $data = rcPwSetting($db, $user, $input, $action === 'set_threshold');
    } elseif ($action === 'queue') {
        $data = ['list'=>rcPwList($db, null, $input['status'] ?? 'open')];
    } elseif ($action === 'detail') {
        $data = rcPwDetail($db, $user, $input);
    } else {
        $data = rcPwDecide($db, $user, $input, $action);
    }
    if (!$conn->commit()) throw new RuntimeException('Commit failed');
    $started = false;
    $result = ['code'=>200,'msg'=>'ok','data'=>$data];
} catch (Throwable $e) {
    if ($started) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
    }
    if ($e instanceof DomainException) {
        $result = ['code'=>$e->getCode(),'msg'=>$e->getMessage(),'data'=>[]];
    } else {
        error_log('RC promotion withdrawal: '.$e->getMessage());
        $result = ['code'=>500,'msg'=>'操作未确认，请刷新核对申请记录。已转账请勿重复付款','data'=>[]];
    }
}
$db->close();
echo json_encode($result, JSON_UNESCAPED_UNICODE);
