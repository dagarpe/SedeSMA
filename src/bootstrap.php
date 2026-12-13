<?php
/**
 * Inicialización común de la aplicación (compatible con SQLite integrada y MySQL/MariaDB).
 */

define('APP_ROOT', dirname(__DIR__));

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

$configFile = APP_ROOT . '/config.php';

// Soporte opcional de auto-arranque en nube (Render) mediante variables de entorno
if (!is_file($configFile) && getenv('AUTO_ADMIN_PASS')) {
    $envTz = getenv('APP_TIMEZONE') ?: 'Europe/Madrid';
    date_default_timezone_set($envTz);

    $autoCfg = [
        'db_driver'   => 'sqlite',
        'sqlite_path' => getenv('SQLITE_PATH') ?: (APP_ROOT . '/data/elecciones.sqlite'),
        'timezone'    => $envTz,
        'app_debug'   => false,
    ];
    try {
        $autoPdo = get_db($autoCfg);
        initialize_schema($autoPdo, APP_ROOT);

        $envTitle = trim((string)(getenv('ELECTION_TITLE') ?: 'Control de Participación Sindical'));
        set_setting($autoPdo, 'election_title', $envTitle);

        $envAdminUser = strtolower(trim((string)(getenv('AUTO_ADMIN_USER') ?: 'admin')));
        $envAdminName = trim((string)(getenv('AUTO_ADMIN_NAME') ?: 'Administrador'));
        $envAdminPass = (string)getenv('AUTO_ADMIN_PASS');

        $exists = $autoPdo->prepare('SELECT id FROM users WHERE LOWER(username) = :u LIMIT 1');
        $exists->execute([':u' => $envAdminUser]);
        if (!$exists->fetch() && strlen($envAdminPass) >= 8) {
            $now = now_sql();
            $ins = $autoPdo->prepare(
                "INSERT INTO users (username, full_name, password_hash, role, status, created_at, approved_at)
                 VALUES (:u, :fn, :ph, 'admin', 'activo', :c, :a)"
            );
            $ins->execute([
                ':u'  => $envAdminUser,
                ':fn' => $envAdminName,
                ':ph' => password_hash($envAdminPass, PASSWORD_DEFAULT),
                ':c'  => $now,
                ':a'  => $now,
            ]);
        }

        $cfgCode = "<?php\nreturn " . var_export($autoCfg, true) . ";\n";
        @file_put_contents($configFile, $cfgCode);
        @chmod($configFile, 0640);
    } catch (Throwable $e) {
        // Si falla el auto-arranque, continúa hacia install.php
    }
}

if (!is_file($configFile)) {
    $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
    if ($isApi) {
        json_response(['ok' => false, 'error' => 'La aplicación no está instalada todavía. Ejecuta install.php.'], 503);
    }
    header('Location: install.php');
    exit;
}

$config = require $configFile;
date_default_timezone_set($config['timezone'] ?? 'Europe/Madrid');

if (!empty($config['app_debug'])) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
}

start_secure_session();

try {
    $pdo = get_db($config);
} catch (Throwable $e) {
    $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
    $msg = !empty($config['app_debug'])
        ? 'Error de conexión a la base de datos: ' . $e->getMessage()
        : 'No se pudo conectar con la base de datos. Revisa config.php o el estado del servidor.';
    if ($isApi) {
        json_response(['ok' => false, 'error' => $msg], 500);
    }
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Error de conexión</title></head><body style="font-family:sans-serif;padding:2rem;max-width:600px;margin:auto;"><h2>Error de conexión</h2><p>' . e($msg) . '</p></body></html>';
    exit;
}
