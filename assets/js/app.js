(function () {
    'use strict';

    const CFG = window.APP_CONFIG || {};
    const CSRF = CFG.csrf || '';
    const USER = CFG.user || {};

    const state = {
        activeView: 'dashboard',
        lastChangeAt: null,
        syncTimer: null,
        census: {
            q: '',
            estado: 'todos',
            localidad: '',
            page: 1,
            totalPages: 1,
            items: [],
            localidades: [],
            hasEmptyLoc: false,
            loadedOnce: false,
        },
        audit: {
            page: 1,
            totalPages: 1,
            actionFilter: '',
        },
        previewReady: false,
    };

    // ==================== Utilidades ====================
    function esc(val) {
        return String(val ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function showToast(message, type = 'info') {
        const box = document.getElementById('toast-container');
        if (!box) return;
        const el = document.createElement('div');
        el.className = `toast toast-${type}`;
        el.textContent = message;
        box.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            setTimeout(() => el.remove(), 250);
        }, 3800);
    }

    async function apiFetch(url, options = {}) {
        const opts = Object.assign({ credentials: 'same-origin' }, options);
        opts.headers = Object.assign({}, opts.headers || {});
        if (opts.method && opts.method.toUpperCase() !== 'GET') {
            opts.headers['X-CSRF-Token'] = CSRF;
        }
        const res = await fetch(url, opts);
        if (res.status === 401) {
            window.location.href = 'login.php';
            throw new Error('Sesión caducada');
        }
        const data = await res.json();
        return { status: res.status, data };
    }

    async function apiPostJson(url, payload) {
        return apiFetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });
    }

    function formatDateTime(dt) {
        if (!dt) return '—';
        // Formato MySQL "YYYY-MM-DD HH:MM:SS" -> "DD/MM HH:MM"
        const m = String(dt).match(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/);
        if (!m) return dt;
        return `${m[3]}/${m[2]} ${m[4]}:${m[5]}`;
    }

    function openModal(id) {
        const el = document.getElementById(id);
        if (el) el.classList.remove('hidden');
    }

    function closeModal(id) {
        const el = document.getElementById(id);
        if (el) el.classList.add('hidden');
    }

    // ==================== Navegación ====================
    function switchView(viewName) {
        state.activeView = viewName;
        document.querySelectorAll('.nav-tab').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.view === viewName);
        });
        document.querySelectorAll('.view-section').forEach((sec) => {
            sec.classList.toggle('active', sec.id === `view-${viewName}`);
        });

        if (viewName === 'census' && !state.census.loadedOnce) {
            loadCensus();
        } else if (viewName === 'users' && USER.is_admin) {
            loadUsers();
        } else if (viewName === 'admin' && USER.is_admin) {
            loadAudit();
        }
    }

    document.querySelectorAll('.nav-tab').forEach((btn) => {
        btn.addEventListener('click', () => switchView(btn.dataset.view));
    });

    document.querySelectorAll('[data-close-modal]').forEach((el) => {
        el.addEventListener('click', () => closeModal(el.dataset.closeModal));
    });

    // ==================== Sincronización en vivo ====================
    function setLiveStatus(ok, text) {
        const pill = document.getElementById('live-pill');
        const label = document.getElementById('live-text');
        if (!pill || !label) return;
        pill.classList.toggle('live-ok', ok);
        pill.classList.toggle('live-error', !ok);
        label.textContent = text;
    }

    async function pollSync() {
        try {
            const { data } = await apiFetch('api/sync.php');
            if (!data.ok) throw new Error(data.error || 'Error de sincronización');

            setLiveStatus(true, `En vivo · ${data.server_time}`);

            const titleEl = document.getElementById('app-title');
            if (titleEl && data.election_title) {
                titleEl.textContent = data.election_title;
                document.title = data.election_title;
            }

            renderDashboard(data);

            // Actualizar badge de solicitudes pendientes para admin
            if (USER.is_admin) {
                const badge = document.getElementById('pending-users-badge');
                if (badge) {
                    const pending = Number(data.pending_users || 0);
                    badge.textContent = String(pending);
                    badge.classList.toggle('hidden', pending <= 0);
                }
            }

            // Si hubo algún cambio en el censo y el usuario está mirando el censo, refrescar silenciosamente
            const changed = state.lastChangeAt !== null && state.lastChangeAt !== data.last_change_at;
            state.lastChangeAt = data.last_change_at;
            if (changed && state.census.loadedOnce) {
                loadCensus(true);
            }
        } catch (err) {
            setLiveStatus(false, 'Sin conexión · reintentando…');
        }
    }

    function renderDashboard(data) {
        const s = data.summary || {};
        document.getElementById('kpi-total').textContent = (s.total ?? 0).toLocaleString('es-ES');
        document.getElementById('kpi-votados').textContent = (s.votados ?? 0).toLocaleString('es-ES');
        document.getElementById('kpi-pendientes').textContent = (s.pendientes ?? 0).toLocaleString('es-ES');
        document.getElementById('kpi-porcentaje').textContent = `${s.porcentaje ?? 0}%`;
        document.getElementById('kpi-progress').style.width = `${Math.min(100, Number(s.porcentaje || 0))}%`;

        // Tabla por localidades
        const locBody = document.getElementById('dashboard-localidades-body');
        const locs = data.by_localidad || [];

        // Mantener sincronizados los desplegables de localidad desde el arranque
        const namedLocs = locs.filter((r) => r.localidad !== 'Sin localidad').map((r) => r.localidad);
        const hasEmptyLoc = locs.some((r) => r.localidad === 'Sin localidad');
        populateLocalidadSelects(namedLocs, hasEmptyLoc);
        if (locs.length === 0) {
            locBody.innerHTML = '<tr><td colspan="5" class="empty-cell">No hay afiliados cargados todavía.</td></tr>';
        } else {
            locBody.innerHTML = locs.map((row) => `
                <tr class="clickable-row" data-jump-loc="${esc(row.localidad)}">
                    <td><strong>${esc(row.localidad)}</strong></td>
                    <td class="num">${row.total.toLocaleString('es-ES')}</td>
                    <td class="num" style="color:var(--success);font-weight:700;">${row.votados.toLocaleString('es-ES')}</td>
                    <td class="num" style="color:var(--warning);">${row.pendientes.toLocaleString('es-ES')}</td>
                    <td>
                        <div class="mini-bar-wrap">
                            <div class="mini-bar"><div class="progress-fill green" style="width:${Math.min(100, row.porcentaje)}%"></div></div>
                            <span class="small" style="min-width:44px;text-align:right;font-weight:700;">${row.porcentaje}%</span>
                        </div>
                    </td>
                </tr>
            `).join('');

            locBody.querySelectorAll('[data-jump-loc]').forEach((tr) => {
                tr.addEventListener('click', () => {
                    const loc = tr.dataset.jumpLoc;
                    state.census.localidad = loc === 'Sin localidad' ? '__SIN_LOCALIDAD__' : loc;
                    state.census.page = 1;
                    const sel = document.getElementById('census-localidad');
                    if (sel) sel.value = state.census.localidad;
                    switchView('census');
                    loadCensus();
                });
            });
        }

        // Últimas marcas
        const recentEl = document.getElementById('recent-votes-list');
        const recent = data.recent_votes || [];
        if (recent.length === 0) {
            recentEl.innerHTML = '<li class="empty-cell">Todavía no hay votos registrados.</li>';
        } else {
            recentEl.innerHTML = recent.map((item) => `
                <li class="recent-item">
                    <div>
                        <strong>${esc(item.apellidos)}, ${esc(item.nombre)}</strong>
                        <div class="muted small">${esc(item.localidad || 'Sin localidad')} · por ${esc(item.votado_por_nombre)}</div>
                    </div>
                    <span class="badge badge-success">${esc(formatDateTime(item.votado_at))}</span>
                </li>
            `).join('');
        }

        // Ritmo horario
        const hourlyEl = document.getElementById('hourly-chart');
        const hourly = data.hourly || [];
        if (hourly.length === 0) {
            hourlyEl.innerHTML = '<p class="muted small">Aún no hay actividad registrada por franjas horarias.</p>';
        } else {
            const maxVal = Math.max(1, ...hourly.map((h) => h.cantidad));
            hourlyEl.innerHTML = hourly.map((h) => {
                const pct = Math.max(6, Math.round((h.cantidad / maxVal) * 100));
                return `
                    <div class="hour-col">
                        <span class="hour-val">${h.cantidad}</span>
                        <div class="hour-bar-bg">
                            <div class="hour-bar-fill" style="height:${pct}%"></div>
                        </div>
                        <span class="hour-lbl">${esc(h.franja)}</span>
                    </div>
                `;
            }).join('');
        }
    }

    // ==================== Censo y Votación ====================
    function populateLocalidadSelects(localidades, hasEmpty) {
        const targets = ['census-localidad', 'export-localidad'];
        targets.forEach((id) => {
            const sel = document.getElementById(id);
            if (!sel) return;
            const current = sel.value;
            let html = '<option value="">Todas las localidades</option>';
            localidades.forEach((loc) => {
                html += `<option value="${esc(loc)}">${esc(loc)}</option>`;
            });
            if (hasEmpty) {
                html += '<option value="__SIN_LOCALIDAD__">Sin localidad</option>';
            }
            sel.innerHTML = html;
            if (current && [...sel.options].some((o) => o.value === current)) {
                sel.value = current;
            }
        });
    }

    async function loadCensus(silent = false) {
        const listEl = document.getElementById('census-list');
        if (!silent && !state.census.loadedOnce && listEl) {
            listEl.innerHTML = '<div class="empty-cell">Cargando listado…</div>';
        }

        const params = new URLSearchParams({
            q: state.census.q,
            estado: state.census.estado,
            localidad: state.census.localidad,
            page: String(state.census.page),
            per_page: '50',
        });

        try {
            const { data } = await apiFetch(`api/affiliates.php?${params.toString()}`);
            if (!data.ok) throw new Error(data.error || 'Error al cargar censo');

            state.census.loadedOnce = true;
            state.census.items = data.items || [];
            state.census.totalPages = data.total_pages || 1;
            state.census.page = data.page || 1;
            state.census.localidades = data.localidades || [];
            state.census.hasEmptyLoc = !!data.has_empty_loc;

            populateLocalidadSelects(state.census.localidades, state.census.hasEmptyLoc);
            renderCensusList(data.total_filtered || 0);
        } catch (err) {
            if (!silent) showToast(err.message || 'No se pudo cargar el censo.', 'error');
        }
    }

    function renderCensusList(totalFiltered) {
        const listEl = document.getElementById('census-list');
        const countEl = document.getElementById('census-count-label');
        const pageInfo = document.getElementById('census-page-info');
        const prevBtn = document.getElementById('census-prev');
        const nextBtn = document.getElementById('census-next');

        countEl.textContent = `${totalFiltered.toLocaleString('es-ES')} afiliado${totalFiltered === 1 ? '' : 's'} encontrado${totalFiltered === 1 ? '' : 's'}`;
        pageInfo.textContent = `Página ${state.census.page} de ${state.census.totalPages}`;
        prevBtn.disabled = state.census.page <= 1;
        nextBtn.disabled = state.census.page >= state.census.totalPages;

        if (state.census.items.length === 0) {
            listEl.innerHTML = '<div class="empty-cell">No hay afiliados que coincidan con el filtro actual.</div>';
            return;
        }

        listEl.innerHTML = state.census.items.map((a) => {
            const voted = Number(a.ha_votado) === 1;
            const fullName = `${a.apellidos ? a.apellidos + ', ' : ''}${a.nombre}`.trim();

            let voteControl = '';
            if (USER.can_vote) {
                if (voted) {
                    voteControl = `
                        <span class="badge badge-success">✓ Votado</span>
                        <button type="button" class="btn btn-outline btn-sm" data-vote-id="${a.id}" data-target="0">Deshacer</button>
                    `;
                } else {
                    voteControl = `
                        <button type="button" class="btn btn-success btn-vote" data-vote-id="${a.id}" data-target="1">✓ Marcar voto</button>
                    `;
                }
            } else {
                voteControl = voted
                    ? '<span class="badge badge-success">✓ Ha votado</span>'
                    : '<span class="badge badge-warning">Pendiente</span>';
            }

            const adminControls = USER.is_admin ? `
                <button type="button" class="btn btn-outline btn-sm" data-edit-aff="${a.id}" title="Editar afiliado">Editar</button>
                <button type="button" class="btn btn-outline btn-sm" data-del-aff="${a.id}" title="Eliminar afiliado" style="color:var(--danger);">Borrar</button>
            ` : '';

            return `
                <article class="affiliate-card ${voted ? 'is-voted' : ''}" data-aff-card="${a.id}">
                    <div class="affiliate-main">
                        <div class="affiliate-name">${esc(fullName)}</div>
                        <div class="affiliate-details">
                            <span><strong>DNI:</strong> ${esc(a.dni || '—')}</span>
                            <span><strong>Localidad:</strong> ${esc(a.localidad || 'Sin localidad')}</span>
                        </div>
                        ${a.observaciones ? `<div class="affiliate-obs">${esc(a.observaciones)}</div>` : ''}
                        ${voted ? `<div class="vote-stamp">Votó el ${esc(formatDateTime(a.votado_at))}${a.votado_por_nombre ? ' · marcado por ' + esc(a.votado_por_nombre) : ''}</div>` : ''}
                    </div>
                    <div class="affiliate-actions">
                        ${voteControl}
                        ${adminControls}
                    </div>
                </article>
            `;
        }).join('');

        // Listeners de voto
        listEl.querySelectorAll('[data-vote-id]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const id = Number(btn.dataset.voteId);
                const target = Number(btn.dataset.target);
                if (target === 0 && !confirm('¿Seguro que deseas deshacer la marca de voto de este afiliado?')) {
                    return;
                }
                btn.disabled = true;
                try {
                    const { status, data } = await apiPostJson('api/affiliates.php', {
                        action: 'toggle_vote',
                        id,
                        ha_votado: target,
                    });
                    if (status === 409 && data.conflict) {
                        showToast(data.error, 'warning');
                        loadCensus(true);
                        pollSync();
                        return;
                    }
                    if (!data.ok) throw new Error(data.error || 'No se pudo guardar');
                    showToast(data.message, target === 1 ? 'success' : 'info');
                    await Promise.all([loadCensus(true), pollSync()]);
                } catch (err) {
                    showToast(err.message || 'Sin conexión: el voto NO se ha guardado. Reinténtalo.', 'error');
                    btn.disabled = false;
                }
            });
        });

        // Listeners de admin (editar / borrar)
        if (USER.is_admin) {
            listEl.querySelectorAll('[data-edit-aff]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const id = Number(btn.dataset.editAff);
                    const aff = state.census.items.find((x) => x.id === id);
                    if (!aff) return;
                    document.getElementById('modal-affiliate-title').textContent = 'Editar afiliado';
                    document.getElementById('aff-id').value = String(aff.id);
                    document.getElementById('aff-nombre').value = aff.nombre || '';
                    document.getElementById('aff-apellidos').value = aff.apellidos || '';
                    document.getElementById('aff-dni').value = aff.dni || '';
                    document.getElementById('aff-localidad').value = aff.localidad || '';
                    document.getElementById('aff-observaciones').value = aff.observaciones || '';
                    openModal('modal-affiliate');
                });
            });

            listEl.querySelectorAll('[data-del-aff]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const id = Number(btn.dataset.delAff);
                    if (!confirm('¿Eliminar permanentemente a este afiliado del censo?')) return;
                    try {
                        const { data } = await apiPostJson('api/affiliates.php', { action: 'delete', id });
                        if (!data.ok) throw new Error(data.error);
                        showToast(data.message, 'info');
                        await Promise.all([loadCensus(true), pollSync()]);
                    } catch (err) {
                        showToast(err.message || 'Error al eliminar.', 'error');
                    }
                });
            });
        }
    }

    // Buscador con debounce
    let searchTimeout = null;
    const searchInput = document.getElementById('census-search');
    const searchClear = document.getElementById('census-search-clear');

    if (searchInput) {
        searchInput.addEventListener('input', () => {
            const val = searchInput.value.trim();
            searchClear.classList.toggle('hidden', val === '');
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => {
                state.census.q = val;
                state.census.page = 1;
                loadCensus();
            }, 220);
        });
    }

    if (searchClear) {
        searchClear.addEventListener('click', () => {
            searchInput.value = '';
            searchClear.classList.add('hidden');
            state.census.q = '';
            state.census.page = 1;
            loadCensus();
            searchInput.focus();
        });
    }

    document.querySelectorAll('.seg-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.seg-btn').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            state.census.estado = btn.dataset.estado;
            state.census.page = 1;
            loadCensus();
        });
    });

    const locSelect = document.getElementById('census-localidad');
    if (locSelect) {
        locSelect.addEventListener('change', () => {
            state.census.localidad = locSelect.value;
            state.census.page = 1;
            loadCensus();
        });
    }

    document.getElementById('census-prev')?.addEventListener('click', () => {
        if (state.census.page > 1) {
            state.census.page--;
            loadCensus();
        }
    });

    document.getElementById('census-next')?.addEventListener('click', () => {
        if (state.census.page < state.census.totalPages) {
            state.census.page++;
            loadCensus();
        }
    });

    // ==================== Funciones solo Administrador ====================
    if (USER.is_admin) {
        // Modal Nuevo Afiliado
        document.getElementById('btn-new-affiliate')?.addEventListener('click', () => {
            document.getElementById('modal-affiliate-title').textContent = 'Nuevo afiliado';
            document.getElementById('aff-id').value = '';
            document.getElementById('affiliate-form').reset();
            openModal('modal-affiliate');
        });

        document.getElementById('affiliate-form')?.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const id = document.getElementById('aff-id').value;
            const payload = {
                action: id ? 'update' : 'create',
                id: id ? Number(id) : 0,
                nombre: document.getElementById('aff-nombre').value.trim(),
                apellidos: document.getElementById('aff-apellidos').value.trim(),
                dni: document.getElementById('aff-dni').value.trim(),
                localidad: document.getElementById('aff-localidad').value.trim(),
                observaciones: document.getElementById('aff-observaciones').value.trim(),
            };
            try {
                const { data } = await apiPostJson('api/affiliates.php', payload);
                if (!data.ok) throw new Error(data.error);
                closeModal('modal-affiliate');
                showToast(data.message, 'success');
                await Promise.all([loadCensus(true), pollSync()]);
            } catch (err) {
                showToast(err.message || 'No se pudo guardar el afiliado.', 'error');
            }
        });

        // Importar Excel / CSV
        const fileInput = document.getElementById('import-file');
        const previewBtn = document.getElementById('btn-import-preview');
        const commitBtn = document.getElementById('btn-import-commit');
        const previewBox = document.getElementById('import-preview-box');

        fileInput?.addEventListener('change', () => {
            state.previewReady = false;
            commitBtn.disabled = true;
            previewBox.classList.add('hidden');
        });

        async function runImport(mode) {
            if (!fileInput?.files?.length) {
                showToast('Selecciona primero un archivo Excel (.xlsx) o CSV.', 'warning');
                return;
            }
            const strategy = document.getElementById('import-strategy').value;
            if (mode === 'commit' && strategy === 'replace') {
                if (!confirm('ATENCIÓN: Vas a reemplazar TODO el censo actual y se perderán las marcas de voto existentes. ¿Continuar?')) {
                    return;
                }
            }

            const fd = new FormData();
            fd.append('file', fileInput.files[0]);
            fd.append('mode', mode);
            fd.append('strategy', strategy);

            previewBtn.disabled = true;
            commitBtn.disabled = true;

            try {
                const { data } = await apiFetch('api/import.php', { method: 'POST', body: fd });
                if (!data.ok) throw new Error(data.error || 'Error al procesar el archivo');

                if (mode === 'preview') {
                    state.previewReady = true;
                    commitBtn.disabled = false;
                    const rowsHtml = (data.preview || []).map((r) => `
                        <tr>
                            <td>${esc(r.nombre)}</td>
                            <td>${esc(r.apellidos)}</td>
                            <td>${esc(r.dni)}</td>
                            <td>${esc(r.localidad)}</td>
                            <td>${esc(r.observaciones)}</td>
                        </tr>
                    `).join('');

                    previewBox.innerHTML = `
                        <div class="alert alert-info" style="margin-bottom:0.75rem;">
                            <strong>Archivo listo:</strong> ${esc(data.filename)}<br>
                            Filas válidas: <strong>${data.total_valid}</strong> ·
                            Coinciden con DNI ya existente: <strong>${data.matching_existing_dni}</strong> ·
                            DNIs repetidos en archivo: <strong>${data.duplicate_dnis_in_file}</strong>
                        </div>
                        <div class="table-wrap">
                            <table class="data-table">
                                <thead><tr><th>Nombre</th><th>Apellidos</th><th>DNI</th><th>Localidad</th><th>Observaciones</th></tr></thead>
                                <tbody>${rowsHtml}</tbody>
                            </table>
                        </div>
                        <p class="muted small" style="margin-top:0.5rem;margin-bottom:0;">Mostrando las primeras filas de ejemplo. Pulsa <strong>2. Confirmar importación</strong> para guardar.</p>
                    `;
                    previewBox.classList.remove('hidden');
                } else {
                    showToast(data.message, 'success');
                    previewBox.innerHTML = `<div class="alert alert-success" style="margin:0;">${esc(data.message)}</div>`;
                    previewBox.classList.remove('hidden');
                    fileInput.value = '';
                    state.previewReady = false;
                    await Promise.all([pollSync(), loadCensus(true)]);
                }
            } catch (err) {
                showToast(err.message || 'Error al importar.', 'error');
            } finally {
                previewBtn.disabled = false;
                commitBtn.disabled = !state.previewReady;
            }
        }

        previewBtn?.addEventListener('click', () => runImport('preview'));
        commitBtn?.addEventListener('click', () => runImport('commit'));

        // Exportar informes
        document.querySelectorAll('[data-export]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const report = btn.dataset.export;
                const fmt = btn.dataset.fmt || 'xlsx';
                const loc = document.getElementById('export-localidad')?.value || '';
                const params = new URLSearchParams({ report, format: fmt });
                if (loc && ['completo', 'pendientes', 'votantes'].includes(report)) {
                    params.set('localidad', loc);
                }
                window.location.href = `api/export.php?${params.toString()}`;
            });
        });

        // ==================== Gestión de Usuarios ====================
        async function loadUsers() {
            const tbody = document.getElementById('users-table-body');
            const pendingCard = document.getElementById('pending-users-card');
            const pendingList = document.getElementById('pending-users-list');
            try {
                const { data } = await apiFetch('api/users.php');
                if (!data.ok) throw new Error(data.error);

                const users = data.users || [];
                const pending = users.filter((u) => u.status === 'pendiente');

                if (pending.length > 0) {
                    pendingCard.classList.remove('hidden');
                    pendingList.innerHTML = pending.map((u) => `
                        <div class="pending-user-item">
                            <div>
                                <strong>${esc(u.full_name)}</strong> <span class="muted">(${esc(u.username)})</span>
                                <div class="muted small">Solicitado el ${esc(formatDateTime(u.created_at))}</div>
                            </div>
                            <div class="btn-row">
                                <select class="select-input select-sm" data-approve-role="${u.id}">
                                    <option value="representante">Representante</option>
                                    <option value="usuario">Usuario (solo ver)</option>
                                    <option value="admin">Administrador</option>
                                </select>
                                <button type="button" class="btn btn-success btn-sm" data-approve-btn="${u.id}">Aprobar</button>
                                <button type="button" class="btn btn-danger btn-sm" data-reject-btn="${u.id}">Rechazar</button>
                            </div>
                        </div>
                    `).join('');

                    pendingList.querySelectorAll('[data-approve-btn]').forEach((btn) => {
                        btn.addEventListener('click', async () => {
                            const id = Number(btn.dataset.approveBtn);
                            const roleSel = pendingList.querySelector(`[data-approve-role="${id}"]`);
                            const role = roleSel ? roleSel.value : 'representante';
                            const { data: res } = await apiPostJson('api/users.php', { action: 'approve', id, role });
                            if (!res.ok) return showToast(res.error, 'error');
                            showToast(res.message, 'success');
                            loadUsers();
                            pollSync();
                        });
                    });

                    pendingList.querySelectorAll('[data-reject-btn]').forEach((btn) => {
                        btn.addEventListener('click', async () => {
                            const id = Number(btn.dataset.rejectBtn);
                            if (!confirm('¿Rechazar y eliminar esta solicitud de acceso?')) return;
                            const { data: res } = await apiPostJson('api/users.php', { action: 'delete', id });
                            if (!res.ok) return showToast(res.error, 'error');
                            showToast('Solicitud rechazada.', 'info');
                            loadUsers();
                            pollSync();
                        });
                    });
                } else {
                    pendingCard.classList.add('hidden');
                }

                if (users.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="6" class="empty-cell">No hay usuarios.</td></tr>';
                    return;
                }

                tbody.innerHTML = users.map((u) => {
                    const isSelf = Number(u.id) === Number(USER.id);
                    const statusBadge = u.status === 'activo'
                        ? '<span class="badge badge-success">Activo</span>'
                        : (u.status === 'pendiente'
                            ? '<span class="badge badge-warning">Pendiente</span>'
                            : '<span class="badge badge-danger">Bloqueado</span>');
                    return `
                        <tr>
                            <td><strong>${esc(u.full_name)}</strong> ${isSelf ? '<span class="muted small">(tú)</span>' : ''}</td>
                            <td><code>${esc(u.username)}</code></td>
                            <td>
                                <select class="select-input select-sm" data-u-role="${u.id}" ${isSelf ? 'disabled' : ''}>
                                    <option value="usuario" ${u.role === 'usuario' ? 'selected' : ''}>Usuario</option>
                                    <option value="representante" ${u.role === 'representante' ? 'selected' : ''}>Representante</option>
                                    <option value="admin" ${u.role === 'admin' ? 'selected' : ''}>Administrador</option>
                                </select>
                            </td>
                            <td>
                                ${isSelf ? statusBadge : `
                                <select class="select-input select-sm" data-u-status="${u.id}">
                                    <option value="activo" ${u.status === 'activo' ? 'selected' : ''}>Activo</option>
                                    <option value="pendiente" ${u.status === 'pendiente' ? 'selected' : ''}>Pendiente</option>
                                    <option value="bloqueado" ${u.status === 'bloqueado' ? 'selected' : ''}>Bloqueado</option>
                                </select>`}
                            </td>
                            <td class="small muted">${esc(formatDateTime(u.last_login_at))}</td>
                            <td>
                                <div class="btn-row">
                                    ${!isSelf ? `<button type="button" class="btn btn-primary btn-sm" data-u-save="${u.id}">Guardar</button>` : ''}
                                    <button type="button" class="btn btn-outline btn-sm" data-u-pwd="${u.id}" data-u-label="${esc(u.full_name)}">Clave</button>
                                    ${!isSelf ? `<button type="button" class="btn btn-outline btn-sm" data-u-del="${u.id}" style="color:var(--danger);">Borrar</button>` : ''}
                                </div>
                            </td>
                        </tr>
                    `;
                }).join('');

                tbody.querySelectorAll('[data-u-save]').forEach((btn) => {
                    btn.addEventListener('click', async () => {
                        const id = Number(btn.dataset.uSave);
                        const role = tbody.querySelector(`[data-u-role="${id}"]`).value;
                        const status = tbody.querySelector(`[data-u-status="${id}"]`).value;
                        const { data: res } = await apiPostJson('api/users.php', { action: 'update', id, role, status });
                        if (!res.ok) return showToast(res.error, 'error');
                        showToast(res.message, 'success');
                        loadUsers();
                        pollSync();
                    });
                });

                tbody.querySelectorAll('[data-u-pwd]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        document.getElementById('pwd-user-id').value = btn.dataset.uPwd;
                        document.getElementById('pwd-user-label').textContent = `Usuario: ${btn.dataset.uLabel}`;
                        document.getElementById('pwd-new').value = '';
                        openModal('modal-password');
                    });
                });

                tbody.querySelectorAll('[data-u-del]').forEach((btn) => {
                    btn.addEventListener('click', async () => {
                        const id = Number(btn.dataset.uDel);
                        if (!confirm('¿Eliminar definitivamente esta cuenta de usuario?')) return;
                        const { data: res } = await apiPostJson('api/users.php', { action: 'delete', id });
                        if (!res.ok) return showToast(res.error, 'error');
                        showToast(res.message, 'info');
                        loadUsers();
                        pollSync();
                    });
                });
            } catch (err) {
                showToast(err.message || 'Error al cargar usuarios.', 'error');
            }
        }

        document.getElementById('btn-refresh-users')?.addEventListener('click', loadUsers);

        document.getElementById('create-user-form')?.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = {
                action: 'create',
                full_name: document.getElementById('new-u-name').value.trim(),
                username: document.getElementById('new-u-username').value.trim(),
                password: document.getElementById('new-u-pass').value,
                role: document.getElementById('new-u-role').value,
            };
            const { data } = await apiPostJson('api/users.php', payload);
            if (!data.ok) return showToast(data.error, 'error');
            showToast(data.message, 'success');
            ev.target.reset();
            loadUsers();
        });

        document.getElementById('password-form')?.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const id = Number(document.getElementById('pwd-user-id').value);
            const password = document.getElementById('pwd-new').value;
            const { data } = await apiPostJson('api/users.php', { action: 'reset_password', id, password });
            if (!data.ok) return showToast(data.error, 'error');
            closeModal('modal-password');
            showToast(data.message, 'success');
        });

        // ==================== Ajustes y Auditoría ====================
        document.getElementById('settings-form')?.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = {
                action: 'save',
                election_title: document.getElementById('setting-title').value.trim(),
                allow_registration: document.getElementById('setting-allow-reg').checked,
            };
            const { data } = await apiPostJson('api/settings.php', payload);
            if (!data.ok) return showToast(data.error, 'error');
            showToast(data.message, 'success');
            pollSync();
        });

        document.getElementById('btn-reset-votes')?.addEventListener('click', async () => {
            const txt = prompt('Esta acción pondrá a cero TODOS los votos marcados (se mantiene el listado de afiliados).\n\nEscribe REINICIAR para confirmar:');
            if (txt === null) return;
            const { data } = await apiPostJson('api/settings.php', { action: 'reset_votes', confirm: txt });
            if (!data.ok) return showToast(data.error, 'error');
            showToast(data.message, 'warning');
            pollSync();
            if (state.census.loadedOnce) loadCensus(true);
        });

        document.getElementById('btn-purge-census')?.addEventListener('click', async () => {
            const txt = prompt('ATENCIÓN (RGPD): Se eliminarán PERMANENTEMENTE todos los afiliados del censo.\n\nEscribe BORRAR para confirmar:');
            if (txt === null) return;
            const { data } = await apiPostJson('api/settings.php', { action: 'purge_census', confirm: txt });
            if (!data.ok) return showToast(data.error, 'error');
            showToast(data.message, 'warning');
            pollSync();
            if (state.census.loadedOnce) loadCensus(true);
        });

        async function loadAudit() {
            const tbody = document.getElementById('audit-table-body');
            const params = new URLSearchParams({
                page: String(state.audit.page),
                per_page: '50',
                action_filter: state.audit.actionFilter,
            });
            try {
                const { data } = await apiFetch(`api/audit.php?${params.toString()}`);
                if (!data.ok) throw new Error(data.error);

                state.audit.totalPages = data.total_pages || 1;
                document.getElementById('audit-page-info').textContent = `Página ${state.audit.page} de ${state.audit.totalPages}`;
                document.getElementById('audit-prev').disabled = state.audit.page <= 1;
                document.getElementById('audit-next').disabled = state.audit.page >= state.audit.totalPages;

                const items = data.items || [];
                if (items.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="5" class="empty-cell">Sin registros de auditoría.</td></tr>';
                    return;
                }
                tbody.innerHTML = items.map((r) => `
                    <tr>
                        <td class="small">${esc(formatDateTime(r.created_at))}</td>
                        <td><strong>${esc(r.user_name)}</strong></td>
                        <td><code>${esc(r.action)}</code></td>
                        <td class="small">${esc(r.details)}</td>
                        <td class="small muted">${esc(r.ip_address)}</td>
                    </tr>
                `).join('');
            } catch (err) {
                showToast(err.message || 'Error al cargar auditoría.', 'error');
            }
        }

        document.getElementById('audit-filter')?.addEventListener('change', (ev) => {
            state.audit.actionFilter = ev.target.value;
            state.audit.page = 1;
            loadAudit();
        });
        document.getElementById('btn-refresh-audit')?.addEventListener('click', loadAudit);
        document.getElementById('audit-prev')?.addEventListener('click', () => {
            if (state.audit.page > 1) { state.audit.page--; loadAudit(); }
        });
        document.getElementById('audit-next')?.addEventListener('click', () => {
            if (state.audit.page < state.audit.totalPages) { state.audit.page++; loadAudit(); }
        });
    }

    // ==================== Arranque ====================
    pollSync();
    state.syncTimer = setInterval(pollSync, 4000);
})();
