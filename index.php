<?php
require_once __DIR__ . '/src/bootstrap.php';

$user = require_auth_page($pdo);
$settings = get_all_settings($pdo);
$electionTitle = $settings['election_title'] ?? 'Control de Participación Sindical';
$allowRegistration = ($settings['allow_registration'] ?? '1') === '1';
$csrfToken = get_csrf_token();

$isAdmin = is_admin($user);
$canVote = can_vote($user);

$appBootstrap = [
    'csrf'               => $csrfToken,
    'user'               => [
        'id'        => (int)$user['id'],
        'username'  => $user['username'],
        'full_name' => $user['full_name'],
        'role'      => $user['role'],
        'can_vote'  => $canVote,
        'is_admin'  => $isAdmin,
    ],
    'election_title'     => $electionTitle,
    'allow_registration' => $allowRegistration,
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($electionTitle) ?></title>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
<header class="topbar">
    <div class="topbar-inner">
        <div class="topbar-brand">
            <h1 id="app-title"><?= e($electionTitle) ?></h1>
            <div id="live-pill" class="live-pill live-ok" title="Actualización automática en tiempo real">
                <span class="live-dot"></span>
                <span id="live-text">En vivo</span>
            </div>
        </div>
        <div class="topbar-user">
            <div class="user-meta">
                <span class="user-name"><?= e($user['full_name']) ?></span>
                <span class="role-badge role-<?= e($user['role']) ?>"><?= e(role_label($user['role'])) ?></span>
            </div>
            <a href="logout.php" class="btn btn-outline btn-sm">Salir</a>
        </div>
    </div>

    <nav class="nav-tabs" aria-label="Navegación principal">
        <div class="nav-tabs-inner">
            <button type="button" class="nav-tab active" data-view="dashboard">En vivo</button>
            <button type="button" class="nav-tab" data-view="census">
                <?= $canVote ? 'Censo y Votación' : 'Consulta Censo' ?>
            </button>
            <?php if ($isAdmin): ?>
                <button type="button" class="nav-tab" data-view="import-export">Importar / Exportar</button>
                <button type="button" class="nav-tab" data-view="users">
                    Usuarios
                    <span id="pending-users-badge" class="pill-count hidden">0</span>
                </button>
                <button type="button" class="nav-tab" data-view="admin">Auditoría y Ajustes</button>
            <?php endif; ?>
        </div>
    </nav>
</header>

<main class="container">
    <!-- ==================== VISTA 1: PANEL EN VIVO ==================== -->
    <section id="view-dashboard" class="view-section active">
        <div class="kpi-grid">
            <div class="kpi-card">
                <span class="kpi-label">Total Afiliados</span>
                <strong id="kpi-total" class="kpi-value">0</strong>
            </div>
            <div class="kpi-card kpi-success">
                <span class="kpi-label">Han Votado</span>
                <strong id="kpi-votados" class="kpi-value">0</strong>
            </div>
            <div class="kpi-card kpi-warning">
                <span class="kpi-label">Pendientes</span>
                <strong id="kpi-pendientes" class="kpi-value">0</strong>
            </div>
            <div class="kpi-card kpi-primary">
                <span class="kpi-label">Participación</span>
                <strong id="kpi-porcentaje" class="kpi-value">0%</strong>
                <div class="progress-bar">
                    <div id="kpi-progress" class="progress-fill" style="width: 0%"></div>
                </div>
            </div>
        </div>

        <div class="dashboard-grid">
            <div class="card">
                <div class="card-header">
                    <h2>Participación por Localidad</h2>
                    <span class="muted small">Pulsa una localidad para ver su listado</span>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                        <tr>
                            <th>Localidad</th>
                            <th class="num">Total</th>
                            <th class="num">Votados</th>
                            <th class="num">Pendientes</th>
                            <th>Participación</th>
                        </tr>
                        </thead>
                        <tbody id="dashboard-localidades-body">
                        <tr><td colspan="5" class="empty-cell">Cargando datos en vivo…</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h2>Últimas marcas en directo</h2>
                    <span class="muted small">Actualización automática</span>
                </div>
                <ul id="recent-votes-list" class="recent-list">
                    <li class="empty-cell">Todavía no hay votos registrados.</li>
                </ul>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h2>Ritmo de votación por franja horaria</h2>
            </div>
            <div id="hourly-chart" class="hourly-chart">
                <p class="muted">Aún no hay actividad registrada.</p>
            </div>
        </div>
    </section>

    <!-- ==================== VISTA 2: CENSO Y VOTACIÓN ==================== -->
    <section id="view-census" class="view-section">
        <div class="card">
            <div class="toolbar">
                <div class="search-box">
                    <input id="census-search" type="search" placeholder="Buscar por nombre, apellidos, DNI, localidad u observaciones…" autocomplete="off">
                    <button type="button" id="census-search-clear" class="search-clear hidden" aria-label="Limpiar búsqueda">&times;</button>
                </div>

                <div class="filter-row">
                    <div class="segmented" role="group" aria-label="Filtro por estado">
                        <button type="button" class="seg-btn active" data-estado="todos">Todos</button>
                        <button type="button" class="seg-btn" data-estado="pendientes">Pendientes</button>
                        <button type="button" class="seg-btn" data-estado="votados">Votados</button>
                    </div>

                    <select id="census-localidad" class="select-input" aria-label="Filtrar por localidad">
                        <option value="">Todas las localidades</option>
                    </select>

                    <?php if ($isAdmin): ?>
                        <button type="button" id="btn-new-affiliate" class="btn btn-primary">+ Nuevo afiliado</button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="census-meta">
                <span id="census-count-label" class="muted small">Cargando censo…</span>
                <?php if (!$canVote): ?>
                    <span class="badge badge-neutral">Modo solo lectura</span>
                <?php endif; ?>
            </div>

            <div id="census-list" class="census-list">
                <div class="empty-cell">Cargando listado…</div>
            </div>

            <div class="pagination-bar">
                <button type="button" id="census-prev" class="btn btn-outline btn-sm" disabled>Anterior</button>
                <span id="census-page-info" class="muted small">Página 1 de 1</span>
                <button type="button" id="census-next" class="btn btn-outline btn-sm" disabled>Siguiente</button>
            </div>
        </div>
    </section>

    <?php if ($isAdmin): ?>
    <!-- ==================== VISTA 3: IMPORTAR / EXPORTAR ==================== -->
    <section id="view-import-export" class="view-section">
        <div class="two-col-grid">
            <div class="card">
                <div class="card-header">
                    <h2>Importar listado de afiliados</h2>
                </div>
                <p class="muted small">
                    Sube un archivo <strong>Excel (.xlsx)</strong> o <strong>CSV (.csv)</strong> con las columnas:
                    <code>Nombre</code>, <code>Apellidos</code>, <code>DNI</code>, <code>Localidad</code>, <code>Observaciones</code>.
                </p>

                <div class="btn-row" style="margin-bottom:1rem;">
                    <a href="api/import.php?template=xlsx" class="btn btn-outline btn-sm">Descargar plantilla Excel (.xlsx)</a>
                    <a href="api/import.php?template=csv" class="btn btn-outline btn-sm">Descargar plantilla CSV</a>
                </div>

                <form id="import-form" class="stack-form">
                    <div class="form-group">
                        <label for="import-file">Archivo Excel (.xlsx) o CSV</label>
                        <input id="import-file" type="file" accept=".xlsx,.csv,.txt" required>
                    </div>

                    <div class="form-group">
                        <label for="import-strategy">Modo de importación</label>
                        <select id="import-strategy" class="select-input">
                            <option value="upsert_dni">Actualizar existentes por DNI y añadir nuevos (recomendado)</option>
                            <option value="append">Añadir todas las filas como registros nuevos</option>
                            <option value="replace">Reemplazar todo el censo actual (borra censo y votos previos)</option>
                        </select>
                    </div>

                    <div class="btn-row">
                        <button type="button" id="btn-import-preview" class="btn btn-outline">1. Previsualizar archivo</button>
                        <button type="button" id="btn-import-commit" class="btn btn-primary" disabled>2. Confirmar importación</button>
                    </div>
                </form>

                <div id="import-preview-box" class="preview-box hidden"></div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h2>Exportar informes</h2>
                </div>
                <p class="muted small">Descarga los informes actualizados al segundo en formato <strong>Excel (.xlsx)</strong> o <strong>CSV</strong>.</p>

                <div class="form-group" style="margin-bottom:1rem;">
                    <label for="export-localidad">Filtrar informes de censo por localidad (opcional)</label>
                    <select id="export-localidad" class="select-input">
                        <option value="">Todas las localidades</option>
                    </select>
                </div>

                <div class="export-list">
                    <div class="export-item">
                        <div>
                            <strong>Censo completo</strong>
                            <p class="muted small">Todos los afiliados con estado de voto, hora y representante.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-primary btn-sm" data-export="completo" data-fmt="xlsx">Excel</button>
                            <button type="button" class="btn btn-outline btn-sm" data-export="completo" data-fmt="csv">CSV</button>
                        </div>
                    </div>

                    <div class="export-item">
                        <div>
                            <strong>Solo pendientes de votar</strong>
                            <p class="muted small">Listado de afiliados que aún no han ejercido su voto.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-primary btn-sm" data-export="pendientes" data-fmt="xlsx">Excel</button>
                            <button type="button" class="btn btn-outline btn-sm" data-export="pendientes" data-fmt="csv">CSV</button>
                        </div>
                    </div>

                    <div class="export-item">
                        <div>
                            <strong>Solo votantes</strong>
                            <p class="muted small">Listado de afiliados ya marcados como votados.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-primary btn-sm" data-export="votantes" data-fmt="xlsx">Excel</button>
                            <button type="button" class="btn btn-outline btn-sm" data-export="votantes" data-fmt="csv">CSV</button>
                        </div>
                    </div>

                    <div class="export-item">
                        <div>
                            <strong>Resumen por localidades</strong>
                            <p class="muted small">Totales, votados, pendientes y % de participación por localidad.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-primary btn-sm" data-export="localidades" data-fmt="xlsx">Excel</button>
                            <button type="button" class="btn btn-outline btn-sm" data-export="localidades" data-fmt="csv">CSV</button>
                        </div>
                    </div>

                    <div class="export-item">
                        <div>
                            <strong>Historial de auditoría</strong>
                            <p class="muted small">Registro cronológico de votos, cambios de censo y accesos.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-primary btn-sm" data-export="auditoria" data-fmt="xlsx">Excel</button>
                            <button type="button" class="btn btn-outline btn-sm" data-export="auditoria" data-fmt="csv">CSV</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ==================== VISTA 4: USUARIOS Y ROLES ==================== -->
    <section id="view-users" class="view-section">
        <div id="pending-users-card" class="card card-highlight hidden">
            <div class="card-header">
                <h2>Solicitudes pendientes de validación</h2>
                <span class="muted small">Elige el rol y aprueba o rechaza cada solicitud</span>
            </div>
            <div id="pending-users-list" class="pending-users-list"></div>
        </div>

        <div class="two-col-grid">
            <div class="card">
                <div class="card-header">
                    <h2>Crear usuario manualmente</h2>
                </div>
                <form id="create-user-form" class="stack-form">
                    <div class="form-group">
                        <label for="new-u-name">Nombre y apellidos</label>
                        <input id="new-u-name" type="text" required placeholder="Ej. Laura Sánchez">
                    </div>
                    <div class="form-group">
                        <label for="new-u-username">Usuario o correo</label>
                        <input id="new-u-username" type="text" required placeholder="Ej. laura.sanchez">
                    </div>
                    <div class="form-group">
                        <label for="new-u-pass">Contraseña (mínimo 8 caracteres)</label>
                        <input id="new-u-pass" type="password" minlength="8" required>
                    </div>
                    <div class="form-group">
                        <label for="new-u-role">Rol</label>
                        <select id="new-u-role" class="select-input">
                            <option value="representante">Representante (ver y marcar votos)</option>
                            <option value="usuario">Usuario (solo ver en vivo)</option>
                            <option value="admin">Administrador (control total)</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary">Crear usuario activo</button>
                </form>
            </div>

            <div class="card">
                <div class="card-header">
                    <h2>Permisos de cada rol</h2>
                </div>
                <ul class="role-guide">
                    <li><span class="role-badge role-usuario">Usuario</span> Solo puede ver el panel en vivo y consultar el censo.</li>
                    <li><span class="role-badge role-representante">Representante</span> Puede ver en vivo y marcar/desmarcar votos de afiliados.</li>
                    <li><span class="role-badge role-admin">Administrador</span> Control total: ver, votar, modificar censo, importar/exportar, validar usuarios y ver auditoría.</li>
                </ul>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h2>Usuarios registrados</h2>
                <button type="button" id="btn-refresh-users" class="btn btn-outline btn-sm">Actualizar</button>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                    <tr>
                        <th>Nombre</th>
                        <th>Usuario</th>
                        <th>Rol</th>
                        <th>Estado</th>
                        <th>Último acceso</th>
                        <th>Acciones</th>
                    </tr>
                    </thead>
                    <tbody id="users-table-body">
                    <tr><td colspan="6" class="empty-cell">Cargando usuarios…</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ==================== VISTA 5: AUDITORÍA Y AJUSTES ==================== -->
    <section id="view-admin" class="view-section">
        <div class="two-col-grid">
            <div class="card">
                <div class="card-header">
                    <h2>Ajustes generales</h2>
                </div>
                <form id="settings-form" class="stack-form">
                    <div class="form-group">
                        <label for="setting-title">Título visible de las elecciones</label>
                        <input id="setting-title" type="text" required value="<?= e($electionTitle) ?>">
                    </div>
                    <label class="checkbox-row">
                        <input id="setting-allow-reg" type="checkbox" <?= $allowRegistration ? 'checked' : '' ?>>
                        <span>Permitir auto-registro público (las cuentas nuevas quedan pendientes hasta que un Administrador las valide)</span>
                    </label>
                    <button type="submit" class="btn btn-primary">Guardar configuración</button>
                </form>
            </div>

            <div class="card card-danger">
                <div class="card-header">
                    <h2>Mantenimiento y Protección de Datos (RGPD)</h2>
                </div>
                <div class="danger-actions">
                    <div class="danger-item">
                        <div>
                            <strong>Reiniciar marcas de voto</strong>
                            <p class="muted small">Pone a cero todos los votos manteniendo la lista de afiliados (útil tras pruebas previas).</p>
                        </div>
                        <button type="button" id="btn-reset-votes" class="btn btn-warning btn-sm">Reiniciar votos</button>
                    </div>
                    <div class="danger-item">
                        <div>
                            <strong>Purgar censo completo (RGPD)</strong>
                            <p class="muted small">Elimina permanentemente todos los datos personales de afiliados al finalizar el proceso electoral.</p>
                        </div>
                        <button type="button" id="btn-purge-census" class="btn btn-danger btn-sm">Purgar censo</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h2>Historial de auditoría</h2>
                <div class="btn-row">
                    <select id="audit-filter" class="select-input select-sm">
                        <option value="">Todas las acciones</option>
                        <option value="vote_mark">Votos marcados</option>
                        <option value="vote_unmark">Votos desmarcados</option>
                        <option value="import_census">Importaciones</option>
                        <option value="export_report">Exportaciones</option>
                        <option value="user_approve">Aprobaciones de usuario</option>
                        <option value="login_ok">Inicios de sesión</option>
                    </select>
                    <button type="button" id="btn-refresh-audit" class="btn btn-outline btn-sm">Actualizar</button>
                </div>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                    <tr>
                        <th>Fecha y hora</th>
                        <th>Usuario</th>
                        <th>Acción</th>
                        <th>Detalle</th>
                        <th>IP</th>
                    </tr>
                    </thead>
                    <tbody id="audit-table-body">
                    <tr><td colspan="5" class="empty-cell">Cargando auditoría…</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar">
                <button type="button" id="audit-prev" class="btn btn-outline btn-sm" disabled>Anterior</button>
                <span id="audit-page-info" class="muted small">Página 1 de 1</span>
                <button type="button" id="audit-next" class="btn btn-outline btn-sm" disabled>Siguiente</button>
            </div>
        </div>
    </section>
    <?php endif; ?>
</main>

<!-- Modal: Alta / Edición de Afiliado -->
<div id="modal-affiliate" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="modal-affiliate-title">
    <div class="modal-backdrop" data-close-modal="modal-affiliate"></div>
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 id="modal-affiliate-title">Nuevo afiliado</h3>
            <button type="button" class="modal-close" data-close-modal="modal-affiliate">&times;</button>
        </div>
        <form id="affiliate-form" class="stack-form">
            <input type="hidden" id="aff-id" value="">
            <div class="form-grid-2">
                <div class="form-group">
                    <label for="aff-nombre">Nombre</label>
                    <input id="aff-nombre" type="text" required>
                </div>
                <div class="form-group">
                    <label for="aff-apellidos">Apellidos</label>
                    <input id="aff-apellidos" type="text" required>
                </div>
            </div>
            <div class="form-grid-2">
                <div class="form-group">
                    <label for="aff-dni">DNI / NIE</label>
                    <input id="aff-dni" type="text" placeholder="Ej. 12345678A">
                </div>
                <div class="form-group">
                    <label for="aff-localidad">Localidad</label>
                    <input id="aff-localidad" type="text" placeholder="Ej. Madrid">
                </div>
            </div>
            <div class="form-group">
                <label for="aff-observaciones">Observaciones</label>
                <textarea id="aff-observaciones" rows="3" placeholder="Notas opcionales…"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" data-close-modal="modal-affiliate">Cancelar</button>
                <button type="submit" class="btn btn-primary">Guardar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Cambiar contraseña de usuario -->
<div id="modal-password" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="modal-password-title">
    <div class="modal-backdrop" data-close-modal="modal-password"></div>
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 id="modal-password-title">Restablecer contraseña</h3>
            <button type="button" class="modal-close" data-close-modal="modal-password">&times;</button>
        </div>
        <form id="password-form" class="stack-form">
            <input type="hidden" id="pwd-user-id" value="">
            <p id="pwd-user-label" class="muted small"></p>
            <div class="form-group">
                <label for="pwd-new">Nueva contraseña (mínimo 8 caracteres)</label>
                <input id="pwd-new" type="password" minlength="8" required>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" data-close-modal="modal-password">Cancelar</button>
                <button type="submit" class="btn btn-primary">Actualizar contraseña</button>
            </div>
        </form>
    </div>
</div>

<div id="toast-container" class="toast-container" aria-live="polite"></div>

<script>
window.APP_CONFIG = <?= json_encode($appBootstrap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="assets/js/app.js"></script>
</body>
</html>
