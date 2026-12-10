<?php
require_once 'conexion.php';

if (!isset($_GET['id_pago'])) {
    die("ID de pago no especificado.");
}

// Asegurar columnas extendidas en historial_pagos
$colsHp = $pdo->query("PRAGMA table_info(historial_pagos)")->fetchAll(PDO::FETCH_COLUMN, 1);
$nuevasColsHp = [
    'tarifa_base'      => 'REAL NOT NULL DEFAULT 0',
    'meses_pagados'    => 'INTEGER NOT NULL DEFAULT 1',
    'descuento'        => 'REAL NOT NULL DEFAULT 0',
    'motivo_descuento' => "TEXT DEFAULT ''",
    'aportacion_extra' => 'REAL NOT NULL DEFAULT 0',
    'notas'            => "TEXT DEFAULT ''"
];
foreach ($nuevasColsHp as $colName => $colDef) {
    if (!in_array($colName, $colsHp, true)) {
        $pdo->exec("ALTER TABLE historial_pagos ADD COLUMN {$colName} {$colDef}");
    }
}

$id_pago = (int)$_GET['id_pago'];

$stmt = $pdo->prepare("
    SELECT hp.*, c.id AS cid, c.nombre, c.ip_asignada, c.email, c.nodo_id, c.creado_en
    FROM historial_pagos hp
    JOIN clientes c ON hp.cliente_id = c.id
    WHERE hp.id = :id
");
$stmt->execute([':id' => $id_pago]);
$pago = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$pago) {
    die("No se encontró el comprobante en la base de datos.");
}

// Priorizar el nombre configurado en el apartado Logos
$nombreNodo = '';
try {
    $stNom = $pdo->prepare("SELECT valor FROM config_local WHERE clave = 'nombre_red_personalizado' LIMIT 1");
    $stNom->execute();
    $nombreNodo = trim((string)$stNom->fetchColumn());
} catch (Throwable $e) {
}
try {
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('nodos', $tables, true)) {
        $cols = $pdo->query("PRAGMA table_info(nodos)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $colNombre = null;
        foreach (['nombre_nodo', 'nodo', 'nombre', 'alias', 'comunidad', 'descripcion', 'ip', 'host'] as $cand) {
            if (in_array($cand, $cols, true)) {
                $colNombre = $cand;
                break;
            }
        }
        if ($colNombre !== null) {
            if (!empty($pago['nodo_id'])) {
                $stN = $pdo->prepare("SELECT {$colNombre} FROM nodos WHERE id = :nid LIMIT 1");
                $stN->execute([':nid' => (int)$pago['nodo_id']]);
                $nombreNodo = trim((string)$stN->fetchColumn());
            }
            if ($nombreNodo === '') {
                $nombreNodo = trim((string)$pdo->query("SELECT {$colNombre} FROM nodos ORDER BY id ASC LIMIT 1")->fetchColumn());
            }
        }
    }
    if ($nombreNodo === '' && in_array('ajustes', $tables, true)) {
        $colsAj = $pdo->query("PRAGMA table_info(ajustes)")->fetchAll(PDO::FETCH_COLUMN, 1);
        foreach (['nombre_red', 'nombre_nodo', 'nombre', 'comunidad'] as $candAj) {
            if (in_array($candAj, $colsAj, true)) {
                $valAj = trim((string)$pdo->query("SELECT {$candAj} FROM ajustes WHERE id = 1")->fetchColumn());
                if ($valAj !== '') {
                    $nombreNodo = $valAj;
                    break;
                }
            }
        }
    }
} catch (Throwable $e) {
}
if ($nombreNodo === '') {
    $nombreNodo = 'Red Comunitaria Autónoma';
}

// Cargar logo de la red comunitaria y logo de la aplicación
$logoRed = '';
try {
    $stCfg = $pdo->prepare("SELECT valor FROM config_local WHERE clave = 'logo_red_path' LIMIT 1");
    $stCfg->execute();
    $candLogo = trim((string)$stCfg->fetchColumn());
    if ($candLogo !== '' && file_exists(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $candLogo))) {
        $logoRed = $candLogo;
    }
} catch (Throwable $e) {
}
$logoApp = file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'logo_rama.png') ? 'img/logo_rama.png' : '';
try {
    $stAppL = $pdo->prepare("SELECT valor FROM config_local WHERE clave = 'logo_app_path' LIMIT 1");
    $stAppL->execute();
    $candApp = trim((string)$stAppL->fetchColumn());
    if ($candApp !== '' && file_exists(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $candApp))) {
        $logoApp = $candApp;
    }
} catch (Throwable $e) {
}

// Cálculos del desglose financiero
$montoPagado    = (float)$pago['monto_pagado'];
$mesesPagados   = max(1, (int)($pago['meses_pagados'] ?? 1));
$descuento      = (float)($pago['descuento'] ?? 0);
$motivoDesc     = trim((string)($pago['motivo_descuento'] ?? ''));
$aportacionExtra= (float)($pago['aportacion_extra'] ?? 0);
$notas          = trim((string)($pago['notas'] ?? ''));
$tarifaBase     = (float)($pago['tarifa_base'] ?? 0);

if ($tarifaBase <= 0) {
    $tarifaBase = round(($montoPagado + $descuento - $aportacionExtra) / $mesesPagados, 2);
    if ($tarifaBase < 0) {
        $tarifaBase = $montoPagado;
    }
}
$subtotalBase = round($tarifaBase * $mesesPagados, 2);
$subidaGb     = (float)($pago['consumo_subida_gb'] ?? 0);
$bajadaGb     = (float)($pago['consumo_bajada_gb'] ?? 0);
$totalGb      = round($subidaGb + $bajadaGb, 3);

// Historial acumulado del usuario
$stSum = $pdo->prepare("
    SELECT COUNT(*) AS total_aportes,
           COALESCE(SUM(monto_pagado), 0) AS suma_pagada,
           COALESCE(SUM(descuento), 0) AS suma_descuentos,
           COALESCE(SUM(aportacion_extra), 0) AS suma_extras
    FROM historial_pagos
    WHERE cliente_id = :cid
");
$stSum->execute([':cid' => (int)$pago['cid']]);
$resumenHist = $stSum->fetch(PDO::FETCH_ASSOC);

$stUlt = $pdo->prepare("
    SELECT id, fecha_pago, proximo_cobro, monto_pagado, meses_pagados, descuento, aportacion_extra
    FROM historial_pagos
    WHERE cliente_id = :cid
    ORDER BY fecha_pago DESC, id DESC
    LIMIT 6
");
$stUlt->execute([':cid' => (int)$pago['cid']]);
$ultimosPagos = $stUlt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante Detallado #COMP-<?= str_pad((string)$pago['id'], 4, '0', STR_PAD_LEFT) ?> - <?= htmlspecialchars($pago['nombre']) ?></title>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 24px 16px 48px 16px;
            background: #0f172a;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            color: #1e293b;
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .toolbar-top {
            width: 100%;
            max-width: 820px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            gap: 10px;
        }
        .btn-action {
            border: none;
            border-radius: 8px;
            padding: 10px 18px;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-print { background: #0ea5e9; color: #ffffff; }
        .btn-print:hover { background: #0284c7; }
        .btn-close { background: #334155; color: #f8fafc; }
        .btn-close:hover { background: #475569; }

        .sheet {
            width: 100%;
            max-width: 820px;
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 18px 45px rgba(0, 0, 0, 0.45);
            padding: 36px 42px;
            border-top: 6px solid #0ea5e9;
        }
        .header-grid {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            padding-bottom: 20px;
            border-bottom: 2px solid #e2e8f0;
        }
        .brand-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .logo-red-box {
            width: 68px;
            height: 68px;
            border-radius: 12px;
            border: 1px solid #cbd5e1;
            padding: 4px;
            background: #f8fafc;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
        }
        .logo-red-box img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }
        .node-title {
            margin: 0;
            font-size: 20px;
            font-weight: 800;
            color: #0f172a;
        }
        .node-subtitle {
            margin: 3px 0 0 0;
            font-size: 13px;
            color: #475569;
        }
        .brand-right {
            text-align: right;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
        }
        .app-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 999px;
            padding: 4px 12px 4px 6px;
            margin-bottom: 8px;
        }
        .app-badge img {
            width: 26px;
            height: 26px;
            border-radius: 50%;
            object-fit: cover;
        }
        .app-badge span {
            font-size: 12px;
            font-weight: 700;
            color: #0f172a;
        }
        .folio-tag {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 15px;
            font-weight: 800;
            color: #0284c7;
        }
        .fecha-tag {
            font-size: 12px;
            color: #64748b;
            margin-top: 2px;
        }

        .doc-banner {
            margin: 18px 0;
            background: #f0f9ff;
            border: 1px solid #bae6fd;
            border-radius: 8px;
            padding: 10px 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .doc-banner strong {
            color: #0369a1;
            font-size: 14px;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .status-pill {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #86efac;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }

        .info-cards {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            margin-bottom: 22px;
        }
        .info-box {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 14px 16px;
            background: #f8fafc;
        }
        .info-box h4 {
            margin: 0 0 10px 0;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #0284c7;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 6px;
        }
        .kv-row {
            display: flex;
            justify-content: space-between;
            font-size: 13px;
            margin-bottom: 6px;
            gap: 10px;
        }
        .kv-row span:first-child { color: #64748b; }
        .kv-row span:last-child { font-weight: 600; color: #0f172a; text-align: right; }

        table.desglose {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
            font-size: 13.5px;
        }
        table.desglose th {
            background: #0f172a;
            color: #ffffff;
            text-align: left;
            padding: 10px 12px;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        table.desglose td {
            padding: 10px 12px;
            border-bottom: 1px solid #e2e8f0;
        }
        .text-right { text-align: right; }
        .text-discount { color: #b91c1c; font-weight: 600; }
        .text-extra { color: #047857; font-weight: 600; }
        .total-row td {
            background: #f0f9ff;
            font-size: 16px;
            font-weight: 800;
            color: #0f172a;
            border-top: 2px solid #0ea5e9;
            border-bottom: 2px solid #0ea5e9;
        }

        .notes-box {
            background: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 8px;
            padding: 10px 14px;
            font-size: 13px;
            color: #92400e;
            margin-bottom: 20px;
        }

        .hist-section h4 {
            margin: 0 0 8px 0;
            font-size: 12.5px;
            text-transform: uppercase;
            color: #334155;
            letter-spacing: 0.4px;
        }
        .hist-kpis {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 10px;
            font-size: 12.5px;
        }
        .hist-kpi {
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 6px 12px;
        }
        table.mini-hist {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
            margin-bottom: 26px;
        }
        table.mini-hist th {
            background: #e2e8f0;
            color: #334155;
            padding: 6px 10px;
            text-align: left;
        }
        table.mini-hist td {
            padding: 6px 10px;
            border-bottom: 1px solid #e2e8f0;
        }
        tr.current-highlight {
            background: #f0f9ff;
            font-weight: 700;
        }

        .signatures {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 40px;
            margin-top: 34px;
            padding-top: 10px;
        }
        .sig-line {
            border-top: 1px solid #64748b;
            text-align: center;
            padding-top: 6px;
            font-size: 12px;
            color: #475569;
        }
        .doc-footer {
            margin-top: 22px;
            padding-top: 12px;
            border-top: 1px dashed #cbd5e1;
            text-align: center;
            font-size: 11.5px;
            color: #64748b;
        }

        @media print {
            body { background: #ffffff; padding: 0; }
            .no-print { display: none !important; }
            .sheet {
                box-shadow: none;
                border-radius: 0;
                max-width: 100%;
                padding: 16px 20px;
            }
        }
    </style>
</head>
<body>

<div class="toolbar-top no-print">
    <button type="button" class="btn-action btn-close" onclick="window.close()">Cerrar Ventana</button>
    <button type="button" class="btn-action btn-print" onclick="window.print()">Imprimir / Guardar en PDF</button>
</div>

<div class="sheet">
    <div class="header-grid">
        <div class="brand-left">
            <?php if ($logoRed !== ''): ?>
                <div class="logo-red-box">
                    <img src="<?= htmlspecialchars($logoRed) ?>" alt="Logo Red Comunitaria">
                </div>
            <?php endif; ?>
            <div>
                <h1 class="node-title"><?= htmlspecialchars($nombreNodo) ?></h1>
                <p class="node-subtitle">Servicio Comunitario de Internet Residencial</p>
            </div>
        </div>

        <div class="brand-right">
            <?php if ($logoApp !== ''): ?>
                <div class="app-badge">
                    <img src="<?= htmlspecialchars($logoApp) ?>" alt="XOOCH">
                    <span>Sistema XOOCH</span>
                </div>
            <?php endif; ?>
            <div class="folio-tag">FOLIO: #COMP-<?= str_pad((string)$pago['id'], 4, '0', STR_PAD_LEFT) ?></div>
            <div class="fecha-tag">Fecha de aportación: <strong><?= htmlspecialchars($pago['fecha_pago']) ?></strong></div>
        </div>
    </div>

    <div class="doc-banner">
        <strong>Comprobante Detallado de Aportación Solidaria</strong>
        <span class="status-pill">APORTACIÓN ACREDITADA · VIGENTE HASTA <?= htmlspecialchars($pago['proximo_cobro']) ?></span>
    </div>

    <div class="info-cards">
        <div class="info-box">
            <h4>Datos del Integrante / Usuario</h4>
            <div class="kv-row"><span>Nombre:</span><span><?= htmlspecialchars($pago['nombre']) ?></span></div>
            <div class="kv-row"><span>Antena / IP Asignada:</span><span style="font-family:monospace;"><?= htmlspecialchars($pago['ip_asignada']) ?></span></div>
            <div class="kv-row"><span>Nodo Comunitario:</span><span><?= htmlspecialchars($nombreNodo) ?></span></div>
            <div class="kv-row"><span>Correo registrado:</span><span><?= !empty($pago['email']) ? htmlspecialchars($pago['email']) : 'No registrado' ?></span></div>
            <div class="kv-row"><span>Integrante desde:</span><span><?= !empty($pago['creado_en']) ? htmlspecialchars(substr((string)$pago['creado_en'], 0, 10)) : htmlspecialchars($pago['fecha_pago']) ?></span></div>
        </div>

        <div class="info-box">
            <h4>Detalle del Ciclo y Tráfico</h4>
            <div class="kv-row"><span>Fecha de registro:</span><span><?= htmlspecialchars($pago['fecha_pago']) ?></span></div>
            <div class="kv-row"><span>Próximo vencimiento:</span><span style="color:#0369a1;"><?= htmlspecialchars($pago['proximo_cobro']) ?></span></div>
            <div class="kv-row"><span>Periodo cubierto:</span><span><?= $mesesPagados ?> <?= $mesesPagados === 1 ? 'mes (30 días)' : 'meses (' . ($mesesPagados * 30) . ' días)' ?></span></div>
            <div class="kv-row"><span>Consumo Subida / Bajada:</span><span><?= number_format($subidaGb, 3) ?> GB / <?= number_format($bajadaGb, 3) ?> GB</span></div>
            <div class="kv-row"><span>Tráfico total del ciclo:</span><span><?= number_format($totalGb, 3) ?> GB</span></div>
        </div>
    </div>

    <table class="desglose">
        <thead>
            <tr>
                <th>Concepto de Aportación</th>
                <th>Detalle</th>
                <th class="text-right">Importe</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>Aportación mensual de red residencial</strong></td>
                <td>Tarifa base $<?= number_format($tarifaBase, 2) ?> × <?= $mesesPagados ?> <?= $mesesPagados === 1 ? 'mes' : 'meses' ?></td>
                <td class="text-right">$<?= number_format($subtotalBase, 2) ?></td>
            </tr>
            <?php if ($descuento > 0): ?>
            <tr>
                <td class="text-discount">Descuento aplicado</td>
                <td><?= $motivoDesc !== '' ? htmlspecialchars($motivoDesc) : 'Descuento comunitario autorizado' ?></td>
                <td class="text-right text-discount">- $<?= number_format($descuento, 2) ?></td>
            </tr>
            <?php else: ?>
            <tr>
                <td>Descuento aplicado</td>
                <td style="color:#64748b;">Sin descuento en este periodo</td>
                <td class="text-right">$0.00</td>
            </tr>
            <?php endif; ?>

            <?php if ($aportacionExtra > 0): ?>
            <tr>
                <td class="text-extra">Aportación solidaria adicional / extra</td>
                <td><?= $notas !== '' ? htmlspecialchars($notas) : 'Cooperación extra para sostenibilidad de la red' ?></td>
                <td class="text-right text-extra">+ $<?= number_format($aportacionExtra, 2) ?></td>
            </tr>
            <?php endif; ?>

            <tr class="total-row">
                <td colspan="2">TOTAL APORTADO EN ESTE COMPROBANTE</td>
                <td class="text-right">$<?= number_format($montoPagado, 2) ?> MXN</td>
            </tr>
        </tbody>
    </table>

    <?php if ($notas !== '' && $aportacionExtra <= 0): ?>
    <div class="notes-box">
        <strong>Observaciones / Notas:</strong> <?= htmlspecialchars($notas) ?>
    </div>
    <?php endif; ?>

    <div class="hist-section">
        <h4>Resumen de Aportaciones del Integrante en el Nodo</h4>
        <div class="hist-kpis">
            <div class="hist-kpi">Aportaciones registradas: <strong><?= (int)($resumenHist['total_aportes'] ?? 1) ?></strong></div>
            <div class="hist-kpi">Acumulado histórico aportado: <strong>$<?= number_format((float)($resumenHist['suma_pagada'] ?? $montoPagado), 2) ?></strong></div>
            <?php if ((float)($resumenHist['suma_descuentos'] ?? 0) > 0): ?>
                <div class="hist-kpi">Descuentos acumulados: <strong>$<?= number_format((float)$resumenHist['suma_descuentos'], 2) ?></strong></div>
            <?php endif; ?>
            <?php if ((float)($resumenHist['suma_extras'] ?? 0) > 0): ?>
                <div class="hist-kpi">Aportaciones extra acumuladas: <strong>$<?= number_format((float)$resumenHist['suma_extras'], 2) ?></strong></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="signatures">
        <div class="sig-line">
            Administración / Comité del Nodo<br>
            <strong><?= htmlspecialchars($nombreNodo) ?></strong>
        </div>
        <div class="sig-line">
            Integrante de la Red Comunitaria<br>
            <strong><?= htmlspecialchars($pago['nombre']) ?></strong>
        </div>
    </div>

    <div class="doc-footer">
        Este comprobante respalda la aportación solidaria para el mantenimiento, energía y conectividad de la red comunitaria.<br>
        Generado localmente mediante <strong>XOOCH</strong>
    </div>
</div>

</body>
</html>