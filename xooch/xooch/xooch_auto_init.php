<?php
if (!defined('XOOCH_ROOT')) { define('XOOCH_ROOT', str_replace('\\\\', '/', dirname(__DIR__))); }

if (!defined('XOOCH_AUTO_INIT_LOADED')) {
    define('XOOCH_AUTO_INIT_LOADED', true);

    function xooch_detectar_db_path() {
        $dataDir = XOOCH_ROOT . '/data';
        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0777, true);
        }
        $existing = glob($dataDir . DIRECTORY_SEPARATOR . '*.{sqlite,sqlite3,db}', GLOB_BRACE);
        if (!empty($existing)) {
            return $existing[0];
        }
        return $dataDir . DIRECTORY_SEPARATOR . 'xooch.sqlite';
    }

    function xooch_asegurar_tablas() {
        try {
            $dbPath = xooch_detectar_db_path();
            $pdo = new PDO('sqlite:' . $dbPath);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $chk = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='config_local'")->fetchColumn();
            if (!$chk) {
                $schemaFile = __DIR__ . DIRECTORY_SEPARATOR . 'schema_inicial.sql';
                if (file_exists($schemaFile)) {
                    $sql = file_get_contents($schemaFile);
                    if ($sql !== false && trim($sql) !== '') {
                        $pdo->exec($sql);
                    }
                }
            }
        } catch (Throwable $e) {
            // Silencioso para no interferir con la respuesta HTTP
        }
    }

    function xooch_ejecutar_respaldo($motivo = 'auto') {
        try {
            $dbPath = xooch_detectar_db_path();
            if (!file_exists($dbPath) || filesize($dbPath) < 1024) {
                return;
            }
            $backupDir = XOOCH_ROOT . '/respaldos';
            if (!is_dir($backupDir)) {
                @mkdir($backupDir, 0777, true);
            }
            $motivoLimpio = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$motivo);
            if ($motivoLimpio === '') $motivoLimpio = 'auto';
            $stamp = date('Y-m-d_H-i-s');
            $destFile = $backupDir . DIRECTORY_SEPARATOR . "xooch_{$stamp}_{$motivoLimpio}.sqlite";

            $pdo = new PDO('sqlite:' . $dbPath);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $escaped = str_replace("'", "''", $destFile);
            $pdo->exec("VACUUM INTO '{$escaped}'");

            // Conservar solo los últimos 30 respaldos locales
            $files = glob($backupDir . DIRECTORY_SEPARATOR . 'xooch_*.sqlite');
            if (is_array($files) && count($files) > 30) {
                usort($files, function($a, $b) { return filemtime($b) - filemtime($a); });
                foreach (array_slice($files, 30) as $old) {
                    @unlink($old);
                }
            }

            // Espejo automático a memoria USB con carpeta o etiqueta XOOCH_RESPALDO
            foreach (range('D', 'Z') as $letra) {
                $unidad = $letra . ':\\';
                if (!is_dir($unidad)) continue;
                $usbDir = $unidad . 'XOOCH_RESPALDO';
                $volName = @shell_exec('cmd /c vol ' . $letra . ': 2>nul');
                if (is_dir($usbDir) || ($volName && stripos($volName, 'XOOCH_RESPALDO') !== false)) {
                    if (!is_dir($usbDir)) @mkdir($usbDir, 0777, true);
                    @copy($destFile, $usbDir . DIRECTORY_SEPARATOR . basename($destFile));
                    @copy($destFile, $usbDir . DIRECTORY_SEPARATOR . 'xooch_ultimo_respaldo.sqlite');
                }
            }
        } catch (Throwable $e) {
            // No bloquear cierre ni inicio de sesión
        }
    }

    xooch_asegurar_tablas();

    $scriptActual = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $metodo = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (stripos($scriptActual, 'logout') !== false || isset($_GET['logout']) || isset($_POST['logout'])) {
        xooch_ejecutar_respaldo('cierre_sesion');
    } elseif (stripos($scriptActual, 'login') !== false && $metodo === 'POST') {
        register_shutdown_function(function() {
            xooch_ejecutar_respaldo('inicio_sesion');
        });
    }
}