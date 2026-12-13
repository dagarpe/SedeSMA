<?php
/**
 * API de configuración general y operaciones de mantenimiento/RGPD (solo Administrador).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$admin = require_auth_api($pdo, ['admin']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    json_response(['ok' => true, 'settings' => get_all_settings($pdo)]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

require_csrf_api();
$input = get_json_input();
$action = (string)($input['action'] ?? 'save');

if ($action === 'save') {
    $title = trim((string)($input['election_title'] ?? ''));
    $allowReg = !empty($input['allow_registration']) ? '1' : '0';

    if (strlen($title) < 3 || strlen($title) > 120) {
        json_response(['ok' => false, 'error' => 'El título debe tener entre 3 y 120 caracteres.'], 422);
    }

    set_setting($pdo, 'election_title', $title);
    set_setting($pdo, 'allow_registration', $allowReg);

    log_audit($pdo, $admin, 'settings_update', 'settings', null, "Título: {$title} | Auto-registro: {$allowReg}");
    json_response(['ok' => true, 'message' => 'Configuración guardada.']);
}

if ($action === 'reset_votes') {
    $confirm = strtoupper(trim((string)($input['confirm'] ?? '')));
    if ($confirm !== 'REINICIAR') {
        json_response(['ok' => false, 'error' => 'Escribe REINICIAR para confirmar el reinicio de votos.'], 422);
    }

    $upd = $pdo->prepare('UPDATE afiliados SET ha_votado = 0, votado_at = NULL, votado_por = NULL, updated_at = :u WHERE ha_votado = 1');
    $upd->execute([':u' => now_sql()]);
    $affected = $upd->rowCount();
    log_audit($pdo, $admin, 'votes_reset', 'afiliados', null, "Todas las marcas de voto reiniciadas ({$affected} registros).");
    json_response(['ok' => true, 'message' => "Se han reiniciado {$affected} marcas de voto."]);
}

if ($action === 'purge_census') {
    $confirm = strtoupper(trim((string)($input['confirm'] ?? '')));
    if ($confirm !== 'BORRAR') {
        json_response(['ok' => false, 'error' => 'Escribe BORRAR para confirmar la eliminación completa del censo.'], 422);
    }

    $count = (int)$pdo->query('SELECT COUNT(*) FROM afiliados')->fetchColumn();
    $pdo->exec('DELETE FROM afiliados');
    log_audit($pdo, $admin, 'census_purge', 'afiliados', null, "Censo purgado por completo por RGPD ({$count} afiliados eliminados).");
    json_response(['ok' => true, 'message' => "Censo eliminado por completo ({$count} registros borrados)."]);
}

json_response(['ok' => false, 'error' => 'Acción no reconocida.'], 400);
