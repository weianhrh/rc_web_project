<?php
require_once __DIR__.'/../Database.php';
require_once __DIR__.'/../AuthSecurity.php';
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {authSecurityAdminReply(false,'无效请求');exit;}
authSecurityAdminLogin(new Database(),$_POST);
