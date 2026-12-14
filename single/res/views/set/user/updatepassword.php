<?php
$root=rtrim($_SERVER['DOCUMENT_ROOT']??'','/');
require_once $root.'/api/Database.php';
require_once $root.'/api/AuthSecurity.php';
authSecurityAdminChange(new Database(),$_POST);
