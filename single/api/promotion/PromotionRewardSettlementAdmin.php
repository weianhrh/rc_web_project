<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/PromotionLedger.php';
date_default_timezone_set('Asia/Shanghai');
header('Cache-Control: no-store');

header('Content-Type: application/json; charset=utf-8');

function jsonOut($code, $msg, $data = []) {
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function isValidDateYmd($value) {
    return is_string($value) && (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
}

function bodyParams() {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (is_array($json)) {
        return $json;
    }
    return $_POST;
}

function rewardRatePercent($amount, $reward) {
    $amount = (float)$amount;
    if ($amount <= 0) {
        return 0.0;
    }
    return round(((float)$reward / $amount) * 100, 2);
}

function normalizeIds($value) {
    if (!is_array($value)) {
        $value = [$value];
    }
    $ids = [];
    foreach ($value as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    return array_values(array_unique($ids));
}

function buildLogList($rows) {
    $list = [];
    foreach ($rows as $row) {
        $orderAmount = (float)($row['order_amount'] ?? 0);
        $rewardAmount = (float)($row['reward_amount'] ?? 0);
        $list[] = [
            'id' => (int)$row['id'],
            'order_id' => (string)$row['order_id'],
            'reward_date' => (string)$row['reward_date'],
            'promotion_venue_id' => (int)$row['promotion_venue_id'],
            'promotion_venue_name' => (string)($row['promotion_venue_name'] ?? ''),
            'consumer_venue_id' => (int)$row['consumer_venue_id'],
            'consumer_venue_name' => (string)($row['consumer_venue_name'] ?? ''),
            'invitee_uid' => (int)$row['invitee_uid'],
            'invitee_nickname' => (string)($row['invitee_nickname'] ?? ''),
            'invite_code' => (string)$row['invite_code'],
            'order_amount' => number_format($orderAmount, 2, '.', ''),
            'reward_amount' => number_format($rewardAmount, 2, '.', ''),
            'reward_rate_percent' => rewardRatePercent($orderAmount, $rewardAmount),
            'reward_status' => (string)$row['reward_status'],
            'settlement_batch_id' => (string)($row['settlement_batch_id'] ?? ''),
            'generated_at' => (string)$row['generated_at'],
            'settled_at' => (string)($row['settled_at'] ?? ''),
            'cancelled_at' => (string)($row['cancelled_at'] ?? ''),
            'remark' => (string)($row['remark'] ?? ''),
        ];
    }
    return $list;
}

$database = new Database();
$conn = $database->getConnection();
$transactionStarted = false;

try {
    $sessionToken = $_COOKIE['session_token'] ?? null;
    if (!$sessionToken) {
        jsonOut(1001, '用户未登录或会话已过期');
    }

    $user = $database->getUserBySessionToken($sessionToken);
    if (!$user || empty($user['role_id'])) {
        jsonOut(1001, '用户未登录或无权访问');
    }

    $roleId = (int)$user['role_id'];
    if (!in_array($roleId, [1, 2], true)) {
        jsonOut(1002, '当前账号无推广收益结算管理权限');
    }

    $operatorUid = (int)($user['uid'] ?? 0);
    $action = $_GET['action'] ?? $_POST['action'] ?? 'summary';
    $params = bodyParams();
    if (!empty($params['action'])) {
        $action = $params['action'];
    }

    $available = rcPromoSource('pending');
    if (in_array($action, ['create_settlement','mark_exception'], true)) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
            ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest' ||
            (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin')) {
            jsonOut(403, '请从后台页面操作');
        }
        rcPromoCheckTables($database);
    }

    if ($action === 'summary') {
        $startDate = trim($_GET['start_date'] ?? '');
        $endDate = trim($_GET['end_date'] ?? '');
        $venueId = (int)($_GET['venue_id'] ?? 0);

        $where = "vpr.reward_status = 'pending'";
        $bind = [];
        if ($startDate !== '') {
            if (!isValidDateYmd($startDate)) {
                jsonOut(400, '开始日期格式不正确');
            }
            $where .= " AND vpr.reward_date >= ?";
            $bind[] = $startDate;
        }
        if ($endDate !== '') {
            if (!isValidDateYmd($endDate)) {
                jsonOut(400, '结束日期格式不正确');
            }
            $where .= " AND vpr.reward_date <= ?";
            $bind[] = $endDate;
        }
        if ($venueId > 0) {
            $where .= " AND vpr.promotion_venue_id = ?";
            $bind[] = $venueId;
        }

        $summaryRows = $database->query(
            "SELECT
                vpr.promotion_venue_id,
                pv.venue_name AS promotion_venue_name,
                COUNT(*) AS order_count,
                COUNT(DISTINCT vpr.invitee_uid) AS invitee_count,
                MAX(vpr.id) AS last_log_id,
                MIN(vpr.reward_date) AS start_date,
                MAX(vpr.reward_date) AS end_date,
                ROUND(COALESCE(SUM(vpr.order_amount), 0), 2) AS order_amount,
                ROUND(COALESCE(SUM(vpr.reward_amount), 0), 2) AS reward_amount
             FROM {$available} vpr
             LEFT JOIN venues pv ON pv.id = vpr.promotion_venue_id
             WHERE {$where}
             GROUP BY vpr.promotion_venue_id, pv.venue_name
             ORDER BY reward_amount DESC, order_count DESC
             LIMIT 500",
            $bind
        );
        if ($summaryRows === false) {
            jsonOut(500, '待结算汇总查询失败');
        }

        $totalRows = $database->query(
            "SELECT
                COUNT(*) AS order_count,
                COUNT(DISTINCT promotion_venue_id) AS venue_count,
                ROUND(COALESCE(SUM(order_amount), 0), 2) AS order_amount,
                ROUND(COALESCE(SUM(reward_amount), 0), 2) AS reward_amount
             FROM {$available} vpr
             WHERE {$where}",
            $bind
        );
        if ($totalRows === false || count($totalRows) === 0) {
            jsonOut(500, '待结算总览查询失败');
        }

        jsonOut(200, 'ok', [
            'summary' => [
                'venue_count' => (int)$totalRows[0]['venue_count'],
                'order_count' => (int)$totalRows[0]['order_count'],
                'order_amount' => (string)$totalRows[0]['order_amount'],
                'reward_amount' => (string)$totalRows[0]['reward_amount'],
            ],
            'list' => $summaryRows,
        ]);
    }

    if ($action === 'pending_detail') {
        $venueId = (int)($_GET['venue_id'] ?? 0);
        $startDate = trim($_GET['start_date'] ?? '');
        $endDate = trim($_GET['end_date'] ?? '');
        if ($venueId <= 0) {
            jsonOut(400, '缺少场地ID');
        }

        $where = "vpr.reward_status = 'pending' AND vpr.promotion_venue_id = ?";
        $bind = [$venueId];
        if ($startDate !== '') {
            if (!isValidDateYmd($startDate)) {
                jsonOut(400, '开始日期格式不正确');
            }
            $where .= " AND vpr.reward_date >= ?";
            $bind[] = $startDate;
        }
        if ($endDate !== '') {
            if (!isValidDateYmd($endDate)) {
                jsonOut(400, '结束日期格式不正确');
            }
            $where .= " AND vpr.reward_date <= ?";
            $bind[] = $endDate;
        }

        $rows = $database->query(
            "SELECT
                vpr.*,
                pv.venue_name AS promotion_venue_name,
                cv.venue_name AS consumer_venue_name,
                u.nickname AS invitee_nickname
             FROM {$available} vpr
             LEFT JOIN venues pv ON pv.id = vpr.promotion_venue_id
             LEFT JOIN venues cv ON cv.id = vpr.consumer_venue_id
             LEFT JOIN users u ON u.uid = vpr.invitee_uid
             WHERE {$where}
             ORDER BY vpr.reward_date DESC, vpr.generated_at DESC, vpr.id DESC
             LIMIT 2000",
            $bind
        );
        if ($rows === false) {
            jsonOut(500, '待结算明细查询失败');
        }
        jsonOut(200, 'ok', ['list' => buildLogList($rows)]);
    }

    if ($action === 'batches') {
        $startDate = trim($_GET['start_date'] ?? '');
        $endDate = trim($_GET['end_date'] ?? '');
        $venueId = (int)($_GET['venue_id'] ?? 0);
        $status = trim($_GET['status'] ?? '');

        $where = "1=1";
        $bind = [];
        if ($startDate !== '') {
            if (!isValidDateYmd($startDate)) {
                jsonOut(400, '开始日期格式不正确');
            }
            $where .= " AND s.settlement_end_date >= ?";
            $bind[] = $startDate;
        }
        if ($endDate !== '') {
            if (!isValidDateYmd($endDate)) {
                jsonOut(400, '结束日期格式不正确');
            }
            $where .= " AND s.settlement_start_date <= ?";
            $bind[] = $endDate;
        }
        if ($venueId > 0) {
            $where .= " AND s.promotion_venue_id = ?";
            $bind[] = $venueId;
        }
        if ($status !== '') {
            $where .= " AND s.settlement_status = ?";
            $bind[] = $status;
        }

        $rows = $database->query(
            "SELECT
                s.*,
                v.venue_name AS promotion_venue_name,
                au.username AS operator_name
             FROM venue_promotion_reward_settlements s
             LEFT JOIN venues v ON v.id = s.promotion_venue_id
             LEFT JOIN admin_users au ON au.uid = s.operator_uid
             WHERE {$where}
             ORDER BY s.settled_at DESC, s.id DESC
             LIMIT 500",
            $bind
        );
        if ($rows === false) {
            jsonOut(500, '结算批次查询失败');
        }
        jsonOut(200, 'ok', ['list' => $rows]);
    }

    if ($action === 'batch_detail') {
        $batchId = (int)($_GET['batch_id'] ?? 0);
        if ($batchId <= 0) {
            jsonOut(400, '缺少结算批次ID');
        }
        $batchRows = $database->query(
            "SELECT s.*, v.venue_name AS promotion_venue_name, au.username AS operator_name
             FROM venue_promotion_reward_settlements s
             LEFT JOIN venues v ON v.id = s.promotion_venue_id
             LEFT JOIN admin_users au ON au.uid = s.operator_uid
             WHERE s.id = ?
             LIMIT 1",
            [$batchId]
        );
        if ($batchRows === false || count($batchRows) === 0) {
            jsonOut(404, '结算批次不存在');
        }
        $rows = $database->query(
            "SELECT
                vpr.*,
                pv.venue_name AS promotion_venue_name,
                cv.venue_name AS consumer_venue_name,
                u.nickname AS invitee_nickname
             FROM venue_promotion_reward_logs vpr
             LEFT JOIN venues pv ON pv.id = vpr.promotion_venue_id
             LEFT JOIN venues cv ON cv.id = vpr.consumer_venue_id
             LEFT JOIN users u ON u.uid = vpr.invitee_uid
             WHERE vpr.settlement_batch_id = ?
             ORDER BY vpr.reward_date DESC, vpr.id DESC
             LIMIT 3000",
            [$batchId]
        );
        if ($rows === false) {
            jsonOut(500, '结算批次明细查询失败');
        }
        jsonOut(200, 'ok', ['batch' => $batchRows[0], 'list' => buildLogList($rows)]);
    }

    if ($action === 'create_settlement') {
        $venueIds = normalizeIds($params['venue_ids'] ?? []);
        $startDate = trim($params['start_date'] ?? '');
        $endDate = trim($params['end_date'] ?? '');
        $remark = trim($params['remark'] ?? '');
        if (empty($venueIds)) {
            jsonOut(400, '请选择需要结算的场地');
        }
        if ($startDate === '' || $endDate === '' || !isValidDateYmd($startDate) || !isValidDateYmd($endDate)) {
            jsonOut(400, '请选择正确的结算日期范围');
        }
        if ($startDate > $endDate) {
            jsonOut(400, '开始日期不能大于结束日期');
        }

        if (($params['paid_offline'] ?? false) !== true) {
            jsonOut(400, '此入口仅用于已在线下完成打款的补录，请刷新页面并确认');
        }
        $expected = $params['expected'] ?? [];
        if (!is_array($expected)) jsonOut(400, '请重新查询待结算记录');
        sort($venueIds, SORT_NUMERIC);
        $created = [];
        $skipped = [];
        if (!$conn->begin_transaction()) throw new RuntimeException('Begin failed');
        $transactionStarted = true;
        foreach ($venueIds as $venueId) {
            $rows = rcPromoAvailableRows($database, $venueId, $endDate, $startDate, true);
            if (!$rows) {
                $skipped[] = ['venue_id'=>$venueId, 'reason'=>'已无可补录明细'];
                continue;
            }
            $t = rcPromoTotals($rows);
            $shown = $expected[$venueId] ?? [];
            if ((int)($shown['count'] ?? -1) !== count($rows)
                || (string)($shown['last'] ?? '') !== (string)max(array_column($rows,'id'))
                || rcPromoCents($shown['amount'] ?? '') !== rcPromoCents($t['reward_amount'])
                || rcPromoCents($shown['orders'] ?? '') !== rcPromoCents($t['order_amount'])) {
                throw new DomainException("场地 {$venueId} 的明细有变化，请刷新核对后再补录", 409);
            }
            $created[] = rcPromoSettleLocked($database, $venueId, $operatorUid, $rows, $remark);
        }
        if (!$conn->commit()) throw new RuntimeException('Commit failed');
        $transactionStarted = false;
        jsonOut(200, '结算批次生成完成', ['created' => $created, 'skipped' => $skipped]);
    }

    if ($action === 'mark_exception') {
        $ids = normalizeIds($params['ids'] ?? []);
        $targetStatus = trim($params['target_status'] ?? '');
        $remark = trim($params['remark'] ?? '');
        if (empty($ids)) {
            jsonOut(400, '请选择需要处理的明细');
        }
        if (!in_array($targetStatus, ['pending', 'frozen', 'cancelled'], true)) {
            jsonOut(400, '异常处理状态不正确');
        }
        if ($targetStatus !== 'pending' && $remark === '') {
            jsonOut(400, '冻结或撤销异常收益时必须填写原因');
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if (!$conn->begin_transaction()) throw new RuntimeException('Begin failed');
        $transactionStarted = true;
        $editable = rcPromoQuery($database, "SELECT l.id FROM venue_promotion_reward_logs l
            LEFT JOIN rc_promo_withdrawal_items i ON i.log_id=l.id AND i.active=1
            WHERE l.id IN ({$placeholders}) AND l.reward_status IN ('pending','frozen')
                AND i.log_id IS NULL FOR UPDATE", $ids);
        if (count($editable) !== count($ids)) {
            throw new DomainException('明细已被申请、结算或变更，请刷新。需处理申请中的收益时，请先驳回未打款的申请', 409);
        }
        $affectedRows = $database->query("UPDATE venue_promotion_reward_logs
                SET reward_status = ?,
                    cancelled_at = CASE WHEN ? = 'cancelled' THEN NOW() ELSE cancelled_at END,
                    operator_uid = ?, remark = ?
                WHERE id IN ({$placeholders}) AND reward_status IN ('pending', 'frozen')",
                array_merge([$targetStatus,$targetStatus,$operatorUid,$remark], $ids), true);
        if ($affectedRows === false || !$conn->commit()) throw new RuntimeException('Update failed');
        $transactionStarted = false;
        jsonOut(200, '异常处理完成', ['affected_rows' => $affectedRows]);
    }

    jsonOut(400, '未知操作类型');
} catch (Throwable $e) {
    if ($transactionStarted) {
        try {
            $database->rollBack();
        } catch (Throwable $ignored) {
        }
    }
    error_log('PromotionRewardSettlementAdmin error: ' . $e->getMessage());
    if ($e instanceof DomainException) jsonOut($e->getCode(), $e->getMessage());
    jsonOut(500, '操作未确认，请刷新并核对批次');
} finally {
    $database->close();
}
