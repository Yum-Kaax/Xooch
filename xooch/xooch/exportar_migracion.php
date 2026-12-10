<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'conexion.php';

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
$tablasObjetivo = ['ajustes', 'nodos', 'routers', 'plantillas_fichas', 'fichas_hotspot', 'historial_cajas', 'config_local'];

// Recolectar datos actuales de SQLite
$snapshot = [
    'sistema'        => 'XOOCH Portable -> Server Migration Package',
    'version_schema' => '1.0',
    'exportado_en'   => date('Y-m-d H:i:s'),
    'tablas'         => []
];

$conteos = [];
foreach ($tablasObjetivo as $t) {
    if (in_array($t, $tables, true)) {
        $rows = $pdo->query("SELECT * FROM {$t}")->fetchAll(PDO::FETCH_ASSOC);
        $snapshot['tablas'][$t] = $rows;
        $conteos[$t] = count($rows);
    } else {
        $conteos[$t] = 0;
    }
}

// Incrustar logotipo físico en Base64 si está guardado como ruta local
if (!empty($snapshot['tablas']['plantillas_fichas'][0])) {
    $tpl = &$snapshot['tablas']['plantillas_fichas'][0];
    $rutaLogo = $tpl['logo_ruta'] ?? ($tpl['logo'] ?? '');
    if ($rutaLogo !== '' && strpos($rutaLogo, 'data:image') !== 0 && file_exists($rutaLogo)) {
        $mime = mime_content_type($rutaLogo) ?: 'image/png';
        $tpl['logo_base64_portatil'] = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($rutaLogo));
    }
    unset($tpl);
}

// Descarga en formato JSON estructurado (ideal para importador 1-clic en XOOCH Servidor)
if (isset($_GET['formato']) && $_GET['formato'] === 'json') {
    $nombreArchivo = 'migracion-rama-servidor-' . date('Ymd-His') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    echo json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Descarga en formato SQL compatible con MySQL / MariaDB
if (isset($_GET['formato']) && $_GET['formato'] === 'sql') {
    $nombreArchivo = 'migracion-rama-mysql-' . date('Ymd-His') . '.sql';
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');

    echo "-- ============================================================================\n";
    echo "-- Volcado de Migracion XOOCH Portatil -> XOOCH Servidor (MySQL/MariaDB)\n";
    echo "-- Generado: " . date('Y-m-d H:i:s') . "\n";
    echo "-- ============================================================================\n\n";
    echo "SET NAMES utf8mb4;\n";
    echo "SET FOREIGN_KEY_CHECKS = 0;\n\n";

    foreach ($snapshot['tablas'] as $tabla => $filas) {
        if (empty($filas)) continue;
        echo "-- Datos de tabla: {$tabla} (" . count($filas) . " registros)\n";
        foreach ($filas as $fila) {
            $cols = [];
            $vals = [];
            foreach ($fila as $col => $val) {
                $cols[] = "`" . str_replace("`", "``", $col) . "`";
                if ($val === null) {
                    $vals[] = "NULL";
                } elseif (is_int($val) || is_float($val)) {
                    $vals[] = (string)$val;
                } else {
                    $escaped = str_replace(
                        ["\\", "\0", "\n", "\r", "'", "\"", "\x1a"],
                        ["\\\\", "\\0", "\\n", "\\r", "\\'", "\\\"", "\\Z"],
                        (string)$val
                    );
                    $vals[] = "'" . $escaped . "'";
                }
            }
            echo "INSERT IGNORE INTO `{$tabla}` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n";
        }
        echo "\n";
    }

    echo "SET FOREIGN_KEY_CHECKS = 1;\n";
    exit;
}
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH | Migración a Versión Servidor</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <style>
        body { background-color: #070d19; color: #e2e8f0; font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar-noc { background: #0b1324; border-bottom: 1px solid #1e293b; }
        .noc-card { background: #0d1629; border: 1px solid #1e293b; border-radius: 10px; }
        .noc-card-header { background: rgba(15, 23, 42, 0.65); border-bottom: 1px solid #1e293b; }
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
<?php $extraNavbarControls = ''; include 'sidebar_rama.php'; ?>

<div class="container py-2" style="max-width: 920px;">
    <div class="mb-4">
        <h4 class="fw-bold mb-1"><i class="fas fa-server text-info me-2"></i>Empaquetar Datos para XOOCH Servidor</h4>
        <p class="text-secondary small mb-0">Genera una copia completa de este nodo portátil (routers, diseño de ficha, tarifas, stock de fichas sin vender y cortes de caja) para subirla cuando instales el servidor dedicado en la red.</p>
    </div>

    <div class="noc-card overflow-hidden mb-4">
        <div class="noc-card-header px-3 py-2">
            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;">
                <i class="fas fa-database text-info me-2"></i>Inventario Listo para Empaquetar
            </span>
        </div>
        <div class="p-3">
            <div class="row g-3 text-center font-monospace">
                <div class="col-6 col-md-3">
                    <div class="p-3 rounded border border-secondary border-opacity-25">
                        <div class="fs-4 fw-bold text-info"><?= (int)($conteos['nodos'] + $conteos['routers']) ?></div>
                        <div class="small text-secondary">Nodos MikroTik</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="p-3 rounded border border-secondary border-opacity-25">
                        <div class="fs-4 fw-bold text-success"><?= (int)$conteos['fichas_hotspot'] ?></div>
                        <div class="small text-secondary">Fichas (Stock/Hist.)</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="p-3 rounded border border-secondary border-opacity-25">
                        <div class="fs-4 fw-bold text-warning"><?= (int)$conteos['historial_cajas'] ?></div>
                        <div class="small text-secondary">Cortes de Caja</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="p-3 rounded border border-secondary border-opacity-25">
                        <div class="fs-4 fw-bold text-light"><?= (int)$conteos['plantillas_fichas'] ?></div>
                        <div class="small text-secondary">Plantilla y Tarifas</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-md-6">
            <div class="noc-card p-3 h-100 d-flex flex-column justify-content-between">
                <div>
                    <h6 class="fw-bold text-info"><i class="fas fa-file-code me-2"></i>1. Paquete JSON Unificado (Recomendado)</h6>
                    <p class="small text-secondary">Incluye todas las tablas y el logotipo incrustado en un solo archivo. Ideal para cargarlo desde el módulo de importación de <strong>XOOCH Servidor</strong>.</p>
                </div>
                <a href="exportar_migracion.php?formato=json" class="btn btn-info text-dark fw-bold w-100">
                    <i class="fas fa-download me-2"></i>Descargar Respaldo (.json)
                </a>
            </div>
        </div>
        <div class="col-md-6">
            <div class="noc-card p-3 h-100 d-flex flex-column justify-content-between">
                <div>
                    <h6 class="fw-bold text-success"><i class="fas fa-database me-2"></i>2. Volcado SQL para MySQL / MariaDB</h6>
                    <p class="small text-secondary">Genera sentencias <code>INSERT IGNORE</code> limpias adaptadas a MariaDB/MySQL por si deseas inyectar los datos directamente en la base del servidor.</p>
                </div>
                <a href="exportar_migracion.php?formato=sql" class="btn btn-outline-success fw-bold w-100">
                    <i class="fas fa-download me-2"></i>Descargar Volcado (.sql)
                </a>
            </div>
        </div>
    </div>
</div>
<footer class="text-center text-secondary small py-3 border-top border-secondary border-opacity-25 mt-4">Creado por el <strong>Colectivo Yum Kaax</strong> · Pensado para las redes comunitarias y la autonomía · <span class="text-info">Software Libre</span></footer>

        </div><!-- /.rama-content-body -->
    </div><!-- /.rama-main-area -->
</div><!-- /.rama-app-shell -->
</body>
</html>