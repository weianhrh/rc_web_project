<?php

function incomeTrafficOrderSql() {
    // These notes are assigned by DR when it writes an order. DriveNet keeps its original order ID.
    return "o.note IN ('dn订单', 'xhyk订单', 'kwx订单', 'xhq订单', 'xxyk订单')";
}

function incomeDeviceChannelSql() {
    $trafficOrder = incomeTrafficOrderSql();
    return "CASE WHEN $trafficOrder THEN 'promotion' ELSE 'rc' END";
}

function incomeDeviceOrderJoins() {
    // Resolve one venue per invite code so a repeated code cannot duplicate an order.
    return "LEFT JOIN users u ON u.uid = o.uid
            LEFT JOIN venues invite_venue ON invite_venue.id = (
                SELECT MIN(vic.venue_id)
                FROM venue_invite_codes vic
                INNER JOIN venues v ON v.id = vic.venue_id
                WHERE vic.invite_code = u.invitation_code AND vic.is_enabled = 1
            )
            LEFT JOIN venues invite_venue_fallback ON invite_venue_fallback.id = (
                SELECT MIN(v.id)
                FROM venues v
                WHERE v.invite_code = u.invitation_code AND invite_venue.id IS NULL
            )";
}

function incomeDeviceDeductionSql() {
    return "CASE
                WHEN u.invitation_code NOT IN ('', '0000')
                 AND COALESCE(invite_venue.id, invite_venue_fallback.id, 0) > 0
                 AND COALESCE(invite_venue.id, invite_venue_fallback.id, 0) <> o.reservation_id
                THEN ROUND(COALESCE(o.payment_amount, 0) * 0.10, 2)
                ELSE 0
            END";
}

function incomeDeviceChannelRows($database, $whereSql, $params, $byVenue = false) {
    $channelSql = incomeDeviceChannelSql();
    $deductionSql = incomeDeviceDeductionSql();
    $joins = incomeDeviceOrderJoins();
    $venueColumn = $byVenue ? 'o.reservation_id, ' : '';
    return $database->query(
        "SELECT {$venueColumn}{$channelSql} AS revenue_channel,
                COUNT(*) AS total_records,
                ROUND(COALESCE(SUM(o.payment_amount), 0), 2) AS total_amount,
                ROUND(COALESCE(SUM($deductionSql), 0), 2) AS deduction_amount
         FROM orders o
         $joins
         $whereSql
         GROUP BY {$venueColumn}revenue_channel",
        $params
    );
}

function incomeChannelSummary($rows = []) {
    $empty = [
        'total_records' => 0,
        'total_amount' => 0.0,
        'deduction_amount' => 0.0,
        'actual_total_amount' => 0.0,
    ];
    $channels = ['rc' => $empty, 'promotion' => $empty];
    foreach ($rows as $row) {
        $channel = $row['revenue_channel'];
        $channels[$channel]['total_records'] += (int)$row['total_records'];
        $channels[$channel]['total_amount'] += (float)$row['total_amount'];
        $channels[$channel]['deduction_amount'] += (float)$row['deduction_amount'];
    }
    foreach ($channels as &$channel) {
        $channel['total_amount'] = round($channel['total_amount'], 2);
        $channel['deduction_amount'] = round($channel['deduction_amount'], 2);
        $channel['actual_total_amount'] = round($channel['total_amount'] - $channel['deduction_amount'], 2);
    }
    unset($channel);
    return $channels;
}

function incomeDashboardDeviceEstimates($channels, $roleId) {
    $ratio = (int)$roleId === 4 ? 0.8 : 1;
    $rc = $channels['rc'];
    $promotion = $channels['promotion'];
    // Keep the overall estimate rounded once. The RC amount is the remainder after the
    // separately rounded promotion amount, so the displayed channels add to the total.
    $gross = $rc['total_amount'] + $promotion['total_amount'];
    $deduction = $rc['deduction_amount'] + $promotion['deduction_amount'];
    $deviceIncome = round($gross * $ratio - $deduction, 2);
    $promotionIncome = round($promotion['total_amount'] * $ratio - $promotion['deduction_amount'], 2);
    return [
        'device_before_deduction' => $gross * $ratio,
        'deduction' => $deduction,
        'device_income' => $deviceIncome,
        'rc_income' => round($deviceIncome - $promotionIncome, 2),
        'traffic_income' => $promotionIncome,
    ];
}

function incomeAuthorizedMcnVenues($database, $mcnId) {
    return $database->query(
        "SELECT v.id, v.venue_name, v.invite_code
         FROM mcn_venues mv
         INNER JOIN venues v ON v.id = mv.venue_id
         INNER JOIN mcn_organizations mo ON mo.id = mv.mcn_id AND mo.status = 1
         WHERE mv.mcn_id = ? AND mv.status = 1
         ORDER BY mv.is_default DESC, v.id ASC",
        [(int)$mcnId]
    );
}

function incomeIsMcnAccount($user) {
    return ($user['account_type'] ?? '') === 'mcn' || !empty($user['is_mcn']);
}

function incomeRevenueScope($database, $user, $forceVenue = false) {
    $roleId = (int)($user['role_id'] ?? 0);
    if (!in_array($roleId, [1, 2, 3, 4], true)) {
        throw new RuntimeException('当前账号无收益查看权限', 403);
    }

    $venueId = (int)($user['venue_id'] ?? 0);
    if (incomeIsMcnAccount($user)) {
        $mcnId = (int)($user['mcn_id'] ?? 0);
        if ($mcnId <= 0) {
            throw new RuntimeException('当前账号没有可管理场地', 403);
        }
        $venues = incomeAuthorizedMcnVenues($database, $mcnId);
        if ($venues === false) {
            throw new RuntimeException('获取可管理场地失败', 500);
        }

        $authorizedIds = array_map('intval', array_column($venues, 'id'));
        if (!$authorizedIds) {
            throw new RuntimeException('当前账号没有可管理场地', 403);
        }
        if (!$forceVenue && count($authorizedIds) > 1 && ($_COOKIE['venue_scope'] ?? 'all') === 'all') {
            return ['kind' => 'mcn', 'venue_ids' => $authorizedIds];
        }
        if (!in_array($venueId, $authorizedIds, true)) {
            throw new RuntimeException('无权查看当前场地', 403);
        }
    } elseif (!$forceVenue && in_array($roleId, [1, 2], true)) {
        return ['kind' => 'platform', 'venue_ids' => []];
    }

    if ($venueId <= 0) {
        throw new RuntimeException('当前账号没有可管理场地', 403);
    }

    return ['kind' => 'venue', 'venue_ids' => [$venueId]];
}

function incomeDashboardTrafficEstimate($database, $start, $end, $scope, $roleId) {
    $trafficOrder = incomeTrafficOrderSql();
    $whereSql = "WHERE o.end_time >= ? AND o.end_time < ?
                   AND o.status = '已完成'
                   AND o.pays_type != '能量'
                   AND o.reservation_id > 0
                   AND $trafficOrder";
    $params = [$start, $end];
    $venueIds = $scope['venue_ids'];
    if ($venueIds) {
        $placeholders = implode(',', array_fill(0, count($venueIds), '?'));
        $whereSql .= " AND o.reservation_id IN ($placeholders)";
        $params = array_merge($params, $venueIds);
    }

    $rows = incomeDeviceChannelRows($database, $whereSql, $params);
    if ($rows === false) {
        throw new RuntimeException('推广流量收益查询失败', 500);
    }
    $channels = incomeChannelSummary($rows);
    return incomeDashboardDeviceEstimates($channels, $roleId)['traffic_income'];
}
