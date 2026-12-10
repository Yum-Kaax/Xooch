<?php
if (!defined('XOOCH_ROOT')) {
    define('XOOCH_ROOT', str_replace('\\', '/', dirname(__DIR__)));
}

if (!function_exists('xooch_master_key')) {
    function xooch_master_key(): string {
        $dir = XOOCH_ROOT . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $keyFile = $dir . '/.xooch_master.key';
        if (!is_file($keyFile) || filesize($keyFile) < 32) {
            $hex = bin2hex(random_bytes(32));
            @file_put_contents($keyFile, $hex, LOCK_EX);
        }
        $raw = trim((string)@file_get_contents($keyFile));
        return hash('sha256', $raw, true);
    }

    function xooch_encrypt(string $plain): string {
        if ($plain === '' || str_starts_with($plain, 'ENCv1:')) {
            return $plain;
        }
        if (!function_exists('openssl_encrypt')) {
            return $plain;
        }
        $key = xooch_master_key();
        $iv  = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            return $plain;
        }
        $mac = hash_hmac('sha256', $iv . $cipher, $key, true);
        return 'ENCv1:' . base64_encode($iv . $mac . $cipher);
    }

    function xooch_decrypt(string $value): string {
        if (!str_starts_with($value, 'ENCv1:') || !function_exists('openssl_decrypt')) {
            return $value;
        }
        $blob = base64_decode(substr($value, 6), true);
        if ($blob === false || strlen($blob) < 49) {
            return $value;
        }
        $key    = xooch_master_key();
        $iv     = substr($blob, 0, 16);
        $mac    = substr($blob, 16, 32);
        $cipher = substr($blob, 48);
        $calc   = hash_hmac('sha256', $iv . $cipher, $key, true);
        if (!hash_equals($mac, $calc)) {
            return $value;
        }
        $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return ($plain === false) ? $value : $plain;
    }

    function xooch_proteger_mikrotik_db(?PDO $pdo = null): int {
        $pdos = [];
        if ($pdo instanceof PDO) {
            $pdos[] = $pdo;
        }
        $files = array_unique(array_merge(
            glob(XOOCH_ROOT . '/data/*.{db,sqlite,sqlite3}', GLOB_BRACE) ?: [],
            glob(XOOCH_ROOT . '/xooch/*.{db,sqlite,sqlite3}', GLOB_BRACE) ?: []
        ));
        foreach ($files as $f) {
            try {
                $p = new PDO('sqlite:' . $f);
                $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdos[] = $p;
            } catch (Throwable $e) {}
        }

        $totalProtegidos = 0;
        foreach ($pdos as $db) {
            try {
                $db->exec("PRAGMA secure_delete = ON;");
                $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $tb) {
                    $cols = $db->query("PRAGMA table_info(\"$tb\")")->fetchAll(PDO::FETCH_ASSOC);
                    $colNames = array_map(fn($c) => strtolower($c['name']), $cols);
                    $hasHost = false;
                    foreach ($colNames as $cn) {
                        if (preg_match('/^(ip|host|direccion|ip_mikrotik|router_ip|servidor)$/', $cn)) {
                            $hasHost = true;
                            break;
                        }
                    }
                    $isRouterTable = preg_match('/(router|nodo|mikrotik|equipo|antena)/i', $tb) === 1;
                    if (!$hasHost && !$isRouterTable) {
                        continue;
                    }

                    $pkCol = 'rowid';
                    foreach ($cols as $c) {
                        if ((int)$c['pk'] === 1) {
                            $pkCol = '"' . $c['name'] . '"';
                            break;
                        }
                    }

                    foreach ($cols as $c) {
                        $origCol = $c['name'];
                        if (preg_match('/(pass|clave|contrasen|pwd|secret)/i', $origCol)) {
                            $rows = $db->query("SELECT $pkCol AS _id, \"$origCol\" AS _pw FROM \"$tb\"")->fetchAll(PDO::FETCH_ASSOC);
                            foreach ($rows as $r) {
                                $pw = (string)($r['_pw'] ?? '');
                                if ($pw !== '' && !str_starts_with($pw, 'ENCv1:')) {
                                    $enc = xooch_encrypt($pw);
                                    $st = $db->prepare("UPDATE \"$tb\" SET \"$origCol\" = ? WHERE $pkCol = ?");
                                    $st->execute([$enc, $r['_id']]);
                                }
                                if ($pw !== '') {
                                    $totalProtegidos++;
                                }
                            }
                        }
                    }
                }
            } catch (Throwable $e) {}
        }
        return $totalProtegidos;
    }
}

if (!function_exists('xooch_limpiar_respaldos_antiguos')) {
    function xooch_limpiar_respaldos_antiguos(int $diasMax = 15, int $minConservar = 10): int {
        $dir = XOOCH_ROOT . '/respaldos';
        if (!is_dir($dir)) {
            return 0;
        }

        $minKeep        = max(1, $minConservar);
        $limiteSegundos = max(1, $diasMax) * 86400;
        $ahora          = time();
        $eliminados     = 0;

        $archivos = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isFile()) {
                $name = $item->getFilename();
                if ($name === '.htaccess' || $name === 'index.html') continue;
                $archivos[] = [
                    'path'  => $item->getPathname(),
                    'mtime' => $item->getMTime() ?: $ahora
                ];
            }
        }

        usort($archivos, fn($a, $b) => $b['mtime'] <=> $a['mtime']);

        foreach ($archivos as $idx => $info) {
            if ($idx < $minKeep) {
                continue;
            }
            if (($ahora - $info['mtime']) >= $limiteSegundos) {
                $f  = $info['path'];
                $sz = @filesize($f);
                if ($sz && $sz > 0) {
                    @file_put_contents($f, str_repeat("\0", min($sz, 131072)));
                }
                if (@unlink($f)) {
                    $eliminados++;
                }
            }
        }
        return $eliminados;
    }
}