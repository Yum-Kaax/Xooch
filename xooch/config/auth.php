<?php
// C:\XOOCH\xooch\config\auth.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';

function exigirLogin(): void
{
    if (empty($_SESSION['rama_portatil_auth'])) {
        header('Location: login.php');
        exit;
    }
}

function obtenerRouterActivo(PDO $pdo): ?array
{
    $stmt = $pdo->query("SELECT * FROM routers WHERE activo = 1 LIMIT 1");
    $router = $stmt->fetch();
    return $router ?: null;
}

function renderHeader(string $titulo, string $paginaActiva = '', ?array $routerActivo = null): void
{
    $actual = basename($_SERVER['PHP_SELF'] ?? '');
    $cFichas = ($actual === 'fichas.php') ? 'active' : '';
    $cDiseno = ($actual === 'diseno_fichas.php') ? 'active' : '';
    $cRouters = ($actual === 'routers.php') ? 'active' : '';

    $nombreRouter = $routerActivo ? htmlspecialchars($routerActivo['nombre'] . ' (' . $routerActivo['ip'] . ')') : 'Sin router activo';
    $badgeClass = $routerActivo ? 'badge-ok' : 'badge-warn';

    echo <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$titulo} | XOOCH Portátil</title>
<style>
:root { --primary:#0f766e; --primary-dark:#115e59; --bg:#f1f5f9; --card:#ffffff; --text:#1e293b; --muted:#64748b; --border:#cbd5e1; --danger:#dc2626; --ok:#16a34a; }
* { box-sizing:border-box; font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
body { margin:0; background:var(--bg); color:var(--text); }
.topbar { background:var(--primary-dark); color:#fff; padding:12px 20px; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; }
.brand { font-weight:700; font-size:1.1rem; letter-spacing:.3px; }
.nav { display:flex; flex-wrap:wrap; gap:6px; }
.nav a { color:#e2e8f0; text-decoration:none; padding:7px 12px; border-radius:6px; font-size:.9rem; font-weight:500; }
.nav a:hover, .nav a.active { background:rgba(255,255,255,.22); color:#fff; }
.badge-ok { background:#dcfce7; color:#166534; padding:4px 10px; border-radius:999px; font-size:.8rem; font-weight:600; }
.badge-warn { background:#fef3c7; color:#92400e; padding:4px 10px; border-radius:999px; font-size:.8rem; font-weight:600; }
.container { max-width:1120px; margin:20px auto; padding:0 16px; }
.card { background:var(--card); border:1px solid var(--border); border-radius:10px; padding:18px; margin-bottom:18px; box-shadow:0 1px 2px rgba(0,0,0,.04); }
.card h2, .card h3 { margin-top:0; color:var(--primary-dark); }
.grid-2 { display:grid; grid-template-columns:repeat(auto-fit, minmax(310px, 1fr)); gap:18px; }
.grid-3 { display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px; }
label { display:block; font-size:.85rem; font-weight:600; margin-bottom:4px; color:var(--text); }
input, select { width:100%; padding:8px 10px; border:1px solid var(--border); border-radius:6px; font-size:.92rem; margin-bottom:10px; }
input[type="color"] { padding:2px 4px; height:38px; cursor:pointer; }
input:focus, select:focus { outline:none; border-color:var(--primary); }
.btn { display:inline-block; padding:8px 14px; border:none; border-radius:6px; font-size:.88rem; font-weight:600; cursor:pointer; text-decoration:none; }
.btn-primary { background:var(--primary); color:#fff; }
.btn-primary:hover { background:var(--primary-dark); }
.btn-sec { background:#e2e8f0; color:var(--text); }
.btn-ok { background:var(--ok); color:#fff; }
.btn-danger { background:var(--danger); color:#fff; }
.btn-sm { padding:5px 10px; font-size:.8rem; }
table { width:100%; border-collapse:collapse; font-size:.9rem; }
th, td { text-align:left; padding:9px 10px; border-bottom:1px solid var(--border); }
th { background:#f8fafc; color:var(--muted); font-size:.8rem; text-transform:uppercase; }
.alert { padding:10px 14px; border-radius:6px; margin-bottom:14px; font-size:.9rem; }
.alert-ok { background:#dcfce7; color:#166534; border:1px solid #86efac; }
.alert-err { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
</style>
</head>
<body>
<div class="topbar">
  <div class="brand">XOOCH | Modo Fichas Portátil</div>
  <div class="nav">
    <a href="fichas.php" class="{$cFichas}">Generar / Lotes</a>
    <a href="diseno_fichas.php" class="{$cDiseno}">Diseño de Ficha</a>
    <a href="routers.php" class="{$cRouters}">Routers y Perfiles</a>
    <a href="logout.php">Salir</a>
  </div>
  <span class="{$badgeClass}">Router: {$nombreRouter}</span>
</div>
<div class="container">
HTML;
}

function renderFooter(): void
{
    echo "</div>
</body></html>";
}