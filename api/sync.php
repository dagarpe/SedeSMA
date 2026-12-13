<?php
/**
 * API de sincronización en vivo (accesible a todos los roles autenticados).
 * Devuelve KPIs globales, desglose por localidad, ritmo por hora, últimas marcas y marca de último cambio.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$user = require_auth_api($pdo, ['usuario', 'representante', 'admin']);

// 1. Resumen global y último cambio
$summary = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN ha_votado = 1 THEN 1 ELSE 0 END), 0) AS votados,
        COALESCE(SUM(CASE WHEN ha_votado = 0 THEN 1 ELSE 0 END), 0) AS pendientes,
        MAX(updated_at) AS last_change_at
     FROM afiliados"
)->fetch();

$total = (int)($summary['total'] ?? 0);
$votados = (int)($summary['votados'] ?? 0);
$pendientes = (int)($summary['pendientes'] ?? 0);
$porcentaje = $total > 0 ? round(($votados / $total) * 100, 1) : 0.0;

// 2. Desglose por localidad
$byLocalidad = $pdo->query(
    "SELECT
        CASE WHEN TRIM(localidad) = '' THEN 'Sin localidad' ELSE localidad END AS localidad,
        COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN ha_votado = 1 THEN 1 ELSE 0 END), 0) AS votados,
        COALESCE(SUM(CASE WHEN ha_votado = 0 THEN 1 ELSE 0 END), 0) AS pendientes
     FROM afiliados
     GROUP BY CASE WHEN TRIM(localidad) = '' THEN 'Sin localidad' ELSE localidad END
     ORDER BY localidad ASC"
)->fetchAll();

foreach ($byLocalidad as &$row) {
    $row['total'] = (int)$row['total'];
    $row['votados'] = (int)$row['votados'];
    $row['pendientes'] = (int)$row['pendientes'];
    $row['porcentaje'] = $row['total'] > 0 ? round(($row['votados'] / $row['total']) * 100, 1) : 0.0;
}
unset($row);

// 3. Ritmo de participación por hora (franjas con actividad)
if (is_sqlite_db($pdo)) {
    $hourlySql = "SELECT
            strftime('%d/%m %H:00', votado_at) AS franja,
            strftime('%Y-%m-%d %H:00:00', votado_at) AS sort_key,
            COUNT(*) AS cantidad
         FROM afiliados
         WHERE ha_votado = 1 AND votado_at IS NOT NULL
         GROUP BY franja, sort_key
         ORDER BY sort_key ASC
         LIMIT 36";
} else {
    $hourlySql = "SELECT
            DATE_FORMAT(votado_at, '%d/%m %H:00') AS franja,
            DATE_FORMAT(votado_at, '%Y-%m-%d %H:00:00') AS sort_key,
            COUNT(*) AS cantidad
         FROM afiliados
         WHERE ha_votado = 1 AND votado_at IS NOT NULL
         GROUP BY franja, sort_key
         ORDER BY sort_key ASC
         LIMIT 36";
}
$hourly = $pdo->query($hourlySql)->fetchAll();

foreach ($hourly as &$h) {
    $h['cantidad'] = (int)$h['cantidad'];
}
unset($h);

// 4. Últimas 15 marcas registradas
$recent = $pdo->query(
    "SELECT
        a.id,
        a.nombre,
        a.apellidos,
        a.localidad,
        a.votado_at,
        COALESCE(u.full_name, 'Representante') AS votado_por_nombre
     FROM afiliados a
     LEFT JOIN users u ON u.id = a.votado_por
     WHERE a.ha_votado = 1 AND a.votado_at IS NOT NULL
     ORDER BY a.votado_at DESC
     LIMIT 15"
)->fetchAll();

// 5. Solicitudes pendientes (solo para el aviso al admin)
$pendingUsers = 0;
if (is_admin($user)) {
    $pendingUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'pendiente'")->fetchColumn();
}

$settings = get_all_settings($pdo);

json_response([
    'ok'             => true,
    'server_time'    => date('H:i:s'),
    'election_title' => $settings['election_title'] ?? 'Control de Participación Sindical',
    'last_change_at' => $summary['last_change_at'] ?? null,
    'summary'        => [
        'total'      => $total,
        'votados'    => $votados,
        'pendientes' => $pendientes,
        'porcentaje' => $porcentaje,
    ],
    'by_localidad'   => $byLocalidad,
    'hourly'         => $hourly,
    'recent_votes'   => $recent,
    'pending_users'  => $pendingUsers,
]);
