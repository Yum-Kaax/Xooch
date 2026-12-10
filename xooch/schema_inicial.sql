BEGIN TRANSACTION;
CREATE TABLE IF NOT EXISTS routers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nombre TEXT NOT NULL,
            ip TEXT NOT NULL,
            usuario TEXT NOT NULL,
            password TEXT NOT NULL,
            puerto_api INTEGER NOT NULL DEFAULT 8728,
            activo INTEGER NOT NULL DEFAULT 0,
            creado_en DATETIME DEFAULT CURRENT_TIMESTAMP
        , hotspot_ip TEXT DEFAULT '40.40.0.1');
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
CREATE TABLE IF NOT EXISTS diseno_fichas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            router_id INTEGER NOT NULL UNIQUE,
            nombre_red TEXT NOT NULL DEFAULT 'Red Comunitaria R.A.M.A.',
            subtitulo TEXT NOT NULL DEFAULT 'Ficha de Acceso Wi-Fi',
            color_primario TEXT NOT NULL DEFAULT '#0f766e',
            color_texto TEXT NOT NULL DEFAULT '#1e293b',
            logo_ruta TEXT DEFAULT '',
            pie_pagina TEXT NOT NULL DEFAULT 'Conéctate a la red Wi-Fi e ingresa tu código.',
            fichas_por_hoja INTEGER NOT NULL DEFAULT 28,
            FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE CASCADE
        );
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
CREATE TABLE IF NOT EXISTS config_local (
            clave TEXT PRIMARY KEY,
            valor TEXT NOT NULL
        );
CREATE TABLE IF NOT EXISTS ajustes (
    id INTEGER PRIMARY KEY,
    mikrotik_ip TEXT NOT NULL DEFAULT '192.168.1.180',
    mikrotik_user TEXT NOT NULL DEFAULT 'admin',
    mikrotik_pass TEXT NOT NULL DEFAULT '',
    mikrotik_port INTEGER NOT NULL DEFAULT 8728,
    hotspot_ip TEXT NOT NULL DEFAULT '40.40.0.1',
    simbolo TEXT NOT NULL DEFAULT '$',
    moneda TEXT NOT NULL DEFAULT 'MXN'
, nombre_red TEXT DEFAULT 'R.A.M.A.');
CREATE TABLE IF NOT EXISTS plantillas_fichas (
    id INTEGER PRIMARY KEY,
    logo_ruta TEXT NOT NULL DEFAULT '',
    codigo_html TEXT NOT NULL DEFAULT '',
    reglas_color TEXT NOT NULL DEFAULT ''
, color_base TEXT DEFAULT '#0f172a', logo TEXT DEFAULT '', html_template TEXT DEFAULT '');
CREATE TABLE IF NOT EXISTS fichas_hotspot (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    lote TEXT NOT NULL DEFAULT '',
    usuario TEXT NOT NULL,
    clave TEXT NOT NULL,
    perfil TEXT NOT NULL,
    precio REAL NOT NULL DEFAULT 0,
    estado TEXT NOT NULL DEFAULT 'disponible',
    fecha_creacion TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    fecha_activacion TEXT NULL
);
CREATE TABLE IF NOT EXISTS historial_cajas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    mes_anio TEXT NOT NULL DEFAULT '',
    fecha_cierre TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    total_fichas INTEGER NOT NULL DEFAULT 0,
    total_ingresos REAL NOT NULL DEFAULT 0,
    detalle_fichas TEXT NULL,
    usuario_cierre TEXT NULL
);
CREATE TABLE IF NOT EXISTS rama_control_tareas (
    clave TEXT PRIMARY KEY,
    valor TEXT NOT NULL,
    actualizado TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);
CREATE TABLE IF NOT EXISTS tokens_usados (token TEXT PRIMARY KEY, creado_en TEXT);
CREATE TABLE IF NOT EXISTS nodos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nombre_red TEXT DEFAULT '',
        mikrotik_ip TEXT DEFAULT '',
        mikrotik_port INTEGER DEFAULT 8728,
        mikrotik_user TEXT DEFAULT '',
        mikrotik_pass TEXT DEFAULT '',
        hotspot_ip TEXT DEFAULT '',
        simbolo TEXT DEFAULT '$',
        moneda TEXT DEFAULT 'MXN',
        activo INTEGER DEFAULT 0,
        identidad TEXT DEFAULT '',
        creado_en TEXT
    );
CREATE TABLE IF NOT EXISTS bitacora_auditoria (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        fecha TEXT NOT NULL,
        usuario TEXT NOT NULL,
        ip_origen TEXT NOT NULL,
        accion TEXT NOT NULL,
        detalle TEXT
    );
CREATE TABLE IF NOT EXISTS intentos_login (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ip_origen TEXT NOT NULL,
        usuario TEXT NOT NULL,
        intentos INTEGER NOT NULL DEFAULT 0,
        bloqueado_hasta INTEGER NOT NULL DEFAULT 0
    );
CREATE TABLE IF NOT EXISTS clientes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nodo_id INTEGER NOT NULL DEFAULT 0,
    nombre TEXT NOT NULL UNIQUE,
    ip_asignada TEXT NOT NULL,
    email TEXT DEFAULT '',
    notificaciones_activas INTEGER NOT NULL DEFAULT 1,
    creado_en TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS historial_pagos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cliente_id INTEGER NOT NULL,
    fecha_pago TEXT NOT NULL,
    proximo_cobro TEXT NOT NULL,
    monto_pagado REAL NOT NULL,
    consumo_subida_gb REAL NOT NULL DEFAULT 0,
    consumo_bajada_gb REAL NOT NULL DEFAULT 0, tarifa_base REAL NOT NULL DEFAULT 0, meses_pagados INTEGER NOT NULL DEFAULT 1, descuento REAL NOT NULL DEFAULT 0, motivo_descuento TEXT DEFAULT '', aportacion_extra REAL NOT NULL DEFAULT 0, notas TEXT DEFAULT '',
    FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE CASCADE
);
INSERT OR IGNORE INTO "config_local" ("clave","valor") VALUES ('admin_user','admin');
INSERT OR IGNORE INTO "config_local" ("clave","valor") VALUES ('admin_pass','$2y$12$Z4gmSs/gARetysHMwjcjcu7.aObj5DEwBnS3h3LiXi9GMI7soZmKy');
INSERT OR IGNORE INTO "config_local" ("clave","valor") VALUES ('smtp_user','mancolonacca@gmail.com');
INSERT OR IGNORE INTO "config_local" ("clave","valor") VALUES ('smtp_pass','ekqmlanlnbapttie');
INSERT OR IGNORE INTO "config_local" ("clave","valor") VALUES ('smtp_from','CCA MANCOLONA');
COMMIT;
