<?php
declare(strict_types=1);

require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../RedisHelper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function device_deletion_out(int $code, string $message, array $data = []): void
{
    // RC 后台会用 HTML 替换非 200 响应，错误统一用 JSON 业务状态码返回。
    echo json_encode(['code' => $code, 'msg' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function list_device_deletions(Database $db): void
{
    $keyword = is_string($_GET['keyword'] ?? null) ? trim($_GET['keyword']) : '';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $pageSize = 20;
    $where = '';
    $params = [];
    if ($keyword !== '') {
        $like = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where = "WHERE (serial_number LIKE ? ESCAPE '!' OR device_name LIKE ? ESCAPE '!'
                     OR bind_site LIKE ? ESCAPE '!' OR venue_name LIKE ? ESCAPE '!')";
        $params = [$like, $like, $like, $like];
    }

    $count = $db->query("SELECT COUNT(*) AS total FROM vehicle_deletion_logs {$where}", $params);
    if ($count === false) throw new RuntimeException('读取删除记录总数失败');

    $total = (int)$count[0]['total'];
    $page = min($page, max(1, (int)ceil($total / $pageSize)));
    $offset = ($page - 1) * $pageSize;
    $rows = $db->query(
        "SELECT serial_number, device_name, bind_site, venue_name, operator_name, deleted_at
         FROM vehicle_deletion_logs {$where}
         ORDER BY id DESC LIMIT {$pageSize} OFFSET {$offset}",
        $params
    );
    if ($rows === false) throw new RuntimeException('读取删除记录失败');

    device_deletion_out(0, 'ok', ['rows' => $rows, 'page' => $page, 'page_size' => $pageSize, 'total' => $total]);
}

function assert_device_can_be_deleted(Database $db, array $vehicle): void
{
    $status = strtolower(trim((string)($vehicle['status'] ?? '')));
    if ((int)$vehicle['driver_id'] > 0 || $vehicle['vehicle_status'] === '开始围观'
        || in_array($status, ['占有', '占用', '使用中', 'occupied', 'busy'], true)) {
        throw new DomainException('设备当前被占用，请在释放设备后删除', 409);
    }
    if ((int)$vehicle['Reservation_lock'] !== 0) {
        throw new DomainException('设备当前有预约锁定，请在解锁后删除', 409);
    }

    $serial = (string)$vehicle['serial_number'];
    $orders = $db->query(
        "SELECT order_id FROM orders WHERE serial_number = ? AND end_time IS NULL
           AND status IN ('正在驾驶', '等待驾驶') LIMIT 1 FOR UPDATE",
        [$serial]
    );
    if ($orders === false) throw new RuntimeException('检查在用订单失败');
    if ($orders) throw new DomainException('此设备还有待驾驶或正在驾驶的订单，请先处理订单', 409);

    // 运行锁的原共享状态会在释放时恢复，需要先结束运行并释放锁。
    $locks = $db->query('SELECT vehicle_states FROM excavator_auto_run_locks');
    if ($locks === false) throw new RuntimeException('检查设备自动运行锁失败');
    foreach ($locks as $lock) {
        $states = json_decode($lock['vehicle_states'], true);
        if (!is_array($states)) throw new RuntimeException('自动运行锁状态无效');
        foreach ($states as $state) {
            if ((int)($state['id'] ?? 0) === (int)$vehicle['id']) {
                throw new DomainException('设备自动运行锁尚未释放，请在结束运行后删除', 409);
            }
        }
    }

    try {
        $helper = new RedisHelper();
        $helper->connect('127.0.0.1', 6379, 1);
        $redis = $helper->getNative();
        $redis->setOption(Redis::OPT_READ_TIMEOUT, 1);
        if (!$redis->select(12)) throw new RuntimeException('无法选择 Redis DB12');
        $occupied = $redis->exists($serial) > 0;
    } catch (Throwable $e) {
        throw new DomainException('当前无法核对设备实时占用，请稍后重试', 503, $e);
    }
    if ($occupied) throw new DomainException('设备存在实时驾驶占用，请在释放设备后删除', 409);
}

function delete_device(Database $db, array $operator): void
{
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($contentType !== 'application/json') device_deletion_out(415, '请使用 JSON 提交');

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || ($input['confirmed'] ?? null) !== true) {
        device_deletion_out(400, '请确认删除设备');
    }
    $rawId = $input['vehicle_id'] ?? null;
    $id = is_int($rawId) || is_string($rawId)
        ? filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $serial = $input['serial_number'] ?? null;
    if (!$id || !is_string($serial) || trim($serial) === '' || strlen($serial) > 1020) {
        device_deletion_out(400, '设备 ID 或序列号无效');
    }

    $connection = $db->getConnection();
    if (!$connection->begin_transaction()) throw new RuntimeException('开启删除事务失败');

    try {
        $vehicles = $db->query(
            'SELECT id, serial_number, status, vehicle_status, driver_id, Reservation_lock
             FROM vehicles WHERE id = ? AND serial_number = ? FOR UPDATE',
            [$id, $serial]
        );
        if ($vehicles === false) throw new RuntimeException('锁定设备失败');
        if (!$vehicles) throw new DomainException('设备信息已变更，请刷新列表', 404);

        $existing = $db->query('SELECT id FROM vehicle_deletion_logs WHERE vehicle_id = ?', [$id]);
        if ($existing === false) throw new RuntimeException('检查删除记录失败');
        if ($existing) {
            $connection->rollback();
            device_deletion_out(0, '设备已删除');
        }

        assert_device_can_be_deleted($db, $vehicles[0]);

        $logged = $db->query(
            'INSERT INTO vehicle_deletion_logs
                 (vehicle_id, serial_number, device_name, bind_site, venue_name, operator_id, operator_uid, operator_name)
             SELECT v.id, v.serial_number, v.name, v.bind_site, venue.venue_name, ?, ?, ?
             FROM vehicles v LEFT JOIN venues venue ON CAST(venue.id AS CHAR) = v.bind_site
             WHERE v.id = ?',
            [(int)$operator['id'], $operator['uid'], $operator['username'], $id],
            true
        );
        if ($logged !== 1) throw new RuntimeException('写入删除记录失败');

        $updated = $db->query(
            "UPDATE vehicles SET sharing_status = '未共享', start_status = 'false', status = '离线' WHERE id = ?",
            [$id],
            true
        );
        if ($updated === false) throw new RuntimeException('设备下线失败');
        if (!$connection->commit()) throw new RuntimeException('提交设备删除失败');
    } catch (Throwable $e) {
        $connection->rollback();
        throw $e;
    }

    device_deletion_out(0, '设备已删除');
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'POST') device_deletion_out(405, '请求方式错误');
$token = $_COOKIE['session_token'] ?? '';
if (!is_string($token) || $token === '') device_deletion_out(401, '请先登录');

try {
    $db = new Database();
    $users = $db->query('SELECT id, uid, username, role_id FROM admin_users WHERE session_token = ? LIMIT 1', [$token]);
    if ($users === false) throw new RuntimeException('读取管理员会话失败');
    if (!$users) device_deletion_out(401, '登录已过期，请重新登录');
    $operator = $users[0];
    if (!in_array((int)$operator['role_id'], [1, 2], true)) {
        device_deletion_out(403, '仅平台管理员可删除设备或查看删除记录');
    }

    $table = $db->query(
        'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
        ['vehicle_deletion_logs']
    );
    if ($table === false) throw new RuntimeException('检查删除记录表失败');
    if (!$table) device_deletion_out(503, '请先执行 RC 设备删除功能的数据库更新 SQL');

    if ($method === 'GET') list_device_deletions($db);
    delete_device($db, $operator);
} catch (DomainException $e) {
    if ($e->getPrevious()) error_log('RC device deletions: ' . $e->getPrevious()->getMessage());
    device_deletion_out($e->getCode(), $e->getMessage());
} catch (Throwable $e) {
    error_log('RC device deletions: ' . $e->getMessage());
    device_deletion_out(500, '设备删除或记录查询失败，请刷新重试');
}
