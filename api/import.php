<?php
/**
 * API de importación de listados de afiliados (Excel .xlsx o CSV) y descarga de plantillas.
 * Solo Administrador.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/xlsx.php';

$admin = require_auth_api($pdo, ['admin']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Descarga de plantilla de ejemplo
if ($method === 'GET' && isset($_GET['template'])) {
    $tpl = strtolower((string)$_GET['template']);
    $headers = ['Nombre', 'Apellidos', 'DNI', 'Localidad', 'Observaciones'];
    $sample = [
        ['María', 'García López', '12345678A', 'Madrid', 'Turno de mañana'],
        ['Carlos', 'Martín Ruiz', '87654321B', 'Valencia', 'Delegado de sección'],
    ];
    if ($tpl === 'csv') {
        output_csv_download('plantilla_afiliados.csv', $headers, $sample);
    }
    output_xlsx_download('plantilla_afiliados.xlsx', $headers, $sample, 'Plantilla');
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

require_csrf_api();

if (empty($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    json_response(['ok' => false, 'error' => 'Selecciona un archivo Excel (.xlsx) o CSV válido (máximo 10 MB).'], 422);
}

if ((int)($_FILES['file']['size'] ?? 0) > 10 * 1024 * 1024) {
    json_response(['ok' => false, 'error' => 'El archivo supera el límite máximo permitido de 10 MB.'], 422);
}

$tmpPath = (string)$_FILES['file']['tmp_name'];
$origName = (string)$_FILES['file']['name'];
$mode = (string)($_POST['mode'] ?? 'preview'); // preview | commit
$strategy = (string)($_POST['strategy'] ?? 'upsert_dni'); // upsert_dni | append | replace

try {
    $rawRows = parse_spreadsheet_file($tmpPath, $origName);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 422);
}

if (count($rawRows) < 2) {
    json_response(['ok' => false, 'error' => 'El archivo no contiene filas suficientes (debe tener fila de cabeceras y al menos un afiliado).'], 422);
}

// Detectar cabeceras de forma flexible
$headerRow = array_shift($rawRows);
$map = [
    'nombre'        => null,
    'apellidos'     => null,
    'dni'           => null,
    'localidad'     => null,
    'observaciones' => null,
];

$aliases = [
    'nombre'        => ['nombre', 'nombres', 'name'],
    'apellidos'     => ['apellidos', 'apellido', 'surname', 'apellidos y nombre'],
    'dni'           => ['dni', 'nif', 'nie', 'documento', 'dni/nie', 'dni/nif', 'identificador'],
    'localidad'     => ['localidad', 'municipio', 'ciudad', 'poblacion', 'centro', 'sede', 'provincia'],
    'observaciones' => ['observaciones', 'observacion', 'notas', 'nota', 'comentarios', 'comentario'],
];

foreach ($headerRow as $colIdx => $colTitle) {
    $norm = normalize_search_text((string)$colTitle);
    foreach ($aliases as $field => $candidates) {
        if ($map[$field] === null && in_array($norm, $candidates, true)) {
            $map[$field] = $colIdx;
            break;
        }
    }
}

// Si no coincidió ninguna cabecera, asumir orden estándar (Nombre, Apellidos, DNI, Localidad, Observaciones)
if ($map['nombre'] === null && $map['apellidos'] === null) {
    $map = [
        'nombre'        => 0,
        'apellidos'     => 1,
        'dni'           => 2,
        'localidad'     => 3,
        'observaciones' => 4,
    ];
    // Reincorporar la primera fila como dato solo si no parecía una cabecera
    $firstNorm = normalize_search_text((string)($headerRow[0] ?? ''));
    if ($firstNorm !== 'nombre' && $firstNorm !== '') {
        array_unshift($rawRows, $headerRow);
    }
}

$parsed = [];
$skippedEmpty = 0;
$seenDnis = [];
$duplicateDnisInFile = 0;

foreach ($rawRows as $r) {
    $nombre = $map['nombre'] !== null ? trim((string)($r[$map['nombre']] ?? '')) : '';
    $apellidos = $map['apellidos'] !== null ? trim((string)($r[$map['apellidos']] ?? '')) : '';
    $dni = $map['dni'] !== null ? normalize_dni((string)($r[$map['dni']] ?? '')) : '';
    $localidad = $map['localidad'] !== null ? trim((string)($r[$map['localidad']] ?? '')) : '';
    $observaciones = $map['observaciones'] !== null ? trim((string)($r[$map['observaciones']] ?? '')) : '';

    if ($nombre === '' && $apellidos === '' && $dni === '') {
        $skippedEmpty++;
        continue;
    }

    if ($dni !== '') {
        if (isset($seenDnis[$dni])) {
            $duplicateDnisInFile++;
        }
        $seenDnis[$dni] = true;
    }

    $parsed[] = [
        'nombre'        => substr($nombre, 0, 120),
        'apellidos'     => substr($apellidos, 0, 160),
        'dni'           => $dni,
        'localidad'     => substr($localidad, 0, 120),
        'observaciones' => $observaciones,
    ];
}

if (count($parsed) === 0) {
    json_response(['ok' => false, 'error' => 'No se encontraron registros válidos en el archivo.'], 422);
}

// Comprobar cuántos DNIs del archivo ya existen en BD
$existingDnis = [];
if (!empty($seenDnis)) {
    $rowsDb = $pdo->query("SELECT id, dni FROM afiliados WHERE dni <> ''")->fetchAll();
    foreach ($rowsDb as $dbRow) {
        $existingDnis[strtoupper((string)$dbRow['dni'])] = (int)$dbRow['id'];
    }
}

$matchingExisting = 0;
foreach ($parsed as $row) {
    if ($row['dni'] !== '' && isset($existingDnis[$row['dni']])) {
        $matchingExisting++;
    }
}

if ($mode === 'preview') {
    json_response([
        'ok'                     => true,
        'filename'               => $origName,
        'total_valid'            => count($parsed),
        'skipped_empty'          => $skippedEmpty,
        'duplicate_dnis_in_file' => $duplicateDnisInFile,
        'matching_existing_dni'  => $matchingExisting,
        'detected_columns'       => $map,
        'preview'                => array_slice($parsed, 0, 8),
    ]);
}

// Modo commit: ejecutar importación dentro de transacción
if (!in_array($strategy, ['upsert_dni', 'append', 'replace'], true)) {
    $strategy = 'upsert_dni';
}

$inserted = 0;
$updated = 0;

$pdo->beginTransaction();
try {
    if ($strategy === 'replace') {
        $pdo->exec('DELETE FROM afiliados');
        $existingDnis = [];
    }

    $now = now_sql();
    $insertStmt = $pdo->prepare(
        'INSERT INTO afiliados (nombre, apellidos, dni, localidad, observaciones, search_text, created_at, updated_at)
         VALUES (:n, :a, :d, :l, :o, :s, :c, :u)'
    );
    $updateStmt = $pdo->prepare(
        'UPDATE afiliados
         SET nombre = :n, apellidos = :a, localidad = :l, observaciones = :o, search_text = :s, updated_at = :u
         WHERE id = :id'
    );

    foreach ($parsed as $row) {
        $searchText = build_affiliate_search_text(
            $row['nombre'],
            $row['apellidos'],
            $row['dni'],
            $row['localidad'],
            $row['observaciones']
        );

        if ($strategy === 'upsert_dni' && $row['dni'] !== '' && isset($existingDnis[$row['dni']])) {
            $updateStmt->execute([
                ':n'  => $row['nombre'],
                ':a'  => $row['apellidos'],
                ':l'  => $row['localidad'],
                ':o'  => $row['observaciones'],
                ':s'  => $searchText,
                ':u'  => $now,
                ':id' => $existingDnis[$row['dni']],
            ]);
            $updated++;
        } else {
            $insertStmt->execute([
                ':n' => $row['nombre'],
                ':a' => $row['apellidos'],
                ':d' => $row['dni'],
                ':l' => $row['localidad'],
                ':o' => $row['observaciones'],
                ':s' => $searchText,
                ':c' => $now,
                ':u' => $now,
            ]);
            $newId = (int)$pdo->lastInsertId();
            if ($row['dni'] !== '') {
                $existingDnis[$row['dni']] = $newId;
            }
            $inserted++;
        }
    }

    $pdo->commit();

    log_audit(
        $pdo,
        $admin,
        'import_census',
        'afiliados',
        null,
        "Archivo: {$origName} | Modo: {$strategy} | Insertados: {$inserted}, Actualizados: {$updated}"
    );

    json_response([
        'ok'       => true,
        'inserted' => $inserted,
        'updated'  => $updated,
        'message'  => "Importación completada: {$inserted} nuevos y {$updated} actualizados.",
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['ok' => false, 'error' => 'Error durante la importación: ' . $e->getMessage()], 500);
}
