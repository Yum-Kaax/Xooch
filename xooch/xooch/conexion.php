<?php
require_once __DIR__ . '/crypto_xooch.php';

if (defined('RAMA_CONEXION_CARGADA')) {
    return;
}
define('RAMA_CONEXION_CARGADA', true);

if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_start();
}

define('RAMA_ROOT_DIR', dirname(__DIR__));
define('RAMA_DATA_DIR', RAMA_ROOT_DIR . DIRECTORY_SEPARATOR . 'data');
define('RAMA_DB_PATH', RAMA_DATA_DIR . DIRECTORY_SEPARATOR . 'rama.sqlite');
define('RAMA_KEY_PATH', RAMA_DATA_DIR . DIRECTORY_SEPARATOR . '.rama_key');

if (!is_dir(RAMA_DATA_DIR)) {
    @mkdir(RAMA_DATA_DIR, 0750, true);
}

try {
    $pdo = new PDO('sqlite:' . RAMA_DB_PATH);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    $pdo->exec("CREATE TABLE IF NOT EXISTS bitacora_auditoria (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        fecha TEXT NOT NULL,
        usuario TEXT NOT NULL,
        ip_origen TEXT NOT NULL,
        accion TEXT NOT NULL,
        detalle TEXT
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS intentos_login (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ip_origen TEXT NOT NULL,
        usuario TEXT NOT NULL,
        intentos INTEGER NOT NULL DEFAULT 0,
        bloqueado_hasta INTEGER NOT NULL DEFAULT 0
    )");
} catch (Throwable $e) {
    http_response_code(500);
    die('Error crítico al abrir la base de datos protegida de XOOCH');
}

// Bloquear acceso al panel administrativo desde la red de clientes Hotspot (Lan Portal)
(function () {
    $remoteIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    if ($remoteIp === '127.0.0.1' || $remoteIp === '::1') {
        return;
    }
    if (strpos($remoteIp, '40.40.0.') === 0) {
        http_response_code(403);
        die('Acceso denegado: el panel de administración XOOCH no está disponible desde la red de fichas (Lan Portal).');
    }
})();

function rama_obtener_llave_aes(): string {
    if (!file_exists(RAMA_KEY_PATH)) {
        $raw = random_bytes(32);
        file_put_contents(RAMA_KEY_PATH, bin2hex($raw));
    }
    $hex = trim((string)file_get_contents(RAMA_KEY_PATH));
    $bin = @hex2bin($hex);
    return ($bin !== false && strlen($bin) === 32) ? $bin : hash('sha256', $hex, true);
}

function rama_cifrar(string $textoPlano): string {
    if ($textoPlano === '' || strpos($textoPlano, 'ENCv1:') === 0) {
        return $textoPlano;
    }
    $key  = rama_obtener_llave_aes();
    $iv   = random_bytes(16);
    $enc  = openssl_encrypt($textoPlano, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    $hmac = hash_hmac('sha256', $iv . $enc, $key, true);
    return 'ENCv1:' . base64_encode($iv . $hmac . $enc);
}

function rama_descifrar(?string $valor): string {
    if ($valor === null || $valor === '') {
        return '';
    }
    if (strpos($valor, 'ENCv1:') !== 0) {
        return $valor;
    }
    $raw = base64_decode(substr($valor, 6), true);
    if ($raw === false || strlen($raw) <= 48) {
        return '';
    }
    $key  = rama_obtener_llave_aes();
    $iv   = substr($raw, 0, 16);
    $hmac = substr($raw, 16, 32);
    $enc  = substr($raw, 48);
    $calc = hash_hmac('sha256', $iv . $enc, $key, true);
    if (!hash_equals($hmac, $calc)) {
        return '';
    }
    $dec = openssl_decrypt($enc, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    return $dec === false ? '' : $dec;
}

function rama_auditar(PDO $pdo, string $accion, string $detalle = ''): void {
    try {
        $usr = $_SESSION['usuario'] ?? ($_SESSION['user'] ?? ($_SESSION['admin'] ?? ($_POST['usuario'] ?? 'admin')));
        if (is_array($usr)) {
            $usr = $usr['usuario'] ?? ($usr['nombre'] ?? 'admin');
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $st = $pdo->prepare("INSERT INTO bitacora_auditoria (fecha, usuario, ip_origen, accion, detalle) VALUES (:f, :u, :ip, :a, :d)");
        $st->execute([
            ':f'  => date('Y-m-d H:i:s'),
            ':u'  => (string)$usr,
            ':ip' => $ip,
            ':a'  => $accion,
            ':d'  => $detalle
        ]);
    } catch (Throwable $e) {
    }
}

function rama_csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function rama_csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(rama_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function rama_verificar_csrf(?string $token): bool {
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}
if (isset($pdo) && $pdo instanceof PDO) { try { $pdo->exec('PRAGMA secure_delete = ON; PRAGMA journal_mode = WAL;'); xooch_proteger_mikrotik_db($pdo); } catch (Throwable $e) {} }
if (function_exists('xooch_limpiar_respaldos_antiguos')) { try { xooch_limpiar_respaldos_antiguos(15, 10); } catch (Throwable $e) {} }
if (!function_exists('xooch_asegurar_carpetas_base')) {
    function xooch_asegurar_carpetas_base(): void {
        $base = defined('XOOCH_ROOT') ? XOOCH_ROOT : str_replace('\\', '/', dirname(__DIR__));
        foreach ([$base . '/data', $base . '/respaldos'] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
    }
    xooch_asegurar_carpetas_base();
}
