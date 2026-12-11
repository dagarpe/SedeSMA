<?php
require_once __DIR__ . '/src/bootstrap.php';

$user = get_authenticated_user($pdo);
if ($user) {
    log_audit($pdo, $user, 'logout', 'user', (int)$user['id'], 'Cierre de sesión');
}
logout_session();
header('Location: login.php');
exit;
