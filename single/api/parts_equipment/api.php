<?php
declare(strict_types=1);

require_once __DIR__ . '/Access.php';

ini_set('display_errors', '0');
partsHeaders();

function partsJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function partsSnapshot(mysqli $connection, bool $lock = false): array
{
    $row = partsRows(
        $connection,
        'SELECT revision, state_json FROM rc_parts_equipment_state WHERE id = 1' . ($lock ? ' FOR UPDATE' : '')
    )[0] ?? null;
    if (!$row) {
        throw new PartsEquipmentError('请先执行配件与设备管理的初始化 SQL。', 503);
    }
    $state = json_decode($row['state_json'], true, 100, JSON_THROW_ON_ERROR);
    if (!is_array($state)) {
        throw new RuntimeException('Invalid parts equipment state');
    }
    return ['revision' => (int)$row['revision'], 'ledger' => new PartsEquipmentLedger($state)];
}

function partsLookup(mysqli $connection, string $type, string $query): array
{
    $match = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    if ($type === 'vehicles') {
        if ($query === '') {
            return [];
        }
        return partsRows(
            $connection,
            "SELECT v.serial_number, v.name, v.image_device_serial, v.bk_image_device_serial,
                    di.room_id AS image_device_room_id
             FROM vehicles v
             LEFT JOIN device_information di ON CAST(di.id AS CHAR) = v.image_device_serial
             WHERE v.serial_number IS NOT NULL AND v.serial_number <> '' AND (
                 v.serial_number LIKE ? ESCAPE '!' OR v.name LIKE ? ESCAPE '!'
                 OR v.image_device_serial LIKE ? ESCAPE '!' OR v.bk_image_device_serial LIKE ? ESCAPE '!'
                 OR di.room_id LIKE ? ESCAPE '!'
             )
             ORDER BY (v.serial_number = ?) DESC, v.serial_number LIMIT 20",
            'ssssss',
            [$match, $match, $match, $match, $match, $query]
        );
    }
    if ($type === 'venues') {
        if ($query === '') {
            return partsRows($connection, 'SELECT id, venue_name FROM venues ORDER BY id');
        }
        return partsRows(
            $connection,
            "SELECT id, venue_name FROM venues
             WHERE CAST(id AS CHAR) LIKE ? ESCAPE '!' OR venue_name LIKE ? ESCAPE '!'
             ORDER BY (CAST(id AS CHAR) = ?) DESC, id",
            'sss',
            [$match, $match, $query]
        );
    }
    throw new PartsEquipmentError('查询类型无效。', 422);
}

function partsResolveReferences(mysqli $connection, string $action, array $fields): array
{
    unset($fields['rcVenueId'], $fields['storedImage'], $fields['vehicleName']);
    $venueActions = ['out', 'use', 'editMove', 'traceFollowup', 'ship', 'editShip', 'repair', 'editRepair', 'companyReturn', 'repairDispatch', 'assign', 'editPartner'];
    if (in_array($action, $venueActions, true)) {
        $venueId = $fields['venueId'] ?? '';
        if ($venueId !== '' && $venueId !== null) {
            if ((!is_string($venueId) && !is_int($venueId)) || !preg_match('/^[1-9]\d{0,9}$/D', (string)$venueId)) {
                throw new PartsEquipmentError('场地编号无效。', 422);
            }
            $venue = partsRows($connection, 'SELECT id, venue_name FROM venues WHERE id = ?', 'i', [(int)$venueId])[0] ?? null;
            if (!$venue) {
                throw new PartsEquipmentError('所选场地已不存在，请重新选择或填写场地名称。', 422);
            }
            $fields['rcVenueId'] = (int)$venue['id'];
            $fields['partner'] = $venue['id'] . ' · ' . $venue['venue_name'];
        }
    }
    if (in_array($action, ['ship', 'editShip', 'repair', 'editRepair', 'companyReturn'], true)) {
        $serial = PartsEquipmentLedger::text($fields, 'device', 100, '车辆序列号');
        if ($serial !== '') {
            $platform = PartsEquipmentLedger::text($fields, 'platform', 10, '使用平台');
            $vehicle = $platform === '' || $platform === 'RC'
                ? (partsRows($connection, 'SELECT serial_number, name FROM vehicles WHERE serial_number = ? LIMIT 1', 's', [$serial])[0] ?? null)
                : null;
            if ($platform === '' && !$vehicle) {
                throw new PartsEquipmentError('填写车辆序列号时请选择使用平台。', 422);
            }
            if (!$vehicle && (!preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,99}$/D', $serial) || preg_match('/^SB-\d+$/iD', $serial))) {
                throw new PartsEquipmentError('请从搜索结果中选择车辆，或填写车辆序列号。', 422);
            }
            $fields['device'] = $vehicle['serial_number'] ?? $serial;
            $fields['vehicleName'] = $vehicle['name'] ?? '';
            $fields['platform'] = $platform === '' ? 'RC' : $platform;
        }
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

function partsServeImage(mysqli $connection, string $id): void
{
    if (!preg_match('/^[1-9]\d{0,17}$/D', $id)) {
        throw new PartsEquipmentError('图片不存在。', 404);
    }
    $row = partsRows($connection, 'SELECT mime_type, image_data FROM rc_parts_equipment_images WHERE id = ?', 's', [$id])[0] ?? null;
    if (!$row || !in_array($row['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new PartsEquipmentError('图片不存在。', 404);
    }
    header('Content-Type: ' . $row['mime_type']);
    echo $row['image_data'];
}

function partsApply(mysqli $connection, array $account): array
{
    if (!$account['canWrite']) {
        throw new PartsEquipmentError('当前账号仅可查看。', 403);
    }
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    $submitted = $_SERVER['HTTP_X_RC_PARTS_CSRF'] ?? '';
    if ($contentType !== 'application/json' || !is_string($submitted)
        || $submitted === '' || !hash_equals(partsCsrf($account, false), $submitted)) {
        throw new PartsEquipmentError('校验失败，请刷新页面再保存。', 403);
    }
    $body = file_get_contents('php://input', false, null, 0, 1048577);
    if (!is_string($body) || strlen($body) > 1048576) {
        throw new PartsEquipmentError('本次提交内容过大。', 413);
    }
    try {
        $input = json_decode($body, true, 30, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new PartsEquipmentError('提交格式无效。', 422);
    }
    if (!is_array($input) || !is_int($input['revision'] ?? null) || !is_array($input['fields'] ?? null)) {
        throw new PartsEquipmentError('提交格式无效，请刷新后重试。', 422);
    }
    $action = PartsEquipmentLedger::text($input, 'action', 40, '操作', true);
    $id = PartsEquipmentLedger::text($input, 'id', 80, '记录编号');
    $fields = partsResolveReferences($connection, $action, $input['fields']);
    $connection->begin_transaction();
    try {
        $snapshot = partsSnapshot($connection, true);
        if ($snapshot['revision'] !== $input['revision']) {
            throw new PartsEquipmentError('同事刚保存了新记录，已更新列表，请核对后重开表单。', 409);
        }
        if (in_array($action, ['addProduct', 'editProduct', 'editCatalog'], true) && !empty($fields['productImageData'])) {
            $fields['storedImage'] = partsStoreImage($connection, $fields['productImageData']);
        }
        $ledger = $snapshot['ledger'];
        $audit = $ledger->apply($action, $id, $fields, $account);
        $state = json_encode($ledger->state(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $revision = $snapshot['revision'] + 1;
        partsStatement(
            $connection,
            'UPDATE rc_parts_equipment_state SET revision = ?, state_json = ? WHERE id = 1',
            'is',
            [$revision, $state]
        )->close();
        $connection->commit();
        return ['revision' => $revision, 'state' => $ledger->view(), 'recordId' => $audit['code']];
    } catch (Throwable $exception) {
        $connection->rollback();
        throw $exception;
    }
}

try {
    $connection = partsConnection();
    $account = partsAccount($connection);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        partsJson(['ok' => true] + partsApply($connection, $account));
    } elseif ($method !== 'GET') {
        header('Allow: GET, POST');
        throw new PartsEquipmentError('请求方式无效。', 405);
    } elseif (isset($_GET['image'])) {
        partsServeImage($connection, PartsEquipmentLedger::text($_GET, 'image', 18, '图片编号', true));
    } elseif (isset($_GET['lookup'])) {
        $type = PartsEquipmentLedger::text($_GET, 'lookup', 20, '查询类型', true);
        $query = PartsEquipmentLedger::text($_GET, 'q', 160, '搜索内容');
        partsJson(['ok' => true, 'items' => partsLookup($connection, $type, $query)]);
    } else {
        $snapshot = partsSnapshot($connection);
        partsJson([
            'ok' => true, 'revision' => $snapshot['revision'], 'state' => $snapshot['ledger']->view(),
            'account' => ['name' => $account['displayName'], 'canWrite' => $account['canWrite']],
            'csrf' => $account['canWrite'] ? partsCsrf($account, true) : '',
        ]);
    }
} catch (PartsEquipmentError $exception) {
    partsJson(['ok' => false, 'message' => $exception->getMessage()], (int)$exception->getCode());
} catch (Throwable $exception) {
    error_log('RC 配件与设备管理 API ' . $exception->getMessage());
    partsJson(['ok' => false, 'message' => '后台暂时无法处理，请核对数据库初始化和服务日志。'], 500);
}
