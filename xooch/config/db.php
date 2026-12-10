<?php

$dataDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data';
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0775, true);
}

$dbPath = $dataDir . DIRECTORY_SEPARATOR . 'rama_fichas.sqlite';

try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Optimizaciones para evitar bloqueos de escritura y asegurar integridad
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');

    // 1. Routers MikroTik registrados
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS routers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nombre TEXT NOT NULL,
            ip TEXT NOT NULL,
            usuario TEXT NOT NULL,
            password TEXT NOT NULL,
            puerto_api INTEGER NOT NULL DEFAULT 8728,
            activo INTEGER NOT NULL DEFAULT 0,
            creado_en DATETIME DEFAULT CURRENT_TIMESTAMP
        );
    ");

    // 2. Precios y etiquetas vinculados a los perfiles del MikroTik
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS perfiles_precios (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            router_id INTEGER NOT NULL,
            perfil_mikrotik TEXT NOT NULL,
            nombre_mostrar TEXT NOT NULL,
            tiempo_validez TEXT DEFAULT '',
            precio REAL NOT NULL DEFAULT 0,
            moneda TEXT NOT NULL DEFAULT '$',
            UNIQUE(router_id, perfil_mikrotik),
            FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE CASCADE
        );
    ");

    // 3. Diseño de impresión de fichas (28 por hoja Carta por defecto)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS diseno_fichas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            router_id INTEGER NOT NULL UNIQUE,
            nombre_red TEXT NOT NULL DEFAULT 'Sistema de administración XOOCH',
            subtitulo TEXT NOT NULL DEFAULT 'Ficha de Acceso Wi-Fi',
            color_primario TEXT NOT NULL DEFAULT '#0f766e',
            color_texto TEXT NOT NULL DEFAULT '#1e293b',
            logo_ruta TEXT DEFAULT '',
            pie_pagina TEXT NOT NULL DEFAULT 'Conéctate a la red Wi-Fi e ingresa tu código.',
            fichas_por_hoja INTEGER NOT NULL DEFAULT 28,
            FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE CASCADE
        );
    ");

    // 4. Control de lotes generados (evita duplicados y permite borrar/reimprimir por lote)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS lotes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            router_id INTEGER NOT NULL,
            codigo_lote TEXT NOT NULL UNIQUE,
            token_unico TEXT UNIQUE,
            perfil TEXT NOT NULL,
            cantidad INTEGER NOT NULL,
            precio_unitario REAL NOT NULL DEFAULT 0,
            creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE CASCADE
        );
    ");

    // 5. Registro individual de fichas generadas
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS fichas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            router_id INTEGER NOT NULL,
            lote_id INTEGER NOT NULL,
            codigo_lote TEXT NOT NULL,
            usuario TEXT NOT NULL,
            password TEXT NOT NULL,
            perfil TEXT NOT NULL,
            precio REAL NOT NULL DEFAULT 0,
            creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE CASCADE,
            FOREIGN KEY (lote_id) REFERENCES lotes(id) ON DELETE CASCADE
        );
    ");

    // 6. Configuración general de acceso local
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS config_local (
            clave TEXT PRIMARY KEY,
            valor TEXT NOT NULL
        );
    ");

    // Insertar credenciales por defecto si es la primera vez (admin / rama1234)
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO config_local (clave, valor) VALUES (:k, :v)");
    $stmt->execute([':k' => 'admin_user', ':v' => 'admin']);
    $stmt->execute([':k' => 'admin_pass', ':v' => password_hash('rama1234', PASSWORD_DEFAULT)]);

} catch (PDOException $e) {
    die('Error inicializando SQLite en XOOCH: ' . htmlspecialchars($e->getMessage()));
}