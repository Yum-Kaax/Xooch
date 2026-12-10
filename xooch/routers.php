<?php
@ini_set('default_socket_timeout', '4');
error_reporting(0);
ini_set('display_errors', 0);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
require_once 'conexion.php';
require 'seguridad.php';
require_once 'mikrotik_api_v7.php';

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS config_local (clave TEXT PRIMARY KEY, valor TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS nodos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nombre_red TEXT DEFAULT '',
        mikrotik_ip TEXT DEFAULT '',
        mikrotik_port INTEGER DEFAULT 8728,
        mikrotik_user TEXT DEFAULT '',
        mikrotik_pass TEXT DEFAULT '',
        hotspot_ip TEXT DEFAULT '',
        simbolo TEXT DEFAULT '$',
        moneda TEXT DEFAULT 'MXN',
        activo INTEGER DEFAULT 0,
        identidad TEXT DEFAULT '',
        creado_en TEXT
    )");

    $colsA = $pdo->query("PRAGMA table_info(ajustes)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('nombre_red', $colsA, true)) {
        $pdo->exec("ALTER TABLE ajustes ADD COLUMN nombre_red TEXT DEFAULT ''");
    }
} catch (Throwable $e) {}

function normalizarTextoMk($str) {
    $str = trim((string)$str, "\0\r\n");
    if ($str === '') return '';
    if (!mb_check_encoding($str, 'UTF-8')) {
        $str = @mb_convert_encoding($str, 'UTF-8', 'Windows-1252');
    }
    return $str;
}

function probarEnlaceMikroTik($ip, $port, $user, $pass) {
    $ip   = trim((string)$ip);
    $user = trim((string)$user);
    $pass = (string)$pass;
    $port = (int)$port ?: 8728;

    if ($ip === '' || $user === '') {
        return [
            'ok'    => false,
            'error' => 'Debes ingresar la IP de RouterOS y el Usuario API.'
        ];
    }

    $API = new RamaRouterOSv7();
    $API->timeout = 4;
    if (!$API->connect($ip, $user, $pass, $port)) {
        $err = $API->lastError ?: "No se pudo establecer enlace TCP con {$ip}:{$port}";
        if (stripos($err, 'invalid user name or password') !== false) {
            $err .= ' — Verifica el usuario/contraseña en WinBox (System > Users) y que su grupo tenga permiso "api".';
        }
        return ['ok' => false, 'error' => $err];
    }

    $identidad = 'MikroTik RouterOS';
    $resId = $API->comm('/system/identity/print');
    if (is_array($resId) && !empty($resId[0]['name'])) {
        $identidad = normalizarTextoMk($resId[0]['name']);
    }

    $version = '';
    $board   = '';
    $resSys  = $API->comm('/system/resource/print');
    if (is_array($resSys) && !empty($resSys[0])) {
        $version = normalizarTextoMk($resSys[0]['version'] ?? '');
        $board   = normalizarTextoMk($resSys[0]['board-name'] ?? '');
    }

    $perfiles = [];
    $resProf = $API->comm('/ip/hotspot/user/profile/print');
    if (is_array($resProf)) {
        foreach ($resProf as $p) {
            if (!is_array($p) || !isset($p['name'])) continue;
            $np = normalizarTextoMk($p['name']);
            $lp = strtolower(trim($np));
            if ($lp !== '' && $lp !== 'default' && $lp !== 'default-encryption') {
                $perfiles[] = $np;
            }
        }
    }
    $perfiles = array_values(array_unique($perfiles));
    $API->disconnect();

    return [
        'ok'        => true,
        'identidad' => $identidad,
        'version'   => $version,
        'board'     => $board,
        'perfiles'  => $perfiles
    ];
}

function activarNodoEnBase($pdo, $datos, $perfiles = []) {
    $nombre = trim((string)$datos['nombre_red']) ?: ($datos['identidad'] ?: 'XOOCH');
    $ip     = trim((string)$datos['mikrotik_ip']);
    $port   = (int)$datos['mikrotik_port'] ?: 8728;
    $user   = trim((string)$datos['mikrotik_user']);
    $pass   = (string)rama_descifrar($datos['mikrotik_pass']);
    $hsIp   = trim((string)$datos['hotspot_ip']);
    $simb   = trim((string)$datos['simbolo']) ?: '$';
    $mon    = strtoupper(trim((string)$datos['moneda'])) ?: 'MXN';
    $ident  = trim((string)($datos['identidad'] ?? ''));

    $existeAj = (int)$pdo->query("SELECT COUNT(*) FROM ajustes WHERE id = 1")->fetchColumn();
    if ($existeAj > 0) {
        $st = $pdo->prepare("UPDATE ajustes SET
            nombre_red = :nr,
            mikrotik_ip = :ip,
            mikrotik_port = :pt,
            mikrotik_user = :us,
            mikrotik_pass = :pw,
            hotspot_ip = :hs,
            simbolo = :sb,
            moneda = :mn
            WHERE id = 1");
        $st->execute([
            ':nr' => $nombre, ':ip' => $ip, ':pt' => $port,
            ':us' => $user,   ':pw' => $pass, ':hs' => $hsIp,
            ':sb' => $simb,   ':mn' => $mon
        ]);
    } else {
        $st = $pdo->prepare("INSERT INTO ajustes (id, nombre_red, mikrotik_ip, mikrotik_port, mikrotik_user, mikrotik_pass, hotspot_ip, simbolo, moneda)
            VALUES (1, :nr, :ip, :pt, :us, :pw, :hs, :sb, :mn)");
        $st->execute([
            ':nr' => $nombre, ':ip' => $ip, ':pt' => $port,
            ':us' => $user,   ':pw' => $pass, ':hs' => $hsIp,
            ':sb' => $simb,   ':mn' => $mon
        ]);
    }

    $pdo->exec("UPDATE nodos SET activo = 0");
    $stBuscar = $pdo->prepare("SELECT id FROM nodos WHERE mikrotik_ip = :ip AND mikrotik_port = :pt LIMIT 1");
    $stBuscar->execute([':ip' => $ip, ':pt' => $port]);
    $idExistente = $stBuscar->fetchColumn();

    if ($idExistente) {
        $stUpdN = $pdo->prepare("UPDATE nodos SET
            nombre_red = :nr, mikrotik_user = :us, mikrotik_pass = :pw,
            hotspot_ip = :hs, simbolo = :sb, moneda = :mn, activo = 1, identidad = :idn
            WHERE id = :id");
        $stUpdN->execute([
            ':nr' => $nombre, ':us' => $user, ':pw' => $pass,
            ':hs' => $hsIp,   ':sb' => $simb, ':mn' => $mon,
            ':idn' => $ident, ':id' => $idExistente
        ]);
    } else {
        $stInsN = $pdo->prepare("INSERT INTO nodos (nombre_red, mikrotik_ip, mikrotik_port, mikrotik_user, mikrotik_pass, hotspot_ip, simbolo, moneda, activo, identidad, creado_en)
            VALUES (:nr, :ip, :pt, :us, :pw, :hs, :sb, :mn, 1, :idn, datetime('now'))");
        $stInsN->execute([
            ':nr' => $nombre, ':ip' => $ip, ':pt' => $port,
            ':us' => $user,   ':pw' => $pass, ':hs' => $hsIp,
            ':sb' => $simb,   ':mn' => $mon, ':idn' => $ident
        ]);
    }

    if (!empty($perfiles)) {
        $stCp = $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES ('mikrotik_perfiles_cache', :v)
                               ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor");
        $stCp->execute([':v' => json_encode($perfiles, JSON_UNESCAPED_UNICODE)]);
    } else {
        $pdo->exec("DELETE FROM config_local WHERE clave = 'mikrotik_perfiles_cache'");
    }
}

$modalResultado = null;
$formVals = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_activar_nodo'])) {
    $formVals = [
        'nombre_red'    => trim((string)($_POST['nombre_red'] ?? '')),
        'mikrotik_ip'   => trim((string)($_POST['mikrotik_ip'] ?? '')),
        'mikrotik_port' => (int)($_POST['mikrotik_port'] ?? 8728) ?: 8728,
        'mikrotik_user' => trim((string)($_POST['mikrotik_user'] ?? '')),
        'mikrotik_pass' => (string)(rama_descifrar($_POST['mikrotik_pass']) ?? ''),
        'hotspot_ip'    => trim((string)($_POST['hotspot_ip'] ?? '')),
        'simbolo'       => trim((string)($_POST['simbolo'] ?? '$')) ?: '$',
        'moneda'        => strtoupper(trim((string)($_POST['moneda'] ?? 'MXN'))) ?: 'MXN'
    ];

    $prueba = probarEnlaceMikroTik(
        $formVals['mikrotik_ip'],
        $formVals['mikrotik_port'],
        $formVals['mikrotik_user'],
        rama_descifrar($formVals['mikrotik_pass'])
    );

    if ($prueba['ok']) {
        $formVals['identidad'] = $prueba['identidad'];
        activarNodoEnBase($pdo, $formVals, $prueba['perfiles']);

        $equipoTxt = trim($prueba['board'] . ' ' . $prueba['version']);
        $cantProf  = count($prueba['perfiles']);
        $htmlOk = '<div class="text-start small font-monospace p-3 rounded border bg-body-tertiary">'
                . '<div class="mb-1"><strong>Estado:</strong> <span class="text-success fw-bold">ENLAZADO Y ACTIVO</span></div>'
                . '<div class="mb-1"><strong>Identidad RouterOS:</strong> ' . htmlspecialchars($prueba['identidad']) . '</div>'
                . '<div class="mb-1"><strong>Endpoint API:</strong> ' . htmlspecialchars($formVals['mikrotik_ip']) . ':' . (int)$formVals['mikrotik_port'] . '</div>'
                . ($equipoTxt !== '' ? '<div class="mb-1"><strong>Sistema:</strong> ' . htmlspecialchars($equipoTxt) . '</div>' : '')
                . '<div><strong>Perfiles Hotspot:</strong> ' . $cantProf . ' detectado(s)</div>'
                . '</div>';

        $modalResultado = [
            'icono'      => 'success',
            'titulo'     => 'Conectado y Nodo Activado',
            'html'       => $htmlOk,
            'ir_fichas'  => true
        ];
    } else {
        $htmlErr = '<div class="text-start small p-3 rounded border border-danger border-opacity-50 bg-danger bg-opacity-10">'
                 . '<div class="fw-bold text-danger mb-2"><i class="fas fa-ban me-1"></i> El nodo NO fue activado</div>'
                 . '<div class="font-monospace">' . htmlspecialchars($prueba['error']) . '</div>'
                 . '</div>';

        $modalResultado = [
            'icono'     => 'error',
            'titulo'    => 'No se pudo enlazar con MikroTik',
            'html'      => $htmlErr,
            'ir_fichas' => false
        ];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['activar_nodo_id'])) {
    $idNodo = (int)$_POST['activar_nodo_id'];
    $stN = $pdo->prepare("SELECT * FROM nodos WHERE id = :id LIMIT 1");
    $stN->execute([':id' => $idNodo]);
    $nd = $stN->fetch(PDO::FETCH_ASSOC);

    if ($nd) {
        $prueba = probarEnlaceMikroTik($nd['mikrotik_ip'], $nd['mikrotik_port'], $nd['mikrotik_user'], rama_descifrar($nd['mikrotik_pass']));
        if ($prueba['ok']) {
            $nd['identidad'] = $prueba['identidad'];
            activarNodoEnBase($pdo, $nd, $prueba['perfiles']);
            $modalResultado = [
                'icono'     => 'success',
                'titulo'    => 'Conectado y Nodo Activado',
                'html'      => '<div class="font-monospace small">Enlace verificado con <b>' . htmlspecialchars($prueba['identidad']) . '</b> (' . htmlspecialchars($nd['mikrotik_ip']) . ':' . (int)$nd['mikrotik_port'] . ').</div>',
                'ir_fichas' => true
            ];
        } else {
            $modalResultado = [
                'icono'     => 'error',
                'titulo'    => 'Fallo de Conexión · Nodo NO Activado',
                'html'      => '<div class="font-monospace small text-danger">' . htmlspecialchars($prueba['error']) . '</div>',
                'ir_fichas' => false
            ];
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['eliminar_nodo_id'])) {
    $idDel = (int)$_POST['eliminar_nodo_id'];
    $stCheck = $pdo->prepare("SELECT activo FROM nodos WHERE id = :id");
    $stCheck->execute([':id' => $idDel]);
    $eraActivo = (int)$stCheck->fetchColumn();

    $pdo->prepare("DELETE FROM nodos WHERE id = :id")->execute([':id' => $idDel]);
    if ($eraActivo === 1) {
        $pdo->exec("UPDATE ajustes SET nombre_red = '', mikrotik_ip = '', mikrotik_user = '', mikrotik_pass = '', hotspot_ip = '' WHERE id = 1");
        $pdo->exec("DELETE FROM config_local WHERE clave = 'mikrotik_perfiles_cache'");
    }
    $modalResultado = [
        'icono'     => 'info',
        'titulo'    => 'Nodo Eliminado',
        'html'      => 'El registro del nodo fue eliminado.',
        'ir_fichas' => false
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['actualizar_clave_operador'])) {
    $nuevaClave = trim((string)($_POST['nueva_clave_operador'] ?? ''));
    if (strlen($nuevaClave) < 4) {
        $modalResultado = [
            'icono'     => 'warning',
            'titulo'    => 'Clave muy corta',
            'html'      => 'La clave de operador debe tener al menos 4 caracteres.',
            'ir_fichas' => false
        ];
    } else {
        $actualizado = false;
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);

        if (in_array('usuarios', $tables, true)) {
            $colsU = $pdo->query("PRAGMA table_info(usuarios)")->fetchAll(PDO::FETCH_COLUMN, 1);
            $colPass = in_array('password', $colsU, true) ? 'password' : (in_array('clave', $colsU, true) ? 'clave' : null);
            if ($colPass) {
                $hash = password_hash($nuevaClave, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE usuarios SET {$colPass} = :p")->execute([':p' => $hash]);
                $actualizado = true;
            }
        }
        foreach ($colsA as $ca) {
            if (in_array($ca, ['clave_admin', 'clave_acceso', 'password_admin', 'pin_acceso'], true)) {
                $pdo->prepare("UPDATE ajustes SET {$ca} = :p WHERE id = 1")->execute([':p' => password_hash($nuevaClave, PASSWORD_DEFAULT)]);
                $actualizado = true;
            }
        }
        $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES ('operador_password_hash', :v)
                       ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor")
            ->execute([':v' => password_hash($nuevaClave, PASSWORD_DEFAULT)]);

        $modalResultado = [
            'icono'     => 'success',
            'titulo'    => 'Clave Actualizada',
            'html'      => 'La clave de acceso local se actualizó correctamente.',
            'ir_fichas' => false
        ];
    }
}

$cfg = $pdo->query("SELECT * FROM ajustes WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
if ($formVals === null) {
    $formVals = [
        'nombre_red'    => (string)($cfg['nombre_red'] ?? ''),
        'mikrotik_ip'   => (string)($cfg['mikrotik_ip'] ?? ''),
        'mikrotik_port' => (int)($cfg['mikrotik_port'] ?? 8728) ?: 8728,
        'mikrotik_user' => (string)($cfg['mikrotik_user'] ?? ''),
        'mikrotik_pass' => (string)(rama_descifrar($cfg['mikrotik_pass']) ?? ''),
        'hotspot_ip'    => (string)($cfg['hotspot_ip'] ?? ''),
        'simbolo'       => (string)($cfg['simbolo'] ?? '$'),
        'moneda'        => (string)($cfg['moneda'] ?? 'MXN')
    ];
}

$listaNodos = [];
try {
    $listaNodos = $pdo->query("SELECT * FROM nodos ORDER BY activo DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH · Nodos MikroTik</title>
    <link href="assets/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
    <script src="assets/bootstrap.bundle.min.js" defer></script>
    <script src="assets/sweetalert2.all.min.js" defer></script>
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
        .noc-footer {
            margin-top: auto;
            border-top: 1px solid var(--noc-border);
            background-color: var(--noc-card);
        }
    </style>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
</head>
<body>

    <?php $extraNavbarControls = '<button type="button" class="btn btn-outline-secondary btn-sm btn-tech text-light" onclick="alternarTema()">
                    <i class="fas fa-moon" id="iconoTema"></i>
                </button>'; include 'sidebar_rama.php'; ?>

    <div class="container-fluid px-4 mb-4">
        <div class="row g-4">
            <div class="col-lg-5">
                <div class="noc-card overflow-hidden">
                    <div class="noc-card-header px-3 py-2 d-flex align-items-center justify-content-between">
                        <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                            <i class="fas fa-server text-info me-2"></i>Conexión MikroTik y Red
                        </span>
                        <?php if ($cfg['mikrotik_ip'] ?? ''): ?>
                            <span class="badge bg-success bg-opacity-25 text-success font-monospace border border-success border-opacity-50">ENLAZADO</span>
                        <?php else: ?>
                            <span class="badge bg-danger bg-opacity-25 text-danger font-monospace border border-danger border-opacity-50">SIN ENLACE</span>
                        <?php endif; ?>
                    </div>
                    <div class="p-3 p-md-4">
                        <form method="POST" autocomplete="off" id="formConectarNodo" onsubmit="mostrarCargandoConexion()">
                            <div class="mb-3">
                                <label class="form-label fw-semibold small">Nombre de la Red</label>
                                <input type="text" name="nombre_red" id="inpNombreRed" class="form-control" placeholder="Ej. Red Comunitaria" value="<?= htmlspecialchars($formVals['nombre_red']) ?>" autocomplete="off">
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-8">
                                    <label class="form-label fw-semibold small">IP RouterOS</label>
                                    <input type="text" name="mikrotik_ip" id="inpMkIp" class="form-control font-monospace" placeholder="Ej. 192.168.88.1" value="<?= htmlspecialchars($formVals['mikrotik_ip']) ?>" autocomplete="off" required>
                                </div>
                                <div class="col-4">
                                    <label class="form-label fw-semibold small">Puerto API</label>
                                    <input type="number" name="mikrotik_port" id="inpMkPort" class="form-control font-monospace text-center" value="<?= (int)$formVals['mikrotik_port'] ?>" min="1" max="65535" required>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-6">
                                    <label class="form-label fw-semibold small">Usuario API</label>
                                    <input type="text" name="mikrotik_user" id="inpMkUser" class="form-control font-monospace" placeholder="Usuario MikroTik" value="<?= htmlspecialchars($formVals['mikrotik_user']) ?>" autocomplete="off" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold small">Clave API</label>
                                    <div class="input-group">
                                        <input type="password" name="mikrotik_pass" id="inpMkPass" class="form-control font-monospace" placeholder="Contraseña API" value="<?= htmlspecialchars(rama_descifrar($formVals['mikrotik_pass'])) ?>" autocomplete="new-password">
                                        <button type="button" class="btn btn-outline-secondary" onclick="toggleVerClave()" title="Mostrar u ocultar clave">
                                            <i class="fas fa-eye" id="icOjoClave"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-6">
                                    <label class="form-label fw-semibold small">Gateway / DNS Hotspot (QR)</label>
                                    <input type="text" name="hotspot_ip" id="inpHotspotIp" class="form-control font-monospace" placeholder="Ej. 10.5.50.1" value="<?= htmlspecialchars($formVals['hotspot_ip']) ?>" autocomplete="off">
                                </div>
                                <div class="col-3">
                                    <label class="form-label fw-semibold small">Símbolo</label>
                                    <input type="text" name="simbolo" id="inpSimbolo" class="form-control font-monospace text-center" value="<?= htmlspecialchars($formVals['simbolo']) ?>" maxlength="4">
                                </div>
                                <div class="col-3">
                                    <label class="form-label fw-semibold small">Divisa</label>
                                    <input type="text" name="moneda" id="inpMoneda" class="form-control font-monospace text-center" value="<?= htmlspecialchars($formVals['moneda']) ?>" maxlength="6">
                                </div>
                            </div>

                            <div class="d-grid">
                                <button type="submit" name="guardar_activar_nodo" id="btnGuardarNodo" class="btn btn-primary btn-tech py-2 fw-bold" style="background:#0284c7; border-color:#0284c7;">
                                    <i class="fas fa-plug me-2"></i> Guardar y Activar Nodo
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-7 d-flex flex-column gap-4">
                <div class="noc-card overflow-hidden">
                    <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                            <i class="fas fa-project-diagram text-info me-2"></i>Nodos Registrados
                        </span>
                        <span class="badge bg-info bg-opacity-10 text-info font-monospace border border-info border-opacity-25">
                            <?= htmlspecialchars($formVals['simbolo'] . ' ' . $formVals['moneda']) ?>
                        </span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="bg-body-tertiary text-uppercase" style="font-size:0.75rem;">
                                <tr>
                                    <th class="ps-3">Nombre de la Red</th>
                                    <th>Endpoint</th>
                                    <th>Estado</th>
                                    <th class="text-end pe-3">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($listaNodos)): ?>
                                    <tr>
                                        <td colspan="4" class="text-center py-4 text-body-secondary font-monospace">
                                            Sin nodos registrados aún.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($listaNodos as $nd): ?>
                                        <tr>
                                            <td class="ps-3 fw-bold">
                                                <?= htmlspecialchars($nd['nombre_red'] ?: 'Nodo MikroTik') ?>
                                                <?php if (!empty($nd['identidad'])): ?>
                                                    <div class="small text-body-secondary font-monospace fw-normal"><?= htmlspecialchars($nd['identidad']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="font-monospace"><?= htmlspecialchars($nd['mikrotik_ip']) ?>:<?= (int)$nd['mikrotik_port'] ?></td>
                                            <td>
                                                <?php if ((int)$nd['activo'] === 1): ?>
                                                    <span class="badge bg-success font-monospace">ACTIVO</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary font-monospace">INACTIVO</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end pe-3">
                                                <div class="d-inline-flex gap-1">
                                                    <button type="button" class="btn btn-outline-info btn-sm btn-tech" title="Cargar en formulario"
                                                        onclick='cargarNodoEnFormulario(<?= json_encode($nd, JSON_UNESCAPED_UNICODE) ?>)'>
                                                        <i class="fas fa-pen"></i>
                                                    </button>
                                                    <?php if ((int)$nd['activo'] !== 1): ?>
                                                        <form method="POST" class="d-inline m-0" onsubmit="mostrarCargandoConexion()">
                                                            <input type="hidden" name="activar_nodo_id" value="<?= (int)$nd['id'] ?>">
                                                            <button type="submit" class="btn btn-outline-success btn-sm btn-tech" title="Probar enlace y activar">
                                                                <i class="fas fa-plug"></i>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>
                                                    <form method="POST" class="d-inline m-0" onsubmit="return confirmarEliminarNodo(event, this, '<?= htmlspecialchars($nd['nombre_red'] ?: $nd['mikrotik_ip'], ENT_QUOTES) ?>');">
                                                        <input type="hidden" name="eliminar_nodo_id" value="<?= (int)$nd['id'] ?>">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm btn-tech" title="Eliminar nodo">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="noc-card overflow-hidden">
                    <div class="noc-card-header px-3 py-2">
                        <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                            <i class="fas fa-key text-warning me-2"></i>Seguridad de Acceso Local
                        </span>
                    </div>
                    <div class="p-3 p-md-4">
                        <form method="POST" class="row g-2 align-items-center" autocomplete="off">
                            <div class="col-sm-9">
                                <input type="password" name="nueva_clave_operador" class="form-control font-monospace" placeholder="Nueva clave de operador (mín. 4 caracteres)" minlength="4" autocomplete="new-password" required>
                            </div>
                            <div class="col-sm-3 d-grid">
                                <button type="submit" name="actualizar_clave_operador" class="btn btn-dark btn-tech">Actualizar</button>
                            </div>
                        </form>
                    </div>
                </div>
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

        function toggleVerClave() {
            const inp = document.getElementById('inpMkPass');
            const ic  = document.getElementById('icOjoClave');
            if (!inp) return;
            if (inp.type === 'password') {
                inp.type = 'text';
                if (ic) ic.className = 'fas fa-eye-slash';
            } else {
                inp.type = 'password';
                if (ic) ic.className = 'fas fa-eye';
            }
        }

        function cargarNodoEnFormulario(nd) {
            document.getElementById('inpNombreRed').value = nd.nombre_red || '';
            document.getElementById('inpMkIp').value      = nd.mikrotik_ip || '';
            document.getElementById('inpMkPort').value    = nd.mikrotik_port || 8728;
            document.getElementById('inpMkUser').value    = nd.mikrotik_user || '';
            document.getElementById('inpMkPass').value    = nd.mikrotik_pass || '';
            document.getElementById('inpHotspotIp').value = nd.hotspot_ip || '';
            document.getElementById('inpSimbolo').value   = nd.simbolo || '$';
            document.getElementById('inpMoneda').value    = nd.moneda || 'MXN';
        }

        function confirmarEliminarNodo(e, form, nombreNodo) {
            e.preventDefault();
            if (typeof Swal === 'undefined') {
                if (confirm('¿Eliminar este nodo registrado?')) form.submit();
                return false;
            }
            const esOscuro = document.documentElement.getAttribute('data-bs-theme') === 'dark';
            Swal.fire({
                icon: 'warning',
                title: '¿Eliminar Nodo MikroTik?',
                html: `<div class="small">Se quitará <strong>${nombreNodo}</strong> de la lista de nodos registrados.</div>`,
                background: esOscuro ? '#0f172a' : '#ffffff',
                color: esOscuro ? '#f8fafc' : '#0f172a',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#475569',
                confirmButtonText: '<i class="fas fa-trash-alt me-1"></i> Eliminar Nodo',
                cancelButtonText: 'Cancelar',
                reverseButtons: true
            }).then((result) => {
                if (result.isConfirmed) form.submit();
            });
            return false;
        }

        function mostrarCargandoConexion() {
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Conectando con MikroTik...',
                    text: 'Verificando enlace API RouterOS v7',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    didOpen: () => { Swal.showLoading(); }
                });
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            aplicarTemaGuardado();

            <?php if ($modalResultado): ?>
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: <?= json_encode($modalResultado['icono']) ?>,
                    title: <?= json_encode($modalResultado['titulo']) ?>,
                    html: <?= json_encode($modalResultado['html']) ?>,
                    confirmButtonColor: '#0284c7',
                    showCancelButton: <?= !empty($modalResultado['ir_fichas']) ? 'true' : 'false' ?>,
                    confirmButtonText: <?= !empty($modalResultado['ir_fichas']) ? "'Ir a Generar Fichas'" : "'Aceptar'" ?>,
                    cancelButtonText: 'Quedarme aquí'
                }).then((res) => {
                    if (res.isConfirmed && <?= !empty($modalResultado['ir_fichas']) ? 'true' : 'false' ?>) {
                        window.location.href = 'fichas.php';
                    }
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