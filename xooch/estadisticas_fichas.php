<?php
session_start();
error_reporting(0);
ini_set('display_errors', 0);

require_once 'conexion.php';
require 'seguridad.php';

$cfg = $pdo->query("SELECT simbolo FROM ajustes WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$simbolo = $cfg['simbolo'] ?? '$';

$mes_filtro = isset($_GET['mes_filtro']) ? $_GET['mes_filtro'] : '';
$mes_db = '';
$texto_mes = 'Histórico General (Últimos 12 meses)';

if ($mes_filtro != '') {
    $partes = explode('-', $mes_filtro);
    if (count($partes) == 2) {
        $mes_db = $partes[1] . '/' . $partes[0];
        $meses_espanol = ['01'=>'Enero','02'=>'Febrero','03'=>'Marzo','04'=>'Abril','05'=>'Mayo','06'=>'Junio','07'=>'Julio','08'=>'Agosto','09'=>'Septiembre','10'=>'Octubre','11'=>'Noviembre','12'=>'Diciembre'];
        $texto_mes = 'Corte Mensual: ' . ($meses_espanol[$partes[1]] ?? $partes[1]) . ' ' . $partes[0];
    }
}

$estados_usados_sql = "('vendida', 'vendido', 'usada', 'usado', 'utilizada', 'consumida', 'inactiva', 'archivada')";

if ($mes_db != '') {
    $stmt_ingreso_mes = $pdo->prepare("SELECT COALESCE(SUM(total_ingresos), 0) as total FROM historial_cajas WHERE strftime('%m/%Y', fecha_cierre) = :mes OR mes_anio = :mes");
    $stmt_ingreso_mes->execute([':mes' => $mes_db]);
    $ingreso_mes = $stmt_ingreso_mes->fetch(PDO::FETCH_ASSOC)['total'] ?? 0;

    $stmt_perfiles_mes = $pdo->prepare("
        SELECT perfil, COUNT(*) as cantidad
        FROM fichas_hotspot
        WHERE strftime('%m/%Y', COALESCE(fecha_activacion, fecha_creacion)) = :mes
          AND LOWER(estado) IN $estados_usados_sql
        GROUP BY perfil
    ");
    $stmt_perfiles_mes->execute([':mes' => $mes_db]);
    $data_perfiles_mes = $stmt_perfiles_mes->fetchAll(PDO::FETCH_ASSOC);

    $labels_circular = [];
    $valores_circular = [];
    foreach ($data_perfiles_mes as $pm) {
        $labels_circular[] = $pm['perfil'];
        $valores_circular[] = (int)$pm['cantidad'];
    }

    $stmt_detalles = $pdo->prepare("SELECT fecha_cierre AS fecha_corte, total_fichas AS fichas_vendidas, detalle_fichas, total_ingresos AS total_ingreso
                                    FROM historial_cajas
                                    WHERE strftime('%m/%Y', fecha_cierre) = :mes OR mes_anio = :mes
                                    ORDER BY fecha_cierre DESC");
    $stmt_detalles->execute([':mes' => $mes_db]);
    $detalles_mes = $stmt_detalles->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stmt_ingresos = $pdo->query("
        SELECT strftime('%m/%Y', fecha_cierre) as mes_anio, COALESCE(SUM(total_ingresos), 0) as total
        FROM historial_cajas
        GROUP BY mes_anio
        ORDER BY MAX(fecha_cierre) ASC
        LIMIT 12
    ");
    $data_ingresos = $stmt_ingresos ? $stmt_ingresos->fetchAll(PDO::FETCH_ASSOC) : [];

    $labels_ingresos = [];
    $valores_ingresos = [];
    foreach ($data_ingresos as $row) {
        $labels_ingresos[] = $row['mes_anio'];
        $valores_ingresos[] = (float)$row['total'];
    }

    $stmt_perfiles = $pdo->query("
        SELECT strftime('%m/%Y', COALESCE(fecha_activacion, fecha_creacion)) as mes, perfil, COUNT(*) as cantidad
        FROM fichas_hotspot
        WHERE LOWER(estado) IN $estados_usados_sql
        GROUP BY mes, perfil
        ORDER BY MAX(COALESCE(fecha_activacion, fecha_creacion)) ASC
    ");
    $data_perfiles = $stmt_perfiles ? $stmt_perfiles->fetchAll(PDO::FETCH_ASSOC) : [];

    $meses_perfiles = [];
    $perfiles_nombres = [];
    foreach ($data_perfiles as $row) {
        if (!in_array($row['mes'], $meses_perfiles)) $meses_perfiles[] = $row['mes'];
        if (!in_array($row['perfil'], $perfiles_nombres)) $perfiles_nombres[] = $row['perfil'];
    }

    $datasets_perfiles = [];
    $colores = ['#0284c7', '#10b981', '#f59e0b', '#ef4444', '#6366f1', '#14b8a6', '#f97316', '#8b5cf6'];
    $color_index = 0;

    foreach ($perfiles_nombres as $perfil) {
        $data_cantidades = [];
        foreach ($meses_perfiles as $mes) {
            $count = 0;
            foreach ($data_perfiles as $row) {
                if ($row['mes'] == $mes && $row['perfil'] == $perfil) {
                    $count = (int)$row['cantidad'];
                    break;
                }
            }
            $data_cantidades[] = $count;
        }
        $datasets_perfiles[] = [
            'label'           => $perfil,
            'data'            => $data_cantidades,
            'backgroundColor' => $colores[$color_index % count($colores)],
            'borderRadius'    => 3
        ];
        $color_index++;
    }
}
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH · Analítica y Reportes de Red</title>
    <link href="assets/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
    <script src="assets/chart.umd.min.js"></script>
    <style>
        :root {
            --noc-bg: #f1f5f9;
            --noc-grid: rgba(15, 23, 42, 0.06);
            --noc-card: #ffffff;
            --noc-border: #cbd5e1;
        }
        [data-bs-theme="dark"] {
            --noc-bg: #070b14;
            --noc-grid: rgba(56, 189, 248, 0.08);
            --noc-card: #0f172a;
            --noc-border: #1e293b;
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
            background-color: #0f172a;
            color: #f8fafc;
            border-bottom: 1px solid #1e293b;
            border-radius: 7px 7px 0 0;
        }
        .btn-tech { border-radius: 6px; font-weight: 600; }
        .chart-container { position: relative; height: 340px; width: 100%; }
        .noc-footer {
            margin-top: auto;
            border-top: 1px solid var(--noc-border);
            background-color: var(--noc-card);
        }
        @media print {
            .no-print, nav, form, .btn { display: none !important; }
            body { background: white !important; background-image: none !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .noc-card { border: 1px solid #cbd5e1 !important; box-shadow: none !important; break-inside: avoid; }
            .container-fluid { padding: 0 !important; }
            .impresion-titulo { display: block !important; text-align: center; margin-bottom: 20px; }
            .chart-container { height: 280px !important; }
        }
        .impresion-titulo { display: none; }
    </style>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
</head>
<body>

    <?php $extraNavbarControls = '<button type="button" class="btn btn-outline-secondary btn-sm btn-tech text-light" title="Cambiar tema" onclick="alternarTema()">
                    <i class="fas fa-moon" id="iconoTema"></i>
                </button>'; include 'sidebar_rama.php'; ?>

    <div class="container-fluid mb-4 px-4">
        <div class="impresion-titulo">
            <h2 class="fw-bold font-monospace">XOOCH — Administración de fichas para redes comunitarias</h2>
            <h4 class="text-muted"><?= htmlspecialchars($texto_mes) ?></h4>
            <small class="text-muted">Creado por el <strong>Colectivo Yum Kaax</strong> · Pensado para las redes comunitarias y la autonomía · <span class="text-info">Software Libre</span></small>
            <hr>
        </div>

        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 no-print noc-card p-3">
            <div>
                <h5 class="mb-0 fw-bold"><i class="fas fa-chart-area text-info me-2"></i><?= htmlspecialchars($texto_mes) ?></h5>
                <small class="text-body-secondary font-monospace">Telemetría financiera y demanda por perfil</small>
            </div>
            
            <div class="d-flex gap-2 flex-wrap">
                <form method="GET" class="d-flex gap-2 m-0 align-items-center">
                    <label class="fw-semibold small text-body-secondary mb-0">Periodo:</label>
                    <input type="month" name="mes_filtro" class="form-control form-control-sm font-monospace" style="border-radius:6px;" value="<?= htmlspecialchars($mes_filtro) ?>" required>
                    <button type="submit" class="btn btn-primary btn-sm btn-tech px-3" style="background:#0284c7; border-color:#0284c7;">
                        <i class="fas fa-filter me-1"></i> Consultar
                    </button>
                    <?php if ($mes_filtro != ''): ?>
                        <a href="estadisticas_fichas.php" class="btn btn-outline-secondary btn-sm btn-tech px-3">Limpiar</a>
                    <?php endif; ?>
                </form>
                
                <button onclick="window.print()" class="btn btn-dark btn-sm btn-tech px-3 border border-secondary">
                    <i class="fas fa-print text-info me-1"></i> Imprimir Reporte
                </button>
            </div>
        </div>

        <?php if ($mes_db != ''): ?>
            <div class="row g-4">
                <div class="col-lg-4">
                    <div class="noc-card h-100 border-success border-opacity-50">
                        <div class="card-body text-center d-flex flex-column justify-content-center p-5">
                            <span class="small text-uppercase text-success fw-bold mb-2" style="letter-spacing:1px;"><i class="fas fa-coins me-1"></i>Recaudación del Periodo</span>
                            <h1 class="display-4 fw-bold font-monospace text-success m-0"><?= htmlspecialchars($simbolo) ?><?= number_format((float)$ingreso_mes, 2) ?></h1>
                        </div>
                    </div>
                </div>

                <div class="col-lg-8">
                    <div class="noc-card h-100 overflow-hidden">
                        <div class="noc-card-header px-3 py-2">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-chart-pie text-info me-2"></i>Distribución por Perfil</span>
                        </div>
                        <div class="p-4 d-flex justify-content-center">
                            <?php if (empty($labels_circular)): ?>
                                <div class="text-center text-body-secondary font-monospace py-4">Sin consumo registrado en este periodo.</div>
                            <?php else: ?>
                                <div style="height: 290px; width: 100%;">
                                    <canvas id="chartMesCircular"></canvas>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <div class="noc-card overflow-hidden">
                        <div class="noc-card-header px-3 py-2">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-list text-info me-2"></i>Cortes de Caja (<?= htmlspecialchars($texto_mes) ?>)</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover m-0 align-middle small">
                                <thead class="bg-body-tertiary text-uppercase" style="font-size:0.75rem;">
                                    <tr>
                                        <th class="ps-3">Fecha Exacta</th>
                                        <th>Tokens</th>
                                        <th>Desglose</th>
                                        <th class="text-end pe-3">Monto</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($detalles_mes)): ?>
                                        <tr><td colspan="4" class="text-center text-body-secondary font-monospace py-4">Sin cortes registrados en este mes.</td></tr>
                                    <?php else: foreach ($detalles_mes as $det): ?>
                                        <tr>
                                            <td class="ps-3 font-monospace"><?= htmlspecialchars($det['fecha_corte']) ?></td>
                                            <td><span class="badge bg-secondary font-monospace"><?= (int)$det['fichas_vendidas'] ?></span></td>
                                            <td class="text-body-secondary"><?= htmlspecialchars($det['detalle_fichas']) ?></td>
                                            <td class="text-end pe-3 font-monospace fw-bold text-success"><?= htmlspecialchars($simbolo) ?><?= number_format((float)$det['total_ingreso'], 2) ?></td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            
            <script>
                const ctxPie = document.getElementById('chartMesCircular');
                if (ctxPie) {
                    new Chart(ctxPie, {
                        type: 'doughnut',
                        data: {
                            labels: <?= json_encode($labels_circular) ?>,
                            datasets: [{
                                data: <?= json_encode($valores_circular) ?>,
                                backgroundColor: ['#0284c7', '#10b981', '#f59e0b', '#ef4444', '#6366f1', '#14b8a6', '#f97316']
                            }]
                        },
                        options: { responsive: true, maintainAspectRatio: false }
                    });
                }
            </script>
        <?php else: ?>
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="noc-card h-100 overflow-hidden">
                        <div class="noc-card-header px-3 py-2">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-chart-line text-success me-2"></i>Curva de Ingresos Mensuales</span>
                        </div>
                        <div class="p-4">
                            <?php if (empty($labels_ingresos)): ?>
                                <div class="text-center text-body-secondary font-monospace py-5">Sin cortes de caja registrados aún.</div>
                            <?php else: ?>
                                <div class="chart-container"><canvas id="chartIngresos"></canvas></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="noc-card h-100 overflow-hidden">
                        <div class="noc-card-header px-3 py-2">
                            <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-chart-bar text-info me-2"></i>Demanda por Perfil Hotspot</span>
                        </div>
                        <div class="p-4">
                            <?php if (empty($meses_perfiles)): ?>
                                <div class="text-center text-body-secondary font-monospace py-5">Sin consumo de tokens registrado aún.</div>
                            <?php else: ?>
                                <div class="chart-container"><canvas id="chartPerfiles"></canvas></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <script>
                const ctxIngresos = document.getElementById('chartIngresos');
                if (ctxIngresos) {
                    new Chart(ctxIngresos, {
                        type: 'line',
                        data: {
                            labels: <?= json_encode($labels_ingresos) ?>,
                            datasets: [{
                                label: 'Ingreso Total (<?= htmlspecialchars($simbolo) ?>)',
                                data: <?= json_encode($valores_ingresos) ?>,
                                borderColor: '#10b981', backgroundColor: 'rgba(16, 185, 129, 0.16)', borderWidth: 2.5, tension: 0.25, fill: true, pointBackgroundColor: '#10b981', pointRadius: 4
                            }]
                        },
                        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
                    });
                }

                const ctxPerfiles = document.getElementById('chartPerfiles');
                if (ctxPerfiles) {
                    new Chart(ctxPerfiles, {
                        type: 'bar',
                        data: {
                            labels: <?= json_encode($meses_perfiles) ?>,
                            datasets: <?= json_encode($datasets_perfiles) ?>
                        },
                        options: { responsive: true, maintainAspectRatio: false, scales: { x: { stacked: false }, y: { beginAtZero: true, ticks: { stepSize: 1 } } } }
                    });
                }
            </script>
        <?php endif; ?>
    </div>

    <footer class="noc-footer py-3 px-4 no-print">
        <div class="container-fluid d-flex flex-wrap justify-content-between align-items-center gap-2 small text-body-secondary">
            <div>
                <strong class="font-monospace">XOOCH</strong> · Administración de fichas para redes comunitarias
            </div>
            <div>
                Creado por el <strong>Colectivo Yum Kaax</strong> · Pensado para las redes comunitarias y la autonomía · <span class="text-info">Software Libre</span>
            </div>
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
            const nuevo = (actual === 'dark') ? 'light' : 'dark';
            localStorage.setItem('rama_theme', nuevo);
            aplicarTemaGuardado();
        }
        document.addEventListener('DOMContentLoaded', aplicarTemaGuardado);
    </script>

        </div><!-- /.rama-content-body -->
    </div><!-- /.rama-main-area -->
</div><!-- /.rama-app-shell -->
</body>
</html>