<?php
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$ext = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
$base = basename($uri);

// Bloquear acceso directo a bases de datos, respaldos, llaves, certificados o archivos ocultos
$bloqueados = ['sqlite', 'sqlite3', 'db', 'sql', 'log', 'bak', 'env', 'key', 'pem', 'cert', 'ini', 'sh', 'ps1'];
if (in_array($ext, $bloqueados, true) || ($base !== '' && $base[0] === '.')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('403 Forbidden - Archivo protegido por XOOCH');
}

$fullPath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uri);
if ($uri !== '/' && is_file($fullPath)) {
    return false;
}

if ($uri === '/' || $uri === '') {
    require __DIR__ . DIRECTORY_SEPARATOR . 'login.php';
    exit;
}

http_response_code(404);
echo '404 Not Found';