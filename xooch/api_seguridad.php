<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/xooch_auto_init.php';

try {
    $dbPath = xooch_detectar_db_path();
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE IF NOT EXISTS config_local (clave TEXT PRIMARY KEY, valor TEXT)");

    $leerOperador = function() use ($pdo) {
        $stmt = $pdo->query("SELECT clave, valor FROM config_local WHERE clave IN ('operador','usuario','admin_user','usuario_operador') AND valor != '' LIMIT 1");
        if ($stmt) {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && trim((string)$row['valor']) !== '') {
                return trim((string)$row['valor']);
            }
        }
        try {
            $tChk = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('usuarios','users','operadores') LIMIT 1")->fetchColumn();
            if ($tChk) {
                $r = $pdo->query("SELECT * FROM \"$tChk\" LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if ($r) {
                    foreach (['usuario', 'operador', 'username', 'user', 'nombre'] as $col) {
                        if (!empty($r[$col])) return trim((string)$r[$col]);
                    }
                }
            }
        } catch (Throwable $e) {}
        return 'admin';
    };

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['ok' => true, 'operador' => $leerOperador()]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $nuevoOperador = trim((string)($input['operador'] ?? ''));
    $nuevaClave    = (string)($input['clave'] ?? '');
    $confirmClave  = (string)($input['confirmar'] ?? '');

    if ($nuevoOperador === '' || strlen($nuevoOperador) < 3) {
        echo json_encode(['ok' => false, 'error' => 'El nombre de operador debe tener al menos 3 caracteres.']);
        exit;
    }

    if ($nuevaClave !== '' && strlen($nuevaClave) < 4) {
        echo json_encode(['ok' => false, 'error' => 'La nueva contraseña debe tener al menos 4 caracteres.']);
        exit;
    }

    if ($nuevaClave !== $confirmClave) {
        echo json_encode(['ok' => false, 'error' => 'Las contraseñas no coinciden.']);
        exit;
    }

    $upsert = $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES (:k, :v) ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor");
    $upsert->execute([':k' => 'operador', ':v' => $nuevoOperador]);

    $existingKeys = $pdo->query("SELECT clave, valor FROM config_local")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['usuario', 'admin_user', 'usuario_operador'] as $uk) {
        if (array_key_exists($uk, $existingKeys)) {
            $upsert->execute([':k' => $uk, ':v' => $nuevoOperador]);
        }
    }

    if ($nuevaClave !== '') {
        $loginCode = @file_get_contents(__DIR__ . '/login.php') ?: '';
        $usaHash = (stripos($loginCode, 'password_verify') !== false);
        $usaSha256 = (stripos($loginCode, 'sha256') !== false);

        $valorClave = $nuevaClave;
        if ($usaHash) {
            $valorClave = password_hash($nuevaClave, PASSWORD_DEFAULT);
        } elseif ($usaSha256) {
            $valorClave = hash('sha256', $nuevaClave);
        } else {
            foreach ($existingKeys as $k => $v) {
                if (preg_match('/(clave|pass|contra|pin)/i', (string)$k) && strpos((string)$v, '$2y$') === 0) {
                    $valorClave = password_hash($nuevaClave, PASSWORD_DEFAULT);
                    break;
                }
            }
        }

        $passKeys = ['clave_operador', 'clave', 'password', 'admin_pass', 'clave_acceso'];
        $actualizoPass = false;
        foreach ($passKeys as $pk) {
            if (array_key_exists($pk, $existingKeys)) {
                $upsert->execute([':k' => $pk, ':v' => $valorClave]);
                $actualizoPass = true;
            }
        }
        if (!$actualizoPass) {
            $upsert->execute([':k' => 'clave_operador', ':v' => $valorClave]);
            $upsert->execute([':k' => 'clave', ':v' => $valorClave]);
        }
    }

    $tUser = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('usuarios','users','operadores') LIMIT 1")->fetchColumn();
    if ($tUser) {
        $colsInfo = $pdo->query("PRAGMA table_info(\"$tUser\")")->fetchAll(PDO::FETCH_ASSOC);
        $colNames = array_column($colsInfo, 'name');
        $userCol = null;
        foreach (['usuario', 'operador', 'username', 'user', 'nombre'] as $c) {
            if (in_array($c, $colNames, true)) { $userCol = $c; break; }
        }
        $passCol = null;
        foreach (['clave', 'password', 'pass', 'contrasena', 'hash'] as $c) {
            if (in_array($c, $colNames, true)) { $passCol = $c; break; }
        }
        if ($userCol) {
            $stU = $pdo->prepare("UPDATE \"$tUser\" SET \"$userCol\" = :u WHERE rowid = (SELECT MIN(rowid) FROM \"$tUser\")");
            $stU->execute([':u' => $nuevoOperador]);
        }
        if ($passCol && $nuevaClave !== '') {
            $valCol = isset($valorClave) ? $valorClave : password_hash($nuevaClave, PASSWORD_DEFAULT);
            $stP = $pdo->prepare("UPDATE \"$tUser\" SET \"$passCol\" = :p WHERE rowid = (SELECT MIN(rowid) FROM \"$tUser\")");
            $stP->execute([':p' => $valCol]);
        }
    }

    xooch_ejecutar_respaldo('cambio_acceso');

    echo json_encode([
        'ok' => true,
        'operador' => $nuevoOperador,
        'mensaje' => 'Datos de acceso actualizados y respaldados correctamente.'
    ]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => 'Error al guardar: ' . $e->getMessage()]);
}