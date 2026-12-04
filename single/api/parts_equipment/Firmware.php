<?php
declare(strict_types=1);

// Each base64 chunk must fit inside the existing signed inter-platform request.
const PARTS_FW_CHUNK = 393216;
const PARTS_FW_FILE_MAX = 33554432;
const PARTS_FW_SOURCE_MAX = 4194304;

function partsFwNumber($value, int $min, int $max): int
{
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ((!is_string($value) && !is_int($value)) || $number === false) {
        throw new PartsEquipmentError('编号或文件大小无效。', 422);
    }
    return $number;
}

function partsFwKind(array $input): string
{
    $kind = $input['kind'] ?? '';
    if (!in_array($kind, ['firmware', 'source'], true)) {
        throw new PartsEquipmentError('请选择固件或源码。', 422);
    }
    return $kind;
}

function partsFwKey(array $input): string
{
    $key = $input['key'] ?? '';
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        throw new PartsEquipmentError('上传标识无效，请重新打开登记窗口。', 422);
    }
    return $key;
}

function partsFwSha(array $input, string $field, int $bytes): string
{
    $sha = $input[$field] ?? '';
    if (!is_string($sha) || ($bytes ? !preg_match('/^[a-f0-9]{64}$/D', $sha) : $sha !== '')) {
        throw new PartsEquipmentError('资料校验值有误，请重新选择文件或粘贴源码。', 422);
    }
    return $sha;
}

function partsFwProgram(mysqli $conn, array $input): array
{
    $id = partsFwNumber($input['programId'] ?? null, 1, 4294967295);
    $row = partsRows($conn, 'SELECT id, device_type, name FROM rc_parts_firmware_programs WHERE id = ?', 'i', [$id]);
    if (!$row) {
        throw new PartsEquipmentError('该程序不存在，请返回目录刷新。', 404);
    }
    return $row[0];
}

function partsFwRead(mysqli $conn, string $action, array $input): array
{
    switch ($action) {
        case 'catalog':
            $programs = partsRows($conn,
                'SELECT p.id, p.device_type, p.name, COUNT(v.id) AS versions
                 FROM rc_parts_firmware_programs p LEFT JOIN rc_parts_firmware_versions v
                   ON v.program_id = p.id AND v.published_at IS NOT NULL
                 GROUP BY p.id, p.device_type, p.name ORDER BY p.device_type, p.name, p.id');
            return ['ok' => true, 'programs' => $programs];
        case 'versions':
            $program = partsFwProgram($conn, $input);
            $versions = partsRows($conn,
                'SELECT id, version_label, notes, file_name, file_bytes, file_sha, source_bytes, source_sha,
                        admin_name, origin_platform, DATE_ADD(published_at, INTERVAL 8 HOUR) AS published_at
                 FROM rc_parts_firmware_versions WHERE program_id = ? AND published_at IS NOT NULL
                 ORDER BY published_at DESC, id DESC', 'i', [$program['id']]);
            return ['ok' => true, 'program' => $program, 'versions' => $versions];
        case 'content':
            $version = partsFwNumber($input['versionId'] ?? null, 1, 4294967295);
            $chunk = partsFwNumber($input['chunk'] ?? null, 0, 65535);
            $kind = partsFwKind($input);
            $rows = partsRows($conn,
                'SELECT c.chunk_data FROM rc_parts_firmware_chunks c
                 JOIN rc_parts_firmware_versions v ON v.id = c.version_id AND v.published_at IS NOT NULL
                 WHERE c.version_id = ? AND c.kind = ? AND c.chunk_no = ?', 'isi', [$version, $kind, $chunk]);
            if (!$rows) {
                throw new PartsEquipmentError('该版本的资料不存在，请刷新版本表。', 404);
            }
            return ['ok' => true, 'data' => base64_encode($rows[0]['chunk_data'])];
        default:
            throw new PartsEquipmentError('查询方式无效。', 422);
    }
}

function partsFwBegin(mysqli $conn, array $account, array $input): array
{
    $program = partsFwProgram($conn, $input);
    $key = partsFwKey($input);
    $file = partsFwNumber($input['fileBytes'] ?? 0, 0, PARTS_FW_FILE_MAX);
    $source = partsFwNumber($input['sourceBytes'] ?? 0, 0, PARTS_FW_SOURCE_MAX);
    if (!$file && !$source) {
        throw new PartsEquipmentError('请上传烧录固件或填写源码，至少提供一项。', 422);
    }
    $name = PartsEquipmentLedger::text($input, 'fileName', 240, '固件文件名', $file > 0);
    if ((!$file && $name !== '') || preg_match('/[[:cntrl:]]/u', $name) || strpos($name, '/') !== false
        || strpos($name, chr(92)) !== false || in_array($name, ['.', '..'], true)) {
        throw new PartsEquipmentError('固件文件名无效。', 422);
    }
    $fileSha = partsFwSha($input, 'fileSha', $file);
    $sourceSha = partsFwSha($input, 'sourceSha', $source);
    partsStatement($conn, 'DELETE FROM rc_parts_firmware_versions
        WHERE published_at IS NULL AND touched_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY) LIMIT 10')->close();
    partsStatement($conn, "INSERT INTO rc_parts_firmware_versions
        (program_id, notes, file_name, file_bytes, file_sha, source_bytes, source_sha, origin_platform, admin_id, admin_name, upload_key, touched_at)
        VALUES (?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)", 'isisississ',
        [$program['id'], $name, $file, $fileSha, $source, $sourceSha, $account['originPlatform'],
         $account['id'], $account['displayName'], $key])->close();
    $id = (int)$conn->insert_id;
    $rows = partsRows($conn, 'SELECT program_id, file_name, file_bytes, file_sha, source_bytes, source_sha
        FROM rc_parts_firmware_versions WHERE id = ?', 'i', [$id]);
    $row = $rows[0] ?? [];
    if ((int)($row['program_id'] ?? 0) !== (int)$program['id'] || $row['file_name'] !== $name
        || (int)$row['file_bytes'] !== $file || $row['file_sha'] !== $fileSha
        || (int)$row['source_bytes'] !== $source || $row['source_sha'] !== $sourceSha) {
        throw new PartsEquipmentError('上传内容已变化，请重新开始登记。', 409);
    }
    return ['ok' => true, 'versionId' => $id];
}

// This row lock serializes an uploader's chunk retries with publication.
function partsFwOwnDraft(mysqli $conn, array $account, array $input): array
{
    $id = partsFwNumber($input['versionId'] ?? null, 1, 4294967295);
    $key = partsFwKey($input);
    $rows = partsRows($conn, 'SELECT * FROM rc_parts_firmware_versions
        WHERE id = ? AND origin_platform = ? AND admin_id = ? AND upload_key = ? FOR UPDATE',
        'isis', [$id, $account['originPlatform'], $account['id'], $key]);
    if (!$rows) {
        throw new PartsEquipmentError('本次上传不存在或已过期，请重新登记。', 404);
    }
    return $rows[0];
}

function partsFwStoreChunk(mysqli $conn, array $row, array $input): void
{
    $kind = partsFwKind($input);
    $size = (int)$row[$kind === 'firmware' ? 'file_bytes' : 'source_bytes'];
    $chunk = partsFwNumber($input['chunk'] ?? null, 0, 65535);
    $expected = min(PARTS_FW_CHUNK, $size - $chunk * PARTS_FW_CHUNK);
    $data = $input['data'] ?? null;
    if ($expected <= 0 || !is_string($data) || strlen($data) !== 4 * (int)ceil($expected / 3)) {
        throw new PartsEquipmentError('上传分片长度有误，请重新提交该版本。', 422);
    }
    $bytes = base64_decode($data, true);
    if ($bytes === false || strlen($bytes) !== $expected) {
        throw new PartsEquipmentError('上传分片无效。', 422);
    }
    // A response can be lost after the version has already been published.
    if ($row['published_at'] !== null) {
        return;
    }
    partsStatement($conn, 'INSERT INTO rc_parts_firmware_chunks (version_id, kind, chunk_no, chunk_data)
        VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE chunk_data = VALUES(chunk_data)',
        'isis', [$row['id'], $kind, $chunk, $bytes])->close();
    partsStatement($conn, 'UPDATE rc_parts_firmware_versions SET touched_at = UTC_TIMESTAMP() WHERE id = ?', 'i', [$row['id']])->close();
}

function partsFwCheckContent(mysqli $conn, int $id, string $kind, int $size, string $sha): void
{
    if ($size === 0) {
        return;
    }
    $stmt = partsStatement($conn, 'SELECT chunk_no, chunk_data FROM rc_parts_firmware_chunks
        WHERE version_id = ? AND kind = ? ORDER BY chunk_no', 'is', [$id, $kind]);
    $hash = hash_init('sha256');
    $total = 0;
    $next = 0;
    $source = '';
    try {
        $stmt->bind_result($chunk, $bytes);
        while ($stmt->fetch()) {
            if ((int)$chunk !== $next || strlen($bytes) !== min(PARTS_FW_CHUNK, $size - $total)) {
                throw new PartsEquipmentError('上传分片不完整，请重新提交。', 422);
            }
            if ($kind === 'source') {
                $source .= $bytes;
            }
            hash_update($hash, $bytes);
            $total += strlen($bytes);
            ++$next;
        }
    } finally {
        $stmt->close();
    }
    if ($total !== $size || !hash_equals($sha, hash_final($hash))) {
        throw new PartsEquipmentError('资料尚未传完整或校验不一致，请重新提交。', 422);
    }
    if ($kind === 'source' && (preg_match('//u', $source) !== 1 || trim($source) === '')) {
        throw new PartsEquipmentError('请填写可复制的 UTF-8 源码文本。', 422);
    }
}

function partsFwPublish(mysqli $conn, array $row, array $input): void
{
    $version = PartsEquipmentLedger::text($input, 'version', 80, '版本号', true);
    $notes = PartsEquipmentLedger::text($input, 'notes', 2000, '版本说明');
    if ($row['published_at'] !== null) {
        if ($row['version_label'] !== $version || $row['notes'] !== $notes) {
            throw new PartsEquipmentError('这个版本已经登记。请返回查看，或使用新版本号登记。', 409);
        }
        return;
    }
    partsFwCheckContent($conn, (int)$row['id'], 'firmware', (int)$row['file_bytes'], $row['file_sha']);
    partsFwCheckContent($conn, (int)$row['id'], 'source', (int)$row['source_bytes'], $row['source_sha']);
    partsStatement($conn, 'UPDATE rc_parts_firmware_versions
        SET version_label = ?, notes = ?, published_at = UTC_TIMESTAMP(), touched_at = UTC_TIMESTAMP() WHERE id = ?',
        'ssi', [$version, $notes, $row['id']])->close();
}

function partsFwWrite(mysqli $conn, array $account, string $action, array $input): array
{
    if (empty($account['canWrite'])) {
        throw new PartsEquipmentError('当前账号仅可查询。', 403);
    }
    if ($action === 'addProgram') {
        $type = PartsEquipmentLedger::text($input, 'deviceType', 60, '设备类型', true);
        $name = PartsEquipmentLedger::text($input, 'name', 120, '程序名称', true);
        partsStatement($conn, 'INSERT INTO rc_parts_firmware_programs (device_type, name) VALUES (?, ?)',
            'ss', [$type, $name])->close();
        return ['ok' => true, 'programId' => (int)$conn->insert_id];
    }
    if ($action === 'begin') {
        return partsFwBegin($conn, $account, $input);
    }
    if (!in_array($action, ['upload', 'publish'], true)) {
        throw new PartsEquipmentError('登记方式无效。', 422);
    }
    $conn->begin_transaction();
    try {
        $row = partsFwOwnDraft($conn, $account, $input);
        if ($action === 'upload') {
            partsFwStoreChunk($conn, $row, $input);
        } else {
            partsFwPublish($conn, $row, $input);
        }
        $conn->commit();
        return ['ok' => true, 'versionId' => (int)$row['id']];
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function partsFirmware(mysqli $conn, array $account, array $request): array
{
    $action = $request['action'] ?? null;
    $input = $request['input'] ?? null;
    if (!is_string($action) || !is_array($input)) {
        throw new PartsEquipmentError('烧录资料请求无效。', 422);
    }
    try {
        return $request['op'] === 'firmwareRead' ? partsFwRead($conn, $action, $input)
            : partsFwWrite($conn, $account, $action, $input);
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1062) {
            $message = $action === 'addProgram' ? '该设备类型下已有同名程序，请从目录打开。'
                : '该程序已有这个版本号，请核对版本表。';
            throw new PartsEquipmentError($message, 409);
        }
        if ($error->getCode() === 1146) {
            throw new PartsEquipmentError('请先在 RC 数据库执行代码烧录查询区的建表 SQL。', 503);
        }
        throw $error;
    }
}
