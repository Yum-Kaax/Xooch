<?php
require_once __DIR__ . '/conexion.php';

// 1. Cargar PHPMailer buscando en rutas comunes y subcarpetas del sistema
$cargarPhpMailer = static function (): bool {
    if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
        return true;
    }
    $rutasDirectas = [
        __DIR__ . '/vendor/autoload.php',
        dirname(__DIR__) . '/vendor/autoload.php',
        __DIR__ . '/phpmailer/src/PHPMailer.php',
        __DIR__ . '/PHPMailer/src/PHPMailer.php',
        __DIR__ . '/libs/PHPMailer/src/PHPMailer.php',
        __DIR__ . '/includes/PHPMailer/src/PHPMailer.php',
        __DIR__ . '/inc/PHPMailer/src/PHPMailer.php',
        dirname(__DIR__) . '/phpmailer/src/PHPMailer.php',
        dirname(__DIR__) . '/PHPMailer/src/PHPMailer.php',
    ];
    foreach ($rutasDirectas as $ruta) {
        if (is_file($ruta)) {
            if (str_ends_with($ruta, 'autoload.php')) {
                require_once $ruta;
            } else {
                $dir = dirname($ruta);
                if (is_file($dir . '/Exception.php')) require_once $dir . '/Exception.php';
                require_once $ruta;
                if (is_file($dir . '/SMTP.php')) require_once $dir . '/SMTP.php';
            }
            if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
                return true;
            }
        }
    }
    // Búsqueda recursiva si PHPMailer está en otra carpeta personalizada
    foreach ([__DIR__, dirname(__DIR__)] as $baseScan) {
        if (!is_dir($baseScan)) continue;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseScan, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isFile() && $file->getFilename() === 'PHPMailer.php') {
                $dir = $file->getPath();
                if (is_file($dir . '/Exception.php')) require_once $dir . '/Exception.php';
                require_once $file->getPathname();
                if (is_file($dir . '/SMTP.php')) require_once $dir . '/SMTP.php';
                if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
                    return true;
                }
            }
        }
    }
    return class_exists('\\PHPMailer\\PHPMailer\\PHPMailer');
};

$mailerListo = $cargarPhpMailer();

header('Content-Type: text/html; charset=UTF-8');

$idPago = (int)($_POST['id_pago'] ?? $_GET['id_pago'] ?? 0);
if ($idPago <= 0) {
    echo 'ID de aportación no válido.';
    exit;
}

// 2. Obtener registro del pago e integrante
$stPago = $pdo->prepare("SELECT * FROM historial_pagos WHERE id = :id LIMIT 1");
$stPago->execute([':id' => $idPago]);
$pago = $stPago->fetch(PDO::FETCH_ASSOC);

if (!$pago) {
    echo 'No se encontró el registro de la aportación #' . $idPago;
    exit;
}

$clienteId = (int)($pago['cliente_id'] ?? $pago['id_cliente'] ?? $pago['usuario_id'] ?? 0);
$stCli = $pdo->prepare("SELECT * FROM clientes WHERE id = :cid LIMIT 1");
$stCli->execute([':cid' => $clienteId]);
$cliente = $stCli->fetch(PDO::FETCH_ASSOC) ?: [];

$emailDestino = trim((string)($cliente['email'] ?? $cliente['correo'] ?? ''));
if ($emailDestino === '' || !filter_var($emailDestino, FILTER_VALIDATE_EMAIL)) {
    echo 'El integrante no tiene un correo electrónico válido registrado.';
    exit;
}

// 3. Leer TODAS las tablas de configuración en SQLite y rama_cfg_get() para recuperar SMTP y datos del Nodo
$kvMap = [];
$allTables = [];
try {
    $allTables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($allTables as $tblName) {
        if (in_array($tblName, ['historial_pagos', 'sqlite_sequence'], true)) continue;
        $rows = $pdo->query("SELECT * FROM \"{$tblName}\" LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            if (isset($r['clave']) && array_key_exists('valor', $r)) {
                $k = strtolower(trim((string)$r['clave']));
                $v = trim((string)$r['valor']);
                if ($k !== '' && $v !== '') $kvMap[$k] = $v;
            }
            if (isset($r['key']) && array_key_exists('value', $r)) {
                $k = strtolower(trim((string)$r['key']));
                $v = trim((string)$r['value']);
                if ($k !== '' && $v !== '') $kvMap[$k] = $v;
            }
            if ($tblName !== 'clientes') {
                foreach ($r as $col => $val) {
                    $ck = strtolower(trim((string)$col));
                    $cv = trim((string)$val);
                    if ($cv !== '' && !isset($kvMap[$ck])) {
                        $kvMap[$ck] = $cv;
                    }
                }
            }
        }
    }
} catch (Throwable $e) {}

if (function_exists('rama_cfg_get')) {
    foreach ([
        'smtp_host', 'smtp_port', 'smtp_user', 'smtp_usuario', 'smtp_email', 'smtp_correo',
        'smtp_pass', 'smtp_password', 'smtp_clave', 'smtp_from_name', 'nombre_remitente',
        'nombre_nodo', 'logo_nodo'
    ] as $cfgKey) {
        $valCfg = trim((string)rama_cfg_get($pdo, $cfgKey, ''));
        if ($valCfg !== '') {
            $kvMap[$cfgKey] = $valCfg;
        }
    }
}

$smtpHost = 'smtp.gmail.com';
$smtpPort = 587;
$smtpUser = '';
$smtpPass = '';
$smtpFromName = '';

foreach (['smtp_host', 'mail_host', 'host_smtp', 'servidor_smtp'] as $k) {
    if (!empty($kvMap[$k])) { $smtpHost = $kvMap[$k]; break; }
}
foreach (['smtp_port', 'mail_port', 'puerto_smtp'] as $k) {
    if (!empty($kvMap[$k]) && (int)$kvMap[$k] > 0) { $smtpPort = (int)$kvMap[$k]; break; }
}
foreach (['smtp_user', 'smtp_usuario', 'smtp_email', 'smtp_correo', 'mail_user', 'mail_username', 'correo_remitente', 'email_remitente', 'usuario_smtp', 'gmail_user', 'correo_smtp'] as $k) {
    if (!empty($kvMap[$k]) && filter_var($kvMap[$k], FILTER_VALIDATE_EMAIL)) { $smtpUser = $kvMap[$k]; break; }
}
// Respaldo: si algún valor en kvMap tiene clave con 'smtp' o 'remitente' y es un correo válido
if ($smtpUser === '') {
    foreach ($kvMap as $k => $v) {
        if ((str_contains($k, 'smtp') || str_contains($k, 'remitente') || str_contains($k, 'mail')) && filter_var($v, FILTER_VALIDATE_EMAIL)) {
            $smtpUser = $v;
            break;
        }
    }
}
foreach (['smtp_pass', 'smtp_password', 'smtp_clave', 'mail_pass', 'mail_password', 'password_correo', 'clave_smtp', 'app_password', 'gmail_pass', 'pass_smtp'] as $k) {
    if (!empty($kvMap[$k])) { $smtpPass = $kvMap[$k]; break; }
}
if ($smtpPass === '') {
    foreach ($kvMap as $k => $v) {
        if ((str_contains($k, 'smtp') || str_contains($k, 'mail') || str_contains($k, 'app_pass')) && (str_contains($k, 'pass') || str_contains($k, 'clave')) && $v !== '') {
            $smtpPass = $v;
            break;
        }
    }
}
foreach (['smtp_from_name', 'nombre_remitente', 'mail_from_name'] as $k) {
    if (!empty($kvMap[$k])) { $smtpFromName = $kvMap[$k]; break; }
}

// 4. Datos del Nodo y Logos (sin duplicar el logo de XOOCH)
$nombreNodo  = '';
$logoNodoUri = '';
$logoRamaUri = '';

$imgToDataUri = static function (string $relOrAbs): string {
    $relOrAbs = trim($relOrAbs);
    if ($relOrAbs === '') return '';
    if (str_starts_with($relOrAbs, 'data:image/')) {
        return $relOrAbs;
    }
    $cleanRel = ltrim(preg_replace('#^/?rama/#i', '', $relOrAbs), '/\\');
    $candidates = [
        $relOrAbs,
        __DIR__ . DIRECTORY_SEPARATOR . $cleanRel,
        __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . basename($cleanRel),
        __DIR__ . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . basename($cleanRel),
        dirname(__DIR__) . DIRECTORY_SEPARATOR . $cleanRel,
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . basename($cleanRel),
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp'        => 'image/webp',
                'svg'         => 'image/svg+xml',
                default       => 'image/png',
            };
            $raw = @file_get_contents($path);
            if ($raw !== false) {
                return 'data:' . $mime . ';base64,' . base64_encode($raw);
            }
        }
    }
    return '';
};

// Cargar primero el logo de la aplicación XOOCH
foreach (['img/logo_rama.png', 'img/logo.png', 'img/rama.png', 'assets/logo.png'] as $rLogo) {
    $logoRamaUri = $imgToDataUri($rLogo);
    if ($logoRamaUri !== '') break;
}

// Buscar el logo específico del Nodo en la tabla nodos y en claves de configuración
$nodoSlug = trim((string)($cliente['nodo'] ?? $pago['nodo'] ?? $_GET['nodo'] ?? 'principal'));
$logoNodoCandidatos = [];

try {
    if (in_array('nodos', $allTables, true)) {
        $stN = $pdo->prepare("SELECT * FROM nodos WHERE slug = :s OR id = :id LIMIT 1");
        $stN->execute([':s' => $nodoSlug, ':id' => (int)($cliente['nodo_id'] ?? $nodoSlug)]);
        $rowN = $stN->fetch(PDO::FETCH_ASSOC);
        if (!$rowN) {
            $rowN = $pdo->query("SELECT * FROM nodos ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        }
        if ($rowN) {
            if (!empty($rowN['nombre'])) {
                $nombreNodo = strtoupper(trim((string)$rowN['nombre']));
            }
            foreach ($rowN as $col => $val) {
                $v = trim((string)$val);
                if ($v !== '' && (str_contains(strtolower($col), 'logo') || str_contains(strtolower($col), 'imagen') || str_contains(strtolower($col), 'escudo') || str_contains(strtolower($col), 'icono'))) {
                    $logoNodoCandidatos[] = $v;
                }
            }
        }
    }
    if (!empty($kvMap['nombre_nodo']) && $nombreNodo === '') {
        $nombreNodo = strtoupper(trim((string)$kvMap['nombre_nodo']));
    }
    foreach ($kvMap as $k => $v) {
        if ($v !== '' && (str_contains($k, 'logo') || str_contains($k, 'escudo') || str_contains($k, 'imagen_nodo'))) {
            if (!str_contains($k, 'rama')) {
                $logoNodoCandidatos[] = $v;
            }
        }
    }
} catch (Throwable $e) {}

foreach ($logoNodoCandidatos as $cand) {
    $uri = $imgToDataUri($cand);
    if ($uri !== '' && $uri !== $logoRamaUri) {
        $logoNodoUri = $uri;
        break;
    }
}

// Si aún no aparece, buscar imágenes subidas en uploads/, img/ o data/ que no sean el logo de XOOCH
if ($logoNodoUri === '') {
    $subDirs = ['uploads', 'img', 'assets', 'images', '../data'];
    $archivosPreferidos = [];
    $archivosOtros = [];
    foreach ($subDirs as $sd) {
        $fullSd = __DIR__ . DIRECTORY_SEPARATOR . $sd;
        if (!is_dir($fullSd)) continue;
        foreach (scandir($fullSd) as $fn) {
            if ($fn === '.' || $fn === '..') continue;
            $fullFile = $fullSd . DIRECTORY_SEPARATOR . $fn;
            if (!is_file($fullFile)) continue;
            $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg'], true)) continue;
            $low = strtolower($fn);
            if (str_contains($low, 'rama') || str_contains($low, 'favicon') || $low === 'logo.png') continue;
            if (str_contains($low, 'nodo') || str_contains($low, 'mancolona') || str_contains($low, 'cca') || str_contains($low, 'logo')) {
                $archivosPreferidos[] = $fullFile;
            } else {
                $archivosOtros[] = $fullFile;
            }
        }
    }
    foreach (array_merge($archivosPreferidos, $archivosOtros) as $imgPath) {
        $uri = $imgToDataUri($imgPath);
        if ($uri !== '' && $uri !== $logoRamaUri) {
            $logoNodoUri = $uri;
            break;
        }
    }
}

if ($smtpFromName === '') {
    $smtpFromName = $nombreNodo;
}

// 5. Campos del comprobante actual
$folioNum      = str_pad((string)$idPago, 4, '0', STR_PAD_LEFT);
$folioTexto    = '#COMP-' . $folioNum;
$fechaAporte   = substr((string)($pago['fecha_pago'] ?? $pago['fecha'] ?? $pago['created_at'] ?? date('Y-m-d')), 0, 10);
$vigenciaHasta = substr((string)($pago['fecha_vencimiento'] ?? $pago['proximo_cobro'] ?? $pago['vigencia_hasta'] ?? $cliente['proximo_cobro'] ?? date('Y-m-d', strtotime('+30 days'))), 0, 10);

$nombreCli     = trim((string)($cliente['nombre'] ?? 'Integrante'));
$ipAsignada    = trim((string)($cliente['ip_asignada'] ?? $cliente['ip'] ?? 'Sin asignar'));
$fechaRegistro = substr((string)($cliente['fecha_registro'] ?? $cliente['created_at'] ?? $fechaAporte), 0, 10);

$meses         = max(1, (int)($pago['meses_pagados'] ?? $pago['meses'] ?? 1));
$diasCubiertos = $meses * 30;
$periodoTxt    = $meses . ($meses === 1 ? ' mes' : ' meses') . " ({$diasCubiertos} días)";

$totalPagado   = (float)($pago['monto'] ?? $pago['monto_pagado'] ?? $pago['monto_aporte'] ?? 0);
$descuento     = (float)($pago['descuento'] ?? 0);
$extra         = (float)($pago['aportacion_extra'] ?? $pago['extra'] ?? 0);
$tarifaBase    = (float)($pago['tarifa_base'] ?? 0);
if ($tarifaBase <= 0 && $meses > 0) {
    $tarifaBase = ($totalPagado + $descuento - $extra) / $meses;
}
$subtotalBase  = $tarifaBase * $meses;
$motivoDesc    = trim((string)($pago['motivo_descuento'] ?? ''));
if ($motivoDesc === '') {
    $motivoDesc = 'NODO';
}

$subidaBytes = (float)($cliente['bytes_subida'] ?? $cliente['tx_bytes'] ?? 0);
$bajadaBytes = (float)($cliente['bytes_bajada'] ?? $cliente['rx_bytes'] ?? 0);
if ($subidaBytes == 0.0 && $bajadaBytes == 0.0) {
    $subidaGb = (float)($cliente['consumo_subida_gb'] ?? 0);
    $bajadaGb = (float)($cliente['consumo_bajada_gb'] ?? 0);
} else {
    $subidaGb = $subidaBytes / 1073741824;
    $bajadaGb = $bajadaBytes / 1073741824;
}
$totalGb = $subidaGb + $bajadaGb;

$subidaTxt = number_format($subidaGb, 3, '.', '') . ' GB';
$bajadaTxt = number_format($bajadaGb, 3, '.', '') . ' GB';
$totalTxt  = number_format($totalGb, 3, '.', '') . ' GB';

// 6. Historial completo del integrante en el nodo
$stHist = $pdo->prepare("SELECT * FROM historial_pagos WHERE cliente_id = :cid ORDER BY id DESC");
$stHist->execute([':cid' => $clienteId]);
$historial = $stHist->fetchAll(PDO::FETCH_ASSOC);

$totalAportaciones = count($historial);
$acumuladoPagado   = 0.0;
$acumuladoDesc     = 0.0;
foreach ($historial as $h) {
    $acumuladoPagado += (float)($h['monto'] ?? $h['monto_pagado'] ?? $h['monto_aporte'] ?? 0);
    $acumuladoDesc   += (float)($h['descuento'] ?? 0);
}

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$filasHistorialHtml = '';
foreach ($historial as $h) {
    $hId     = (int)$h['id'];
    $hFolio  = '#' . str_pad((string)$hId, 4, '0', STR_PAD_LEFT) . ($hId === $idPago ? ' (Actual)' : '');
    $hFecha  = substr((string)($h['fecha_pago'] ?? $h['fecha'] ?? $h['created_at'] ?? ''), 0, 10);
    $hVig    = substr((string)($h['fecha_vencimiento'] ?? $h['proximo_cobro'] ?? $h['vigencia_hasta'] ?? ''), 0, 10);
    $hMeses  = max(1, (int)($h['meses_pagados'] ?? $h['meses'] ?? 1));
    $hPer    = $hMeses . ($hMeses === 1 ? ' mes' : ' meses');
    $hDesc   = (float)($h['descuento'] ?? 0);
    $hExtra  = (float)($h['aportacion_extra'] ?? $h['extra'] ?? 0);
    $hTotal  = (float)($h['monto'] ?? $h['monto_pagado'] ?? $h['monto_aporte'] ?? 0);
    $rowBold = ($hId === $idPago) ? 'font-weight:700; color:#0f172a;' : 'color:#334155;';

    $filasHistorialHtml .= '<tr style="border-bottom:1px solid #e2e8f0; ' . $rowBold . '">'
        . '<td style="padding:7px 4px;">' . $esc($hFolio) . '</td>'
        . '<td style="padding:7px 4px;">' . $esc($hFecha) . '</td>'
        . '<td style="padding:7px 4px;">' . $esc($hVig) . '</td>'
        . '<td style="padding:7px 4px;">' . $esc($hPer) . '</td>'
        . '<td style="padding:7px 4px;">$' . number_format($hDesc, 2) . '</td>'
        . '<td style="padding:7px 4px;">$' . number_format($hExtra, 2) . '</td>'
        . '<td style="padding:7px 4px; text-align:right; font-weight:700; color:#0f172a;">$' . number_format($hTotal, 2) . '</td>'
        . '</tr>';
}

$descuentoRowHtml = '';
if ($descuento > 0) {
    $descuentoRowHtml = '
        <tr style="border-bottom:1px solid #e2e8f0;">
            <td style="padding:10px 4px; font-weight:700; color:#b91c1c;">Descuento aplicado</td>
            <td style="padding:10px 4px; color:#334155;">' . $esc($motivoDesc) . '</td>
            <td style="padding:10px 4px; text-align:right; font-weight:600; color:#b91c1c;">- $' . number_format($descuento, 2) . '</td>
        </tr>';
}

$logoNodoImgHtml = $logoNodoUri !== ''
    ? '<img src="' . $logoNodoUri . '" alt="Logo Nodo" style="width:52px; height:52px; object-fit:contain; display:block;">'
    : '<div style="width:52px; height:52px; display:flex; align-items:center; justify-content:center; font-weight:800; color:#0284c7; font-size:14px;">XOOCH</div>';

$logoRamaPillImgHtml = $logoRamaUri !== ''
    ? '<img src="' . $logoRamaUri . '" alt="XOOCH" style="width:20px; height:20px; border-radius:50%; object-fit:cover;">'
    : '';

// 7. Plantilla HTML del Comprobante Detallado de Aportación Solidaria
$htmlPdf = '<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<style>
    @page { size: letter; margin: 12mm 14mm; }
    * { box-sizing: border-box; }
    body {
        font-family: "Segoe UI", Arial, Helvetica, sans-serif;
        color: #0f172a;
        margin: 0;
        padding: 0;
        background: #ffffff;
        font-size: 12.5px;
        line-height: 1.4;
    }
    .top-bar { height: 5px; background: #0284c7; width: 100%; margin-bottom: 18px; }
    .header-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
    .logo-box {
        width: 66px; height: 66px; border: 1px solid #e2e8f0; border-radius: 12px;
        padding: 6px; background: #ffffff; text-align: center; vertical-align: middle;
    }
    .node-title { font-size: 20px; font-weight: 800; color: #0f172a; margin: 0 0 2px 0; letter-spacing: 0.2px; }
    .node-sub { font-size: 12.5px; color: #475569; margin: 0; }
    .rama-pill {
        display: inline-flex; align-items: center; gap: 6px; border: 1px solid #cbd5e1;
        border-radius: 999px; padding: 4px 12px; font-size: 11.5px; font-weight: 700;
        color: #0f172a; background: #ffffff; margin-bottom: 8px;
    }
    .folio-txt { font-size: 14px; font-weight: 800; color: #0284c7; margin: 0 0 2px 0; }
    .fecha-txt { font-size: 12px; color: #334155; margin: 0; }
    .divider { border: none; border-top: 1px solid #e2e8f0; margin: 12px 0 16px 0; }
    .banner-box {
        background: #f8fbff; border: 1px solid #bae6fd; border-radius: 10px;
        padding: 13px 16px; margin-bottom: 16px;
    }
    .banner-title { font-size: 14px; font-weight: 800; color: #0369a1; margin: 0 0 8px 0; letter-spacing: 0.3px; }
    .badge-vigente {
        display: inline-block; background: #ecfdf5; border: 1px solid #6ee7b7; color: #15803d;
        font-size: 11px; font-weight: 700; padding: 4px 14px; border-radius: 999px; letter-spacing: 0.2px;
    }
    .cards-table { width: 100%; border-collapse: separate; border-spacing: 12px 0; margin: 0 -12px 18px -12px; }
    .info-card {
        width: 50%; border: 1px solid #e2e8f0; border-radius: 10px;
        padding: 13px 15px; vertical-align: top; background: #ffffff;
    }
    .card-hd {
        font-size: 11.5px; font-weight: 800; color: #0284c7; text-transform: uppercase;
        padding-bottom: 8px; margin-bottom: 9px; border-bottom: 1px solid #e2e8f0;
    }
    .kv-table { width: 100%; border-collapse: collapse; }
    .kv-table td { padding: 3.5px 0; font-size: 12px; }
    .kv-lbl { color: #475569; text-align: left; }
    .kv-val { color: #0f172a; font-weight: 700; text-align: right; }
    .kv-val-blue { color: #0284c7; font-weight: 700; text-align: right; }
    .concept-table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
    .concept-table th {
        font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase;
        padding: 6px 4px; border-bottom: 1px solid #e2e8f0;
    }
    .total-row td {
        border-top: 2px solid #0284c7; border-bottom: 1px solid #e2e8f0;
        padding: 10px 4px; font-size: 15.5px; font-weight: 800; color: #0f172a;
    }
    .resumen-title { font-size: 12px; font-weight: 800; color: #0f172a; text-transform: uppercase; margin: 0 0 10px 0; }
    .pills-row { margin-bottom: 12px; }
    .stat-pill {
        display: inline-block; border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 12px;
        font-size: 12px; color: #334155; margin-right: 8px; margin-bottom: 4px; background: #ffffff;
    }
    .stat-pill strong { color: #0f172a; }
    .hist-table { width: 100%; border-collapse: collapse; font-size: 11.5px; }
    .hist-table th {
        text-align: left; padding: 7px 4px; border-bottom: 1px solid #cbd5e1;
        color: #0f172a; font-weight: 700;
    }
</style>
</head>
<body>
    <div class="top-bar"></div>
    <table class="header-table">
        <tr>
            <td style="width:74px; vertical-align:middle;"><div class="logo-box">' . $logoNodoImgHtml . '</div></td>
            <td style="vertical-align:middle; padding-left:12px;">
                <h1 class="node-title">' . $esc($nombreNodo) . '</h1>
                <p class="node-sub">Servicio Comunitario de Internet Residencial</p>
            </td>
            <td style="text-align:right; vertical-align:middle;">
                <div class="rama-pill">' . $logoRamaPillImgHtml . '<span>Sistema XOOCH</span></div>
                <p class="folio-txt">FOLIO: ' . $esc($folioTexto) . '</p>
                <p class="fecha-txt">Fecha de aportación: <strong>' . $esc($fechaAporte) . '</strong></p>
            </td>
        </tr>
    </table>
    <hr class="divider">
    <div class="banner-box">
        <div class="banner-title">COMPROBANTE DETALLADO DE APORTACIÓN SOLIDARIA</div>
        <div class="badge-vigente">APORTACIÓN ACREDITADA &middot; VIGENTE HASTA ' . $esc($vigenciaHasta) . '</div>
    </div>
    <table class="cards-table">
        <tr>
            <td class="info-card">
                <div class="card-hd">DATOS DEL INTEGRANTE / USUARIO</div>
                <table class="kv-table">
                    <tr><td class="kv-lbl">Nombre:</td><td class="kv-val">' . $esc($nombreCli) . '</td></tr>
                    <tr><td class="kv-lbl">Antena / IP Asignada:</td><td class="kv-val">' . $esc($ipAsignada) . '</td></tr>
                    <tr><td class="kv-lbl">Nodo Comunitario:</td><td class="kv-val">' . $esc($nombreNodo) . '</td></tr>
                    <tr><td class="kv-lbl">Correo registrado:</td><td class="kv-val">' . $esc($emailDestino) . '</td></tr>
                    <tr><td class="kv-lbl">Integrante desde:</td><td class="kv-val">' . $esc($fechaRegistro) . '</td></tr>
                </table>
            </td>
            <td class="info-card">
                <div class="card-hd">DETALLE DEL CICLO Y TRÁFICO</div>
                <table class="kv-table">
                    <tr><td class="kv-lbl">Fecha de registro:</td><td class="kv-val">' . $esc($fechaAporte) . '</td></tr>
                    <tr><td class="kv-lbl">Próximo vencimiento:</td><td class="kv-val-blue">' . $esc($vigenciaHasta) . '</td></tr>
                    <tr><td class="kv-lbl">Periodo cubierto:</td><td class="kv-val">' . $esc($periodoTxt) . '</td></tr>
                    <tr><td class="kv-lbl">Consumo Subida / Bajada:</td><td class="kv-val">' . $esc($subidaTxt . ' / ' . $bajadaTxt) . '</td></tr>
                    <tr><td class="kv-lbl">Tráfico total del ciclo:</td><td class="kv-val">' . $esc($totalTxt) . '</td></tr>
                </table>
            </td>
        </tr>
    </table>
    <table class="concept-table">
        <thead>
            <tr>
                <th style="text-align:left; width:44%;">CONCEPTO DE APORTACIÓN</th>
                <th style="text-align:left; width:36%;">DETALLE</th>
                <th style="text-align:right; width:20%;">IMPORTE</th>
            </tr>
        </thead>
        <tbody>
            <tr style="border-bottom:1px solid #e2e8f0;">
                <td style="padding:10px 4px; font-weight:700; color:#0f172a;">Aportación mensual de red residencial</td>
                <td style="padding:10px 4px; color:#334155;">Tarifa base $' . number_format($tarifaBase, 2) . ' &times; ' . $meses . ($meses === 1 ? ' mes' : ' meses') . '</td>
                <td style="padding:10px 4px; text-align:right; color:#0f172a;">$' . number_format($subtotalBase, 2) . '</td>
            </tr>
            ' . $descuentoRowHtml . '
            <tr class="total-row">
                <td colspan="2">TOTAL APORTADO EN ESTE COMPROBANTE</td>
                <td style="text-align:right; font-size:17px;">$' . number_format($totalPagado, 2) . ' MXN</td>
            </tr>
        </tbody>
    </table>
</body>
</html>';

// 8. Validar credenciales SMTP antes de generar y enviar PDF
if ($smtpUser === '' || $smtpPass === '') {
    echo 'No se encontraron el correo o la contraseña de aplicación SMTP en la base de datos.';
    exit;
}

// 9. Convertir HTML a PDF real
$tmpDir   = sys_get_temp_dir();
$htmlFile = $tmpDir . DIRECTORY_SEPARATOR . 'comp_' . $folioNum . '_' . uniqid() . '.html';
$pdfFile  = $tmpDir . DIRECTORY_SEPARATOR . 'Comprobante_COMP-' . $folioNum . '.pdf';
@unlink($pdfFile);
file_put_contents($htmlFile, $htmlPdf);

$pdfGenerado = false;
$browsers = [
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
    '/usr/bin/chromium-browser',
];

$fileUrl = 'file:///' . str_replace('\\', '/', $htmlFile);
foreach ($browsers as $bin) {
    if (is_file($bin)) {
        $profileDir = $tmpDir . DIRECTORY_SEPARATOR . 'rama_pdf_prof';
        $cmd = escapeshellarg($bin)
            . ' --headless --disable-gpu --no-sandbox --disable-software-rasterizer'
            . ' --user-data-dir=' . escapeshellarg($profileDir)
            . ' --no-pdf-header-footer'
            . ' --print-to-pdf=' . escapeshellarg($pdfFile)
            . ' ' . escapeshellarg($fileUrl) . ' 2>&1';
        @exec($cmd);
        if (is_file($pdfFile) && filesize($pdfFile) > 500) {
            $pdfGenerado = true;
            break;
        }
    }
}

if (!$pdfGenerado && class_exists('\\Dompdf\\Dompdf')) {
    $dompdf = new \Dompdf\Dompdf(['isRemoteEnabled' => true]);
    $dompdf->loadHtml($htmlPdf);
    $dompdf->setPaper('letter', 'portrait');
    $dompdf->render();
    file_put_contents($pdfFile, $dompdf->output());
    $pdfGenerado = is_file($pdfFile) && filesize($pdfFile) > 500;
}

@unlink($htmlFile);

if (!$pdfGenerado) {
    echo 'No se pudo generar el archivo PDF del comprobante.';
    exit;
}

// 10. Enviar correo con el PDF adjunto (PHPMailer si existe, o cliente SMTP nativo TLS/SSL)
$asunto = "Comprobante de Aportación {$folioTexto} - {$nombreNodo}";
$cuerpoCorreo = '
<div style="font-family:Arial,sans-serif; color:#1e293b; max-width:560px; margin:0 auto; border:1px solid #e2e8f0; border-radius:10px; overflow:hidden;">
    <div style="background:#0284c7; color:#ffffff; padding:14px 20px; font-weight:700; font-size:16px;">
        ' . $esc($nombreNodo) . ' &middot; Sistema XOOCH
    </div>
    <div style="padding:20px;">
        <p style="margin-top:0;">Hola <strong>' . $esc($nombreCli) . '</strong>,</p>
        <p>Adjunto encontrarás en formato <strong>PDF</strong> tu <strong>Comprobante Detallado de Aportación Solidaria (' . $esc($folioTexto) . ')</strong>.</p>
        <div style="background:#f0f9ff; border:1px solid #bae6fd; border-radius:8px; padding:12px 14px; margin:14px 0;">
            <div><strong>Monto aportado:</strong> $' . number_format($totalPagado, 2) . ' MXN</div>
            <div><strong>Periodo cubierto:</strong> ' . $esc($periodoTxt) . '</div>
            <div><strong>Vigente hasta:</strong> ' . $esc($vigenciaHasta) . '</div>
        </div>
        <p style="font-size:12px; color:#64748b; margin-bottom:0;">Gracias por sostener la Sistema de administración.</p>
    </div>
</div>';

$cleanPass = str_replace(' ', '', $smtpPass);
$pdfName   = 'Comprobante_COMP-' . $folioNum . '.pdf';

try {
    if ($mailerListo && class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->isSMTP();
        $mail->Host       = $smtpHost;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtpUser;
        $mail->Password   = $cleanPass;
        $mail->SMTPSecure = ($smtpPort === 465)
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $smtpPort;

        $mail->setFrom($smtpUser, $smtpFromName);
        $mail->addAddress($emailDestino, $nombreCli);
        $mail->addAttachment($pdfFile, $pdfName);

        $mail->isHTML(true);
        $mail->Subject = $asunto;
        $mail->Body    = $cuerpoCorreo;
        $mail->AltBody = "Comprobante de Aportación {$folioTexto} - Monto: $" . number_format($totalPagado, 2) . " MXN - Vigente hasta: {$vigenciaHasta}";

        $mail->send();
    } else {
        $readSmtp = static function ($fp): string {
            $resp = '';
            while (($line = fgets($fp, 515)) !== false) {
                $resp .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $resp;
        };

        $scheme  = ($smtpPort === 465) ? 'ssl://' : 'tcp://';
        $ctx     = stream_context_create([
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ],
        ]);
        $errno = 0; $errstr = '';
        $fp = @stream_socket_client($scheme . $smtpHost . ':' . $smtpPort, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new RuntimeException("No se pudo conectar a {$smtpHost}:{$smtpPort} ({$errstr}). Verifica tu conexión a internet.");
        }
        stream_set_timeout($fp, 20);

        $greet = $readSmtp($fp);
        if (!str_starts_with($greet, '220')) {
            fclose($fp);
            throw new RuntimeException('Saludo SMTP inesperado: ' . trim($greet));
        }

        fwrite($fp, "EHLO localhost\r\n");
        $ehlo1 = $readSmtp($fp);
        if (!str_starts_with($ehlo1, '250')) {
            fclose($fp);
            throw new RuntimeException('EHLO rechazado: ' . trim($ehlo1));
        }

        if ($smtpPort !== 465) {
            fwrite($fp, "STARTTLS\r\n");
            $tlsResp = $readSmtp($fp);
            if (!str_starts_with($tlsResp, '220')) {
                fclose($fp);
                throw new RuntimeException('STARTTLS no soportado: ' . trim($tlsResp));
            }
            $cryptoOk = @stream_socket_enable_crypto(
                $fp,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
            );
            if (!$cryptoOk) {
                fclose($fp);
                throw new RuntimeException('No se pudo iniciar cifrado TLS en PHP (activa extension=openssl en php.ini).');
            }
            fwrite($fp, "EHLO localhost\r\n");
            $readSmtp($fp);
        }

        fwrite($fp, "AUTH LOGIN\r\n");
        if (!str_starts_with($readSmtp($fp), '334')) {
            fclose($fp);
            throw new RuntimeException('El servidor SMTP no aceptó AUTH LOGIN.');
        }
        fwrite($fp, base64_encode($smtpUser) . "\r\n");
        if (!str_starts_with($readSmtp($fp), '334')) {
            fclose($fp);
            throw new RuntimeException('Correo remitente SMTP rechazado.');
        }
        fwrite($fp, base64_encode($cleanPass) . "\r\n");
        $authResp = $readSmtp($fp);
        if (!str_starts_with($authResp, '235')) {
            fclose($fp);
            throw new RuntimeException('Contraseña de aplicación rechazada por Gmail: ' . trim($authResp));
        }

        fwrite($fp, "MAIL FROM:<{$smtpUser}>\r\n");
        $rFrom = $readSmtp($fp);
        if (!str_starts_with($rFrom, '250')) {
            fclose($fp);
            throw new RuntimeException('MAIL FROM rechazado: ' . trim($rFrom));
        }

        fwrite($fp, "RCPT TO:<{$emailDestino}>\r\n");
        $rTo = $readSmtp($fp);
        if (!str_starts_with($rTo, '250') && !str_starts_with($rTo, '251')) {
            fclose($fp);
            throw new RuntimeException('Correo destinatario rechazado: ' . trim($rTo));
        }

        fwrite($fp, "DATA\r\n");
        if (!str_starts_with($readSmtp($fp), '354')) {
            fclose($fp);
            throw new RuntimeException('El servidor SMTP rechazó el inicio de datos (DATA).');
        }

        $boundary    = '==RAMA_PDF_' . md5((string)microtime(true));
        $encFromName = '=?UTF-8?B?' . base64_encode($smtpFromName) . '?=';
        $encToName   = '=?UTF-8?B?' . base64_encode($nombreCli) . '?=';
        $encSubject  = '=?UTF-8?B?' . base64_encode($asunto) . '?=';
        $htmlB64     = chunk_split(base64_encode($cuerpoCorreo));
        $pdfB64      = chunk_split(base64_encode((string)file_get_contents($pdfFile)));

        $rawMsg  = "Date: " . date('r') . "\r\n";
        $rawMsg .= "From: {$encFromName} <{$smtpUser}>\r\n";
        $rawMsg .= "To: {$encToName} <{$emailDestino}>\r\n";
        $rawMsg .= "Subject: {$encSubject}\r\n";
        $rawMsg .= "Message-ID: <" . uniqid('rama_', true) . "@mancolona.local>\r\n";
        $rawMsg .= "MIME-Version: 1.0\r\n";
        $rawMsg .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n";

        $rawMsg .= "--{$boundary}\r\n";
        $rawMsg .= "Content-Type: text/html; charset=UTF-8\r\n";
        $rawMsg .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $rawMsg .= $htmlB64 . "\r\n";

        $rawMsg .= "--{$boundary}\r\n";
        $rawMsg .= "Content-Type: application/pdf; name=\"{$pdfName}\"\r\n";
        $rawMsg .= "Content-Transfer-Encoding: base64\r\n";
        $rawMsg .= "Content-Disposition: attachment; filename=\"{$pdfName}\"\r\n\r\n";
        $rawMsg .= $pdfB64 . "\r\n";

        $rawMsg .= "--{$boundary}--\r\n.\r\n";

        fwrite($fp, $rawMsg);
        $rSent = $readSmtp($fp);
        fwrite($fp, "QUIT\r\n");
        fclose($fp);

        if (!str_starts_with($rSent, '250')) {
            throw new RuntimeException('No se confirmó el envío SMTP: ' . trim($rSent));
        }
    }

    @unlink($pdfFile);
    echo 'success';
} catch (Throwable $e) {
    @unlink($pdfFile);
    echo 'Error al enviar correo: ' . $esc($e->getMessage());
}