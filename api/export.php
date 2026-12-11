<?php
/**
 * API de exportación de informes (Excel .xlsx o CSV).
 * Solo Administrador (protección RGPD de listados de afiliados).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/xlsx.php';

$admin = require_auth_api($pdo, ['admin']);

$report = strtolower((string)($_GET['report'] ?? 'completo'));
$format = strtolower((string)($_GET['format'] ?? 'xlsx'));
$localidad = trim((string)($_GET['localidad'] ?? ''));
$stamp = date('Ymd_Hi');

if (!in_array($format, ['xlsx', 'csv'], true)) {
    $format = 'xlsx';
}

$send = function (string $baseName, array $headers, array $rows, string $sheetTitle) use ($format, $stamp): void {
    $file = "{$baseName}_{$stamp}.{$format}";
    if ($format === 'csv') {
        output_csv_download($file, $headers, $rows);
    }
    output_xlsx_download($file, $headers, $rows, $sheetTitle);
};

if ($report === 'localidades') {
    $rowsDb = $pdo->query(
        "SELECT
            CASE WHEN TRIM(localidad) = '' THEN 'Sin localidad' ELSE localidad END AS localidad,
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN ha_votado = 1 THEN 1 ELSE 0 END), 0) AS votados,
            COALESCE(SUM(CASE WHEN ha_votado = 0 THEN 1 ELSE 0 END), 0) AS pendientes
         FROM afiliados
         GROUP BY CASE WHEN TRIM(localidad) = '' THEN 'Sin localidad' ELSE localidad END
         ORDER BY localidad ASC"
    )->fetchAll();

    $outRows = [];
    $totAll = 0;
    $totVot = 0;
    $totPen = 0;
    foreach ($rowsDb as $r) {
        $t = (int)$r['total'];
        $v = (int)$r['votados'];
        $p = (int)$r['pendientes'];
        $pct = $t > 0 ? round(($v / $t) * 100, 1) . '%' : '0%';
        $outRows[] = [$r['localidad'], $t, $v, $p, $pct];
        $totAll += $t;
        $totVot += $v;
        $totPen += $p;
    }
    $totPct = $totAll > 0 ? round(($totVot / $totAll) * 100, 1) . '%' : '0%';
    $outRows[] = ['TOTAL GENERAL', $totAll, $totVot, $totPen, $totPct];

    log_audit($pdo, $admin, 'export_report', 'report', null, "Exportado resumen por localidades ({$format})");
    $send('resumen_localidades', ['Localidad', 'Total Censo', 'Han Votado', 'Pendientes', '% Participación'], $outRows, 'Localidades');
}

if ($report === 'auditoria') {
    $rowsDb = $pdo->query(
        'SELECT created_at, user_name, action, details, ip_address FROM audit_log ORDER BY id DESC LIMIT 10000'
    )->fetchAll();

    $outRows = [];
    foreach ($rowsDb as $r) {
        $outRows[] = [$r['created_at'], $r['user_name'], $r['action'], $r['details'], $r['ip_address']];
    }

    log_audit($pdo, $admin, 'export_report', 'report', null, "Exportado historial de auditoría ({$format})");
    $send('auditoria_elecciones', ['Fecha y Hora', 'Usuario', 'Acción', 'Detalle', 'IP'], $outRows, 'Auditoría');
}

// Informes sobre el censo: completo | pendientes | votantes
$where = [];
$params = [];
if ($report === 'pendientes') {
    $where[] = 'a.ha_votado = 0';
    $baseName = 'afiliados_pendientes';
    $sheetTitle = 'Pendientes';
} elseif ($report === 'votantes') {
    $where[] = 'a.ha_votado = 1';
    $baseName = 'afiliados_votantes';
    $sheetTitle = 'Votantes';
} else {
    $baseName = 'censo_completo';
    $sheetTitle = 'Censo Completo';
}

if ($localidad !== '') {
    if ($localidad === '__SIN_LOCALIDAD__') {
        $where[] = "TRIM(a.localidad) = ''";
    } else {
        $where[] = 'a.localidad = :loc';
        $params[':loc'] = $localidad;
    }
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$stmt = $pdo->prepare(
    "SELECT
        a.nombre, a.apellidos, a.dni, a.localidad, a.observaciones,
        a.ha_votado, a.votado_at, COALESCE(u.full_name, '') AS votado_por_nombre
     FROM afiliados a
     LEFT JOIN users u ON u.id = a.votado_por
     {$whereSql}
     ORDER BY a.localidad ASC, a.apellidos ASC, a.nombre ASC"
);
$stmt->execute($params);
$rowsDb = $stmt->fetchAll();

$outRows = [];
foreach ($rowsDb as $r) {
    $outRows[] = [
        $r['nombre'],
        $r['apellidos'],
        $r['dni'],
        $r['localidad'],
        $r['observaciones'],
        ((int)$r['ha_votado'] === 1) ? 'Sí' : 'No',
        $r['votado_at'] ?? '',
        $r['votado_por_nombre'],
    ];
}

log_audit($pdo, $admin, 'export_report', 'report', null, "Exportado informe {$baseName} ({$format}, " . count($outRows) . " filas)");
$send(
    $baseName,
    ['Nombre', 'Apellidos', 'DNI', 'Localidad', 'Observaciones', 'Ha Votado', 'Fecha/Hora Voto', 'Marcado Por'],
    $outRows,
    $sheetTitle
);
