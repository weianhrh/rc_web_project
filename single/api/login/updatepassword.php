<?php
require_once __DIR__.'/../Database.php';
require_once __DIR__.'/../AuthSecurity.php';
authSecurityAdminChange(new Database(),$_POST);
