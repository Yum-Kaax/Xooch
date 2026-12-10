<?php
@ini_set('pcre.jit', '0');
@ini_set('default_socket_timeout', '4');
error_reporting(0);
ini_set('display_errors', 0);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
require_once 'conexion.php';
require 'seguridad.php';
$usuario_actual = $_SESSION['rama_user'] ?? $_SESSION['usuario'] ?? 'Administrador';

require_once 'motor_fichas.php';
require_once 'mikrotik_api_v7.php';

function asegurarSesionActiva() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
}

function redirigirConFlash($alerta = null, $params_get = []) {
    asegurarSesionActiva();
    if ($alerta !== null) {
        $_SESSION['rama_flash_alerta'] = $alerta;
    }
    @session_write_close();
    $destino = 'fichas.php';
    if (!empty($params_get)) {
        $destino .= '?' . http_build_query($params_get);
    }
    header('Location: ' . $destino);
    exit;
}

function normalizarUtf8MikroTik($str) {
    $str = trim((string)$str, "\0\r\n");
    if ($str === '') return '';
    if (!mb_check_encoding($str, 'UTF-8')) {
        $str = @mb_convert_encoding($str, 'UTF-8', 'Windows-1252');
    }
    return $str;
}

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS config_local (clave TEXT PRIMARY KEY, valor TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tokens_usados (token TEXT PRIMARY KEY, creado_en TEXT)");
    $pdo->exec("DELETE FROM tokens_usados WHERE creado_en < datetime('now', '-2 days')");

    $colsA = $pdo->query("PRAGMA table_info(ajustes)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('nombre_red', $colsA, true)) {
        $pdo->exec("ALTER TABLE ajustes ADD COLUMN nombre_red TEXT DEFAULT ''");
    }

    $colsF = $pdo->query("PRAGMA table_info(fichas_hotspot)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!empty($colsF)) {
        if (!in_array('lote', $colsF, true)) {
            $pdo->exec("ALTER TABLE fichas_hotspot ADD COLUMN lote TEXT DEFAULT ''");
        }
        if (!in_array('fecha_creacion', $colsF, true)) {
            $pdo->exec("ALTER TABLE fichas_hotspot ADD COLUMN fecha_creacion TEXT");
        }
        if (!in_array('fecha_activacion', $colsF, true)) {
            $pdo->exec("ALTER TABLE fichas_hotspot ADD COLUMN fecha_activacion TEXT");
        }
    }
} catch (Throwable $e) {}

function conectarMikroTikRapido($ip, $port, $user, $pass) {
    $API = new RamaRouterOSv7();
    $API->timeout = 4;
    if (!$API->connect($ip, $user, $pass, $port)) {
        return ['ok' => false, 'api' => null, 'error' => $API->lastError ?: "Sin enlace con {$ip}:{$port}"];
    }
    return ['ok' => true, 'api' => $API, 'error' => ''];
}

function extraerMensajeTrap($res) {
    if (!is_array($res) || !isset($res['!trap'])) return '';
    $trap = $res['!trap'];
    if (is_array($trap)) {
        foreach ($trap as $item) {
            if (is_array($item) && !empty($item['message'])) {
                return normalizarUtf8MikroTik($item['message']);
            }
        }
    }
    return 'RouterOS rechazó la operación.';
}

function obtenerPerfilesMikroTikYGuardarCache($pdo, $mk_ip, $mk_port, $mk_user, $mk_pass) {
    if (trim((string)$mk_ip) === '' || trim((string)$mk_user) === '') {
        return ['ok' => false, 'perfiles' => [], 'error' => 'No hay un router MikroTik configurado.'];
    }
    $conn = conectarMikroTikRapido($mk_ip, $mk_port, $mk_user, $mk_pass);
    if (!$conn['ok']) {
        return ['ok' => false, 'perfiles' => [], 'error' => $conn['error']];
    }
    $API = $conn['api'];
    $perfiles = [];
    $raw_profiles = $API->comm('/ip/hotspot/user/profile/print');
    $API->disconnect();

    if (is_array($raw_profiles)) {
        if (isset($raw_profiles['!trap'])) {
            return ['ok' => false, 'perfiles' => [], 'error' => extraerMensajeTrap($raw_profiles)];
        }
        foreach ($raw_profiles as $p) {
            if (!is_array($p) || !isset($p['name'])) continue;
            $nombre_p = normalizarUtf8MikroTik($p['name']);
            $lower_p  = strtolower(trim($nombre_p));
            if ($lower_p !== '' && $lower_p !== 'default' && $lower_p !== 'default-encryption') {
                $perfiles[] = $nombre_p;
            }
        }
    }

    $perfiles = array_values(array_unique($perfiles));

    if (!empty($perfiles)) {
        try {
            $json_perfiles = json_encode($perfiles, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json_perfiles !== false) {
                $st = $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES ('mikrotik_perfiles_cache', :v)
                                     ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor");
                $st->execute([':v' => $json_perfiles]);
            }
        } catch (Throwable $e) {}
    }

    return [
        'ok'       => true,
        'perfiles' => $perfiles,
        'error'    => empty($perfiles) ? 'RouterOS respondió sin perfiles adicionales a default.' : ''
    ];
}

$estados_disponibles_sql = "('disponible', 'activa', 'activo', 'sin_usar', 'sin usar', 'nueva', 'pendiente', 'libre')";
$estados_vendidas_sql    = "('vendida', 'vendido', 'usada', 'usado', 'utilizada', 'consumida', 'inactiva')";

$cfg = $pdo->query("SELECT * FROM ajustes WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$nombre_red = trim((string)($cfg['nombre_red'] ?? '')) ?: 'XOOCH';
$simbolo    = $cfg['simbolo'] ?? '$';
$moneda     = $cfg['moneda'] ?? 'MXN';
$mk_ip      = trim((string)($cfg['mikrotik_ip'] ?? ''));
$mk_user    = trim((string)($cfg['mikrotik_user'] ?? ''));
$mk_pass    = (string)(rama_descifrar($cfg['mikrotik_pass']) ?? '');
$mk_port    = (int)($cfg['mikrotik_port'] ?? 8728);
$ip_hotspot = trim((string)($cfg['hotspot_ip'] ?? ''));

if (isset($_GET['ajax_perfiles'])) {
    @session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $res_p = obtenerPerfilesMikroTikYGuardarCache($pdo, $mk_ip, $mk_port, $mk_user, $mk_pass);
    echo json_encode($res_p, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (isset($_GET['ajax_estado'])) {
    @session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $st_a = ['disponibles' => 0, 'caja_fichas' => 0, 'caja_dinero' => 0];
    try {
        $q_a = $pdo->query("SELECT
            COALESCE(SUM(CASE WHEN LOWER(estado) IN $estados_disponibles_sql THEN 1 ELSE 0 END), 0) AS disponibles,
            COALESCE(SUM(CASE WHEN LOWER(estado) IN $estados_vendidas_sql THEN 1 ELSE 0 END), 0) AS caja_fichas,
            COALESCE(SUM(CASE WHEN LOWER(estado) IN $estados_vendidas_sql THEN precio ELSE 0 END), 0) AS caja_dinero
            FROM fichas_hotspot");
        if ($q_a) $st_a = $q_a->fetch(PDO::FETCH_ASSOC) ?: $st_a;
    } catch (Throwable $e) {}
    echo json_encode([
        'disponibles' => number_format((int)$st_a['disponibles']),
        'caja_fichas' => number_format((int)$st_a['caja_fichas']),
        'caja_dinero' => $simbolo . number_format((float)$st_a['caja_dinero'], 2)
    ]);
    exit;
}

asegurarSesionActiva();
$alerta = null;
if (!empty($_SESSION['rama_flash_alerta'])) {
    $alerta = $_SESSION['rama_flash_alerta'];
    unset($_SESSION['rama_flash_alerta']);
} else {
    $cierre_auto_info = $GLOBALS['rama_cierre_auto_resultado'] ?? ['ejecutado' => false];
    if (!empty($cierre_auto_info['ejecutado'])) {
        $alerta = [
            'icono'  => 'info',
            'titulo' => 'Cierre Mensual Automático Realizado',
            'texto'  => 'El sistema cerró automáticamente el periodo <b>' . htmlspecialchars($cierre_auto_info['periodo']) . '</b> con <b>' . (int)$cierre_auto_info['fichas'] . ' fichas</b> ($' . number_format((float)$cierre_auto_info['total'], 2) . ').'
        ];
    }
}

if (isset($_POST['asignar_tarifa_rapida'])) {
    $perfil_asignar = trim((string)($_POST['perfil_tarifa'] ?? ''), "\0\r\n");
    $precio_asignar = (string)(float)($_POST['precio_tarifa'] ?? 0);
    $color_asignar  = trim($_POST['color_tarifa'] ?? '#0284c7');

    if ($perfil_asignar !== '' && (float)$precio_asignar > 0) {
        $diseno_tmp = cargarDisenoFicha($pdo);
        $reglas_act = normalizarReglasTarifas($diseno_tmp['reglas_color'] ?? '');
        $reglas_act[$precio_asignar] = [
            'tipo'  => $perfil_asignar,
            'color' => $color_asignar
        ];
        $upd_r = $pdo->prepare("UPDATE plantillas_fichas SET reglas_color = :r WHERE id = 1");
        $upd_r->execute([':r' => json_encode($reglas_act, JSON_UNESCAPED_UNICODE)]);
        redirigirConFlash(['icono' => 'success', 'titulo' => 'Tarifa Asignada', 'texto' => 'El perfil <b>' . htmlspecialchars($perfil_asignar) . '</b> quedó configurado a <b>' . htmlspecialchars($simbolo . $precio_asignar) . '</b>.']);
    }
    redirigirConFlash();
}

$diseno = cargarDisenoFicha($pdo);

function generarPinSeguro($longitud = 4) {
    $caracteres = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $max = strlen($caracteres) - 1;
    $pin = '';
    for ($i = 0; $i < $longitud; $i++) {
        $pin .= $caracteres[random_int(0, $max)];
    }
    return $pin;
}

$lote_para_imprimir = trim($_GET['imprimir_lote'] ?? '');
$auto_print = isset($_GET['autoprint']);

if (isset($_GET['sincronizar'])) {
    @set_time_limit(30);
    $conn = conectarMikroTikRapido($mk_ip, $mk_port, $mk_user, $mk_pass);
    if (!$conn['ok']) {
        redirigirConFlash([
            'icono'  => 'error',
            'titulo' => 'Error de Enlace RouterOS',
            'texto'  => htmlspecialchars($conn['error'])
        ]);
    }

    $API = $conn['api'];
    $nuevas_sincronizadas = 0;
    $depuradas_mk = 0;
    $usuarios_usados = [];
    $usuarios_en_router = [];
    $ids_deshabilitados_mk = [];
    $perfiles_sync = [];

    $raw_profiles = $API->comm('/ip/hotspot/user/profile/print');
    if (is_array($raw_profiles)) {
        foreach ($raw_profiles as $p) {
            if (!is_array($p) || !isset($p['name'])) continue;
            $nombre_p = normalizarUtf8MikroTik($p['name']);
            $lower_p  = strtolower(trim($nombre_p));
            if ($lower_p !== '' && $lower_p !== 'default' && $lower_p !== 'default-encryption') {
                $perfiles_sync[] = $nombre_p;
            }
        }
        $perfiles_sync = array_values(array_unique($perfiles_sync));
        if (!empty($perfiles_sync)) {
            $st_cp = $pdo->prepare("INSERT INTO config_local (clave, valor) VALUES ('mikrotik_perfiles_cache', :v)
                                    ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor");
            $st_cp->execute([':v' => json_encode($perfiles_sync, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        }
    }

    $raw_active = $API->comm('/ip/hotspot/active/print');
    if (is_array($raw_active)) {
        foreach ($raw_active as $act_mk) {
            if (!is_array($act_mk)) continue;
            $u_act = trim($act_mk['user'] ?? '');
            if ($u_act !== '') $usuarios_usados[$u_act] = true;
        }
    }

    $raw_users = $API->comm('/ip/hotspot/user/print');
    if (is_array($raw_users)) {
        foreach ($raw_users as $u_mk) {
            if (!is_array($u_mk)) continue;
            $uname = trim($u_mk['name'] ?? '');
            if ($uname === '' || $uname === 'default-trial') continue;
            $usuarios_en_router[$uname] = true;
            $uptime   = trim($u_mk['uptime'] ?? '0s');
            $comment  = trim($u_mk['comment'] ?? '');
            $disabled = strtolower(trim((string)($u_mk['disabled'] ?? 'false')));
            $bytes_i  = (int)($u_mk['bytes-in'] ?? 0);
            $bytes_o  = (int)($u_mk['bytes-out'] ?? 0);

            $esta_deshabilitada = ($disabled === 'true' || $disabled === 'yes');
            $tiene_uptime = ($uptime !== '' && $uptime !== '0s' && $uptime !== '00:00:00');
            $tiene_bytes  = ($bytes_i > 0 || $bytes_o > 0);
            $comentario_activado = ($comment !== '' && stripos($comment, 'LOTE-') !== 0);

            if ($esta_deshabilitada || $tiene_uptime || $tiene_bytes || $comentario_activado) {
                $usuarios_usados[$uname] = true;
            }
            if ($esta_deshabilitada && !empty($u_mk['.id'])) {
                $ids_deshabilitados_mk[] = $u_mk['.id'];
            }
        }

        $st_disp_db = $pdo->query("SELECT usuario FROM fichas_hotspot WHERE LOWER(estado) IN $estados_disponibles_sql");
        if ($st_disp_db) {
            foreach ($st_disp_db->fetchAll(PDO::FETCH_COLUMN) as $u_db) {
                $u_db_clean = trim((string)$u_db);
                if ($u_db_clean !== '' && !isset($usuarios_en_router[$u_db_clean])) {
                    $usuarios_usados[$u_db_clean] = true;
                }
            }
        }
    }

    if (!empty($usuarios_usados)) {
        $ahora_sync = date('Y-m-d H:i:s');
        $st_upd_uso = $pdo->prepare("UPDATE fichas_hotspot SET estado = 'vendida', fecha_activacion = COALESCE(fecha_activacion, :fa) WHERE usuario = :u AND LOWER(estado) IN $estados_disponibles_sql");
        foreach (array_keys($usuarios_usados) as $u_usado) {
            $st_upd_uso->execute([':fa' => $ahora_sync, ':u' => $u_usado]);
            $nuevas_sincronizadas += $st_upd_uso->rowCount();
        }
    }

    foreach ($ids_deshabilitados_mk as $id_mk_del) {
        $API->comm('/ip/hotspot/user/remove', ['.id' => $id_mk_del]);
        $depuradas_mk++;
    }
    $API->disconnect();

    $cnt_p = count($perfiles_sync);
    if ($nuevas_sincronizadas > 0 || $depuradas_mk > 0) {
        $detalles_sync = [];
        if ($nuevas_sincronizadas > 0) $detalles_sync[] = "<b>{$nuevas_sincronizadas} ficha(s)</b> contabilizadas en caja";
        if ($depuradas_mk > 0) $detalles_sync[] = "<b>{$depuradas_mk} ficha(s) expiradas</b> depuradas de RouterOS";
        redirigirConFlash(['icono' => 'success', 'titulo' => 'Telemetría Sincronizada', 'texto' => implode(' y ', $detalles_sync) . " ({$cnt_p} perfiles cargados)."]);
    } else {
        redirigirConFlash(['icono' => 'info', 'titulo' => 'Estado Sincronizado', 'texto' => "Se sincronizaron <b>{$cnt_p} perfiles</b> desde RouterOS."]);
    }
}

$mk_online_inicial = false;
$mk_error_inicial  = '';
$perfiles_mikrotik = [];

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $mk_ip !== '') {
    $res_live = obtenerPerfilesMikroTikYGuardarCache($pdo, $mk_ip, $mk_port, $mk_user, $mk_pass);
    if ($res_live['ok']) {
        $mk_online_inicial = true;
        $perfiles_mikrotik = $res_live['perfiles'];
        if (empty($perfiles_mikrotik)) {
            $mk_error_inicial = $res_live['error'];
        }
    } else {
        $mk_error_inicial = $res_live['error'];
    }
}

if (empty($perfiles_mikrotik) && $mk_ip !== '') {
    try {
        $raw_cache_p = $pdo->query("SELECT valor FROM config_local WHERE clave = 'mikrotik_perfiles_cache'")->fetchColumn();
        if ($raw_cache_p) {
            $dec_p = json_decode($raw_cache_p, true);
            if (is_array($dec_p) && !empty($dec_p)) {
                $perfiles_mikrotik = $dec_p;
            }
        }
    } catch (Throwable $e) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['generar_fichas']) || isset($_POST['accion_generar_lote']))) {
    @set_time_limit(60);

    $token_recibido = trim((string)($_POST['form_token'] ?? ''));
    if ($token_recibido !== '') {
        $st_tk = $pdo->prepare("INSERT OR IGNORE INTO tokens_usados (token, creado_en) VALUES (:t, datetime('now'))");
        $st_tk->execute([':t' => $token_recibido]);
        if ($st_tk->rowCount() === 0) {
            redirigirConFlash();
        }
    }

    $perfil   = trim((string)($_POST['perfil'] ?? ''), "\0\r\n");
    $longitud = max(4, min(10, (int)($_POST['longitud'] ?? 4)));
    $cantidad = max(1, min(500, (int)($_POST['cantidad'] ?? 28)));

    $tarifa_detectada = obtenerTarifaPorPerfil($diseno, $perfil);
    $precio = (float)$tarifa_detectada['precio'];

    if ($perfil === '') {
        redirigirConFlash(['icono' => 'error', 'titulo' => 'Perfil requerido', 'texto' => 'Enlaza primero un router MikroTik en Nodos antes de generar fichas.']);
    } elseif ($precio <= 0) {
        redirigirConFlash(['icono' => 'warning', 'titulo' => 'Perfil sin tarifa', 'texto' => 'El perfil <b>' . htmlspecialchars($perfil) . '</b> no tiene precio configurado.']);
    }

    $conn = conectarMikroTikRapido($mk_ip, $mk_port, $mk_user, $mk_pass);
    if (!$conn['ok']) {
        redirigirConFlash(['icono' => 'error', 'titulo' => 'RouterOS Sin Enlace', 'texto' => htmlspecialchars($conn['error'])]);
    }

    $lote_id = 'LOTE-' . date('Ymd-His');
    $creadas = 0;
    $usuarios_ocupados = [];
    $API = $conn['api'];

    try {
        $st_exist = $pdo->query("SELECT usuario FROM fichas_hotspot");
        if ($st_exist) {
            foreach ($st_exist->fetchAll(PDO::FETCH_COLUMN) as $ex_u) {
                $usuarios_ocupados[strtoupper(trim((string)$ex_u))] = true;
            }
        }

        $mk_exist = $API->comm('/ip/hotspot/user/print', ['.proplist' => 'name']);
        if (is_array($mk_exist)) {
            foreach ($mk_exist as $mu) {
                if (is_array($mu) && !empty($mu['name'])) {
                    $usuarios_ocupados[strtoupper(trim((string)$mu['name']))] = true;
                }
            }
        }

        $stmt_ins = $pdo->prepare("INSERT INTO fichas_hotspot (lote, usuario, clave, perfil, precio, estado, fecha_creacion)
                                   VALUES (:lote, :u, :p, :perfil, :precio, 'disponible', :fc)");

        $perfil_envio = $perfil;
        $pdo->beginTransaction();
        $ahora_fc = date('Y-m-d H:i:s');
        for ($i = 0; $i < $cantidad; $i++) {
            do {
                $usuario_pin = generarPinSeguro($longitud);
            } while (isset($usuarios_ocupados[$usuario_pin]));
            $usuarios_ocupados[$usuario_pin] = true;

            do {
                $clave_pin = generarPinSeguro($longitud);
            } while ($clave_pin === $usuario_pin);

            $res_add = $API->comm('/ip/hotspot/user/add', [
                'name'     => $usuario_pin,
                'password' => $clave_pin,
                'profile'  => $perfil_envio,
                'comment'  => $lote_id
            ]);

            if (is_array($res_add) && isset($res_add['!trap']) && $i === 0 && preg_match('/[^\x20-\x7E]/', $perfil)) {
                $perfil_win1252 = @mb_convert_encoding($perfil, 'Windows-1252', 'UTF-8');
                if ($perfil_win1252 && $perfil_win1252 !== $perfil_envio) {
                    $res_retry = $API->comm('/ip/hotspot/user/add', [
                        'name'     => $usuario_pin,
                        'password' => $clave_pin,
                        'profile'  => $perfil_win1252,
                        'comment'  => $lote_id
                    ]);
                    if (!is_array($res_retry) || !isset($res_retry['!trap'])) {
                        $perfil_envio = $perfil_win1252;
                        $res_add = $res_retry;
                    }
                }
            }

            if (is_array($res_add) && isset($res_add['!trap'])) {
                $err_mk = extraerMensajeTrap($res_add);
                throw new RuntimeException("Perfil '{$perfil}' -> {$err_mk}");
            }

            $stmt_ins->execute([
                ':lote'   => $lote_id,
                ':u'      => $usuario_pin,
                ':p'      => $clave_pin,
                ':perfil' => $perfil,
                ':precio' => $precio,
                ':fc'     => $ahora_fc
            ]);
            $creadas++;
        }
        $pdo->commit();
        $API->disconnect();

        redirigirConFlash([
            'icono'  => 'success',
            'titulo' => 'Lote Provisionado',
            'texto'  => "Se inyectaron <b>{$creadas} credenciales</b> en el perfil <b>" . htmlspecialchars($perfil) . "</b> ({$simbolo}{$precio} {$moneda} c/u)."
        ], ['imprimir_lote' => $lote_id]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($API) @$API->disconnect();
        redirigirConFlash(['icono' => 'error', 'titulo' => 'Error al Provisionar Lote', 'texto' => htmlspecialchars($e->getMessage())]);
    }
}

if (isset($_POST['realizar_cierre_caja'])) {
    try {
        $st_vendidas = $pdo->query("SELECT perfil, COUNT(*) AS cant, COALESCE(SUM(precio), 0) AS subtotal
                                    FROM fichas_hotspot
                                    WHERE LOWER(estado) IN $estados_vendidas_sql
                                    GROUP BY perfil");
        $resumen_perfiles = $st_vendidas ? $st_vendidas->fetchAll(PDO::FETCH_ASSOC) : [];

        if (empty($resumen_perfiles)) {
            redirigirConFlash(['icono' => 'info', 'titulo' => 'Sin registros pendientes', 'texto' => 'No hay fichas consumidas pendientes de corte en caja.']);
        } else {
            $total_fichas_corte = 0;
            $total_dinero_corte = 0.0;
            $partes_detalle = [];

            foreach ($resumen_perfiles as $rp) {
                $c = (int)$rp['cant'];
                $s = (float)$rp['subtotal'];
                $total_fichas_corte += $c;
                $total_dinero_corte += $s;
                $partes_detalle[] = $rp['perfil'] . ': ' . $c . ' (' . $simbolo . number_format($s, 2) . ')';
            }

            $detalle_texto = '[Cierre Manual] ' . implode(' | ', $partes_detalle);
            $pdo->prepare("INSERT INTO historial_cajas (mes_anio, fecha_cierre, total_fichas, total_ingresos, detalle_fichas, usuario_cierre)
                           VALUES (:ma, :fecha, :cant, :total, :detalle, :usr)")
                ->execute([
                    ':ma'      => date('m/Y'),
                    ':fecha'   => date('Y-m-d H:i:s'),
                    ':cant'    => $total_fichas_corte,
                    ':total'   => $total_dinero_corte,
                    ':detalle' => $detalle_texto,
                    ':usr'     => $usuario_actual
                ]);
            $pdo->exec("UPDATE fichas_hotspot SET estado = 'archivada' WHERE LOWER(estado) IN $estados_vendidas_sql");

            redirigirConFlash([
                'icono'  => 'success',
                'titulo' => 'Corte de Caja Registrado',
                'texto'  => "Se archivaron <b>{$total_fichas_corte} fichas</b> por <b>{$simbolo}" . number_format($total_dinero_corte, 2) . " {$moneda}</b>."
            ]);
        }
    } catch (Throwable $e) {
        redirigirConFlash(['icono' => 'error', 'titulo' => 'Error en Cierre', 'texto' => htmlspecialchars($e->getMessage())]);
    }
}

$expr_lote = "COALESCE(NULLIF(lote, ''), 'HIST-' || strftime('%Y%m%d-%H%M', fecha_creacion))";

if (isset($_POST['eliminar_lote'])) {
    $lote_del = trim($_POST['lote_id'] ?? '');
    if ($lote_del !== '') {
        $st_u_del = $pdo->prepare("SELECT usuario FROM fichas_hotspot WHERE $expr_lote = :lote");
        $st_u_del->execute([':lote' => $lote_del]);
        $usuarios_del_lote = $st_u_del ? array_flip($st_u_del->fetchAll(PDO::FETCH_COLUMN)) : [];

        $conn = conectarMikroTikRapido($mk_ip, $mk_port, $mk_user, $mk_pass);
        if ($conn['ok']) {
            $API = $conn['api'];
            $usuarios_mk = $API->comm('/ip/hotspot/user/print');
            if (is_array($usuarios_mk)) {
                foreach ($usuarios_mk as $umk) {
                    if (!is_array($umk)) continue;
                    $mk_name = trim($umk['name'] ?? '');
                    $mk_comm = trim($umk['comment'] ?? '');
                    if (!empty($umk['.id']) && ($mk_comm === $lote_del || isset($usuarios_del_lote[$mk_name]))) {
                        $API->comm('/ip/hotspot/user/remove', ['.id' => $umk['.id']]);
                    }
                }
            }
            $API->disconnect();
        }
        $del = $pdo->prepare("DELETE FROM fichas_hotspot WHERE $expr_lote = :lote");
        $del->execute([':lote' => $lote_del]);
        redirigirConFlash(['icono' => 'info', 'titulo' => 'Lote Purgado', 'texto' => 'Se eliminó el lote <b>' . htmlspecialchars($lote_del) . '</b>.']);
    }
    redirigirConFlash();
}

$form_token_actual = bin2hex(random_bytes(16));
@session_write_close();

$stats = ['disponibles' => 0, 'caja_fichas' => 0, 'caja_dinero' => 0];
try {
    $st_m = $pdo->query("SELECT
        COALESCE(SUM(CASE WHEN LOWER(estado) IN $estados_disponibles_sql THEN 1 ELSE 0 END), 0) AS disponibles,
        COALESCE(SUM(CASE WHEN LOWER(estado) IN $estados_vendidas_sql THEN 1 ELSE 0 END), 0) AS caja_fichas,
        COALESCE(SUM(CASE WHEN LOWER(estado) IN $estados_vendidas_sql THEN precio ELSE 0 END), 0) AS caja_dinero
        FROM fichas_hotspot");
    if ($st_m) $stats = $st_m->fetch(PDO::FETCH_ASSOC) ?: $stats;
} catch (Throwable $e) {}

$lotes_recientes = [];
try {
    $sql_lotes = "SELECT
                    $expr_lote AS lote,
                    MAX(perfil) AS perfil,
                    COUNT(*) AS cantidad,
                    SUM(CASE WHEN LOWER(estado) IN $estados_disponibles_sql THEN 1 ELSE 0 END) AS disponibles,
                    MAX(precio) AS precio,
                    SUM(precio) AS total,
                    MAX(fecha_creacion) AS fecha
                  FROM fichas_hotspot
                  GROUP BY $expr_lote
                  ORDER BY MAX(id) DESC
                  LIMIT 30";
    $st_lotes = $pdo->query($sql_lotes);
    if ($st_lotes) $lotes_recientes = $st_lotes->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$historial_cajas = [];
try {
    $st_hc = $pdo->query("SELECT id, fecha_cierre, total_fichas, total_ingresos, detalle_fichas, usuario_cierre
                          FROM historial_cajas
                          ORDER BY id DESC
                          LIMIT 20");
    if ($st_hc) $historial_cajas = $st_hc->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$fichas_lote_activo = [];
if ($lote_para_imprimir !== '') {
    $st_f = $pdo->prepare("SELECT usuario AS user, clave AS pass, perfil, precio
                           FROM fichas_hotspot
                           WHERE $expr_lote = :lote
                           ORDER BY id ASC");
    $st_f->execute([':lote' => $lote_para_imprimir]);
    $fichas_lote_activo = $st_f->fetchAll(PDO::FETCH_ASSOC);
}

$mapa_tarifas_js = [];
foreach (normalizarReglasTarifas($diseno['reglas_color']) as $p_key => $info_t) {
    if ($p_key === 'default') continue;
    $clave_norm = normalizarClavePerfil($info_t['tipo']);
    $item_tarifa = [
        'precio' => (float)$p_key,
        'tipo'   => $info_t['tipo'],
        'color'  => $info_t['color']
    ];
    $mapa_tarifas_js[$clave_norm] = $item_tarifa;
    $mapa_tarifas_js[rtrim($clave_norm, 's')] = $item_tarifa;
}

$proximo_cierre_txt = date('t/m/Y') . ' 23:59';
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH · <?= htmlspecialchars($nombre_red) ?></title>
    <link href="assets/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
    <script src="assets/bootstrap.bundle.min.js" defer></script>
    <script src="assets/sweetalert2.all.min.js" defer></script>
    <script src="assets/qrcode.min.js" defer></script>
    <style>
        :root {
            --noc-bg: #f1f5f9;
            --noc-grid: rgba(15, 23, 42, 0.06);
            --noc-card: #ffffff;
            --noc-border: #cbd5e1;
            --noc-header: #0f172a;
        }
        [data-bs-theme="dark"] {
            --noc-bg: #070b14;
            --noc-grid: rgba(56, 189, 248, 0.08);
            --noc-card: #0f172a;
            --noc-border: #1e293b;
            --noc-header: #0b1120;
        }
        body {
            background-color: var(--noc-bg);
            background-image: radial-gradient(var(--noc-grid) 1px, transparent 1px);
            background-size: 20px 20px;
            transition: background-color 0.2s ease, color 0.2s ease;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .noc-navbar { background: #0b1120; border-bottom: 1px solid #1e293b; }
        .noc-card {
            background-color: var(--noc-card);
            border: 1px solid var(--noc-border);
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(2, 6, 23, 0.06);
        }
        .noc-card-header {
            background-color: var(--noc-header);
            color: #f8fafc;
            border-bottom: 1px solid #1e293b;
            border-radius: 7px 7px 0 0;
        }
        .kpi-node {
            background-color: var(--noc-card);
            border: 1px solid var(--noc-border);
            border-radius: 8px;
            padding: 14px 18px;
        }
        .kpi-cyan { border-left: 3px solid #0284c7; }
        .kpi-emerald { border-left: 3px solid #10b981; }
        .kpi-amber { border-left: 3px solid #f59e0b; }
        .status-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: #64748b;
        }
        .status-online { background-color: #10b981; box-shadow: 0 0 8px #10b981; }
        .status-offline { background-color: #ef4444; box-shadow: 0 0 8px #ef4444; }
        .btn-tech { border-radius: 6px; font-weight: 600; letter-spacing: 0.2px; }
        .noc-footer {
            margin-top: auto;
            border-top: 1px solid var(--noc-border);
            background-color: var(--noc-card);
        }
        #area-impresion-lote { position: fixed; left: -9999px; top: 0; width: 210mm; }
        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            .no-print, .swal2-container, .modal, .modal-backdrop { display: none !important; }
            @page { margin: 4mm; size: letter portrait; }
            body { background: #fff !important; background-image: none !important; margin: 0; padding: 0; }
            #area-impresion-lote {
                position: static !important; left: auto !important; width: 100% !important;
                display: flex !important; flex-wrap: wrap !important; justify-content: flex-start !important;
                align-items: flex-start !important; gap: 2px !important;
            }
            #area-impresion-lote > div, #area-impresion-lote table { page-break-inside: avoid; break-inside: avoid; }
        }
    </style>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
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

    <?php $extraNavbarControls = '<button type="button" id="btnToggleTema" class="btn btn-outline-secondary btn-sm btn-tech text-light" title="Cambiar esquema de color" onclick="alternarTema()">
                    <i class="fas fa-moon" id="iconoTema"></i>
                </button>'; include 'sidebar_rama.php'; ?>

    <div class="container-fluid px-4 mb-4 no-print">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <div>
                <h4 class="fw-bold mb-0"><?= htmlspecialchars($nombre_red) ?></h4>
                <small class="text-body-secondary font-monospace">Gestión de lotes, caja y telemetría · RouterOS API</small>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <a href="fichas.php?sincronizar=1" id="btnActualizarConteo" class="btn btn-primary btn-sm btn-tech px-3 py-2" style="background:#0284c7; border-color:#0284c7;" onclick="animarBotonActualizar(this)">
                    <i class="fas fa-sync-alt me-1" id="iconoActualizar"></i> Sincronizar Telemetría
                </a>
                <a href="routers.php" class="btn btn-dark btn-sm btn-tech px-3 py-2 border border-secondary d-flex align-items-center gap-2" title="Configurar nodo">
                    <span class="status-dot <?= $mk_online_inicial ? 'status-online' : 'status-offline' ?>" id="dotEstadoMk"></span>
                    <span class="font-monospace"><?= ($mk_ip !== '') ? htmlspecialchars($mk_ip) . ':' . (int)$mk_port : 'Sin MikroTik enlazado' ?></span>
                </a>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <div class="col-12 col-md-4">
                <div class="kpi-node kpi-emerald d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-body-secondary text-uppercase fw-semibold" style="font-size:0.75rem; letter-spacing:0.5px;">Tokens Disponibles</div>
                        <div class="fs-4 fw-bold font-monospace text-success" id="kpiDisponibles"><?= number_format((int)$stats['disponibles']) ?></div>
                    </div>
                    <i class="fas fa-ticket-alt fa-lg text-success opacity-75"></i>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="kpi-node kpi-cyan d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-body-secondary text-uppercase fw-semibold" style="font-size:0.75rem; letter-spacing:0.5px;">Fichas Activadas (Ciclo)</div>
                        <div class="fs-4 fw-bold font-monospace text-info" id="kpiVendidas"><?= number_format((int)$stats['caja_fichas']) ?></div>
                    </div>
                    <i class="fas fa-satellite-dish fa-lg text-info opacity-75"></i>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="kpi-node kpi-amber d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-body-secondary text-uppercase fw-semibold" style="font-size:0.75rem; letter-spacing:0.5px;">Recaudación en Caja (<?= htmlspecialchars($moneda) ?>)</div>
                        <div class="fs-4 fw-bold font-monospace text-warning" id="kpiCajaDinero"><?= htmlspecialchars($simbolo) . number_format((float)$stats['caja_dinero'], 2) ?></div>
                    </div>
                    <i class="fas fa-coins fa-lg text-warning opacity-75"></i>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-4 d-flex flex-column gap-4">
                <div class="noc-card overflow-hidden">
                    <div class="noc-card-header px-3 py-2 d-flex align-items-center justify-content-between">
                        <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-microchip text-info me-2"></i>Provisionar Lote Hotspot</span>
                        <span class="badge bg-info bg-opacity-10 text-info font-monospace border border-info border-opacity-25" id="badgeCantPerfiles"><?= count($perfiles_mikrotik) ?> perfiles</span>
                    </div>
                    <div class="p-3 p-md-4">
                        <form method="POST" id="formGenerarLote" onsubmit="return bloquearEnvioDuplicado()">
                            <input type="hidden" name="form_token" value="<?= htmlspecialchars($form_token_actual) ?>">
                            <input type="hidden" name="accion_generar_lote" value="1">
                            <div class="mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label class="form-label fw-semibold small text-uppercase text-body-secondary mb-0">Perfil MikroTik (Hotspot)</label>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none font-monospace" style="font-size:0.75rem;" onclick="cargarPerfilesMikroTik(true)" title="Recargar perfiles desde RouterOS">
                                        <i class="fas fa-sync-alt" id="icSyncPerfiles"></i> Recargar MikroTik
                                    </button>
                                </div>
                                <select name="perfil" id="selectPerfilVenta" class="form-select font-monospace fw-semibold" style="border-radius:6px;" required onchange="guardarPerfilSeleccionado(); actualizarTarifaDetectada();">
                                    <?php if (empty($perfiles_mikrotik)): ?>
                                        <option value="">-- Enlaza un MikroTik en Nodos --</option>
                                    <?php else: ?>
                                        <?php foreach ($perfiles_mikrotik as $perf): ?>
                                            <option value="<?= htmlspecialchars($perf) ?>"><?= htmlspecialchars($perf) ?></option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                                <div id="avisoPerfilesMk" class="small text-danger font-monospace mt-1 <?= $mk_error_inicial !== '' ? '' : 'd-none' ?>"><?= htmlspecialchars($mk_error_inicial) ?></div>

                                <div class="mt-2 d-flex align-items-center justify-content-between px-3 py-2 border bg-body-tertiary" style="border-radius:6px;">
                                    <span class="small text-body-secondary">Tarifa vinculada:</span>
                                    <span id="badgeTarifaAuto" class="badge font-monospace px-2 py-1">Detectando...</span>
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-6">
                                    <label class="form-label fw-semibold small text-uppercase text-body-secondary">Longitud PIN</label>
                                    <select name="longitud" class="form-select font-monospace fw-semibold" style="border-radius:6px;">
                                        <option value="4" selected>4 chars</option>
                                        <option value="5">5 chars</option>
                                        <option value="6">6 chars</option>
                                        <option value="8">8 chars</option>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold small text-uppercase text-body-secondary">Cantidad</label>
                                    <input type="number" name="cantidad" id="inputCantidadFichas" class="form-control font-monospace fw-bold text-center" style="border-radius:6px;" value="28" min="1" max="500" step="1" oninput="actualizarInfoHojas()" required>
                                    <div class="form-text text-center font-monospace mt-1" style="font-size:0.72rem;" id="textoInfoHojas">1 hoja Carta (28/hoja)</div>
                                </div>
                            </div>

                            <div class="d-grid">
                                <button type="submit" name="generar_fichas" id="btnGenerarLote" class="btn btn-primary btn-tech py-2 fw-bold" style="background:#0284c7; border-color:#0284c7;">
                                    <i class="fas fa-bolt me-2"></i> Generar e Imprimir Lote
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="noc-card overflow-hidden">
                    <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-database text-success me-2"></i>Corte de Caja Mensual</span>
                        <span class="badge bg-success bg-opacity-10 text-success font-monospace border border-success border-opacity-25">CRON AUTO</span>
                    </div>
                    <div class="p-3 p-md-4">
                        <div class="p-2 px-3 small mb-3 border border-success border-opacity-25 bg-success bg-opacity-10" style="border-radius:6px;">
                            <i class="fas fa-shield-alt text-success me-1"></i>
                            <strong>Respaldo ante cortes eléctricos:</strong> Contabiliza fichas activadas y purga de RouterOS las expiradas (<code>disabled=yes</code>). Cierre programado: <span class="font-monospace fw-bold"><?= $proximo_cierre_txt ?></span>.
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-body-secondary small">Fichas consumidas:</span>
                            <span class="fw-bold font-monospace fs-5" id="cajaFichasResumen"><?= (int)$stats['caja_fichas'] ?></span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-3 pb-3 border-bottom">
                            <span class="text-body-secondary small">Monto acumulado:</span>
                            <span class="fw-bold font-monospace fs-4 text-success" id="cajaDineroResumen"><?= htmlspecialchars($simbolo) . number_format((float)$stats['caja_dinero'], 2) . ' ' . htmlspecialchars($moneda) ?></span>
                        </div>
                        <form method="POST" onsubmit="return confirmarCorteManual(event, this);">
                            <input type="hidden" name="realizar_cierre_caja" value="1">
                            <div class="d-grid">
                                <button type="submit" class="btn btn-outline-success btn-tech btn-sm py-2" <?= ((int)$stats['caja_fichas'] <= 0) ? 'disabled' : '' ?>>
                                    <i class="fas fa-check-double me-1"></i> Ejecutar Corte Manual
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-8 d-flex flex-column gap-4">
                <div class="noc-card overflow-hidden">
                    <div class="px-3 py-2 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-layer-group text-info me-2"></i>Registro de Lotes Provisionados</span>
                        <div class="d-flex gap-2">
                            <input type="text" id="filtroLotes" class="form-control form-control-sm font-monospace" style="border-radius:6px;" placeholder="Filtrar lote/perfil..." oninput="filtrarTablaLotes()">
                            <a href="diseno_fichas.php" class="btn btn-outline-secondary btn-sm btn-tech px-3 text-nowrap">
                                <i class="fas fa-tags me-1"></i> Tarifas
                            </a>
                        </div>
                    </div>
                    <div class="table-responsive" style="max-height: 410px;">
                        <table class="table table-hover align-middle mb-0 small" id="tablaLotes">
                            <thead class="sticky-top bg-body-tertiary text-uppercase" style="font-size:0.75rem;">
                                <tr>
                                    <th class="ps-3">ID Lote</th>
                                    <th>Perfil</th>
                                    <th class="text-center">Total / Disp.</th>
                                    <th class="text-end">Unitario</th>
                                    <th class="text-end">Subtotal</th>
                                    <th>Timestamp</th>
                                    <th class="text-end pe-3">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($lotes_recientes)): ?>
                                    <tr>
                                        <td colspan="7" class="text-center py-5 text-body-secondary font-monospace">
                                            Sin lotes registrados en base de datos local.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($lotes_recientes as $lt): ?>
                                        <?php
                                            $tarifa_lt = obtenerTarifaPorPerfil($diseno, $lt['perfil']);
                                            $precio_u = ($lt['precio'] > 0) ? (float)$lt['precio'] : $tarifa_lt['precio'];
                                            $total_lt = $precio_u * (int)$lt['cantidad'];
                                        ?>
                                        <tr class="<?= ($lote_para_imprimir === $lt['lote']) ? 'table-active' : '' ?>">
                                            <td class="ps-3 fw-bold font-monospace"><?= htmlspecialchars($lt['lote']) ?></td>
                                            <td>
                                                <span class="badge font-monospace text-white" style="background-color: <?= htmlspecialchars($tarifa_lt['color']) ?>; border-radius:4px;">
                                                    <?= htmlspecialchars($lt['perfil']) ?>
                                                </span>
                                            </td>
                                            <td class="text-center font-monospace fw-bold">
                                                <?= (int)$lt['cantidad'] ?>
                                                <span class="badge bg-success bg-opacity-10 text-success ms-1" title="Disponibles"><?= (int)$lt['disponibles'] ?></span>
                                            </td>
                                            <td class="text-end font-monospace"><?= htmlspecialchars($simbolo) . number_format($precio_u, 2) ?></td>
                                            <td class="text-end font-monospace fw-bold text-success"><?= htmlspecialchars($simbolo) . number_format($total_lt, 2) ?></td>
                                            <td class="font-monospace text-body-secondary" style="font-size:0.78rem;"><?= htmlspecialchars($lt['fecha'] ?? '') ?></td>
                                            <td class="text-end pe-3">
                                                <div class="d-inline-flex gap-1">
                                                    <a href="fichas.php?imprimir_lote=<?= urlencode($lt['lote']) ?>&autoprint=1" class="btn btn-dark btn-sm btn-tech px-2" title="Imprimir lote">
                                                        <i class="fas fa-print me-1"></i> Imprimir
                                                    </a>
                                                    <form method="POST" class="d-inline m-0" onsubmit="return confirmarPurgarLote(event, this, '<?= htmlspecialchars($lt['lote'], ENT_QUOTES) ?>', '<?= htmlspecialchars($lt['perfil'], ENT_QUOTES) ?>', <?= (int)$lt['cantidad'] ?>);">
                                                        <input type="hidden" name="eliminar_lote" value="1">
                                                        <input type="hidden" name="lote_id" value="<?= htmlspecialchars($lt['lote']) ?>">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm btn-tech" title="Eliminar lote">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="noc-card overflow-hidden">
                    <div class="px-3 py-2 border-bottom d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-uppercase" style="letter-spacing:0.6px;"><i class="fas fa-file-invoice-dollar text-success me-2"></i>Bitácora de Cortes de Caja</span>
                        <span class="badge bg-secondary font-monospace"><?= count($historial_cajas) ?></span>
                    </div>
                    <div class="table-responsive" style="max-height: 300px;">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="sticky-top bg-body-tertiary text-uppercase" style="font-size:0.75rem;">
                                <tr>
                                    <th class="ps-3">#</th>
                                    <th>Fecha Corte</th>
                                    <th class="text-center">Tokens</th>
                                    <th>Desglose por Perfil</th>
                                    <th class="text-end pe-3">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($historial_cajas)): ?>
                                    <tr>
                                        <td colspan="5" class="text-center py-4 text-body-secondary font-monospace">
                                            Sin cortes de caja registrados.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($historial_cajas as $hc): ?>
                                        <tr>
                                            <td class="ps-3 font-monospace text-body-secondary">#<?= (int)$hc['id'] ?></td>
                                            <td class="font-monospace"><?= htmlspecialchars($hc['fecha_cierre'] ?? '') ?></td>
                                            <td class="text-center font-monospace fw-bold"><?= (int)$hc['total_fichas'] ?></td>
                                            <td class="text-body-secondary"><?= htmlspecialchars($hc['detalle_fichas'] ?? 'Sin desglose') ?></td>
                                            <td class="text-end pe-3 font-monospace fw-bold text-success"><?= htmlspecialchars($simbolo) . number_format((float)$hc['total_ingresos'], 2) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <footer class="noc-footer py-3 px-4 no-print">
        <div class="container-fluid d-flex flex-wrap justify-content-between align-items-center gap-2 small text-body-secondary">
            <div>
                <strong class="font-monospace">XOOCH</strong> · Administración de fichas para redes comunitarias
            </div>
            <div>
                Creado por el <strong>Colectivo Yum Kaax</strong> · Pensado para las redes comunitarias y la autonomía · <span class="text-info">Software Libre</span>
            </div>
        </div>
    </footer>

    <!-- MODAL ASIGNAR TARIFA RÁPIDA A UN PERFIL -->
    <div class="modal fade no-print" id="modalAsignarTarifa" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content border-secondary" style="border-radius: 10px;">
                <div class="modal-header bg-dark text-white border-secondary">
                    <h6 class="modal-title fw-bold font-monospace"><i class="fas fa-tag text-info me-2"></i>Asignar Tarifa</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Perfil RouterOS</label>
                            <input type="text" name="perfil_tarifa" id="inputPerfilTarifaRapida" class="form-control font-monospace fw-bold" readonly>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Precio (<?= htmlspecialchars($simbolo) ?> <?= htmlspecialchars($moneda) ?>)</label>
                            <input type="number" step="0.01" min="1" name="precio_tarifa" class="form-control font-monospace fw-bold" placeholder="Ej. 10" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold">Color Identificador</label>
                            <input type="color" name="color_tarifa" class="form-control form-control-color w-100" value="#0284c7">
                        </div>
                    </div>
                    <div class="modal-footer border-top-0 pt-0 px-4 pb-4">
                        <button type="submit" name="asignar_tarifa_rapida" class="btn btn-primary btn-tech w-100" style="background:#0284c7; border-color:#0284c7;">Guardar Tarifa</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ÁREA OCULTA DE IMPRESIÓN DEL LOTE -->
    <div id="area-impresion-lote">
        <?php foreach ($fichas_lote_activo as $idx => $f_item): ?>
            <?= renderizarFichaHTML($diseno, $f_item, ['moneda' => $moneda, 'simbolo' => $simbolo], $ip_hotspot, $idx) ?>
        <?php endforeach; ?>
    </div>

    <script>
        const FICHAS_POR_HOJA = 28;
        const tarifasPorPerfil = <?= json_encode($mapa_tarifas_js, JSON_UNESCAPED_UNICODE) ?>;
        const simboloMoneda = <?= json_encode($simbolo) ?>;
        const codigoMoneda = <?= json_encode($moneda) ?>;
        const hotspotIp = <?= json_encode($ip_hotspot) ?>;
        const fichasParaImprimir = <?= json_encode($fichas_lote_activo, JSON_UNESCAPED_UNICODE) ?>;
        const ejecutarAutoPrint = <?= json_encode($auto_print && !empty($fichas_lote_activo)) ?>;

        function animarBotonActualizar(btn) {
            const ic = document.getElementById('iconoActualizar');
            if (ic) ic.classList.add('fa-spin');
            btn.style.pointerEvents = 'none';
            btn.style.opacity = '0.8';
        }

        let envioEnProgreso = false;
        function bloquearEnvioDuplicado() {
            if (envioEnProgreso) return false;
            envioEnProgreso = true;
            const btn = document.getElementById('btnGenerarLote');
            if (btn) {
                btn.style.pointerEvents = 'none';
                btn.style.opacity = '0.7';
                btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i> Provisionando...';
            }
            return true;
        }

        function actualizarInfoHojas() {
            const inp = document.getElementById('inputCantidadFichas');
            const lbl = document.getElementById('textoInfoHojas');
            if (!inp || !lbl) return;
            const cant = Math.max(1, parseInt(inp.value, 10) || 1);
            const hojas = Math.ceil(cant / FICHAS_POR_HOJA);
            lbl.textContent = (hojas === 1)
                ? `1 hoja Carta (${FICHAS_POR_HOJA}/hoja)`
                : `${hojas} hojas Carta (${FICHAS_POR_HOJA} c/u)`;
        }

        function aplicarTemaGuardado() {
            const tema = localStorage.getItem('rama_theme') || 'light';
            document.documentElement.setAttribute('data-bs-theme', tema);
            const icono = document.getElementById('iconoTema');
            if (icono) icono.className = (tema === 'dark') ? 'fas fa-sun' : 'fas fa-moon';
        }

        function alternarTema() {
            const actual = document.documentElement.getAttribute('data-bs-theme') || 'light';
            const nuevo = (actual === 'dark') ? 'light' : 'dark';
            localStorage.setItem('rama_theme', nuevo);
            aplicarTemaGuardado();
        }

        function normalizarClaveJS(texto) {
            return String(texto || '')
                .toLowerCase()
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .replace(/[^a-z0-9]/g, '');
        }

        function guardarPerfilSeleccionado() {
            const sel = document.getElementById('selectPerfilVenta');
            if (sel && sel.value) {
                localStorage.setItem('rama_ultimo_perfil', sel.value);
            }
        }

        function restaurarPerfilSeleccionado() {
            const sel = document.getElementById('selectPerfilVenta');
            const guardado = localStorage.getItem('rama_ultimo_perfil');
            if (!sel || !guardado) return;
            for (let i = 0; i < sel.options.length; i++) {
                if (sel.options[i].value === guardado) {
                    sel.selectedIndex = i;
                    break;
                }
            }
        }

        function abrirModalTarifaRapida(perfil) {
            const inp = document.getElementById('inputPerfilTarifaRapida');
            if (inp) inp.value = perfil;
            const modalEl = document.getElementById('modalAsignarTarifa');
            if (modalEl && typeof bootstrap !== 'undefined') {
                new bootstrap.Modal(modalEl).show();
            }
        }

        function actualizarTarifaDetectada() {
            const sel = document.getElementById('selectPerfilVenta');
            const badge = document.getElementById('badgeTarifaAuto');
            const btn = document.getElementById('btnGenerarLote');
            if (!sel || !badge) return;

            const perfilActual = sel.value;
            if (!perfilActual) {
                badge.style.backgroundColor = '#475569';
                badge.textContent = 'Sin nodo MikroTik';
                if (btn) btn.disabled = true;
                return;
            }

            const clave = normalizarClaveJS(perfilActual);
            const info = tarifasPorPerfil[clave] || tarifasPorPerfil[clave.replace(/s$/, '')];

            if (info && info.precio > 0) {
                badge.style.backgroundColor = info.color;
                badge.textContent = `${simboloMoneda}${info.precio} ${codigoMoneda} · ${info.tipo}`;
                if (btn) btn.disabled = false;
            } else {
                badge.style.backgroundColor = '#dc2626';
                badge.innerHTML = `Sin tarifa · <a href="javascript:void(0)" onclick="abrirModalTarifaRapida('${perfilActual.replace(/'/g, "\\'")}')" class="text-white text-decoration-underline">Asignar</a>`;
                if (btn) btn.disabled = true;
            }
        }

        function cargarPerfilesMikroTik(manual = false) {
            const ic = document.getElementById('icSyncPerfiles');
            const dot = document.getElementById('dotEstadoMk');
            const sel = document.getElementById('selectPerfilVenta');
            const aviso = document.getElementById('avisoPerfilesMk');
            const badgeCant = document.getElementById('badgeCantPerfiles');
            if (ic && manual) ic.classList.add('fa-spin');

            fetch('fichas.php?ajax_perfiles=1', { cache: 'no-store' })
                .then(r => r.ok ? r.json() : null)
                .then(data => {
                    if (ic) ic.classList.remove('fa-spin');
                    if (!data) return;
                    if (dot) {
                        dot.className = 'status-dot ' + (data.ok ? 'status-online' : 'status-offline');
                    }
                    if (data.ok && Array.isArray(data.perfiles) && data.perfiles.length > 0 && sel) {
                        if (aviso) aviso.classList.add('d-none');
                        if (badgeCant) badgeCant.textContent = `${data.perfiles.length} perfiles`;
                        const seleccionadoPrevio = sel.value || localStorage.getItem('rama_ultimo_perfil');
                        sel.innerHTML = '';
                        data.perfiles.forEach(nombrePerfil => {
                            const opt = document.createElement('option');
                            opt.value = nombrePerfil;
                            opt.textContent = nombrePerfil;
                            if (nombrePerfil === seleccionadoPrevio) opt.selected = true;
                            sel.appendChild(opt);
                        });
                        actualizarTarifaDetectada();
                        if (manual && typeof Swal !== 'undefined') {
                            Swal.fire({
                                toast: true,
                                position: 'top-end',
                                icon: 'success',
                                title: `${data.perfiles.length} perfiles cargados de MikroTik`,
                                showConfirmButton: false,
                                timer: 2500
                            });
                        }
                    } else if (aviso && manual) {
                        aviso.textContent = data.error || 'No se pudieron leer los perfiles de RouterOS.';
                        aviso.classList.remove('d-none');
                    }
                })
                .catch(() => {
                    if (ic) ic.classList.remove('fa-spin');
                    if (dot) dot.className = 'status-dot status-offline';
                });
        }

        function confirmarPurgarLote(e, form, loteId, perfil, cantidad) {
            e.preventDefault();
            if (typeof Swal === 'undefined') {
                if (confirm('¿Purgar el lote ' + loteId + ' de SQLite y RouterOS?')) form.submit();
                return false;
            }
            const esOscuro = document.documentElement.getAttribute('data-bs-theme') === 'dark';
            Swal.fire({
                icon: 'warning',
                title: '¿Purgar Lote de Fichas?',
                html: `<div class="small text-start p-3 rounded border ${esOscuro ? 'bg-dark border-secondary text-light' : 'bg-light'}">
                        <div class="mb-1"><strong>Lote:</strong> <span class="font-monospace text-danger fw-bold">${loteId}</span></div>
                        <div class="mb-1"><strong>Perfil:</strong> <span class="font-monospace">${perfil}</span> (${cantidad} fichas)</div>
                        <div class="text-body-secondary mt-2" style="font-size:0.82rem;">Se eliminarán las credenciales tanto de la base local SQLite como del MikroTik conectado.</div>
                       </div>`,
                background: esOscuro ? '#0f172a' : '#ffffff',
                color: esOscuro ? '#f8fafc' : '#0f172a',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#475569',
                confirmButtonText: '<i class="fas fa-trash-alt me-1"></i> Sí, purgar lote',
                cancelButtonText: 'Cancelar',
                reverseButtons: true
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        title: 'Purgando lote...',
                        text: 'Eliminando credenciales en SQLite y RouterOS',
                        background: esOscuro ? '#0f172a' : '#ffffff',
                        color: esOscuro ? '#f8fafc' : '#0f172a',
                        allowOutsideClick: false,
                        allowEscapeKey: false,
                        didOpen: () => { Swal.showLoading(); }
                    });
                    form.submit();
                }
            });
            return false;
        }

        function confirmarCorteManual(e, form) {
            e.preventDefault();
            if (typeof Swal === 'undefined') {
                if (confirm('¿Deseas adelantar un corte manual ahora?')) form.submit();
                return false;
            }
            const esOscuro = document.documentElement.getAttribute('data-bs-theme') === 'dark';
            Swal.fire({
                icon: 'question',
                title: '¿Adelantar Corte de Caja?',
                html: '<div class="small">El cierre ya es automático a fin de mes. Si continúas, las fichas activadas actuales se archivarán en la bitácora y el ciclo volverá a cero.</div>',
                background: esOscuro ? '#0f172a' : '#ffffff',
                color: esOscuro ? '#f8fafc' : '#0f172a',
                showCancelButton: true,
                confirmButtonColor: '#10b981',
                cancelButtonColor: '#475569',
                confirmButtonText: '<i class="fas fa-check-double me-1"></i> Ejecutar Corte',
                cancelButtonText: 'Cancelar',
                reverseButtons: true
            }).then((result) => {
                if (result.isConfirmed) {
                    form.submit();
                }
            });
            return false;
        }

        function filtrarTablaLotes() {
            const q = document.getElementById('filtroLotes').value.toLowerCase();
            document.querySelectorAll('#tablaLotes tbody tr').forEach(tr => {
                tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
        }

        function renderizarQRsLote() {
            if (!Array.isArray(fichasParaImprimir) || fichasParaImprimir.length === 0) return;
            fichasParaImprimir.forEach((f, idx) => {
                const el = document.getElementById('qr-' + idx);
                if (el && typeof QRCode !== 'undefined') {
                    el.innerHTML = '';
                    new QRCode(el, {
                        text: `http://${hotspotIp}/login?username=${encodeURIComponent(f.user)}&password=${encodeURIComponent(f.pass)}`,
                        width: 46,
                        height: 46,
                        colorDark: "#000000",
                        colorLight: "#ffffff",
                        correctLevel: QRCode.CorrectLevel.L
                    });
                }
            });
        }

        setInterval(() => {
            fetch('fichas.php?ajax_estado=1', { cache: 'no-store' })
                .then(r => r.ok ? r.json() : null)
                .then(data => {
                    if (!data) return;
                    const elDisp = document.getElementById('kpiDisponibles');
                    const elVend = document.getElementById('kpiVendidas');
                    const elDin  = document.getElementById('kpiCajaDinero');
                    const elCajF = document.getElementById('cajaFichasResumen');
                    const elCajD = document.getElementById('cajaDineroResumen');
                    if (elDisp) elDisp.textContent = data.disponibles;
                    if (elVend) elVend.textContent = data.caja_fichas;
                    if (elDin)  elDin.textContent  = data.caja_dinero;
                    if (elCajF) elCajF.textContent = data.caja_fichas;
                    if (elCajD) elCajD.textContent = `${data.caja_dinero} ${codigoMoneda}`;
                })
                .catch(() => {});
        }, 30000);

        document.addEventListener('DOMContentLoaded', function() {
            aplicarTemaGuardado();
            restaurarPerfilSeleccionado();
            actualizarTarifaDetectada();
            actualizarInfoHojas();
            renderizarQRsLote();

            if (ejecutarAutoPrint) {
                if (window.history.replaceState) {
                    window.history.replaceState(null, null, window.location.pathname);
                }
                setTimeout(() => {
                    window.print();
                }, 350);
            }

            <?php if ($alerta): ?>
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: '<?= $alerta['icono'] ?>',
                    title: '<?= $alerta['titulo'] ?>',
                    html: '<?= $alerta['texto'] ?>',
                    confirmButtonColor: '#0284c7',
                    showCancelButton: <?= ($lote_para_imprimir !== '' && $alerta['icono'] === 'success') ? 'true' : 'false' ?>,
                    confirmButtonText: <?= ($lote_para_imprimir !== '' && $alerta['icono'] === 'success') ? "'<i class=\"fas fa-print me-1\"></i> Imprimir Lote Ahora'" : "'Aceptar'" ?>,
                    cancelButtonText: 'Cerrar'
                }).then((res) => {
                    if (window.history.replaceState && window.location.search.includes('imprimir_lote=')) {
                        window.history.replaceState(null, null, window.location.pathname);
                    }
                    if (res.isConfirmed && <?= ($lote_para_imprimir !== '' && $alerta['icono'] === 'success') ? 'true' : 'false' ?>) {
                        window.print();
                    }
                });
            }
            <?php endif; ?>
        });
    </script>

        </div><!-- /.rama-content-body -->
    </div><!-- /.rama-main-area -->
</div><!-- /.rama-app-shell -->
</body>
</html>