<?php
/**
 * Conexión PDO dual (SQLite integrada o MySQL/MariaDB) y utilidades de configuración.
 */

function is_sqlite_db(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

function now_sql(): string
{
    return date('Y-m-d H:i:s');
}

function get_db(array $config): PDO
{
    static $pdo = null;
    static $lastKey = null;

    $driver = strtolower((string)($config['db_driver'] ?? 'sqlite'));
    $connKey = $driver . '|' . ($config['sqlite_path'] ?? '') . '|' . ($config['db_host'] ?? '') . '|' . ($config['db_name'] ?? '');

    if ($pdo instanceof PDO && $lastKey === $connKey) {
        return $pdo;
    }

    if ($driver === 'sqlite') {
        $sqlitePath = (string)($config['sqlite_path'] ?? (dirname(__DIR__) . '/data/elecciones.sqlite'));
        $dir = dirname($sqlitePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA synchronous = NORMAL;');
    } else {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['db_host'] ?? 'localhost',
            $config['db_port'] ?? '3306',
            $config['db_name'] ?? '',
            $config['db_charset'] ?? 'utf8mb4'
        );

        $pdo = new PDO($dsn, $config['db_user'] ?? '', $config['db_pass'] ?? '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    $lastKey = $connKey;
    return $pdo;
}

/**
 * Ejecuta el esquema SQL correspondiente al motor de base de datos activo.
 */
function initialize_schema(PDO $pdo, string $appRoot): void
{
    $schemaFile = is_sqlite_db($pdo)
        ? ($appRoot . '/sql/schema.sqlite.sql')
        : ($appRoot . '/sql/schema.sql');

    $sql = file_get_contents($schemaFile);
    if ($sql === false) {
        throw new RuntimeException('No se encontró el archivo de esquema SQL.');
    }

    $lines = preg_split('/\R/', $sql) ?: [];
    $cleanLines = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $cleanLines[] = $line;
    }

    $statements = array_filter(array_map('trim', explode(';', implode("\n", $cleanLines))));
    foreach ($statements as $statement) {
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }
}

function get_all_settings(PDO $pdo): array
{
    $defaults = [
        'election_title'     => 'Control de Participación Sindical',
        'allow_registration' => '1',
    ];
    try {
        $rows = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
        foreach ($rows as $row) {
            $defaults[$row['setting_key']] = (string)$row['setting_value'];
        }
    } catch (Throwable $e) {
        // Fallback a valores por defecto
    }
    return $defaults;
}

function set_setting(PDO $pdo, string $key, string $value): void
{
    $now = now_sql();
    if (is_sqlite_db($pdo)) {
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :t)
             ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at'
        );
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :t)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)'
        );
    }
    $stmt->execute([':k' => $key, ':v' => $value, ':t' => $now]);
}
