<?php
declare(strict_types=1);

trait PartsEquipmentRiskReview
{
    private static function originalRisk(array $entry): string
    {
        if (($entry['code'] ?? '') === '员工管理' || ($entry['action'] ?? '') === '更新员工名单') return '';
        if (!empty($entry['risk'])) return (string)$entry['risk'];
        $label = $entry['action'] ?? '';
        if (isset(self::EDIT_LISTS[$entry['editAction'] ?? '']) || preg_match('/^(修改|编辑|更改|变更|调整)/u', $label)) {
            return '修改记录';
        }
        return preg_match('/^(点击删除|删除|撤销)/u', $label) ? '撤销记录' : '';
    }

    // Audits are prepended. An ordinal counted from the oldest entry survives later writes and same-second operations.
    private function riskIndex(string $key): int
    {
        if (!preg_match('/^R-([1-9][0-9]{0,12})$/D', $key, $match)) {
            throw new PartsEquipmentError('请选择有效的风险操作记录。', 422);
        }
        $index = count($this->data['audit']) - (int)$match[1];
        if (!isset($this->data['audit'][$index])) throw new PartsEquipmentError('找不到这条操作记录。', 422);
        return $index;
    }

    private function reviewRisk(string $key, array $fields, array $actor): array
    {
        if (($fields['confirmReview'] ?? '') !== '正常') throw new PartsEquipmentError('请确认已核对本条操作。', 422);
        $entry = &$this->data['audit'][$this->riskIndex($key)];
        if (self::originalRisk($entry) === '') throw new PartsEquipmentError('请选择待核对的风险操作。', 422);
        if (isset($entry['riskReview'])) throw new PartsEquipmentError('此记录已经核对，请刷新查看。', 409);
        $entry['riskReview'] = [
            'at'=>(new DateTimeImmutable('now', $this->zone))->format('Y-m-d H:i:s'),
            'operator'=>$actor['displayName'], 'operatorId'=>$actor['id'], 'originPlatform'=>$this->originPlatform,
        ];
        return ['code'=>$entry['code'] ?? $key];
    }

    // Build each lookup table once when listing the audit history, even with many edits to many different records.
    private function liveEditTargets(string $list): array
    {
        $rows = [];
        if ($list === 'history') {
            $count = count($this->data['history']);
            foreach ($this->data['history'] as $i => $row) {
                if (empty($row['end']) && !isset($rows[$row['device']])) $rows[$row['device']] = $row + ['assignment'=>$count - $i];
            }
            return $rows;
        }
        if ($list === 'devices' || $list === 'parts') {
            return array_diff_key(array_column($this->data[$list], null, 0),
                array_flip($this->data[$list === 'parts' ? 'deletedParts' : 'deletedDevices']));
        }
        foreach ($this->data[$list] as $row) {
            if (empty($row['deleted'])) $rows[$row['id']] = $row;
        }
        return $rows;
    }

    // Keep only fields this edit can change. For example, editing a part never captures its stock balance.
    private function editInput(string $action, string $id, ?array $row = null): array
    {
        $list = self::EDIT_LISTS[$action];
        if ($list === 'history') {
            $row = $row ?? ($this->liveEditTargets($list)[$id] ?? null);
            if (!$row) throw new PartsEquipmentError('原领用记录已结束或找不到。', 422);
            $fields = $action === 'editPartner' ? self::editVenue($row) : ['platform'=>$row['platform'] ?? ''];
            return ['assignment'=>$row['assignment']] + $fields;
        }
        $row = $row ?? $this->data[$list][$this->index($list, $id)];
        switch ($action) {
            case 'edit':
                return ['name'=>$row[1], 'unit'=>$row[2], 'minimum'=>(int)$row[5], 'partCode'=>$row[6] ?? '', 'spec'=>$row[9] ?? ''];
            case 'editProduct':
            case 'editCatalog':
                $info = $action === 'editProduct' ? ($row[8] ?? []) : ($row['info'] ?? []);
                $fields = ['productPrice'=>isset($info['price']) ? number_format($info['price'] / 100, 2, '.', '') : '',
                    'productUrl'=>$info['url'] ?? '', 'storedImage'=>$info['image'] ?? ''];
                return $action === 'editCatalog' ? ['name'=>$row['name']] + $fields : $fields;
            case 'editDevice':
                return ['name'=>$row[1]];
            case 'editReturnMark':
                return ['storageType'=>$row['storageType'] ?? 'company', 'note'=>$row['note'] ?? '',
                    'legacyIntake'=>!isset($row['storageType'])];
            case 'editMove':
                return self::editVenue($row) + ['date'=>$row['date'], 'qty'=>(int)$row['qty'], 'note'=>$row['note'] ?? '',
                    'platform'=>$row['platform'] ?? '', 'takenBy'=>$row['takenBy'] ?? ''];
        }
        $fields = self::editVenue($row) + ['platform'=>$row['platform'] ?? '', 'when'=>$row['when'],
            'region'=>$row['region'] ?? '', 'note'=>$row['note'] ?? ''];
        if ($action === 'editRepair') {
            $vehicle = self::platformDefaults($row);
            return $fields + ['device'=>$vehicle['device'], 'vehicleName'=>$vehicle['deviceName'] ?? '',
                'rcVehiclePlatform'=>!empty($vehicle['vehicleLinked']) ? $vehicle['vehiclePlatform'] : '',
                'issue'=>$row['issue'] ?? '', 'inbound'=>$row['inbound'] ?? ''];
        }
        $cars = [];
        foreach (self::shipmentVehicles($row) as $v) {
            $cars[] = ['device'=>$v['device'], 'deviceName'=>$v['deviceName'] ?? '',
                'vehiclePlatform'=>$v['vehiclePlatform'], 'vehicleLinked'=>$v['vehicleLinked']]
                + array_intersect_key($v, ['sourceVenueId'=>true, 'sourceVenueName'=>true]);
        }
        $items = [];
        foreach ($row['stockItems'] ?? [] as $item) $items[] = ['moveId'=>$item['moveId'], 'qty'=>(int)$item['qty']];
        return $fields + ['carrier'=>$row['carrier'] ?? '', 'tracking'=>$row['tracking'] ?? '', 'items'=>$row['items'] ?? '',
            'rcShipmentVehicles'=>$cars, 'stockItems'=>$items];
    }

    private static function editVenue(array $row): array
    {
        return ['partner'=>$row['partner'] ?? '', 'rcVenueId'=>(int)($row['venueId'] ?? 0),
            'rcVenuePlatform'=>!empty($row['venueId']) ? ($row['venuePlatform'] ?? 'RC') : ''];
    }

    private static function editHash(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function revertEdit(array $log): array
    {
        $undo = $log['editUndo'];
        $action = $undo['action'];
        $id = $undo['target'];
        $current = $this->editInput($action, $id);
        if (self::editHash($current) !== $undo['afterHash']) {
            throw new PartsEquipmentError('这条业务资料已有后续变动，无法覆盖当前版本。', 422);
        }
        $previous = array_replace($current, $undo['before']);
        // The same domain operation adjusts stock by the difference and checks linked shipments, returns and allocations.
        $this->perform($action, $id, $previous);
        if ($action === 'editReturnMark' && $previous['legacyIntake']) {
            unset($this->data['returns'][$this->index('returns', $id)]['storageType']);
        }
        if ($this->editInput($action, $id) !== $previous) {
            throw new PartsEquipmentError('原资料与当前关联业务不一致，无法还原此次修改。', 422);
        }
        return ['还原' . $log['action'], $log['code'], '还原修改前资料 · 原操作人 ' . $log['operator'] . ' · ' . $log['at'],
            $log['linkedDevice'] ?? '', 'page'=>$log['page'], 'businessPlatform'=>$log['businessPlatform'] ?? $this->originPlatform,
            'changes'=>array_map('array_reverse', $log['changes'] ?? [])];
    }
}
