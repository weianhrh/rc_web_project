<?php
declare(strict_types=1);

function partsSnapshot(mysqli $connection): array
{
    $row = partsRows($connection, 'SELECT revision, state_json FROM rc_parts_equipment_state WHERE id = 1')[0] ?? null;
    if (!$row) {
        throw new PartsEquipmentError('请先执行 RC 配件与设备管理的初始化 SQL。', 503);
    }
    $state = json_decode($row['state_json'], true, 100, JSON_THROW_ON_ERROR);
    if (!is_array($state)) {
        throw new RuntimeException('Invalid parts equipment state');
    }
    return ['revision' => (int)$row['revision'], 'ledger' => new PartsEquipmentLedger($state)];
}

function partsPlatformCode(array $fields, string $key): string
{
    $code = PartsEquipmentLedger::text($fields, $key, 10, '平台');
    if ($code !== '' && !in_array($code, PartsEquipmentLedger::PLATFORMS, true)) {
        throw new PartsEquipmentError('平台编号无效，请重新选择。', 422);
    }
    return $code;
}

function partsLookupResults(mysqli $connection, array $request): array
{
    $type = PartsEquipmentLedger::text($request, 'lookup', 20, '查询类型', true);
    if (!in_array($type, ['vehicles', 'venues'], true)) {
        throw new PartsEquipmentError('查询类型无效。', 422);
    }
    $query = PartsEquipmentLedger::text($request, 'q', 160, '搜索内容');
    $platform = partsPlatformCode($request, 'platform');
    $connected = partsConnectedPlatforms();
    if ($platform !== '' && !in_array($platform, $connected, true)) {
        throw new PartsEquipmentError('该平台尚未接入查询。', 422);
    }
    $sources = $platform === '' ? $connected : [$platform];
    $items = [];
    $unavailable = [];
    if ($type === 'venues' || $query !== '') {
        foreach ($sources as $source) {
            try {
                foreach (partsDirectory($connection, $source, $type, $query, false) as $row) {
                    $row['platform'] = $source;
                    $items[] = $row;
                }
            } catch (Throwable $exception) {
                error_log('RC 配件目录查询 ' . $source . ' ' . $exception->getMessage());
                $unavailable[] = $source;
            }
        }
        if (!$sources || count($unavailable) === count($sources)) {
            throw new PartsEquipmentError('所选平台的查询服务暂不可用，请稍后重试。', 503);
        }
    }
    return ['ok' => true, 'items' => $items, 'unavailablePlatforms' => $unavailable];
}

function partsPreviousReference(array $state, string $action, string $id): array
{
    $lists = ['editShip' => 'shipments', 'editRepair' => 'repairs', 'repairDispatch' => 'repairs', 'editMove' => 'moves'];
    if (isset($lists[$action])) {
        foreach ($state[$lists[$action]] as $row) {
            if ($row['id'] === $id && empty($row['deleted'])) {
                return $row;
            }
        }
    } elseif ($action === 'editPartner') {
        foreach ($state['history'] as $row) {
            if ($row['device'] === $id && $row['end'] === '') {
                return $row;
            }
        }
    }
    return [];
}

function partsResolveVenue(mysqli $connection, array $fields, array $old, string $origin): array
{
    $oldId = (int)($old['venueId'] ?? 0);
    $oldPlatform = $old['venuePlatform'] ?? 'RC';
    $venueId = $fields['venueId'] ?? '';
    // Some earlier edit forms only submitted the displayed field.
    if (!array_key_exists('venueId', $fields) && $oldId && ($fields['partner'] ?? '') === ($old['partner'] ?? null)) {
        $venueId = $oldId;
    }
    if ($venueId === '' || $venueId === null) {
        return $fields;
    }
    if ((!is_string($venueId) && !is_int($venueId)) || !preg_match('/^[1-9]\d{0,9}$/D', (string)$venueId)) {
        throw new PartsEquipmentError('场地编号无效。', 422);
    }
    $source = partsPlatformCode($fields, 'venuePlatform');
    if ($source === '') {
        // Before the federation, every selected venue ID came from RC, including records for other platforms.
        $source = (int)$venueId === $oldId ? $oldPlatform : ($origin === 'RC' ? 'RC' : '');
    }
    if ($source === '') {
        throw new PartsEquipmentError('请选择场地所属平台。', 422);
    }
    if ($oldId === (int)$venueId && $source === $oldPlatform) {
        $fields['partner'] = $old['partner'];
    } else {
        if (!in_array($source, partsConnectedPlatforms(), true)) {
            throw new PartsEquipmentError('该场地所属平台尚未接入查询。', 422);
        }
        $venue = partsDirectory($connection, $source, 'venues', (string)$venueId, true)[0] ?? null;
        if (!$venue || (string)$venue['id'] !== (string)$venueId) {
            throw new PartsEquipmentError('所选平台找不到这个场地，请重新选择或手填名称。', 422);
        }
        $fields['partner'] = $venue['id'] . ' · ' . $venue['venue_name'];
    }
    $fields['rcVenueId'] = (int)$venueId;
    $fields['rcVenuePlatform'] = $source;
    return $fields;
}

function partsResolveVehicle(mysqli $connection, array $fields, array $old, string $origin): array
{
    $serial = PartsEquipmentLedger::text($fields, 'device', 100, '车辆序列号');
    if ($serial === '') {
        return $fields;
    }
    $business = partsPlatformCode($fields, 'platform');
    $selected = partsPlatformCode($fields, 'vehiclePlatform');
    $oldSource = ($old['vehiclePlatform'] ?? '') ?: (($old['platform'] ?? '') ?: 'RC');
    $source = $selected !== '' ? $selected : ($business !== '' ? $business : $origin);
    if ($selected !== '' && $business !== '' && $business !== $selected) {
        throw new PartsEquipmentError('车辆所属平台与使用平台不一致，请重新选择车辆。', 422);
    }

    $wasLinked = $old['vehicleLinked'] ?? (($old['deviceName'] ?? '') !== '');
    if (($old['device'] ?? '') === $serial && $oldSource === $source && ($wasLinked || $selected === '')) {
        $fields['vehicleName'] = $old['deviceName'] ?? '';
        if ($wasLinked) {
            $fields['rcVehiclePlatform'] = $source;
        }
    } else {
        $vehicle = null;
        if ($selected !== '' || $business === '' || $source === 'RC') {
            if (!in_array($source, partsConnectedPlatforms(), true)) {
                throw new PartsEquipmentError('该车辆所属平台尚未接入查询。', 422);
            }
            $vehicle = partsDirectory($connection, $source, 'vehicles', $serial, true)[0] ?? null;
            if ($vehicle && strcasecmp((string)$vehicle['serial_number'], $serial) !== 0) {
                $vehicle = null;
            }
        }
        if ($vehicle) {
            $fields['device'] = $vehicle['serial_number'];
            $name = trim((string)($vehicle['name'] ?? ''));
            $fields['vehicleName'] = $name !== '' ? $name : (string)($vehicle['share_name'] ?? '');
            $fields['rcVehiclePlatform'] = $source;
        } else {
            if ($selected !== '' || $business === '') {
                throw new PartsEquipmentError('请重新选择该平台的车辆，或选定使用平台后手填序列号。', 422);
            }
            if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,99}$/D', $serial) || preg_match('/^SB-\d+$/iD', $serial)) {
                throw new PartsEquipmentError('请从搜索结果中选择车辆，或填写车辆序列号。', 422);
            }
        }
    }
    $fields['platform'] = $business !== '' ? $business : $source;
    return $fields;
}

function partsResolveReferences(mysqli $connection, string $action, array $fields, array $old, string $origin): array
{
    unset($fields['rcVenueId'], $fields['rcVenuePlatform'], $fields['rcVehiclePlatform'], $fields['vehicleName'], $fields['storedImage']);
    $venueActions = ['out', 'use', 'editMove', 'traceFollowup', 'ship', 'editShip', 'repair', 'editRepair', 'companyReturn', 'repairDispatch', 'assign', 'editPartner'];
    if (in_array($action, $venueActions, true)) {
        $fields = partsResolveVenue($connection, $fields, $old, $origin);
    }
    if (in_array($action, ['ship', 'editShip', 'repair', 'editRepair', 'companyReturn'], true)) {
        $fields = partsResolveVehicle($connection, $fields, $old, $origin);
    }
    return $fields;
}

function partsStoreImage(mysqli $connection, $value): string
{
    if (!is_string($value) || strlen($value) > 700000
        || !preg_match('#^data:(image/(?:png|jpeg|webp));base64,#D', $value, $matches)) {
        throw new PartsEquipmentError('请选择不超过 512 KB 的 PNG、JPG 或 WebP 图片。', 422);
    }
    $binary = base64_decode(substr($value, strlen($matches[0])), true);
    $size = is_string($binary) && $binary !== '' && strlen($binary) <= 524288
        ? @getimagesizefromstring($binary) : false;
    if (!$size || ($size['mime'] ?? '') !== $matches[1]) {
        throw new PartsEquipmentError('无法识别商品图片。', 422);
    }
    partsStatement($connection, 'INSERT INTO rc_parts_equipment_images (mime_type, image_data) VALUES (?, ?)', 'ss', [$matches[1], $binary])->close();
    return '/api/parts_equipment/api.php?image=' . $connection->insert_id;
}

function partsReadImage(mysqli $connection, string $id): array
{
    if (!preg_match('/^[1-9]\d{0,17}$/D', $id)) {
        throw new PartsEquipmentError('图片不存在。', 404);
    }
    $row = partsRows($connection, 'SELECT mime_type, image_data FROM rc_parts_equipment_images WHERE id = ?', 's', [$id])[0] ?? null;
    if (!$row || !in_array($row['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new PartsEquipmentError('图片不存在。', 404);
    }
    return ['ok' => true, 'mime' => $row['mime_type'], 'base64' => base64_encode($row['image_data'])];
}

function partsApply(mysqli $connection, array $account, array $input): array
{
    if (!$account['canWrite']) {
        throw new PartsEquipmentError('当前账号仅可查看。', 403);
    }
    if (!is_int($input['revision'] ?? null) || !is_array($input['fields'] ?? null)) {
        throw new PartsEquipmentError('提交格式无效，请刷新后重试。', 422);
    }
    $action = PartsEquipmentLedger::text($input, 'action', 40, '操作', true);
    $id = PartsEquipmentLedger::text($input, 'id', 80, '记录编号');
    $snapshot = partsSnapshot($connection);
    $conflict = '同事刚保存了新记录，已更新列表，请核对后重开表单。';
    if ($snapshot['revision'] !== $input['revision']) {
        throw new PartsEquipmentError($conflict, 409);
    }
    $ledger = $snapshot['ledger'];
    $old = partsPreviousReference($ledger->state(), $action, $id);
    $fields = partsResolveReferences($connection, $action, $input['fields'], $old, $account['originPlatform']);
    $connection->begin_transaction();
    try {
        if (in_array($action, ['addProduct', 'editProduct', 'editCatalog'], true) && !empty($fields['productImageData'])) {
            $fields['storedImage'] = partsStoreImage($connection, $fields['productImageData']);
        }
        $audit = $ledger->apply($action, $id, $fields, $account);
        $state = json_encode($ledger->state(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $statement = partsStatement(
            $connection,
            'UPDATE rc_parts_equipment_state SET revision = revision + 1, state_json = ? WHERE id = 1 AND revision = ?',
            'si',
            [$state, $snapshot['revision']]
        );
        $updated = $statement->affected_rows;
        $statement->close();
        if ($updated !== 1) {
            throw new PartsEquipmentError($conflict, 409);
        }
        $connection->commit();
        return ['ok' => true, 'revision' => $snapshot['revision'] + 1, 'state' => $ledger->view(), 'recordId' => $audit['code']];
    } catch (Throwable $exception) {
        $connection->rollback();
        throw $exception;
    }
}

function partsHub(mysqli $connection, array $account, array $request): array
{
    $account['originPlatform'] = $account['originPlatform'] ?? 'RC';
    switch ($request['op'] ?? '') {
        case 'snapshot':
            $snapshot = partsSnapshot($connection);
            return [
                'ok' => true, 'originPlatform' => $account['originPlatform'],
                'connectedPlatforms' => partsConnectedPlatforms(),
                'account' => ['name' => $account['displayName'], 'canWrite' => $account['canWrite']],
                'revision' => $snapshot['revision'], 'state' => $snapshot['ledger']->view(),
            ];
        case 'lookup':
            return partsLookupResults($connection, $request);
        case 'save':
            if (!is_array($request['input'] ?? null)) {
                throw new PartsEquipmentError('提交格式无效。', 422);
            }
            return partsApply($connection, $account, $request['input']);
        case 'image':
            return partsReadImage($connection, PartsEquipmentLedger::text($request, 'image', 18, '图片编号', true));
        default:
            throw new PartsEquipmentError('请求类型无效。', 422);
    }
}
