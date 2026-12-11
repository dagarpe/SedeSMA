<?php
/**
 * API de consulta del historial de auditoría (solo Administrador).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

require_auth_api($pdo, ['admin']);

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = min(100, max(10, (int)($_GET['per_page'] ?? 50)));
$offset = ($page - 1) * $perPage;
$actionFilter = trim((string)($_GET['action_filter'] ?? ''));

$where = '';
$params = [];
if ($actionFilter !== '') {
    $where = 'WHERE action = :act';
    $params[':act'] = $actionFilter;
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log {$where}");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT id, user_name, action, target_type, target_id, details, ip_address, created_at
     FROM audit_log
     {$where}
     ORDER BY id DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v, PDO::PARAM_STR);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

json_response([
    'ok'          => true,
    'items'       => $stmt->fetchAll(),
    'total'       => $total,
    'page'        => $page,
    'total_pages' => max(1, (int)ceil($total / $perPage)),
]);
