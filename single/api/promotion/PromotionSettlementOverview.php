<?php
// 管理员只读报表。按收益归属日查询，状态取同一次数据库快照。
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/PromotionLedger.php';
date_default_timezone_set('Asia/Shanghai');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function rcSoDate($key, $through) {
    $day = $_GET[$key] ?? '';
    if ($day === '') return '';
    if (!is_string($day) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $day, $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $day > $through) {
        throw new DomainException('收益日期须为有效日期，最晚可选 ' . $through, 400);
    }
    return $day;
}

function rcSoPositiveInt($value) {
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)) {
        throw new DomainException('场地 ID 或页码不正确', 400);
    }
    return (int)$value;
}

// 已结算优先按原明细认定，兼容旧的线下补录。驳回的关联 active 为 NULL，不能重复计数。
function rcSoSource($from, $to, $venueId = null) {
    $where = "l.reward_status IN ('pending','settled') AND l.reward_date <= ?";
    $args = [$to];
    if ($from !== '') {
        $where .= ' AND l.reward_date >= ?';
        $args[] = $from;
    }
    if ($venueId !== null) {
        $where .= ' AND l.promotion_venue_id = ?';
        $args[] = $venueId;
    }
    $sql = "(SELECT l.id,l.promotion_venue_id AS venue_id,l.reward_date,l.order_id,l.consumer_venue_id,
                l.order_amount,l.reward_amount,l.settlement_batch_id,l.settled_at,w.id AS request_id,
                CASE WHEN l.reward_status='settled' THEN 'settled'
                     WHEN i.log_id IS NULL THEN 'available'
                     WHEN w.status='pending' THEN 'review'
                     WHEN w.status='approved' THEN 'approved'
                     ELSE 'unmatched' END AS stage
            FROM venue_promotion_reward_logs l
            LEFT JOIN rc_promo_withdrawal_items i ON i.log_id=l.id AND i.active=1
            LEFT JOIN rc_promo_withdrawals w ON w.id=i.withdrawal_id AND w.venue_id=l.promotion_venue_id
            WHERE {$where}) r";
    return [$sql, $args];
}

function rcSoSummary($db, $start, $end, $through) {
    $setting = rcPromoThreshold($db);
    [$source, $args] = rcSoSource($start, $end);
    $rows = rcPromoQuery($db, "SELECT a.*, v.venue_name FROM (
        SELECT r.venue_id, COUNT(*) AS order_count,
           SUM(r.order_amount) AS order_amount, SUM(r.reward_amount) AS reward_amount,
           SUM(CASE WHEN r.stage='available' THEN r.reward_amount ELSE 0 END) AS available,
           SUM(CASE WHEN r.stage='review' THEN r.reward_amount ELSE 0 END) AS review,
           SUM(CASE WHEN r.stage='approved' THEN r.reward_amount ELSE 0 END) AS approved,
           SUM(CASE WHEN r.stage='settled' THEN r.reward_amount ELSE 0 END) AS settled,
           SUM(CASE WHEN r.stage!='settled' THEN r.reward_amount ELSE 0 END) AS unsettled,
           SUM(CASE WHEN r.stage='unmatched' THEN 1 ELSE 0 END) AS unmatched_count,
           MAX(CASE WHEN r.stage='settled' THEN r.settled_at END) AS last_settled_at
        FROM {$source} GROUP BY r.venue_id
    ) a LEFT JOIN venues v ON v.id=a.venue_id
    ORDER BY a.unsettled DESC,a.venue_id ASC", $args);
    // 账期筛选只改变结算统计，门槛仍使用该场地所有历史未申请收益。
    $restricted = $start !== '' || $end !== $through;
    $history = [];
    if ($restricted && $rows) {
        $available = rcPromoSource('pending');
        foreach (rcPromoQuery($db, "SELECT promotion_venue_id,SUM(reward_amount) AS amount
                FROM {$available} p WHERE reward_date<=? GROUP BY promotion_venue_id", [$through]) as $h) {
            $history[$h['promotion_venue_id']] = rcPromoMoney(rcPromoCents($h['amount']));
        }
    }
    $list = [];
    foreach ($rows as $r) {
        if ((int)$r['unmatched_count'] > 0) {
            throw new DomainException('场地 ' . (int)$r['venue_id'] . ' 的推广申请与收益明细状态不一致，请先核对。', 409);
        }
        unset($r['unmatched_count']);
        $r['venue_id'] = (int)$r['venue_id'];
        $r['venue_name'] = (string)($r['venue_name'] ?? '');
        $r['order_count'] = (int)$r['order_count'];
        foreach (['order_amount','reward_amount','available','review','approved','settled','unsettled'] as $k) {
            $r[$k] = rcPromoMoney(rcPromoCents($r[$k]));
        }
        $r['history_available'] = $restricted ? ($history[$r['venue_id']] ?? '0.00') : $r['available'];
        $r['threshold_met'] = $setting ? rcPromoThresholdRule($r['history_available'], $setting)['threshold_met'] : null;
        $list[] = $r;
    }
    return ['threshold'=>$setting['threshold'] ?? null, 'list'=>$list];
}

function rcSoDetail($db, $start, $end) {
    $venueId = rcSoPositiveInt($_GET['venue_id'] ?? null);
    $page = rcSoPositiveInt($_GET['page'] ?? 1);
    $state = $_GET['state'] ?? 'all';
    if (!in_array($state, ['all','available','review','approved','settled','unsettled'], true) || $page > 10000000) {
        throw new DomainException('明细状态或页码不正确', 400);
    }
    [$source, $args] = rcSoSource($start, $end, $venueId);
    $where = '';
    if ($state === 'unsettled') {
        $where = "WHERE r.stage<>'settled'";
    } elseif ($state !== 'all') {
        $where = 'WHERE r.stage=?';
        $args[] = $state;
    }
    $summary = rcPromoQuery($db, "SELECT COUNT(*) AS n,COALESCE(SUM(r.reward_amount),0) AS amount
                          FROM {$source} {$where}", $args)[0];
    $offset = ($page - 1) * 30;
    $rows = rcPromoQuery($db, "SELECT r.reward_date, r.order_id, r.consumer_venue_id, c.venue_name AS consumer_name,
                  r.order_amount, r.reward_amount, r.stage AS state, r.request_id, b.settlement_no, r.settled_at
              FROM {$source}
              LEFT JOIN venues c ON c.id=r.consumer_venue_id
              LEFT JOIN venue_promotion_reward_settlements b ON b.id=r.settlement_batch_id AND b.promotion_venue_id=r.venue_id
              {$where} ORDER BY r.reward_date DESC, r.id DESC LIMIT 30 OFFSET {$offset}", $args);
    $list = [];
    foreach ($rows as $r) {
        foreach (['order_id','consumer_name','request_id','settlement_no','settled_at'] as $k) {
            $r[$k] = (string)($r[$k] ?? '');
        }
        foreach (['order_amount','reward_amount'] as $k) {
            $r[$k] = rcPromoMoney(rcPromoCents($r[$k]));
        }
        $list[] = $r;
    }
    return ['total'=>(int)$summary['n'], 'reward_amount'=>rcPromoMoney(rcPromoCents($summary['amount'])),
            'page'=>$page, 'page_size'=>30, 'list'=>$list];
}

$db = new Database();
$conn = $db->getConnection();
$started = false;
try {
    $token = $_COOKIE['session_token'] ?? '';
    $user = is_string($token) && $token !== '' ? $db->getUserBySessionToken($token) : null;
    if (!$user || empty($user['id'])) throw new DomainException('请重新登录后台', 1001);
    if (!in_array((int)($user['role_id'] ?? 0), [1, 2], true)) {
        throw new DomainException('仅管理员可查看推广结算一览表', 403);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') throw new DomainException('一览表仅提供查询', 405);
    $action = $_GET['action'] ?? 'summary';
    if (!in_array($action, ['summary','detail'], true)) throw new DomainException('查询类型不正确', 400);
    $through = (new DateTimeImmutable('yesterday'))->format('Y-m-d');
    $start = rcSoDate('start_date', $through);
    $end = rcSoDate('end_date', $through);
    if ($end === '') $end = $through;
    if ($start !== '' && $start > $end) throw new DomainException('开始日期不能晚于结束日期', 400);
    if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$conn->begin_transaction()) {
        throw new RuntimeException('Could not start overview transaction');
    }
    $started = true;
    $data = $action === 'detail' ? rcSoDetail($db, $start, $end) : rcSoSummary($db, $start, $end, $through);
    $data += ['through_date'=>$through, 'start_date'=>$start, 'end_date'=>$end, 'as_of'=>date('Y-m-d H:i:s')];
    if (!$conn->commit()) throw new RuntimeException('Could not finish overview transaction');
    $started = false;
    $out = ['code'=>200,'msg'=>'ok','data'=>$data];
} catch (Throwable $e) {
    if ($started) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
    }
    if ($e instanceof DomainException) {
        $out = ['code'=>$e->getCode(), 'msg'=>$e->getMessage(), 'data'=>[]];
    } else {
        error_log('RC promotion overview: ' . $e->getMessage());
        $out = ['code'=>500, 'msg'=>'推广结算查询失败，请稍后重试或检查推广提现表是否已安装', 'data'=>[]];
    }
}
$db->close();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
