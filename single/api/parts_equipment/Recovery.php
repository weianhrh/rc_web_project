<?php
declare(strict_types=1);

trait PartsEquipmentRecovery
{
    private function setRiskRestoreEnabled(array $fields): array
    {
        $enabled = $fields['enabled'] ?? null;
        if (!is_bool($enabled)) {
            throw new PartsEquipmentError('请选择开启或关闭风险操作恢复。', 422);
        }
        if ($enabled === $this->data['riskRestoreEnabled']) {
            throw new PartsEquipmentError('恢复开关已经处于所选状态。', 422);
        }
        $this->data['riskRestoreEnabled'] = $enabled;
        return [$enabled ? '开启风险操作恢复' : '关闭风险操作恢复', '恢复设置', $enabled ? '所有后台允许确认后恢复撤销或修改' : '所有后台暂停恢复撤销或修改'];
    }

    private static function cancellationType(array $log): string
    {
        if (isset(self::CANCELLATIONS[$log['cancelAction'] ?? ''])) {
            return $log['cancelAction'];
        }
        // Old releases recorded the completed action label and business ID only.
        foreach (self::CANCELLATIONS as $type => [, $label]) {
            if (in_array($log['action'] ?? '', ['撤销' . $label, '删除' . $label], true)) {
                return $type;
            }
        }
        return in_array($log['action'] ?? '', ['撤销设备', '删除设备'], true) ? 'deleteDevice' : '';
    }

    private function deletedRows(string $list): array
    {
        $indexed = $list === 'parts' || $list === 'devices';
        $deleted = $indexed ? array_flip($this->data[$list === 'parts' ? 'deletedParts' : 'deletedDevices']) : [];
        $rows = [];
        foreach ($this->data[$list] as $index => $row) {
            $id = $indexed ? $row[0] : $row['id'];
            if ($indexed ? isset($deleted[$id]) : !empty($row['deleted'])) {
                $rows[$id] = $index;
            }
        }
        return $rows;
    }

    private function recoveryEntries(): array
    {
        $seen = $restored = $deleted = $targets = $entries = [];
        $count = count($this->data['audit']);
        foreach ($this->data['audit'] as $i => $log) {
            if (isset($log['restoredKey'])) {
                $restored[$log['restoredKey']] = true;
                continue;
            }
            $risk = self::originalRisk($log);
            if ($risk === '') continue;
            $key = 'R-' . ($count - $i);
            $entries[$i] = ['risk'=>$risk];
            if (!isset($log['riskReview'])) $entries[$i]['reviewKey'] = $key;
            $undo = $log['editUndo'] ?? null;
            if ($undo && isset(self::EDIT_LISTS[$undo['action']])) {
                $type = $undo['action'];
                $id = $undo['target'];
                if (isset($restored[$key])) {
                    $entries[$i]['restored'] = true;
                } elseif (!isset($seen[$type][$id])) {
                    $seen[$type][$id] = true;
                    $list = self::EDIT_LISTS[$type];
                    $targets[$list] = $targets[$list] ?? $this->liveEditTargets($list);
                    if (isset($targets[$list][$id]) && self::editHash($this->editInput($type, $id, $targets[$list][$id])) === $undo['afterHash']) {
                        $entries[$i]['restoreKey'] = $key;
                    }
                }
                continue;
            }
            $type = self::cancellationType($log);
            $id = $log['code'] ?? '';
            if ($type === '' || $id === '') continue;
            if (isset($restored[$key])) {
                $entries[$i]['restored'] = true;
            } elseif (!isset($seen[$type][$id])) {
                $list = self::CANCELLATIONS[$type][0];
                $deleted[$list] = $deleted[$list] ?? $this->deletedRows($list);
                if (isset($deleted[$list][$id])) {
                    $entries[$i]['restoreKey'] = $key;
                }
            }
            $seen[$type][$id] = true;
        }
        return $entries;
    }

    private function restoreRisk(string $key, array $fields): array
    {
        if (!$this->data['riskRestoreEnabled']) {
            throw new PartsEquipmentError('风险操作恢复已关闭。', 422);
        }
        if (($fields['confirmRestore'] ?? '') !== '恢复') {
            throw new PartsEquipmentError('请再次确认恢复。', 422);
        }
        $i = $this->riskIndex($key);
        if (($this->recoveryEntries()[$i]['restoreKey'] ?? '') !== $key) {
            throw new PartsEquipmentError('这条记录已恢复，或原单无法匹配。请刷新后查看。', 422);
        }
        $log = $this->data['audit'][$i];
        // Publish only after every stock change and linked business record has been checked.
        $trial = new self($this->data);
        $trial->originPlatform = $this->originPlatform;
        if (isset($log['editUndo'])) {
            $event = $trial->revertEdit($log);
            $this->data = $trial->state();
            return $event;
        }
        [$list, $label, $page] = self::CANCELLATIONS[self::cancellationType($log)];
        $id = $log['code'];
        $trial->reopenRow($list, $id);
        $this->data = $trial->state();
        $detail = '恢复原单 ' . $id . ' · 原撤销时间 ' . ($log['at'] ?? '—') . ' · 原操作人 ' . ($log['operator'] ?? '—');
        return ['恢复' . $label, $id, $detail, $log['linkedDevice'] ?? '', 'page' => $page,
            'businessPlatform' => ($log['businessPlatform'] ?? '') ?: ($log['originPlatform'] ?? 'RC')];
    }

    private function reopenRow(string $list, string $id): void
    {
        if ($list === 'parts' || $list === 'devices') {
            if ($list === 'parts') {
                $deleted = $this->deletedRows($list);
                $part = $this->data['parts'][$deleted[$id]];
                foreach ($this->data['parts'] as $live) {
                    if (!isset($deleted[$live[0]]) && ($part[6] ?? '') !== '' && strcasecmp($part[6], $live[6] ?? '') === 0) {
                        throw new PartsEquipmentError('关联编号已由其他配件使用，无法恢复。', 422);
                    }
                }
            }
            $key = $list === 'parts' ? 'deletedParts' : 'deletedDevices';
            $this->data[$key] = array_values(array_diff($this->data[$key], [$id]));
            return;
        }
        $index = $this->deletedRows($list)[$id];
        $row = $this->data[$list][$index];
        if ($list === 'moves') {
            if (!empty($row['repairId'])) {
                throw new PartsEquipmentError('维修领料需要随原维修单恢复。', 422);
            }
            if (!empty($row['device'])) {
                $this->index('devices', $row['device']);
            }
            foreach ($row['followups'] ?? [] as $usage) {
                if (!empty($usage['device'])) {
                    $this->index('devices', $usage['device']);
                }
                if (!empty($usage['relatedRepair'])) {
                    $this->index('repairs', $usage['relatedRepair']);
                }
            }
            $this->adjustStock($row['part'], $row['kind'] === '入库' ? $row['qty'] : -$row['qty']);
        } elseif ($list === 'shipments') {
            $this->checkShipmentRestore($row);
        } elseif ($list === 'returns') {
            $this->checkIntakeRestore($row);
        } elseif ($list === 'repairs') {
            $this->restoreRepairMaterials($row);
        }
        unset($this->data[$list][$index]['deleted']);
        // Allocations now include the restored document, including multiple materials drawn from the same move.
        $items = $list === 'repairs' ? ($row['materials'] ?? []) : ($row['stockItems'] ?? []);
        $checked = [];
        foreach ($items as $item) {
            $moveId = $item['moveId'] ?? '';
            if ($moveId === '' || isset($checked[$moveId])) {
                continue;
            }
            $move = $this->data['moves'][$this->index('moves', $moveId)];
            [$shipped, $repaired] = $this->allocated($moveId);
            $used = array_sum(array_column($move['followups'] ?? [], 'qty'));
            if ($move['kind'] !== '出库' || !empty($move['repairId']) && $move['repairId'] !== $id
                || ($move['source'] ?? '') === 'directUse' || $repaired + max($shipped, $used) > $move['qty']
                || ($list === 'shipments' && $move['date'] > substr($row['when'], 0, 10))) {
                throw new PartsEquipmentError('关联出库单 ' . $moveId . ' 的时间或可用数量已变更，无法恢复。', 422);
            }
            $checked[$moveId] = true;
        }
    }

    private function checkShipmentRestore(array $row): void
    {
        if (($row['device'] ?? '') === '') {
            return;
        }
        $links = $this->returnShipments();
        if (!empty($row['returnId'])) {
            $intake = $this->data['returns'][$this->index('returns', $row['returnId'])];
            $next = $this->laterReturn($intake);
            if (isset($links[$intake['id']]) || $row['when'] < $intake['when'] || ($next && $row['when'] > $next['when'])) {
                throw new PartsEquipmentError('暂存单已有其他转发或后续寄回记录，无法恢复这笔发货。', 422);
            }
        } else {
            foreach (self::shipmentVehicles($row) as $vehicle) {
                $intake = $this->latestReturn($vehicle, $row['when'], $row['id']);
                if ($intake && ($links[$intake['id']]['when'] ?? '9999') > $row['when'] && isset($intake['storageType'])) {
                    throw new PartsEquipmentError('发货当时车辆 ' . $vehicle['device'] . ' 在暂存中，请核对关联的寄回记录。', 422);
                }
            }
        }
    }

    private function checkIntakeRestore(array $row): void
    {
        $links = $this->returnShipments();
        $prior = $this->latestReturn($row, $row['when'], $row['id']);
        if ($prior && ($links[$prior['id']]['when'] ?? '9999') > $row['when'] && !$this->legacyShipmentRecorded($prior, $row['when'])) {
            throw new PartsEquipmentError('该设备已有重叠的暂存记录，请先核对现有记录。', 422);
        }
        $next = $this->laterReturn($row);
        if ($next && !$this->legacyShipmentRecorded($row, $next['when'])) {
            throw new PartsEquipmentError('该设备已再次寄回，恢复原单会产生重复暂存。', 422);
        }
        if (isset($row['storageType'])) {
            foreach ($this->data['shipments'] as $shipment) {
                if (empty($shipment['deleted']) && [$shipment['when'], $shipment['id']] > [$row['when'], $row['id']]
                    && self::shipmentHasVehicle($shipment, $row)) {
                    throw new PartsEquipmentError('设备已有后续发货，请核对后续单据再恢复暂存。', 422);
                }
            }
        }
    }

    private function restoreRepairMaterials(array $row): void
    {
        foreach ($this->data['repairs'] as $other) {
            if (empty($other['deleted']) && self::sameVehicle($row, $other)
                && (empty($row['dispatch']['when']) || $other['when'] < $row['dispatch']['when'])
                && (empty($other['dispatch']['when']) || $row['when'] < $other['dispatch']['when'])) {
                throw new PartsEquipmentError('同一设备的维修时间与现有维修单重叠，无法恢复。', 422);
            }
        }
        $removed = $this->deletedRows('moves');
        foreach ($row['materials'] ?? [] as $item) {
            if (empty($item['createdMove'])) {
                continue;
            }
            $moveId = $item['moveId'];
            $move = isset($removed[$moveId]) ? $this->data['moves'][$removed[$moveId]] : [];
            if (($move['repairId'] ?? '') !== $row['id'] || $move['part'] !== $item['part'] || $move['qty'] !== $item['qty']) {
                throw new PartsEquipmentError('原维修领料流水缺失或已变更，无法恢复。', 422);
            }
            $this->adjustStock($item['part'], -$item['qty']);
            unset($this->data['moves'][$removed[$moveId]]['deleted'], $removed[$moveId]);
        }
    }
}
