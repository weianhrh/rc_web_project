<?php
function mcnFinanceCents($value) {
    $text = (string)($value ?? '0');
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $text, $parts)) {
        throw new RuntimeException('Invalid money value');
    }
    $cents = (int)$parts[2] * 100 + (int)str_pad($parts[3] ?? '', 2, '0');
    return ($parts[1] === '-' ? -1 : 1) * $cents;
}
function mcnFinanceAmount($cents) {
    return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string)(abs($cents) % 100), 2, '0', STR_PAD_LEFT);
}
function mcnFinanceFee($cents, $percent) {
    return intdiv($cents * $percent + 50, 100);
}
function mcnFinanceUncheckedNet($cents, $level) {
    $base = max(0, $cents);
    $rate = strtoupper(trim($level)) === 'C' ? 40 : 20;
    return $base - mcnFinanceFee($base, $rate) - mcnFinanceFee($base, 2);
}
function mcnFinanceAvailability($row, $frozen) {
    if ($frozen === null) return ['available'=>null, 'estimated_net'=>null];
    $base = $row['has_funds'] ? max(0, $row['balance'] - $frozen - $row['refund'] - $row['locked'] - $row['image_fee']) : 0;
    $fee = mcnFinanceFee($base, strtoupper(trim($row['level'])) === 'C' ? 40 : 20);
    return ['available'=>$base, 'estimated_net'=>$base - $fee - mcnFinanceFee($base, 2)];
}
