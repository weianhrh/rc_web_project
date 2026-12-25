<?php
declare(strict_types=1);
require_once __DIR__ . '/_platform.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') platform_fail('不支持的请求方法', 405);
$uploadReviewer = platform_authorize(true);
$source = platform_source();
$file = $_FILES['file'] ?? null;
if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) platform_fail('请选择有效图片');
if ((int)$file['size'] > 20 * 1024 * 1024) platform_fail('图片不能超过 20MB', 413);
$imageBytes = @file_get_contents($file['tmp_name']);
$mime = $imageBytes === false ? '' : platform_image_mime($imageBytes);
$extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/gif'=>'gif', 'image/webp'=>'webp'];
if (!isset($extensions[$mime])) platform_fail('只支持 JPG、PNG、GIF、WebP 图片');
if (!function_exists('curl_init') || !class_exists('CURLFile')) platform_fail('服务器 PHP 未启用 cURL 文件上传支持', 503);
$fields = ['file' => new CURLFile($file['tmp_name'], $mime, 'review.' . $extensions[$mime])];
$action = (string)($_POST['action'] ?? '');
if ($action !== '') {
    if ($action !== 'update_venue_pictrue' || !ctype_digit((string)($_POST['venue_id'] ?? '')) || (int)$_POST['venue_id'] <= 0) platform_fail('无效的图片审核操作');
    $fields['action'] = $action;
    $fields['venue_id'] = (string)(int)$_POST['venue_id'];
    if ($source === 'rc') {
        platform_rc_admin($uploadReviewer);
        if (defined('RC_AUDIT_USER')) {
            unset($fields['action'],$fields['venue_id']);
        } else {
            $fields['session_token'] = (string)($_COOKIE['session_token'] ?? '');
        }
    }
}
$url = $source === 'rc' ? 'https://rcwulian.cn/app/img/userimg/upload_profile.php' : 'https://sxzjjx.cn/app/img/userimg/upload_profile.php';
$curl = curl_init($url);
curl_setopt_array($curl, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$fields, CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>12, CURLOPT_TIMEOUT=>120, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
$result = curl_exec($curl);
$status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
curl_close($curl);
if ($result === false || $status !== 200) platform_fail('图片上传服务暂不可用，请稍后重试', 502);
$json = json_decode($result, true);
if (!is_array($json)) platform_fail('图片上传服务返回格式错误', 502);
if (defined('RC_AUDIT_USER') && $source==='rc' && $action==='update_venue_pictrue' && (int)($json['code']??-1)===0) {
    $imageUrl=(string)($json['url']??'');
    if (!preg_match('~\Ahttps://rcwulian\.cn/app/imgv2/img/upload_[0-9]+_[0-9a-f]{32}\.(?:jpg|png|webp|gif)\z~D',$imageUrl)) platform_fail('审核图片地址无效',502);
    $vid=(int)$_POST['venue_id'];
    $db=review_db();
    $db->beginTransaction();
    try {
        $rows=$db->query('SELECT id FROM venues WHERE id=? FOR UPDATE',[$vid]);
        if (!$rows || $db->query('UPDATE venues SET image_url=? WHERE id=?',[$imageUrl,$vid],true)===false ||
            $db->query("UPDATE venue_image_reviews SET status='approved' WHERE venue_id=?",[$vid],true)===false)
            throw new RuntimeException('approval failed');
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); platform_fail('图片审核未保存',500); }
    $db->close();
    chdir(dirname(__DIR__).'/api/venue');
    require_once dirname(__DIR__).'/api/venue/_venue_locks.php';
    $locks=new VenueLocks();
    if (!$locks->get('image',$vid)) $locks->set('image',$vid,'场地图片审核通过（首次）',RC_AUDIT_USER['uid']);
    error_log('[rc-review] actor='.RC_AUDIT_USER['id'].' route=venue-image-approval');
    $json['msg']='上传并更新场地头像成功';
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
