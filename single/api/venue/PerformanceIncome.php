<?php
// 业绩排行与场地趋势共用。只读，金额是扣推广前业绩，不生成可提现金额。
require_once __DIR__ . '/IncomeRevenueChannels.php';

function rcPerformanceRows($database, $group, $venueId = null, $from = null, $until = null) {
    $labels = [
        'rank'  => 't.venue_key',
        'day'   => 't.biz_day',
        'week'  => 'YEARWEEK(t.biz_day, 1)',
        'month' => "DATE_FORMAT(t.biz_day, '%Y-%m')",
    ];
    if (!isset($labels[$group])) {
        throw new InvalidArgumentException('统计周期无效');
    }
    $label = $labels[$group];
    $whereOrders = 'o.end_time IS NOT NULL';
    $whereGifts = 'g.send_time IS NOT NULL';
    $params = [];
    if ($group === 'rank') {
        if (!$from || !$until) {
            throw new InvalidArgumentException('请选择排行时间');
        }
        $whereOrders = 'o.end_time >= ? AND o.end_time < ?';
        $whereGifts = 'g.send_time >= ? AND g.send_time < ?';
        $params = [$from, $until];
    } elseif ((int)$venueId <= 0) {
        throw new InvalidArgumentException('请选择场地');
    }
    if ($venueId !== null) {
        $whereOrders .= ' AND o.reservation_id = ?';
        $whereGifts .= ' AND g.reservation_id = ?';
        $params[] = (int)$venueId;
    }

    $traffic = incomeTrafficOrderSql();

    // orders 中 gift 是旧接口写入的记录，任何金额都不进入业绩和驾驶单数。
    // 金币礼物按赠送时间归属。排除背包及共用 gift_orders 表的守护开通、续费。
    // 各场地分别按天汇总到分，再累加至指定周期。两张订单表独立聚合，避免重复计数。
    $sql = "
        SELECT $label AS label,
               MIN(t.biz_day) AS start_date, MAX(t.biz_day) AS end_date,
               SUM(t.drive_count) AS order_count,
               SUM(t.drive_amount) AS drive_income,
               SUM(t.traffic_amount) AS traffic_amount,
               SUM(t.gold_gift) AS gold_gift_income,
               SUM(t.gold_gift) AS gift_income,
               SUM(t.drive_amount + t.gold_gift) AS total
        FROM (
            SELECT o.reservation_id AS venue_key, DATE(o.end_time) AS biz_day,
                   COUNT(*) AS drive_count,
                   ROUND(SUM(o.payment_amount), 2) AS drive_amount,
                   ROUND(SUM(CASE WHEN ($traffic) THEN o.payment_amount ELSE 0 END), 2) AS traffic_amount,
                   0.00 AS gold_gift
            FROM orders o
            WHERE $whereOrders
              AND o.status = '已完成' AND o.payment_amount > 0
              AND TRIM(o.pays_type) NOT IN ('能量','礼物','金币','背包')
              AND LOWER(TRIM(COALESCE(o.note, ''))) <> 'gift'
            GROUP BY o.reservation_id, DATE(o.end_time)

            UNION ALL

            SELECT g.reservation_id AS venue_key, DATE(g.send_time) AS biz_day,
                   0 AS drive_count, 0.00 AS drive_amount, 0.00 AS traffic_amount,
                   ROUND(SUM(g.payment_amount) * 0.06, 2) AS gold_gift
            FROM gift_orders g
            WHERE $whereGifts
              AND g.status = '已完成' AND g.payment_amount > 0
              AND TRIM(g.pays_type) = '金币'
              AND LOWER(TRIM(COALESCE(g.note, ''))) NOT IN ('guardian_open','guardian_renew')
            GROUP BY g.reservation_id, DATE(g.send_time)
        ) t
        GROUP BY label
        ORDER BY label DESC";
    return $database->query($sql, array_merge($params, $params));
}
