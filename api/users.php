<?php
/**
 * API de gestión de usuarios (solo Administrador).
 * Soporta: listar, crear manualmente, aprobar/rechazar pendientes, cambiar rol/estado, resetear contraseña y eliminar.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$admin = require_auth_api($pdo, ['admin']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $stmt = $pdo->query(
        "SELECT u.id, u.username, u.full_name, u.role, u.status, u.created_at, u.approved_at, u.last_login_at,
                a.full_name AS approved_by_name
         FROM users u
         LEFT JOIN users a ON a.id = u.approved_by
         ORDER BY CASE u.status WHEN 'pendiente' THEN 1 WHEN 'activo' THEN 2 ELSE 3 END, u.created_at DESC"
    );
    json_response(['ok' => true, 'users' => $stmt->fetchAll()]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

require_csrf_api();
$input = get_json_input();
$action = (string)($input['action'] ?? '');

$validRoles = ['usuario', 'representante', 'admin'];
$validStatuses = ['pendiente', 'activo', 'bloqueado'];

if ($action === 'create') {
    $fullName = trim((string)($input['full_name'] ?? ''));
    $username = trim(function_exists('mb_strtolower') ? mb_strtolower((string)($input['username'] ?? ''), 'UTF-8') : strtolower((string)($input['username'] ?? '')));
    $password = (string)($input['password'] ?? '');
    $role = (string)($input['role'] ?? 'representante');

    if (strlen($fullName) < 3 || strlen($fullName) > 120) {
        json_response(['ok' => false, 'error' => 'Indica un nombre completo válido (3-120 caracteres).'], 422);
    }
    if (!preg_match('/^[a-z0-9._@+\-]{3,80}$/', $username)) {
        json_response(['ok' => false, 'error' => 'Usuario no válido (3-80 caracteres: letras, números, correo o . _ -).'], 422);
    }
    if (strlen($password) < 8) {
        json_response(['ok' => false, 'error' => 'La contraseña debe tener al menos 8 caracteres.'], 422);
    }
    if (!in_array($role, $validRoles, true)) {
        json_response(['ok' => false, 'error' => 'Rol no válido.'], 422);
    }

    $exists = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = :u LIMIT 1');
    $exists->execute([':u' => $username]);
    if ($exists->fetch()) {
        json_response(['ok' => false, 'error' => 'Ya existe un usuario con ese identificador.'], 409);
    }

    $now = now_sql();
    $stmt = $pdo->prepare(
        "INSERT INTO users (username, full_name, password_hash, role, status, created_at, approved_by, approved_at)
         VALUES (:u, :fn, :ph, :r, 'activo', :c, :ab, :ap)"
    );
    $stmt->execute([
        ':u'  => $username,
        ':fn' => $fullName,
        ':ph' => password_hash($password, PASSWORD_DEFAULT),
        ':r'  => $role,
        ':c'  => $now,
        ':ab' => (int)$admin['id'],
        ':ap' => $now,
    ]);
    $newId = (int)$pdo->lastInsertId();

    log_audit($pdo, $admin, 'user_create', 'user', $newId, "Usuario creado manualmente: {$fullName} ({$username}) con rol {$role}");
    json_response(['ok' => true, 'id' => $newId, 'message' => 'Usuario creado y activado correctamente.']);
}

if ($action === 'approve') {
    $id = (int)($input['id'] ?? 0);
    $role = (string)($input['role'] ?? 'representante');
    if ($id <= 0 || !in_array($role, $validRoles, true)) {
        json_response(['ok' => false, 'error' => 'Datos de aprobación no válidos.'], 422);
    }

    $targetStmt = $pdo->prepare('SELECT id, username, full_name, status FROM users WHERE id = :id LIMIT 1');
    $targetStmt->execute([':id' => $id]);
    $target = $targetStmt->fetch();
    if (!$target) {
        json_response(['ok' => false, 'error' => 'Usuario no encontrado.'], 404);
    }

    $upd = $pdo->prepare(
        "UPDATE users SET status = 'activo', role = :r, approved_by = :ab, approved_at = :ap WHERE id = :id"
    );
    $upd->execute([':r' => $role, ':ab' => (int)$admin['id'], ':ap' => now_sql(), ':id' => $id]);

    log_audit($pdo, $admin, 'user_approve', 'user', $id, "Aprobado {$target['full_name']} ({$target['username']}) como {$role}");
    json_response(['ok' => true, 'message' => "Cuenta aprobada con rol {$role}."]);
}

if ($action === 'update') {
    $id = (int)($input['id'] ?? 0);
    $role = (string)($input['role'] ?? '');
    $status = (string)($input['status'] ?? '');
    $fullName = trim((string)($input['full_name'] ?? ''));

    if ($id <= 0 || !in_array($role, $validRoles, true) || !in_array($status, $validStatuses, true)) {
        json_response(['ok' => false, 'error' => 'Parámetros de actualización no válidos.'], 422);
    }

    // Evitar que el último admin activo se quite el rol o se bloquee a sí mismo
    if ($id === (int)$admin['id'] && ($role !== 'admin' || $status !== 'activo')) {
        json_response(['ok' => false, 'error' => 'No puedes quitarte el rol de administrador ni bloquearte a ti mismo.'], 422);
    }

    $targetStmt = $pdo->prepare('SELECT id, username, full_name, role, status FROM users WHERE id = :id LIMIT 1');
    $targetStmt->execute([':id' => $id]);
    $target = $targetStmt->fetch();
    if (!$target) {
        json_response(['ok' => false, 'error' => 'Usuario no encontrado.'], 404);
    }

    if ($target['role'] === 'admin' && ($role !== 'admin' || $status !== 'activo')) {
        $activeAdmins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'activo'")->fetchColumn();
        if ($activeAdmins <= 1) {
            json_response(['ok' => false, 'error' => 'Debe quedar al menos un administrador activo en el sistema.'], 422);
        }
    }

    $newName = strlen($fullName) >= 3 ? substr($fullName, 0, 120) : $target['full_name'];
    $upd = $pdo->prepare(
        'UPDATE users SET full_name = :fn, role = :r, status = :s WHERE id = :id'
    );
    $upd->execute([':fn' => $newName, ':r' => $role, ':s' => $status, ':id' => $id]);

    log_audit($pdo, $admin, 'user_update', 'user', $id, "Actualizado {$target['username']}: rol={$role}, estado={$status}");
    json_response(['ok' => true, 'message' => 'Usuario actualizado.']);
}

if ($action === 'reset_password') {
    $id = (int)($input['id'] ?? 0);
    $newPass = (string)($input['password'] ?? '');
    if ($id <= 0 || strlen($newPass) < 8) {
        json_response(['ok' => false, 'error' => 'La nueva contraseña debe tener al menos 8 caracteres.'], 422);
    }

    $targetStmt = $pdo->prepare('SELECT id, username, full_name FROM users WHERE id = :id LIMIT 1');
    $targetStmt->execute([':id' => $id]);
    $target = $targetStmt->fetch();
    if (!$target) {
        json_response(['ok' => false, 'error' => 'Usuario no encontrado.'], 404);
    }

    $upd = $pdo->prepare('UPDATE users SET password_hash = :ph WHERE id = :id');
    $upd->execute([':ph' => password_hash($newPass, PASSWORD_DEFAULT), ':id' => $id]);

    log_audit($pdo, $admin, 'user_reset_password', 'user', $id, "Contraseña restablecida para {$target['username']}");
    json_response(['ok' => true, 'message' => 'Contraseña actualizada correctamente.']);
}

if ($action === 'delete') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        json_response(['ok' => false, 'error' => 'Usuario no válido.'], 422);
    }
    if ($id === (int)$admin['id']) {
        json_response(['ok' => false, 'error' => 'No puedes eliminar tu propia cuenta.'], 422);
    }

    $targetStmt = $pdo->prepare('SELECT id, username, full_name, role, status FROM users WHERE id = :id LIMIT 1');
    $targetStmt->execute([':id' => $id]);
    $target = $targetStmt->fetch();
    if (!$target) {
        json_response(['ok' => false, 'error' => 'Usuario no encontrado.'], 404);
    }

    if ($target['role'] === 'admin' && $target['status'] === 'activo') {
        $activeAdmins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'activo'")->fetchColumn();
        if ($activeAdmins <= 1) {
            json_response(['ok' => false, 'error' => 'No se puede eliminar al último administrador activo.'], 422);
        }
    }

    $del = $pdo->prepare('DELETE FROM users WHERE id = :id');
    $del->execute([':id' => $id]);

    log_audit($pdo, $admin, 'user_delete', 'user', $id, "Usuario eliminado/rechazado: {$target['full_name']} ({$target['username']})");
    json_response(['ok' => true, 'message' => 'Usuario eliminado.']);
}

json_response(['ok' => false, 'error' => 'Acción no reconocida.'], 400);
