<?php
// 仅供本地测试：用 PHP 内置服务器模拟 Apache 的 .htaccess 重写规则。
// 生产环境不需要此文件。
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/([a-zA-Z0-9_-]+)$#', $path, $m)) {
    $_GET['note'] = $m[1];
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    require dirname(__DIR__) . '/index.php';
    return true;
}
if ($path === '/' || $path === '/index.php') {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    require dirname(__DIR__) . '/index.php';
    return true;
}
return false;
