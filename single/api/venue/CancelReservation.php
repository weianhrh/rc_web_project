<?php
require_once '../Database.php'; // 确保路径正确
require_once '../logger.php';
require_once '../logger.php';
require_once '../RedisHelper.php';
// 获取授权头




// 获取POST数据
$orderNumber = $_GET['order_number'] ?? '';

if (empty($orderNumber)) {
    echo json_encode(['code' => 400, 'msg' => '缺少必要的参数']);
    exit;
}

// 后台取消保护：先锁定预约，再检查正式订单和当前车辆占有状态。
$connection = null;
try {
    $db = new Database();
    $connection = $db->getConnection();

    if (!$connection->begin_transaction()) {
        throw new RuntimeException('无法开始取消预约事务');
    }

    $checkSql = "SELECT * FROM Reservations WHERE order_number = ? FOR UPDATE";
    $checkResult = $db->query($checkSql, [$orderNumber]);

    if ($checkResult === false) {
        throw new RuntimeException('查询预约状态失败');
    }
    if (count($checkResult) !== 1) {
        $connection->rollback();
        echo json_encode(['code' => 404, 'msg' => '未找到唯一预约记录']);
        exit;
    }

    $reservation = $checkResult[0];
    $uid = $reservation['user_id'];
    $reservationLocation = $reservation['reservation_id'];
    $pay_type = $reservation['pay_type'];

    // 任何已开始驾驶、已结束驾驶或非等待驾驶状态均不能走预约退款。
    $started = !empty($reservation['driving_start_time']) &&
        $reservation['driving_start_time'] !== '0000-00-00 00:00:00';
    $ended = !empty($reservation['driving_end_time']) &&
        $reservation['driving_end_time'] !== '0000-00-00 00:00:00';

    if ($reservation['order_status'] !== '等待驾驶' || $started || $ended) {
        $connection->rollback();
        echo json_encode(['code' => 409, 'msg' => '预约不是未开始驾驶状态，不允许取消退款']);
        exit;
    }

    // 正式订单已存在时必须使用正常驾驶订单的结束、结算或审核流程。
    $existingOrders = $db->query(
        "SELECT order_id FROM orders WHERE order_id = ? LIMIT 1 FOR UPDATE",
        [$orderNumber]
    );
    if ($existingOrders === false) {
        throw new RuntimeException('查询正式驾驶订单失败');
    }
    if (count($existingOrders) > 0) {
        $connection->rollback();
        echo json_encode(['code' => 409, 'msg' => '已存在驾驶订单，请走驾驶订单结算流程']);
        exit;
    }

    // 预约没有驾驶单，但该用户已占有本场地车辆：暂停退款、记录异常并需人工核查。
    // 注意：此保护不代替安全停车或驾驶授权撤销，需与异常监控联调后上线。
    $occupiedVehicles = $db->query(
        "SELECT id FROM vehicles WHERE bind_site = ? AND driver_id = ? AND status = '占有' LIMIT 1 FOR UPDATE",
        [$reservationLocation, $uid]
    );
    if ($occupiedVehicles === false) {
        throw new RuntimeException('查询车辆占有状态失败');
    }
    if (count($occupiedVehicles) > 0) {
        $connection->rollback();
        error_log('[rc-reservation] cancel_blocked_occupied ' . json_encode([
            'order_number' => $reservation['order_number'],
            'uid' => (int)$uid,
            'venue_id' => (int)$reservationLocation
        ], JSON_UNESCAPED_UNICODE));
        echo json_encode(['code' => 409, 'msg' => '用户在本场地占有车辆，已暂停取消退款，请核查驾驶状态']);
        exit;
    }

    // 只能从等待驾驶状态变更为已取消，避免并发重复取消。
    $updateSql = "UPDATE Reservations SET order_status = '已取消' WHERE order_number = ? AND user_id = ? AND order_status = '等待驾驶'";
    $updateResult = $db->query($updateSql, [$orderNumber, $uid], true);

    if ($updateResult !== 1) {
        $connection->rollback();
        echo json_encode(['code' => 409, 'msg' => '预约状态已变化，请刷新后处理']);
        exit;
    }

    $redisHelper = new RedisHelper();
    $redisHelper->connect(); // 可选参数：主机，端口，超时
    $redisHelper->selectDb(9); // 选择 Redis 的第 6 个数据库
    $redisHelper->delete($orderNumber);
    $redisHelper->close();
   
    
    //将时长返回到余额
    // 获取支付金额
    $payMoney = $reservation['pay_money'];
    
     if ($pay_type == '能量' ) {
        // code...
         $stmt = $db->prepare("SELECT energy FROM energy_records WHERE user_uid = ? AND venue_id = ? ORDER BY id DESC LIMIT 1");
         $stmt->bind_param("ii", $uid,$reservationLocation);
         $stmt->execute();
         $userEnergy = $stmt->get_result()->fetch_assoc()['energy']; //取用户所在场地的能量
         $stmt->close();
          
        $newEnergy = $userEnergy + $payMoney;
        // 格式化为 0.00 的形式
   
        $stmt = $db->prepare("UPDATE energy_records SET energy = ? WHERE user_uid = ? AND venue_id = ?");
        $stmt->bind_param("dii", $newEnergy, $uid, $reservationLocation); // "dii" 表示：第一个是双精度浮点数，后两个是整数
        $stmt->execute();
        $stmt->close();
        // 插入余额变动记录
        $stmt = $db->prepare("INSERT INTO energy_changes (user_uid, venue_id , energy_change , balance_after_change , reason ,balance_before_change  ) VALUES (?, ?, ?, ?, ?, ? )");
        $reason = '预约取消返还';//变动原因
        $stmt->bind_param("iiidsd", $uid, $reservationLocation, $payMoney, $newEnergy, $reason, $userEnergy);
        $stmt->execute();
        $stmt->close();
            $connection->commit();
         echo json_encode(['code' => 200, 'msg' => '预约已取消，剩余能量'.$newEnergy]);
         
    }else{
        // 获取用户当前余额
        $balanceSql = "SELECT wallet FROM users WHERE uid = ?";
        $balanceParams = [$uid];
        $balanceResult = $db->query($balanceSql, $balanceParams);
        
        if (!$balanceResult || count($balanceResult) == 0) {
            $connection->rollback();
            echo json_encode(['code' => 404, 'msg' => '未找到用户记录']);
            exit;
        }
        
        $currentBalance = $balanceResult[0]['wallet'];
        
        // 更新用户余额
        $newBalance = $currentBalance + $payMoney;
        $updateBalanceSql = "UPDATE users SET wallet = ? WHERE uid = ?";
        $updateBalanceParams = [$newBalance, $uid];
        $updateBalanceResult = $db->query($updateBalanceSql, $updateBalanceParams, true);
        
        if (!$updateBalanceResult) {
            $connection->rollback();
            echo json_encode(['code' => 500, 'msg' => '更新用户余额失败']);
            exit;
        }
        $reason = '预约取消返还,h订单：'.$orderNumber;//变动原因
        // 创建余额变动记录
        $balanceChangeSql = "INSERT INTO balance_changes (user_id, change_amount, balance_before, balance_after, change_type, description, payment_channel) VALUES (?, ?, ?, ?, '充值', ?, '余额')";
        $balanceChangeParams = [$uid, $payMoney, $currentBalance, $newBalance,$reason];
        $balanceChangeResult = $db->query($balanceChangeSql, $balanceChangeParams, true);
        
        if (!$balanceChangeResult) {
            $connection->rollback();
            echo json_encode(['code' => 500, 'msg' => '记录余额变动失败']);
            exit;
        }
        
        // 提交事务
        $connection->commit();
        
        echo json_encode(['code' => 200, 'msg' => '预约已取消，支付金额已返还']);
    }
    

} catch (Throwable $e) {
    if ($connection !== null) {
        try {
            $connection->rollback();
        } catch (Throwable $rollbackError) {
            error_log('[rc-reservation] rollback failed: ' . $rollbackError->getMessage());
        }
    }
    error_log('[rc-reservation] cancel failed: ' . $e->getMessage());
    echo json_encode(['code' => 500, 'msg' => '取消预约失败，请稍后重试或联系管理员']);
}
?>
