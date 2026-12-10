<?php

function normalizarUtf8Ficha($str) {
    $str = (string)$str;
    if ($str === '') return '';
    if (!mb_check_encoding($str, 'UTF-8')) {
        $str = @mb_convert_encoding($str, 'UTF-8', 'Windows-1252');
    }
    return $str;
}

function obtenerHtmlBaseFicha() {
    return <<<'HTML'
<div style="display:inline-block; width:184px; border:1px solid #000000; margin:2px; position:relative; overflow:hidden; background:#ffffff; font-family:Tahoma, sans-serif; font-size:12px; vertical-align:top; box-sizing:border-box;">
    <div style="position:absolute; top:0; right:0; z-index:1; width:0; height:0; border-style:solid; border-width:0 85px 112px 0; border-color:transparent #e2e8f0 transparent transparent;"></div>
    <div style="position:relative; z-index:2; padding:4px 6px 2px 6px; display:flex; justify-content:space-between; align-items:flex-start;">
        <div style="max-width:78px; max-height:24px; overflow:hidden;">
            <img src="{{logo}}" alt="logo" style="max-width:72px; max-height:20px; object-fit:contain; display:block;">
        </div>
        <div style="text-align:right; line-height:1;">
            <span style="font-size:8px; font-weight:800; color:{{color}}; vertical-align:top;">{{moneda}}</span>
            <span style="font-size:20px; font-weight:900; color:{{color}};">{{precio}}</span>
        </div>
    </div>
    <div style="position:relative; z-index:2; padding:1px 6px; display:flex; justify-content:space-between; align-items:center; gap:5px;">
        <div style="flex:1; text-align:center;">
            <div style="font-size:6.5px; font-weight:700; color:#475569; letter-spacing:0.4px;">USUARIO</div>
            <div style="font-size:11.5px; font-weight:900; color:#0f172a; font-family:monospace; border-top:1px solid #0284c7; border-bottom:1px solid #0284c7; padding:1px 0; margin-bottom:3px;">{{usuario}}</div>
            <div style="font-size:6.5px; font-weight:700; color:#475569; letter-spacing:0.4px;">CLAVE</div>
            <div style="font-size:11.5px; font-weight:900; color:#0f172a; font-family:monospace; border-top:1px solid #0284c7; border-bottom:1px solid #0284c7; padding:1px 0;">{{clave}}</div>
        </div>
        <div style="width:54px; text-align:center;">
            <div style="font-size:8px; font-weight:800; color:#0f172a; margin-bottom:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">{{perfil}}</div>
            <div style="width:46px; height:46px; margin:0 auto; background:#ffffff;">{{qr}}</div>
        </div>
    </div>
    <div style="position:relative; z-index:2; text-align:center; font-size:6.5px; font-weight:700; color:#1e293b; padding:1px 4px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
        PORTAL: http://{{hotspot_ip}}
    </div>
    <div style="position:relative; z-index:2; background:{{color}}; color:#ffffff; text-align:center; font-size:8px; font-weight:800; letter-spacing:0.4px; padding:2px 0;">
        DISFRUTE LA CONEXIÓN
    </div>
</div>
HTML;
}

function normalizarClavePerfil($texto) {
    $s = trim(normalizarUtf8Ficha($texto));
    if ($s === '') return '';
    if (function_exists('mb_strtolower')) {
        $s = mb_strtolower($s, 'UTF-8');
    } else {
        $s = strtolower($s);
    }
    $s = strtr($s, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n'
    ]);
    return preg_replace('/[^a-z0-9]/', '', $s);
}

function asegurarEsquemaPlantillas($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS plantillas_fichas (
        id INTEGER PRIMARY KEY,
        html_template TEXT DEFAULT '',
        reglas_color TEXT DEFAULT '{}',
        logo TEXT DEFAULT '',
        color_base TEXT DEFAULT '#0f172a'
    )");

    $cols = $pdo->query("PRAGMA table_info(plantillas_fichas)")->fetchAll(PDO::FETCH_COLUMN, 1);
    $requeridas = [
        'html_template' => "TEXT DEFAULT ''",
        'reglas_color'  => "TEXT DEFAULT '{}'",
        'logo'          => "TEXT DEFAULT ''",
        'color_base'    => "TEXT DEFAULT '#0f172a'"
    ];
    foreach ($requeridas as $col => $def) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE plantillas_fichas ADD COLUMN {$col} {$def}");
        }
    }

    $existe = (int)$pdo->query("SELECT COUNT(*) FROM plantillas_fichas WHERE id = 1")->fetchColumn();
    if ($existe === 0) {
        $st = $pdo->prepare("INSERT INTO plantillas_fichas (id, html_template, reglas_color, logo, color_base) VALUES (1, :h, '{\"_limpio\":1}', '', '#0f172a')");
        $st->execute([':h' => obtenerHtmlBaseFicha()]);
    }
}

function cargarDisenoFicha($pdo) {
    try {
        asegurarEsquemaPlantillas($pdo);
    } catch (Throwable $e) {}

    $row = [];
    try {
        $row = $pdo->query("SELECT * FROM plantillas_fichas WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}

    $htmlGuardado = trim(normalizarUtf8Ficha($row['html_template'] ?? ''));
    if ($htmlGuardado === '') {
        $htmlGuardado = trim(normalizarUtf8Ficha($row['codigo_html'] ?? $row['html'] ?? $row['plantilla'] ?? ''));
    }
    if ($htmlGuardado === '') {
        $htmlGuardado = obtenerHtmlBaseFicha();
    }
    $row['html_template'] = $htmlGuardado;

    $logoGuardado = trim((string)($row['logo'] ?? ''));
    if ($logoGuardado === '') {
        $logoGuardado = trim((string)($row['logo_ruta'] ?? $row['logo_base64'] ?? $row['logo_url'] ?? ''));
    }
    $row['logo'] = $logoGuardado;

    if (trim((string)($row['reglas_color'] ?? '')) === '') {
        $row['reglas_color'] = '{"_limpio":1}';
    }
    if (trim((string)($row['color_base'] ?? '')) === '') {
        $row['color_base'] = '#0f172a';
    }
    return $row;
}

function normalizarReglasTarifas($raw, $colorBase = '#0f172a') {
    $res = [
        'default' => ['tipo' => 'Ficha', 'color' => $colorBase ?: '#0f172a', 'precio' => 0]
    ];
    if (is_string($raw)) {
        $dec = json_decode(normalizarUtf8Ficha($raw), true);
    } elseif (is_array($raw)) {
        $dec = $raw;
    } else {
        $dec = [];
    }
    if (!is_array($dec) || empty($dec)) {
        return $res;
    }

    foreach ($dec as $k => $v) {
        if ($k === 'default' || $k === '_limpio' || !is_array($v)) continue;
        $tipo = trim(normalizarUtf8Ficha($v['tipo'] ?? $v['perfil'] ?? ''));
        if ($tipo === '') continue;
        $precio = isset($v['precio']) ? (float)$v['precio'] : (float)$k;
        $color  = trim((string)($v['color'] ?? $colorBase)) ?: '#0284c7';
        $claveOut = (string)$k;
        $res[$claveOut] = [
            'tipo'   => $tipo,
            'color'  => $color,
            'precio' => $precio
        ];
    }
    return $res;
}

function obtenerTarifaPorPerfil($diseno, $perfil) {
    $colorBase = trim((string)($diseno['color_base'] ?? '#0f172a')) ?: '#0f172a';
    $reglas = normalizarReglasTarifas($diseno['reglas_color'] ?? '{}', $colorBase);
    $buscado = normalizarClavePerfil($perfil);

    foreach ($reglas as $k => $info) {
        if ($k === 'default') continue;
        $actual = normalizarClavePerfil($info['tipo'] ?? '');
        if ($actual !== '' && ($actual === $buscado || rtrim($actual, 's') === rtrim($buscado, 's'))) {
            return [
                'precio' => (float)($info['precio'] ?? $k),
                'tipo'   => $info['tipo'],
                'color'  => $info['color'] ?: $colorBase
            ];
        }
    }

    return [
        'precio' => 0.0,
        'tipo'   => $perfil,
        'color'  => $colorBase
    ];
}

function renderizarFichaHTML($diseno, $ficha, $monedaCfg, $ipHotspot, $idx) {
    $html = trim(normalizarUtf8Ficha($diseno['html_template'] ?? '')) ?: obtenerHtmlBaseFicha();
    $tarifa = obtenerTarifaPorPerfil($diseno, $ficha['perfil'] ?? '');
    $precioVal = (isset($ficha['precio']) && (float)$ficha['precio'] > 0) ? (float)$ficha['precio'] : (float)$tarifa['precio'];
    $precioFmt = (floor($precioVal) == $precioVal) ? (string)(int)$precioVal : number_format($precioVal, 2);
    $colorVal  = $tarifa['color'] ?: ($diseno['color_base'] ?? '#0f172a');

    $logoData  = trim((string)($diseno['logo'] ?? ''));
    $svgDefaultLogo = 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="76" height="20" viewBox="0 0 76 20"><text x="0" y="15" font-family="monospace" font-weight="900" font-size="13" fill="#0f172a">XOOCH</text></svg>');
    $logoSrc = ($logoData !== '') ? $logoData : $svgDefaultLogo;

    if (preg_match('/src\s*=\s*["\']\s*\{\{logo\}\}\s*["\']/i', $html)) {
        $logoReemplazo = htmlspecialchars($logoSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    } else {
        $logoReemplazo = ($logoData !== '')
            ? '<img src="' . htmlspecialchars($logoData, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" style="max-height:24px; max-width:74px; object-fit:contain; display:block;">'
            : '';
    }

    $hsClean   = trim((string)$ipHotspot);
    $portalTxt = ($hsClean !== '') ? 'http://' . $hsClean : 'http://';
    $qrDiv = '<div id="qr-' . (int)$idx . '" style="width:46px; height:46px;"></div>';

    $reemplazos = [
        '{{usuario}}'    => htmlspecialchars((string)($ficha['user'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{clave}}'      => htmlspecialchars((string)($ficha['pass'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{precio}}'     => htmlspecialchars($precioFmt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{moneda}}'     => htmlspecialchars((string)($monedaCfg['moneda'] ?? 'MXN'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{simbolo}}'    => htmlspecialchars((string)($monedaCfg['simbolo'] ?? '$'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{perfil}}'     => htmlspecialchars(normalizarUtf8Ficha($ficha['perfil'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{color}}'      => htmlspecialchars($colorVal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{qr}}'         => $qrDiv,
        '{{logo}}'       => $logoReemplazo,
        '{{hotspot_ip}}' => htmlspecialchars($hsClean, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{portal}}'     => htmlspecialchars($portalTxt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
    ];

    return strtr($html, $reemplazos);
}