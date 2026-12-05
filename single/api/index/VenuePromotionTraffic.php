<?php
require_once __DIR__.'/../Database.php';
require_once __DIR__.'/VenuePromotionTrafficService.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');
$db=null;$conn=null;$transaction=false;
try {
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    $token=$_COOKIE['session_token']??'';
    if (!is_string($token) || $token==='') throw new RuntimeException('请先登录',1001);
    if (!in_array($method,['GET','POST'],true)) throw new RuntimeException('请求方式不支持',405);
    $db=new Database();$conn=$db->getConnection();
    if ($method==='POST') {
        if (($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site') throw new RuntimeException('请求校验失败，请刷新',403);
        if (stripos($_SERVER['CONTENT_TYPE']??'','application/json')!==0) throw new RuntimeException('请使用JSON提交',415);
        $raw=file_get_contents('php://input',false,null,0,2049);
        $input=strlen($raw)<=2048?json_decode($raw,true):null;
        if (!is_array($input) || !isset($input['venue_id'],$input['enabled'],$input['expected_revision']) || !is_int($input['venue_id']) || $input['venue_id']<=0 || !is_bool($input['enabled']) || !is_int($input['expected_revision']) || $input['expected_revision']<0 || $input['expected_revision']>2147483646) throw new RuntimeException('开关参数无效',400);
        $csrf=hash_hmac('sha256','venue_promotion_traffic:'.$input['venue_id'],$token);
        if (!hash_equals($csrf,(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''))) throw new RuntimeException('请求校验失败，请刷新',403);
        if (!$conn->begin_transaction()) throw new RuntimeException('Transaction failed');
        $transaction=true;
        $context=promotionTrafficContext($db,$token,$_COOKIE,true);
        $data=promotionTrafficSave($db,$context,$input);
        if (!$conn->commit()) throw new RuntimeException('Commit failed');
        $transaction=false;$msg=$data['enabled']?'已开启接受推广流量':'已关闭接受推广流量';
    } else {
        $context=promotionTrafficContext($db,$token,$_COOKIE);
        $expected=$_GET['venue_id']??'';
        if (!is_string($expected) || !preg_match('/^[1-9]\d{0,8}$/D',$expected) || (int)$expected!==$context['venue_id']) throw new RuntimeException('当前场地不匹配，请刷新工作台',403);
        $data=promotionTrafficState($db,$context);
        $csrf=hash_hmac('sha256','venue_promotion_traffic:'.$context['venue_id'],$token);$msg='ok';
    }
    $data['csrf_token']=$csrf;
    echo json_encode(['code'=>0,'msg'=>$msg,'data'=>$data],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($transaction && $conn) $conn->rollback();
    $code=in_array($e->getCode(),[400,403,404,405,409,415,1001],true)?$e->getCode():500;
    if ($code===500) error_log('VenuePromotionTraffic: '.$e->getMessage());
    echo json_encode(['code'=>$code,'msg'=>$code===500?'推广流量设置读取或保存失败，请稍后重试':$e->getMessage(),'data'=>null],JSON_UNESCAPED_UNICODE);
}
