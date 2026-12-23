<?php
require_once 'config.php';

// 现在使用 OA 系统账号登录，注册入口统一跳转到登录页
header('Location: login.php');
exit;
?>
