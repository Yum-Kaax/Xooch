<?php
if (!defined('XOOCH_ROOT')) { define('XOOCH_ROOT', str_replace('\\\\', '/', dirname(__DIR__))); }

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/seguridad.php';

$dataDir   = XOOCH_ROOT . '/data';
$backupDir = XOOCH_ROOT . '/respaldos';
if (!is_dir($dataDir)) { @mkdir($dataDir, 0700, true); }
if (!is_dir($backupDir)) { @mkdir($backupDir, 0700, true); }
$authFile = $dataDir . '/auth_xooch.json';

function xooch_buscar_sqlite(string $baseDir): array {
    $found = [];
    if (!is_dir($baseDir)) return $found;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && preg_match('/\.(db|sqlite|sqlite3)$/i', $file->getFilename())) {
            $found[] = $file->getPathname();
        }
    }
    return $found;
}

function xooch_respaldos_oculto(): bool {
    if (PHP_OS_FAMILY !== 'Windows' || !is_dir(XOOCH_ROOT . '/respaldos')) return false;
    $out = (string)@shell_exec('attrib escapeshellarg(str_replace("/", "\\\\", XOOCH_ROOT . "/respaldos")) 2>NUL');
    return preg_match('/\bH\b/', $out) === 1;
}

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string)($_POST['accion'] ?? 'credenciales');

    if ($accion === 'toggle_ocultar_respaldos') {
        if (PHP_OS_FAMILY === 'Windows') {
            if (xooch_respaldos_oculto()) {
                @shell_exec('attrib -h escapeshellarg(str_replace("/", "\\\\", XOOCH_ROOT . "/respaldos"))');
                $msg = 'La carpeta de respaldos ahora es visible en C:\XOOCH.';
            } else {
                @shell_exec('attrib +h escapeshellarg(str_replace("/", "\\\\", XOOCH_ROOT . "/respaldos"))');
                $msg = 'La carpeta de respaldos quedó oculta en el Explorador de Windows.';
            }
        }
    } elseif ($accion === 'blindar_datos') {
        $nodosEnc  = xooch_proteger_mikrotik_db($pdo ?? null);
        $borrados  = function_exists('xooch_limpiar_respaldos_antiguos') ? xooch_limpiar_respaldos_antiguos(15, 10) : 0;
        foreach (xooch_buscar_sqlite(XOOCH_ROOT . '/data') as $dbFile) {
            try {
                $db = new PDO('sqlite:' . $dbFile);
                $db->exec("PRAGMA secure_delete = ON; VACUUM;");
            } catch (Throwable $e) {}
        }
        $msg = "Auditoría completada: $nodosEnc credencial(es) MikroTik cifrada(s), $borrados respaldo(s) excedente(s) (>10 copias y >15 días) eliminado(s) y BD compactada.";
    } else {
        $op = trim((string)($_POST['operador'] ?? 'admin'));
        if ($op === '') $op = 'admin';
        $cl = (string)($_POST['clave'] ?? '');

        $prev = is_file($authFile) ? (json_decode((string)file_get_contents($authFile), true) ?: []) : [];
        $hash = ($cl !== '') ? password_hash($cl, PASSWORD_DEFAULT) : ($prev['hash'] ?? password_hash('rama1234', PASSWORD_DEFAULT));

        file_put_contents($authFile, json_encode([
            'usuario' => $op,
            'hash'    => $hash,
            'updated' => date('c')
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);

        foreach (xooch_buscar_sqlite(XOOCH_ROOT) as $dbPath) {
            try {
                $db = new PDO('sqlite:' . $dbPath);
                $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $db->exec("PRAGMA secure_delete = ON;");
                $db->exec("CREATE TABLE IF NOT EXISTS config_local (clave TEXT PRIMARY KEY, valor TEXT)");
                $db->prepare("INSERT OR REPLACE INTO config_local (clave, valor) VALUES ('operador', ?)")->execute([$op]);
                if ($cl !== '') {
                    $db->prepare("INSERT OR REPLACE INTO config_local (clave, valor) VALUES ('clave', ?)")->execute([$cl]);
                    $db->prepare("INSERT OR REPLACE INTO config_local (clave, valor) VALUES ('clave_hash', ?)")->execute([$hash]);
                }
            } catch (Throwable $e) {}
        }
        xooch_proteger_mikrotik_db($pdo ?? null);
        $msg = 'Credenciales de acceso actualizadas y datos protegidos correctamente.';
    }
}

$nodosProtegidos = xooch_proteger_mikrotik_db($pdo ?? null);
$llaveActiva     = is_file(XOOCH_ROOT . '/data/.xooch_master.key');
$carpetaOculta   = xooch_respaldos_oculto();
$curOp = 'admin';
if (is_file($authFile)) {
    $d = json_decode((string)file_get_contents($authFile), true);
    if (!empty($d['usuario'])) $curOp = (string)$d['usuario'];
}
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>XOOCH · Seguridad y Control de Acceso</title>
  <link href="assets/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
  <script src="assets/bootstrap.bundle.min.js" defer></script>
  <link rel="icon" type="image/png" href="icono_xooch.png">
  <style>
    body {
      background-color: #070b14;
      background-image: radial-gradient(rgba(56, 189, 248, 0.08) 1px, transparent 1px);
      background-size: 20px 20px;
      color: #f8fafc;
      min-height: 100vh;
    }
    .sec-card {
      background: #0f172a;
      border: 1px solid #1e293b;
      border-radius: 12px;
      padding: 24px;
      box-shadow: 0 4px 20px rgba(2, 6, 23, 0.35);
      height: 100%;
    }
    .sec-input {
      width: 100%;
      padding: 10px 12px;
      border-radius: 8px;
      border: 1px solid #334155;
      background: #0b1120;
      color: #f8fafc;
      outline: none;
    }
    .sec-input:focus {
      border-color: #0ea5e9;
      box-shadow: 0 0 0 3px rgba(14, 165, 233, 0.15);
    }
    input::-ms-reveal,
    input::-ms-clear {
      display: none !important;
    }
    input:-webkit-autofill,
    input:-webkit-autofill:hover,
    input:-webkit-autofill:focus {
      -webkit-text-fill-color: #ffffff;
      -webkit-box-shadow: 0 0 0px 1000px #0b1120 inset;
      transition: background-color 5000s ease-in-out 0s;
    }
    .pw-box { position: relative; }
    .pw-toggle {
      position: absolute;
      right: 12px;
      top: 50%;
      transform: translateY(-50%);
      background: transparent;
      border: none;
      color: #94a3b8;
      cursor: pointer;
      padding: 4px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }
    .pw-toggle:hover { color: #38bdf8; }
    .shield-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 9px 0;
      border-bottom: 1px solid #1e293b;
      font-size: 13px;
    }
    .shield-row:last-of-type { border-bottom: none; }
  </style>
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
  <?php include __DIR__ . '/sidebar_rama.php'; ?>

  <div class="container-fluid px-4 py-4">
    <div class="mb-3">
      <small class="text-secondary font-monospace">Protección de credenciales del operador, acceso RouterOS y retención de respaldos</small>
    </div>

    <?php if ($msg): ?>
      <div class="alert alert-success py-2 px-3 mb-4" style="max-width:980px; background:rgba(16,185,129,0.15); border-color:#10b981; color:#6ee7b7;">
        <i class="fas fa-check-circle me-1"></i> <?= htmlspecialchars($msg) ?>
      </div>
    <?php endif; ?>

    <div class="row g-4" style="max-width:980px;">
      <div class="col-md-6">
        <form method="POST" autocomplete="off" class="sec-card">
          <input type="hidden" name="accion" value="credenciales">
          <h6 class="text-info fw-bold mb-3"><i class="fas fa-user-lock me-2"></i>Acceso al Panel XOOCH</h6>

          <div class="mb-3">
            <label class="form-label small text-secondary fw-semibold text-uppercase">Usuario Operador</label>
            <input type="text" name="operador" class="sec-input" value="<?= htmlspecialchars($curOp) ?>" autocomplete="off" required>
          </div>

          <div class="mb-4">
            <label class="form-label small text-secondary fw-semibold text-uppercase">Nueva Clave de Acceso (dejar vacío para conservar)</label>
            <div class="pw-box">
              <input type="password" id="nuevaClaveInput" name="clave" class="sec-input" style="padding-right:42px;" autocomplete="new-password" placeholder="Escribe la nueva contraseña">
              <button type="button" class="pw-toggle" id="btnToggleSeg" title="Mostrar u ocultar contraseña" aria-label="Mostrar u ocultar contraseña">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>
                </svg>
              </button>
            </div>
          </div>

          <button type="submit" class="btn btn-info text-white fw-bold px-4 py-2" style="background:#0ea5e9; border-color:#0ea5e9;">
            <i class="fas fa-save me-1"></i> Guardar credenciales
          </button>
        </form>
      </div>

      <div class="col-md-6">
        <div class="sec-card d-flex flex-column justify-content-between">
          <div>
            <h6 class="text-info fw-bold mb-3"><i class="fas fa-shield-alt me-2"></i>Blindaje de Datos y Respaldos</h6>

            <div class="shield-row">
              <span class="text-secondary">Credenciales MikroTik (AES-256)</span>
              <span class="badge bg-success-subtle text-success border border-success-subtle"><?= $nodosProtegidos ?> nodo(s) cifrado(s)</span>
            </div>
            <div class="shield-row">
              <span class="text-secondary">Llave maestra (.xooch_master.key)</span>
              <span class="badge <?= $llaveActiva ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-warning-subtle text-warning' ?>">
                <?= $llaveActiva ? 'Oculta y activa' : 'Pendiente' ?>
              </span>
            </div>
            <div class="shield-row">
              <span class="text-secondary">Carpeta C:\XOOCH\respaldos</span>
              <span class="badge <?= $carpetaOculta ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-light' ?>">
                <?= $carpetaOculta ? 'Oculta (+H)' : 'Visible' ?>
              </span>
            </div>
            <div class="shield-row">
              <span class="text-secondary">Auto-eliminación de respaldos</span>
              <span class="badge bg-info-subtle text-info border border-info-subtle">Mín. 10 copias · >15 días</span>
            </div>
          </div>

          <div class="d-flex flex-column gap-2 mt-4">
            <form method="POST">
              <input type="hidden" name="accion" value="toggle_ocultar_respaldos">
              <button type="submit" class="btn btn-outline-secondary w-100 fw-semibold">
                <i class="fas <?= $carpetaOculta ? 'fa-eye' : 'fa-eye-slash' ?> me-1"></i>
                <?= $carpetaOculta ? 'Mostrar carpeta respaldos' : 'Ocultar carpeta respaldos' ?>
              </button>
            </form>

            <form method="POST">
              <input type="hidden" name="accion" value="blindar_datos">
              <button type="submit" class="btn btn-outline-info w-100 fw-semibold">
                <i class="fas fa-lock me-1"></i> Depurar excedentes (>10 copias / >15 días) y compactar BD
              </button>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>

  <script>
    (function () {
      var inp = document.getElementById('nuevaClaveInput');
      var btn = document.getElementById('btnToggleSeg');
      var eyeOpen = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
      var eyeOff  = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';
      btn.addEventListener('click', function () {
        var isPwd = inp.type === 'password';
        inp.type = isPwd ? 'text' : 'password';
        btn.innerHTML = isPwd ? eyeOff : eyeOpen;
      });
    })();
  </script>
</body>
</html>