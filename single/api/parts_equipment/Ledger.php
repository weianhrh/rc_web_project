<?php
declare(strict_types=1);

require_once __DIR__ . '/Recovery.php';
require_once __DIR__ . '/RiskReview.php';

final class PartsEquipmentError extends RuntimeException
{
}

final class PartsEquipmentLedger
{
    use PartsEquipmentRecovery, PartsEquipmentRiskReview;

    public const PLATFORMS = ['RC', 'KWX', 'XH', 'XX', 'DR', 'XHQ'];
    public const INBOUND_SOURCES = ['网购'];

    private const CANCELLATIONS = [
        'deletePart' => ['parts', '配件', 'stock'],
        'deleteDevice' => ['devices', '台账设备', 'usage'],
        'deleteMove' => ['moves', '出入库', 'moves'],
        'deleteShipment' => ['shipments', '发货', 'shipping'],
        'deleteRepair' => ['repairs', '维修', 'repairs'],
        'deleteCompanyReturn' => ['returns', '寄回留存', 'repairs'],
        'deleteCatalog' => ['products', '配件商品', 'products'],
    ];

    private const EDIT_LISTS = [
        'edit'=>'parts', 'editProduct'=>'parts', 'editCatalog'=>'products', 'editMove'=>'moves',
        'editShip'=>'shipments', 'editRepair'=>'repairs', 'editReturnMark'=>'returns',
        'editDevice'=>'devices', 'editPartner'=>'history', 'editPlatform'=>'history',
    ];

    private $data;
    private $zone;
    private $originPlatform = 'RC';

    public function __construct(array $data)
    {
        $empty = array_fill_keys([
            'parts', 'products', 'devices', 'moves', 'history', 'shipments',
            'repairs', 'returns', 'audit', 'deletedParts', 'deletedDevices', 'sequence',
        ], []);
        $this->data = array_replace($empty + ['riskRestoreEnabled' => true], $data);
        $this->zone = new DateTimeZone('Asia/Shanghai');
    }

    public function state(): array
    {
        return $this->data;
    }

    public function view(bool $fullBackup = false): array
    {
        $view = $this->data;
        unset($view['sequence']);
        foreach (['moves', 'shipments', 'returns', 'repairs', 'history', 'audit', 'products'] as $list) {
            $view[$list] = array_map([self::class, 'platformDefaults'], $view[$list]);
        }
        foreach ($this->recoveryEntries() as $index => $metadata) {
            $view['audit'][$index] = array_replace($view['audit'][$index], $metadata);
        }
        foreach ($view['audit'] as &$entry) {
            if (!$fullBackup) unset($entry['editUndo']);
        }
        unset($entry);
        $this->describePartCancellations($view['audit']);
        $view['platforms'] = self::PLATFORMS;
        $view['inboundSources'] = self::INBOUND_SOURCES;
        return $view;
    }

    // Catalog identity is retained after cancellation. Stock in the current catalog is
    // never substituted for a missing cancellation-time quantity.
    private static function partIdentity(array $row): array
    {
        $identity = [];
        foreach ([1 => 'name', 2 => 'unit', 6 => 'customCode', 9 => 'spec'] as $index => $field) {
            if (isset($row[$index]) && is_scalar($row[$index])) {
                $identity[$field] = (string)$row[$index];
            }
        }
        return $identity;
    }

    private static function recordedPartFields(array $fields, bool $includeStock): array
    {
        $labels = ['名称'=>'name', '规格'=>'spec', '单位'=>'unit', '关联编号'=>'customCode'];
        if ($includeStock) {
            $labels += ['数量'=>'quantity', '低库存预警值'=>'minimum'];
        }
        $values = [];
        foreach ($labels as $label => $field) {
            if (isset($fields[$label]) && is_scalar($fields[$label])) {
                $values[$field] = (string)$fields[$label];
            }
        }
        return $values;
    }

    private function describePartCancellations(array &$audit): void
    {
        $parts = array_column($this->data['parts'], null, 0);
        $deletedParts = array_fill_keys($this->data['deletedParts'], true);
        $archives = $history = [];
        foreach ($audit as $row) {
            if (!empty($row['restoredKey']) && !empty($row['partArchive'])) {
                $archives[$row['restoredKey']] = ['source'=>'archive', 'asOf'=>$row['at'] ?? ''] + $row['partArchive'];
            }
        }
        // Stored newest first, including when several events share a timestamp.
        $count = count($audit);
        for ($i = $count - 1; $i >= 0; $i--) {
            $row = $audit[$i];
            $id = $row['code'] ?? '';
            if (in_array($row['action'] ?? '', ['新增配件', '修改配件', '编辑配件'], true) && $id !== '') {
                $fields = self::recordedPartFields($row['input'] ?? [], false);
                if ($fields || !empty($row['detail'])) {
                    $history[$id] = ['source'=>'history', 'asOf'=>$row['at'] ?? '', 'historyAction'=>$row['action'],
                        'historyDetail'=>$row['detail'] ?? ''] + $fields;
                }
                continue;
            }
            if (self::cancellationType($row) !== 'deletePart') {
                continue;
            }
            $snapshot = self::recordedPartFields($row['previous'] ?? [], true);
            if (!isset($snapshot['customCode']) && isset($row['customCode']) && is_scalar($row['customCode'])) {
                $snapshot['customCode'] = (string)$row['customCode'];
            }
            if (isset($snapshot['name']) && $snapshot['name'] !== '') {
                $audit[$i]['partAudit'] = ['systemId'=>$id, 'source'=>'snapshot'] + $snapshot;
                continue;
            }
            $key = 'R-' . ($count - $i);
            if (isset($archives[$key])) {
                $evidence = $archives[$key];
            } elseif (!empty($row['restoreKey']) && isset($parts[$id])) {
                $evidence = ['source'=>'archive'] + self::partIdentity($parts[$id]);
            } elseif (isset($history[$id])) {
                $evidence = $history[$id];
            } elseif (isset($parts[$id]) && !isset($deletedParts[$id])) {
                $evidence = ['source'=>'current'] + self::partIdentity($parts[$id]);
            } else {
                $evidence = ['source'=>'missing'];
            }
            if ($snapshot) {
                $reference = array_diff_key($evidence, $snapshot);
                if (isset($evidence['name']) && $evidence['name'] !== '') {
                    $reference['name'] = $evidence['name'];
                }
                $evidence = ['source'=>'snapshot'] + $snapshot;
                if (array_intersect_key($reference, array_flip(['name', 'spec', 'unit', 'customCode', 'historyDetail']))) {
                    $evidence['reference'] = $reference;
                }
            }
            $audit[$i]['partAudit'] = ['systemId'=>$id] + $evidence;
        }
    }

    // V1 records were all created in RC. Only RC venues could be linked by ID.
    private static function platformDefaults(array $row): array
    {
        $row += ['originPlatform' => 'RC'];
        if (isset($row['venueId'])) {
            $row += ['venuePlatform' => (int)$row['venueId'] > 0 ? 'RC' : ''];
        }
        if (isset($row['when'], $row['device'])) {
            $row += [
                'vehiclePlatform' => (string)$row['device'] === '' ? '' : (($row['platform'] ?? '') ?: 'RC'),
                'vehicleLinked' => ($row['deviceName'] ?? '') !== '',
            ];
        }
        if (!empty($row['dispatch'])) {
            $row['dispatch'] = self::platformDefaults($row['dispatch']);
        }
        foreach (['materials', 'followups'] as $list) {
            if (!empty($row[$list])) {
                $row[$list] = array_map([self::class, 'platformDefaults'], $row[$list]);
            }
        }
        return $row;
    }

    public static function text(array $fields, string $key, int $limit, string $label, bool $required = false): string
    {
        $value = $fields[$key] ?? '';
        if (!is_string($value)) {
            throw new PartsEquipmentError('请检查' . $label . '的格式。', 422);
        }
        $value = trim($value);
        $length = preg_match_all('/./us', $value);
        if ($length === false || $length > $limit || ($required && $value === '')) {
            throw new PartsEquipmentError('请填写有效的' . $label . '，最多 ' . $limit . ' 字。', 422);
        }
        return $value;
    }

    private function countField(array $fields, string $key, string $label, int $minimum = 1): int
    {
        $value = $fields[$key] ?? null;
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^\d{1,6}$/D', (string)$value) || (int)$value < $minimum) {
            throw new PartsEquipmentError('请填写有效的' . $label . '。', 422);
        }
        return (int)$value;
    }

    private function money(array $fields, string $key, string $label): ?int
    {
        $value = self::text($fields, $key, 12, $label);
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', $value)) {
            throw new PartsEquipmentError($label . '最多填写两位小数。', 422);
        }
        $pieces = explode('.', $value, 2);
        return (int)$pieces[0] * 100 + (int)str_pad($pieces[1] ?? '', 2, '0');
    }

    private function date(array $fields, string $key, bool $withTime = false): string
    {
        $format = $withTime ? 'Y-m-d\TH:i' : 'Y-m-d';
        $value = self::text($fields, $key, 16, '日期', true);
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $this->zone);
        $now = new DateTimeImmutable('now', $this->zone);
        if (!$date || $date->format($format) !== $value || $value > $now->format($format)) {
            throw new PartsEquipmentError('请选择有效且不晚于当前的日期。', 422);
        }
        return $value;
    }

    private function platform(array $fields, string $key = 'platform'): string
    {
        $value = self::text($fields, $key, 10, '平台');
        if ($value !== '' && !in_array($value, self::PLATFORMS, true)) {
            throw new PartsEquipmentError('请选择列表中的使用平台。', 422);
        }
        return $value;
    }

    private function nextId(string $prefix, int $width = 6): string
    {
        $next = (int)($this->data['sequence'][$prefix] ?? 0) + 1;
        $this->data['sequence'][$prefix] = $next;
        return $prefix . str_pad((string)$next, $width, '0', STR_PAD_LEFT);
    }

    private function index(string $list, string $id): int
    {
        $indexed = in_array($list, ['parts', 'devices'], true);
        $deleted = ['parts' => 'deletedParts', 'devices' => 'deletedDevices'];
        foreach ($this->data[$list] as $index => $row) {
            $rowId = $indexed ? $row[0] : $row['id'];
            if ($rowId === $id && empty($row['deleted'])
                && (!$indexed || !in_array($id, $this->data[$deleted[$list]], true))) {
                return $index;
            }
        }
        throw new PartsEquipmentError('记录已撤销或无法找到，请刷新。', 404);
    }

    private function partner(array $fields, bool $required = false): array
    {
        $venueId = (int)($fields['rcVenueId'] ?? 0);
        return [
            'partner' => self::text($fields, 'partner', 160, '场地或去向', $required),
            'venueId' => $venueId,
            'venuePlatform' => $venueId > 0 ? ($this->platform($fields, 'rcVenuePlatform') ?: 'RC') : '',
        ];
    }

    private function vehicle(array $fields, bool $required = false): array
    {
        $serial = self::text($fields, 'device', 100, '车辆序列号', $required);
        $platform = $this->platform($fields);
        $selectedSource = $this->platform($fields, 'rcVehiclePlatform');
        return [
            'device' => $serial,
            'deviceName' => $serial === '' ? '' : self::text($fields, 'vehicleName', 160, '车辆名称'),
            'vehiclePlatform' => $serial === '' ? '' : ($selectedSource ?: ($platform ?: 'RC')),
            'vehicleLinked' => $serial !== '' && $selectedSource !== '',
            'platform' => $platform,
        ];
    }

    private function adjustStock(string $partId, int $change): array
    {
        $index = $this->index('parts', $partId);
        $part = &$this->data['parts'][$index];
        if ($part[4] + $change < 0) {
            throw new PartsEquipmentError('「' . $part[1] . '」现有 ' . $part[4] . ' ' . $part[2] . '，库存不足。', 422);
        }
        $part[4] += $change;
        return $part;
    }

    private function partCode(array $fields, string $id = ''): string
    {
        $code = self::text($fields, 'partCode', 60, '关联编号');
        if ($code !== '') {
            foreach ($this->data['parts'] as $row) {
                if ($row[0] !== $id && strcasecmp($row[6], $code) === 0) {
                    throw new PartsEquipmentError('这个配件关联编号已存在。', 422);
                }
            }
        }
        return $code;
    }

    private function nextPartCode(string $prefix): string
    {
        $used = array_fill_keys(array_column($this->data['parts'], 6), true);
        $code = $prefix;
        for ($suffix = 2; isset($used[$code]); $suffix++) {
            $code = sprintf('%s_%02d', $prefix, $suffix);
        }
        return $code;
    }

    private function productInfo(array $fields, array $old = []): array
    {
        $url = self::text($fields, 'productUrl', 2000, '购买链接');
        if ($url !== '' && (!preg_match('#^https?://#i', $url) || !filter_var($url, FILTER_VALIDATE_URL))) {
            throw new PartsEquipmentError('请输入 http 或 https 开头的商品链接。', 422);
        }
        $image = $fields['storedImage'] ?? (!empty($fields['removeProductImage']) ? '' : ($old['image'] ?? ''));
        return [
            'price' => $this->money($fields, 'productPrice', '参考价格'),
            'url' => $url,
            'image' => $image,
        ];
    }

    private function catalogue(string $action, string $id, array $fields): array
    {
        if ($action === 'addProduct') {
            $id = $this->nextId('WG-');
            $name = self::text($fields, 'name', 60, '商品名称', true);
            array_unshift($this->data['products'], ['id' => $id, 'name' => $name, 'info' => $this->productInfo($fields), 'originPlatform' => $this->originPlatform]);
            return ['新增配件商品', $id, $name];
        }
        if ($action === 'editCatalog') {
            $index = $this->index('products', $id);
            $row = &$this->data['products'][$index];
            $row['name'] = self::text($fields, 'name', 60, '商品名称', true);
            $row['info'] = $this->productInfo($fields, $row['info']);
            return ['修改配件商品', $id, $row['name']];
        }
        if ($action === 'addPart') {
            $name = self::text($fields, 'name', 60, '配件名称', true);
            $unit = self::text($fields, 'unit', 12, '单位', true);
            $spec = self::text($fields, 'spec', 120, '规格');
            $minimum = $this->countField($fields + ['minimum' => '0'], 'minimum', '低库存预警值', 0);
            $initialQty = ($fields['initialQty'] ?? '') === ''
                ? 0 : $this->countField($fields, 'initialQty', '初始库存', 0);
            $now = new DateTimeImmutable('now', $this->zone);
            $code = $this->partCode($fields);
            if ($code === '') {
                $code = $this->nextPartCode($now->format('Y_m_d_Hi'));
            }
            $id = $this->nextId('PJ-RC-', 4);
            $this->data['parts'][] = [$id, $name, $unit, '', 0, $minimum, $code, $this->nextId('WG-'), [], $spec];
            $details = $name . ' · ' . $spec . ' · ' . $unit;
            if ($initialQty > 0) {
                $this->movement('in', [
                    'date' => $now->format('Y-m-d'),
                    'part' => $id,
                    'qty' => $initialQty,
                    'partner' => '期初库存',
                ]);
                $details .= ' · 期初库存 ' . $initialQty . ' ' . $unit;
            }
            return ['新增配件', $id, $details];
        }
        $index = $this->index('parts', $id);
        $part = &$this->data['parts'][$index];
        if ($action === 'editProduct') {
            $part[8] = $this->productInfo($fields, $part[8]);
            return ['修改商品资料', $part[7], $part[1]];
        }
        $details = $part[1];
        $part[1] = self::text($fields, 'name', 60, '配件名称', true);
        $part[2] = self::text($fields, 'unit', 12, '单位', true);
        $part[5] = $this->countField($fields, 'minimum', '低库存预警值', 0);
        $part[6] = $this->partCode($fields, $id);
        $part[9] = self::text($fields, 'spec', 120, '规格');
        return ['修改配件', $id, $details . ' → ' . $part[1] . ' · ' . $part[9] . ' · ' . $part[2]];
    }

    private function newMove(string $kind, string $part, int $qty, string $date, array $fields): array
    {
        $move = [
            'id' => $this->nextId($kind === '入库' ? 'RK-' : 'CK-'),
            'date' => $date,
            'kind' => $kind,
            'originPlatform' => $this->originPlatform,
            'part' => $part,
            'qty' => $qty,
        ] + $fields;
        array_unshift($this->data['moves'], $move);
        return $move;
    }

    private function movement(string $action, array $fields): array
    {
        $date = $this->date($fields, 'date');
        $partId = self::text($fields, 'part', 40, '配件', true);
        $qty = $this->countField($fields, 'qty', '数量');
        $isIn = $action === 'in';
        $device = self::text($fields, 'device', 45, '关联设备');
        if ($device !== '') {
            $this->index('devices', $device);
        }
        $part = $this->adjustStock($partId, $isIn ? $qty : -$qty);
        $move = $this->newMove($isIn ? '入库' : '出库', $partId, $qty, $date, $this->partner($fields, $isIn) + [
            'note' => self::text($fields, 'note', 200, '用途或备注'),
            'platform' => $this->platform($fields),
            'device' => $device,
            'takenBy' => self::text($fields, 'takenBy', 60, '领用人'),
            'source' => $action === 'use' ? 'directUse' : '',
        ]);
        $label = ['in' => '登记入库', 'out' => '登记出库', 'use' => '登记库存领用'][$action];
        return [$label, $move['id'], $part[1] . ' · ' . $qty . ' ' . $part[2] . ' · ' . $move['partner'] . ' · ' . $move['note'], $device];
    }

    private function allocated(string $moveId, string $exceptShipment = ''): array
    {
        $shipped = 0;
        $repaired = 0;
        foreach ($this->data['shipments'] as $row) {
            if (empty($row['deleted']) && $row['id'] !== $exceptShipment) {
                foreach ($row['stockItems'] as $item) {
                    if ($item['moveId'] === $moveId) {
                        $shipped += $item['qty'];
                    }
                }
            }
        }
        foreach ($this->data['repairs'] as $row) {
            if (empty($row['deleted'])) {
                foreach ($row['materials'] as $item) {
                    if (($item['moveId'] ?? '') === $moveId) {
                        $repaired += $item['qty'];
                    }
                }
            }
        }
        return [$shipped, $repaired];
    }

    private function editMove(string $id, array $fields): array
    {
        $index = $this->index('moves', $id);
        $row = &$this->data['moves'][$index];
        if (!empty($row['repairId'])) {
            throw new PartsEquipmentError('请在关联维修单中更正这笔领料。', 422);
        }
        $qty = $this->countField($fields, 'qty', '数量');
        [$shipped, $repaired] = $this->allocated($id);
        $used = array_sum(array_column($row['followups'] ?? [], 'qty'));
        if ($qty < $repaired + max($shipped, $used)) {
            throw new PartsEquipmentError('数量不能低于已关联的发货、维修或下游使用数量。', 422);
        }
        $date = $this->date($fields, 'date');
        if (($shipped || $repaired || $used) && $date !== $row['date']) {
            throw new PartsEquipmentError('已关联后续业务，请先处理关联记录再修改日期。', 422);
        }
        $oldQty = $row['qty'];
        $oldPartner = $row['partner'];
        $change = $qty - $oldQty;
        $this->adjustStock($row['part'], $row['kind'] === '入库' ? $change : -$change);
        $row = array_replace($row, $this->partner($fields, $row['kind'] === '入库'), [
            'date' => $date,
            'qty' => $qty,
            'note' => self::text($fields, 'note', 200, '用途或备注'),
            'platform' => $this->platform($fields),
            'takenBy' => self::text($fields, 'takenBy', 60, '领用人'),
        ]);
        return ['修改' . $row['kind'], $id, '数量 ' . $oldQty . ' → ' . $qty . ' · 去向 ' . $oldPartner . ' → ' . $row['partner']];
    }

    private function followup(string $id, array $fields): array
    {
        $index = $this->index('moves', $id);
        $row = &$this->data['moves'][$index];
        if ($row['kind'] !== '出库' || !empty($row['repairId']) || ($row['source'] ?? '') === 'directUse') {
            throw new PartsEquipmentError('请选择可补记使用情况的出库记录。', 422);
        }
        $qty = $this->countField($fields, 'qty', '使用数量');
        [, $repaired] = $this->allocated($id);
        $used = array_sum(array_column($row['followups'] ?? [], 'qty'));
        if ($qty > $row['qty'] - $repaired - $used) {
            throw new PartsEquipmentError('用量超过剩余可登记数量。', 422);
        }
        $date = $this->date($fields, 'date');
        if ($date < $row['date']) {
            throw new PartsEquipmentError('使用日期需在出库当天或之后。', 422);
        }
        $device = self::text($fields, 'device', 45, '关联设备');
        if ($device !== '') {
            $this->index('devices', $device);
        }
        $relatedRepair = self::text($fields, 'relatedRepair', 40, '关联维修单');
        if ($relatedRepair !== '') {
            $this->index('repairs', $relatedRepair);
        }
        $purpose = self::text($fields, 'purpose', 200, '用途');
        $row['followups'][] = $this->partner($fields) + [
            'originPlatform' => $this->originPlatform,
            'date' => $date, 'qty' => $qty, 'purpose' => $purpose,
            'platform' => $this->platform($fields), 'device' => $device, 'relatedRepair' => $relatedRepair,
        ];
        return ['补记耗材使用', $id, $qty . ' · ' . $purpose . ' · ' . $relatedRepair, $device];
    }

    private function returnShipments(): array
    {
        $links = [];
        foreach ($this->data['shipments'] as $shipment) {
            if (empty($shipment['deleted']) && !empty($shipment['returnId'])) {
                $links[$shipment['returnId']] = $shipment;
            }
        }
        return $links;
    }

    private static function sameVehicle(array $left, array $right): bool
    {
        $source = static function (array $row): string {
            return ($row['vehiclePlatform'] ?? '') ?: (($row['platform'] ?? '') ?: 'RC');
        };
        return $source($left) === $source($right) && strcasecmp((string)($left['device'] ?? ''), (string)($right['device'] ?? '')) === 0;
    }

    public static function shipmentVehicles(array $row): array
    {
        if (isset($row['vehicles'])) {
            return $row['vehicles'];
        }
        if (($row['device'] ?? '') === '') {
            return [];
        }
        return [['device'=>$row['device'], 'deviceName'=>$row['deviceName'] ?? '',
            'vehiclePlatform'=>($row['vehiclePlatform'] ?? '') ?: (($row['platform'] ?? '') ?: 'RC'),
            'vehicleLinked'=>$row['vehicleLinked'] ?? (($row['deviceName'] ?? '') !== '')]];
    }

    private static function shipmentHasVehicle(array $shipment, array $vehicle): bool
    {
        foreach (self::shipmentVehicles($shipment) as $member) {
            if (self::sameVehicle($member, $vehicle)) return true;
        }
        return false;
    }

    private function laterReturn(array $intake): ?array
    {
        $next = null;
        foreach ($this->data['returns'] as $candidate) {
            if (empty($candidate['deleted']) && self::sameVehicle($intake, $candidate)
                && [$candidate['when'], $candidate['id']] > [$intake['when'], $intake['id']]
                && ($next === null || $candidate['when'] < $next['when'])) {
                $next = $candidate;
            }
        }
        return $next;
    }

    private function latestReturn(array $vehicle, string $by = '', string $beforeId = ''): ?array
    {
        $latest = null;
        foreach ($this->data['returns'] as $row) {
            if (empty($row['deleted']) && ($by === '' || $row['when'] <= $by) && self::sameVehicle($row, $vehicle)
                && ($beforeId === '' || [$row['when'], $row['id']] < [$by, $beforeId])
                && ($latest === null || [$row['when'], $row['id']] > [$latest['when'], $latest['id']])) {
                $latest = $row;
            }
        }
        return $latest;
    }

    // Before transfers had an explicit link, staff could register the next shipment independently.
    private function legacyShipmentRecorded(array $intake, string $by): bool
    {
        if (isset($intake['storageType'])) {
            return false;
        }
        foreach ($this->data['shipments'] as $row) {
            if (empty($row['deleted']) && empty($row['returnId']) && $row['when'] <= $by
                && [$row['when'], $row['id']] > [$intake['when'], $intake['id']] && self::shipmentHasVehicle($row, $intake)) {
                return true;
            }
        }
        return false;
    }

    private function shipment(string $action, string $id, array $fields): array
    {
        $editing = $action === 'editShip';
        $old = $editing ? $this->data['shipments'][$this->index('shipments', $id)] : [];
        $returnId = $action === 'dispatchReturn' ? $id : ($old['returnId'] ?? '');
        $when = $this->date($fields, 'when', true);
        $items = self::text($fields, 'items', 250, '其他发货内容');
        $links = $this->returnShipments();
        if ($returnId !== '') {
            $intake = $this->data['returns'][$this->index('returns', $returnId)];
            if (isset($links[$returnId]) && (!$editing || $links[$returnId]['id'] !== $id)) {
                throw new PartsEquipmentError('这条暂存记录已转发，请刷新查看发货单。', 409);
            }
            $next = $this->laterReturn($intake);
            if ($when < $intake['when'] || ($next && $when > $next['when'])) {
                throw new PartsEquipmentError('转发时间须在本次收件和下一次寄回之间。', 422);
            }
            $vehicle = array_intersect_key(self::platformDefaults($intake), array_flip(['device', 'deviceName', 'vehiclePlatform', 'vehicleLinked']));
            $venuePlatform = $this->platform($fields, 'rcVenuePlatform');
            $vehicle['platform'] = $this->platform($fields) ?: ($venuePlatform ?: (($intake['platform'] ?? '') ?: $vehicle['vehiclePlatform']));
            if ($venuePlatform !== '' && $venuePlatform !== $vehicle['platform']) {
                throw new PartsEquipmentError('请选择收货平台对应的加盟商场地。', 422);
            }
        } else {
            if (!isset($fields['rcShipmentVehicles']) && count(self::shipmentVehicles($old)) > 1) {
                throw new PartsEquipmentError('此发货单含多辆车，请刷新页面后再修改。', 422);
            }
            if (isset($fields['rcShipmentVehicles'])) {
                $vehicles = $fields['rcShipmentVehicles'];
                $vehicle = array_intersect_key($vehicles[0] ?? $this->vehicle([]),
                    array_flip(['device', 'deviceName', 'vehiclePlatform', 'vehicleLinked']));
                $vehicle['platform'] = $this->platform($fields);
            } else {
                $vehicle = $this->vehicle($fields);
                $vehicles = self::shipmentVehicles($vehicle);
            }
            foreach ($vehicles as $member) {
                if ($editing && $old['when'] === $when && self::shipmentHasVehicle($old, $member)) continue;
                $intake = $this->latestReturn($member, $when);
                $departure = $intake ? ($links[$intake['id']]['when'] ?? '') : '';
                if ($intake && ($departure === '' || $when < $departure) && !$this->legacyShipmentRecorded($intake, $when)) {
                    throw new PartsEquipmentError('车辆 ' . $member['device'] . ' 正在暂存，请从寄回记录点「发给新加盟商」。', 422);
                }
            }
        }
        $linkedMoves = $fields['stockItems'] ?? [];
        if (!is_array($linkedMoves) || count($linkedMoves) > 100) {
            throw new PartsEquipmentError('请选择有效的出库记录。', 422);
        }
        $stockItems = [];
        $seen = [];
        foreach ($linkedMoves as $selection) {
            if (!is_array($selection)) {
                throw new PartsEquipmentError('请选择有效的出库记录。', 422);
            }
            $moveId = self::text($selection, 'moveId', 40, '出库编号', true);
            $move = $this->data['moves'][$this->index('moves', $moveId)];
            if (isset($seen[$moveId]) || $move['kind'] !== '出库' || !empty($move['repairId'])
                || ($move['source'] ?? '') === 'directUse' || $move['date'] > substr($when, 0, 10)) {
                throw new PartsEquipmentError('这笔出库记录无法关联本次发货。', 422);
            }
            $seen[$moveId] = true;
            $qty = $this->countField($selection, 'qty', '发货数量');
            [$shipped, $repaired] = $this->allocated($moveId, $editing ? $id : '');
            if ($qty > $move['qty'] - $shipped - $repaired) {
                throw new PartsEquipmentError('出库单 ' . $moveId . ' 的剩余可发数量不足。', 422);
            }
            $part = $this->data['parts'][$this->index('parts', $move['part'])];
            $stockItems[] = ['moveId' => $moveId, 'part' => $part[0], 'name' => $part[1], 'unit' => $part[2], 'qty' => $qty];
        }
        if ($vehicle['device'] === '' && $items === '' && !$stockItems) {
            throw new PartsEquipmentError('请选择已出库配件、填写车辆序列号或填写其他发货内容。', 422);
        }
        $row = $this->partner($fields, true) + $vehicle + [
            'when' => $when,
            'region' => self::text($fields, 'region', 240, '收货地址', $returnId === ''),
            'carrier' => self::text($fields, 'carrier', 80, '物流公司', $returnId === ''),
            'tracking' => self::text($fields, 'tracking', 80, '运单号', true),
            'note' => self::text($fields, 'note', 200, '备注'),
            'items' => $items,
            'stockItems' => $stockItems,
        ];
        $before = '';
        $row['vehicles'] = $returnId === '' ? $vehicles : self::shipmentVehicles($vehicle);
        if ($returnId !== '') {
            $row['returnId'] = $returnId;
            if ($editing && $next && ($row['platform'] !== $old['platform'] || $row['venueId'] !== $old['venueId']
                || $row['venuePlatform'] !== $old['venuePlatform'] || $row['partner'] !== $old['partner'])) {
                throw new PartsEquipmentError('已有后续寄回记录，无法更改这笔转发的收货方。', 422);
            }
        }
        if ($editing) {
            $index = $this->index('shipments', $id);
            $before = $old['partner'] . ' · ' . $old['tracking'] . ' → ';
            $this->data['shipments'][$index] = array_replace($old, $row);
        } else {
            $id = $this->nextId('RC-YK-CL-', 8);
            array_unshift($this->data['shipments'], ['id' => $id, 'originPlatform' => $this->originPlatform] + $row);
        }
        $label = $editing ? '修改发货' : ($returnId !== '' ? '暂存设备转发' : '登记发货');
        $vehicleSummary = count($row['vehicles']) > 1 ? count($row['vehicles']) . ' 辆车' : $row['device'];
        $detail = $before . $row['partner'] . ' · ' . $row['tracking'] . ' · ' . $vehicleSummary;
        if ($returnId !== '') {
            $detail = '暂存单 ' . $returnId . ' · 原寄回方 ' . $intake['partner'] . ' · 收货方 ' . $detail;
        }
        return [$label, $id, $detail, $row['device']];
    }

    private function intake(string $action, string $id, array $fields): array
    {
        $id = $action === 'editRepair' ? $id : '';
        $vehicle = $this->vehicle($fields, true);
        $serial = $vehicle['device'];
        $when = $this->date($fields, 'when', true);
        $row = $this->partner($fields, true) + $vehicle + [
            'when' => $when,
            'region' => self::text($fields, 'region', 240, '寄回地址'),
            'inbound' => self::text($fields, 'inbound', 80, '寄回运单号'),
            'note' => self::text($fields, 'note', 200, '备注'),
        ];
        if ($action === 'companyReturn') {
            $row['storageType'] = $this->storageType($fields);
            $prior = $this->latestReturn($row);
            if ($prior) {
                $previousShip = $this->returnShipments()[$prior['id']] ?? null;
                if ($when < $prior['when'] || ($previousShip && $when < $previousShip['when'])) {
                    throw new PartsEquipmentError('本次收件时间不能早于上次暂存转发。', 422);
                }
                if (!$previousShip && !$this->legacyShipmentRecorded($prior, $when)) {
                    throw new PartsEquipmentError('这台设备已在暂存中，暂存单 ' . $prior['id'] . '。', 422);
                }
            }
            $id = $this->nextId('RC-YK-CL-', 8);
            array_unshift($this->data['returns'], ['id' => $id, 'originPlatform' => $this->originPlatform] + $row);
            return [$row['storageType'] === 'temporary' ? '登记加盟商寄回暂存' : '登记公司留存', $id, $serial . ' · ' . $row['partner'], $serial];
        }
        foreach ($this->data['repairs'] as $old) {
            if ($old['id'] !== $id && empty($old['deleted']) && empty($old['dispatch'])
                && ($old['vehiclePlatform'] ?? (($old['platform'] ?? '') ?: 'RC')) === $row['vehiclePlatform']
                && strcasecmp($old['device'], $serial) === 0) {
                throw new PartsEquipmentError('这台车已有未返寄的维修单 ' . $old['id'] . '。', 422);
            }
        }
        $row['issue'] = self::text($fields, 'issue', 240, '故障或改车说明', true);
        if ($action === 'editRepair') {
            $index = $this->index('repairs', $id);
            $repair = &$this->data['repairs'][$index];
            if (!empty($repair['completed']) && $when > $repair['completed']) {
                throw new PartsEquipmentError('收件时间不能晚于完工时间。', 422);
            }
            $repair = array_replace($repair, $row);
        } else {
            $id = $this->nextId('RC-YK-CL-', 8);
            array_unshift($this->data['repairs'], ['id' => $id, 'originPlatform' => $this->originPlatform, 'materials' => []] + $row);
        }
        return [$action === 'repair' ? '登记寄修收件' : '修改寄修收件', $id, $serial . ' · ' . $row['partner'] . ' · ' . $row['issue'], $serial];
    }

    private function repairStep(string $action, string $id, array $fields): array
    {
        $index = $this->index('repairs', $id);
        $row = &$this->data['repairs'][$index];
        if ($action === 'finishRepair') {
            if (!empty($row['completed'])) {
                throw new PartsEquipmentError('这张维修单已登记完工。', 422);
            }
            $when = $this->date($fields, 'when', true);
            if ($when < $row['when']) {
                throw new PartsEquipmentError('完工时间不能早于收件时间。', 422);
            }
            $row['completed'] = $when;
            $row['result'] = self::text($fields, 'result', 250, '维修处理结果', true);
            $row['serviceFee'] = $this->money($fields, 'serviceFee', '维修服务费') ?? 0;
            return ['登记维修完成', $id, $row['device'] . ' · ' . $row['result'], $row['device']];
        }
        if ($action === 'repairDispatch') {
            if (empty($row['completed']) || !empty($row['dispatch'])) {
                throw new PartsEquipmentError('请核对维修单的完工和返寄状态。', 422);
            }
            $when = $this->date($fields, 'when', true);
            if ($when < $row['completed']) {
                throw new PartsEquipmentError('返寄时间不能早于完工时间。', 422);
            }
            $row['dispatch'] = $this->partner($fields, true) + [
                'originPlatform' => $this->originPlatform,
                'when' => $when,
                'region' => self::text($fields, 'region', 240, '返寄地址'),
                'carrier' => self::text($fields, 'carrier', 80, '物流公司', true),
                'tracking' => self::text($fields, 'tracking', 80, '返寄运单号', true),
                'note' => self::text($fields, 'note', 200, '备注'),
            ];
            return ['登记维修返寄', $id, $row['device'] . ' · ' . $row['dispatch']['tracking'], $row['device']];
        }
        if (!empty($row['completed'])) {
            throw new PartsEquipmentError('维修单完工后，领料记录已锁定。', 422);
        }
        $qty = $this->countField($fields, 'qty', '用量');
        $price = $this->money($fields, 'price', '单价') ?? 0;
        if ($action === 'repairSelf') {
            $name = self::text($fields, 'item', 80, '自购配件名称', true);
            $unit = self::text($fields, 'unit', 12, '单位', true);
            $row['materials'][] = [
                'source' => 'self', 'originPlatform' => $this->originPlatform, 'name' => $name,
                'unit' => $unit, 'qty' => $qty, 'price' => $price,
            ];
            return ['登记维修自购配件', $id, $name . ' · ' . $qty . ' ' . $unit, $row['device']];
        }
        $moveId = self::text($fields, 'moveId', 40, '出库编号');
        $createdMove = $moveId === '';
        if ($createdMove) {
            $partId = self::text($fields, 'part', 40, '配件', true);
            $part = $this->adjustStock($partId, -$qty);
            $move = $this->newMove('出库', $partId, $qty, (new DateTimeImmutable('now', $this->zone))->format('Y-m-d'), [
                'partner' => $row['partner'], 'venueId' => $row['venueId'] ?? 0,
                'venuePlatform' => $row['venuePlatform'] ?? (empty($row['venueId']) ? '' : 'RC'),
                'note' => '维修领料', 'repairId' => $id, 'platform' => $row['platform'],
            ]);
            $moveId = $move['id'];
        } else {
            $move = $this->data['moves'][$this->index('moves', $moveId)];
            if ($move['kind'] !== '出库' || !empty($move['repairId']) || ($move['source'] ?? '') === 'directUse') {
                throw new PartsEquipmentError('请选择可关联的出库记录。', 422);
            }
            [$shipped, $repaired] = $this->allocated($moveId);
            $used = array_sum(array_column($move['followups'] ?? [], 'qty'));
            if ($qty > $move['qty'] - $repaired - max($shipped, $used)) {
                throw new PartsEquipmentError('出库单剩余可关联用量不足。', 422);
            }
            $part = $this->data['parts'][$this->index('parts', $move['part'])];
        }
        $row['materials'][] = [
            'source' => 'stock', 'originPlatform' => $this->originPlatform, 'part' => $part[0], 'name' => $part[1], 'unit' => $part[2],
            'qty' => $qty, 'price' => $price, 'moveId' => $moveId, 'createdMove' => $createdMove,
        ];
        return ['登记维修库存配件', $id, $part[1] . ' · ' . $qty . ' ' . $part[2] . ' · ' . $moveId, $row['device']];
    }

    private function storageType(array $fields): string
    {
        // Clients from the first release only had "归公司留存".
        $type = $fields['storageType'] ?? 'company';
        if (!in_array($type, ['temporary', 'company'], true)) {
            throw new PartsEquipmentError('请选择有效的留存标记。', 422);
        }
        return $type;
    }

    private function equipment(string $action, string $id, array $fields): array
    {
        if ($action === 'addDevice') {
            $id = $this->nextId('SB-', 3);
            $name = self::text($fields, 'name', 60, '设备名称', true);
            $this->data['devices'][] = [$id, $name];
            return ['新增台账设备', $id, $name, $id];
        }
        $index = $this->index('devices', $id);
        $device = &$this->data['devices'][$index];
        if ($action === 'editDevice') {
            $before = $device[1];
            $device[1] = self::text($fields, 'name', 60, '设备名称', true);
            return ['修改台账设备', $id, $before . ' → ' . $device[1], $id];
        }
        $active = null;
        foreach ($this->data['history'] as $i => $entry) {
            if ($entry['device'] === $id && $entry['end'] === '') {
                $active = $i;
                break;
            }
        }
        if ($action === 'assign') {
            if ($active !== null) {
                throw new PartsEquipmentError('这台设备已有未归还的领用记录。', 422);
            }
            $date = $this->date($fields, 'date');
            foreach ($this->data['history'] as $entry) {
                if ($entry['device'] === $id && $entry['end'] > $date) {
                    throw new PartsEquipmentError('领用日期不能早于上次归还。', 422);
                }
            }
            $entry = $this->partner($fields, true) + [
                'originPlatform' => $this->originPlatform,
                'date' => $date, 'device' => $id, 'end' => '', 'platform' => $this->platform($fields),
                'note' => self::text($fields, 'note', 200, '备注'),
            ];
            array_unshift($this->data['history'], $entry);
            return ['设备领用', $id, $device[1] . ' · ' . $entry['partner'], $id];
        }
        if ($active === null) {
            throw new PartsEquipmentError('这台设备没有未归还的领用记录。', 422);
        }
        $entry = &$this->data['history'][$active];
        if ($action === 'editPartner') {
            $entry = array_replace($entry, $this->partner($fields, true));
            return ['修改设备领用方', $id, $entry['partner'], $id];
        }
        if ($action === 'editPlatform') {
            $entry['platform'] = $this->platform($fields);
            return ['修改设备使用平台', $id, $entry['platform'], $id];
        }
        $date = $this->date($fields, 'date');
        if ($date < $entry['date']) {
            throw new PartsEquipmentError('归还日期不能早于领用日期。', 422);
        }
        $entry['end'] = $date;
        return ['设备归还', $id, $device[1] . ' · ' . $entry['partner'] . ' · ' . $date, $id, 'businessPlatform' => $entry['platform'] ?? ''];
    }

    private function cancel(string $action, string $id, array $fields): array
    {
        if (self::text($fields, 'confirmDelete', 10, '确认文字') !== '撤销') {
            throw new PartsEquipmentError('请输入「撤销」确认。', 422);
        }
        [$list, $label] = self::CANCELLATIONS[$action];
        $index = $this->index($list, $id);
        $row = &$this->data[$list][$index];
        switch ($action) {
            case 'deleteCompanyReturn':
                if (isset($this->returnShipments()[$id])) {
                    throw new PartsEquipmentError('请先撤销关联的转发单，再撤销暂存收件。', 422);
                }
                $row['deleted'] = true;
                break;
            case 'deleteShipment':
                if (!empty($row['returnId'])) {
                    $intake = $this->data['returns'][$this->index('returns', $row['returnId'])];
                    if ($this->laterReturn($intake)) {
                        throw new PartsEquipmentError('已有后续寄回，请先处理后续记录。', 422);
                    }
                }
                $row['deleted'] = true;
                break;
            case 'deletePart':
                if ($row[4] !== 0) {
                    throw new PartsEquipmentError('库存为零时才可撤下该配件。', 422);
                }
                foreach ($this->data['moves'] as $move) {
                    if ($move['part'] === $id && empty($move['deleted'])) {
                        throw new PartsEquipmentError('这项配件有出入库流水，请保留供追溯。', 422);
                    }
                }
                $this->data['deletedParts'][] = $id;
                break;
            case 'deleteDevice':
                foreach ($this->data['history'] as $entry) {
                    if ($entry['device'] === $id && $entry['end'] === '') {
                        throw new PartsEquipmentError('请先登记设备归还。', 422);
                    }
                }
                $this->data['deletedDevices'][] = $id;
                break;
            case 'deleteMove':
                [$shipped, $repaired] = $this->allocated($id);
                if ($shipped || $repaired || !empty($row['repairId'])) {
                    throw new PartsEquipmentError('请先处理关联的发货或维修单。', 422);
                }
                $this->adjustStock($row['part'], $row['kind'] === '入库' ? -$row['qty'] : $row['qty']);
                $row['deleted'] = true;
                break;
            case 'deleteRepair':
                foreach ($row['materials'] as $item) {
                    if (!empty($item['createdMove'])) {
                        $i = $this->index('moves', $item['moveId']);
                        $this->adjustStock($item['part'], $item['qty']);
                        $this->data['moves'][$i]['deleted'] = true;
                    }
                }
                $row['deleted'] = true;
                break;
            default:
                $row['deleted'] = true;
        }
        $reason = self::text($fields, 'reason', 200, '撤销原因');
        return ['撤销' . $label, $id, $reason, '', true];
    }

    private function perform(string $action, string $id, array $fields): array
    {
        $business = $fields['platform'] ?? '';
        $input = $fields;
        $page = 'stock';
        if (in_array($action, ['addPart', 'edit', 'editProduct', 'addProduct', 'editCatalog'], true)) {
            $page = in_array($action, ['addProduct', 'editCatalog'], true) ? 'products' : 'stock';
            $event = $this->catalogue($action, $id, $fields);
        } elseif (in_array($action, ['in', 'out', 'use'], true)) {
            $page = $action === 'use' ? 'usage' : 'moves';
            $event = $this->movement($action, $fields);
        } elseif ($action === 'editMove') {
            $page = 'moves';
            $event = $this->editMove($id, $fields);
        } elseif ($action === 'traceFollowup') {
            $page = 'usage';
            $event = $this->followup($id, $fields);
        } elseif (in_array($action, ['ship', 'editShip', 'dispatchReturn'], true)) {
            $page = 'shipping';
            $event = $this->shipment($action, $id, $fields);
            $input = $this->data['shipments'][$this->index('shipments', $event[1])];
            $business = $input['platform'];
        } elseif (in_array($action, ['repair', 'editRepair', 'companyReturn'], true)) {
            $page = 'repairs';
            $event = $this->intake($action, $id, $fields);
            $list = $action === 'companyReturn' ? 'returns' : 'repairs';
            $input = $this->data[$list][$this->index($list, $event[1])];
            $business = $input['platform'];
        } elseif ($action === 'editReturnMark') {
            $page = 'repairs';
            $row = &$this->data['returns'][$this->index('returns', $id)];
            $row['storageType'] = $this->storageType($fields);
            $row['note'] = self::text($fields, 'note', 200, '备注/故障描述');
            $event = ['修改寄回留存资料', $id, $row['device'] . ' · ' . $row['partner'], $row['device']];
            unset($row);
        } elseif (in_array($action, ['finishRepair', 'repairDispatch', 'repairStock', 'repairSelf'], true)) {
            $page = 'repairs';
            $event = $this->repairStep($action, $id, $fields);
            $business = $this->data['repairs'][$this->index('repairs', $id)]['platform'] ?? '';
        } elseif (in_array($action, ['addDevice', 'editDevice', 'assign', 'return', 'editPartner', 'editPlatform'], true)) {
            $page = 'usage';
            $event = $this->equipment($action, $id, $fields);
        } elseif (in_array($action, ['exportReturns', 'exportBackup', 'exportPeriod'], true)) {
            $page = $action === 'exportReturns' ? 'repairs' : 'overview';
            $event = $this->exportEvent($action, $fields);
        } elseif ($action === 'restoreRisk') {
            $event = $this->restoreRisk($id, $fields);
            $page = $event['page'];
        } elseif ($action === 'setRiskRestoreEnabled') {
            $event = $this->setRiskRestoreEnabled($fields);
            $page = 'staff';
        } else {
            if (!isset(self::CANCELLATIONS[$action])) {
                throw new PartsEquipmentError('操作不可用。', 422);
            }
            $page = self::CANCELLATIONS[$action][2];
            $event = $this->cancel($action, $id, $fields);
        }
        return [$page, $event, $business, $input];
    }

    public function apply(string $action, string $id, array $fields, array $actor): array
    {
        $this->originPlatform = $this->platform($actor, 'originPlatform') ?: 'RC';
        if ($action === 'reviewRisk') {
            return $this->reviewRisk($id, $fields, $actor);
        }
        $isEdit = isset(self::EDIT_LISTS[$action]);
        $before = $this->auditSnapshot($action, $id);
        $original = $isEdit ? $this->editInput($action, $id) : [];
        [$page, $event, $business, $input] = $this->perform($action, $id, $fields);
        $audit = [
            'at' => (new DateTimeImmutable('now', $this->zone))->format('Y-m-d H:i:s'),
            'page' => $page, 'action' => $event[0], 'code' => $event[1], 'detail' => $event[2],
            'linkedDevice' => $event[3] ?? '', 'risk' => $isEdit ? '修改记录' : (!empty($event[4]) ? '撤销记录' : ''),
            'operator' => $actor['displayName'], 'operatorId' => $actor['id'], 'originPlatform' => $this->originPlatform,
        ];
        if (!empty($event[4])) {
            $audit['previous'] = $before;
            $audit['cancelAction'] = $action;
        } elseif ($before) {
            $after = $this->auditSnapshot($action, $id);
            foreach (array_keys($before + $after) as $label) {
                if (($before[$label] ?? '') !== ($after[$label] ?? '')) {
                    $audit['changes'][$label] = [$before[$label] ?? '', $after[$label] ?? ''];
                }
            }
        }
        if ($isEdit) {
            $updated = $this->editInput($action, $id);
            $changed = [];
            foreach ($original as $key => $value) {
                if ($value !== $updated[$key]) $changed[$key] = $value;
            }
            if ($changed) {
                $audit['editUndo'] = ['action'=>$action, 'target'=>$id, 'before'=>$changed, 'afterHash'=>self::editHash($updated)];
            }
            $audit['editAction'] = $action;
        }
        if ($action === 'restoreRisk') {
            $audit['restoredKey'] = $id;
            if (!empty($event['changes'])) $audit['changes'] = $event['changes'];
            if ($event[0] === '恢复配件') {
                // Preserve the matching archive's identity before it becomes editable again.
                $audit['partArchive'] = self::partIdentity($this->data['parts'][$this->index('parts', $event[1])]);
            }
        }
        $business = $event['businessPlatform'] ?? $business;
        if (isset($event['exportRange'])) {
            $audit['exportRange'] = $event['exportRange'];
        }
        $audit['businessPlatform'] = in_array($business, self::PLATFORMS, true) ? $business : ($before['使用平台'] ?? $this->originPlatform);
        $audit['input'] = self::auditLabels($input);
        array_unshift($this->data['audit'], $audit);
        return $audit;
    }

    private static function auditLabels(array $row): array
    {
        $labels = ['platform'=>'使用平台', 'when'=>'业务时间', 'date'=>'业务日期', 'name'=>'名称', 'spec'=>'规格',
            'unit'=>'单位', 'qty'=>'数量', 'minimum'=>'低库存预警值', 'partCode'=>'关联编号', 'part'=>'配件编号',
            'partner'=>'场地或去向', 'venuePlatform'=>'场地平台', 'device'=>'设备编号', 'deviceName'=>'设备名称',
            'vehiclePlatform'=>'设备来源平台', 'takenBy'=>'领用人', 'region'=>'地址', 'returnId'=>'来源暂存单',
            'carrier'=>'物流公司', 'tracking'=>'发货运单', 'inbound'=>'寄回运单', 'issue'=>'故障描述',
            'note'=>'备注', 'purpose'=>'用途', 'result'=>'维修结果', 'item'=>'自购配件', 'moveId'=>'关联出库',
            'relatedRepair'=>'关联维修单', 'price'=>'单价', 'serviceFee'=>'维修服务费', 'reason'=>'撤销原因',
            'items'=>'其他发货内容', 'productPrice'=>'参考价格', 'productUrl'=>'购买链接', 'initialQty'=>'初始库存'];
        $values = [];
        if (isset($row['storageType'])) {
            $values['留存标记'] = $row['storageType'] === 'temporary' ? '加盟商寄回暂存' : '公司留存';
        }
        foreach ($labels as $key => $label) {
            if (isset($row[$key]) && is_scalar($row[$key]) && (string)$row[$key] !== '' && strlen((string)$row[$key]) <= 8000) {
                $values[$label] = (string)$row[$key];
            }
        }
        if (!empty($row['stockItems']) && is_array($row['stockItems'])) {
            $items = [];
            foreach (array_slice($row['stockItems'], 0, 100) as $item) {
                if (is_array($item) && isset($item['moveId'], $item['qty']) && is_scalar($item['moveId']) && is_scalar($item['qty'])) {
                    $items[] = $item['moveId'] . ' × ' . $item['qty'];
                }
            }
            $values['随货配件'] = implode('、', $items);
        }
        if (!empty($row['vehicles']) && is_array($row['vehicles'])) {
            $members = [];
            foreach ($row['vehicles'] as $member) {
                if (!is_array($member) || !is_string($member['vehiclePlatform'] ?? null)
                    || !is_string($member['device'] ?? null) || !is_string($member['deviceName'] ?? null)) continue;
                $description = [$member['vehiclePlatform'], $member['device'], $member['deviceName']];
                if (isset($member['sourceVenueId'])) {
                    $venue = (int)$member['sourceVenueId'];
                    $description[] = $venue ? '来源场地 #' . $venue . ' ' . ($member['sourceVenueName'] ?? '') : '未绑定场地';
                }
                $members[] = implode(' · ', array_filter($description, 'strlen'));
            }
            if ($members) $values['发货车辆清单'] = implode('、', $members);
        }
        return $values;
    }

    private function auditSnapshot(string $action, string $id): array
    {
        $lists = ['edit'=>'parts', 'editProduct'=>'parts', 'deletePart'=>'parts', 'editCatalog'=>'products',
            'deleteCatalog'=>'products', 'editShip'=>'shipments', 'deleteShipment'=>'shipments', 'editRepair'=>'repairs',
            'deleteRepair'=>'repairs', 'deleteCompanyReturn'=>'returns', 'editReturnMark'=>'returns', 'editMove'=>'moves', 'deleteMove'=>'moves',
            'editDevice'=>'devices', 'deleteDevice'=>'devices'];
        if ($action === 'editPartner' || $action === 'editPlatform') {
            foreach ($this->data['history'] as $entry) {
                if ($entry['device'] === $id && $entry['end'] === '') {
                    return self::auditLabels($entry);
                }
            }
        }
        if (!isset($lists[$action])) {
            return [];
        }
        $list = $lists[$action];
        $row = $this->data[$list][$this->index($list, $id)];
        if ($list === 'returns') {
            $row += ['storageType'=>'company'];
        }
        if ($list === 'devices') {
            return ['设备编号'=>$row[0], '名称'=>$row[1]];
        }
        $identifiers = [];
        if ($action === 'deletePart') {
            $identifiers['系统配件编号'] = $id;
            foreach ([6 => '关联编号', 9 => '规格'] as $position => $label) {
                if (isset($row[$position])) {
                    $identifiers[$label] = $row[$position];
                }
            }
        }
        if ($list === 'parts') {
            $row = ['name'=>$row[1], 'unit'=>$row[2], 'qty'=>$row[4], 'minimum'=>$row[5], 'partCode'=>$row[6] ?? '',
                'spec'=>$row[9] ?? '', 'info'=>$row[8] ?? []];
        }
        $values = $identifiers + self::auditLabels($row);
        if ($list === 'repairs') {
            if (!empty($row['completed'])) {
                $values['完工时间'] = $row['completed'];
            }
            if (!empty($row['dispatch'])) {
                $sent = $row['dispatch'];
                $values['返寄记录'] = implode(' · ', array_filter([$sent['when'] ?? '', $sent['partner'] ?? '', $sent['carrier'] ?? '', $sent['tracking'] ?? ''], 'strlen'));
            }
            foreach ($row['materials'] ?? [] as $index => $material) {
                $values['维修用料 ' . ($index + 1)] = implode(' · ', array_filter([
                    $material['name'] ?? $material['part'] ?? '', trim(($material['qty'] ?? '') . ' ' . ($material['unit'] ?? '')),
                    $material['moveId'] ?? (($material['source'] ?? '') === 'self' ? '自购' : ''),
                ], 'strlen'));
            }
        }
        if ($list === 'parts' || $list === 'products') {
            $info = $row['info'] ?? [];
            $values['购买链接'] = $info['url'] ?? '';
            $values['参考价格'] = isset($info['price']) ? number_format($info['price'] / 100, 2, '.', '') : '';
            $values['商品图片'] = empty($info['image']) ? '' : (strpos($info['image'], 'data:') === 0 ? '已上传' : $info['image']);
        }
        return $values;
    }

    private function exportBounds(array $fields, bool $required): array
    {
        $bounds = [];
        foreach (['start'=>'开始时间', 'end'=>'结束时间'] as $key => $label) {
            $value = self::text($fields, $key, 16, $label, $required);
            if ($value !== '') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->zone);
                if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
                    throw new PartsEquipmentError('请选择有效的' . $label . '。', 422);
                }
            }
            $bounds[$key] = $value;
        }
        if ($bounds['start'] !== '' && $bounds['end'] !== '' && $bounds['start'] > $bounds['end']) {
            throw new PartsEquipmentError('结束时间不能早于开始时间。', 422);
        }
        return $bounds;
    }

    private function withinExportBounds(string $value, array $bounds): bool
    {
        if ($bounds['start'] === '' && $bounds['end'] === '') {
            return true;
        }
        if (!preg_match('~^\d{4}[-/]\d{1,2}[-/]\d{1,2}(?:[ T]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$~iD', $value)) {
            return false;
        }
        try {
            $time = new DateTimeImmutable(str_replace('/', '-', $value), $this->zone);
        } catch (Exception $e) {
            return false;
        }
        $format = strpos($value, ':') === false ? 'Y-m-d' : 'Y-m-d\TH:i';
        $minute = $time->setTimezone($this->zone)->format($format);
        return ($bounds['start'] === '' || $minute >= substr($bounds['start'], 0, strlen($minute)))
            && ($bounds['end'] === '' || $minute <= substr($bounds['end'], 0, strlen($minute)));
    }

    private function exportEvent(string $action, array $fields): array
    {
        if ($action === 'exportBackup') {
            return ['导出数据备份', '数据备份与交接', '全部历史 · 全平台业务数据及操作记录'];
        }
        if ($action === 'exportPeriod') {
            $preset = self::text($fields, 'preset', 12, '导出范围', true);
            $labels = ['today'=>'今日', 'yesterday'=>'昨日', 'custom'=>'自定义时段'];
            if (!isset($labels[$preset])) {
                throw new PartsEquipmentError('请选择有效的导出范围。', 422);
            }
            if ($preset === 'custom') {
                $bounds = $this->exportBounds($fields, true);
            } else {
                $day = (new DateTimeImmutable($preset === 'today' ? 'today' : 'yesterday', $this->zone))->format('Y-m-d');
                $bounds = ['start'=>$day . 'T00:00', 'end'=>$day . 'T23:59'];
            }
            $detail = $labels[$preset] . ' · ' . str_replace('T', ' ', $bounds['start'] . ' 至 ' . $bounds['end']) . '（北京时间）';
            return ['导出时段交接记录', '数据备份与交接', $detail,
                'exportRange'=>['preset'=>$preset, 'timeZone'=>$this->zone->getName()] + $bounds];
        }
        $platform = $this->platform($fields);
        $scope = self::text($fields, 'status', 12, '暂存状态', true);
        if (!in_array($scope, ['held', 'sent', 'all'], true)) {
            throw new PartsEquipmentError('请选择有效的暂存状态。', 422);
        }
        $bounds = $this->exportBounds($fields, false);
        $links = $this->returnShipments();
        $count = 0;
        foreach ($this->data['returns'] as $row) {
            if (!empty($row['deleted']) || ($row['storageType'] ?? 'company') !== 'temporary'
                || ($platform !== '' && (($row['platform'] ?? '') ?: ($row['originPlatform'] ?? 'RC')) !== $platform)) {
                continue;
            }
            if (!$this->withinExportBounds($row['when'] ?? '', $bounds)
                && !$this->withinExportBounds($links[$row['id']]['when'] ?? '', $bounds)) {
                continue;
            }
            if ($scope === 'all' || ($scope === 'sent') === isset($links[$row['id']])) {
                $count++;
            }
        }
        $statuses = ['held'=>'暂存中', 'sent'=>'已转发', 'all'=>'全部状态'];
        $range = '';
        if ($bounds['start'] !== '' || $bounds['end'] !== '') {
            $range = ' · ' . str_replace('T', ' ', ($bounds['start'] ?: '不限') . ' 至 ' . ($bounds['end'] ?: '不限'))
                . '（北京时间）';
        }
        return ['导出寄回暂存', '寄回暂存', ($platform ?: '全部平台') . ' · ' . $statuses[$scope] . $range . ' · ' . $count . ' 条'];
    }
}
