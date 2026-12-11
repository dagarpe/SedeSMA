<?php
/**
 * Autenticación, sesiones seguras, CSRF, control de roles y protección contra fuerza bruta.
 */

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $secure = is_https_request();
    session_name('SIND_ELEC_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function get_csrf_token(): string
{
    start_secure_session();
    return (string)($_SESSION['csrf_token'] ?? '');
}

function verify_csrf_token(?string $token = null): bool
{
    start_secure_session();
    $provided = $token ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
    $expected = (string)($_SESSION['csrf_token'] ?? '');
    if ($expected === '' || !is_string($provided) || $provided === '') {
        return false;
    }
    return hash_equals($expected, $provided);
}

function require_csrf_api(): void
{
    if (!verify_csrf_token()) {
        json_response(['ok' => false, 'error' => 'Sesión o token de seguridad caducado. Recarga la página.'], 403);
    }
}

/**
 * Devuelve el usuario autenticado y activo (refrescado desde BD para reflejar cambios de rol/bloqueo al instante).
 */
function get_authenticated_user(PDO $pdo): ?array
{
    start_secure_session();
    $userId = $_SESSION['user_id'] ?? null;
    if (!$userId) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT id, username, full_name, role, status, last_login_at
         FROM users WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => (int)$userId]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'activo') {
        logout_session();
        return null;
    }

    return $user;
}

function require_auth_page(PDO $pdo): array
{
    $user = get_authenticated_user($pdo);
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    return $user;
}

function require_auth_api(PDO $pdo, array $allowedRoles = ['usuario', 'representante', 'admin']): array
{
    $user = get_authenticated_user($pdo);
    if (!$user) {
        json_response(['ok' => false, 'error' => 'No autenticado. Inicia sesión de nuevo.'], 401);
    }
    if (!in_array($user['role'], $allowedRoles, true)) {
        json_response(['ok' => false, 'error' => 'No tienes permisos para realizar esta acción.'], 403);
    }
    return $user;
}

function can_vote(array $user): bool
{
    return in_array($user['role'] ?? '', ['representante', 'admin'], true);
}

function is_admin(array $user): bool
{
    return ($user['role'] ?? '') === 'admin';
}

function is_login_rate_limited(PDO $pdo, string $ip): bool
{
    // Limpieza ligera de intentos antiguos (> 1 día)
    $dayAgo = date('Y-m-d H:i:s', time() - 86400);
    $clean = $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < :cutoff');
    $clean->execute([':cutoff' => $dayAgo]);

    $window = date('Y-m-d H:i:s', time() - 900);
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE ip_address = :ip AND attempted_at >= :window'
    );
    $stmt->execute([':ip' => $ip, ':window' => $window]);
    return ((int)$stmt->fetchColumn()) >= 10;
}

function record_failed_login(PDO $pdo, string $ip, string $username): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO login_attempts (ip_address, username, attempted_at) VALUES (:ip, :username, :at)'
    );
    $stmt->execute([
        ':ip'       => $ip,
        ':username' => substr($username, 0, 80),
        ':at'       => now_sql(),
    ]);
}

function clear_login_attempts(PDO $pdo, string $ip): void
{
    $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE ip_address = :ip');
    $stmt->execute([':ip' => $ip]);
}

function attempt_login(PDO $pdo, string $username, string $password): array
{
    $ip = get_client_ip();
    $usernameClean = trim(function_exists('mb_strtolower') ? mb_strtolower($username, 'UTF-8') : strtolower($username));

    if ($usernameClean === '' || $password === '') {
        return ['ok' => false, 'error' => 'Introduce tu usuario y contraseña.'];
    }

    if (is_login_rate_limited($pdo, $ip)) {
        return ['ok' => false, 'error' => 'Demasiados intentos fallidos. Espera 15 minutos e inténtalo de nuevo.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(username) = :u LIMIT 1');
    $stmt->execute([':u' => $usernameClean]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, (string)$user['password_hash'])) {
        record_failed_login($pdo, $ip, $usernameClean);
        return ['ok' => false, 'error' => 'Usuario o contraseña incorrectos.'];
    }

    if ($user['status'] === 'pendiente') {
        return ['ok' => false, 'error' => 'Tu cuenta está pendiente de validación por un administrador.'];
    }

    if ($user['status'] !== 'activo') {
        return ['ok' => false, 'error' => 'Tu cuenta está desactivada. Contacta con un administrador.'];
    }

    clear_login_attempts($pdo, $ip);
    start_secure_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    $upd = $pdo->prepare('UPDATE users SET last_login_at = :now WHERE id = :id');
    $upd->execute([':now' => now_sql(), ':id' => (int)$user['id']]);

    log_audit($pdo, $user, 'login_ok', 'user', (int)$user['id'], 'Inicio de sesión correcto');

    return ['ok' => true, 'user' => $user];
}

function register_pending_user(PDO $pdo, string $fullName, string $username, string $password): array
{
    $settings = get_all_settings($pdo);
    if (($settings['allow_registration'] ?? '1') !== '1') {
        return ['ok' => false, 'error' => 'El registro público está desactivado. Pide acceso a un administrador.'];
    }

    $fullName = trim($fullName);
    $usernameClean = trim(function_exists('mb_strtolower') ? mb_strtolower($username, 'UTF-8') : strtolower($username));

    if (strlen($fullName) < 3 || strlen($fullName) > 120) {
        return ['ok' => false, 'error' => 'Indica tu nombre completo (entre 3 y 120 caracteres).'];
    }
    if (!preg_match('/^[a-z0-9._@+\-]{3,80}$/', $usernameClean)) {
        return ['ok' => false, 'error' => 'El usuario debe tener entre 3 y 80 caracteres (letras, números, correo o . _ -).'];
    }
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => 'La contraseña debe tener al menos 8 caracteres.'];
    }

    $exists = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = :u LIMIT 1');
    $exists->execute([':u' => $usernameClean]);
    if ($exists->fetch()) {
        return ['ok' => false, 'error' => 'Ese nombre de usuario ya está registrado.'];
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare(
        "INSERT INTO users (username, full_name, password_hash, role, status, created_at)
         VALUES (:u, :fn, :ph, 'usuario', 'pendiente', :now)"
    );
    $stmt->execute([
        ':u'   => $usernameClean,
        ':fn'  => $fullName,
        ':ph'  => $hash,
        ':now' => now_sql(),
    ]);
    $newId = (int)$pdo->lastInsertId();

    log_audit($pdo, null, 'user_register', 'user', $newId, "Solicitud de acceso registrada: {$fullName} ({$usernameClean})");

    return ['ok' => true, 'id' => $newId];
}

function logout_session(): void
{
    start_secure_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}
