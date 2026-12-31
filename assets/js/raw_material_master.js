/**
 * Cost360 - Raw Material Master Frontend Controller (Phase 2)
 * Connects to api/raw_material_master_api.php (public.items in active customer DB).
 */
(function () {
    'use strict';

    const cfg = window.C360_RM_CONFIG || {};
    const api = cfg.apiEndpoint || 'api/raw_material_master_api.php';
    const perms = cfg.permissions || {};

    const state = {
        page: 1,
        perPage: cfg.defaultPageSize || 25,
        totalPages: 1,
        sortBy: 'item_code',
        sortDir: 'ASC',
    };

    const el = (id) => document.getElementById(id);

    function esc(v) {
        if (v === null || v === undefined) return '';
        return String(v)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function fmtNum(v) {
        if (v === null || v === undefined || v === '') return '—';
        const n = Number(v);
        return Number.isFinite(n) ? n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 4 }) : esc(v);
    }

    function showNotice(msg, kind) {
        const box = el('rmNotice');
        if (!box) return;
        if (!msg) {
            box.style.display = 'none';
            box.textContent = '';
            return;
        }
        box.className = 'c360-rm-notice' + (kind ? ' ' + kind : '');
        box.textContent = msg;
        box.style.display = 'flex';
    }

    function populateSelect(selectEl, defaultLabel, values) {
        if (!selectEl) return;
        const current = selectEl.value;
        selectEl.innerHTML = `<option value="">${esc(defaultLabel)}</option>`;
        (values || []).forEach((v) => {
            const opt = document.createElement('option');
            opt.value = v;
            opt.textContent = v;
            selectEl.appendChild(opt);
        });
        if (current && (values || []).includes(current)) {
            selectEl.value = current;
        }
    }

    function populateDatalist(listId, values) {
        const dl = el(listId);
        if (!dl) return;
        dl.innerHTML = '';
        (values || []).forEach((v) => {
            const opt = document.createElement('option');
            opt.value = v;
            dl.appendChild(opt);
        });
    }

    async function loadFilters() {
        if (!cfg.customerId) return;
        try {
            const res = await fetch(`${api}?action=filters`, { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.success) return;
            const f = json.filters || {};
            populateSelect(el('rmFilterCategory'), 'All Categories', f.categories);
            populateSelect(el('rmFilterGroup'), 'All Groups', f.groups);
            populateSelect(el('rmFilterGrade'), 'All Grades', f.grades);
            populateSelect(el('rmFilterUom'), 'All UOMs', f.uoms);
            populateDatalist('rmCategoryList', f.categories);
            populateDatalist('rmGroupList', f.groups);
            populateDatalist('rmGradeList', f.grades);
            populateDatalist('rmUomList', f.uoms);
        } catch (e) {
            console.error('Failed to load RM filters:', e);
        }
    }

    async function loadList() {
        const tbody = el('rmTableBody');
        if (!cfg.customerId) {
            if (tbody) tbody.innerHTML = '<tr><td colspan="11" class="c360-rm-empty">Select a customer to view Raw Material Master records.</td></tr>';
            return;
        }
        const qs = new URLSearchParams({
            action: 'list',
            page: String(state.page),
            per_page: String(state.perPage),
            sort_by: state.sortBy,
            sort_dir: state.sortDir,
            search: (el('rmSearch')?.value || '').trim(),
            category: el('rmFilterCategory')?.value || '',
            group: el('rmFilterGroup')?.value || '',
            grade: el('rmFilterGrade')?.value || '',
            uom: el('rmFilterUom')?.value || '',
            status: el('rmFilterStatus')?.value || '',
        });

        try {
            const res = await fetch(`${api}?${qs.toString()}`, { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.success) {
                showNotice(json.message || 'Failed to load raw materials.', 'err');
                if (tbody) tbody.innerHTML = '<tr><td colspan="11" class="c360-rm-empty">Unable to load raw materials.</td></tr>';
                return;
            }

            const sum = json.summary || {};
            if (el('rmKpiTotal')) el('rmKpiTotal').textContent = String(sum.total ?? 0);
            if (el('rmKpiActive')) el('rmKpiActive').textContent = String(sum.active ?? 0);
            if (el('rmKpiInactive')) el('rmKpiInactive').textContent = String(sum.inactive ?? 0);

            const pg = json.pagination || { page: 1, per_page: state.perPage, total: 0, total_pages: 1 };
            state.page = pg.page;
            state.totalPages = pg.total_pages;

            const rows = json.data || [];
            if (!rows.length) {
                const msg = json.table_initialized === false
                    ? 'No raw material records yet for this customer. Click "+ Add Raw Material" to create the first entry.'
                    : 'No raw materials match the current filters.';
                tbody.innerHTML = `<tr><td colspan="11" class="c360-rm-empty">${esc(msg)}</td></tr>`;
            } else {
                const startIdx = (pg.page - 1) * pg.per_page;
                tbody.innerHTML = rows.map((r, i) => {
                    const isActive = String(r.status || 'Active').toLowerCase() === 'active';
                    const badgeCls = isActive ? 'active' : 'inactive';
                    const toggleLabel = isActive ? 'Deactivate' : 'Activate';
                    const toggleCls = isActive ? 'c360-rm-btn-danger-soft' : 'c360-rm-btn-success-soft';
                    const editBtn = perms.edit
                        ? `<button type="button" class="c360-rm-btn c360-rm-btn-xs" data-act="edit" data-id="${r.item_id}">Edit</button>
                           <button type="button" class="c360-rm-btn c360-rm-btn-xs ${toggleCls}" data-act="toggle" data-id="${r.item_id}" data-status="${esc(r.status)}">${toggleLabel}</button>`
                        : '';
                    return `<tr>
                        <td>${startIdx + i + 1}</td>
                        <td class="c360-rm-code">${esc(r.item_code)}</td>
                        <td>${esc(r.item_name)}</td>
                        <td>${esc(r.category || '—')}</td>
                        <td>${esc(r.item_group_name || r.item_group_code || '—')}</td>
                        <td>${esc(r.grade || '—')}</td>
                        <td>${esc(r.unit_of_measure || '—')}</td>
                        <td class="num">${fmtNum(r.net_weight_kg)}</td>
                        <td class="num">${fmtNum(r.gross_weight_kg)}</td>
                        <td><span class="c360-rm-badge ${badgeCls}">${esc(r.status || 'Active')}</span></td>
                        <td><div class="c360-rm-row-actions">
                            <button type="button" class="c360-rm-btn c360-rm-btn-xs" data-act="view" data-id="${r.item_id}">View</button>
                            ${editBtn}
                        </div></td>
                    </tr>`;
                }).join('');
            }

            if (el('rmPagerInfo')) {
                const from = rows.length ? ((pg.page - 1) * pg.per_page + 1) : 0;
                const to = rows.length ? (from + rows.length - 1) : 0;
                el('rmPagerInfo').textContent = `Showing ${from}–${to} of ${pg.total} records`;
            }
            if (el('rmPageLabel')) el('rmPageLabel').textContent = `Page ${pg.page} of ${pg.total_pages}`;
            if (el('rmPrevBtn')) el('rmPrevBtn').disabled = pg.page <= 1;
            if (el('rmNextBtn')) el('rmNextBtn').disabled = pg.page >= pg.total_pages;
        } catch (e) {
            console.error('Failed to load RM list:', e);
            showNotice('Network error while loading raw materials.', 'err');
        }
    }

    function clearFormErrors() {
        const alertBox = el('rmFormAlert');
        if (alertBox) { alertBox.style.display = 'none'; alertBox.textContent = ''; }
        document.querySelectorAll('#rmForm [data-err]').forEach((s) => { s.textContent = ''; });
        document.querySelectorAll('#rmForm .invalid').forEach((inp) => { inp.classList.remove('invalid'); });
    }

    function showFieldErrors(errors) {
        const map = {
            item_code: 'rmItemCode',
            item_name: 'rmItemName',
            category: 'rmCategory',
            item_group_code: 'rmGroupCode',
            item_group_name: 'rmGroupName',
            grade: 'rmGrade',
            status: 'rmStatus',
            unit_of_measure: 'rmUom',
            net_weight_kg: 'rmNetWeight',
            gross_weight_kg: 'rmGrossWeight',
            std_yield_pct: 'rmStdYield',
        };
        Object.keys(errors || {}).forEach((k) => {
            const sp = document.querySelector(`#rmForm [data-err="${k}"]`);
            if (sp) sp.textContent = errors[k];
            const inp = map[k] ? el(map[k]) : null;
            if (inp) inp.classList.add('invalid');
        });
    }

    function openFormModal(record) {
        clearFormErrors();
        const isEdit = !!(record && record.item_id);
        el('rmFormModalTitle').textContent = isEdit ? `Edit Raw Material (${record.item_code})` : 'Add Raw Material';
        el('rmItemId').value = isEdit ? String(record.item_id) : '';
        el('rmItemCode').value = isEdit ? (record.item_code || '') : '';
        el('rmItemType').value = cfg.canonicalType || 'Raw Material';
        el('rmItemName').value = isEdit ? (record.item_name || '') : '';
        el('rmCategory').value = isEdit ? (record.category || '') : '';
        el('rmGroupCode').value = isEdit ? (record.item_group_code || '') : '';
        el('rmGroupName').value = isEdit ? (record.item_group_name || '') : '';
        el('rmGrade').value = isEdit ? (record.grade || '') : '';
        el('rmStatus').value = isEdit ? (record.status || 'Active') : 'Active';
        el('rmUom').value = isEdit ? (record.unit_of_measure || '') : '';
        el('rmNetWeight').value = isEdit && record.net_weight_kg !== null ? record.net_weight_kg : '';
        el('rmGrossWeight').value = isEdit && record.gross_weight_kg !== null ? record.gross_weight_kg : '';
        el('rmStdYield').value = isEdit && record.std_yield_pct !== null ? record.std_yield_pct : '';
        el('rmFormModal').classList.add('open');
    }

    function closeFormModal() {
        el('rmFormModal').classList.remove('open');
    }

    async function openViewModal(id) {
        try {
            const res = await fetch(`${api}?action=get&id=${encodeURIComponent(id)}`, { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.success) {
                showNotice(json.message || 'Unable to load material details.', 'err');
                return;
            }
            const r = json.data;
            const fields = [
                ['Material ID', r.item_id],
                ['Material Code', r.item_code],
                ['Material Description', r.item_name],
                ['Material Type', r.item_type],
                ['Material Category', r.category || '—'],
                ['Material Group Code', r.item_group_code || '—'],
                ['Material Group', r.item_group_name || '—'],
                ['Grade', r.grade || '—'],
                ['Base UOM', r.unit_of_measure || '—'],
                ['Net Weight (kg)', fmtNum(r.net_weight_kg)],
                ['Gross Weight (kg)', fmtNum(r.gross_weight_kg)],
                ['Standard Yield %', fmtNum(r.std_yield_pct)],
                ['Status', r.status || 'Active'],
                ['Company / Division / Plant', [r.company_code, r.division_code, r.location_code].filter(Boolean).join(' / ') || '—'],
                ['Created At', r.created_at || '—'],
                ['Updated At', r.modified_at || '—'],
            ];
            el('rmViewBody').innerHTML = `<div class="c360-rm-detail-grid">${fields.map(([l, v]) => `<div class="c360-rm-detail-item"><strong>${esc(l)}</strong><span>${esc(v)}</span></div>`).join('')}</div>`;
            el('rmViewModal').classList.add('open');
        } catch (e) {
            showNotice('Network error while loading material details.', 'err');
        }
    }

    async function handleEdit(id) {
        try {
            const res = await fetch(`${api}?action=get&id=${encodeURIComponent(id)}`, { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.success) {
                showNotice(json.message || 'Unable to load material for editing.', 'err');
                return;
            }
            openFormModal(json.data);
        } catch (e) {
            showNotice('Network error while loading material.', 'err');
        }
    }

    async function handleToggle(id, currentStatus) {
        const isActive = String(currentStatus || 'Active').toLowerCase() === 'active';
        const action = isActive ? 'deactivate' : 'activate';
        const label = isActive ? 'deactivate' : 'reactivate';
        if (!window.confirm(`Are you sure you want to ${label} this raw material?`)) return;
        try {
            const res = await fetch(`${api}?action=${action}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ item_id: Number(id) }),
            });
            const json = await res.json();
            if (!res.ok || !json.success) {
                showNotice(json.message || `Failed to ${label} raw material.`, 'err');
                return;
            }
            showNotice(json.message || 'Status updated.', 'ok');
            await loadList();
        } catch (e) {
            showNotice('Network error while updating status.', 'err');
        }
    }

    async function handleSave(ev) {
        ev.preventDefault();
        clearFormErrors();
        const itemId = el('rmItemId').value.trim();
        const isEdit = itemId !== '';
        const payload = {
            item_code: el('rmItemCode').value.trim(),
            item_name: el('rmItemName').value.trim(),
            category: el('rmCategory').value.trim(),
            item_group_code: el('rmGroupCode').value.trim(),
            item_group_name: el('rmGroupName').value.trim(),
            grade: el('rmGrade').value.trim(),
            status: el('rmStatus').value,
            unit_of_measure: el('rmUom').value.trim(),
            net_weight_kg: el('rmNetWeight').value.trim(),
            gross_weight_kg: el('rmGrossWeight').value.trim(),
            std_yield_pct: el('rmStdYield').value.trim(),
        };
        if (isEdit) payload.item_id = Number(itemId);

        const saveBtn = el('rmFormSaveBtn');
        saveBtn.disabled = true;
        try {
            const res = await fetch(`${api}?action=${isEdit ? 'update' : 'create'}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            const json = await res.json();
            if (!res.ok || !json.success) {
                const alertBox = el('rmFormAlert');
                if (alertBox) {
                    alertBox.textContent = json.message || 'Validation failed.';
                    alertBox.style.display = 'flex';
                }
                if (json.errors) showFieldErrors(json.errors);
                return;
            }
            closeFormModal();
            showNotice(json.message || 'Saved successfully.', 'ok');
            await Promise.all([loadFilters(), loadList()]);
        } catch (e) {
            const alertBox = el('rmFormAlert');
            if (alertBox) {
                alertBox.textContent = 'Network error while saving raw material.';
                alertBox.style.display = 'flex';
            }
        } finally {
            saveBtn.disabled = false;
        }
    }

    function bindEvents() {
        el('rmAddBtn')?.addEventListener('click', () => openFormModal(null));
        el('rmRefreshBtn')?.addEventListener('click', () => { showNotice(''); loadFilters(); loadList(); });
        el('rmApplyBtn')?.addEventListener('click', () => { state.page = 1; loadList(); });
        el('rmResetBtn')?.addEventListener('click', () => {
            ['rmSearch', 'rmFilterCategory', 'rmFilterGroup', 'rmFilterGrade', 'rmFilterUom', 'rmFilterStatus'].forEach((id) => {
                if (el(id)) el(id).value = '';
            });
            state.page = 1;
            loadList();
        });
        el('rmSearch')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); state.page = 1; loadList(); }
        });
        el('rmPageSize')?.addEventListener('change', (e) => {
            state.perPage = Number(e.target.value) || 25;
            state.page = 1;
            loadList();
        });
        el('rmPrevBtn')?.addEventListener('click', () => { if (state.page > 1) { state.page--; loadList(); } });
        el('rmNextBtn')?.addEventListener('click', () => { if (state.page < state.totalPages) { state.page++; loadList(); } });
        el('rmFormCloseBtn')?.addEventListener('click', closeFormModal);
        el('rmFormCancelBtn')?.addEventListener('click', closeFormModal);
        el('rmForm')?.addEventListener('submit', handleSave);
        el('rmViewCloseBtn')?.addEventListener('click', () => el('rmViewModal').classList.remove('open'));
        el('rmViewDoneBtn')?.addEventListener('click', () => el('rmViewModal').classList.remove('open'));

        document.querySelectorAll('.c360-rm-table thead th.sortable').forEach((th) => {
            th.addEventListener('click', () => {
                const col = th.getAttribute('data-sort');
                if (!col) return;
                if (state.sortBy === col) {
                    state.sortDir = state.sortDir === 'ASC' ? 'DESC' : 'ASC';
                } else {
                    state.sortBy = col;
                    state.sortDir = 'ASC';
                }
                state.page = 1;
                loadList();
            });
        });

        el('rmTableBody')?.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-act]');
            if (!btn) return;
            const act = btn.getAttribute('data-act');
            const id = btn.getAttribute('data-id');
            if (act === 'view') openViewModal(id);
            else if (act === 'edit') handleEdit(id);
            else if (act === 'toggle') handleToggle(id, btn.getAttribute('data-status'));
        });
    }

    bindEvents();
    loadFilters();
    loadList();
})();
