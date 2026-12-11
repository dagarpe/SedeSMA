<?php
/**
 * Instalador guiado para Render (SQLite integrada) y hosting OVH (SQLite integrada o MySQL/MariaDB).
 * Se bloquea automáticamente cuando existe config.php y al menos un administrador activo.
 */

date_default_timezone_set('Europe/Madrid');

require_once __DIR__ . '/src/helpers.php';
require_once __DIR__ . '/src/db.php';

$configFile = __DIR__ . '/config.php';
$alreadyInstalled = false;

if (is_file($configFile)) {
    try {
        $existingConfig = require $configFile;
        $testPdo = get_db($existingConfig);
        $adminCount = (int)$testPdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'activo'")->fetchColumn();
        if ($adminCount > 0) {
            $alreadyInstalled = true;
        }
    } catch (Throwable $e) {
        // Permite completar la instalación si config.php existe pero faltan tablas o admin
    }
}

$error = '';
$success = false;
$manualConfigCode = '';

$form = [
    'db_driver'      => $_POST['db_driver'] ?? 'sqlite',
    'db_host'        => $_POST['db_host'] ?? 'localhost',
    'db_port'        => $_POST['db_port'] ?? '3306',
    'db_name'        => $_POST['db_name'] ?? '',
    'db_user'        => $_POST['db_user'] ?? '',
    'db_pass'        => $_POST['db_pass'] ?? '',
    'election_title' => $_POST['election_title'] ?? 'Control de Participación Sindical',
    'admin_name'     => $_POST['admin_name'] ?? '',
    'admin_user'     => $_POST['admin_user'] ?? 'admin',
    'admin_pass'     => $_POST['admin_pass'] ?? '',
];

if (!$alreadyInstalled && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $driver = $form['db_driver'] === 'mysql' ? 'mysql' : 'sqlite';
    $dbHost = trim($form['db_host']);
    $dbPort = trim($form['db_port']) ?: '3306';
    $dbName = trim($form['db_name']);
    $dbUser = trim($form['db_user']);
    $dbPass = (string)$form['db_pass'];
    $title  = trim($form['election_title']) ?: 'Control de Participación Sindical';
    $aName  = trim($form['admin_name']);
    $aUser  = trim(strtolower($form['admin_user']));
    $aPass  = (string)$form['admin_pass'];

    if ($driver === 'mysql' && ($dbHost === '' || $dbName === '' || $dbUser === '')) {
        $error = 'Rellena los datos de conexión de la base de datos MySQL de OVH.';
    } elseif (strlen($aName) < 3) {
        $error = 'Indica el nombre completo del administrador (mínimo 3 caracteres).';
    } elseif (!preg_match('/^[a-z0-9._@+\-]{3,80}$/', $aUser)) {
        $error = 'El usuario administrador debe tener entre 3 y 80 caracteres válidos.';
    } elseif (strlen($aPass) < 8) {
        $error = 'La contraseña del administrador debe tener al menos 8 caracteres.';
    } else {
        try {
            $newConfig = [
                'db_driver'   => $driver,
                'sqlite_path' => __DIR__ . '/data/elecciones.sqlite',
                'db_host'     => $dbHost,
                'db_port'     => $dbPort,
                'db_name'     => $dbName,
                'db_user'     => $dbUser,
                'db_pass'     => $dbPass,
                'db_charset'  => 'utf8mb4',
                'timezone'    => 'Europe/Madrid',
                'app_debug'   => false,
            ];

            $pdo = get_db($newConfig);
            initialize_schema($pdo, __DIR__);
            set_setting($pdo, 'election_title', $title);

            // Crear administrador inicial si no existe
            $exists = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = :u LIMIT 1');
            $exists->execute([':u' => $aUser]);
            if (!$exists->fetch()) {
                $now = now_sql();
                $stmt = $pdo->prepare(
                    "INSERT INTO users (username, full_name, password_hash, role, status, created_at, approved_at)
                     VALUES (:u, :fn, :ph, 'admin', 'activo', :c, :a)"
                );
                $stmt->execute([
                    ':u'  => $aUser,
                    ':fn' => $aName,
                    ':ph' => password_hash($aPass, PASSWORD_DEFAULT),
                    ':c'  => $now,
                    ':a'  => $now,
                ]);
            }

            $cfgExport = "<?php\nreturn " . var_export($newConfig, true) . ";\n";
            if (@file_put_contents($configFile, $cfgExport) !== false) {
                @chmod($configFile, 0640);
            } else {
                $manualConfigCode = $cfgExport;
            }

            $success = true;
        } catch (Throwable $e) {
            $error = 'No se pudo completar la instalación: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Instalación — Control de Participación Sindical</title>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-body">
<div class="auth-card auth-card-wide">
    <div class="auth-header">
        <span class="brand-badge">Instalación rápida</span>
        <h1>Configuración inicial</h1>
        <p class="muted">Elige la base de datos integrada (sin configurar nada) o conecta MySQL de OVH.</p>
    </div>

    <?php if ($alreadyInstalled): ?>
        <div class="alert alert-success">
            <strong>La aplicación ya está instalada.</strong><br>
            En producción (OVH), te recomendamos eliminar <code>install.php</code> del servidor.
        </div>
        <a href="login.php" class="btn btn-primary btn-block">Ir al inicio de sesión</a>
    <?php elseif ($success): ?>
        <div class="alert alert-success">
            <strong>¡Instalación completada con éxito!</strong><br>
            Se ha inicializado la base de datos y tu cuenta de Administrador.
        </div>
        <?php if ($manualConfigCode !== ''): ?>
            <div class="alert alert-warning">
                El servidor no permitió escribir <code>config.php</code> automáticamente. Crea <code>config.php</code> en la raíz con este contenido:
                <pre class="code-box"><?= e($manualConfigCode) ?></pre>
            </div>
        <?php endif; ?>
        <div class="alert alert-info">
            Cuando subas a producción en OVH, recuerda borrar <code>install.php</code> tras comprobar el acceso.
        </div>
        <a href="login.php" class="btn btn-primary btn-block">Entrar al sistema</a>
    <?php else: ?>
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" class="stack-form">
            <h3 class="section-subtitle">1. Base de datos</h3>
            <div class="form-group">
                <label for="db_driver">Tipo de base de datos</label>
                <select id="db_driver" name="db_driver" class="select-input">
                    <option value="sqlite" <?= $form['db_driver'] !== 'mysql' ? 'selected' : '' ?>>Integrada (SQLite — sin configurar servidor, recomendada)</option>
                    <option value="mysql" <?= $form['db_driver'] === 'mysql' ? 'selected' : '' ?>>MySQL / MariaDB (panel OVH)</option>
                </select>
            </div>

            <div id="sqlite-note" class="alert alert-info" style="margin-bottom:0;">
                La base de datos se creará automáticamente en <code>data/elecciones.sqlite</code> (protegida frente a acceso web). No necesitas crear ningún servidor de base de datos.
            </div>

            <div id="mysql-fields" class="stack-form hidden">
                <div class="form-grid-2">
                    <div class="form-group">
                        <label for="db_host">Servidor MySQL (Host)</label>
                        <input id="db_host" name="db_host" type="text" value="<?= e($form['db_host']) ?>" placeholder="ej. miusuario.mysql.db">
                    </div>
                    <div class="form-group">
                        <label for="db_port">Puerto</label>
                        <input id="db_port" name="db_port" type="text" value="<?= e($form['db_port']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="db_name">Nombre de la base de datos</label>
                        <input id="db_name" name="db_name" type="text" value="<?= e($form['db_name']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="db_user">Usuario MySQL</label>
                        <input id="db_user" name="db_user" type="text" value="<?= e($form['db_user']) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label for="db_pass">Contraseña MySQL</label>
                    <input id="db_pass" name="db_pass" type="password" value="<?= e($form['db_pass']) ?>">
                </div>
            </div>

            <h3 class="section-subtitle">2. Elecciones y primer Administrador</h3>
            <div class="form-group">
                <label for="election_title">Título de la elección</label>
                <input id="election_title" name="election_title" type="text" required value="<?= e($form['election_title']) ?>">
            </div>
            <div class="form-grid-2">
                <div class="form-group">
                    <label for="admin_name">Nombre completo del administrador</label>
                    <input id="admin_name" name="admin_name" type="text" required value="<?= e($form['admin_name']) ?>" placeholder="Ej. Ana García">
                </div>
                <div class="form-group">
                    <label for="admin_user">Usuario de acceso (o email)</label>
                    <input id="admin_user" name="admin_user" type="text" required value="<?= e($form['admin_user']) ?>">
                </div>
            </div>
            <div class="form-group">
                <label for="admin_pass">Contraseña del administrador (mínimo 8 caracteres)</label>
                <input id="admin_pass" name="admin_pass" type="password" minlength="8" required>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Instalar y empezar</button>
        </form>
    <?php endif; ?>
</div>
<script>
(function () {
    const sel = document.getElementById('db_driver');
    const mysqlBox = document.getElementById('mysql-fields');
    const sqliteNote = document.getElementById('sqlite-note');
    if (!sel || !mysqlBox || !sqliteNote) return;
    function sync() {
        const isMysql = sel.value === 'mysql';
        mysqlBox.classList.toggle('hidden', !isMysql);
        sqliteNote.classList.toggle('hidden', isMysql);
    }
    sel.addEventListener('change', sync);
    sync();
})();
</script>
</body>
</html>
