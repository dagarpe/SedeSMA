<?php
/**
 * Funciones auxiliares: normalización, auditoría y formato.
 */

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    if (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    return false;
}

function get_client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return substr((string)$ip, 0, 45);
}

function e(?string $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Convierte texto a minúsculas sin tildes ni espacios redundantes para búsqueda rápida.
 */
function normalize_search_text(string $text): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);

    $map = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ];
    $text = strtr($text, $map);
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * Normaliza un DNI/NIE eliminando espacios, guiones y pasando a mayúsculas.
 */
function normalize_dni(string $dni): string
{
    $clean = preg_replace('/[\s\-\.]+/', '', trim($dni)) ?? '';
    return strtoupper(substr($clean, 0, 32));
}

/**
 * Construye el campo indexado search_text de un afiliado.
 */
function build_affiliate_search_text(
    string $nombre,
    string $apellidos,
    string $dni,
    string $localidad,
    string $observaciones
): string {
    $joined = implode(' ', [$nombre, $apellidos, $dni, $localidad, $observaciones]);
    $norm = normalize_search_text($joined);
    return function_exists('mb_substr') ? mb_substr($norm, 0, 500, 'UTF-8') : substr($norm, 0, 500);
}

/**
 * Registra una acción en la tabla audit_log.
 */
function log_audit(
    PDO $pdo,
    ?array $user,
    string $action,
    string $targetType = '',
    ?int $targetId = null,
    string $details = ''
): void {
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO audit_log (user_id, user_name, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:user_id, :user_name, :action, :target_type, :target_id, :details, :ip, :created_at)'
        );
        $stmt->execute([
            ':user_id'     => $user['id'] ?? null,
            ':user_name'   => $user['full_name'] ?? ($user['username'] ?? 'Sistema'),
            ':action'      => substr($action, 0, 50),
            ':target_type' => substr($targetType, 0, 40),
            ':target_id'   => $targetId,
            ':details'     => $details,
            ':ip'          => get_client_ip(),
            ':created_at'  => now_sql(),
        ]);
    } catch (Throwable $e) {
        // Nunca interrumpir la operación principal si falla el log
    }
}

/**
 * Obtiene el cuerpo JSON de una petición API.
 */
function get_json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

/**
 * Devuelve una respuesta JSON y detiene la ejecución.
 */
function json_response(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function role_label(string $role): string
{
    return match ($role) {
        'admin'         => 'Administrador',
        'representante' => 'Representante',
        default         => 'Usuario (solo lectura)',
    };
}
