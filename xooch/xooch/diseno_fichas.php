<?php
@ini_set('default_socket_timeout', '4');
error_reporting(0);
ini_set('display_errors', 0);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
require_once 'conexion.php';
require 'seguridad.php';
require_once 'motor_fichas.php';
require_once 'mikrotik_api_v7.php';

function normalizarUtf8Perfil($str) {
    $str = trim((string)$str, "\0\r\n");
    if ($str === '') return '';
    if (!mb_check_encoding($str, 'UTF-8')) {
        $str = @mb_convert_encoding($str, 'UTF-8', 'Windows-1252');
    }
    return $str;
}

function detectarMimeImagenSegura($tmpPath, $origName = '') {
    $ext = strtolower(pathinfo((string)$origName, PATHINFO_EXTENSION));
    if ($ext === 'svg') {
        return 'image/svg+xml';
    }
    if (function_exists('getimagesize')) {
        $info = @getimagesize($tmpPath);
        if (is_array($info) && !empty($info['mime'])) {
            return $info['mime'];
        }
    }
    if (function_exists('mime_content_type')) {
        $m = @mime_content_type($tmpPath);
        if ($m) return $m;
    }
    $mapa = [
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp'
    ];
    return $mapa[$ext] ?? '';
}

function construirScriptOnLogin($dias, $horas, $minutos) {
    $d = max(0, (int)$dias);
    $h = max(0, (int)$horas);
    $m = max(0, (int)$minutos);
    if ($d === 0 && $h === 0 && $m === 0) {
        $h = 1;
    }

    return ":local tminutos {$m}\n"
         . ":local thoras {$h}\n"
         . ":local tdias {$d}\n\n"
         . ":if ([:len [/system scheduler find name=\"\$user\"]] = 0) do={\n"
         . "    :local atime [/system clock get time]\n"
         . "    :local adate [/system clock get date]\n"
         . "    :local intervalo (\$tdias . \"d\" . \$thoras . \"h\" . \$tminutos . \"m\")\n\n"
         . "    /system scheduler add name=\"\$user-temp\" start-date=\$adate start-time=\$atime interval=\$intervalo on-event=\"\"\n\n"
         . "    :delay 1s\n\n"
         . "    :local nextrun [/system scheduler get [find name=\"\$user-temp\"] next-run]\n"
         . "    /system scheduler remove [find name=\"\$user-temp\"]\n\n"
         . "    :local startDate [:pick \$nextrun 0 10]\n"
         . "    :local startTime [:pick \$nextrun 11 19]\n\n"
         . "    /ip hotspot user set [find name=\$user] comment=\"Vence el \$startDate a las \$startTime\"\n\n"
         . "    /system scheduler add \\\n"
         . "        name=\"\$user\" \\\n"
         . "        comment=\"Corte ficha \$user\" \\\n"
         . "        start-date=\$startDate \\\n"
         . "        start-time=\$startTime \\\n"
         . "        on-event=\"/ip hotspot active remove [find user=\$user]; /ip hotspot cookie remove [find user=\$user]; /ip hotspot user set [find name=\$user] disabled=yes; /system scheduler remove [find name=\$user];\"\n"
         . "}";
}

$cfg = $pdo->query("SELECT * FROM ajustes WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$nombre_red = trim((string)($cfg['nombre_red'] ?? '')) ?: 'XOOCH';
$simbolo    = $cfg['simbolo'] ?? '$';
$moneda     = $cfg['moneda'] ?? 'MXN';
$mk_ip      = trim((string)($cfg['mikrotik_ip'] ?? ''));
$mk_user    = trim((string)($cfg['mikrotik_user'] ?? ''));
$mk_pass    = (string)(rama_descifrar($cfg['mikrotik_pass']) ?? '');
$mk_port    = (int)($cfg['mikrotik_port'] ?? 8728) ?: 8728;
$ip_hotspot = trim((string)($cfg['hotspot_ip'] ?? ''));

$diseno = cargarDisenoFicha($pdo);
$alerta = null;

// 1. Guardar / Actualizar perfil directamente en MikroTik RouterOS v7
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_perfil_mikrotik'])) {
    $pfNombre     = trim((string)($_POST['mk_pf_nombre'] ?? ''));
    $pfDias       = max(0, (int)($_POST['mk_pf_dias'] ?? 0));
    $pfHoras      = max(0, (int)($_POST['mk_pf_horas'] ?? 1));
    $pfMinutos    = max(0, (int)($_POST['mk_pf_minutos'] ?? 0));
    $pfRateLimit  = trim((string)($_POST['mk_pf_rate_limit'] ?? '7M/7M'));
    $pfShared     = max(1, (int)($_POST['mk_pf_shared_users'] ?? 1));
    $pfPool       = trim((string)($_POST['mk_pf_address_pool'] ?? 'none')) ?: 'none';
    $pfIdle       = trim((string)($_POST['mk_pf_idle_timeout'] ?? 'none')) ?: 'none';
    $pfAutoref    = trim((string)($_POST['mk_pf_autorefresh'] ?? '00:01:00')) ?: '00:01:00';
    $pfAddCookie  = isset($_POST['mk_pf_add_cookie']) ? 'yes' : 'no';
    $pfCookieTime = trim((string)($_POST['mk_pf_cookie_timeout'] ?? '1d 00:00:00')) ?: '1d 00:00:00';
    $pfStatusPage = trim((string)($_POST['mk_pf_status_page'] ?? 'always')) ?: 'always';
    $pfTarifa     = (float)($_POST['mk_pf_tarifa'] ?? 0);
    $pfColor      = trim((string)($_POST['mk_pf_color'] ?? '#0284c7')) ?: '#0284c7';
    $vincularTar  = isset($_POST['mk_pf_vincular_tarifa']);

    $scriptRaw = (string)($_POST['mk_pf_on_login'] ?? '');
    $scriptClean = str_replace(["\r\n", "\r"], "\n", trim($scriptRaw));
    if ($scriptClean === '') {
        $scriptClean = construirScriptOnLogin($pfDias, $pfHoras, $pfMinutos);
    }

    if ($pfNombre === '') {
        $alerta = [
            'icono'  => 'warning',
            'titulo' => 'Nombre requerido',
            'texto'  => 'Debes escribir un nombre para el perfil Hotspot (ejemplo: 1-HORA).'
        ];
    } elseif ($mk_ip === '' || $mk_user === '') {
        $alerta = [
            'icono'  => 'error',
            'titulo' => 'Sin nodo MikroTik enlazado',
            'texto'  => 'Configura y activa primero tu router MikroTik en la sección Nodos.'
        ];
    } else {
        $API = new RamaRouterOSv7();
        $API->timeout = 5;
        if (!$API->connect($mk_ip, $mk_user, $mk_pass, $mk_port)) {
            $alerta = [
                'icono'  => 'error',
                'titulo' => 'No se pudo conectar a RouterOS',
                'texto'  => $API->lastError ?: "Sin respuesta desde {$mk_ip}:{$mk_port}"
            ];
        } else {
            $listaActual = $API->comm('/ip/hotspot/user/profile/print');
            $idExistente = null;
            if (is_array($listaActual)) {
                foreach ($listaActual as $item) {
                    if (is_array($item) && isset($item['name']) && normalizarUtf8Perfil($item['name']) === $pfNombre) {
                        $idExistente = $item['.id'] ?? null;
                        break;
                    }
                }
            }

            $paramsApi = [
                'name'               => $pfNombre,
                'address-pool'       => $pfPool,
                'idle-timeout'       => $pfIdle,
                'status-autorefresh' => $pfAutoref,
                'shared-users'       => (string)$pfShared,
                'rate-limit'         => $pfRateLimit,
                'add-mac-cookie'     => $pfAddCookie,
                'open-status-page'   => $pfStatusPage,
                'transparent-proxy'  => 'no',
                'on-login'           => $scriptClean
            ];
            if ($pfAddCookie === 'yes') {
                $paramsApi['mac-cookie-timeout'] = $pfCookieTime;
            }

            if ($idExistente !== null) {
                $paramsApi['.id'] = $idExistente;
                $respMk = $API->comm('/ip/hotspot/user/profile/set', $paramsApi);
                $accionTxt = 'actualizado';
            } else {
                $respMk = $API->comm('/ip/hotspot/user/profile/add', $paramsApi);
                $accionTxt = 'creado';
            }
            $API->disconnect();

            $trapMsg = '';
            if (is_array($respMk) && isset($respMk['!trap'][0]['message'])) {
                $trapMsg = normalizarUtf8Perfil($respMk['!trap'][0]['message']);
            }

            if ($trapMsg !== '') {
                $alerta = [
                    'icono'  => 'error',
                    'titulo' => 'RouterOS rechazó el perfil',
                    'texto'  => $trapMsg
                ];
            } else {
                if ($vincularTar) {
                    asegurarEsquemaPlantillas($pdo);
                    $reglasCur = normalizarReglasTarifas($diseno['reglas_color'] ?? '{}', $diseno['color_base'] ?? '#0f172a');
                    unset($reglasCur['default']);

                    $reemplazado = false;
                    $normBuscado = normalizarClavePerfil($pfNombre);
                    foreach ($reglasCur as $k => $rg) {
                        if (normalizarClavePerfil($rg['tipo'] ?? '') === $normBuscado) {
                            $reglasCur[$k] = [
                                'tipo'   => $pfNombre,
                                'color'  => $pfColor,
                                'precio' => $pfTarifa
                            ];
                            $reemplazado = true;
                            break;
                        }
                    }
                    if (!$reemplazado) {
                        $claveNueva = (string)$pfTarifa;
                        if (isset($reglasCur[$claveNueva])) {
                            $claveNueva = $pfTarifa . '_' . (count($reglasCur) + 1);
                        }
                        $reglasCur[$claveNueva] = [
                            'tipo'   => $pfNombre,
                            'color'  => $pfColor,
                            'precio' => $pfTarifa
                        ];
                    }

                    $jsonReg = json_encode($reglasCur, JSON_UNESCAPED_UNICODE);
                    $pdo->prepare("UPDATE plantillas_fichas SET reglas_color = :r WHERE id = 1")->execute([':r' => $jsonReg]);
                    $diseno = cargarDisenoFicha($pdo);
                }

                $alerta = [
                    'icono'  => 'success',
                    'titulo' => "Perfil {$pfNombre} {$accionTxt}",
                    'texto'  => "Se aplicó la configuración ({$pfRateLimit}, {$pfDias}d {$pfHoras}h {$pfMinutos}m) y el script de corte en MikroTik."
                ];
            }
        }
    }
}

// 2. Guardar tarifas y diseño de ficha
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_diseno'])) {
    try {
        asegurarEsquemaPlantillas($pdo);

        $precios   = $_POST['regla_precio'] ?? [];
        $perfiles  = $_POST['regla_perfil'] ?? [];
        $colores   = $_POST['regla_color'] ?? [];
        $colorBase = trim((string)($_POST['color_base'] ?? '#0f172a')) ?: '#0f172a';
        $htmlTpl   = trim((string)($_POST['html_template'] ?? '')) ?: obtenerHtmlBaseFicha();

        $logoActual = (string)($diseno['logo'] ?? '');
        if (isset($_POST['quitar_logo']) && $_POST['quitar_logo'] === '1') {
            $logoActual = '';
        }
        if (!empty($_FILES['logo_file']['tmp_name']) && is_uploaded_file($_FILES['logo_file']['tmp_name'])) {
            $mime = detectarMimeImagenSegura($_FILES['logo_file']['tmp_name'], $_FILES['logo_file']['name'] ?? '');
            if (in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml'], true)) {
                $rawImg = @file_get_contents($_FILES['logo_file']['tmp_name']);
                if ($rawImg !== false && strlen($rawImg) <= 2097152) {
                    $logoActual = 'data:' . $mime . ';base64,' . base64_encode($rawImg);
                }
            }
        }

        $reglasNuevas = [];
        $total = max(count($precios), count($perfiles));
        for ($i = 0; $i < $total; $i++) {
            $pf = trim((string)($perfiles[$i] ?? ''));
            $pr = (float)($precios[$i] ?? 0);
            $cl = trim((string)($colores[$i] ?? '#0284c7')) ?: '#0284c7';
            if ($pf === '') continue;

            $clave = (string)$pr;
            if (isset($reglasNuevas[$clave])) {
                $clave = $pr . '_' . ($i + 1);
            }
            $reglasNuevas[$clave] = [
                'tipo'   => $pf,
                'color'  => $cl,
                'precio' => $pr
            ];
        }

        $jsonReglas = empty($reglasNuevas) ? '{"_limpio":1}' : json_encode($reglasNuevas, JSON_UNESCAPED_UNICODE);

        $stUpd = $pdo->prepare("INSERT INTO plantillas_fichas (id, html_template, reglas_color, logo, color_base)
            VALUES (1, :h, :r, :l, :cb)
            ON CONFLICT(id) DO UPDATE SET
                html_template = excluded.html_template,
                reglas_color  = excluded.reglas_color,
                logo          = excluded.logo,
                color_base    = excluded.color_base");
        $stUpd->execute([
            ':h'  => $htmlTpl,
            ':r'  => $jsonReglas,
            ':l'  => $logoActual,
            ':cb' => $colorBase
        ]);

        $colsExistentes = $pdo->query("PRAGMA table_info(plantillas_fichas)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (in_array('logo_base64', $colsExistentes, true)) {
            $pdo->prepare("UPDATE plantillas_fichas SET logo_base64 = :l WHERE id = 1")->execute([':l' => $logoActual]);
        }
        if (in_array('codigo_html', $colsExistentes, true)) {
            $pdo->prepare("UPDATE plantillas_fichas SET codigo_html = :h WHERE id = 1")->execute([':h' => $htmlTpl]);
        }
        if (in_array('logo_ruta', $colsExistentes, true)) {
            $pdo->prepare("UPDATE plantillas_fichas SET logo_ruta = :l WHERE id = 1")->execute([':l' => $logoActual]);
        }

        $diseno = cargarDisenoFicha($pdo);
        $alerta = [
            'icono'  => 'success',
            'titulo' => 'Configuración Guardada',
            'texto'  => 'Las tarifas por perfil y el diseño de ficha se actualizaron correctamente.'
        ];
    } catch (Throwable $e) {
        $alerta = [
            'icono'  => 'error',
            'titulo' => 'Error al Guardar Configuración',
            'texto'  => $e->getMessage()
        ];
    }
}

$nodoEstado = 'sin_enlace';
$perfilesMikrotik = [];
$detallesPerfilesMk = [];

if ($mk_ip !== '' && $mk_user !== '') {
    $API = new RamaRouterOSv7();
    $API->timeout = 4;
    if ($API->connect($mk_ip, $mk_user, $mk_pass, $mk_port)) {
        $nodoEstado = 'online';
        $rawP = $API->comm('/ip/hotspot/user/profile/print');
        $API->disconnect();
        if (is_array($rawP)) {
            foreach ($rawP as $p) {
                if (!is_array($p) || !isset($p['name'])) continue;
                $np = normalizarUtf8Perfil($p['name']);
                $lp = strtolower(trim($np));
                if ($lp !== '' && $lp !== 'default' && $lp !== 'default-encryption') {
                    $perfilesMikrotik[] = $np;
                    $detallesPerfilesMk[$np] = [
                        'name'               => $np,
                        'rate_limit'         => normalizarUtf8Perfil($p['rate-limit'] ?? '7M/7M') ?: '7M/7M',
                        'shared_users'       => (int)($p['shared-users'] ?? 1) ?: 1,
                        'address_pool'       => normalizarUtf8Perfil($p['address-pool'] ?? 'none') ?: 'none',
                        'idle_timeout'       => normalizarUtf8Perfil($p['idle-timeout'] ?? 'none') ?: 'none',
                        'status_autorefresh' => normalizarUtf8Perfil($p['status-autorefresh'] ?? '00:01:00') ?: '00:01:00',
                        'add_mac_cookie'     => (($p['add-mac-cookie'] ?? 'yes') !== 'no' && ($p['add-mac-cookie'] ?? 'true') !== 'false'),
                        'mac_cookie_timeout' => normalizarUtf8Perfil($p['mac-cookie-timeout'] ?? '1d 00:00:00') ?: '1d 00:00:00',
                        'open_status_page'   => normalizarUtf8Perfil($p['open-status-page'] ?? 'always') ?: 'always',
                        'on_login'           => normalizarUtf8Perfil($p['on-login'] ?? '')
                    ];
                }
            }
        }
        $perfilesMikrotik = array_values(array_unique($perfilesMikrotik));
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS config_local (clave TEXT PRIMARY KEY, valor TEXT)");
            $stCp = $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES ('mikrotik_perfiles_cache', :v)
                                   ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor");
            $stCp->execute([':v' => json_encode($perfilesMikrotik, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) {}
    } else {
        $nodoEstado = 'offline';
        try {
            $rawCache = $pdo->query("SELECT valor FROM config_local WHERE clave = 'mikrotik_perfiles_cache'")->fetchColumn();
            if ($rawCache) {
                $dec = json_decode($rawCache, true);
                if (is_array($dec)) $perfilesMikrotik = $dec;
            }
        } catch (Throwable $e) {}
    }
}

$reglasGuardadas = normalizarReglasTarifas($diseno['reglas_color'] ?? '{}', $diseno['color_base'] ?? '#0f172a');
unset($reglasGuardadas['default']);

$paletaColores = ['#0284c7', '#6366f1', '#d97706', '#059669', '#0d9488', '#dc2626', '#9333ea', '#e11d48'];
$filasTarifas = [];
$perfilesYaListados = [];

foreach ($reglasGuardadas as $k => $rg) {
    $pf = trim((string)($rg['tipo'] ?? ''));
    if ($pf === '') continue;
    $filasTarifas[] = [
        'precio' => (float)($rg['precio'] ?? $k),
        'perfil' => $pf,
        'color'  => $rg['color'] ?: '#0284c7'
    ];
    $perfilesYaListados[normalizarClavePerfil($pf)] = true;
}

if ($mk_ip !== '' && !empty($perfilesMikrotik)) {
    foreach ($perfilesMikrotik as $pfMk) {
        $claveNorm = normalizarClavePerfil($pfMk);
        if (!isset($perfilesYaListados[$claveNorm])) {
            $filasTarifas[] = [
                'precio' => '',
                'perfil' => $pfMk,
                'color'  => $paletaColores[count($filasTarifas) % count($paletaColores)]
            ];
            $perfilesYaListados[$claveNorm] = true;
        }
    }
}

$scriptEjemplo1Hora = construirScriptOnLogin(0, 1, 0);
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH · Plantilla y Tarifas</title>
    <link href="assets/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
    <script src="assets/bootstrap.bundle.min.js" defer></script>
    <script src="assets/sweetalert2.all.min.js" defer></script>
    <script src="assets/qrcode.min.js" defer></script>
    <style>
        :root {
            --noc-bg: #f1f5f9;
            --noc-grid: rgba(15, 23, 42, 0.06);
            --noc-card: #ffffff;
            --noc-border: #cbd5e1;
            --noc-header: #0f172a;
        }
        [data-bs-theme="dark"] {
            --noc-bg: #070b14;
            --noc-grid: rgba(56, 189, 248, 0.08);
            --noc-card: #0f172a;
            --noc-border: #1e293b;
            --noc-header: #0b1120;
        }
        body {
            background-color: var(--noc-bg);
            background-image: radial-gradient(var(--noc-grid) 1px, transparent 1px);
            background-size: 20px 20px;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .noc-navbar { background: #0b1120; border-bottom: 1px solid #1e293b; }
        .noc-card {
            background-color: var(--noc-card);
            border: 1px solid var(--noc-border);
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(2, 6, 23, 0.06);
        }
        .noc-card-header {
            background-color: var(--noc-header);
            color: #f8fafc;
            border-bottom: 1px solid #1e293b;
            border-radius: 7px 7px 0 0;
        }
        .btn-tech { border-radius: 6px; font-weight: 600; letter-spacing: 0.2px; }
        .preview-stage {
            background-color: #0b1120;
            background-image: linear-gradient(rgba(56, 189, 248, 0.07) 1px, transparent 1px),
                              linear-gradient(90deg, rgba(56, 189, 248, 0.07) 1px, transparent 1px);
            background-size: 16px 16px;
            border-radius: 8px;
            padding: 28px;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 185px;
        }
        .noc-footer {
            margin-top: auto;
            border-top: 1px solid var(--noc-border);
            background-color: var(--noc-card);
        }
    </style>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
<style id="xooch-daylight-contrast">
  html[data-bs-theme="light"] .text-secondary,
  html[data-bs-theme="light"] .text-muted,
  html[data-bs-theme="light"] small,
  html[data-bs-theme="light"] label,
  html[data-bs-theme="light"] .form-label {
    color: #1e293b !important;
    opacity: 1 !important;
  }
  html[data-bs-theme="light"] .card,
  html[data-bs-theme="light"] .panel,
  html[data-bs-theme="light"] .box,
  html[data-bs-theme="light"] table {
    color: #0f172a;
  }
  html[data-bs-theme="light"] .btn:disabled,
  html[data-bs-theme="light"] button:disabled {
    color: #334155 !important;
    background-color: #e2e8f0 !important;
    border-color: #94a3b8 !important;
    opacity: 0.9 !important;
  }
</style>
</head>
<body>

    <?php $extraNavbarControls = '<button type="button" class="btn btn-outline-secondary btn-sm btn-tech text-light" onclick="alternarTema()">
                    <i class="fas fa-moon" id="iconoTema"></i>
                </button>'; include 'sidebar_rama.php'; ?>

    <form method="POST" enctype="multipart/form-data" id="formDisenoTarifas">
        <div class="container-fluid px-4 mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <div>
                    <h4 class="fw-bold mb-0"><i class="fas fa-sliders-h text-info me-2"></i>Plantilla de Tokens y Tarifas por Perfil</h4>
                    <small class="text-body-secondary font-monospace">Vinculación de perfiles RouterOS con tarifas y código de color</small>
                </div>
                <button type="submit" name="guardar_diseno" class="btn btn-primary btn-tech px-4 py-2 fw-bold" style="background:#0284c7; border-color:#0284c7;">
                    <i class="fas fa-save me-2"></i> Guardar Configuración
                </button>
            </div>

            <div class="row g-4">
                <div class="col-lg-6 d-flex flex-column gap-4">
                    <div class="noc-card overflow-hidden">
                        <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                                <i class="fas fa-tag text-info me-2"></i>Mapeo Tarifario RouterOS
                            </span>
                            <?php if ($nodoEstado === 'online'): ?>
                                <span class="badge bg-success bg-opacity-25 text-success font-monospace border border-success border-opacity-50">Nodo online</span>
                            <?php elseif ($nodoEstado === 'offline'): ?>
                                <span class="badge bg-warning bg-opacity-25 text-warning font-monospace border border-warning border-opacity-50">Nodo offline</span>
                            <?php else: ?>
                                <span class="badge bg-danger bg-opacity-25 text-danger font-monospace border border-danger border-opacity-50">Sin MikroTik enlazado</span>
                            <?php endif; ?>
                        </div>

                        <div class="p-3 p-md-4">
                            <?php if ($mk_ip === '' && empty($filasTarifas)): ?>
                                <div class="text-center py-5 px-3 border rounded bg-body-tertiary">
                                    <i class="fas fa-plug fa-2x text-secondary mb-3"></i>
                                    <h6 class="fw-bold mb-1">No hay un router MikroTik enlazado</h6>
                                    <p class="small text-body-secondary mb-3">
                                        Conecta primero tu MikroTik en <strong>Nodos</strong> para cargar automáticamente sus perfiles Hotspot y asignarles precio aquí.
                                    </p>
                                    <a href="routers.php" class="btn btn-primary btn-sm btn-tech px-3" style="background:#0284c7; border-color:#0284c7;">
                                        <i class="fas fa-network-wired me-1"></i> Ir a Enlazar MikroTik
                                    </a>
                                </div>
                            <?php else: ?>
                                <div class="row g-2 mb-2 px-1 text-uppercase fw-bold text-body-secondary" style="font-size:0.75rem;">
                                    <div class="col-3">Tarifa (<?= htmlspecialchars($simbolo) ?>)</div>
                                    <div class="col-4">Perfil RouterOS</div>
                                    <div class="col-2">Color</div>
                                    <div class="col-3 text-end">Acción</div>
                                </div>

                                <div id="contenedorReglasTarifa" class="d-flex flex-column gap-2 mb-3">
                                    <?php foreach ($filasTarifas as $fila): ?>
                                        <div class="row g-2 align-items-center fila-regla">
                                            <div class="col-3">
                                                <input type="number" step="0.01" min="0" name="regla_precio[]" class="form-control font-monospace fw-bold inp-precio" placeholder="0.00" value="<?= htmlspecialchars((string)$fila['precio']) ?>" oninput="actualizarPreviewDesdeFila(this)">
                                            </div>
                                            <div class="col-4">
                                                <?php if (!empty($perfilesMikrotik)): ?>
                                                    <select name="regla_perfil[]" class="form-select font-monospace fw-semibold sel-perfil" onchange="actualizarPreviewDesdeFila(this)">
                                                        <?php if (!in_array($fila['perfil'], $perfilesMikrotik, true)): ?>
                                                            <option value="<?= htmlspecialchars($fila['perfil']) ?>" selected><?= htmlspecialchars($fila['perfil']) ?></option>
                                                        <?php endif; ?>
                                                        <?php foreach ($perfilesMikrotik as $pmk): ?>
                                                            <option value="<?= htmlspecialchars($pmk) ?>" <?= ($pmk === $fila['perfil']) ? 'selected' : '' ?>><?= htmlspecialchars($pmk) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                <?php else: ?>
                                                    <input type="text" name="regla_perfil[]" class="form-control font-monospace fw-semibold sel-perfil" value="<?= htmlspecialchars($fila['perfil']) ?>" oninput="actualizarPreviewDesdeFila(this)">
                                                <?php endif; ?>
                                            </div>
                                            <div class="col-2">
                                                <input type="color" name="regla_color[]" class="form-control form-control-color w-100 inp-color" value="<?= htmlspecialchars($fila['color']) ?>" oninput="actualizarPreviewDesdeFila(this)">
                                            </div>
                                            <div class="col-3 text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <button type="button" class="btn btn-outline-info btn-sm" title="Configurar perfil y script en MikroTik" onclick="abrirModalEditarPerfilFila(this)">
                                                        <i class="fas fa-terminal"></i>
                                                    </button>
                                                    <button type="button" class="btn btn-outline-secondary btn-sm" title="Previsualizar esta tarifa" onclick="previsualizarFila(this)">
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                    <button type="button" class="btn btn-outline-danger btn-sm" title="Quitar fila" onclick="eliminarFilaRegla(this)">
                                                        <i class="fas fa-times"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="d-flex justify-content-between align-items-center pt-3 border-top flex-wrap gap-2">
                                    <div class="d-flex gap-2 flex-wrap">
                                        <button type="button" class="btn btn-outline-primary btn-sm btn-tech" onclick="agregarFilaRegla()">
                                            <i class="fas fa-plus me-1"></i> Añadir Regla
                                        </button>
                                        <?php if ($mk_ip !== ''): ?>
                                            <button type="button" class="btn btn-success btn-sm btn-tech" onclick="abrirModalNuevoPerfil()">
                                                <i class="fas fa-server me-1"></i> Crear Perfil MikroTik
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="small text-body-secondary">Color base:</span>
                                        <input type="color" name="color_base" id="inpColorBase" class="form-control form-control-color" value="<?= htmlspecialchars($diseno['color_base'] ?? '#0f172a') ?>" oninput="renderizarPrevisualizacion()">
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                                    <div class="noc-card overflow-hidden">
                        <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                                <i class="fas fa-palette text-info me-2"></i>Galería de Diseños Prediseñados
                            </span>
                            <span class="badge bg-info bg-opacity-25 text-info font-monospace border border-info border-opacity-50">Clic para aplicar</span>
                        </div>
                        <div class="p-3">
                            <div class="row g-2" id="gridGaleriaDisenos"></div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6 d-flex flex-column gap-4">
                    <div class="noc-card overflow-hidden">
                        <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                                <i class="fas fa-eye text-info me-2"></i>Previsualización de Ficha (4×7 Carta)
                            </span>
                            <span class="badge bg-secondary font-monospace">184 × 112 px</span>
                        </div>
                        <div class="p-3 p-md-4">
                            <div class="preview-stage mb-3">
                                <div id="contenedorPreviewFicha"></div>
                            </div>
                            <div class="d-flex justify-content-between align-items-end flex-wrap gap-2">
                                <div>
                                    <label class="form-label fw-semibold small mb-1">Logotipo de Red (PNG/SVG/WEBP)</label>
                                    <input type="file" name="logo_file" id="inpLogoFile" class="form-control form-control-sm" accept=".png,.jpg,.jpeg,.webp,.svg" onchange="previsualizarLogoSubido(this)">
                                    <input type="hidden" name="quitar_logo" id="inpQuitarLogo" value="0">
                                </div>
                                <div class="d-flex gap-2">
                                    <?php if (!empty($diseno['logo'])): ?>
                                        <button type="button" class="btn btn-outline-danger btn-sm btn-tech" onclick="quitarLogoActual()">
                                            <i class="fas fa-trash me-1"></i> Quitar Logo
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-outline-warning btn-sm btn-tech" onclick="restaurarHtmlBase()">
                                        <i class="fas fa-undo me-1"></i> Restaurar HTML Base
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="noc-card overflow-hidden">
                        <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                                <i class="fas fa-code text-info me-2"></i>Código Fuente HTML
                            </span>
                            <span class="small font-monospace text-secondary">{{usuario}} {{clave}} {{precio}} {{perfil}} {{color}} {{qr}}</span>
                        </div>
                        <div class="p-3">
                            <textarea name="html_template" id="txtHtmlTemplate" rows="6" class="form-control font-monospace small" oninput="renderizarPrevisualizacion()"><?= htmlspecialchars((string)$diseno['html_template'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <!-- Modal Crear / Actualizar Perfil Hotspot en MikroTik RouterOS -->
    <div class="modal fade" id="modalPerfilMikrotik" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content noc-card">
                <form method="POST" onsubmit="mostrarCargandoPerfilMk()">
                    <div class="modal-header noc-card-header py-2">
                        <h6 class="modal-title fw-bold font-monospace mb-0" id="tituloModalPerfilMk">
                            <i class="fas fa-server text-info me-2"></i>Crear Perfil Hotspot en MikroTik
                        </h6>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                    <div class="modal-body p-3 p-md-4">
                        <div class="row g-3 mb-3">
                            <div class="col-md-5">
                                <label class="form-label fw-semibold small">Nombre del Perfil (Name)</label>
                                <input type="text" name="mk_pf_nombre" id="mkPfNombre" class="form-control font-monospace fw-bold" value="1-HORA" placeholder="Ej. 1-HORA" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold small">Rate Limit (rx/tx)</label>
                                <input type="text" name="mk_pf_rate_limit" id="mkPfRateLimit" class="form-control font-monospace" value="7M/7M" placeholder="Ej. 7M/7M">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Shared Users</label>
                                <input type="number" name="mk_pf_shared_users" id="mkPfSharedUsers" class="form-control font-monospace text-center" value="1" min="1" max="50" required>
                            </div>
                        </div>

                        <div class="p-3 rounded border bg-body-tertiary mb-3">
                            <div class="fw-bold small text-uppercase text-info mb-2">
                                <i class="fas fa-clock me-1"></i> Tiempo de Corte Automático (Variables del Script)
                            </div>
                            <div class="row g-2 align-items-end">
                                <div class="col-4">
                                    <label class="form-label small mb-1">Días (<code>tdias</code>)</label>
                                    <input type="number" name="mk_pf_dias" id="mkPfDias" class="form-control font-monospace text-center" value="0" min="0" max="365" oninput="regenerarScriptPerfilMk()">
                                </div>
                                <div class="col-4">
                                    <label class="form-label small mb-1">Horas (<code>thoras</code>)</label>
                                    <input type="number" name="mk_pf_horas" id="mkPfHoras" class="form-control font-monospace text-center" value="1" min="0" max="720" oninput="regenerarScriptPerfilMk()">
                                </div>
                                <div class="col-4">
                                    <label class="form-label small mb-1">Minutos (<code>tminutos</code>)</label>
                                    <input type="number" name="mk_pf_minutos" id="mkPfMinutos" class="form-control font-monospace text-center" value="0" min="0" max="59" oninput="regenerarScriptPerfilMk()">
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Address Pool</label>
                                <input type="text" name="mk_pf_address_pool" id="mkPfPool" class="form-control font-monospace small" value="none">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Idle Timeout</label>
                                <input type="text" name="mk_pf_idle_timeout" id="mkPfIdle" class="form-control font-monospace small" value="none">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Status Autorefresh</label>
                                <input type="text" name="mk_pf_autorefresh" id="mkPfAutoref" class="form-control font-monospace small" value="00:01:00">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Open Status Page</label>
                                <select name="mk_pf_status_page" id="mkPfStatusPage" class="form-select font-monospace small">
                                    <option value="always" selected>always</option>
                                    <option value="http-login">http-login</option>
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mb-3 align-items-center">
                            <div class="col-md-4">
                                <div class="form-check form-switch mt-2">
                                    <input class="form-check-input" type="checkbox" name="mk_pf_add_cookie" id="mkPfAddCookie" checked>
                                    <label class="form-check-label small fw-semibold" for="mkPfAddCookie">Add MAC Cookie</label>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">MAC Cookie Timeout</label>
                                <input type="text" name="mk_pf_cookie_timeout" id="mkPfCookieTimeout" class="form-control font-monospace small" value="1d 00:00:00">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold small">Tarifa Ficha (<?= htmlspecialchars($simbolo) ?>)</label>
                                <input type="number" step="0.01" min="0" name="mk_pf_tarifa" id="mkPfTarifa" class="form-control font-monospace fw-bold" value="7">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label fw-semibold small">Color</label>
                                <input type="color" name="mk_pf_color" id="mkPfColor" class="form-control form-control-color w-100" value="#0284c7">
                            </div>
                        </div>

                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="mk_pf_vincular_tarifa" id="mkPfVincularTarifa" checked>
                            <label class="form-check-label small" for="mkPfVincularTarifa">
                                Guardar / actualizar automáticamente esta tarifa y color en XOOCH
                            </label>
                        </div>

                        <div>
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label fw-semibold small mb-0">
                                    <i class="fas fa-code text-info me-1"></i> Script RouterOS (<code>Scripts > On Login</code>)
                                </label>
                                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none font-monospace" onclick="regenerarScriptPerfilMk()">
                                    Restaurar script base
                                </button>
                            </div>
                            <textarea name="mk_pf_on_login" id="mkPfOnLogin" rows="9" class="form-control font-monospace" style="font-size:0.78rem;"><?= htmlspecialchars($scriptEjemplo1Hora, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                        </div>
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm btn-tech" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" name="guardar_perfil_mikrotik" class="btn btn-primary btn-sm btn-tech px-4 fw-bold" style="background:#0284c7; border-color:#0284c7;">
                            <i class="fas fa-cloud-upload-alt me-1"></i> Aplicar Perfil en MikroTik
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <footer class="noc-footer py-3 px-4">
        <div class="container-fluid d-flex flex-wrap justify-content-between align-items-center gap-2 small text-body-secondary">
            <div><strong class="font-monospace">XOOCH</strong> · Administración de fichas para redes comunitarias</div>
            <div>Creado por el <strong>Colectivo Yum Kaax</strong> · Pensado para las redes comunitarias y la autonomía · <span class="text-info">Software Libre</span></div>
        </div>
    </footer>

    <script>
        const perfilesDisponibles = <?= json_encode($perfilesMikrotik, JSON_UNESCAPED_UNICODE) ?>;
        const detallesPerfilesMk  = <?= json_encode($detallesPerfilesMk, JSON_UNESCAPED_UNICODE) ?>;
        const monedaActual = <?= json_encode($moneda) ?>;
        const hotspotIpRaw = <?= json_encode($ip_hotspot) ?>;
        const hotspotPortal = hotspotIpRaw ? ('http://' + hotspotIpRaw) : 'http://';
        const htmlBaseDefault = <?= json_encode(obtenerHtmlBaseFicha(), JSON_UNESCAPED_UNICODE) ?>;
        let logoPreviewData = <?= json_encode((string)($diseno['logo'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
        let previewDatos = {
            precio: '0',
            perfil: perfilesDisponibles[0] || 'SIN PERFIL',
            color: <?= json_encode($diseno['color_base'] ?? '#0f172a') ?>
        };

        function aplicarTemaGuardado() {
            const tema = localStorage.getItem('rama_theme') || 'light';
            document.documentElement.setAttribute('data-bs-theme', tema);
            const icono = document.getElementById('iconoTema');
            if (icono) icono.className = (tema === 'dark') ? 'fas fa-sun' : 'fas fa-moon';
        }

        function alternarTema() {
            const actual = document.documentElement.getAttribute('data-bs-theme') || 'light';
            localStorage.setItem('rama_theme', actual === 'dark' ? 'light' : 'dark');
            aplicarTemaGuardado();
        }

        function generarTextoScriptOnLogin(dias, horas, minutos) {
            const d = Math.max(0, parseInt(dias || '0', 10));
            const h = Math.max(0, parseInt(horas || '0', 10));
            const m = Math.max(0, parseInt(minutos || '0', 10));
            return `:local tminutos ${m}
:local thoras ${h}
:local tdias ${d}

:if ([:len [/system scheduler find name="$user"]] = 0) do={
    :local atime [/system clock get time]
    :local adate [/system clock get date]
    :local intervalo ($tdias . "d" . $thoras . "h" . $tminutos . "m")

    /system scheduler add name="$user-temp" start-date=$adate start-time=$atime interval=$intervalo on-event=""

    :delay 1s

    :local nextrun [/system scheduler get [find name="$user-temp"] next-run]
    /system scheduler remove [find name="$user-temp"]

    :local startDate [:pick $nextrun 0 10]
    :local startTime [:pick $nextrun 11 19]

    /ip hotspot user set [find name=$user] comment="Vence el $startDate a las $startTime"

    /system scheduler add \\
        name="$user" \\
        comment="Corte ficha $user" \\
        start-date=$startDate \\
        start-time=$startTime \\
        on-event="/ip hotspot active remove [find user=$user]; /ip hotspot cookie remove [find user=$user]; /ip hotspot user set [find name=$user] disabled=yes; /system scheduler remove [find name=$user];"
}`;
        }

        function regenerarScriptPerfilMk() {
            const d = document.getElementById('mkPfDias')?.value || 0;
            const h = document.getElementById('mkPfHoras')?.value || 0;
            const m = document.getElementById('mkPfMinutos')?.value || 0;
            const ta = document.getElementById('mkPfOnLogin');
            if (ta) {
                ta.value = generarTextoScriptOnLogin(d, h, m);
            }
        }

        function deducirTiempoDesdeNombre(nombre) {
            const s = (nombre || '').toLowerCase();
            let d = 0, h = 1, m = 0;
            const mDias = s.match(/(\d+)\s*d[ií]a/);
            const mSem  = s.match(/(\d+)\s*semana/);
            const mHor  = s.match(/(\d+)\s*(?:hora|hr)/);
            const mMin  = s.match(/(\d+)\s*min/);
            if (mSem) {
                d = parseInt(mSem[1], 10) * 7; h = 0; m = 0;
            } else if (mDias) {
                d = parseInt(mDias[1], 10); h = 0; m = 0;
            } else if (mHor) {
                d = 0; h = parseInt(mHor[1], 10); m = 0;
            } else if (mMin) {
                d = 0; h = 0; m = parseInt(mMin[1], 10);
            }
            return { d, h, m };
        }

        function abrirModalNuevoPerfil() {
            document.getElementById('tituloModalPerfilMk').innerHTML = '<i class="fas fa-server text-info me-2"></i>Crear Perfil Hotspot en MikroTik (Ejemplo 1-HORA)';
            document.getElementById('mkPfNombre').value        = '1-HORA';
            document.getElementById('mkPfRateLimit').value     = '7M/7M';
            document.getElementById('mkPfSharedUsers').value   = '1';
            document.getElementById('mkPfDias').value          = '0';
            document.getElementById('mkPfHoras').value         = '1';
            document.getElementById('mkPfMinutos').value       = '0';
            document.getElementById('mkPfPool').value          = 'none';
            document.getElementById('mkPfIdle').value          = 'none';
            document.getElementById('mkPfAutoref').value     = '00:01:00';
            document.getElementById('mkPfAddCookie').checked   = true;
            document.getElementById('mkPfCookieTimeout').value = '1d 00:00:00';
            document.getElementById('mkPfStatusPage').value    = 'always';
            document.getElementById('mkPfTarifa').value        = '7';
            document.getElementById('mkPfColor').value         = '#0284c7';
            regenerarScriptPerfilMk();

            const modalEl = document.getElementById('modalPerfilMikrotik');
            if (modalEl && typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        }

        function abrirModalEditarPerfilFila(btn) {
            const fila = btn.closest('.fila-regla');
            if (!fila) return;
            const nombre = fila.querySelector('.sel-perfil')?.value || '1-HORA';
            const precio = fila.querySelector('.inp-precio')?.value || '7';
            const color  = fila.querySelector('.inp-color')?.value || '#0284c7';
            const info   = detallesPerfilesMk[nombre] || {};

            document.getElementById('tituloModalPerfilMk').innerHTML = `<i class="fas fa-sliders-h text-info me-2"></i>Configurar Perfil: ${nombre}`;
            document.getElementById('mkPfNombre').value        = nombre;
            document.getElementById('mkPfRateLimit').value     = info.rate_limit || '7M/7M';
            document.getElementById('mkPfSharedUsers').value   = info.shared_users || 1;
            document.getElementById('mkPfPool').value          = info.address_pool || 'none';
            document.getElementById('mkPfIdle').value          = info.idle_timeout || 'none';
            document.getElementById('mkPfAutoref').value     = info.status_autorefresh || '00:01:00';
            document.getElementById('mkPfAddCookie').checked   = (info.add_mac_cookie !== undefined) ? !!info.add_mac_cookie : true;
            document.getElementById('mkPfCookieTimeout').value = info.mac_cookie_timeout || '1d 00:00:00';
            document.getElementById('mkPfStatusPage').value    = info.open_status_page || 'always';
            document.getElementById('mkPfTarifa').value        = precio;
            document.getElementById('mkPfColor').value         = color;

            let d = 0, h = 1, m = 0;
            const scriptExistente = info.on_login || '';
            const mD = scriptExistente.match(/:local\s+tdias\s+(\d+)/);
            const mH = scriptExistente.match(/:local\s+thoras\s+(\d+)/);
            const mM = scriptExistente.match(/:local\s+tminutos\s+(\d+)/);
            if (mD || mH || mM) {
                d = mD ? parseInt(mD[1], 10) : 0;
                h = mH ? parseInt(mH[1], 10) : 0;
                m = mM ? parseInt(mM[1], 10) : 0;
            } else {
                const ded = deducirTiempoDesdeNombre(nombre);
                d = ded.d; h = ded.h; m = ded.m;
            }
            document.getElementById('mkPfDias').value    = d;
            document.getElementById('mkPfHoras').value   = h;
            document.getElementById('mkPfMinutos').value = m;

            if (d > 1 && (!info.mac_cookie_timeout || info.mac_cookie_timeout === '1d 00:00:00')) {
                document.getElementById('mkPfCookieTimeout').value = `${d}d 00:00:00`;
            }

            regenerarScriptPerfilMk();

            const modalEl = document.getElementById('modalPerfilMikrotik');
            if (modalEl && typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        }

        function mostrarCargandoPerfilMk() {
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Aplicando perfil en MikroTik...',
                    text: 'Configurando parámetros y script on-login en RouterOS',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    didOpen: () => { Swal.showLoading(); }
                });
            }
        }

        function previsualizarFila(btn) {
            const fila = btn.closest('.fila-regla');
            if (!fila) return;
            const pr = fila.querySelector('.inp-precio')?.value || '0';
            const pf = fila.querySelector('.sel-perfil')?.value || 'PERFIL';
            const cl = fila.querySelector('.inp-color')?.value || '#0284c7';
            previewDatos = { precio: pr || '0', perfil: pf || 'PERFIL', color: cl };
            renderizarPrevisualizacion();
        }

        function actualizarPreviewDesdeFila(el) {
            const fila = el.closest('.fila-regla');
            if (fila) previsualizarFila(fila);
        }

        function eliminarFilaRegla(btn) {
            const fila = btn.closest('.fila-regla');
            if (fila) fila.remove();
            tomarPrimeraFilaComoPreview();
        }

        function agregarFilaRegla() {
            const cont = document.getElementById('contenedorReglasTarifa');
            if (!cont) return;
            const div = document.createElement('div');
            div.className = 'row g-2 align-items-center fila-regla';

            let campoPerfil = '';
            if (Array.isArray(perfilesDisponibles) && perfilesDisponibles.length > 0) {
                const opts = perfilesDisponibles.map(p => `<option value="${p.replace(/"/g, '&quot;')}">${p}</option>`).join('');
                campoPerfil = `<select name="regla_perfil[]" class="form-select font-monospace fw-semibold sel-perfil" onchange="actualizarPreviewDesdeFila(this)">${opts}</select>`;
            } else {
                campoPerfil = `<input type="text" name="regla_perfil[]" class="form-control font-monospace fw-semibold sel-perfil" placeholder="Nombre de perfil" oninput="actualizarPreviewDesdeFila(this)">`;
            }

            div.innerHTML = `
                <div class="col-3">
                    <input type="number" step="0.01" min="0" name="regla_precio[]" class="form-control font-monospace fw-bold inp-precio" placeholder="0.00" oninput="actualizarPreviewDesdeFila(this)">
                </div>
                <div class="col-4">${campoPerfil}</div>
                <div class="col-2">
                    <input type="color" name="regla_color[]" class="form-control form-control-color w-100 inp-color" value="#0284c7" oninput="actualizarPreviewDesdeFila(this)">
                </div>
                <div class="col-3 text-end">
                    <div class="d-inline-flex gap-1">
                        <button type="button" class="btn btn-outline-info btn-sm" title="Configurar perfil y script" onclick="abrirModalEditarPerfilFila(this)"><i class="fas fa-terminal"></i></button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" title="Previsualizar" onclick="previsualizarFila(this)"><i class="fas fa-eye"></i></button>
                        <button type="button" class="btn btn-outline-danger btn-sm" title="Quitar fila" onclick="eliminarFilaRegla(this)"><i class="fas fa-times"></i></button>
                    </div>
                </div>
            `;
            cont.appendChild(div);
        }

        function tomarPrimeraFilaComoPreview() {
            const primera = document.querySelector('.fila-regla');
            if (primera) {
                previsualizarFila(primera);
            } else {
                const cb = document.getElementById('inpColorBase')?.value || '#0f172a';
                previewDatos = { precio: '0', perfil: perfilesDisponibles[0] || 'SIN PERFIL', color: cb };
                renderizarPrevisualizacion();
            }
        }

        function previsualizarLogoSubido(input) {
            if (input.files && input.files[0]) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    logoPreviewData = e.target.result;
                    document.getElementById('inpQuitarLogo').value = '0';
                    renderizarPrevisualizacion();
                };
                reader.readAsDataURL(input.files[0]);
            }
        }

        function quitarLogoActual() {
            logoPreviewData = '';
            document.getElementById('inpQuitarLogo').value = '1';
            const inp = document.getElementById('inpLogoFile');
            if (inp) inp.value = '';
            renderizarPrevisualizacion();
        }

        const svgMiniQr = `<svg viewBox="0 0 36 36" width="46" height="46" xmlns="http://www.w3.org/2000/svg"><rect width="36" height="36" fill="#ffffff"/><path d="M3 3h10v10H3V3zm2 2v6h6V5H5zm2 2h2v2H7V7zm16-4h10v10H23V3zm2 2v6h6V5h-6zm2 2h2v2h-2V7zM3 23h10v10H3V23zm2 2v6h6v-6H5zm2 2h2v2H7v-2zm9-22h2v4h-2V5zm4 2h2v2h-2V7zm-4 6h4v2h-4v-2zm-11 4h4v2H5v-2zm6 0h2v4h-2v-4zm4 2h4v2h-4v-2zm6-2h2v2h-2v-2zm4 0h4v4h-4v-4zm-12 6h2v4h-2v-4zm4 2h4v2h-4v-2zm6-2h2v6h-2v-6zm4 2h4v2h-4v-2zm-8 4h2v4h-2v-4zm4 2h4v2h-4v-2z" fill="#0f172a"/></svg>`;

        const plantillasGaleria = [
            {
                id: 'boleto',
                nombre: '1. Boleto Perforado',
                etiqueta: 'Cupón',
                html: `<div style="display:inline-block; width:184px; height:112px; border:1px solid #0f172a; margin:2px; position:relative; overflow:hidden; background:#ffffff; font-family:Arial,Helvetica,sans-serif; vertical-align:top; box-sizing:border-box;"><div style="display:flex; height:100%;"><div style="flex:1; padding:5px 6px; display:flex; flex-direction:column; justify-content:space-between; border-right:1.5px dashed {{color}};"><div style="display:flex; justify-content:space-between; align-items:center; gap:4px;"><img src="{{logo}}" alt="logo" style="max-width:60px; max-height:18px; object-fit:contain; display:block;"><span style="background:{{color}}; color:#ffffff; font-size:7px; font-weight:800; padding:1px 4px; border-radius:3px; max-width:52px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{perfil}}</span></div><div style="text-align:center;"><div style="font-size:6.5px; font-weight:700; color:#64748b; letter-spacing:0.4px;">USUARIO</div><div style="font-size:12px; font-weight:900; color:#0f172a; font-family:monospace; background:#f1f5f9; border-radius:3px; padding:1px 0; margin-bottom:3px;">{{usuario}}</div><div style="font-size:6.5px; font-weight:700; color:#64748b; letter-spacing:0.4px;">CONTRASEÑA</div><div style="font-size:12px; font-weight:900; color:#0f172a; font-family:monospace; background:#f1f5f9; border-radius:3px; padding:1px 0;">{{clave}}</div></div><div style="font-size:6.5px; font-weight:700; color:#334155; text-align:center; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">http://{{hotspot_ip}}</div></div><div style="width:58px; padding:5px 4px; display:flex; flex-direction:column; justify-content:space-between; align-items:center; background:#f8fafc;"><div style="text-align:center; line-height:1;"><div style="font-size:7px; font-weight:800; color:{{color}};">{{moneda}}</div><div style="font-size:18px; font-weight:900; color:{{color}};">{{simbolo}}{{precio}}</div></div><div style="width:46px; height:46px; background:#ffffff;">{{qr}}</div><div style="font-size:6px; font-weight:800; color:#475569; letter-spacing:0.3px;">ESCANEAR</div></div></div></div>`
            },
            {
                id: 'lateral',
                nombre: '2. Banda Lateral',
                etiqueta: 'NOC',
                html: `<div style="display:inline-block; width:184px; height:112px; border:1px solid #1e293b; margin:2px; position:relative; overflow:hidden; background:#ffffff; font-family:Tahoma,sans-serif; vertical-align:top; box-sizing:border-box;"><div style="display:flex; height:100%;"><div style="width:32px; background:{{color}}; color:#ffffff; display:flex; flex-direction:column; justify-content:center; align-items:center; padding:4px 2px; text-align:center;"><span style="font-size:7px; font-weight:700; opacity:0.9;">{{moneda}}</span><span style="font-size:15px; font-weight:900; line-height:1.1;">{{simbolo}}{{precio}}</span><span style="width:16px; height:1px; background:rgba(255,255,255,0.45); margin:4px 0;"></span><span style="font-size:6.5px; font-weight:800; writing-mode:vertical-rl; transform:rotate(180deg); max-height:48px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{perfil}}</span></div><div style="flex:1; padding:5px 6px; display:flex; flex-direction:column; justify-content:space-between;"><div style="display:flex; justify-content:space-between; align-items:center;"><img src="{{logo}}" alt="logo" style="max-width:74px; max-height:20px; object-fit:contain; display:block;"><span style="font-size:7px; font-weight:800; color:{{color}}; border:1px solid {{color}}; padding:1px 4px; border-radius:3px;">WI-FI</span></div><div style="display:flex; justify-content:space-between; align-items:center; gap:5px;"><div style="flex:1;"><div style="font-size:6.5px; font-weight:700; color:#64748b;">USUARIO</div><div style="font-size:11.5px; font-weight:900; color:#0f172a; font-family:monospace; border-bottom:1.5px solid {{color}}; margin-bottom:4px;">{{usuario}}</div><div style="font-size:6.5px; font-weight:700; color:#64748b;">CLAVE</div><div style="font-size:11.5px; font-weight:900; color:#0f172a; font-family:monospace; border-bottom:1.5px solid {{color}};">{{clave}}</div></div><div style="width:46px; height:46px; background:#ffffff;">{{qr}}</div></div><div style="font-size:6.5px; font-weight:700; color:#334155; background:#f1f5f9; text-align:center; padding:2px; border-radius:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">PORTAL: http://{{hotspot_ip}}</div></div></div></div>`
            },
            {
                id: 'cabecera',
                nombre: '3. Encabezado Sólido',
                etiqueta: 'Clásico',
                html: `<div style="display:inline-block; width:184px; height:112px; border:1px solid #000000; border-radius:4px; margin:2px; position:relative; overflow:hidden; background:#ffffff; font-family:Arial,Helvetica,sans-serif; vertical-align:top; box-sizing:border-box;"><div style="background:{{color}}; color:#ffffff; padding:3px 6px; display:flex; justify-content:space-between; align-items:center; height:26px; box-sizing:border-box;"><div style="background:#ffffff; padding:1px 4px; border-radius:3px; display:flex; align-items:center; height:18px;"><img src="{{logo}}" alt="logo" style="max-width:64px; max-height:15px; object-fit:contain; display:block;"></div><div style="text-align:right; line-height:1;"><span style="font-size:7.5px; font-weight:800; opacity:0.95; margin-right:2px;">{{perfil}}</span><span style="font-size:14px; font-weight:900;">{{simbolo}}{{precio}}</span></div></div><div style="padding:5px 6px 3px 6px; display:flex; justify-content:space-between; align-items:center; gap:6px;"><div style="flex:1; text-align:center;"><div style="border:1px solid #cbd5e1; border-radius:3px; padding:2px 3px; margin-bottom:4px;"><div style="font-size:6px; font-weight:800; color:{{color}}; letter-spacing:0.5px;">USUARIO</div><div style="font-size:11.5px; font-weight:900; color:#0f172a; font-family:monospace;">{{usuario}}</div></div><div style="border:1px solid #cbd5e1; border-radius:3px; padding:2px 3px;"><div style="font-size:6px; font-weight:800; color:{{color}}; letter-spacing:0.5px;">CLAVE</div><div style="font-size:11.5px; font-weight:900; color:#0f172a; font-family:monospace;">{{clave}}</div></div></div><div style="width:46px; height:46px; background:#ffffff;">{{qr}}</div></div><div style="position:absolute; bottom:0; left:0; right:0; border-top:1px solid #e2e8f0; background:#f8fafc; color:#1e293b; text-align:center; font-size:6.5px; font-weight:700; padding:2px 4px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">CONÉCTATE EN: http://{{hotspot_ip}}</div></div>`
            },
            {
                id: 'minimal',
                nombre: '4. Ahorro de Tinta',
                etiqueta: 'Ligero',
                html: `<div style="display:inline-block; width:184px; height:112px; border:1.5px solid {{color}}; border-radius:6px; margin:2px; position:relative; overflow:hidden; background:#ffffff; font-family:Arial,Helvetica,sans-serif; vertical-align:top; box-sizing:border-box; padding:5px 6px;"><div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:3px; margin-bottom:4px;"><img src="{{logo}}" alt="logo" style="max-width:74px; max-height:19px; object-fit:contain; display:block;"><div style="text-align:right; line-height:1;"><span style="font-size:7px; font-weight:800; color:#475569;">{{moneda}}</span><span style="font-size:17px; font-weight:900; color:{{color}};">{{simbolo}}{{precio}}</span></div></div><div style="display:flex; justify-content:space-between; align-items:center; gap:5px;"><div style="flex:1;"><div style="font-size:6.5px; font-weight:800; color:#64748b;">USUARIO:</div><div style="font-size:12px; font-weight:900; color:#0f172a; font-family:monospace; margin-bottom:3px;">{{usuario}}</div><div style="font-size:6.5px; font-weight:800; color:#64748b;">CLAVE:</div><div style="font-size:12px; font-weight:900; color:#0f172a; font-family:monospace;">{{clave}}</div></div><div style="width:46px; height:46px; background:#ffffff;">{{qr}}</div></div><div style="position:absolute; bottom:4px; left:6px; right:6px; display:flex; justify-content:space-between; align-items:center; font-size:6.5px; font-weight:800; color:{{color}}; border-top:1px dashed #cbd5e1; padding-top:2px;"><span style="max-width:62px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{perfil}}</span><span style="color:#334155; max-width:104px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">http://{{hotspot_ip}}</span></div></div>`
            },
            {
                id: 'maya',
                nombre: '5. Maya Panorámico',
                etiqueta: 'Templo',
                html: `<div style="display:inline-block; width:184px; height:112px; border:1.5px solid #14532d; border-radius:4px; margin:2px; position:relative; overflow:hidden; background:#ffffff; font-family:Tahoma,sans-serif; vertical-align:top; box-sizing:border-box;"><svg viewBox="0 0 184 112" xmlns="http://www.w3.org/2000/svg" style="position:absolute; top:0; left:0; width:184px; height:112px; z-index:0; pointer-events:none;"><defs><linearGradient id="skyMaya" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#bae6fd"/><stop offset="100%" stop-color="#fef9c3"/></linearGradient></defs><rect x="0" y="0" width="184" height="36" fill="url(#skyMaya)"/><path d="M18 22 Q28 16 40 21 Q50 17 58 23 Z" fill="#ffffff" opacity="0.65"/><path d="M124 20 Q136 14 148 19 Q158 16 166 22 Z" fill="#ffffff" opacity="0.6"/><rect x="0" y="33" width="184" height="65" fill="#166534"/><path d="M0 36 Q16 30 32 35 T64 34 T96 35 T128 34 T160 35 T184 33 L184 98 L0 98 Z" fill="#15803d"/><path d="M0 46 Q20 39 40 45 T80 44 T120 45 T160 43 T184 46 L184 98 L0 98 Z" fill="#14532d" opacity="0.65"/><rect x="64" y="79" width="64" height="10" fill="#78716c"/><rect x="69" y="70" width="54" height="9" fill="#a8a29e"/><rect x="74" y="61" width="44" height="9" fill="#78716c"/><rect x="79" y="52" width="34" height="9" fill="#a8a29e"/><rect x="84" y="44" width="24" height="8" fill="#78716c"/><rect x="85" y="38" width="5" height="6" fill="#57534e"/><rect x="93" y="35" width="6" height="9" fill="#78716c"/><rect x="102" y="38" width="5" height="6" fill="#57534e"/><polygon points="91,44 101,44 107,89 85,89" fill="#d6d3d1"/><line x1="90" y1="52" x2="102" y2="52" stroke="#57534e" stroke-width="0.8"/><line x1="89" y1="61" x2="103" y2="61" stroke="#57534e" stroke-width="0.8"/><line x1="88" y1="70" x2="104" y2="70" stroke="#57534e" stroke-width="0.8"/><line x1="86" y1="79" x2="106" y2="79" stroke="#57534e" stroke-width="0.8"/><g fill="#166534"><circle cx="14" cy="64" r="14"/><circle cx="38" cy="68" r="15"/><circle cx="58" cy="76" r="13"/><circle cx="136" cy="74" r="14"/><circle cx="160" cy="66" r="16"/><circle cx="178" cy="62" r="13"/></g><g fill="#22c55e" opacity="0.45"><circle cx="24" cy="84" r="12"/><circle cx="52" cy="88" r="11"/><circle cx="122" cy="87" r="12"/><circle cx="152" cy="84" r="13"/></g></svg><div style="position:relative; z-index:1; padding:3px 6px; display:flex; justify-content:space-between; align-items:center; height:22px; box-sizing:border-box; background:rgba(255,255,255,0.78); border-bottom:1px solid rgba(20,83,45,0.25);"><img src="{{logo}}" alt="logo" style="max-width:68px; max-height:17px; object-fit:contain; display:block;"><span style="background:{{color}}; color:#ffffff; border-radius:3px; padding:1px 5px; font-size:11px; font-weight:900; line-height:1.1;"><small style="font-size:6.5px; font-weight:700;">{{moneda}}</small> {{simbolo}}{{precio}}</span></div><div style="position:relative; z-index:1; padding:4px 6px; display:flex; justify-content:space-between; align-items:center; height:74px; box-sizing:border-box;"><div style="width:74px; text-align:center;"><div style="background:rgba(255,255,255,0.88); border:1px solid {{color}}; border-radius:3px; padding:1px 2px; margin-bottom:4px;"><div style="font-size:5.5px; font-weight:800; color:#14532d; letter-spacing:0.4px;">USUARIO</div><div style="font-size:11px; font-weight:900; color:#0f172a; font-family:monospace; line-height:1.1;">{{usuario}}</div></div><div style="background:rgba(255,255,255,0.88); border:1px solid {{color}}; border-radius:3px; padding:1px 2px;"><div style="font-size:5.5px; font-weight:800; color:#14532d; letter-spacing:0.4px;">CLAVE</div><div style="font-size:11px; font-weight:900; color:#0f172a; font-family:monospace; line-height:1.1;">{{clave}}</div></div></div><div style="width:48px; height:48px; background:#ffffff; padding:1px; border-radius:3px; box-shadow:0 1px 3px rgba(0,0,0,0.25); flex-shrink:0;">{{qr}}</div></div><div style="position:absolute; bottom:0; left:0; right:0; z-index:2; height:16px; background:{{color}}; color:#ffffff; padding:0 6px; display:flex; justify-content:space-between; align-items:center; font-size:6.5px; font-weight:800;"><span style="max-width:64px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{perfil}}</span><span style="max-width:104px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">http://{{hotspot_ip}}</span></div></div>`
            },
            {
                id: 'amazonico',
                nombre: '6. Amazónico Panorámico',
                etiqueta: 'Río',
                html: `<div style="display:inline-block; width:184px; height:112px; border:1.5px solid {{color}}; border-radius:4px; margin:2px; position:relative; overflow:hidden; background:#ffffff; font-family:Arial,Helvetica,sans-serif; vertical-align:top; box-sizing:border-box;"><svg viewBox="0 0 184 112" xmlns="http://www.w3.org/2000/svg" style="position:absolute; top:0; left:0; width:184px; height:112px; z-index:0; pointer-events:none;"><defs><linearGradient id="skyAmz" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#93c5fd"/><stop offset="55%" stop-color="#fbcfe8"/><stop offset="100%" stop-color="#fde68a"/></linearGradient><linearGradient id="riverAmz" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#fde68a"/><stop offset="35%" stop-color="#cbd5e1"/><stop offset="100%" stop-color="#64748b"/></linearGradient></defs><rect x="0" y="0" width="184" height="47" fill="url(#skyAmz)"/><ellipse cx="112" cy="43" rx="28" ry="6" fill="#fef3c7" opacity="0.85"/><path d="M16 26 Q34 21 54 25 Q70 22 84 27 Z" fill="#ffffff" opacity="0.55"/><path d="M116 25 Q134 20 152 24 Q166 22 176 26 Z" fill="#ffffff" opacity="0.5"/><path d="M0 46 L0 41 Q18 37 36 41 T72 40 T108 42 T144 40 T184 41 L184 46 Z" fill="#064e3b"/><rect x="0" y="46" width="184" height="52" fill="url(#riverAmz)"/><g stroke="#fef3c7" stroke-linecap="round" opacity="0.65"><line x1="88" y1="51" x2="136" y2="51" stroke-width="1.4"/><line x1="80" y1="56" x2="142" y2="56" stroke-width="1.2"/><line x1="94" y1="61" x2="132" y2="61" stroke-width="1"/><line x1="20" y1="68" x2="54" y2="68" stroke-width="0.9"/><line x1="126" y1="84" x2="168" y2="84" stroke-width="1"/></g><ellipse cx="98" cy="83" rx="22" ry="5" fill="#1e293b" opacity="0.22"/><g><path d="M89 63 Q92 58 95 63 L96 72 L88 72 Z" fill="#b45309"/><circle cx="92" cy="56" r="2.7" fill="#92400e"/><path d="M89.5 55 Q92 52 94.5 55 L95.5 62 L88.5 62 Z" fill="#1c1917"/><path d="M74 71 Q98 76 124 69 L119 75 Q98 80 78 75 Z" fill="#78350f"/><path d="M74 71 Q98 74 124 69 Q98 71 74 71 Z" fill="#d97706"/><line x1="99" y1="65" x2="68" y2="76" stroke="#451a03" stroke-width="1.3" stroke-linecap="round"/><polygon points="68,76 61,76 60,78 67,78" fill="#451a03"/><ellipse cx="64" cy="78" rx="6" ry="1.4" fill="none" stroke="#ffffff" stroke-width="0.8" opacity="0.8"/></g></svg><div style="position:relative; z-index:1; padding:3px 6px; display:flex; justify-content:space-between; align-items:center; height:22px; box-sizing:border-box; background:rgba(255,255,255,0.78); border-bottom:1px solid rgba(15,23,42,0.18);"><img src="{{logo}}" alt="logo" style="max-width:68px; max-height:17px; object-fit:contain; display:block;"><span style="background:{{color}}; color:#ffffff; border-radius:3px; padding:1px 5px; font-size:11px; font-weight:900; line-height:1.1;"><small style="font-size:6.5px; font-weight:700;">{{moneda}}</small> {{simbolo}}{{precio}}</span></div><div style="position:relative; z-index:1; padding:4px 6px; display:flex; justify-content:space-between; align-items:center; height:74px; box-sizing:border-box;"><div style="width:74px; text-align:center;"><div style="background:rgba(255,255,255,0.88); border:1px solid {{color}}; border-radius:3px; padding:1px 2px; margin-bottom:4px;"><div style="font-size:5.5px; font-weight:800; color:#78350f; letter-spacing:0.4px;">USUARIO</div><div style="font-size:11px; font-weight:900; color:#0f172a; font-family:monospace; line-height:1.1;">{{usuario}}</div></div><div style="background:rgba(255,255,255,0.88); border:1px solid {{color}}; border-radius:3px; padding:1px 2px;"><div style="font-size:5.5px; font-weight:800; color:#78350f; letter-spacing:0.4px;">CLAVE</div><div style="font-size:11px; font-weight:900; color:#0f172a; font-family:monospace; line-height:1.1;">{{clave}}</div></div></div><div style="width:48px; height:48px; background:#ffffff; padding:1px; border-radius:3px; box-shadow:0 1px 3px rgba(0,0,0,0.25); flex-shrink:0;">{{qr}}</div></div><div style="position:absolute; bottom:0; left:0; right:0; z-index:2; height:16px; background:{{color}}; color:#ffffff; padding:0 6px; display:flex; justify-content:space-between; align-items:center; font-size:6.5px; font-weight:800;"><span style="max-width:64px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{perfil}}</span><span style="max-width:104px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">http://{{hotspot_ip}}</span></div></div>`
            }
        ];

        function aplicarDisenoGaleria(idDiseno) {
            const item = plantillasGaleria.find(d => d.id === idDiseno);
            const txt = document.getElementById('txtHtmlTemplate');
            if (item && txt) {
                txt.value = item.html;
                renderizarPrevisualizacion();
            }
        }

        function renderizarGaleriaMiniaturas() {
            const grid = document.getElementById('gridGaleriaDisenos');
            if (!grid) return;

            const svgDefaultLogo = 'data:image/svg+xml;utf8,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="76" height="20" viewBox="0 0 76 20"><text x="0" y="15" font-family="monospace" font-weight="900" font-size="13" fill="#0f172a">XOOCH</text></svg>');
            const logoSrc = logoPreviewData || svgDefaultLogo;
            const htmlActual = (document.getElementById('txtHtmlTemplate')?.value || '').trim();

            grid.innerHTML = plantillasGaleria.map(d => {
                const activo = (htmlActual === d.html.trim());
                const miniHtml = d.html
                    .replaceAll('{{usuario}}', 'DEQF')
                    .replaceAll('{{clave}}', 'DWMW')
                    .replaceAll('{{precio}}', previewDatos.precio || '7')
                    .replaceAll('{{moneda}}', monedaActual)
                    .replaceAll('{{simbolo}}', '$')
                    .replaceAll('{{perfil}}', previewDatos.perfil || '1-HORA')
                    .replaceAll('{{color}}', previewDatos.color || '#0284c7')
                    .replaceAll('{{logo}}', logoSrc)
                    .replaceAll('{{hotspot_ip}}', hotspotIpRaw || '192.168.88.1')
                    .replaceAll('{{portal}}', hotspotPortal)
                    .replaceAll('{{qr}}', svgMiniQr);

                return `
                    <div class="col-sm-6">
                        <div class="border rounded p-2 h-100 d-flex flex-column justify-content-between ${activo ? 'border-info border-2 bg-info bg-opacity-10' : 'bg-body-tertiary'}"
                             style="cursor:pointer; transition:all 0.15s;"
                             onclick="aplicarDisenoGaleria('${d.id}')">
                            <div style="background:#0b1120; border-radius:6px; height:94px; display:flex; align-items:center; justify-content:center; overflow:hidden; margin-bottom:8px;">
                                <div style="transform:scale(0.76); transform-origin:center; pointer-events:none; line-height:1;">
                                    ${miniHtml}
                                </div>
                            </div>
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="text-truncate">
                                    <div class="fw-bold small text-truncate">${d.nombre}</div>
                                    <span class="badge bg-secondary bg-opacity-25 text-body-secondary" style="font-size:0.65rem;">${d.etiqueta}</span>
                                </div>
                                <button type="button" class="btn ${activo ? 'btn-info text-dark fw-bold' : 'btn-outline-info'} btn-sm py-0 px-2" style="font-size:0.75rem;">
                                    ${activo ? 'Activo' : 'Usar'}
                                </button>
                            </div>
                        </div>
                    </div>
                `;
            }).join('');
        }

        function restaurarHtmlBase() {
            const txt = document.getElementById('txtHtmlTemplate');
            if (txt) txt.value = htmlBaseDefault;
            renderizarPrevisualizacion();
        }

        function renderizarPrevisualizacion() {
            const cont = document.getElementById('contenedorPreviewFicha');
            const txt = document.getElementById('txtHtmlTemplate');
            if (!cont || !txt) return;

            const svgDefaultLogo = 'data:image/svg+xml;utf8,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="76" height="20" viewBox="0 0 76 20"><text x="0" y="15" font-family="monospace" font-weight="900" font-size="13" fill="#0f172a">XOOCH</text></svg>');
            const logoSrc = logoPreviewData || svgDefaultLogo;
            const usaImgSrc = /src\s*=\s*["']\s*\{\{logo\}\}\s*["']/i.test(txt.value);
            const logoHtml = usaImgSrc
                ? logoSrc
                : (logoPreviewData
                    ? `<img src="${logoPreviewData}" style="max-height:24px; max-width:74px; object-fit:contain; display:block;">`
                    : ``);

            let html = txt.value
                .replaceAll('{{usuario}}', 'DEQF')
                .replaceAll('{{clave}}', 'DWMW')
                .replaceAll('{{precio}}', previewDatos.precio || '0')
                .replaceAll('{{moneda}}', monedaActual)
                .replaceAll('{{simbolo}}', '$')
                .replaceAll('{{perfil}}', previewDatos.perfil || 'SIN PERFIL')
                .replaceAll('{{color}}', previewDatos.color || '#0f172a')
                .replaceAll('{{logo}}', logoHtml)
                .replaceAll('{{hotspot_ip}}', hotspotIpRaw)
                .replaceAll('{{portal}}', hotspotPortal)
                .replaceAll('{{qr}}', '<div id="qrPreviewBox" style="width:46px; height:46px;"></div>');

            cont.innerHTML = html;
            renderizarGaleriaMiniaturas();
            const qrBox = document.getElementById('qrPreviewBox');
            if (qrBox && typeof QRCode !== 'undefined') {
                new QRCode(qrBox, {
                    text: `${hotspotPortal}/login?username=DEQF&password=DWMW`,
                    width: 46,
                    height: 46,
                    colorDark: '#000000',
                    colorLight: '#ffffff',
                    correctLevel: QRCode.CorrectLevel.L
                });
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            aplicarTemaGuardado();
            tomarPrimeraFilaComoPreview();

            <?php if ($alerta): ?>
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: <?= json_encode($alerta['icono']) ?>,
                    title: <?= json_encode($alerta['titulo']) ?>,
                    text: <?= json_encode($alerta['texto']) ?>,
                    confirmButtonColor: '#0284c7'
                });
            }
            <?php endif; ?>
        });
    </script>

        </div><!-- /.rama-content-body -->
    </div><!-- /.rama-main-area -->
</div><!-- /.rama-app-shell -->
</body>
</html>