<?php
require_once 'conexion.php';

if (!class_exists('RamaRouterOSApi')) {
    class RamaRouterOSApi {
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
                        $this->error = $resp2['message'] ?? 'Autenticación rechazada por RouterOS.';
                        $this->disconnect();
                        return false;
                    }
                }
                return true;
            }

            $this->error = $resp['message'] ?? 'Usuario o contraseña API incorrectos.';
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
                $sentence[] = '=' . $k . '=' . $v;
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
                } elseif ($tag === '!done') {
                    break;
                } elseif ($tag === '!trap' || $tag === '!fatal') {
                    break;
                }
            }
            return $rows;
        }
    }
}

function rama_fmt_bytes(float $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return round($bytes, 2) . ' ' . $units[$i];
}

function rama_fmt_bps(float $bps): string {
    $units = ['bps', 'Kbps', 'Mbps', 'Gbps'];
    $i = 0;
    while ($bps >= 1000 && $i < count($units) - 1) {
        $bps /= 1000;
        $i++;
    }
    return round($bps, 2) . ' ' . $units[$i];
}

function rama_listar_nodos_telemetria(PDO $pdo): array {
    $lista = [];
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);

    if (in_array('nodos', $tables, true)) {
        $rows = $pdo->query("SELECT * FROM nodos ORDER BY id ASC")->fetchAll();
        foreach ($rows as $r) {
            $ip = trim((string)($r['ip'] ?? ($r['host'] ?? '')));
            if ($ip === '') {
                continue;
            }
            $lista[] = [
                'clave'  => 'nodo_' . $r['id'],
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

function rama_consultar_telemetria_nodo(array $nodo): array {
    $api = new RamaRouterOSApi();
    if (!$api->connect($nodo['ip'], $nodo['user'], $nodo['pass'], (int)$nodo['puerto'], 3)) {
        return [
            'online' => false,
            'error'  => $api->error
        ];
    }

    $resRaw   = $api->comm('/system/resource/print');
    $identRaw = $api->comm('/system/identity/print');
    $ifaces   = $api->comm('/interface/print');
    $activos  = $api->comm('/ip/hotspot/active/print');

    $wanIface = 'ether1';
    foreach ($ifaces as $if) {
        $c = strtolower((string)($if['comment'] ?? ''));
        if (strpos($c, 'wan') !== false || strpos($c, 'internet') !== false || strpos($c, 'starlink') !== false) {
            $wanIface = $if['name'] ?? 'ether1';
            break;
        }
    }

    $trafico = $api->comm('/interface/monitor-traffic', [
        'interface' => $wanIface,
        'once'      => ''
    ]);
    $api->disconnect();

    $res = $resRaw[0] ?? [];
    $totMem  = (float)($res['total-memory'] ?? 0);
    $freeMem = (float)($res['free-memory'] ?? 0);
    $usedMem = max(0, $totMem - $freeMem);
    $pctMem  = $totMem > 0 ? round(($usedMem / $totMem) * 100, 1) : 0;

    $puertos = [];
    foreach ($ifaces as $if) {
        $tipo = (string)($if['type'] ?? '');
        $nom  = (string)($if['name'] ?? '');
        if ($tipo === 'ether' || strpos($nom, 'ether') === 0 || strpos($nom, 'sfp') === 0) {
            $puertos[] = [
                'name'     => $nom,
                'running'  => (($if['running'] ?? 'false') === 'true'),
                'disabled' => (($if['disabled'] ?? 'false') === 'true'),
                'rx_bytes' => rama_fmt_bytes((float)($if['rx-byte'] ?? 0)),
                'tx_bytes' => rama_fmt_bytes((float)($if['tx-byte'] ?? 0)),
                'comment'  => (string)($if['comment'] ?? '')
            ];
        }
    }

    $clientes = [];
    foreach ($activos as $ac) {
        $clientes[] = [
            'user'      => (string)($ac['user'] ?? '-'),
            'address'   => (string)($ac['address'] ?? '-'),
            'mac'       => (string)($ac['mac-address'] ?? '-'),
            'uptime'    => (string)($ac['uptime'] ?? '-'),
            'time_left' => (string)($ac['session-time-left'] ?? 'Ilimitado'),
            'rx'        => rama_fmt_bytes((float)($ac['bytes-out'] ?? 0)),
            'tx'        => rama_fmt_bytes((float)($ac['bytes-in'] ?? 0)),
            'server'    => (string)($ac['server'] ?? '-')
        ];
    }

    $tr = $trafico[0] ?? [];
    return [
        'online'      => true,
        'timestamp'   => date('H:i:s'),
        'identity'    => (string)($identRaw[0]['name'] ?? $nodo['nombre']),
        'board'       => (string)($res['board-name'] ?? 'MikroTik RouterOS'),
        'version'     => (string)($res['version'] ?? '-'),
        'uptime'      => (string)($res['uptime'] ?? '-'),
        'cpu_load'    => (int)($res['cpu-load'] ?? 0),
        'mem_used'    => rama_fmt_bytes($usedMem),
        'mem_total'   => rama_fmt_bytes($totMem),
        'mem_pct'     => $pctMem,
        'wan_iface'   => $wanIface,
        'wan_rx_bps'  => rama_fmt_bps((float)($tr['rx-bits-per-second'] ?? 0)),
        'wan_tx_bps'  => rama_fmt_bps((float)($tr['tx-bits-per-second'] ?? 0)),
        'activos_cnt' => count($clientes),
        'puertos'     => $puertos,
        'clientes'    => $clientes
    ];
}

$nodos = rama_listar_nodos_telemetria($pdo);
$selClave = (string)($_GET['nodo'] ?? ($nodos[0]['clave'] ?? ''));
$nodoActual = null;
foreach ($nodos as $n) {
    if ($n['clave'] === $selClave) {
        $nodoActual = $n;
        break;
    }
}
if (!$nodoActual && !empty($nodos)) {
    $nodoActual = $nodos[0];
    $selClave = $nodoActual['clave'];
}

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$nodoActual) {
        echo json_encode(['online' => false, 'error' => 'No hay ningún router MikroTik registrado en Nodos o Config. Inicial.']);
        exit;
    }
    echo json_encode(rama_consultar_telemetria_nodo($nodoActual), JSON_UNESCAPED_UNICODE);
    exit;
}

$datos = $nodoActual ? rama_consultar_telemetria_nodo($nodoActual) : ['online' => false, 'error' => 'No hay ningún router MikroTik registrado en Nodos o Config. Inicial.'];
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>XOOCH | Telemetría RouterOS en Vivo</title>
    <link rel="icon" type="image/png" href="img/favicon_rama.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <style>
        body { background-color: #070d19; color: #e2e8f0; font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar-noc { background: #0b1324; border-bottom: 1px solid #1e293b; }
        .noc-card { background: #0d1629; border: 1px solid #1e293b; border-radius: 10px; }
        .noc-card-header { background: rgba(15, 23, 42, 0.65); border-bottom: 1px solid #1e293b; }
        .kpi-box { background: #0b1324; border: 1px solid #1e293b; border-radius: 10px; padding: 1rem; }
    </style>
</head>
<body>

<?php $extraNavbarControls = ''; include 'sidebar_rama.php'; ?>

<div class="container-fluid px-4 pb-5">

    <!-- Selector de Nodo y Control de Refresco -->
    <div class="noc-card p-3 mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <form method="GET" class="d-flex flex-wrap align-items-center gap-2">
            <label class="small text-secondary fw-bold mb-0"><i class="fas fa-router text-info me-1"></i>NODO MONITOREADO:</label>
            <select name="nodo" class="form-select form-select-sm" style="width:auto; min-width:240px;" onchange="this.form.submit()">
                <?php if (empty($nodos)): ?>
                    <option value="">Sin routers registrados</option>
                <?php else: ?>
                    <?php foreach ($nodos as $n): ?>
                        <option value="<?= htmlspecialchars($n['clave']) ?>" <?= $n['clave'] === $selClave ? 'selected' : '' ?>>
                            <?= htmlspecialchars($n['nombre']) ?> (<?= htmlspecialchars($n['ip']) ?>)
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
        </form>

        <div class="d-flex align-items-center gap-3 small font-monospace">
            <span id="badgeEstado">
                <?php if ($datos['online']): ?>
                    <span class="badge bg-success"><i class="fas fa-circle me-1"></i>EN LÍNEA · <?= htmlspecialchars($datos['timestamp']) ?></span>
                <?php else: ?>
                    <span class="badge bg-danger"><i class="fas fa-exclamation-triangle me-1"></i>SIN CONEXIÓN API</span>
                <?php endif; ?>
            </span>
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" id="chkAutoRefresh" checked>
                <label class="form-check-label text-secondary" for="chkAutoRefresh">Auto-actualizar (10s)</label>
            </div>
            <button type="button" id="btnRefrescarAhora" class="btn btn-outline-info btn-sm">
                <i class="fas fa-sync-alt me-1"></i>Actualizar
            </button>
        </div>
    </div>

    <div id="alertaError" class="alert alert-danger <?= $datos['online'] ? 'd-none' : '' ?>">
        <i class="fas fa-plug-circle-xmark me-2"></i><span id="txtError"><?= htmlspecialchars($datos['error'] ?? '') ?></span>
    </div>

    <div id="panelTelemetria" class="<?= $datos['online'] ? '' : 'd-none' ?>">
        <!-- Tarjetas KPI en vivo -->
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="kpi-box h-100">
                    <div class="small text-secondary text-uppercase font-monospace">Equipo MikroTik</div>
                    <div class="fs-5 fw-bold text-white mt-1" id="kpiBoard"><?= htmlspecialchars($datos['board'] ?? '-') ?></div>
                    <div class="small text-info font-monospace mt-1" id="kpiMeta">
                        RouterOS <?= htmlspecialchars($datos['version'] ?? '-') ?> · Uptime: <?= htmlspecialchars($datos['uptime'] ?? '-') ?>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="kpi-box h-100">
                    <div class="small text-secondary text-uppercase font-monospace">Tráfico Enlace WAN (<span id="kpiWanName"><?= htmlspecialchars($datos['wan_iface'] ?? 'ether1') ?></span>)</div>
                    <div class="fs-5 fw-bold text-success mt-1">
                        <i class="fas fa-arrow-down me-1"></i><span id="kpiRx"><?= htmlspecialchars($datos['wan_rx_bps'] ?? '0 bps') ?></span>
                    </div>
                    <div class="small text-warning font-monospace mt-1">
                        <i class="fas fa-arrow-up me-1"></i>Subida: <span id="kpiTx"><?= htmlspecialchars($datos['wan_tx_bps'] ?? '0 bps') ?></span>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="kpi-box h-100">
                    <div class="small text-secondary text-uppercase font-monospace">Usuarios Activos (Fichas)</div>
                    <div class="fs-3 fw-bold text-info mt-1" id="kpiActivos"><?= (int)($datos['activos_cnt'] ?? 0) ?></div>
                    <div class="small text-secondary mt-1">Sesiones Hotspot activas ahora</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="kpi-box h-100">
                    <div class="small text-secondary text-uppercase font-monospace">Carga CPU / Memoria RAM</div>
                    <div class="fs-5 fw-bold text-white mt-1">
                        CPU: <span id="kpiCpu" class="text-warning"><?= (int)($datos['cpu_load'] ?? 0) ?>%</span> · RAM: <span id="kpiMemPct" class="text-info"><?= htmlspecialchars((string)($datos['mem_pct'] ?? 0)) ?>%</span>
                    </div>
                    <div class="small text-secondary font-monospace mt-1" id="kpiMemDet">
                        <?= htmlspecialchars($datos['mem_used'] ?? '-') ?> / <?= htmlspecialchars($datos['mem_total'] ?? '-') ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- Estado de Puertos Ethernet -->
            <div class="col-lg-5">
                <div class="noc-card overflow-hidden h-100">
                    <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-uppercase"><i class="fas fa-ethernet text-info me-2"></i>Estado de Puertos Físicos</span>
                        <span class="small text-secondary font-monospace">ether1 WAN · ether2 Admin · ether3-5 Red</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0 small font-monospace">
                            <thead>
                                <tr class="text-secondary">
                                    <th>Puerto</th>
                                    <th>Estado</th>
                                    <th>Descarga</th>
                                    <th>Subida</th>
                                    <th>Rol / Comentario</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyPuertos">
                                <?php foreach (($datos['puertos'] ?? []) as $p): ?>
                                <tr>
                                    <td class="fw-bold text-white"><?= htmlspecialchars($p['name']) ?></td>
                                    <td>
                                        <?php if ($p['disabled']): ?>
                                            <span class="badge bg-secondary">Deshabilitado</span>
                                        <?php elseif ($p['running']): ?>
                                            <span class="badge bg-success">Conectado</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger bg-opacity-75">Sin enlace</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-info"><?= htmlspecialchars($p['rx_bytes']) ?></td>
                                    <td class="text-warning"><?= htmlspecialchars($p['tx_bytes']) ?></td>
                                    <td class="text-secondary"><?= htmlspecialchars($p['comment'] !== '' ? $p['comment'] : '-') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Tabla de Usuarios Activos Conectados -->
            <div class="col-lg-7">
                <div class="noc-card overflow-hidden h-100">
                    <div class="noc-card-header px-3 py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-uppercase"><i class="fas fa-users text-success me-2"></i>Usuarios de Fichas Conectados en Vivo</span>
                        <span class="badge bg-info text-dark" id="badgeClientesCnt"><?= (int)($datos['activos_cnt'] ?? 0) ?> conectados</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0 small font-monospace">
                            <thead>
                                <tr class="text-secondary">
                                    <th>Ficha / Usuario</th>
                                    <th>IP Asignada</th>
                                    <th>MAC</th>
                                    <th>Conectado</th>
                                    <th>Restante</th>
                                    <th>Consumo (RX/TX)</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyClientes">
                                <?php if (empty($datos['clientes'])): ?>
                                    <tr><td colspan="6" class="text-center text-secondary py-4">No hay usuarios conectados al portal cautivo en este momento.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($datos['clientes'] as $cl): ?>
                                    <tr>
                                        <td class="fw-bold text-info"><?= htmlspecialchars($cl['user']) ?></td>
                                        <td><?= htmlspecialchars($cl['address']) ?></td>
                                        <td class="text-secondary"><?= htmlspecialchars($cl['mac']) ?></td>
                                        <td><?= htmlspecialchars($cl['uptime']) ?></td>
                                        <td class="text-warning"><?= htmlspecialchars($cl['time_left']) ?></td>
                                        <td><span class="text-success"><?= htmlspecialchars($cl['rx']) ?></span> / <span class="text-secondary"><?= htmlspecialchars($cl['tx']) ?></span></td>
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
</div>

<footer class="text-center text-secondary small py-3 border-top border-secondary border-opacity-25 mt-4">
    Creado por el <strong>Colectivo Yum Kaax</strong> · Uso exclusivo para redes comunitarias · <span class="text-info">Software Libre</span>
</footer>

<script>
const selNodo = <?= json_encode($selClave) ?>;
const chkAuto = document.getElementById('chkAutoRefresh');
const btnRef  = document.getElementById('btnRefrescarAhora');

function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

async function refrescarTelemetria() {
    if (!selNodo) return;
    try {
        const res = await fetch('telemetria.php?ajax=1&nodo=' + encodeURIComponent(selNodo), { cache: 'no-store' });
        const d = await res.json();
        const alerta = document.getElementById('alertaError');
        const panel  = document.getElementById('panelTelemetria');
        const badge  = document.getElementById('badgeEstado');

        if (!d.online) {
            alerta.classList.remove('d-none');
            document.getElementById('txtError').textContent = d.error || 'Sin respuesta del router.';
            badge.innerHTML = '<span class="badge bg-danger"><i class="fas fa-exclamation-triangle me-1"></i>SIN CONEXIÓN API</span>';
            return;
        }

        alerta.classList.add('d-none');
        panel.classList.remove('d-none');
        badge.innerHTML = '<span class="badge bg-success"><i class="fas fa-circle me-1"></i>EN LÍNEA · ' + escHtml(d.timestamp) + '</span>';

        document.getElementById('kpiBoard').textContent = d.board;
        document.getElementById('kpiMeta').textContent  = 'RouterOS ' + d.version + ' · Uptime: ' + d.uptime;
        document.getElementById('kpiWanName').textContent = d.wan_iface;
        document.getElementById('kpiRx').textContent = d.wan_rx_bps;
        document.getElementById('kpiTx').textContent = d.wan_tx_bps;
        document.getElementById('kpiActivos').textContent = d.activos_cnt;
        document.getElementById('badgeClientesCnt').textContent = d.activos_cnt + ' conectados';
        document.getElementById('kpiCpu').textContent = d.cpu_load + '%';
        document.getElementById('kpiMemPct').textContent = d.mem_pct + '%';
        document.getElementById('kpiMemDet').textContent = d.mem_used + ' / ' + d.mem_total;

        const tbP = document.getElementById('tbodyPuertos');
        tbP.innerHTML = (d.puertos || []).map(p => {
            const st = p.disabled
                ? '<span class="badge bg-secondary">Deshabilitado</span>'
                : (p.running ? '<span class="badge bg-success">Conectado</span>' : '<span class="badge bg-danger bg-opacity-75">Sin enlace</span>');
            return `<tr>
                <td class="fw-bold text-white">${escHtml(p.name)}</td>
                <td>${st}</td>
                <td class="text-info">${escHtml(p.rx_bytes)}</td>
                <td class="text-warning">${escHtml(p.tx_bytes)}</td>
                <td class="text-secondary">${escHtml(p.comment || '-')}</td>
            </tr>`;
        }).join('');

        const tbC = document.getElementById('tbodyClientes');
        if (!d.clientes || d.clientes.length === 0) {
            tbC.innerHTML = '<tr><td colspan="6" class="text-center text-secondary py-4">No hay usuarios conectados al portal cautivo en este momento.</td></tr>';
        } else {
            tbC.innerHTML = d.clientes.map(c => `<tr>
                <td class="fw-bold text-info">${escHtml(c.user)}</td>
                <td>${escHtml(c.address)}</td>
                <td class="text-secondary">${escHtml(c.mac)}</td>
                <td>${escHtml(c.uptime)}</td>
                <td class="text-warning">${escHtml(c.time_left)}</td>
                <td><span class="text-success">${escHtml(c.rx)}</span> / <span class="text-secondary">${escHtml(c.tx)}</span></td>
            </tr>`).join('');
        }
    } catch (e) {}
}

btnRef.addEventListener('click', refrescarTelemetria);
setInterval(() => {
    if (chkAuto.checked) refrescarTelemetria();
}, 10000);
</script>

        </div><!-- /.rama-content-body -->
    </div><!-- /.rama-main-area -->
</div><!-- /.rama-app-shell -->
</body>
</html>