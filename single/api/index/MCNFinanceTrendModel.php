<?php
require_once __DIR__.'/MCNFinanceModel.php';
function mcnFinanceTrendDate($value) {
    if (!is_string($value) || !preg_match('/^20\d{2}-\d{2}-\d{2}$/D',$value)) throw new RuntimeException('日期格式错误',400);
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    if (!$date || $date->format('Y-m-d')!==$value) throw new RuntimeException('日期无效',400);
    return $date;
}
function mcnFinanceTrendDays($start,$end) {
    $a=mcnFinanceTrendDate($start);$b=mcnFinanceTrendDate($end);
    if ($a>$b || $a->diff($b)->days>=180) throw new RuntimeException('日期范围须为1至180天',400);
    $days=[];
    for ($day=$a;$day<=$b;$day=$day->modify('+1 day')) {
        $days[$day->format('Y-m-d')]=['date'=>$day->format('Y-m-d'),'bill_amount'=>null,'bill_net'=>null,'unchecked'=>null,'withdrawal_requested'=>0,'paid'=>0,'bill_count'=>0,'application_count'=>0,'payout_count'=>0];
    }
    return $days;
}
function mcnFinanceTrendBills(&$days,$bills) {
    foreach ($bills as $bill) {
        $date=$bill['date'];
        if (!isset($days[$date])) throw new RuntimeException('Bill outside range');
        $row=&$days[$date];$amount=mcnFinanceCents($bill['total_revenue']);
        if ($row['bill_count']===0) {$row['bill_amount']=0;$row['bill_net']=0;$row['unchecked']=0;}
        $row['bill_count']++;
        $row['bill_amount']+=$amount;
        $row['bill_net']+=mcnFinanceUncheckedNet($amount,$bill['venue_level'] ?? 'A');
        if ((int)$bill['is_checked']===0) $row['unchecked']+=$amount;
        unset($row);
    }
}
