<?php

const EXTERNAL_DRIVING_PLATFORMS = [
    'dn' => 'DriveNet',
    'xhyk' => '星河远控',
    'kwx' => '酷玩星',
    'xhq' => '小红七',
    'xxyk' => '小熊远控',
];

function externalDrivingVenueScope($database, $user): ?int {
    $roleId = (int)($user['role_id'] ?? 0);
    if (!in_array($roleId, [1, 2, 3, 4], true)
        || (!empty($user['session_expires']) && strtotime($user['session_expires']) <= time())) {
        throw new DomainException('用户未登录或无权访问，请重新登录', 1001);
    }

    $isMcn = ($user['account_type'] ?? 'single') === 'mcn';
    if (!$isMcn && in_array($roleId, [1, 2], true)) {
        return null;
    }

    $venueId = (int)($user['venue_id'] ?? 0);
    if ($venueId <= 0) {
        throw new DomainException('当前账号没有可操作的场地', 403);
    }

    if ($isMcn) {
        $membership = $database->query(
            "SELECT mv.venue_id FROM mcn_venues mv
             INNER JOIN mcn_organizations mo ON mo.id = mv.mcn_id AND mo.status = 1
             WHERE mv.mcn_id = ? AND mv.venue_id = ? AND mv.status = 1
             LIMIT 1",
            [(int)($user['mcn_id'] ?? 0), $venueId]
        );
        if ($membership === false) {
            throw new RuntimeException('MCN venue lookup failed');
        }
        if (!$membership) {
            throw new DomainException('无权操作当前场地', 403);
        }
    }

    return $venueId;
}

function externalDrivingHasLegacyTable($database): bool {
    $rows = $database->query(
        "SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dn_orders' LIMIT 1"
    );
    if ($rows === false) {
        throw new RuntimeException('Legacy order table check failed');
    }

    return (bool)$rows;
}
