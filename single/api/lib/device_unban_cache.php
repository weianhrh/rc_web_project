<?php
require_once __DIR__.'/vehicle_deletion.php';

// Call only after the database unban transaction has committed.
function rc_sync_unbanned_device_cache($database, string $serial, ?string $expectedRaw = null, ?callable $openRedis = null): array
{
    $connection=$database->getConnection();$transaction=false;$redis=null;
    try {
        if (!$connection->begin_transaction()) throw new RuntimeException('State verification transaction failed');
        $transaction=true;
        $rows=$database->query('SELECT id,is_banned FROM vehicles WHERE serial_number=? AND '.rc_vehicle_active_sql().' FOR UPDATE',[$serial]);
        if ($rows===false || count($rows)!==1 || (int)$rows[0]['is_banned']!==0) throw new RuntimeException('Device missing, ambiguous, deleted or banned');
        // The vehicle row lock serializes database-first ban writers; this read avoids a full-table locking scan.
        $bans=$database->query('SELECT id FROM device_bans WHERE serial_number=? AND status=1 AND (ban_end_time IS NULL OR ban_end_time>NOW())',[$serial]);
        if ($bans===false || $bans) throw new RuntimeException('Active ban remains or ban verification failed');
        if ($openRedis) {$redis=$openRedis();}
        else {
            $redis=new Redis();
            if (!$redis->connect('127.0.0.1',6379,1.5)) throw new RuntimeException('Redis unavailable');
            $redis->setOption(Redis::OPT_READ_TIMEOUT,2);
        }
        if (!$redis->select(1)) throw new RuntimeException('Redis DB 1 unavailable');
        $key='device_ban:'.$serial;$raw=$redis->get($key);$deleted=0;
        if ($raw!==false) {
            if ($expectedRaw!==null && $raw!==$expectedRaw) throw new RuntimeException('Ban cache changed; retained');
            $lua="local v=redis.call('GET',KEYS[1]); if not v then return 0 end; if v==ARGV[1] then return redis.call('DEL',KEYS[1]) end; return -1";
            $deleted=$redis->eval($lua,[$key,$raw],1);
            if (!in_array($deleted,[0,1],true)) throw new RuntimeException('Ban cache changed or deletion failed; retained');
        }
        if (!$connection->commit()) throw new RuntimeException('State verification commit failed');
        $transaction=false;
        error_log('DeviceUnbanCache synced serial='.$serial.' deleted='.$deleted);
        return ['synced'=>true,'deleted'=>$deleted===1];
    } catch (Throwable $e) {
        if ($transaction) {try{$connection->rollback();}catch(Throwable $ignore){}}
        error_log('DeviceUnbanCache pending serial='.$serial.' error='.$e->getMessage());
        return ['synced'=>false,'deleted'=>false,'message'=>'数据库解封操作已保存，但封禁缓存未同步完成或设备状态已变化，请刷新核实后重试'];
    } finally {
        if ($redis) {try{$redis->close();}catch(Throwable $ignore){}}
    }
}
