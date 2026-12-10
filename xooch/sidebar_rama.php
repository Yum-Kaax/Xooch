<!-- RAMA_SIDEBAR_LOCK_START -->
<style id="rama-sb-boot-style">
html.rama-sb-boot .sidebar,
html.rama-sb-boot #sidebar,
html.rama-sb-boot .sidebar *,
html.rama-sb-boot .main-content,
html.rama-sb-boot .content,
html.rama-sb-boot main {
    transition: none !important;
    animation: none !important;
}
</style>
<script>
(function () {
    document.documentElement.classList.add('rama-sb-boot');

    var COLLAPSED_CLS = 'collapsed';
    var EXPANDED_CLS  = 'expanded';
    var USA_COLLAPSED = false;
    var USA_EXPANDED  = false;

    function getSidebar() {
        return document.querySelector('.sidebar, #sidebar, aside[class*="sidebar"], nav[class*="sidebar"]');
    }

    function forzarContraida() {
        var sb = getSidebar();
        if (!sb) return;
        if (USA_COLLAPSED || !USA_EXPANDED) {
            sb.classList.add(COLLAPSED_CLS);
            document.body && document.body.classList.add('sidebar-' + COLLAPSED_CLS);
        }
        if (USA_EXPANDED) {
            sb.classList.remove(EXPANDED_CLS);
            document.body && document.body.classList.remove('sidebar-' + EXPANDED_CLS);
        }
    }

    function alternarBarra() {
        var sb = getSidebar();
        if (!sb) return;
        if (USA_COLLAPSED || !USA_EXPANDED) {
            sb.classList.toggle(COLLAPSED_CLS);
            document.body && document.body.classList.toggle('sidebar-' + COLLAPSED_CLS);
        }
        if (USA_EXPANDED) {
            sb.classList.toggle(EXPANDED_CLS);
            document.body && document.body.classList.toggle('sidebar-' + EXPANDED_CLS);
        }
    }

    function finalizarArranque() {
        forzarContraida();
        setTimeout(function () {
            forzarContraida();
            requestAnimationFrame(function () {
                document.documentElement.classList.remove('rama-sb-boot');
            });
        }, 90);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', finalizarArranque);
    } else {
        finalizarArranque();
    }

    window.addEventListener('pageshow', function () {
        document.documentElement.classList.add('rama-sb-boot');
        finalizarArranque();
    });

    document.addEventListener('click', function (ev) {
        var sb = getSidebar();
        if (!sb) return;
        var btn = ev.target.closest('.toggle-btn, .menu-toggle, .sidebar-toggle, #toggleSidebar, [onclick*="sidebar" i], [onclick*="menu" i], .sidebar button, .sidebar .fa-bars, .sidebar .bi-list');
        if (!btn) return;
        if (!sb.contains(btn) && !btn.matches('[onclick*="sidebar" i], #toggleSidebar, .sidebar-toggle')) return;

        document.documentElement.classList.remove('rama-sb-boot');
        var anchoAntes = sb.offsetWidth;
        setTimeout(function () {
            if (sb.offsetWidth === anchoAntes) {
                alternarBarra();
            }
        }, 60);
    }, true);
})();
</script>
<!-- RAMA_SIDEBAR_LOCK_END -->
<?php
$ramaCurrentPage = basename($_SERVER['SCRIPT_NAME'] ?? 'fichas.php');

$ramaTitles = [
    'fichas.php'              => 'Panel de Fichas',
    'residencial.php'         => 'Sistema de administración Residencial',
    'diseno_fichas.php'       => 'Plantilla y Tarifas',
    'logos.php'               => 'Logos e Identidad de Red',
    'estadisticas_fichas.php' => 'Analítica y Cortes de Caja',
    'routers.php'             => 'Nodos MikroTik',
    'telemetria.php'          => 'Telemetría RouterOS en Vivo',
    'exportar_migracion.php'  => 'Migrar y Respaldar Servidor'
,
    'seguridad_panel.php' => 'Seguridad y Control de Acceso'];
$ramaPageTitle = $ramaTitles[$ramaCurrentPage] ?? 'XOOCH · Sistema de administración';

$ramaComunidad = '';
$ramaLogoAppSidebar = 'img/logo_rama.png';

if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $tbls = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('config_local', $tbls, true)) {
            $stNom = $pdo->prepare("SELECT valor FROM config_local WHERE clave = 'nombre_red_personalizado' LIMIT 1");
            $stNom->execute();
            $nomCustom = trim((string)$stNom->fetchColumn());
            if ($nomCustom !== '') {
                $ramaComunidad = $nomCustom;
            }

            $stApp = $pdo->prepare("SELECT valor FROM config_local WHERE clave = 'logo_app_path' LIMIT 1");
            $stApp->execute();
            $appCustom = trim((string)$stApp->fetchColumn());
            if ($appCustom !== '' && file_exists(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $appCustom))) {
                $ramaLogoAppSidebar = $appCustom;
            }
        }
        if ($ramaComunidad === '' && in_array('ajustes', $tbls, true)) {
            $nomRed = $pdo->query("SELECT nombre_red FROM ajustes WHERE id = 1")->fetchColumn();
            if ($nomRed && trim((string)$nomRed) !== '') {
                $ramaComunidad = trim((string)$nomRed);
            }
        }
        if ($ramaComunidad === '' && in_array('nodos', $tbls, true)) {
            $colsN = $pdo->query("PRAGMA table_info(nodos)")->fetchAll(PDO::FETCH_COLUMN, 1);
            foreach (['nombre_nodo', 'nodo', 'nombre', 'alias', 'comunidad'] as $cn) {
                if (in_array($cn, $colsN, true)) {
                    $valN = trim((string)$pdo->query("SELECT {$cn} FROM nodos ORDER BY id ASC LIMIT 1")->fetchColumn());
                    if ($valN !== '') {
                        $ramaComunidad = $valN;
                        break;
                    }
                }
            }
        }
    } catch (Throwable $e) {
    }
}
if ($ramaComunidad === '') {
    $ramaComunidad = 'Sistema de administración';
}

$ramaMenu = [
    ['file' => 'fichas.php',              'icon' => 'fa-ticket-alt',     'label' => 'Panel de Fichas'],
    ['file' => 'residencial.php',         'icon' => 'fa-house-signal',   'label' => 'Residencial'],
    ['file' => 'diseno_fichas.php',       'icon' => 'fa-sliders-h',      'label' => 'Plantilla y Tarifas'],
    ['file' => 'logos.php',               'icon' => 'fa-images',         'label' => 'Logos'],
    ['file' => 'estadisticas_fichas.php', 'icon' => 'fa-chart-area',     'label' => 'Analítica'],
    ['file' => 'routers.php',             'icon' => 'fa-sitemap',        'label' => 'Nodos'],
    ['file' => 'telemetria.php',          'icon' => 'fa-satellite-dish', 'label' => 'Telemetría'],
    ['file' => 'exportar_migracion.php',  'icon' => 'fa-file-export',    'label' => 'Migrar a Servidor'],
    ['file' => 'seguridad_panel.php', 'icon' => 'fa-shield-alt', 'label' => 'Seguridad'],
];
?>
<style>
    .rama-app-shell {
        display: flex;
        min-height: 100vh;
        width: 100%;
    }
    .rama-sidebar {
        width: 256px;
        min-width: 256px;
        background: #182334;
        border-right: 1px solid #26354d;
        display: flex;
        flex-direction: column;
        transition: width 0.22s ease, min-width 0.22s ease, transform 0.22s ease;
        z-index: 1040;
        position: sticky;
        top: 0;
        height: 100vh;
        overflow-y: auto;
        overflow-x: hidden;
    }
    .rama-app-shell.sidebar-collapsed .rama-sidebar {
        width: 76px;
        min-width: 76px;
    }
    .rama-sidebar-top {
        display: flex;
        justify-content: flex-end;
        padding: 14px 16px 4px 16px;
    }
    .rama-app-shell.sidebar-collapsed .rama-sidebar-top {
        justify-content: center;
    }
    .rama-sidebar-toggle {
        background: transparent;
        border: 1px solid transparent;
        color: #cbd5e1;
        font-size: 1.15rem;
        padding: 4px 8px;
        border-radius: 6px;
        cursor: pointer;
    }
    .rama-sidebar-toggle:hover {
        background: rgba(255, 255, 255, 0.08);
        color: #ffffff;
    }
    .rama-sidebar-profile {
        text-align: center;
        padding: 6px 16px 20px 16px;
        border-bottom: 1px solid rgba(148, 163, 184, 0.12);
    }
    .rama-avatar-ring {
        width: 86px;
        height: 86px;
        margin: 0 auto 12px auto;
        border-radius: 50%;
        padding: 3px;
        background: linear-gradient(135deg, #2298e0, #10b981);
        box-shadow: 0 6px 18px rgba(0, 0, 0, 0.35);
        transition: width 0.22s ease, height 0.22s ease;
    }
    .rama-avatar-ring img {
        width: 100%;
        height: 100%;
        border-radius: 50%;
        object-fit: cover;
        background: #0b1324;
        display: block;
    }
    .rama-app-shell.sidebar-collapsed .rama-avatar-ring {
        width: 44px;
        height: 44px;
        margin-bottom: 0;
    }
    .rama-profile-name {
        font-weight: 700;
        font-size: 1.05rem;
        color: #f8fafc;
        letter-spacing: 0.4px;
    }
    .rama-profile-id {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 0.74rem;
        color: #94a3b8;
        margin-top: 2px;
    }
    .rama-app-shell.sidebar-collapsed .rama-profile-name,
    .rama-app-shell.sidebar-collapsed .rama-profile-id,
    .rama-app-shell.sidebar-collapsed .rama-nav-label {
        display: none;
    }
    .rama-sidebar-nav {
        display: flex;
        flex-direction: column;
        padding: 14px 0;
        gap: 3px;
        flex: 1;
    }
    .rama-nav-item {
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 11px 22px;
        color: #cbd5e1;
        text-decoration: none;
        font-size: 0.91rem;
        font-weight: 500;
        border-left: 3px solid transparent;
        transition: background 0.16s ease, color 0.16s ease;
        white-space: nowrap;
    }
    .rama-app-shell.sidebar-collapsed .rama-nav-item {
        justify-content: center;
        padding: 12px 0;
    }
    .rama-nav-item i {
        width: 20px;
        text-align: center;
        font-size: 1rem;
        color: #94a3b8;
        flex-shrink: 0;
    }
    .rama-nav-item:hover {
        background: rgba(255, 255, 255, 0.06);
        color: #ffffff;
    }
    .rama-nav-item:hover i {
        color: #38bdf8;
    }
    .rama-nav-item.active {
        background: linear-gradient(90deg, #2298e0 0%, #0ea5e9 100%);
        color: #ffffff;
        font-weight: 600;
        border-left-color: #bae6fd;
        box-shadow: 0 4px 12px rgba(14, 165, 233, 0.25);
    }
    .rama-nav-item.active i {
        color: #ffffff;
    }
    .rama-nav-divider {
        height: 1px;
        background: rgba(148, 163, 184, 0.12);
        margin: 8px 18px;
    }
    .rama-nav-logout:hover {
        background: rgba(239, 68, 68, 0.14);
        color: #fca5a5;
    }
    .rama-nav-logout:hover i {
        color: #f87171;
    }
    .rama-main-area {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        background: #070d19;
    }
    .rama-topbar-header {
        background: #0d1629;
        border-bottom: 1px solid #1e293b;
        padding: 12px 24px;
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        position: sticky;
        top: 0;
        z-index: 1020;
    }
    .rama-page-title {
        font-size: 1.12rem;
        font-weight: 700;
        color: #f8fafc;
    }
    .rama-community-pill {
        background: rgba(16, 185, 129, 0.1);
        border: 1px solid rgba(16, 185, 129, 0.3);
        color: #6ee7b7;
        padding: 4px 12px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        align-items: center;
    }
    .rama-content-body {
        padding-top: 20px;
        flex: 1;
    }
    .rama-sidebar-backdrop {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(2, 6, 23, 0.65);
        z-index: 1035;
    }
    @media (max-width: 991.98px) {
        .rama-sidebar {
            position: fixed;
            left: 0;
            top: 0;
            transform: translateX(-100%);
        }
        .rama-app-shell.mobile-open .rama-sidebar {
            transform: translateX(0);
        }
        .rama-app-shell.mobile-open .rama-sidebar-backdrop {
            display: block;
        }
    }
</style>

<div class="rama-app-shell" id="ramaAppShell">
    <div class="rama-sidebar-backdrop collapsed" id="ramaSidebarBackdrop"></div>

    <aside class="rama-sidebar collapsed" id="ramaSidebar">
        <div class="rama-sidebar-top collapsed">
            <button type="button" class="rama-sidebar-toggle" id="btnToggleSidebar" title="Contraer o expandir menú">
                <i class="fas fa-bars"></i>
            </button>
        </div>

        <div class="rama-sidebar-profile collapsed">
            <div class="rama-avatar-ring">
                <img src="<?= htmlspecialchars($ramaLogoAppSidebar) ?>" alt="XOOCH">
            </div>
            <div class="rama-profile-name">XOOCH</div>
            <div class="rama-profile-id">Sistema de administración</div>
        </div>

        <nav class="rama-sidebar-nav collapsed">
            <?php foreach ($ramaMenu as $item): ?>
                <?php $isActive = ($ramaCurrentPage === $item['file']); ?>
                <a href="<?= htmlspecialchars($item['file']) ?>" class="rama-nav-item <?= $isActive ? 'active' : '' ?>" title="<?= htmlspecialchars($item['label']) ?>">
                    <i class="fas <?= htmlspecialchars($item['icon']) ?>"></i>
                    <span class="rama-nav-label"><?= htmlspecialchars($item['label']) ?></span>
                </a>
            <?php endforeach; ?>

            <?php if (file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'logout.php')): ?>
                <div class="rama-nav-divider"></div>
                <a href="logout.php" class="rama-nav-item rama-nav-logout" title="Cerrar Sesión">
                    <i class="fas fa-power-off"></i>
                    <span class="rama-nav-label">Cerrar Sesión</span>
                </a>
        </nav>
    </aside>

    <div class="rama-main-area">
        <header class="rama-topbar-header">
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary d-lg-none" id="btnMobileSidebar" title="Abrir menú">
                    <i class="fas fa-bars"></i>
                </button>
                <h1 class="rama-page-title mb-0"><?= htmlspecialchars($ramaPageTitle) ?></h1>
            </div>

            <div class="d-flex align-items-center gap-2">
                <a href="logos.php" class="rama-community-pill d-none d-md-inline-flex text-decoration-none" title="Editar nombre y logos de la red">
                    <i class="fas fa-circle text-success me-2" style="font-size:0.52rem;"></i>
                    <?= htmlspecialchars($ramaComunidad) ?>
                </a>
                <?= $extraNavbarControls ?? '' ?>
                <?php if (file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'logout.php')): ?>
                    <a href="logout.php" class="btn btn-sm btn-outline-danger" title="Cerrar Sesión">
                        <i class="fas fa-power-off"></i>
                    </a>
            </div>
        </header>

        <div class="rama-content-body">

<script>
(function() {
    const shell    = document.getElementById('ramaAppShell');
    const btnDesk  = document.getElementById('btnToggleSidebar');
    const btnMob   = document.getElementById('btnMobileSidebar');
    const backdrop = document.getElementById('ramaSidebarBackdrop');

    if (localStorage.getItem('rama_sidebar_collapsed') === '1' && window.innerWidth >= 992) {
        shell.classList.add('sidebar-collapsed');
    }

    if (btnDesk) {
        btnDesk.addEventListener('click', function() {
            if (window.innerWidth < 992) {
                shell.classList.remove('mobile-open');
                return;
            }
            shell.classList.toggle('sidebar-collapsed');
            localStorage.setItem('rama_sidebar_collapsed', shell.classList.contains('sidebar-collapsed') ? '1' : '0');
        });
    }
    if (btnMob) {
        btnMob.addEventListener('click', function() {
            shell.classList.add('mobile-open');
        });
    }
    if (backdrop) {
        backdrop.addEventListener('click', function() {
            shell.classList.remove('mobile-open');
        });
    }
})();
</script>
<?php endif; ?>
<?php endif; ?>
