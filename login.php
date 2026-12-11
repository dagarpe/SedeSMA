<?php
require_once __DIR__ . '/src/bootstrap.php';

if (get_authenticated_user($pdo)) {
    header('Location: index.php');
    exit;
}

$settings = get_all_settings($pdo);
$allowRegistration = ($settings['allow_registration'] ?? '1') === '1';
$electionTitle = $settings['election_title'] ?? 'Control de Participación Sindical';

$activeTab = ($_GET['tab'] ?? ($_POST['mode'] ?? 'login')) === 'register' && $allowRegistration
    ? 'register'
    : 'login';

$error = '';
$success = '';
$oldUsername = '';
$oldFullName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'Token de seguridad no válido. Recarga la página e inténtalo de nuevo.';
    } else {
        $mode = $_POST['mode'] ?? 'login';
        if ($mode === 'register' && $allowRegistration) {
            $activeTab = 'register';
            $oldFullName = trim((string)($_POST['full_name'] ?? ''));
            $oldUsername = trim((string)($_POST['username'] ?? ''));
            $pass = (string)($_POST['password'] ?? '');
            $pass2 = (string)($_POST['password_confirm'] ?? '');

            if ($pass !== $pass2) {
                $error = 'Las contraseñas no coinciden.';
            } else {
                $res = register_pending_user($pdo, $oldFullName, $oldUsername, $pass);
                if ($res['ok']) {
                    $success = 'Solicitud enviada correctamente. Un administrador validará tu cuenta y asignará tu rol antes de que puedas acceder.';
                    $oldFullName = '';
                    $oldUsername = '';
                    $activeTab = 'login';
                } else {
                    $error = $res['error'];
                }
            }
        } else {
            $activeTab = 'login';
            $oldUsername = trim((string)($_POST['username'] ?? ''));
            $pass = (string)($_POST['password'] ?? '');
            $res = attempt_login($pdo, $oldUsername, $pass);
            if ($res['ok']) {
                header('Location: index.php');
                exit;
            }
            $error = $res['error'];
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
    <title>Acceso — <?= e($electionTitle) ?></title>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-body">
<div class="auth-card">
    <div class="auth-header">
        <span class="brand-badge">Acceso restringido</span>
        <h1><?= e($electionTitle) ?></h1>
        <p class="muted">Seguimiento de participación en vivo</p>
    </div>

    <?php if ($allowRegistration): ?>
        <div class="auth-tabs" role="tablist">
            <a href="login.php?tab=login" class="auth-tab <?= $activeTab === 'login' ? 'active' : '' ?>">Iniciar sesión</a>
            <a href="login.php?tab=register" class="auth-tab <?= $activeTab === 'register' ? 'active' : '' ?>">Solicitar acceso</a>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($activeTab === 'login'): ?>
        <form method="post" class="stack-form" autocomplete="on">
            <input type="hidden" name="csrf_token" value="<?= e(get_csrf_token()) ?>">
            <input type="hidden" name="mode" value="login">

            <div class="form-group">
                <label for="login_user">Usuario o correo</label>
                <input id="login_user" name="username" type="text" required autofocus autocomplete="username" value="<?= e($oldUsername) ?>">
            </div>

            <div class="form-group">
                <label for="login_pass">Contraseña</label>
                <input id="login_pass" name="password" type="password" required autocomplete="current-password">
            </div>

            <button type="submit" class="btn btn-primary btn-block">Entrar</button>
        </form>
    <?php else: ?>
        <form method="post" class="stack-form" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= e(get_csrf_token()) ?>">
            <input type="hidden" name="mode" value="register">

            <div class="alert alert-info">
                Tu cuenta quedará <strong>pendiente de aprobación</strong> hasta que un administrador valide tu acceso y te asigne rol.
            </div>

            <div class="form-group">
                <label for="reg_name">Nombre y apellidos</label>
                <input id="reg_name" name="full_name" type="text" required value="<?= e($oldFullName) ?>" placeholder="Ej. Carlos López">
            </div>

            <div class="form-group">
                <label for="reg_user">Usuario o correo</label>
                <input id="reg_user" name="username" type="text" required value="<?= e($oldUsername) ?>" placeholder="Ej. carlos.lopez">
            </div>

            <div class="form-group">
                <label for="reg_pass">Contraseña (mínimo 8 caracteres)</label>
                <input id="reg_pass" name="password" type="password" minlength="8" required>
            </div>

            <div class="form-group">
                <label for="reg_pass2">Repetir contraseña</label>
                <input id="reg_pass2" name="password_confirm" type="password" minlength="8" required>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Enviar solicitud de acceso</button>
        </form>
    <?php endif; ?>

    <p class="auth-footer muted">Uso interno del sindicato · Protección de datos (RGPD)</p>
</div>
</body>
</html>
