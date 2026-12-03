<?php
require_once __DIR__.'/includes.php';
$_SESSION=[];
$cookieParams = session_get_cookie_params();
session_destroy();
setcookie(session_name(), '', time() - 42000, $cookieParams['path'], $cookieParams['domain'], $cookieParams['secure'], $cookieParams['httponly']);
header('Location: ' . (($_GET['scope'] ?? '') === 'staff' ? 'login_admin.php' : 'login.php'));
exit;
