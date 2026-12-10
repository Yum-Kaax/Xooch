<?php
if (!defined('XOOCH_ROOT')) { define('XOOCH_ROOT', str_replace('\\\\', '/', dirname(__DIR__))); }

require_once 'conexion.php';
require_once 'mailer_rama.php';

// Crear tablas de red residencial en SQLite si aún no existen
$pdo->exec("CREATE TABLE IF NOT EXISTS clientes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nodo_id INTEGER NOT NULL DEFAULT 0,
    nombre TEXT NOT NULL UNIQUE,
    ip_asignada TEXT NOT NULL,
    email TEXT DEFAULT '',
    notificaciones_activas INTEGER NOT NULL DEFAULT 1,
    creado_en TEXT DEFAULT CURRENT_TIMESTAMP
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS historial_pagos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cliente_id INTEGER NOT NULL,
    fecha_pago TEXT NOT NULL,
    proximo_cobro TEXT NOT NULL,
    monto_pagado REAL NOT NULL,
    consumo_subida_gb REAL NOT NULL DEFAULT 0,
    consumo_bajada_gb REAL NOT NULL DEFAULT 0,
    FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE CASCADE
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS config_local (
    clave TEXT PRIMARY KEY,
    valor TEXT
)");

// Migración segura de columnas detalladas en historial_pagos
$colsHp = $pdo->query("PRAGMA table_info(historial_pagos)")->fetchAll(PDO::FETCH_COLUMN, 1);
$nuevasColsHp = [
    'tarifa_base'      => 'REAL NOT NULL DEFAULT 0',
    'meses_pagados'    => 'INTEGER NOT NULL DEFAULT 1',
    'descuento'        => 'REAL NOT NULL DEFAULT 0',
    'motivo_descuento' => "TEXT DEFAULT ''",
    'aportacion_extra' => 'REAL NOT NULL DEFAULT 0',
    'notas'            => "TEXT DEFAULT ''"
];
foreach ($nuevasColsHp as $colName => $colDef) {
    if (!in_array($colName, $colsHp, true)) {
        $pdo->exec("ALTER TABLE historial_pagos ADD COLUMN {$colName} {$colDef}");
    }
}

// Cliente API RouterOS v6 / v7 autocontenido
if (!class_exists('RouterosAPI')) {
    class RouterosAPI {
        private $socket = null;
        public $error = '';

        public function connect(string $ip, string $user, string $pass, int $port = 8728, int $timeout = 3): bool {
            $this->error = '';
            $this->socket = @fsockopen($ip, $port, $errno, $errstr, $timeout);
            if (!$this->socket) {
                $this->error = "No se pudo conectar a {$ip}:{$port} ({$errstr})";
                return false;
            }
            stream_set_timeout($this->socket, $timeout);

            $this->writeSentence(['/login', '=name=' . $user, '=password=' . $pass]);
            $resp = $this->readResponse();

            if (isset($resp[0]) && $resp[0] === '!done') {
                if (isset($resp['ret'])) {
                    $chal = @pack('H*', $resp['ret']);
                    $hash = '00' . md5(chr(0) . $pass . $chal);
                    $this->writeSentence(['/login', '=name=' . $user, '=response=' . $hash]);
                    $resp2 = $this->readResponse();
                    if (!isset($resp2[0]) || $resp2[0] !== '!done') {
                        $this->error = $resp2['message'] ?? 'Autenticación rechazada por MikroTik.';
                        $this->disconnect();
                        return false;
                    }
                }
                return true;
            }

            $this->error = $resp['message'] ?? 'Credenciales API rechazadas por MikroTik.';
            $this->disconnect();
            return false;
        }

        public function disconnect(): void {
            if ($this->socket) {
                @fclose($this->socket);
                $this->socket = null;
            }
        }

        public function comm(string $command, array $params = []): array {
            if (!$this->socket) {
                return [];
            }
            $sentence = [$command];
            foreach ($params as $k => $v) {
                if ($k === '') {
                    continue;
                }
                if ($k[0] === '?' || $k[0] === '=') {
                    $sentence[] = $k . '=' . $v;
                } else {
                    $sentence[] = '=' . $k . '=' . $v;
                }
            }
            $this->writeSentence($sentence);
            return $this->readAll();
        }

        private function writeSentence(array $words): void {
            foreach ($words as $w) {
                $this->writeLen(strlen($w));
                fwrite($this->socket, $w);
            }
            $this->writeLen(0);
        }

        private function writeLen(int $len): void {
            if ($len < 0x80) {
                fwrite($this->socket, chr($len));
            } elseif ($len < 0x4000) {
                $len |= 0x8000;
                fwrite($this->socket, chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
            } elseif ($len < 0x200000) {
                $len |= 0xC00000;
                fwrite($this->socket, chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
            } elseif ($len < 0x10000000) {
                $len |= 0xE0000000;
                fwrite($this->socket, chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
            } else {
                fwrite($this->socket, chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
            }
        }

        private function readLen(): int {
            $c = fread($this->socket, 1);
            if ($c === '' || $c === false) {
                return -1;
            }
            $b = ord($c);
            if (($b & 0x80) === 0x00) {
                return $b;
            }
            if (($b & 0xC0) === 0x80) {
                $c2 = fread($this->socket, 1);
                return (($b & ~0xC0) << 8) + ord($c2);
            }
            if (($b & 0xE0) === 0xC0) {
                $c2 = fread($this->socket, 2);
                return (($b & ~0xE0) << 16) + (ord($c2[0]) << 8) + ord($c2[1]);
            }
            if (($b & 0xF0) === 0xE0) {
                $c2 = fread($this->socket, 3);
                return (($b & ~0xF0) << 24) + (ord($c2[0]) << 16) + (ord($c2[1]) << 8) + ord($c2[2]);
            }
            $c2 = fread($this->socket, 4);
            return (ord($c2[0]) << 24) + (ord($c2[1]) << 16) + (ord($c2[2]) << 8) + ord($c2[3]);
        }

        private function readWord(): ?string {
            $len = $this->readLen();
            if ($len < 0) {
                return null;
            }
            if ($len === 0) {
                return '';
            }
            $buf = '';
            while (strlen($buf) < $len) {
                $chunk = fread($this->socket, $len - strlen($buf));
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                $buf .= $chunk;
            }
            return $buf;
        }

        private function readResponse(): array {
            $out = [];
            while (true) {
                $w = $this->readWord();
                if ($w === null || $w === '') {
                    break;
                }
                if ($w[0] === '!') {
                    $out[0] = $w;
                } elseif ($w[0] === '=') {
                    $pos = strpos($w, '=', 1);
                    if ($pos !== false) {
                        $out[substr($w, 1, $pos - 1)] = substr($w, $pos + 1);
                    }
                }
            }
            return $out;
        }

        private function readAll(): array {
            $rows = [];
            while (true) {
                $r = $this->readResponse();
                if (empty($r)) {
                    break;
                }
                $tag = $r[0] ?? '';
                if ($tag === '!re') {
                    unset($r[0]);
                    $rows[] = $r;
                } elseif ($tag === '!done' || $tag === '!trap' || $tag === '!fatal') {
                    break;
                }
            }
            return $rows;
        }
    }
}

function rama_residencial_nodos(PDO $pdo): array {
    $lista = [];
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);

    if (in_array('nodos', $tables, true)) {
        foreach ($pdo->query("SELECT * FROM nodos ORDER BY id ASC")->fetchAll() as $r) {
            $ip = trim((string)($r['ip'] ?? ($r['host'] ?? '')));
            if ($ip === '') {
                continue;
            }
            $lista[] = [
                'clave'  => 'nodo_' . $r['id'],
                'id'     => (int)$r['id'],
                'nombre' => trim((string)($r['nombre_nodo'] ?? ($r['nodo'] ?? ($r['nombre'] ?? ($r['alias'] ?? ($r['comunidad'] ?? ('Nodo #' . $r['id']))))))),
                'ip'     => $ip,
                'puerto' => (int)($r['puerto'] ?? ($r['port'] ?? 8728)) ?: 8728,
                'user'   => trim((string)($r['usuario'] ?? ($r['user'] ?? 'admin'))),
                'pass'   => rama_descifrar((string)($r['password'] ?? ($r['mikrotik_pass'] ?? '')))
            ];
        }
    }

    if (empty($lista) && in_array('ajustes', $tables, true)) {
        $aj = $pdo->query("SELECT * FROM ajustes WHERE id = 1")->fetch();
        if ($aj && !empty($aj['mikrotik_ip'])) {
            $lista[] = [
                'clave'  => 'principal',
                'id'     => 1,
                'nombre' => trim((string)($aj['nombre_red'] ?? 'Nodo Principal')),
                'ip'     => trim((string)$aj['mikrotik_ip']),
                'puerto' => (int)($aj['mikrotik_port'] ?? 8728) ?: 8728,
                'user'   => trim((string)($aj['mikrotik_user'] ?? 'admin')),
                'pass'   => rama_descifrar((string)($aj['mikrotik_pass'] ?? ''))
            ];
        }
    }
    return $lista;
}

function formatBytesResidencial($bytes): string {
    $b = (float)$bytes;
    if ($b >= 1073741824) {
        return round($b / 1073741824, 2) . ' GB';
    }
    if ($b >= 1048576) {
        return round($b / 1048576, 2) . ' MB';
    }
    return round($b / 1024, 2) . ' KB';
}

function rama_cfg_get(PDO $pdo, string $clave, string $default = ''): string {
    $st = $pdo->prepare("SELECT valor FROM config_local WHERE clave = :c LIMIT 1");
    $st->execute([':c' => $clave]);
    $v = $st->fetchColumn();
    return ($v !== false && $v !== null) ? (string)$v : $default;
}

function rama_cfg_set(PDO $pdo, string $clave, string $valor): void {
    $st = $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES (:c, :v)
                         ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor");
    $st->execute([':c' => $clave, ':v' => $valor]);
}

$nodos = rama_residencial_nodos($pdo);
$selClave = (string)($_GET['nodo'] ?? ($_POST['nodo_clave'] ?? ($nodos[0]['clave'] ?? '')));
$nodoActivo = null;
foreach ($nodos as $n) {
    if ($n['clave'] === $selClave) {
        $nodoActivo = $n;
        break;
    }
}
if (!$nodoActivo && !empty($nodos)) {
    $nodoActivo = $nodos[0];
    $selClave = $nodoActivo['clave'];
}

$API = new RouterosAPI();
$nombre_lista = 'clientes_pausados';
$alerta = null;
$mk_conectado = false;
$colas_mk = [];
$ips_pausadas = [];

if ($nodoActivo && $API->connect($nodoActivo['ip'], $nodoActivo['user'], $nodoActivo['pass'], (int)$nodoActivo['puerto'], 3)) {
    $mk_conectado = true;
}

// Subir o quitar Logo de la Red Comunitaria
if (isset($_POST['guardar_logo_red'])) {
    if (isset($_FILES['archivo_logo_red']) && $_FILES['archivo_logo_red']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['archivo_logo_red']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            $imgDir = __DIR__ . DIRECTORY_SEPARATOR . 'img';
            if (!is_dir($imgDir)) {
                @mkdir($imgDir, 0755, true);
            }
            $destRel  = 'img/logo_red_comunitaria.' . $ext;
            $destFull = __DIR__ . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'logo_red_comunitaria.' . $ext;
            if (@move_uploaded_file($_FILES['archivo_logo_red']['tmp_name'], $destFull)) {
                rama_cfg_set($pdo, 'logo_red_path', $destRel);
                rama_auditar($pdo, 'RESIDENCIAL_LOGO', 'Logo de red comunitaria actualizado');
                $alerta = ['icono' => 'success', 'titulo' => 'Logo Actualizado', 'texto' => 'El logotipo de la red comunitaria aparecerá en los comprobantes detallados.'];
            } else {
                $alerta = ['icono' => 'error', 'titulo' => 'Error al guardar', 'texto' => 'No se pudo guardar la imagen en la carpeta img/.'];
            }
        } else {
            $alerta = ['icono' => 'warning', 'titulo' => 'Formato no válido', 'texto' => 'Selecciona una imagen en formato PNG, JPG o WEBP.'];
        }
    } else {
        $alerta = ['icono' => 'warning', 'titulo' => 'Sin archivo', 'texto' => 'Selecciona primero la imagen del logotipo.'];
    }
}

if (isset($_POST['quitar_logo_red'])) {
    rama_cfg_set($pdo, 'logo_red_path', '');
    $alerta = ['icono' => 'info', 'titulo' => 'Logo Retirado', 'texto' => 'Se quitó el logotipo personalizado de la red.'];
}

// Guardar configuración SMTP opcional
if (isset($_POST['guardar_smtp'])) {
    $smtp_user = trim((string)($_POST['smtp_user'] ?? ''));
    $smtp_pass = trim((string)($_POST['smtp_pass'] ?? ''));
    $smtp_from = trim((string)($_POST['smtp_from'] ?? ($nodoActivo['nombre'] ?? 'Red Comunitaria')));

    rama_cfg_set($pdo, 'smtp_user', $smtp_user);
    rama_cfg_set($pdo, 'smtp_from', $smtp_from);
    if ($smtp_pass !== '') {
        rama_cfg_set($pdo, 'smtp_pass', rama_cifrar($smtp_pass));
    }
    rama_auditar($pdo, 'RESIDENCIAL_SMTP', 'Configuración SMTP actualizada');
    $alerta = ['icono' => 'success', 'titulo' => 'Correo Configurado', 'texto' => 'Los datos de envío SMTP se guardaron cifrados en la base local.'];
}

// A. AGREGAR CLIENTE DESDE SIMPLE QUEUES DE MIKROTIK
if (isset($_POST['agregar_cliente'])) {
    $nombre_mk = trim((string)($_POST['cliente_mk'] ?? ''));
    if ($nombre_mk === '') {
        $alerta = ['icono' => 'warning', 'titulo' => 'Selecciona un equipo', 'texto' => 'Elige una antena de la lista de MikroTik.'];
    } elseif (!$mk_conectado) {
        $alerta = ['icono' => 'error', 'titulo' => 'Sin conexión al router', 'texto' => 'Conecta el nodo MikroTik para importar la cola Simple Queue.'];
    } else {
        $datos_mk = $API->comm('/queue/simple/print', ['?name' => $nombre_mk]);
        if (count($datos_mk) > 0) {
            $ip_cruda = $datos_mk[0]['target'] ?? '';
            $ip_limpia = explode('/', $ip_cruda)[0];
            try {
                $stmt = $pdo->prepare("INSERT INTO clientes (nodo_id, nombre, ip_asignada, notificaciones_activas) VALUES (:nid, :nombre, :ip, 1)");
                $stmt->execute([
                    ':nid'    => (int)$nodoActivo['id'],
                    ':nombre' => $nombre_mk,
                    ':ip'     => $ip_limpia
                ]);
                rama_auditar($pdo, 'RESIDENCIAL_ALTA', "Cliente agregado: {$nombre_mk} ({$ip_limpia})");
                $alerta = ['icono' => 'success', 'titulo' => '¡Compañero Agregado!', 'texto' => 'El usuario <strong>' . htmlspecialchars($nombre_mk) . '</strong> (' . htmlspecialchars($ip_limpia) . ') ha sido integrado a la red comunitaria.'];
            } catch (PDOException $e) {
                $alerta = ['icono' => 'error', 'titulo' => 'Error de Base de Datos', 'texto' => 'El usuario ya existe o no se pudo guardar: ' . htmlspecialchars($e->getMessage())];
            }
        } else {
            $alerta = ['icono' => 'error', 'titulo' => 'No encontrado en MikroTik', 'texto' => "No se encontró la cola llamada '" . htmlspecialchars($nombre_mk) . "'."];
        }
    }
}

// B. REGISTRAR APORTACIÓN MENSUAL (con soporte de meses adelantados, descuentos y aportaciones extra)
if (isset($_POST['registrar_aportacion'])) {
    $id_cliente_db   = (int)($_POST['id_cliente'] ?? 0);
    $nombre_cliente  = trim((string)($_POST['nombre_cliente'] ?? ''));
    $ip_cliente      = trim((string)($_POST['ip_cliente'] ?? ''));

    $tarifa_base     = (float)($_POST['tarifa_base'] ?? ($_POST['monto_aporte'] ?? 0));
    $meses_pagados   = max(1, min(24, (int)($_POST['meses_pagados'] ?? 1)));
    $descuento       = max(0.0, (float)($_POST['descuento'] ?? 0));
    $motivo_desc     = trim((string)($_POST['motivo_descuento'] ?? ''));
    $aportacion_extra= max(0.0, (float)($_POST['aportacion_extra'] ?? 0));
    $notas           = trim((string)($_POST['notas'] ?? ''));

    if (isset($_POST['tarifa_base'])) {
        $monto_aporte = max(0.0, round(($tarifa_base * $meses_pagados) - $descuento + $aportacion_extra, 2));
    } else {
        $monto_aporte = max(0.0, (float)($_POST['monto_aporte'] ?? 0));
        $tarifa_base  = $monto_aporte;
    }

    $subida_gb = 0.0;
    $bajada_gb = 0.0;

    if ($mk_conectado) {
        $datos_mk = $API->comm('/queue/simple/print', ['?name' => $nombre_cliente]);
        if (count($datos_mk) > 0) {
            $id_queue    = $datos_mk[0]['.id'] ?? '';
            $bytes_crudo = $datos_mk[0]['bytes'] ?? '0/0';
            $consumos    = explode('/', $bytes_crudo);
            $subida_gb   = round(((float)($consumos[0] ?? 0)) / 1073741824, 3);
            $bajada_gb   = round(((float)($consumos[1] ?? 0)) / 1073741824, 3);

            if ($id_queue !== '') {
                $API->comm('/queue/simple/reset-counters', ['.id' => $id_queue]);
            }
        }

        if ($ip_cliente !== '') {
            $lista_firewall = $API->comm('/ip/firewall/address-list/print', ['?list' => $nombre_lista, '?address' => $ip_cliente]);
            foreach ($lista_firewall as $itemFw) {
                if (!empty($itemFw['.id'])) {
                    $API->comm('/ip/firewall/address-list/remove', ['.id' => $itemFw['.id']]);
                }
            }
        }
    }

    $hoy        = date('Y-m-d');
    $dias_ciclo = 30 * $meses_pagados;
    $proximo    = date('Y-m-d', strtotime("+{$dias_ciclo} days"));

        $cidPost = (int)($_POST['cliente_id'] ?? $_POST['id_cliente'] ?? $_POST['usuario_id'] ?? 0);
        $nomPost = trim((string)($_POST['nombre_cliente'] ?? ''));

        $tablaPadreCli = 'clientes';
        try {
            $fkList = $pdo->query("PRAGMA foreign_key_list(historial_pagos)")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($fkList as $fkRow) {
                if (in_array($fkRow['from'], ['cliente_id', 'id_cliente', 'usuario_id'], true) && !empty($fkRow['table'])) {
                    $tablaPadreCli = $fkRow['table'];
                    break;
                }
            }
        } catch (Throwable $eFk) {}

        if ($cidPost > 0) {
            $stChk = $pdo->prepare("SELECT COUNT(*) FROM {$tablaPadreCli} WHERE id = :id");
            $stChk->execute([':id' => $cidPost]);
            if ((int)$stChk->fetchColumn() <= 0) {
                $cidPost = 0;
            }
        }
        if ($cidPost <= 0 && $nomPost !== '') {
            $stFind = $pdo->prepare("SELECT id FROM {$tablaPadreCli} WHERE TRIM(nombre) = :nom LIMIT 1");
            $stFind->execute([':nom' => $nomPost]);
            $cidPost = (int)$stFind->fetchColumn();
        }
        if ($cidPost <= 0) {
            throw new RuntimeException("No se encontró el integrante en la tabla {$tablaPadreCli} para registrar la aportación.");
        }
        $cliente_id = $cidPost;
        $id_cliente = $cidPost;
        $usuario_id = $cidPost;
        $cid = $cidPost;
        $fixFkVal = function(string $colName, $rawVal) use ($pdo) {
            try {
                $fks = $pdo->query("PRAGMA foreign_key_list(historial_pagos)")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($fks as $fk) {
                    if (($fk['from'] ?? '') === $colName && !empty($fk['table'])) {
                        $refTbl = $fk['table'];
                        $refCol = !empty($fk['to']) ? $fk['to'] : 'id';

                        if ($rawVal !== null && $rawVal !== '' && (int)$rawVal > 0) {
                            $st = $pdo->prepare("SELECT COUNT(*) FROM {$refTbl} WHERE {$refCol} = :v");
                            $st->execute([':v' => (int)$rawVal]);
                            if ((int)$st->fetchColumn() > 0) {
                                return (int)$rawVal;
                            }
                        }

                        if (stripos($refTbl, 'client') !== false) {
                            $cidCand = (int)($_POST['cliente_id'] ?? $_POST['id_cliente'] ?? $_POST['usuario_id'] ?? 0);
                            if ($cidCand > 0) {
                                $stC = $pdo->prepare("SELECT COUNT(*) FROM {$refTbl} WHERE {$refCol} = :v");
                                $stC->execute([':v' => $cidCand]);
                                if ((int)$stC->fetchColumn() > 0) return $cidCand;
                            }
                            $nomCand = trim((string)($_POST['nombre_cliente'] ?? ''));
                            if ($nomCand !== '') {
                                $stN = $pdo->prepare("SELECT {$refCol} FROM {$refTbl} WHERE TRIM(nombre) = :n LIMIT 1");
                                $stN->execute([':n' => $nomCand]);
                                $found = (int)$stN->fetchColumn();
                                if ($found > 0) return $found;
                            }
                        }

                        if (stripos($refTbl, 'nodo') !== false) {
                            $nodoSlug = trim((string)($_GET['nodo'] ?? $_POST['nodo'] ?? ''));
                            if ($nodoSlug !== '') {
                                try {
                                    $stNd = $pdo->prepare("SELECT {$refCol} FROM {$refTbl} WHERE slug = :s OR nombre = :s LIMIT 1");
                                    $stNd->execute([':s' => $nodoSlug]);
                                    $foundNd = (int)$stNd->fetchColumn();
                                    if ($foundNd > 0) return $foundNd;
                                } catch (Throwable $e) {}
                            }
                        }

                        $colsInfo = $pdo->query("PRAGMA table_info(historial_pagos)")->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($colsInfo as $ci) {
                            if (($ci['name'] ?? '') === $colName && (int)($ci['notnull'] ?? 0) === 0) {
                                return null;
                            }
                        }

                        $firstId = (int)$pdo->query("SELECT {$refCol} FROM {$refTbl} ORDER BY {$refCol} ASC LIMIT 1")->fetchColumn();
                        if ($firstId > 0) return $firstId;
                    }
                }
            } catch (Throwable $e) {}
            return $rawVal;
        };
$stmt = $pdo->prepare("
        INSERT INTO historial_pagos
            (cliente_id, fecha_pago, proximo_cobro, monto_pagado, consumo_subida_gb, consumo_bajada_gb,
             tarifa_base, meses_pagados, descuento, motivo_descuento, aportacion_extra, notas)
        VALUES
            (:id_cli, :fecha, :proximo, :monto, :subida, :bajada,
             :tbase, :meses, :desc, :mdesc, :extra, :notas)
    ");
    $stmt->execute([
        ':id_cli'  => $fixFkVal('cliente_id', $id_cliente_db),
        ':fecha'   => $fixFkVal('fecha_pago', $hoy),
        ':proximo' => $fixFkVal('proximo_cobro', $proximo),
        ':monto'   => $fixFkVal('monto_pagado', $monto_aporte),
        ':subida'  => $fixFkVal('consumo_subida_gb', $subida_gb),
        ':bajada'  => $fixFkVal('consumo_bajada_gb', $bajada_gb),
        ':tbase'   => $fixFkVal('tarifa_base', $tarifa_base),
        ':meses'   => $fixFkVal('meses_pagados', $meses_pagados),
        ':desc'    => $fixFkVal('descuento', $descuento),
        ':mdesc'   => $fixFkVal('motivo_descuento', $motivo_desc),
        ':extra'   => $fixFkVal('aportacion_extra', $aportacion_extra),
        ':notas'   => $fixFkVal('notas', $notas)]);

    rama_auditar($pdo, 'RESIDENCIAL_APORTE', "Aportación \${$monto_aporte} ({$meses_pagados} mes/es) de {$nombre_cliente}");
    $avisoMk = $mk_conectado ? '' : '<br><small class="text-warning">Nota: el pago se guardó localmente; cuando reconectes el router, verifica si estaba pausado.</small>';
    $alerta = ['icono' => 'success', 'titulo' => '¡Aportación Registrada!', 'texto' => 'Aporte solidario de <strong>$' . number_format($monto_aporte, 2) . '</strong> (' . $meses_pagados . ' mes/es) procesado correctamente.' . $avisoMk];
}

// C. PAUSAR / CORTAR SERVICIO
if (isset($_POST['pausar_servicio'])) {
    $ip_pausar     = trim((string)($_POST['ip_cliente'] ?? ''));
    $nombre_pausar = trim((string)($_POST['nombre_cliente'] ?? ''));

    if ($mk_conectado && $ip_pausar !== '') {
        $existe = $API->comm('/ip/firewall/address-list/print', ['?list' => $nombre_lista, '?address' => $ip_pausar]);
        if (count($existe) === 0) {
            $API->comm('/ip/firewall/address-list/add', [
                'list'    => $nombre_lista,
                'address' => $ip_pausar,
                'comment' => 'Pausado desde XOOCH: ' . $nombre_pausar
            ]);
        }
        rama_auditar($pdo, 'RESIDENCIAL_CORTE', "Servicio cortado a {$nombre_pausar} ({$ip_pausar})");
        $alerta = ['icono' => 'warning', 'titulo' => 'Servicio Suspendido', 'texto' => 'Se ha bloqueado el acceso a internet para <strong>' . htmlspecialchars($nombre_pausar) . '</strong>.'];
    } else {
        $alerta = ['icono' => 'error', 'titulo' => 'Sin conexión MikroTik', 'texto' => 'No se pudo aplicar el bloqueo porque el router no responde.'];
    }
}

// D. REANUDAR SERVICIO
if (isset($_POST['reanudar_servicio'])) {
    $ip_reanudar     = trim((string)($_POST['ip_cliente'] ?? ''));
    $nombre_reanudar = trim((string)($_POST['nombre_cliente'] ?? ''));

    if ($mk_conectado && $ip_reanudar !== '') {
        $lista_firewall = $API->comm('/ip/firewall/address-list/print', ['?list' => $nombre_lista, '?address' => $ip_reanudar]);
        foreach ($lista_firewall as $itemFw) {
            if (!empty($itemFw['.id'])) {
                $API->comm('/ip/firewall/address-list/remove', ['.id' => $itemFw['.id']]);
            }
        }
        rama_auditar($pdo, 'RESIDENCIAL_REANUDAR', "Servicio reanudado a {$nombre_reanudar} ({$ip_reanudar})");
        $alerta = ['icono' => 'success', 'titulo' => 'Servicio Reanudado', 'texto' => 'Acceso a internet restaurado para <strong>' . htmlspecialchars($nombre_reanudar) . '</strong>.'];
    } else {
        $alerta = ['icono' => 'error', 'titulo' => 'Sin conexión MikroTik', 'texto' => 'No se pudo retirar el bloqueo porque el router no responde.'];
    }
}

// E. ELIMINAR CLIENTE
if (isset($_POST['eliminar_cliente'])) {
    $id_eliminar = (int)($_POST['id_cliente'] ?? 0);
    try {
        try { $pdo->exec('PRAGMA foreign_keys = OFF'); } catch (Throwable $e) {}
        $pdo->prepare("DELETE FROM historial_pagos WHERE cliente_id = :id")->execute([':id' => $id_eliminar]);
        try { $pdo->exec('PRAGMA foreign_keys = OFF'); } catch (Throwable $e) {}
        $pdo->prepare("DELETE FROM clientes WHERE id = :id")->execute([':id' => $id_eliminar]);
        rama_auditar($pdo, 'RESIDENCIAL_BAJA', "Cliente ID {$id_eliminar} dado de baja");
        $alerta = ['icono' => 'success', 'titulo' => 'Dado de baja', 'texto' => 'El integrante y su historial fueron eliminados del registro local.'];
    } catch (PDOException $e) {
        $alerta = ['icono' => 'error', 'titulo' => 'Error', 'texto' => 'No se pudo eliminar: ' . htmlspecialchars($e->getMessage())];
    }
}

// F. GUARDAR / ACTUALIZAR CORREO
if (isset($_POST['guardar_email'])) {
    $id_cli_email = (int)($_POST['id_cliente'] ?? 0);
    $nuevo_email  = trim((string)($_POST['nuevo_email'] ?? ''));
    $pdo->prepare("UPDATE clientes SET email = :email WHERE id = :id")->execute([':email' => $nuevo_email, ':id' => $id_cli_email]);
    $alerta = ['icono' => 'success', 'titulo' => 'Correo Guardado', 'texto' => 'El correo electrónico se actualizó correctamente.'];
}

// G. ACTIVAR / DESACTIVAR NOTIFICACIONES
if (isset($_POST['toggle_notificaciones'])) {
    $id_cli_noti   = (int)($_POST['id_cliente'] ?? 0);
    $estado_actual = (int)($_POST['estado_actual'] ?? 1);
    $nuevo_estado  = ($estado_actual === 1) ? 0 : 1;

    $pdo->prepare("UPDATE clientes SET notificaciones_activas = :estado WHERE id = :id")->execute([':estado' => $nuevo_estado, ':id' => $id_cli_noti]);
    $msg = ($nuevo_estado === 1) ? 'Las notificaciones han sido <strong>activadas</strong>.' : 'Las notificaciones han sido <strong>desactivadas</strong>.';
    $alerta = ['icono' => 'success', 'titulo' => 'Preferencia Actualizada', 'texto' => $msg];
}

// H. ENVIAR AVISO GENERAL POR CORREO (motor SMTP nativo)
if (isset($_POST['enviar_aviso_general'])) {
    $asunto        = trim((string)($_POST['asunto'] ?? ''));
    $mensaje       = trim((string)($_POST['mensaje'] ?? ''));
    $destinatarios = isset($_POST['destinatarios']) && is_array($_POST['destinatarios']) ? $_POST['destinatarios'] : [];

    $smtpUser = trim(rama_cfg_get($pdo, 'smtp_user', ''));
    $smtpPass = trim(rama_descifrar(rama_cfg_get($pdo, 'smtp_pass', '')));
    $smtpFromCfg = trim(rama_cfg_get($pdo, 'smtp_from', ''));
    $smtpFrom = ($smtpFromCfg !== '' && stripos($smtpFromCfg, 'XOOCH') === false) ? $smtpFromCfg : ($nodoActivo['nombre'] ?? 'Red Comunitaria');

    if (count($destinatarios) === 0) {
        $alerta = ['icono' => 'warning', 'titulo' => 'Sin Destinatarios', 'texto' => 'No seleccionaste a ningún usuario de la lista.'];
    } elseif ($smtpUser === '' || $smtpPass === '') {
        $alerta = ['icono' => 'warning', 'titulo' => 'Falta configurar SMTP', 'texto' => 'Abre el botón <strong>Correo SMTP</strong> en la barra superior para guardar tu correo Gmail y Contraseña de Aplicación.'];
    } else {
        $enviados = 0;
        $errores  = 0;
        $ultimoError = '';
        $mensaje_html = nl2br(htmlspecialchars($mensaje));
        $bodyHtml = "
            <div style='font-family: Arial, sans-serif; color: #333; max-width: 600px; margin: 0 auto; border: 1px solid #e0e0e0; border-radius: 8px; overflow: hidden;'>
                <div style='background-color: #0ea5e9; padding: 18px; text-align: center;'>
                    <h2 style='margin: 0; color: #fff;'>Aviso a la Comunidad</h2>
                </div>
                <div style='padding: 24px; font-size: 15px; line-height: 1.6;'>
                    <p>{$mensaje_html}</p>
                </div>
                <div style='background-color: #f8f9fa; padding: 14px; text-align: center; font-size: 12px; color: #6c757d;'>
                    <strong>" . htmlspecialchars($smtpFrom) . "</strong>
                </div>
            </div>
        ";

        foreach ($destinatarios as $correo_destino) {
            $rEnv = rama_enviar_correo_smtp('smtp.gmail.com', 587, $smtpUser, $smtpPass, $smtpFrom, trim((string)$correo_destino), '', $asunto, $bodyHtml);
            if ($rEnv['ok']) {
                $enviados++;
            } else {
                $errores++;
                $ultimoError = $rEnv['error'];
            }
        }

        if ($enviados > 0) {
            $texto_alerta = "Se enviaron <strong>{$enviados}</strong> avisos sobre: <em>" . htmlspecialchars($asunto) . "</em>.";
            if ($errores > 0) {
                $texto_alerta .= "<br><small class='text-warning'>{$errores} no pudieron entregarse ({$ultimoError}).</small>";
            }
            $alerta = ['icono' => 'success', 'titulo' => 'Avisos Enviados', 'texto' => $texto_alerta];
        } else {
            $alerta = ['icono' => 'error', 'titulo' => 'No se pudo enviar', 'texto' => htmlspecialchars($ultimoError)];
        }
    }
}

// Leer colas y lista de pausados en vivo si MikroTik está conectado
if ($mk_conectado) {
    $colas_mk          = $API->comm('/queue/simple/print');
    $lista_pausados_mk = $API->comm('/ip/firewall/address-list/print', ['?list' => $nombre_lista]);
    $ips_pausadas      = array_column($lista_pausados_mk, 'address');
    $API->disconnect();
}

$smtpUserActual = rama_cfg_get($pdo, 'smtp_user', '');
$smtpFromRaw = rama_cfg_get($pdo, 'smtp_from', '');
$smtpFromActual = ($smtpFromRaw !== '' && stripos($smtpFromRaw, 'XOOCH') === false) ? $smtpFromRaw : ($nodoActivo['nombre'] ?? 'Red Comunitaria');
?>
<?php
/* === RAMA_DELETE_ONLY_APP_START === */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['rama_eliminar_solo_app'])) {
    $argsPost = [];
    foreach (['usuario_id', 'dom_id', 'arg0', 'arg1', 'arg2', 'cliente_id', 'id', 'dom_nombre', 'dom_ip', 'nombre', 'ip'] as $k) {
        if (isset($_POST[$k])) {
            $val = trim((string)$_POST[$k]);
            if ($val !== '' && !in_array($val, $argsPost, true)) {
                $argsPost[] = $val;
            }
        }
    }

    $filasBorradas = 0;
    $tablasRevisadas = [];
    $errorDiag = '';

    $pdoActivos = [];
    foreach (['pdo', 'db', 'conn', 'conexion', 'database'] as $varName) {
        if (isset($$varName) && $$varName instanceof PDO) {
            $pdoActivos[spl_object_id($$varName)] = $$varName;
        }
    }

    // También buscar archivos SQLite en C:\XOOCH por cabecera binaria
    $baseRoot = realpath(__DIR__ . '/..') ?: __DIR__;
    if (is_dir($baseRoot)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseRoot, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getSize() < 100) continue;
            $fp = @fopen($file->getPathname(), 'rb');
            if (!$fp) continue;
            $hdr = fread($fp, 16);
            fclose($fp);
            if ($hdr === "SQLite format 3\0") {
                try {
                    $pSqlite = new PDO('sqlite:' . $file->getPathname());
                    $pdoActivos['sqlite_' . $file->getPathname()] = $pSqlite;
                } catch (Throwable $eS) {}
            }
        }
    }

    if (!empty($argsPost)) {
        // A) Intentar primero sobre cualquier conexión PDO (SQLite o MySQL)
        foreach ($pdoActivos as $conn) {
            try {
                $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

                if ($driver === 'sqlite') {
                    $conn->exec('PRAGMA foreign_keys = OFF');
                    $allTables = $conn->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
                } else {
                    $conn->exec('SET FOREIGN_KEY_CHECKS = 0');
                    $allTables = $conn->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
                }

                foreach ($allTables as $tbl) {
                    $low = strtolower($tbl);
                    if (preg_match('/^(sqlite_|sessions?|migrations?|logs?)$/', $low)) continue;
                    $tablasRevisadas[] = $tbl;

                    if ($driver === 'sqlite') {
                        $colsInfo = $conn->query('PRAGMA table_info("' . str_replace('"', '""', $tbl) . '")')->fetchAll(PDO::FETCH_ASSOC);
                        $colNames = array_column($colsInfo, 'name');
                        $pkCol = $colNames[0] ?? 'id';
                        foreach ($colsInfo as $ci) {
                            if ((int)$ci['pk'] === 1) { $pkCol = $ci['name']; break; }
                        }
                        $qTbl = '"' . str_replace('"', '""', $tbl) . '"';
                        $qPk  = '"' . str_replace('"', '""', $pkCol) . '"';
                    } else {
                        $colsInfo = $conn->query("SHOW COLUMNS FROM `$tbl`")->fetchAll(PDO::FETCH_ASSOC);
                        $colNames = array_column($colsInfo, 'Field');
                        $pkCol = $colNames[0] ?? 'id';
                        foreach ($colsInfo as $ci) {
                            if (($ci['Key'] ?? '') === 'PRI') { $pkCol = $ci['Field']; break; }
                        }
                        $qTbl = "`$tbl`";
                        $qPk  = "`$pkCol`";
                    }

                    // Omitir tablas de fichas/vouchers o configuración sin datos de clientes
                    $colsLow = array_map('strtolower', $colNames);
                    if (preg_match('/(ficha|voucher|lote|perfil|admin)/', $low) && !preg_match('/(residencial|cliente|usuario|abonado)/', $low)) {
                        continue;
                    }

                    $rows = $conn->query("SELECT * FROM $qTbl")->fetchAll(PDO::FETCH_ASSOC);
                    $idsObjetivo = [];

                    foreach ($rows as $row) {
                        $pkVal = $row[$pkCol] ?? null;
                        foreach ($argsPost as $argVal) {
                            // Coincidencia exacta por IP o por nombre completo
                            foreach ($row as $colK => $cellV) {
                                if ($cellV === null) continue;
                                $strCell = trim((string)$cellV);
                                if ($strCell === '') continue;
                                if (!is_numeric($argVal) && strcasecmp($strCell, $argVal) === 0) {
                                    if ($pkVal !== null) $idsObjetivo[(string)$pkVal] = $pkVal;
                                }
                            }
                            // Coincidencia por ID numérico si la tabla parece de clientes/usuarios residenciales
                            if (is_numeric($argVal) && $pkVal !== null && (string)$pkVal === (string)$argVal) {
                                if (preg_match('/(residencial|cliente|usuario|abonado|nodo)/', $low) || in_array('ip', $colsLow, true) || in_array('ip_cliente', $colsLow, true)) {
                                    $idsObjetivo[(string)$pkVal] = $pkVal;
                                }
                            }
                        }
                    }

                    foreach ($idsObjetivo as $uidReal) {
                        // Limpiar registros hijos en otras tablas
                        foreach ($allTables as $childTbl) {
                            if ($childTbl === $tbl) continue;
                            if ($driver === 'sqlite') {
                                $cInfo = $conn->query('PRAGMA table_info("' . str_replace('"', '""', $childTbl) . '")')->fetchAll(PDO::FETCH_ASSOC);
                                $cCols = array_column($cInfo, 'name');
                                $qChild = '"' . str_replace('"', '""', $childTbl) . '"';
                            } else {
                                $cInfo = $conn->query("SHOW COLUMNS FROM `$childTbl`")->fetchAll(PDO::FETCH_ASSOC);
                                $cCols = array_column($cInfo, 'Field');
                                $qChild = "`$childTbl`";
                            }
                            foreach ($cCols as $cName) {
                                if (preg_match('/(cliente|usuario|residencial|abonado)/i', $cName)) {
                                    $qCol = ($driver === 'sqlite') ? ('"' . str_replace('"', '""', $cName) . '"') : "`$cName`";
                                    try {
                                        $stC = $conn->prepare("DELETE FROM $qChild WHERE $qCol = :uid");
                                        $stC->execute([':uid' => $uidReal]);
                                    } catch (Throwable $ig) {}
                                }
                            }
                        }

                        $stDel = $conn->prepare("DELETE FROM $qTbl WHERE $qPk = :uid");
                        $stDel->execute([':uid' => $uidReal]);
                        $filasBorradas += $stDel->rowCount();
                    }
                }
            } catch (Throwable $ePdo) {
                $errorDiag = $ePdo->getMessage();
            }
        }

        // B) Respaldo si el proyecto usa mysqli ($conn / $mysqli / $conexion)
        if ($filasBorradas === 0) {
            foreach (['conn', 'mysqli', 'conexion', 'db'] as $mVar) {
                if (isset($$mVar) && $$mVar instanceof mysqli) {
                    $mx = $$mVar;
                    @$mx->query("SET FOREIGN_KEY_CHECKS = 0");
                    $resT = @$mx->query("SHOW TABLES");
                    if ($resT) {
                        while ($rowT = $resT->fetch_row()) {
                            $tbl = $rowT[0];
                            $low = strtolower($tbl);
                            if (preg_match('/(ficha|voucher|lote|perfil|admin)/', $low) && !preg_match('/(residencial|cliente|usuario|abonado)/', $low)) continue;
                            $tablasRevisadas[] = $tbl;
                            $resR = @$mx->query("SELECT * FROM `$tbl`");
                            if (!$resR) continue;
                            while ($r = $resR->fetch_assoc()) {
                                $firstKey = array_key_first($r);
                                $pkVal = $r['id'] ?? ($firstKey ? $r[$firstKey] : null);
                                $pkCol = isset($r['id']) ? 'id' : $firstKey;
                                foreach ($argsPost as $argVal) {
                                    $match = false;
                                    foreach ($r as $cv) {
                                        if ($cv !== null && !is_numeric($argVal) && strcasecmp(trim((string)$cv), $argVal) === 0) {
                                            $match = true;
                                            break;
                                        }
                                    }
                                    if (!$match && is_numeric($argVal) && $pkVal !== null && (string)$pkVal === (string)$argVal && preg_match('/(residencial|cliente|usuario|abonado|nodo)/', $low)) {
                                        $match = true;
                                    }
                                    if ($match && $pkCol && $pkVal !== null) {
                                        $esc = $mx->real_escape_string((string)$pkVal);
                                        @$mx->query("DELETE FROM `$tbl` WHERE `$pkCol` = '$esc'");
                                        $filasBorradas += max(0, (int)$mx->affected_rows);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    $diagText = 'args=[' . implode(',', $argsPost) . ']_tbl=[' . implode(',', array_unique($tablasRevisadas)) . ']';
    if ($errorDiag !== '') $diagText .= '_err=' . $errorDiag;

    $redir = $_SERVER['REQUEST_URI'] ?? 'residencial.php';
    $redir = preg_replace('/([?&])rama_del_res=[^&]*(&|$)/', '$1', $redir);
    $redir = rtrim($redir, '?&');
    $sep = (strpos($redir, '?') !== false) ? '&' : '?';
    header('Location: ' . $redir . $sep . 'rama_del_res=' . ($filasBorradas > 0 ? 'ok' : urlencode($diagText)));
    exit;
}
/* === RAMA_DELETE_ONLY_APP_END === */
?>
<!DOCTYPE html>
<?php
/* === RAMA_DELETE_ONLY_APP_START === */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['rama_eliminar_solo_app'])) {
    $argsPost = [];
    foreach (['usuario_id', 'dom_id', 'arg0', 'arg1', 'arg2', 'cliente_id', 'id', 'dom_nombre', 'dom_ip', 'nombre', 'ip'] as $k) {
        if (isset($_POST[$k])) {
            $val = trim((string)$_POST[$k]);
            if ($val !== '' && !in_array($val, $argsPost, true)) {
                $argsPost[] = $val;
            }
        }
    }

    $filasBorradas = 0;
    $tablasRevisadas = [];
    $errorDiag = '';

    $pdoActivos = [];
    foreach (['pdo', 'db', 'conn', 'conexion', 'database'] as $varName) {
        if (isset($$varName) && $$varName instanceof PDO) {
            $pdoActivos[spl_object_id($$varName)] = $$varName;
        }
    }

    // También buscar archivos SQLite en C:\XOOCH por cabecera binaria
    $baseRoot = realpath(__DIR__ . '/..') ?: __DIR__;
    if (is_dir($baseRoot)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseRoot, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getSize() < 100) continue;
            $fp = @fopen($file->getPathname(), 'rb');
            if (!$fp) continue;
            $hdr = fread($fp, 16);
            fclose($fp);
            if ($hdr === "SQLite format 3\0") {
                try {
                    $pSqlite = new PDO('sqlite:' . $file->getPathname());
                    $pdoActivos['sqlite_' . $file->getPathname()] = $pSqlite;
                } catch (Throwable $eS) {}
            }
        }
    }

    if (!empty($argsPost)) {
        // A) Intentar primero sobre cualquier conexión PDO (SQLite o MySQL)
        foreach ($pdoActivos as $conn) {
            try {
                $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

                if ($driver === 'sqlite') {
                    $conn->exec('PRAGMA foreign_keys = OFF');
                    $allTables = $conn->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
                } else {
                    $conn->exec('SET FOREIGN_KEY_CHECKS = 0');
                    $allTables = $conn->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
                }

                foreach ($allTables as $tbl) {
                    $low = strtolower($tbl);
                    if (preg_match('/^(sqlite_|sessions?|migrations?|logs?)$/', $low)) continue;
                    $tablasRevisadas[] = $tbl;

                    if ($driver === 'sqlite') {
                        $colsInfo = $conn->query('PRAGMA table_info("' . str_replace('"', '""', $tbl) . '")')->fetchAll(PDO::FETCH_ASSOC);
                        $colNames = array_column($colsInfo, 'name');
                        $pkCol = $colNames[0] ?? 'id';
                        foreach ($colsInfo as $ci) {
                            if ((int)$ci['pk'] === 1) { $pkCol = $ci['name']; break; }
                        }
                        $qTbl = '"' . str_replace('"', '""', $tbl) . '"';
                        $qPk  = '"' . str_replace('"', '""', $pkCol) . '"';
                    } else {
                        $colsInfo = $conn->query("SHOW COLUMNS FROM `$tbl`")->fetchAll(PDO::FETCH_ASSOC);
                        $colNames = array_column($colsInfo, 'Field');
                        $pkCol = $colNames[0] ?? 'id';
                        foreach ($colsInfo as $ci) {
                            if (($ci['Key'] ?? '') === 'PRI') { $pkCol = $ci['Field']; break; }
                        }
                        $qTbl = "`$tbl`";
                        $qPk  = "`$pkCol`";
                    }

                    // Omitir tablas de fichas/vouchers o configuración sin datos de clientes
                    $colsLow = array_map('strtolower', $colNames);
                    if (preg_match('/(ficha|voucher|lote|perfil|admin)/', $low) && !preg_match('/(residencial|cliente|usuario|abonado)/', $low)) {
                        continue;
                    }

                    $rows = $conn->query("SELECT * FROM $qTbl")->fetchAll(PDO::FETCH_ASSOC);
                    $idsObjetivo = [];

                    foreach ($rows as $row) {
                        $pkVal = $row[$pkCol] ?? null;
                        foreach ($argsPost as $argVal) {
                            // Coincidencia exacta por IP o por nombre completo
                            foreach ($row as $colK => $cellV) {
                                if ($cellV === null) continue;
                                $strCell = trim((string)$cellV);
                                if ($strCell === '') continue;
                                if (!is_numeric($argVal) && strcasecmp($strCell, $argVal) === 0) {
                                    if ($pkVal !== null) $idsObjetivo[(string)$pkVal] = $pkVal;
                                }
                            }
                            // Coincidencia por ID numérico si la tabla parece de clientes/usuarios residenciales
                            if (is_numeric($argVal) && $pkVal !== null && (string)$pkVal === (string)$argVal) {
                                if (preg_match('/(residencial|cliente|usuario|abonado|nodo)/', $low) || in_array('ip', $colsLow, true) || in_array('ip_cliente', $colsLow, true)) {
                                    $idsObjetivo[(string)$pkVal] = $pkVal;
                                }
                            }
                        }
                    }

                    foreach ($idsObjetivo as $uidReal) {
                        // Limpiar registros hijos en otras tablas
                        foreach ($allTables as $childTbl) {
                            if ($childTbl === $tbl) continue;
                            if ($driver === 'sqlite') {
                                $cInfo = $conn->query('PRAGMA table_info("' . str_replace('"', '""', $childTbl) . '")')->fetchAll(PDO::FETCH_ASSOC);
                                $cCols = array_column($cInfo, 'name');
                                $qChild = '"' . str_replace('"', '""', $childTbl) . '"';
                            } else {
                                $cInfo = $conn->query("SHOW COLUMNS FROM `$childTbl`")->fetchAll(PDO::FETCH_ASSOC);
                                $cCols = array_column($cInfo, 'Field');
                                $qChild = "`$childTbl`";
                            }
                            foreach ($cCols as $cName) {
                                if (preg_match('/(cliente|usuario|residencial|abonado)/i', $cName)) {
                                    $qCol = ($driver === 'sqlite') ? ('"' . str_replace('"', '""', $cName) . '"') : "`$cName`";
                                    try {
                                        $stC = $conn->prepare("DELETE FROM $qChild WHERE $qCol = :uid");
                                        $stC->execute([':uid' => $uidReal]);
                                    } catch (Throwable $ig) {}
                                }
                            }
                        }

                        $stDel = $conn->prepare("DELETE FROM $qTbl WHERE $qPk = :uid");
                        $stDel->execute([':uid' => $uidReal]);
                        $filasBorradas += $stDel->rowCount();
                    }
                }
            } catch (Throwable $ePdo) {
                $errorDiag = $ePdo->getMessage();
            }
        }

        // B) Respaldo si el proyecto usa mysqli ($conn / $mysqli / $conexion)
        if ($filasBorradas === 0) {
            foreach (['conn', 'mysqli', 'conexion', 'db'] as $mVar) {
                if (isset($$mVar) && $$mVar instanceof mysqli) {
                    $mx = $$mVar;
                    @$mx->query("SET FOREIGN_KEY_CHECKS = 0");
                    $resT = @$mx->query("SHOW TABLES");
                    if ($resT) {
                        while ($rowT = $resT->fetch_row()) {
                            $tbl = $rowT[0];
                            $low = strtolower($tbl);
                            if (preg_match('/(ficha|voucher|lote|perfil|admin)/', $low) && !preg_match('/(residencial|cliente|usuario|abonado)/', $low)) continue;
                            $tablasRevisadas[] = $tbl;
                            $resR = @$mx->query("SELECT * FROM `$tbl`");
                            if (!$resR) continue;
                            while ($r = $resR->fetch_assoc()) {
                                $firstKey = array_key_first($r);
                                $pkVal = $r['id'] ?? ($firstKey ? $r[$firstKey] : null);
                                $pkCol = isset($r['id']) ? 'id' : $firstKey;
                                foreach ($argsPost as $argVal) {
                                    $match = false;
                                    foreach ($r as $cv) {
                                        if ($cv !== null && !is_numeric($argVal) && strcasecmp(trim((string)$cv), $argVal) === 0) {
                                            $match = true;
                                            break;
                                        }
                                    }
                                    if (!$match && is_numeric($argVal) && $pkVal !== null && (string)$pkVal === (string)$argVal && preg_match('/(residencial|cliente|usuario|abonado|nodo)/', $low)) {
                                        $match = true;
                                    }
                                    if ($match && $pkCol && $pkVal !== null) {
                                        $esc = $mx->real_escape_string((string)$pkVal);
                                        @$mx->query("DELETE FROM `$tbl` WHERE `$pkCol` = '$esc'");
                                        $filasBorradas += max(0, (int)$mx->affected_rows);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    $diagText = 'args=[' . implode(',', $argsPost) . ']_tbl=[' . implode(',', array_unique($tablasRevisadas)) . ']';
    if ($errorDiag !== '') $diagText .= '_err=' . $errorDiag;

    $redir = $_SERVER['REQUEST_URI'] ?? 'residencial.php';
    $redir = preg_replace('/([?&])rama_del_res=[^&]*(&|$)/', '$1', $redir);
    $redir = rtrim($redir, '?&');
    $sep = (strpos($redir, '?') !== false) ? '&' : '?';
    header('Location: ' . $redir . $sep . 'rama_del_res=' . ($filasBorradas > 0 ? 'ok' : urlencode($diagText)));
    exit;
}
/* === RAMA_DELETE_ONLY_APP_END === */
?>
<html lang="es" data-bs-theme="dark">
<head>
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
    function getSidebar() {
        return document.querySelector('.sidebar, #sidebar, aside[class*="sidebar"], nav[class*="sidebar"]');
    }
    function forzarContraida() {
        var sb = getSidebar();
        if (!sb) return;
        sb.classList.add('collapsed');
        sb.classList.remove('expanded', 'open', 'active');
        if (document.body) {
            document.body.classList.add('sidebar-collapsed');
            document.body.classList.remove('sidebar-expanded');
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
                sb.classList.toggle('collapsed');
                if (document.body) document.body.classList.toggle('sidebar-collapsed');
            }
        }, 60);
    }, true);
})();
</script>
<!-- RAMA_SIDEBAR_LOCK_END -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH | Red Comunitaria Residencial</title>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body { background-color: #070d19; color: #e2e8f0; font-family: 'Segoe UI', system-ui, sans-serif; }
        .noc-card { background: #0d1629; border: 1px solid #1e293b; border-radius: 12px; }
        .noc-card-header { background: rgba(15, 23, 42, 0.75); border-bottom: 1px solid #1e293b; }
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

<?php
$extraNavbarControls = '<button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#modalSmtpConfig" title="Configurar Correo SMTP"><i class="fas fa-envelope-open-text me-1"></i>Correo SMTP</button>';
include 'sidebar_rama.php';
?>

<div class="container-fluid px-4 pb-5">

    <!-- Barra de Estado de Conexión MikroTik -->
    <div class="noc-card p-3 mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <form method="GET" class="d-flex flex-wrap align-items-center gap-2 mb-0">
            <label class="small text-secondary fw-bold mb-0"><i class="fas fa-router text-info me-1"></i>ROUTER MIKROTIK:</label>
            <select name="nodo" class="form-select form-select-sm" style="width:auto; min-width:230px;" onchange="this.form.submit()">
                <?php if (empty($nodos)): ?>
                    <option value="">Sin routers registrados en Nodos</option>
                <?php else: ?>
                    <?php foreach ($nodos as $n): ?>
                        <option value="<?= htmlspecialchars($n['clave']) ?>" <?= $n['clave'] === $selClave ? 'selected' : '' ?>>
                            <?= htmlspecialchars($n['nombre']) ?> (<?= htmlspecialchars($n['ip']) ?>)
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
        </form>

        <div class="d-flex flex-wrap align-items-center gap-2 small font-monospace">
            <?php if ($mk_conectado): ?>
                <span class="badge bg-success"><i class="fas fa-circle me-1"></i>API MIKROTIK EN LÍNEA · <?= count($colas_mk) ?> colas</span>
            <?php elseif ($nodoActivo): ?>
                <span class="badge bg-danger"><i class="fas fa-exclamation-triangle me-1"></i>ROUTER SIN CONEXIÓN (MODO LOCAL SQLITE)</span>
            <?php else: ?>
                <a href="routers.php" class="badge bg-warning text-dark text-decoration-none"><i class="fas fa-plus-circle me-1"></i>Registrar router en Nodos</a>
            <?php endif; ?>
        </div>
    </div>

    <?php
    // ================= VISTA 2: HISTORIAL Y PERFIL DEL INTEGRANTE =================
    if (isset($_GET['ver_cliente'])):
        $id_ver = (int)$_GET['ver_cliente'];
        $stmt_cli = $pdo->prepare("SELECT * FROM clientes WHERE id = :id");
        $stmt_cli->execute([':id' => $id_ver]);
        $cliente_info = $stmt_cli->fetch();

        if (!$cliente_info):
    ?>
        <div class="alert alert-warning">
            No se encontró el integrante solicitado. <a href="residencial.php" class="alert-link">Volver al listado</a>.
        </div>
    <?php else:
        $stmt_hist = $pdo->prepare("SELECT * FROM historial_pagos WHERE cliente_id = :id ORDER BY fecha_pago DESC, id DESC");
        $stmt_hist->execute([':id' => $id_ver]);
        $historial = $stmt_hist->fetchAll();

        $ip_actual     = (string)$cliente_info['ip_asignada'];
        $email_cliente = htmlspecialchars((string)($cliente_info['email'] ?? ''));

        $notificaciones_activas = (int)($cliente_info['notificaciones_activas'] ?? 1);
        $btn_noti_color = ($notificaciones_activas === 1) ? 'btn-success' : 'btn-secondary';
        $btn_noti_icono = ($notificaciones_activas === 1) ? 'fa-bell' : 'fa-bell-slash';
        $btn_noti_texto = ($notificaciones_activas === 1) ? 'Notificaciones: ON' : 'Notificaciones: OFF';
        $esta_cortado   = in_array($ip_actual, $ips_pausadas, true);
    ?>
        <div class="noc-card overflow-hidden">
            <div class="noc-card-header p-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h4 class="mb-0 fw-bold text-white">
                        <i class="fas fa-user-circle text-info me-2"></i><?= htmlspecialchars($cliente_info['nombre']) ?>
                        <span class="badge bg-dark border border-secondary text-info fs-6 ms-2 font-monospace"><?= htmlspecialchars($ip_actual) ?></span>
                        <?php if ($esta_cortado): ?>
                            <span class="badge bg-danger ms-1"><i class="fas fa-ban me-1"></i>CORTADO</span>
                        <?php endif; ?>
                    </h4>
                </div>

                <div class="d-flex flex-wrap gap-2">
                    <form method="POST" class="m-0">
                        <input type="hidden" name="nodo_clave" value="<?= htmlspecialchars($selClave) ?>">
                        <input type="hidden" name="id_cliente" value="<?= $id_ver ?>">
                        <input type="hidden" name="estado_actual" value="<?= $notificaciones_activas ?>">
                        <input type="hidden" name="toggle_notificaciones" value="1">
                        <button type="button" class="btn <?= $btn_noti_color ?> btn-sm fw-bold rounded-pill px-3" onclick="confirmarToggleNotificaciones(this.form, <?= $notificaciones_activas ?>)">
                            <i class="fas <?= $btn_noti_icono ?> me-1"></i> <?= $btn_noti_texto ?>
                        </button>
                    </form>

                    <button type="button" class="btn btn-info btn-sm text-dark fw-bold rounded-pill px-3" onclick="editarEmail(<?= $id_ver ?>, '<?= $email_cliente ?>')">
                        <i class="fas fa-envelope me-1"></i> <?= empty($email_cliente) ? 'Agregar Correo' : 'Editar Correo' ?>
                    </button>

                    <?php if ($esta_cortado): ?>
                        <form method="POST" class="m-0">
                            <input type="hidden" name="nodo_clave" value="<?= htmlspecialchars($selClave) ?>">
                            <input type="hidden" name="ip_cliente" value="<?= htmlspecialchars($ip_actual) ?>">
                            <input type="hidden" name="nombre_cliente" value="<?= htmlspecialchars($cliente_info['nombre']) ?>">
                            <button type="button" class="btn btn-success btn-sm fw-bold rounded-pill px-3" onclick="confirmarReanudar(this.form)">
                                <i class="fas fa-play me-1"></i> Reanudar
                            </button>
                        </form>
                    <?php else: ?>
                        <form method="POST" class="m-0">
                            <input type="hidden" name="nodo_clave" value="<?= htmlspecialchars($selClave) ?>">
                            <input type="hidden" name="ip_cliente" value="<?= htmlspecialchars($ip_actual) ?>">
                            <input type="hidden" name="nombre_cliente" value="<?= htmlspecialchars($cliente_info['nombre']) ?>">
                            <button type="button" class="btn btn-warning btn-sm fw-bold text-dark rounded-pill px-3" onclick="confirmarPausa(this.form)">
                                <i class="fas fa-pause me-1"></i> Cortar
                            </button>
                        </form>
                    <?php endif; ?>

                    <a href="residencial.php?nodo=<?= urlencode($selClave) ?>" class="btn btn-outline-light btn-sm rounded-pill px-3 fw-bold">
                        <i class="fas fa-arrow-left me-1"></i> Volver
                    </a>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr class="text-secondary small text-uppercase">
                            <th class="ps-4">Fecha Aportación</th>
                            <th>Aportación Solidaria</th>
                            <th>Próximo Ciclo</th>
                            <th>Consumo (Mes)</th>
                            <th class="text-end pe-4">Comprobante</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($historial as $pago): ?>
                        <tr>
                            <td class="ps-4 font-monospace"><i class="far fa-calendar-alt text-secondary me-2"></i><?= htmlspecialchars($pago['fecha_pago']) ?></td>
                            <td>
                                <div class="fw-bold text-success">$<?= number_format((float)$pago['monto_pagado'], 2) ?></div>
                                <?php
                                    $mP = max(1, (int)($pago['meses_pagados'] ?? 1));
                                    $dP = (float)($pago['descuento'] ?? 0);
                                    $eP = (float)($pago['aportacion_extra'] ?? 0);
                                ?>
                                <?php if ($mP > 1): ?>
                                    <span class="badge bg-info text-dark" style="font-size:10px;"><?= $mP ?> meses</span>
                                <?php endif; ?>
                                <?php if ($dP > 0): ?>
                                    <span class="badge bg-danger bg-opacity-75" style="font-size:10px;">Desc. -$<?= number_format($dP, 2) ?></span>
                                <?php endif; ?>
                                <?php if ($eP > 0): ?>
                                    <span class="badge bg-success bg-opacity-75" style="font-size:10px;">Extra +$<?= number_format($eP, 2) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="font-monospace"><i class="fas fa-clock text-warning me-2"></i><?= htmlspecialchars($pago['proximo_cobro']) ?></td>
                            <td>
                                <span class="badge bg-secondary bg-opacity-50 border border-secondary rounded-pill px-3 py-2 font-monospace">
                                    <i class="fas fa-cloud-download-alt text-info me-1"></i><?= $pago['consumo_subida_gb'] ?> GB / <?= $pago['consumo_bajada_gb'] ?> GB
                                </span>
                            </td>
                            <td class="text-end pe-4">
                                <div class="d-inline-flex gap-2">
                                    <a href="comprobante_detallado.php?id_pago=<?= (int)$pago['id'] ?>" target="_blank" class="btn btn-info text-dark btn-sm rounded-pill fw-bold px-3" title="Comprobante formal con logos, desglose e historial">
                                        <i class="fas fa-file-invoice-dollar me-1"></i> Detallado
                                    </a>
                                    <a href="recibo.php?id_pago=<?= (int)$pago['id'] ?>" target="_blank" class="btn btn-outline-secondary btn-sm rounded-pill fw-bold px-3" title="Ticket térmico compacto">
                                        <i class="fas fa-receipt me-1"></i> Ticket
                                    </a>
                                    <button type="button" data-id-pago="<?= (int)$pago['id'] ?>" data-email="<?= htmlspecialchars((string)($cliente_seleccionado['email'] ?? $cliente['email'] ?? $pago['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" onclick="seleccionarYEnviarNota(this)" class="btn btn-outline-info btn-sm rounded-pill fw-bold px-3" title="Elegir Nota Simple o Nota Detallada (PDF) y enviar por correo"><i class="fas fa-paper-plane me-1"></i> Reenviar Nota</button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($historial)): ?>
                            <tr><td colspan="5" class="text-center text-secondary py-5"><i class="fas fa-folder-open fs-3 mb-2 d-block"></i>No hay aportaciones registradas para este compañero.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <?php
    // ================= VISTA 1: PANEL PRINCIPAL RESIDENCIAL =================
    else:
        $clientes_db = $pdo->query("SELECT * FROM clientes ORDER BY nombre ASC")->fetchAll();
        $nombres_registrados = array_column($clientes_db, 'nombre');
        $fechas_cobro = [];
        foreach ($pdo->query("SELECT cliente_id, MAX(proximo_cobro) AS proximo FROM historial_pagos GROUP BY cliente_id")->fetchAll() as $row) {
            $fechas_cobro[$row['cliente_id']] = $row['proximo'];
        }
    ?>
        <div class="row g-4">
            <!-- Columna Izquierda: Importar Antena desde Simple Queues -->
            <div class="col-lg-4">
                <div class="noc-card h-100 overflow-hidden">
                    <div class="noc-card-header p-3">
                        <h5 class="mb-0 fw-bold text-info"><i class="fas fa-user-plus me-2"></i>Agregar Integrante</h5>
                    </div>
                    <div class="p-4">
                        <form method="POST">
                            <input type="hidden" name="nodo_clave" value="<?= htmlspecialchars($selClave) ?>">
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-secondary small text-uppercase">
                                    <i class="fas fa-satellite-dish text-info me-1"></i> Seleccionar Antena (Simple Queue)
                                </label>
                                <select name="cliente_mk" class="form-select form-select-lg" required <?= $mk_conectado ? '' : 'disabled' ?>>
                                    <option value="">-- Selecciona un equipo --</option>
                                    <?php
                                    if (!empty($colas_mk)) {
                                        foreach ($colas_mk as $cola) {
                                            $qName = $cola['name'] ?? '';
                                            if ($qName === '' || strpos($qName, 'default') !== false) {
                                                continue;
                                            }
                                            if (in_array($qName, $nombres_registrados, true)) {
                                                continue;
                                            }
                                            $qTarget = explode('/', $cola['target'] ?? '')[0];
                                            echo '<option value="' . htmlspecialchars($qName) . '">' . htmlspecialchars($qName) . ($qTarget !== '' ? ' (' . htmlspecialchars($qTarget) . ')' : '') . '</option>';
                                        }
                                    }
                                    ?>
                                </select>
                                <?php if (!$mk_conectado): ?>
                                    <div class="form-text text-warning mt-2">
                                        <i class="fas fa-info-circle me-1"></i>Conecta el cable de red al puerto de administración del MikroTik para listar las antenas disponibles.
                                    </div>
                                <?php endif; ?>
                            </div>

                            <button type="submit" name="agregar_cliente" class="btn btn-info text-dark btn-lg w-100 fw-bold mt-2" <?= $mk_conectado ? '' : 'disabled' ?>>
                                <i class="fas fa-save me-2"></i> Registrar en Sistema
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Columna Derecha: Listado de Usuarios Activos y Aportaciones -->
            <div class="col-lg-8">
                <div class="noc-card h-100 overflow-hidden">
                    <div class="noc-card-header p-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h5 class="mb-0 fw-bold text-white"><i class="fas fa-users text-success me-2"></i>Usuarios Activos (<?= count($clientes_db) ?>)</h5>
                        <button type="button" class="btn btn-warning btn-sm fw-bold rounded-pill px-3 text-dark" data-bs-toggle="modal" data-bs-target="#modalAvisoGeneral">
                            <i class="fas fa-bullhorn me-1"></i> Aviso General
                        </button>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle m-0">
                            <thead>
                                <tr class="text-secondary small text-uppercase">
                                    <th class="ps-4">Usuario / Antena</th>
                                    <th>Próximo Ciclo</th>
                                    <th>Consumo Actual</th>
                                    <th class="pe-4 text-end">Aportación / Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($clientes_db as $cliente):
                                    $id         = (int)$cliente['id'];
                                    $nombre     = htmlspecialchars($cliente['nombre']);
                                    $ip_cliente = (string)$cliente['ip_asignada'];

                                    $noti_activas = (int)($cliente['notificaciones_activas'] ?? 1);
                                    $icono_bell   = ($noti_activas === 1)
                                        ? '<i class="fas fa-bell text-success ms-1" title="Notificaciones activadas"></i>'
                                        : '<i class="fas fa-bell-slash text-secondary ms-1" title="Notificaciones desactivadas"></i>';

                                    $consumo_texto = '0 KB / 0 KB';
                                    if (!empty($colas_mk)) {
                                        foreach ($colas_mk as $cola) {
                                            if (($cola['name'] ?? '') === $cliente['nombre']) {
                                                $bytes = explode('/', $cola['bytes'] ?? '0/0');
                                                $consumo_texto = formatBytesResidencial($bytes[0] ?? 0) . ' / ' . formatBytesResidencial($bytes[1] ?? 0);
                                                break;
                                            }
                                        }
                                    }

                                    $proximo_pago       = $fechas_cobro[$id] ?? 'Sin registro';
                                    $clase_fecha        = 'text-success fw-semibold';
                                    $badge_notificacion = '';

                                    if ($proximo_pago !== 'Sin registro') {
                                        $fecha_actual = new DateTime(date('Y-m-d'));
                                        $fecha_cobro  = new DateTime($proximo_pago);
                                        $dias         = (int)$fecha_actual->diff($fecha_cobro)->format('%r%a');

                                        if ($dias < 0) {
                                            $clase_fecha  = 'text-danger fw-bold';
                                            $dias_retraso = abs($dias);
                                            $txt_ret      = ($dias_retraso === 1) ? 'Retraso 1 día' : "Retraso {$dias_retraso} días";
                                            $badge_notificacion = "<span class='badge bg-danger rounded-pill ms-1' style='font-size:11px;'><i class='fas fa-exclamation-circle me-1'></i>{$txt_ret}</span>";
                                        } elseif ($dias <= 3) {
                                            $clase_fecha = 'text-warning fw-bold';
                                            if ($dias === 0) { $txt_av = 'Vence hoy'; }
                                            elseif ($dias === 1) { $txt_av = 'Falta 1 día'; }
                                            else { $txt_av = "Faltan {$dias} días"; }
                                            $badge_notificacion = "<span class='badge bg-warning text-dark rounded-pill ms-1' style='font-size:11px;'><i class='fas fa-clock me-1'></i>{$txt_av}</span>";
                                        }
                                    } else {
                                        $clase_fecha = 'text-secondary';
                                    }

                                    $es_pausado    = in_array($ip_cliente, $ips_pausadas, true);
                                    $badge_pausado = $es_pausado ? '<span class="badge bg-danger rounded-pill ms-1" style="font-size:11px;"><i class="fas fa-ban me-1"></i>CORTADO</span>' : '';
                                ?>
                                <tr class="<?= $es_pausado ? 'table-danger bg-opacity-10' : '' ?>">
                                    <td class="ps-4">
                                        <a href="?ver_cliente=<?= $id ?>&nodo=<?= urlencode($selClave) ?>" class="text-decoration-none fw-bold text-white d-block">
                                            <i class="fas fa-user-circle text-info me-1"></i> <?= $nombre ?>
                                            <?= $icono_bell ?> <?= $badge_pausado ?>
                                        </a>
                                        <small class="text-secondary font-monospace"><i class="fas fa-network-wired me-1"></i><?= htmlspecialchars($ip_cliente) ?></small>
                                    </td>
                                    <td class="<?= $clase_fecha ?> font-monospace small">
                                        <i class="far fa-calendar-alt me-1"></i><?= htmlspecialchars($proximo_pago) ?>
                                        <div><?= $badge_notificacion ?></div>
                                    </td>
                                    <td>
                                        <span class="badge bg-dark border border-secondary text-light font-monospace">
                                            <i class="fas fa-exchange-alt text-info me-1"></i><?= $consumo_texto ?>
                                        </span>
                                    </td>
                                    <td class="text-end align-middle">
    <div class="d-flex align-items-center justify-content-end gap-2" style="white-space: nowrap;">
        <button type="button"
                data-cliente-id="<?= $cli['id'] ?>"
                data-nombre="<?= htmlspecialchars((string)($cli['nombre'] ?? 'Integrante'), ENT_QUOTES, 'UTF-8') ?>"
                onclick="abrirModalAporte(this)"
                class="btn btn-success btn-sm rounded-pill fw-bold px-3 shadow-sm"
                style="background-color: #198754 !important; border-color: #198754 !important; color: #ffffff !important; white-space: nowrap; display: inline-flex; align-items: center; gap: 6px;"
                title="Registrar aportación, meses adelantados, descuento o nota">
            <i class="fas fa-plus-circle"></i>
            <span>Agregar Aporte</span>
        </button>
        <button type="button"
                data-cliente-id="<?= $cli['id'] ?>"
                data-nombre="<?= htmlspecialchars((string)($cli['nombre'] ?? 'Integrante'), ENT_QUOTES, 'UTF-8') ?>"
                onclick="confirmarEliminarUsuario(this)"
                class="btn btn-outline-danger btn-sm"
                style="border-color: #dc3545 !important; color: #ef4444 !important; display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; padding: 0;"
                title="Eliminar usuario">
            <i class="fas fa-trash-alt"></i>
        </button>
    </div>
</td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($clientes_db)): ?>
                                    <tr><td colspan="4" class="text-center text-secondary py-5"><i class="fas fa-users-slash fs-3 mb-2 d-block"></i>No hay usuarios residenciales registrados todavía.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Aviso General -->
        <div class="modal fade" id="modalAvisoGeneral" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content bg-dark border-secondary">
                    <div class="modal-header border-secondary">
                        <h5 class="modal-title fw-bold text-warning"><i class="fas fa-bullhorn me-2"></i>Enviar Aviso General</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                    <form method="POST">
                        <input type="hidden" name="nodo_clave" value="<?= htmlspecialchars($selClave) ?>">
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary">Asunto:</label>
                                <input type="text" name="asunto" class="form-control" placeholder="Ej. Corte de energía / Mantenimiento de Antenas" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary">Mensaje:</label>
                                <textarea name="mensaje" class="form-control" rows="4" placeholder="Escribe tu mensaje aquí..." required></textarea>
                            </div>
                            <div class="mb-2 fw-bold small text-secondary d-flex justify-content-between align-items-center">
                                <span>Seleccionar Destinatarios:</span>
                                <div class="form-check m-0">
                                    <input class="form-check-input" type="checkbox" id="selectAllDest" checked onchange="toggleAllDest(this)">
                                    <label class="form-check-label text-light" style="cursor:pointer;" for="selectAllDest">Marcar Todos</label>
                                </div>
                            </div>
                            <div class="border border-secondary rounded p-3 bg-black bg-opacity-25" style="max-height:160px; overflow-y:auto;">
                                <?php
                                $usuarios_aptos = array_filter($clientes_db, function ($c) {
                                    return !empty($c['email']) && (int)$c['notificaciones_activas'] === 1;
                                });
                                if (count($usuarios_aptos) > 0) {
                                    foreach ($usuarios_aptos as $u) {
                    echo '<div class="form-check mb-1">
                              <input class="form-check-input dest-checkbox" type="checkbox" name="destinatarios[]" value="' . htmlspecialchars($u['email']) . '" id="dest_' . (int)$u['id'] . '" checked>
                              <label class="form-check-label text-light" style="cursor:pointer;" for="dest_' . (int)$u['id'] . '">
                                  ' . htmlspecialchars($u['nombre']) . ' <small class="text-secondary">(' . htmlspecialchars($u['email']) . ')</small>
                              </label>
                          </div>';
                }
                                } else {
                                    echo '<div class="text-center text-secondary small py-2"><i class="fas fa-info-circle me-1"></i>No hay usuarios con correo registrado y notificaciones activas.</div>';
                                }
                                ?>
                            </div>
                        </div>
                        <div class="modal-footer border-secondary">
                            <input type="hidden" name="enviar_aviso_general" value="1">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" class="btn btn-warning text-dark fw-bold" onclick="mostrarCarga(this.form)"><i class="fas fa-paper-plane me-1"></i> Enviar Avisos</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Modal Logo de la Red Comunitaria -->
<div class="modal fade" id="modalLogoRed" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content bg-dark border-secondary">
            <div class="modal-header border-secondary">
                <h5 class="modal-title fw-bold text-success"><i class="fas fa-image me-2"></i>Logotipo de la Red Comunitaria</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="nodo_clave" value="<?= htmlspecialchars($selClave) ?>">
                <div class="modal-body">
                    <p class="small text-secondary">Este logotipo aparecerá en el encabezado izquierdo del <strong>Comprobante Detallado</strong> junto al nombre del nodo y al logotipo de <strong>XOOCH</strong></p>
                    <?php if (!empty($logoRedActual) && file_exists(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $logoRedActual))): ?>
                        <div class="text-center p-3 mb-3 bg-white rounded">
                            <img src="<?= htmlspecialchars($logoRedActual) ?>?v=<?= time() ?>" alt="Logo actual" style="max-height: 90px; max-width: 100%;">
                        </div>
                    <?php endif; ?>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Seleccionar imagen (PNG, JPG o WEBP)</label>
                        <input type="file" name="archivo_logo_red" class="form-control" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp" required>
                    </div>
                </div>
                <div class="modal-footer border-secondary justify-content-between">
                    <div>
                        <?php if (!empty($logoRedActual)): ?>
                            <button type="submit" name="quitar_logo_red" value="1" formnovalidate class="btn btn-outline-danger btn-sm">Quitar Logo</button>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cerrar</button>
                        <button type="submit" name="guardar_logo_red" value="1" class="btn btn-success fw-bold">Guardar Logo</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Configuración SMTP Portátil -->
<div class="modal fade" id="modalSmtpConfig" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content bg-dark border-secondary">
            <div class="modal-header border-secondary">
                <h5 class="modal-title fw-bold text-info"><i class="fas fa-envelope-open-text me-2"></i>Correo SMTP para Recibos y Avisos</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="nodo_clave" value="<?= htmlspecialchars($selClave) ?>">
                <div class="modal-body">
                    <p class="small text-secondary">Opcional: configura una cuenta Gmail con contraseña de aplicación para enviar comprobantes y avisos cuando tengas salida a internet.</p>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Nombre Remitente</label>
                        <input type="text" name="smtp_from" class="form-control" value="<?= htmlspecialchars($smtpFromActual) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Correo Remitente (Gmail)</label>
                        <input type="email" name="smtp_user" class="form-control" value="<?= htmlspecialchars($smtpUserActual) ?>" placeholder="comunidad@gmail.com">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Contraseña de Aplicación (dejar vacío para conservar)</label>
                        <input type="password" name="smtp_pass" class="form-control" placeholder="•••• •••• •••• ••••">
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <input type="hidden" name="guardar_smtp" value="1">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cerrar</button>
                    <button type="submit" class="btn btn-info text-dark fw-bold">Guardar SMTP</button>
                </div>
            </form>
        </div>
    </div>
</div>

        </div><!-- /.rama-content-body -->
    </div><!-- /.rama-main-area -->
</div><!-- /.rama-app-shell -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>


<?php if ($alerta !== null): ?>
<script>
Swal.fire({
    icon: '<?= $alerta["icono"] ?>',
    title: '<?= $alerta["titulo"] ?>',
    html: '<?= $alerta["texto"] ?>',
    confirmButtonColor: '<?= ($alerta["icono"] === "error" ? "#d33" : "#0ea5e9") ?>'
});
</script>
<?php endif; ?>


</body>
</html>
?>
<script src="js/residencial_modales.js?v=20261208_085510"></script>
