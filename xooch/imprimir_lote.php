<?php
require_once __DIR__ . '/config/auth.php';
exigirLogin();

$loteId = (int)($_GET['lote_id'] ?? 0);
$stmtLote = $pdo->prepare("SELECT * FROM lotes WHERE id = :id");
$stmtLote->execute([':id' => $loteId]);
$lote = $stmtLote->fetch();

if (!$lote) {
    die('Lote no encontrado.');
}

$rid = (int)$lote['router_id'];

$stmtDiseno = $pdo->prepare("SELECT * FROM diseno_fichas WHERE router_id = :rid");
$stmtDiseno->execute([':rid' => $rid]);
$diseno = $stmtDiseno->fetch() ?: [
    'nombre_red'     => 'Sistema de administración XOOCH',
    'subtitulo'      => 'Ficha de Acceso Wi-Fi',
    'color_primario' => '#0f766e',
    'color_texto'    => '#1e293b',
    'logo_ruta'      => '',
    'pie_pagina'     => 'Ingresa tu código en el portal Wi-Fi.'
];

$stmtPerfil = $pdo->prepare("SELECT * FROM perfiles_precios WHERE router_id = :rid AND perfil_mikrotik = :pm");
$stmtPerfil->execute([':rid' => $rid, ':pm' => $lote['perfil']]);
$perfilInfo = $stmtPerfil->fetch();

$nombrePlan = $perfilInfo['nombre_mostrar'] ?? $lote['perfil'];
$validez = !empty($perfilInfo['tiempo_validez']) ? ' • ' . $perfilInfo['tiempo_validez'] : '';
$precioTxt = '$' . number_format((float)$lote['precio_unitario'], 2);

$stmtFichas = $pdo->prepare("SELECT * FROM fichas WHERE lote_id = :lid ORDER BY id ASC");
$stmtFichas->execute([':lid' => $loteId]);
$fichas = $stmtFichas->fetchAll();

$paginas = array_chunk($fichas, 28);
$tieneLogo = (!empty($diseno['logo_ruta']) && file_exists(__DIR__ . '/' . $diseno['logo_ruta']));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Imprimir Lote <?= htmlspecialchars($lote['codigo_lote']) ?> | XOOCH</title>
<style>
@page {
  size: letter portrait;
  margin: 6mm;
}
* { box-sizing: border-box; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body { margin: 0; background: #cbd5e1; }
.no-print {
  background: #115e59; color: #fff; padding: 10px 18px; display: flex; justify-content: space-between; align-items: center;
  position: sticky; top: 0; z-index: 10;
}
.no-print button { background: #fff; color: #115e59; border: none; padding: 8px 16px; border-radius: 6px; font-weight: 700; cursor: pointer; }
.sheet {
  width: 203.9mm;
  height: 267.4mm;
  margin: 12px auto;
  background: #fff;
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  grid-template-rows: repeat(7, 1fr);
  gap: 2.2mm;
  page-break-after: always;
}
.sheet:last-child { page-break-after: auto; }
.voucher {
  border: 1.2px solid <?= htmlspecialchars($diseno['color_primario']) ?>;
  border-radius: 4px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  overflow: hidden;
  break-inside: avoid;
}
.v-head {
  background: <?= htmlspecialchars($diseno['color_primario']) ?>;
  color: #fff;
  padding: 3px 5px;
  display: flex;
  align-items: center;
  gap: 4px;
}
.v-head img {
  width: 18px;
  height: 18px;
  object-fit: contain;
  background: #fff;
  border-radius: 3px;
  padding: 1px;
  flex-shrink: 0;
}
.v-title { font-size: 8.5px; font-weight: 700; line-height: 1.1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.v-sub { font-size: 6.8px; opacity: .92; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.v-body {
  padding: 3px 5px;
  text-align: center;
  color: <?= htmlspecialchars($diseno['color_texto']) ?>;
  flex: 1;
  display: flex;
  flex-direction: column;
  justify-content: center;
}
.v-plan { font-size: 7.5px; font-weight: 700; }
.v-code {
  margin: 2.5px 0;
  padding: 2px 3px;
  border: 1px dashed #64748b;
  border-radius: 3px;
  font-family: Consolas, monospace;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: .5px;
}
.v-code-dual { font-size: 8.5px; line-height: 1.2; }
.v-foot { font-size: 6.3px; opacity: .82; line-height: 1.1; }
@media print {
  body { background: #fff; }
  .no-print { display: none; }
  .sheet { margin: 0; width: 100%; height: 267mm; }
}
</style>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
</head>
<body>
<div class="no-print">
  <div>
    <strong>Lote <?= htmlspecialchars($lote['codigo_lote']) ?></strong> • <?= count($fichas) ?> fichas (<?= count($paginas) ?> hoja(s) Carta)
  </div>
  <button onclick="window.print()">Imprimir / Guardar PDF</button>
</div>

<?php foreach ($paginas as $grupo): ?>
<div class="sheet">
  <?php foreach ($grupo as $f): ?>
    <div class="voucher">
      <div class="v-head">
        <?php if ($tieneLogo): ?>
          <img src="<?= htmlspecialchars($diseno['logo_ruta']) ?>" alt="Logo">
        <?php endif; ?>
        <div style="min-width:0;">
          <div class="v-title"><?= htmlspecialchars($diseno['nombre_red']) ?></div>
          <div class="v-sub"><?= htmlspecialchars($diseno['subtitulo']) ?></div>
        </div>
      </div>
      <div class="v-body">
        <div class="v-plan"><?= htmlspecialchars($nombrePlan . $validez) ?> • <?= $precioTxt ?></div>
        <?php if ($f['usuario'] === rama_descifrar($f['password'])): ?>
          <div class="v-code"><?= htmlspecialchars($f['usuario']) ?></div>
        <?php else: ?>
          <div class="v-code v-code-dual">U: <?= htmlspecialchars($f['usuario']) ?><br>C: <?= htmlspecialchars(rama_descifrar($f['password'])) ?></div>
        <?php endif; ?>
        <div class="v-foot"><?= htmlspecialchars($diseno['pie_pagina']) ?></div>
      </div>
    </div>
  <?php endforeach; ?>
</div>
<?php endforeach; ?>

</body>
</html>