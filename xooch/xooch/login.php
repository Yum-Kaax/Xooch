<?php
if (!function_exists('xooch_leer_config_local')) {
    function xooch_leer_config_local($pdo, string $sql, array $params = []) {
        if (!($pdo instanceof PDO)) {
            return null;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS config_local (clave TEXT PRIMARY KEY, valor TEXT)");
        } catch (Throwable $e) {}
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }
}

if (!defined('XOOCH_ROOT')) { define('XOOCH_ROOT', str_replace('\\\\', '/', dirname(__DIR__))); }

// XOOCH_AUTH_JSON_VERIFIER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_file((str_replace('\\\\', '/', dirname(__DIR__)) . '/data/auth_xooch.json'))) {
    $xAuth = json_decode((string)file_get_contents((str_replace('\\\\', '/', dirname(__DIR__)) . '/data/auth_xooch.json')), true);
    if (is_array($xAuth) && !empty($xAuth['hash'])) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $inUser = trim((string)($_POST['usuario'] ?? ($_POST['user'] ?? ($_POST['username'] ?? ($_POST['operador'] ?? '')))));
        $inPass = (string)($_POST['clave'] ?? ($_POST['password'] ?? ($_POST['pass'] ?? ($_POST['contrasena'] ?? ''))));
        $okUser = (string)($xAuth['usuario'] ?? 'admin');

        if ($inUser === $okUser && password_verify($inPass, (string)$xAuth['hash'])) {
            session_regenerate_id(true);
            $_SESSION['rama_user'] = $inUser;
            $_SESSION['usuario'] = $inUser;
            $_SESSION['user'] = $inUser;
            $_SESSION['operador'] = $inUser;
            $_SESSION['autenticado'] = $inUser;
            $_SESSION['logueado'] = $inUser;
            $_SESSION['autenticado'] = true;
            $_SESSION['logueado']    = true;
            $_SESSION['rol']         = 'admin';
            header('Location: fichas.php');
            exit;
        } else {
            foreach (['clave', 'password', 'pass', 'contrasena'] as $k) {
                if (isset($_POST[$k])) $_POST[$k] = '__XOOCH_INVALID__';
            }
        }
    }
}

if (!function_exists('xooch_clave_actual')) {
    function xooch_clave_actual(): string {
        $dbs = array_merge(
            glob(XOOCH_ROOT . '/data/*.{db,sqlite,sqlite3}', GLOB_BRACE) ?: [],
            glob(__DIR__ . '/../data/*.{db,sqlite,sqlite3}', GLOB_BRACE) ?: []
        );
        foreach ($dbs as $f) {
            try {
                $p = new PDO('sqlite:' . $f);
                $v = $p->query("SELECT valor FROM config_local WHERE clave='clave' LIMIT 1")->fetchColumn();
                if ($v !== false && $v !== '') {
                    return (string)$v;
                }
            } catch (Throwable $e) {}
        }
        return 'rama1234';
    }
}
if (!function_exists('xooch_operador_actual')) {
    function xooch_operador_actual($pdo = null) {
        try {
            if (!$pdo) {
                $dbs = glob(XOOCH_ROOT . '/data/*.{db,sqlite,sqlite3}', GLOB_BRACE);
                if (!$dbs) { $dbs = glob(__DIR__ . '/../data/*.{db,sqlite,sqlite3}', GLOB_BRACE); }
                if ($dbs) { $pdo = new PDO('sqlite:' . $dbs[0]); }
            }
            if ($pdo) {
                $stmt = $pdo->prepare("SELECT valor FROM config_local WHERE clave IN ('operador','usuario','admin_user') AND valor != '' LIMIT 1");
                if ($stmt && $stmt->execute()) {
                    $v = $stmt->fetchColumn();
                    if ($v !== false && trim((string)$v) !== '') return trim((string)$v);
                }
            }
        } catch (Throwable $e) {}
        return 'admin';
    }
}
require_once 'conexion.php';

function rama_guardia_login(PDO $pdo): void {
    $ip    = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $usr   = trim((string)($_POST['usuario'] ?? ($_POST['user'] ?? ($_POST['username'] ?? 'admin'))));
    $ahora = time();

    $st = $pdo->prepare("SELECT id, intentos, bloqueado_hasta FROM intentos_login WHERE ip_origen = :ip AND usuario = :u LIMIT 1");
    $st->execute([':ip' => $ip, ':u' => $usr]);
    $row = $st->fetch();

    if ($row && (int)$row['bloqueado_hasta'] > $ahora) {
        $restante = ceil(((int)$row['bloqueado_hasta'] - $ahora) / 60);
        http_response_code(429);
        die("<!DOCTYPE html><html lang='es'><body style='background:#070d19;color:#fca5a5;font-family:sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;text-align:center;'><div><h2>Acceso bloqueado temporalmente</h2><p>Demasiados intentos fallidos. Espera <strong>{$restante} minuto(s)</strong> antes de volver a intentar.</p></div></body></html>");
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        register_shutdown_function(function () use ($pdo, $ip, $usr, $row, $ahora) {
            $autenticado = false;
            if (!empty($_SESSION)) {
                foreach ($_SESSION as $sk => $sv) {
                    if ($sk !== 'csrf_token' && strpos((string)$sk, 'cert_emitido') !== 0 && !empty($sv)) {
                        $autenticado = true;
                        break;
                    }
                }
            }
            if (!$autenticado) {
                foreach (headers_list() as $h) {
                    if (stripos($h, 'Location:') === 0) {
                        $autenticado = true;
                        break;
                    }
                }
            }

            if ($autenticado) {
                if ($row) {
                    $pdo->prepare("DELETE FROM intentos_login WHERE id = :id")->execute([':id' => $row['id']]);
                }
                rama_auditar($pdo, 'LOGIN_OK', "Acceso concedido al usuario '{$usr}'");
            } else {
                $intentos = $row ? ((int)$row['intentos'] + 1) : 1;
                $bloqueo  = ($intentos >= 5) ? ($ahora + 600) : 0;
                if ($row) {
                    $pdo->prepare("UPDATE intentos_login SET intentos = :i, bloqueado_hasta = :b WHERE id = :id")
                        ->execute([':i' => $intentos, ':b' => $bloqueo, ':id' => $row['id']]);
                } else {
                    $pdo->prepare("INSERT INTO intentos_login (ip_origen, usuario, intentos, bloqueado_hasta) VALUES (:ip, :u, :i, :b)")
                        ->execute([':ip' => $ip, ':u' => $usr, ':i' => $intentos, ':b' => $bloqueo]);
                }
                rama_auditar($pdo, 'LOGIN_FALLIDO', "Intento fallido ({$intentos}/5) para '{$usr}'");
            }
        });
    }
}
rama_guardia_login($pdo);
?>
<?php
session_start();
require_once 'conexion.php';

if (!empty($_SESSION['rama_portatil_auth'])) {
    header('Location: fichas.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim($_POST['usuario'] ?? '');
    $pass = $_POST['password'] ?? '';

    $stmt = $pdo->prepare("SELECT valor FROM config_local WHERE clave = :k");
    $stmt->execute([':k' => 'admin_user']);
    $dbUser = $stmt->fetchColumn();

    $stmt->execute([':k' => 'admin_pass']);
    $dbHash = $stmt->fetchColumn();

    if ($user === $dbUser && $dbHash && password_verify($pass, $dbHash)) {
        $_SESSION['rama_portatil_auth'] = true;
        $_SESSION['rama_user'] = $dbUser;
        header('Location: fichas.php');
        exit;
    } else {
        $error = 'Credenciales inválidas. Verifica usuario y contraseña.';
    }
}
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH · Acceso al Sistema</title>
    <link href="assets/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
    <style>
        body {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background-color: #070b14;
            background-image:
                radial-gradient(rgba(56, 189, 248, 0.14) 1px, transparent 1px),
                radial-gradient(circle at 50% 0%, rgba(14, 165, 233, 0.16), transparent 60%);
            background-size: 24px 24px, 100% 100%;
            color: #e2e8f0;
            padding: 16px;
        }
        .noc-card {
            width: 100%;
            max-width: 410px;
            background: rgba(15, 23, 42, 0.92);
            border: 1px solid #1e293b;
            border-top: 3px solid #0ea5e9;
            border-radius: 10px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.65);
            backdrop-filter: blur(8px);
        }
        .form-control {
            background-color: #0b1120;
            border-color: #334155;
            color: #f8fafc;
            border-radius: 6px;
        }
        .form-control:focus {
            background-color: #0b1120;
            border-color: #38bdf8;
            box-shadow: 0 0 0 0.2rem rgba(56, 189, 248, 0.18);
            color: #fff;
        }
        .btn-noc {
            background: #0284c7;
            border: 1px solid #0ea5e9;
            color: #fff;
            border-radius: 6px;
            letter-spacing: 0.4px;
            transition: all 0.15s ease;
        }
        .btn-noc:hover {
            background: #0369a1;
            border-color: #38bdf8;
            color: #fff;
        }
        .tech-tag {
            font-family: Consolas, monospace;
            font-size: 0.72rem;
            letter-spacing: 1px;
            color: #38bdf8;
            background: rgba(14, 165, 233, 0.1);
            border: 1px solid rgba(56, 189, 248, 0.25);
            padding: 2px 8px;
            border-radius: 4px;
        }
    </style>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
<style id="xooch-hide-native-reveal">
input::-ms-reveal,
input::-ms-clear {
  display: none !important;
}
</style>
<style id="xooch-brand-fit-css">
.xooch-login-brand,
div:has(> .xooch-login-brand),
div:has(> img[src*="logo_lanzador"]) {
  width: 100% !important;
  max-width: 330px !important;
  height: auto !important;
  min-height: 0 !important;
  max-height: none !important;
  border: none !important;
  border-radius: 0 !important;
  background: transparent !important;
  box-shadow: none !important;
  padding: 0 !important;
  margin: 0 auto 14px auto !important;
  overflow: visible !important;
  display: block !important;
}
.xooch-login-brand img,
.xooch-login-brand svg,
img[src*="logo_lanzador"] {
  width: 100% !important;
  max-width: 330px !important;
  height: auto !important;
  max-height: none !important;
  object-fit: contain !important;
  display: block !important;
  margin: 0 auto !important;
}
</style>
</head>
<body>
    <div class="noc-card p-4 p-md-5">
        <div class="text-center mb-4">
            <div class="xooch-login-brand" style="text-align:center; margin:0 auto 18px auto; padding:4px 0;">
  <img src="logo_lanzador_fit.png" alt="XOOCH" style="max-width:290px; width:100%; height:auto; display:block; margin:0 auto;">
</div>
            <div class="mb-1"><span class="tech-tag">ROUTEROS API · SQLITE LOCAL</span></div>
            </div>

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 px-3 small border-danger bg-danger bg-opacity-10 text-danger">
                <i class="fas fa-exclamation-triangle me-1"></i> <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="post">
            <div class="mb-3">
                <label class="form-label small fw-semibold text-secondary text-uppercase" style="letter-spacing:0.5px;">Operador</label>
                <input type="text" name="usuario" class="form-control font-monospace" value="admin" required autofocus>
            </div>
            <div class="mb-4">
                <label class="form-label small fw-semibold text-secondary text-uppercase" style="letter-spacing:0.5px;">Clave de Acceso</label>
                <input type="password" name="password" class="form-control font-monospace" placeholder="••••••••" required>
            </div>
            <button type="submit" class="btn btn-noc w-100 py-2 fw-bold">
                <i class="fas fa-terminal me-2"></i>Iniciar Sesión
            </button>
        </form>

        <div class="mt-4 pt-3 border-top border-secondary border-opacity-25 text-center">
            <div class="small text-secondary" style="font-size: 0.78rem;">
                Creado por el <strong>Colectivo Yum Kaax</strong> · Pensado para las redes comunitarias y la autonomía · <span class="text-info">Software Libre</span>
            </div>
        </div>
    </div>
<style>
.xooch-pw-wrap { position: relative; display: flex; align-items: center; width: 100%; }
.xooch-pw-wrap input { padding-right: 42px !important; }
.xooch-pass-toggle {
  position: absolute; right: 12px; top: 50%; transform: translateY(-50%);
  background: transparent; border: none; color: #94a3b8; cursor: pointer;
  padding: 4px; display: inline-flex; align-items: center; justify-content: center;
  z-index: 5; transition: color 0.15s ease;
}
.xooch-pass-toggle:hover { color: #38bdf8; }
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var eyeOpen = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
  var eyeOff  = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';
  document.querySelectorAll('input[type="password"]').forEach(function (inp) {
    if (inp.parentElement && inp.parentElement.classList.contains('xooch-pw-wrap')) return;
    var wrap = document.createElement('div');
    wrap.className = 'xooch-pw-wrap';
    inp.parentNode.insertBefore(wrap, inp);
    wrap.appendChild(inp);
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'xooch-pass-toggle';
    btn.title = 'Mostrar u ocultar contraseña';
    btn.setAttribute('aria-label', 'Mostrar u ocultar contraseña');
    btn.innerHTML = eyeOpen;
    btn.addEventListener('click', function () {
      var show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.innerHTML = show ? eyeOff : eyeOpen;
    });
    wrap.appendChild(btn);
  });
});
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('input[type="password"]').forEach(function (inp) {
    inp.setAttribute('autocomplete', 'new-password');
    if (inp.value === 'rama1234') { inp.value = ''; }
    setTimeout(function () { if (inp.value === 'rama1234') { inp.value = ''; } }, 120);
  });
});
</script>
</body>
</html>