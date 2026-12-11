<?php
/**
 * API de censo de afiliados y marcado de votos.
 * GET: listado paginado con búsqueda insensible a tildes y filtros (todos los roles).
 * POST toggle_vote: marcar o desmarcar voto (representante y admin).
 * POST create / update / delete: administración del censo (solo admin).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $user = require_auth_api($pdo, ['usuario', 'representante', 'admin']);

    $q = trim((string)($_GET['q'] ?? ''));
    $estado = (string)($_GET['estado'] ?? 'todos');
    $localidad = trim((string)($_GET['localidad'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 50)));
    $offset = ($page - 1) * $perPage;

    $where = [];
    $params = [];

    if ($estado === 'pendientes') {
        $where[] = 'a.ha_votado = 0';
    } elseif ($estado === 'votados') {
        $where[] = 'a.ha_votado = 1';
    }

    if ($localidad !== '') {
        if ($localidad === '__SIN_LOCALIDAD__') {
            $where[] = "TRIM(a.localidad) = ''";
        } else {
            $where[] = 'a.localidad = :localidad';
            $params[':localidad'] = $localidad;
        }
    }

    if ($q !== '') {
        $normalized = normalize_search_text($q);
        $terms = array_values(array_filter(explode(' ', $normalized), fn($t) => $t !== ''));
        foreach (array_slice($terms, 0, 6) as $idx => $term) {
            $paramName = ':term_' . $idx;
            $where[] = "a.search_text LIKE {$paramName}";
            $params[$paramName] = '%' . $term . '%';
        }
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM afiliados a {$whereSql}");
    $countStmt->execute($params);
    $totalFiltered = (int)$countStmt->fetchColumn();

    $sql = "SELECT
                a.id, a.nombre, a.apellidos, a.dni, a.localidad, a.observaciones,
                a.ha_votado, a.votado_at, a.votado_por,
                COALESCE(u.full_name, '') AS votado_por_nombre
            FROM afiliados a
            LEFT JOIN users u ON u.id = a.votado_por
            {$whereSql}
            ORDER BY a.apellidos ASC, a.nombre ASC, a.id ASC
            LIMIT :limit OFFSET :offset";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['ha_votado'] = (int)$r['ha_votado'];
    }
    unset($r);

    // Localidades disponibles para el desplegable
    $locRows = $pdo->query(
        "SELECT DISTINCT localidad FROM afiliados ORDER BY localidad ASC"
    )->fetchAll(PDO::FETCH_COLUMN);

    $localidades = [];
    $hasEmptyLoc = false;
    foreach ($locRows as $loc) {
        if (trim((string)$loc) === '') {
            $hasEmptyLoc = true;
        } else {
            $localidades[] = (string)$loc;
        }
    }

    json_response([
        'ok'             => true,
        'items'          => $rows,
        'total_filtered' => $totalFiltered,
        'page'           => $page,
        'per_page'       => $perPage,
        'total_pages'    => max(1, (int)ceil($totalFiltered / $perPage)),
        'localidades'    => $localidades,
        'has_empty_loc'  => $hasEmptyLoc,
    ]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

require_csrf_api();
$input = get_json_input();
$action = (string)($input['action'] ?? '');

if ($action === 'toggle_vote') {
    $user = require_auth_api($pdo, ['representante', 'admin']);
    $id = (int)($input['id'] ?? 0);
    $targetState = isset($input['ha_votado']) ? ((int)$input['ha_votado'] ? 1 : 0) : null;

    if ($id <= 0 || $targetState === null) {
        json_response(['ok' => false, 'error' => 'Datos de votación no válidos.'], 422);
    }

    $pdo->beginTransaction();
    try {
        $lockClause = is_sqlite_db($pdo) ? '' : ' FOR UPDATE';
        $stmt = $pdo->prepare(
            "SELECT a.*, COALESCE(u.full_name, 'otro representante') AS votado_por_nombre
             FROM afiliados a
             LEFT JOIN users u ON u.id = a.votado_por
             WHERE a.id = :id{$lockClause}"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if (!$row) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'Afiliado no encontrado.'], 404);
        }

        // Control de concurrencia: avisar si otro representante ya aplicó el mismo cambio hace segundos
        if ((int)$row['ha_votado'] === $targetState) {
            $pdo->rollBack();
            $who = $row['votado_por_nombre'] ?? 'otro representante';
            $when = $row['votado_at'] ? date('H:i:s', strtotime((string)$row['votado_at'])) : '';
            $msg = $targetState === 1
                ? "Este afiliado ya había sido marcado como votado por {$who}" . ($when ? " a las {$when}." : '.')
                : 'Este afiliado ya figura como pendiente.';
            json_response([
                'ok'       => false,
                'conflict' => true,
                'error'    => $msg,
                'item'     => [
                    'id'                => (int)$row['id'],
                    'ha_votado'         => (int)$row['ha_votado'],
                    'votado_at'         => $row['votado_at'],
                    'votado_por_nombre' => $row['ha_votado'] ? $who : '',
                ],
            ], 409);
        }

        $now = now_sql();
        if ($targetState === 1) {
            $upd = $pdo->prepare(
                'UPDATE afiliados SET ha_votado = 1, votado_at = :now1, votado_por = :uid, updated_at = :now2 WHERE id = :id'
            );
            $upd->execute([':now1' => $now, ':uid' => (int)$user['id'], ':now2' => $now, ':id' => $id]);
            log_audit(
                $pdo,
                $user,
                'vote_mark',
                'afiliado',
                $id,
                "Voto marcado: {$row['nombre']} {$row['apellidos']} ({$row['dni']})"
            );
        } else {
            $upd = $pdo->prepare(
                'UPDATE afiliados SET ha_votado = 0, votado_at = NULL, votado_por = NULL, updated_at = :now WHERE id = :id'
            );
            $upd->execute([':now' => $now, ':id' => $id]);
            log_audit(
                $pdo,
                $user,
                'vote_unmark',
                'afiliado',
                $id,
                "Voto desmarcado: {$row['nombre']} {$row['apellidos']} ({$row['dni']})"
            );
        }

        $pdo->commit();

        $fresh = $pdo->prepare(
            "SELECT a.id, a.nombre, a.apellidos, a.dni, a.localidad, a.observaciones,
                    a.ha_votado, a.votado_at, COALESCE(u.full_name, '') AS votado_por_nombre
             FROM afiliados a
             LEFT JOIN users u ON u.id = a.votado_por
             WHERE a.id = :id"
        );
        $fresh->execute([':id' => $id]);
        $item = $fresh->fetch();
        $item['id'] = (int)$item['id'];
        $item['ha_votado'] = (int)$item['ha_votado'];

        json_response([
            'ok'      => true,
            'message' => $targetState === 1 ? 'Voto registrado correctamente.' : 'Marca de voto anulada.',
            'item'    => $item,
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_response(['ok' => false, 'error' => 'Error al guardar el estado del voto.'], 500);
    }
}

// A partir de aquí solo Administrador
$admin = require_auth_api($pdo, ['admin']);

if ($action === 'create' || $action === 'update') {
    $id = (int)($input['id'] ?? 0);
    $nombre = trim((string)($input['nombre'] ?? ''));
    $apellidos = trim((string)($input['apellidos'] ?? ''));
    $dni = normalize_dni((string)($input['dni'] ?? ''));
    $localidad = trim((string)($input['localidad'] ?? ''));
    $observaciones = trim((string)($input['observaciones'] ?? ''));

    if ($nombre === '' && $apellidos === '') {
        json_response(['ok' => false, 'error' => 'Indica al menos el nombre o los apellidos del afiliado.'], 422);
    }

    $nombre = substr($nombre, 0, 120);
    $apellidos = substr($apellidos, 0, 160);
    $localidad = substr($localidad, 0, 120);
    $searchText = build_affiliate_search_text($nombre, $apellidos, $dni, $localidad, $observaciones);

    $now = now_sql();
    if ($action === 'create') {
        $stmt = $pdo->prepare(
            'INSERT INTO afiliados (nombre, apellidos, dni, localidad, observaciones, search_text, created_at, updated_at)
             VALUES (:n, :a, :d, :l, :o, :s, :c, :u)'
        );
        $stmt->execute([
            ':n' => $nombre,
            ':a' => $apellidos,
            ':d' => $dni,
            ':l' => $localidad,
            ':o' => $observaciones,
            ':s' => $searchText,
            ':c' => $now,
            ':u' => $now,
        ]);
        $newId = (int)$pdo->lastInsertId();
        log_audit($pdo, $admin, 'affiliate_create', 'afiliado', $newId, "Alta afiliado: {$nombre} {$apellidos} ({$dni})");
        json_response(['ok' => true, 'id' => $newId, 'message' => 'Afiliado añadido al censo.']);
    }

    if ($id <= 0) {
        json_response(['ok' => false, 'error' => 'Afiliado no válido.'], 422);
    }

    $stmt = $pdo->prepare(
        'UPDATE afiliados
         SET nombre = :n, apellidos = :a, dni = :d, localidad = :l, observaciones = :o, search_text = :s, updated_at = :u
         WHERE id = :id'
    );
    $stmt->execute([
        ':n'  => $nombre,
        ':a'  => $apellidos,
        ':d'  => $dni,
        ':l'  => $localidad,
        ':o'  => $observaciones,
        ':s'  => $searchText,
        ':u'  => $now,
        ':id' => $id,
    ]);
    log_audit($pdo, $admin, 'affiliate_update', 'afiliado', $id, "Editado afiliado: {$nombre} {$apellidos} ({$dni})");
    json_response(['ok' => true, 'message' => 'Datos del afiliado actualizados.']);
}

if ($action === 'delete') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        json_response(['ok' => false, 'error' => 'Afiliado no válido.'], 422);
    }

    $rowStmt = $pdo->prepare('SELECT nombre, apellidos, dni FROM afiliados WHERE id = :id');
    $rowStmt->execute([':id' => $id]);
    $row = $rowStmt->fetch();
    if (!$row) {
        json_response(['ok' => false, 'error' => 'Afiliado no encontrado.'], 404);
    }

    $del = $pdo->prepare('DELETE FROM afiliados WHERE id = :id');
    $del->execute([':id' => $id]);
    log_audit($pdo, $admin, 'affiliate_delete', 'afiliado', $id, "Eliminado afiliado: {$row['nombre']} {$row['apellidos']} ({$row['dni']})");
    json_response(['ok' => true, 'message' => 'Afiliado eliminado del censo.']);
}

json_response(['ok' => false, 'error' => 'Acción no reconocida.'], 400);
