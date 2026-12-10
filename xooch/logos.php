<?php
require_once 'conexion.php';

$pdo->exec("CREATE TABLE IF NOT EXISTS config_local (
    clave TEXT PRIMARY KEY,
    valor TEXT
)");

function rama_logos_cfg_get(PDO $pdo, string $clave, string $default = ''): string {
    $st = $pdo->prepare("SELECT valor FROM config_local WHERE clave = :c LIMIT 1");
    $st->execute([':c' => $clave]);
    $v = $st->fetchColumn();
    return ($v !== false && $v !== null) ? (string)$v : $default;
}

function rama_logos_cfg_set(PDO $pdo, string $clave, string $valor): void {
    $st = $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES (:c, :v)
                         ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor");
    $st->execute([':c' => $clave, ':v' => $valor]);
}

function rama_detectar_nombre_nodo_default(PDO $pdo): string {
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('nodos', $tables, true)) {
        $cols = $pdo->query("PRAGMA table_info(nodos)")->fetchAll(PDO::FETCH_COLUMN, 1);
        foreach (['nombre_nodo', 'nodo', 'nombre', 'alias', 'comunidad', 'descripcion'] as $cand) {
            if (in_array($cand, $cols, true)) {
                $val = trim((string)$pdo->query("SELECT {$cand} FROM nodos ORDER BY id ASC LIMIT 1")->fetchColumn());
                if ($val !== '') {
                    return $val;
                }
            }
        }
    }
    if (in_array('ajustes', $tables, true)) {
        $colsAj = $pdo->query("PRAGMA table_info(ajustes)")->fetchAll(PDO::FETCH_COLUMN, 1);
        foreach (['nombre_red', 'nombre_nodo', 'nombre', 'comunidad'] as $candAj) {
            if (in_array($candAj, $colsAj, true)) {
                $valAj = trim((string)$pdo->query("SELECT {$candAj} FROM ajustes WHERE id = 1")->fetchColumn());
                if ($valAj !== '') {
                    return $valAj;
                }
            }
        }
    }
    return 'Sistema de administración';
}

$alerta = null;

if (isset($_POST['guardar_identidad_red'])) {
    $nombreRed = trim((string)($_POST['nombre_red'] ?? ''));
    $tipoNota  = trim((string)($_POST['tipo_nota_correo'] ?? 'simple'));
    if (!in_array($tipoNota, ['simple', 'detallado'], true)) {
        $tipoNota = 'simple';
    }

    rama_logos_cfg_set($pdo, 'nombre_red_personalizado', $nombreRed);
    rama_logos_cfg_set($pdo, 'tipo_nota_correo', $tipoNota);

    try {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('ajustes', $tables, true) && $nombreRed !== '') {
            $colsAj = $pdo->query("PRAGMA table_info(ajustes)")->fetchAll(PDO::FETCH_COLUMN, 1);
            if (in_array('nombre_red', $colsAj, true)) {
                $stAj = $pdo->prepare("UPDATE ajustes SET nombre_red = :nom WHERE id = 1");
                $stAj->execute([':nom' => $nombreRed]);
            }
        }
    } catch (Throwable $e) {
    }

    $mensajeExtra = '';
    if (isset($_FILES['archivo_logo_red']) && $_FILES['archivo_logo_red']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['archivo_logo_red']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['archivo_logo_red']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
                $imgDir = __DIR__ . DIRECTORY_SEPARATOR . 'img';
                if (!is_dir($imgDir)) {
                    @mkdir($imgDir, 0755, true);
                }
                foreach (glob($imgDir . DIRECTORY_SEPARATOR . 'logo_red_comunitaria.*') ?: [] as $oldFile) {
                    @unlink($oldFile);
                }
                $destRel  = 'img/logo_red_comunitaria.' . $ext;
                $destFull = $imgDir . DIRECTORY_SEPARATOR . 'logo_red_comunitaria.' . $ext;
                if (@move_uploaded_file($_FILES['archivo_logo_red']['tmp_name'], $destFull)) {
                    rama_logos_cfg_set($pdo, 'logo_red_path', $destRel);
                    $mensajeExtra = ' y se actualizó el logotipo de la red.';
                } else {
                    $alerta = ['icono' => 'error', 'titulo' => 'Error al guardar imagen', 'texto' => 'No se pudo escribir el logotipo en la carpeta img/.'];
                }
            } else {
                $alerta = ['icono' => 'warning', 'titulo' => 'Formato no admitido', 'texto' => 'Usa una imagen en formato PNG, JPG o WEBP.'];
            }
        } else {
            $alerta = ['icono' => 'error', 'titulo' => 'Error al subir archivo', 'texto' => 'Código de subida: ' . (int)$_FILES['archivo_logo_red']['error']];
        }
    }

    if ($alerta === null) {
        rama_auditar($pdo, 'IDENTIDAD_RED', "Identidad/Nota actualizada: {$nombreRed} ({$tipoNota})");
        $alerta = [
            'icono'  => 'success',
            'titulo' => 'Configuración Guardada',
            'texto'  => 'Se guardó el nombre del nodo, la preferencia de nota (' . ($tipoNota === 'detallado' ? 'Detallada' : 'Simple') . ')' . ($mensajeExtra !== '' ? $mensajeExtra : '.')
        ];
    }
}

if (isset($_POST['quitar_logo_red'])) {
    $imgDir = __DIR__ . DIRECTORY_SEPARATOR . 'img';
    foreach (glob($imgDir . DIRECTORY_SEPARATOR . 'logo_red_comunitaria.*') ?: [] as $oldFile) {
        @unlink($oldFile);
    }
    rama_logos_cfg_set($pdo, 'logo_red_path', '');
    rama_auditar($pdo, 'IDENTIDAD_RED', 'Logo de Sistema de administración retirado');
    $alerta = ['icono' => 'info', 'titulo' => 'Logo Retirado', 'texto' => 'Los comprobantes ahora mostrarán únicamente el nombre del nodo y el logo oficial de XOOCH'];
}

$nombreGuardado   = rama_logos_cfg_get($pdo, 'nombre_red_personalizado', '');
$nombreEfectivo   = $nombreGuardado !== '' ? $nombreGuardado : rama_detectar_nombre_nodo_default($pdo);
$tipoNotaActual   = rama_logos_cfg_get($pdo, 'tipo_nota_correo', 'simple');
if (!in_array($tipoNotaActual, ['simple', 'detallado'], true)) {
    $tipoNotaActual = 'simple';
}

$logoRedRel     = rama_logos_cfg_get($pdo, 'logo_red_path', '');
$tieneLogoRed   = ($logoRedRel !== '' && file_exists(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $logoRedRel)));
$logoAppOficial = 'img/logo_rama.png';
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH | Logos e Identidad de Red</title>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body { background-color: #070d19; color: #e2e8f0; font-family: 'Segoe UI', system-ui, sans-serif; }
        .noc-card { background: #0d1629; border: 1px solid #1e293b; border-radius: 12px; }
        .noc-card-header { background: rgba(15, 23, 42, 0.75); border-bottom: 1px solid #1e293b; }
        .preview-paper {
            background: #ffffff;
            color: #0f172a;
            border-radius: 10px;
            padding: 20px 24px;
            border-top: 5px solid #0ea5e9;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.35);
        }
        .note-option-card {
            border: 1px solid #334155;
            border-radius: 10px;
            padding: 14px 16px;
            background: rgba(15, 23, 42, 0.6);
            cursor: pointer;
            transition: border-color 0.15s ease, background 0.15s ease;
        }
        .note-option-card:hover {
            border-color: #38bdf8;
        }
        .note-option-card.selected {
            border-color: #0ea5e9;
            background: rgba(14, 165, 233, 0.12);
        }
    </style>
</head>
<body>

<?php include 'sidebar_rama.php'; ?>

<div class="container-fluid px-4 pb-5">
    <div class="row g-4">

        <div class="col-12">
            <div class="noc-card overflow-hidden">
                <div class="noc-card-header p-3 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold text-info"><i class="fas fa-network-wired me-2"></i>Identidad y Logo de la Red o Nodo</h5>
                </div>
                <div class="p-4">
                    <form method="POST" enctype="multipart/form-data">
                        <div class="mb-4">
                            <label class="form-label fw-bold text-light">Nombre del Nodo o Sistema de administración</label>
                            <input type="text" name="nombre_red" class="form-control form-control-lg"
                                   value="<?= htmlspecialchars($nombreEfectivo) ?>"
                                   placeholder="Ej. CCA Mancolona / Sistema de administración Once de Mayo" required>
                            <div class="form-text text-secondary">
                                Este nombre aparecerá en la barra superior, en los recibos detallados, en los tickets térmicos y como remitente en los correos.
                            </div>
                        </div>

                        <!-- Selector de Tipo de Nota Predeterminada -->
                        <div class="mb-4">
                            <label class="form-label fw-bold text-light">Tipo de Nota Predeterminada para Envío por Correo</label>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="note-option-card d-block h-100 <?= $tipoNotaActual === 'simple' ? 'selected' : '' ?>" id="cardNotaSimple">
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="tipo_nota_correo" value="simple" <?= $tipoNotaActual === 'simple' ? 'checked' : '' ?> onchange="actualizarEstiloNota()">
                                            <span class="form-check-label fw-bold text-light">Nota Simple</span>
                                        </div>
                                        <div class="small text-secondary ps-4">
                                            Comprobante breve con nombre del nodo, folio, integrante, IP asignada, fecha de pago, monto total y próximo ciclo.
                                        </div>
                                    </label>
                                </div>
                                <div class="col-md-6">
                                    <label class="note-option-card d-block h-100 <?= $tipoNotaActual === 'detallado' ? 'selected' : '' ?>" id="cardNotaDetallada">
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="tipo_nota_correo" value="detallado" <?= $tipoNotaActual === 'detallado' ? 'checked' : '' ?> onchange="actualizarEstiloNota()">
                                            <span class="form-check-label fw-bold text-info">Nota Detallada</span>
                                        </div>
                                        <div class="small text-secondary ps-4">
                                            Incluye el logotipo del nodo, desglose de meses pagados, descuentos aplicados, aportaciones adicionales, notas, consumo en GB e historial acumulado.
                                        </div>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-bold text-light">Logo de la Red o Comunidad <span class="badge bg-secondary ms-1">Opcional</span></label>
                            <p class="small text-secondary mb-2">
                                Súbelo únicamente si tu red o comunidad cuenta con logotipo propio. Si no tienes uno, puedes dejarlo sin imagen.
                            </p>

                            <div class="d-flex flex-wrap align-items-center gap-3 p-3 rounded border border-secondary border-opacity-50 bg-black bg-opacity-25 mb-3">
                                <?php if ($tieneLogoRed): ?>
                                    <div class="bg-white rounded p-2 d-flex align-items-center justify-content-center" style="width:84px; height:84px;">
                                        <img src="<?= htmlspecialchars($logoRedRel) ?>?v=<?= time() ?>" alt="Logo Red" style="max-width:100%; max-height:100%; object-fit:contain;">
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="fw-bold text-success small"><i class="fas fa-check-circle me-1"></i>Logotipo de red cargado</div>
                                        <div class="text-secondary small">Se mostrará junto al nombre del nodo en los comprobantes detallados.</div>
                                    </div>
                                    <button type="submit" name="quitar_logo_red" value="1" formnovalidate class="btn btn-outline-danger btn-sm">
                                        <i class="fas fa-trash-alt me-1"></i>Quitar Logo
                                    </button>
                                <?php else: ?>
                                    <div class="rounded border border-secondary border-dashed d-flex align-items-center justify-content-center text-secondary" style="width:84px; height:84px;">
                                        <i class="fas fa-image fs-3"></i>
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="fw-bold text-light small">Sin logotipo propio configurado</div>
                                        <div class="text-secondary small">Actualmente se muestra solo el nombre del nodo y el logotipo oficial de la aplicación.</div>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <input type="file" name="archivo_logo_red" class="form-control" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp">
                        </div>

                        <button type="submit" name="guardar_identidad_red" value="1" class="btn btn-info text-dark fw-bold px-4 py-2">
                            <i class="fas fa-save me-2"></i>Guardar Configuración
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Vista Previa en Vivo -->
        <div class="col-12">
            <div class="noc-card overflow-hidden">
                <div class="noc-card-header p-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-secondary text-uppercase"><i class="fas fa-eye text-info me-2"></i>Vista Previa en Comprobante Detallado</h6>
                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25">
                        Correo por defecto: <?= $tipoNotaActual === 'detallado' ? 'Nota Detallada' : 'Nota Simple' ?>
                    </span>
                </div>
                <div class="p-4">
                    <div class="preview-paper">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                            <div class="d-flex align-items-center gap-3">
                                <?php if ($tieneLogoRed): ?>
                                    <div style="width:62px; height:62px; border:1px solid #cbd5e1; border-radius:10px; padding:4px; display:flex; align-items:center; justify-content:center; background:#f8fafc;">
                                        <img src="<?= htmlspecialchars($logoRedRel) ?>?v=<?= time() ?>" alt="Logo Red" style="max-width:100%; max-height:100%; object-fit:contain;">
                                    </div>
                                <?php endif; ?>
                                <div>
                                    <h4 class="mb-0 fw-bold" style="color:#0f172a;"><?= htmlspecialchars($nombreEfectivo) ?></h4>
                                    <div class="small" style="color:#475569;">Servicio Comunitario de Internet Residencial</div>
                                </div>
                            </div>

                            <div class="text-end">
                                <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill" style="background:#f1f5f9; border:1px solid #cbd5e1;">
                                    <img src="<?= htmlspecialchars($logoAppOficial) ?>" alt="XOOCH" style="width:24px; height:24px; border-radius:50%; object-fit:cover;">
                                    <span class="small fw-bold" style="color:#0f172a;">Sistema XOOCH</span>
                                </div>
                                <div class="mt-1 fw-bold font-monospace" style="color:#0284c7; font-size:0.9rem;">FOLIO: #COMP-0001</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

        </div><!-- /.rama-content-body -->
    </div><!-- /.rama-main-area -->
</div><!-- /.rama-app-shell -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function actualizarEstiloNota() {
    const val = document.querySelector('input[name="tipo_nota_correo"]:checked')?.value || 'simple';
    document.getElementById('cardNotaSimple').classList.toggle('selected', val === 'simple');
    document.getElementById('cardNotaDetallada').classList.toggle('selected', val === 'detallado');
}
</script>
<?php if ($alerta !== null): ?>
<script>
Swal.fire({
    icon: '<?= $alerta["icono"] ?>',
    title: '<?= $alerta["titulo"] ?>',
    html: '<?= $alerta["texto"] ?>',
    confirmButtonColor: '#0ea5e9'
});
</script>
<?php endif; ?>
</body>
</html>