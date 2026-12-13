-- Esquema de base de datos integrada SQLite para Control de Participación Sindical
-- Compatible con PHP 8 (pdo_sqlite) en Render y en hosting OVH

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

INSERT OR IGNORE INTO settings (setting_key, setting_value) VALUES
    ('election_title', 'Control de Participación Sindical'),
    ('allow_registration', '1');

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    full_name TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'usuario' CHECK (role IN ('admin', 'representante', 'usuario')),
    status TEXT NOT NULL DEFAULT 'pendiente' CHECK (status IN ('pendiente', 'activo', 'bloqueado')),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    approved_by INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    approved_at TEXT NULL,
    last_login_at TEXT NULL
);

CREATE INDEX IF NOT EXISTS idx_users_status ON users(status);

CREATE TABLE IF NOT EXISTS afiliados (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nombre TEXT NOT NULL,
    apellidos TEXT NOT NULL,
    dni TEXT NOT NULL DEFAULT '',
    localidad TEXT NOT NULL DEFAULT '',
    observaciones TEXT NULL,
    search_text TEXT NOT NULL DEFAULT '',
    ha_votado INTEGER NOT NULL DEFAULT 0,
    votado_at TEXT NULL,
    votado_por INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_afiliados_ha_votado ON afiliados(ha_votado);
CREATE INDEX IF NOT EXISTS idx_afiliados_localidad ON afiliados(localidad);
CREATE INDEX IF NOT EXISTS idx_afiliados_dni ON afiliados(dni);
CREATE INDEX IF NOT EXISTS idx_afiliados_updated ON afiliados(updated_at);
CREATE INDEX IF NOT EXISTS idx_afiliados_orden ON afiliados(apellidos, nombre);
CREATE INDEX IF NOT EXISTS idx_afiliados_search ON afiliados(search_text);

CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    user_name TEXT NOT NULL DEFAULT '',
    action TEXT NOT NULL,
    target_type TEXT NOT NULL DEFAULT '',
    target_id INTEGER NULL,
    details TEXT NULL,
    ip_address TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at);
CREATE INDEX IF NOT EXISTS idx_audit_action ON audit_log(action);

CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip_address TEXT NOT NULL,
    username TEXT NOT NULL DEFAULT '',
    attempted_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_login_ip_time ON login_attempts(ip_address, attempted_at);
