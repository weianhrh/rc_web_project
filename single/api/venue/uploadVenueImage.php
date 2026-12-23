<?php
require_once __DIR__ . '/../pop/ReviewOperatorAuth.php';
reviewRequireOperator('POST', __FILE__);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function venueUploadReply($code, $message)
{
    echo json_encode(['code' => $code, 'msg' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

$file = $_FILES['file'] ?? null;
$venue = $_POST['venue_id'] ?? null;
if (($_POST['action'] ?? null) !== 'update_venue_pictrue' || !is_scalar($venue) || !preg_match('/^[1-9][0-9]*$/D', (string)$venue)) {
    venueUploadReply(1, '场地参数不正确');
}
if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
    || !is_string($file['name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
    venueUploadReply(2, '请选择有效图片');
}
if (filesize($file['tmp_name']) > 20 * 1024 * 1024) { venueUploadReply(2, '图片大小需在20MB以内'); }
if (!function_exists('curl_init') || !class_exists('CURLFile')) { venueUploadReply(4, '图片上传服务暂不可用'); }
$curl = curl_init('https://rcwulian.cn/app/img/userimg/upload_profile.php');
curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => [
        'file' => new CURLFile($file['tmp_name'], 'application/octet-stream', basename($file['name'])),
        'action' => 'update_venue_pictrue',
        'venue_id' => (string)(int)$venue,
        'session_token' => (string)$_COOKIE['session_token']
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 12,
    CURLOPT_TIMEOUT => 120,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS
]);
$result = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
$body = is_string($result) ? json_decode($result, true) : null;
if ($status !== 200 || !is_array($body) || !isset($body['code'])) { venueUploadReply(4, '图片上传服务暂不可用，请稍后重试'); }
echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
