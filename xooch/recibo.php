<?php
require_once 'conexion.php';

if (!isset($_GET['id_pago'])) {
    die("ID de pago no especificado.");
}

$id_pago = (int)$_GET['id_pago'];

$stmt = $pdo->prepare("
    SELECT hp.id, hp.fecha_pago, hp.proximo_cobro, hp.monto_pagado,
           c.nombre, c.ip_asignada
    FROM historial_pagos hp
    JOIN clientes c ON hp.cliente_id = c.id
    WHERE hp.id = :id
");
$stmt->execute([':id' => $id_pago]);
$pago = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$pago) {
    die("No se encontró el recibo en la base de datos.");
}

$nombreComunidad = 'Centro Comunitario La Mancolona';
try {
    $tbls = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('ajustes', $tbls, true)) {
        $nom = $pdo->query("SELECT nombre_red FROM ajustes WHERE id = 1")->fetchColumn();
        if ($nom && trim((string)$nom) !== '') {
            $nombreComunidad = trim((string)$nom);
        }
    }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Ticket de Pago - <?= htmlspecialchars($pago['nombre']) ?></title>
    <style>
        body { font-family: monospace; background: #1e293b; display: flex; flex-direction: column; align-items: center; padding-top: 20px; }
        .ticket { background: #fff; width: 300px; padding: 20px; box-shadow: 0 4px 14px rgba(0,0,0,0.35); color: #000; }
        .center { text-align: center; }
        .row { display: flex; justify-content: space-between; margin-bottom: 5px; font-size: 14px; }
        .bold { font-weight: bold; }
        .divider { border-top: 1px dashed #333; margin: 15px 0; }
        .footer { text-align: center; font-size: 12px; margin-top: 20px; color: #333; }
        .btn-print { padding: 10px 18px; font-size: 15px; cursor: pointer; background: #0ea5e9; color: white; border: none; border-radius: 6px; font-weight: bold; }
        .btn-close { padding: 10px 18px; font-size: 15px; cursor: pointer; margin-left: 8px; background: #64748b; color: white; border: none; border-radius: 6px; }
        @media print {
            body { background: #fff; margin: 0; padding: 0; align-items: flex-start; }
            .ticket { width: 100%; max-width: 300px; box-shadow: none; margin: 0; padding: 0; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
    <div class="ticket">
        <div class="center">
            <h3><?= htmlspecialchars($nombreComunidad) ?></h3>
            <p>Internet Residencial Comunitario</p>
        </div>

        <div class="divider"></div>

        <div class="row">
            <span>Ticket #:</span>
            <span class="bold">000<?= (int)$pago['id'] ?></span>
        </div>
        <div class="row">
            <span>Fecha:</span>
            <span><?= htmlspecialchars($pago['fecha_pago']) ?></span>
        </div>

        <div class="divider"></div>

        <div class="row">
            <span>Cliente:</span>
            <span class="bold"><?= htmlspecialchars($pago['nombre']) ?></span>
        </div>
        <div class="row">
            <span>Antena IP:</span>
            <span><?= htmlspecialchars($pago['ip_asignada']) ?></span>
        </div>

        <div class="divider"></div>

        <div class="row bold">
            <span>MONTO PAGADO:</span>
            <span>$<?= number_format((float)$pago['monto_pagado'], 2) ?></span>
        </div>
        <div class="row">
            <span>Válido hasta:</span>
            <span><?= htmlspecialchars($pago['proximo_cobro']) ?></span>
        </div>

        <div class="divider"></div>

        <div class="footer">
            ¡Gracias por su aportación!<br>
            Conserve este ticket para cualquier aclaración.
        </div>
    </div>

    <div class="no-print" style="margin-top: 20px;">
        <button class="btn-print" onclick="window.print()">Imprimir / Guardar PDF</button>
        <button class="btn-close" onclick="window.close()">Cerrar</button>
    </div>

    <script>
        window.onload = function() {
            setTimeout(function() { window.print(); }, 500);
        };
    </script>
</body>
</html>