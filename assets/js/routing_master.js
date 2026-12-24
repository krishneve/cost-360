/**
 * Cost360 - Routing Master Frontend Controller
 * (assets/js/routing_master.js)
 */
(function (window) {
  'use strict';

  class RoutingMasterController {
    constructor() {
      this.baseUrl = window.cost360BaseUrlPrefix || '';
      this.apiUrl = this.baseUrl + 'api/routing_api.php';
      this.perms = window.cost360RoutingPermissions || {
        canView: true, canCreate: false, canEdit: false, canDelete: false, canExport: true
      };
      this.ctx = window.cost360RoutingContext || {};

      this.rows = [];
      this.page = 1;
      this.limit = 25;
      this.total = 0;
      this.totalPages = 1;
      this.sortBy = '';
      this.sortDir = 'ASC';
      this.globalSearch = '';
      this.searchTimer = null;

      this.optionsCache = {
        locations: [],
        products: [],
        items: [],
        plants: []
      };

      this.modalOps = [];
      this.deleteTarget = null;
      this.currentViewId = null;
      this.currentSingleEditId = null;
      this.selectedImportFile = null;
      this.importPreviewRows = [];

      this.init();
    }

    async init() {
      this.bindCombos();
      this.bindDropzone();
      await this.loadOptions(true);
      await this.loadRecords();
    }

    async fetchJson(url, options = {}) {
      const resp = await fetch(url, {
        headers: { 'Accept': 'application/json', ...(options.headers || {}) },
        ...options
      });
      const data = await resp.json();
      if (!resp.ok || !data.success) {
        throw new Error(data.message || ('Request failed with HTTP ' + resp.status));
      }
      return data;
    }

    setLoading(loading) {
      const bar = document.getElementById('rtLoadingBar');
      if (bar) bar.classList.toggle('active', !!loading);
    }

    /* ============================================================
       OPTIONS & SEARCHABLE AUTOCOMPLETE COMBOBOXES
       ============================================================ */
    async loadOptions(initial = false) {
      try {
        const url = new URL(this.apiUrl, window.location.origin);
        url.searchParams.set('action', 'options');
        const data = await this.fetchJson(url.toString());

        this.optionsCache.locations = data.locations || [];
        this.optionsCache.products = data.products || [];
        this.optionsCache.items = data.items || [];
        this.optionsCache.plants = data.plants || [];

        const defaultLoc = initial ? (this.ctx.locationCode || '') : (document.getElementById('filterLocationCode')?.value || '');
        this.populateLocationSelect('filterLocationCode', this.optionsCache.locations, 'All Locations', defaultLoc);
        this.populateLocationSelect('rtLocationCode', this.optionsCache.locations, '-- Select Location --', '');
        this.populateLocationSelect('rtSingleLocationCode', this.optionsCache.locations, '-- Select Location --', '');
        this.populateDatalist('modalPlantList', this.optionsCache.plants, 'plant_name', 'plant_code');
      } catch (err) {
        this.showToast(err.message, 'error');
      }
    }

    populateLocationSelect(elId, locations, emptyLabel, selectedVal = '') {
      const el = document.getElementById(elId);
      if (!el) return;
      el.innerHTML = `<option value="">${this.esc(emptyLabel)}</option>`;
      (locations || []).forEach(loc => {
        const val = loc.code || '';
        const lbl = loc.name ? `${val} — ${loc.name} (${loc.type || 'Location'})` : val;
        const opt = document.createElement('option');
        opt.value = val;
        opt.textContent = lbl;
        if (selectedVal && String(val).toLowerCase() === String(selectedVal).toLowerCase()) {
          opt.selected = true;
        }
        el.appendChild(opt);
      });
    }

    populateDatalist(elId, items, valKey, descKey) {
      const el = document.getElementById(elId);
      if (!el) return;
      el.innerHTML = '';
      (items || []).forEach(it => {
        const val = it[valKey] || '';
        if (!val) return;
        const opt = document.createElement('option');
        opt.value = val;
        if (descKey && it[descKey]) opt.label = `${val} — ${it[descKey]}`;
        el.appendChild(opt);
      });
    }

    bindCombos() {
      this.setupCombo({
        inputId: 'filterProductCode',
        menuId: 'filterProductMenu',
        clearBtnId: 'clearFilterProduct',
        getItems: () => (this.optionsCache.products || []).map(p => ({
          value: p.product_code,
          sub: p.product_name || ''
        }))
      });

      this.setupCombo({
        inputId: 'filterItemCode',
        menuId: 'filterItemMenu',
        clearBtnId: 'clearFilterItem',
        getItems: () => (this.optionsCache.items || [])
          .filter(it => it.item_code && String(it.item_code).trim() !== '')
          .map(it => ({
            value: it.item_code,
            sub: it.item_desc || ''
          }))
      });

      this.setupCombo({
        inputId: 'rtProductCode',
        menuId: 'modalProductMenu',
        getItems: () => (this.optionsCache.products || []).map(p => ({
          value: p.product_code,
          sub: p.product_name || ''
        }))
      });

      this.setupCombo({
        inputId: 'rtItemNo',
        menuId: 'modalItemMenu',
        getItems: () => (this.optionsCache.items || []).map(it => ({
          value: it.item_no || it.item_code,
          sub: it.item_desc || it.item_code || '',
          raw: it
        })),
        onSelect: (chosen) => {
          const raw = chosen.raw || {};
          const codeEl = document.getElementById('rtItemCode');
          const descEl = document.getElementById('rtItemDesc');
          if (codeEl && !codeEl.value && raw.item_code) codeEl.value = raw.item_code;
          if (descEl && !descEl.value && raw.item_desc) descEl.value = raw.item_desc;
        }
      });

      document.addEventListener('click', (e) => {
        if (!e.target.closest('.c360-combo-wrap')) {
          document.querySelectorAll('.c360-combo-menu.open').forEach(m => m.classList.remove('open'));
        }
      });
    }

    setupCombo({ inputId, menuId, clearBtnId = null, getItems, onSelect = null }) {
      const input = document.getElementById(inputId);
      const menu = document.getElementById(menuId);
      const clearBtn = clearBtnId ? document.getElementById(clearBtnId) : null;
      if (!input || !menu) return;

      const updateClearBtn = () => {
        if (clearBtn) clearBtn.classList.toggle('visible', input.value.trim().length > 0);
      };

      const renderMenu = () => {
        const q = input.value.trim().toLowerCase();
        const list = (getItems() || []).filter(it => {
          if (!it.value) return false;
          if (!q) return true;
          return String(it.value).toLowerCase().includes(q) || String(it.sub || '').toLowerCase().includes(q);
        }).slice(0, 60);

        if (!list.length) {
          menu.classList.remove('open');
          menu.innerHTML = '';
          return;
        }

        menu.innerHTML = list.map((it, idx) => `
          <div class="c360-combo-option" data-idx="${idx}">
            <span style="font-weight: 700;">${this.esc(it.value)}</span>
            ${it.sub ? `<small>${this.esc(it.sub)}</small>` : ''}
          </div>
        `).join('');

        menu.querySelectorAll('.c360-combo-option').forEach((el, idx) => {
          el.addEventListener('mousedown', (ev) => {
            ev.preventDefault();
            const chosen = list[idx];
            input.value = chosen.value;
            menu.classList.remove('open');
            updateClearBtn();
            if (onSelect) onSelect(chosen);
          });
        });

        menu.classList.add('open');
      };

      input.addEventListener('focus', renderMenu);
      input.addEventListener('input', () => {
        updateClearBtn();
        renderMenu();
      });
      input.addEventListener('blur', () => {
        setTimeout(() => menu.classList.remove('open'), 150);
      });
      updateClearBtn();
    }

    clearCombo(inputId) {
      const input = document.getElementById(inputId);
      if (input) {
        input.value = '';
        input.dispatchEvent(new Event('input'));
      }
    }

    /* ============================================================
       LISTING, FILTERING, GLOBAL SEARCH, SORTING & PAGINATION
       ============================================================ */
    buildCurrentFilterParams() {
      const params = new URLSearchParams();
      const loc = document.getElementById('filterLocationCode')?.value || '';
      const prod = document.getElementById('filterProductCode')?.value.trim() || '';
      const itemCode = document.getElementById('filterItemCode')?.value.trim() || '';

      if (loc) params.set('location_code', loc);
      if (prod) params.set('product_code', prod);
      if (itemCode) params.set('item_code', itemCode);
      if (this.globalSearch) params.set('search', this.globalSearch);
      if (this.sortBy) {
        params.set('sort_by', this.sortBy);
        params.set('sort_dir', this.sortDir);
      }
      return params;
    }

    async loadRecords() {
      const tbody = document.getElementById('routingTableBody');
      this.setLoading(true);
      if (tbody && !this.rows.length) {
        tbody.innerHTML = '<tr><td colspan="8" style="text-align:center; padding: 2.5rem; color: var(--c360-text-muted);">Loading routing records...</td></tr>';
      }

      try {
        const params = this.buildCurrentFilterParams();
        params.set('action', 'list');
        params.set('page', String(this.page));
        params.set('limit', String(this.limit));

        const url = new URL(this.apiUrl, window.location.origin);
        url.search = params.toString();

        const res = await this.fetchJson(url.toString());
        this.rows = res.data || [];
        this.total = Number(res.total || 0);
        this.totalPages = Number(res.total_pages || 1);

        this.updateKpis(res.summary || {});
        this.renderTable();
        this.renderPagination();
        this.updateSortHeaders();
      } catch (err) {
        if (tbody) {
          tbody.innerHTML = `<tr><td colspan="8" style="text-align:center; padding: 2.5rem; color: #DC2626;">${this.esc(err.message)}</td></tr>`;
        }
        this.showToast(err.message, 'error');
      } finally {
        this.setLoading(false);
      }
    }

    updateKpis(summary) {
      const badge = document.getElementById('rtTotalBadge');
      if (badge) badge.textContent = `${this.total} Operations`;
      document.getElementById('kpiTotalOps').textContent = Number(summary.total_operations || 0).toLocaleString();
      document.getElementById('kpiDistinctItems').textContent = Number(summary.distinct_items || 0).toLocaleString();
      document.getElementById('kpiDistinctProducts').textContent = Number(summary.distinct_products || 0).toLocaleString();
      const opTimeVal = Number(summary.total_op_time || 0);
      const normHours = Number(summary.total_op_time_hours || 0);
      const normCount = Number(summary.normalized_ops_count || 0);
      const kpiEl = document.getElementById('kpiTotalOpTime');
      const kpiSub = kpiEl ? kpiEl.nextElementSibling : null;
      if (normCount > 0) {
        kpiEl.textContent = `${this.formatHours(normHours)} hrs`;
        if (kpiSub) {
          kpiSub.textContent = `Normalized hours (${normCount} ops) · Raw sum: ${this.formatNumber(opTimeVal)}`;
        }
      } else {
        kpiEl.textContent = Number.isInteger(opTimeVal) ? opTimeVal.toLocaleString() : opTimeVal.toFixed(2);
        if (kpiSub) {
          kpiSub.textContent = 'Cumulative OP Time across results';
        }
      }
    }

    renderTable() {
      const tbody = document.getElementById('routingTableBody');
      if (!tbody) return;

      if (!this.rows.length) {
        tbody.innerHTML = `
          <tr>
            <td colspan="8" style="text-align: center; padding: 3rem 1rem; color: var(--c360-text-muted);">
              <div style="font-weight: 700; font-size: 0.95rem; color: var(--c360-text-secondary); margin-bottom: 0.35rem;">No routing records found</div>
              <div style="font-size: 0.82rem;">Try adjusting Location, Product, Item Code, or Global Search — or click <strong>Add Routing</strong> / <strong>Import Excel</strong>.</div>
            </td>
          </tr>`;
        return;
      }

      let prevGroupKey = null;
      tbody.innerHTML = this.rows.map(row => {
        const groupKey = [row.company_code || '', row.division_code || '', row.location_code || '', row.product_code || '', row.item_no || row.item_code || row.id].join('|');
        const isFirstInGroup = groupKey !== prevGroupKey;
        prevGroupKey = groupKey;

        const itemNoDisplay = row.item_no ? this.esc(row.item_no) : '<span style="color:#94A3B8;">—</span>';
        const opCount = Number(row.item_op_count || 1);
        const opBadge = (isFirstInGroup && opCount > 1)
          ? `<span class="c360-op-count-badge" title="Operations defined for this item">${opCount} ops</span>`
          : '';

        const metaParts = [];
        if (row.location_code) metaParts.push('Loc: ' + row.location_code);
        if (row.product_code) metaParts.push('Prod: ' + row.product_code);
        const metaLine = isFirstInGroup && metaParts.length
          ? `<div class="c360-item-meta">${this.esc(metaParts.join(' · '))}</div>`
          : '';

        let opTimeHtml = '<span style="color:#94A3B8;">—</span>';
        if (row.op_time !== null && row.op_time !== undefined && row.op_time !== '') {
          const origTxt = this.formatNumber(row.op_time);
          const unitBadge = row.op_time_unit
            ? `<span style="display:inline-block; margin-left:0.35rem; font-size:0.7rem; font-weight:700; color:#033665; background:#E0F2FE; padding:0.1rem 0.4rem; border-radius:4px;">${this.esc(row.op_time_unit)}</span>`
            : '';
          const hrsLine = (row.op_time_hours !== null && row.op_time_hours !== undefined && row.op_time_hours !== '')
            ? `<div style="font-size:0.7rem; color:#64748B; font-weight:500;">${this.formatHours(row.op_time_hours)} hrs</div>`
            : '';
          opTimeHtml = `<div>${origTxt}${unitBadge}</div>${hrsLine}`;
        }

        const opNameText = row.op_name
          ? this.esc(row.op_name)
          : '<span style="color:#94A3B8;">—</span>';

        const actions = [];
        actions.push(`<button type="button" class="btn-action-sm btn-action-secondary" onclick="routingMaster.openViewModal(${Number(row.id)})" title="View complete routing for item">View</button>`);
        if (this.perms.canEdit) {
          actions.push(`<button type="button" class="btn-action-sm btn-action-primary" onclick="routingMaster.openSingleEditModal(${Number(row.id)})" title="Edit operation">Edit</button>`);
        }
        if (this.perms.canDelete) {
          actions.push(`<button type="button" class="c360-btn-danger-sm" onclick="routingMaster.openDeleteModal(${Number(row.id)}, 'single', '${this.escAttr(row.item_no || row.item_code || row.product_code || ('ID #' + row.id))}', '${this.escAttr(row.op_no || '')}', ${opCount})" title="Delete operation">Delete</button>`);
        }

        return `
          <tr class="${isFirstInGroup ? 'item-group-start' : 'item-group-cont'}">
            <td>
              ${isFirstInGroup ? `<code>${itemNoDisplay}</code>${opBadge}${metaLine}` : `<span style="color:#94A3B8; font-size:0.78rem;">↳ ${itemNoDisplay}</span>`}
            </td>
            <td>${row.item_code ? `<code>${this.esc(row.item_code)}</code>` : '<span style="color:#94A3B8;">—</span>'}</td>
            <td>${row.item_desc ? this.esc(row.item_desc) : '<span style="color:#94A3B8;">—</span>'}</td>
            <td><span class="c360-op-seq-pill">${this.esc(row.op_no ?? '—')}</span></td>
            <td style="font-weight: 600;">${opNameText}</td>
            <td style="text-align: right; font-variant-numeric: tabular-nums; font-weight: 600;">${opTimeHtml}</td>
            <td>${row.plant_name ? this.esc(row.plant_name) : '<span style="color:#94A3B8;">—</span>'}</td>
            <td class="actions-cell"><div class="table-action-group">${actions.join('')}</div></td>
          </tr>`;
      }).join('');
    }

    renderPagination() {
      const info = document.getElementById('rtPaginationInfo');
      const ctrl = document.getElementById('rtPaginationControls');
      const start = this.total === 0 ? 0 : ((this.page - 1) * this.limit) + 1;
      const end = Math.min(this.total, this.page * this.limit);
      if (info) info.textContent = `Showing ${start} to ${end} of ${this.total} records`;
      if (!ctrl) return;

      const btns = [];
      btns.push(`<button type="button" class="c360-page-btn" ${this.page <= 1 ? 'disabled' : ''} onclick="routingMaster.goToPage(${this.page - 1})">Prev</button>`);

      const maxBtns = 5;
      let pStart = Math.max(1, this.page - Math.floor(maxBtns / 2));
      let pEnd = Math.min(this.totalPages, pStart + maxBtns - 1);
      if (pEnd - pStart + 1 < maxBtns) {
        pStart = Math.max(1, pEnd - maxBtns + 1);
      }

      for (let p = pStart; p <= pEnd; p++) {
        btns.push(`<button type="button" class="c360-page-btn ${p === this.page ? 'active' : ''}" onclick="routingMaster.goToPage(${p})">${p}</button>`);
      }

      btns.push(`<button type="button" class="c360-page-btn" ${this.page >= this.totalPages ? 'disabled' : ''} onclick="routingMaster.goToPage(${this.page + 1})">Next</button>`);
      ctrl.innerHTML = btns.join('');
    }

    updateSortHeaders() {
      document.querySelectorAll('#routingTable thead th.sortable').forEach(th => {
        th.classList.remove('sort-asc', 'sort-desc');
        if (th.dataset.sort === this.sortBy) {
          th.classList.add(this.sortDir === 'DESC' ? 'sort-desc' : 'sort-asc');
        }
      });
    }

    onSort(col) {
      if (this.sortBy === col) {
        this.sortDir = this.sortDir === 'ASC' ? 'DESC' : 'ASC';
      } else {
        this.sortBy = col;
        this.sortDir = 'ASC';
      }
      this.page = 1;
      this.loadRecords();
    }

    applyFilters() {
      this.page = 1;
      this.loadRecords();
    }

    async resetFilters() {
      const locEl = document.getElementById('filterLocationCode');
      if (locEl) locEl.value = '';
      this.clearCombo('filterProductCode');
      this.clearCombo('filterItemCode');
      this.sortBy = '';
      this.sortDir = 'ASC';
      this.page = 1;
      await this.loadRecords();
    }

    onGlobalSearch(val) {
      const clearBtn = document.getElementById('clearGlobalSearch');
      if (clearBtn) clearBtn.classList.toggle('visible', String(val || '').trim().length > 0);
      clearTimeout(this.searchTimer);
      this.searchTimer = setTimeout(() => {
        this.globalSearch = String(val || '').trim();
        this.page = 1;
        this.loadRecords();
      }, 280);
    }

    clearGlobalSearch() {
      clearTimeout(this.searchTimer);
      const input = document.getElementById('rtGlobalSearch');
      const clearBtn = document.getElementById('clearGlobalSearch');
      if (input) input.value = '';
      if (clearBtn) clearBtn.classList.remove('visible');
      this.globalSearch = '';
      this.page = 1;
      this.loadRecords();
    }

    onPerPageChange(val) {
      this.limit = Number(val) || 25;
      this.page = 1;
      this.loadRecords();
    }

    goToPage(p) {
      if (p < 1 || p > this.totalPages) return;
      this.page = p;
      this.loadRecords();
    }

    /* ============================================================
       ADD / EDIT COMPLETE ITEM ROUTING MODAL
       ============================================================ */
    openAddModal() {
      document.getElementById('rtModalTitle').textContent = 'Add Routing';
      document.getElementById('rtEditId').value = '';
      document.getElementById('rtProductCode').value = '';
      document.getElementById('rtItemNo').value = '';
      document.getElementById('rtItemCode').value = '';
      document.getElementById('rtItemDesc').value = '';
      document.getElementById('rtPlantName').value = this.ctx.plantName || '';

      const defaultLoc = document.getElementById('filterLocationCode')?.value || this.ctx.locationCode || '';
      this.populateLocationSelect('rtLocationCode', this.optionsCache.locations, '-- Select Location --', defaultLoc);
      const unitEl = document.getElementById('rtBundleTimeUnit');
      if (unitEl) unitEl.value = '';

      this.modalOps = [{ id: null, op_no: 10, op_name: '', op_time: '' }];
      this.renderOperationsBuilder();
      document.getElementById('routingFormModal').classList.add('open');
    }

    async openEditBundleModal(id) {
      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=get&id=${Number(id)}`);
        const anchor = res.data.anchor;
        const ops = res.data.operations || [];

        document.getElementById('rtModalTitle').textContent = `Edit Complete Routing — ${anchor.item_no || anchor.item_code || anchor.product_code || ('ID #' + id)}`;
        document.getElementById('rtEditId').value = String(anchor.id);

        this.populateLocationSelect('rtLocationCode', this.optionsCache.locations, '-- Select Location --', anchor.location_code || '');
        document.getElementById('rtProductCode').value = anchor.product_code || '';
        document.getElementById('rtItemNo').value = anchor.item_no || '';
        document.getElementById('rtItemCode').value = anchor.item_code || '';
        document.getElementById('rtItemDesc').value = anchor.item_desc || '';
        document.getElementById('rtPlantName').value = anchor.plant_name || '';

        const unitsSet = [...new Set(ops.map(o => o.op_time_unit).filter(Boolean))];
        const unitEl = document.getElementById('rtBundleTimeUnit');
        if (unitEl) unitEl.value = unitsSet.length === 1 ? unitsSet[0] : '';

        this.modalOps = ops.map(op => ({
          id: op.id,
          op_no: op.op_no !== null && op.op_no !== undefined ? Number(op.op_no) : '',
          op_name: op.op_name || '',
          op_time: (op.op_time !== null && op.op_time !== undefined && op.op_time !== '') ? String(Number(op.op_time)) : ''
        }));

        if (!this.modalOps.length) {
          this.modalOps = [{ id: null, op_no: 10, op_name: '', op_time: '' }];
        }

        this.renderOperationsBuilder();
        document.getElementById('routingFormModal').classList.add('open');
      } catch (err) {
        this.showToast(err.message, 'error');
      }
    }

    closeFormModal() {
      document.getElementById('routingFormModal').classList.remove('open');
    }

    addOperationRow() {
      this.syncOperationsFromDom();
      let maxOp = 0;
      this.modalOps.forEach(op => {
        const n = parseInt(op.op_no, 10);
        if (!isNaN(n) && n > maxOp) maxOp = n;
      });
      const nextOp = maxOp > 0 ? maxOp + 10 : 10;
      this.modalOps.push({ id: null, op_no: nextOp, op_name: '', op_time: '' });
      this.renderOperationsBuilder();
    }

    removeOperationRow(index) {
      this.syncOperationsFromDom();
      if (this.modalOps.length <= 1) {
        this.showToast('At least one manufacturing operation is required.', 'warning');
        return;
      }
      this.modalOps.splice(index, 1);
      this.renderOperationsBuilder();
    }

    moveOperationRow(index, delta) {
      this.syncOperationsFromDom();
      const target = index + delta;
      if (target < 0 || target >= this.modalOps.length) return;
      const tmp = this.modalOps[index];
      this.modalOps[index] = this.modalOps[target];
      this.modalOps[target] = tmp;
      this.renderOperationsBuilder();
    }

    syncOperationsFromDom() {
      const rows = document.querySelectorAll('#rtOperationsBody tr');
      if (!rows.length) return;
      this.modalOps = Array.from(rows).map(tr => ({
        id: tr.dataset.opId ? Number(tr.dataset.opId) : null,
        op_no: tr.querySelector('.op-no-input')?.value.trim() || '',
        op_name: tr.querySelector('.op-name-input')?.value.trim() || '',
        op_time: tr.querySelector('.op-time-input')?.value.trim() || ''
      }));
    }

    renderOperationsBuilder() {
      const tbody = document.getElementById('rtOperationsBody');
      if (!tbody) return;

      tbody.innerHTML = this.modalOps.map((op, idx) => `
        <tr data-op-id="${op.id ? Number(op.id) : ''}">
          <td>
            <input type="number" min="1" step="1" class="c360-input op-no-input" value="${this.escAttr(op.op_no)}" placeholder="10" required>
          </td>
          <td>
            <input type="text" class="c360-input op-name-input" value="${this.escAttr(op.op_name)}" placeholder="Enter operation name" required>
          </td>
          <td>
            <input type="number" min="0" step="any" class="c360-input op-time-input" value="${this.escAttr(op.op_time)}" placeholder="Optional">
          </td>
          <td style="text-align: center; white-space: nowrap;">
            <button type="button" class="btn-action-sm btn-action-secondary" onclick="routingMaster.moveOperationRow(${idx}, -1)" ${idx === 0 ? 'disabled' : ''} title="Move Up">&uarr;</button>
            <button type="button" class="btn-action-sm btn-action-secondary" onclick="routingMaster.moveOperationRow(${idx}, 1)" ${idx === this.modalOps.length - 1 ? 'disabled' : ''} title="Move Down">&darr;</button>
            <button type="button" class="c360-btn-danger-sm" onclick="routingMaster.removeOperationRow(${idx})">Delete</button>
          </td>
        </tr>
      `).join('');
    }

    async saveRouting() {
      this.syncOperationsFromDom();

      const editId = document.getElementById('rtEditId').value.trim();
      const locationCode = document.getElementById('rtLocationCode').value.trim();
      const productCode = document.getElementById('rtProductCode').value.trim();
      const itemNo = document.getElementById('rtItemNo').value.trim();
      const itemCode = document.getElementById('rtItemCode').value.trim();
      const itemDesc = document.getElementById('rtItemDesc').value.trim();
      const plantName = document.getElementById('rtPlantName').value.trim();
      const bundleTimeUnit = document.getElementById('rtBundleTimeUnit')?.value.trim() || '';

      if (!itemNo) {
        this.showToast('Item No is required.', 'warning');
        return;
      }
      if (!this.modalOps.length) {
        this.showToast('Add at least one manufacturing operation.', 'warning');
        return;
      }

      const seenOps = new Set();
      for (let i = 0; i < this.modalOps.length; i++) {
        const op = this.modalOps[i];
        const opNoInt = Number(op.op_no);
        if (!op.op_no || !Number.isInteger(opNoInt) || opNoInt <= 0) {
          this.showToast(`Row #${i + 1}: OP No must be a positive integer.`, 'warning');
          return;
        }
        if (seenOps.has(opNoInt)) {
          this.showToast(`Duplicate OP No ${opNoInt} found in operations list.`, 'warning');
          return;
        }
        seenOps.add(opNoInt);
        if (!op.op_name) {
          this.showToast(`OP No ${opNoInt}: Operation Name is required.`, 'warning');
          return;
        }
        if (op.op_time !== '' && (isNaN(Number(op.op_time)) || Number(op.op_time) < 0)) {
          this.showToast(`OP No ${opNoInt}: OP Time must be a non-negative number or blank.`, 'warning');
          return;
        }
      }

      const btn = document.getElementById('btnSaveRouting');
      btn.disabled = true;
      btn.textContent = 'Saving...';

      try {
        const action = editId ? 'update' : 'create';
        const res = await this.fetchJson(`${this.apiUrl}?action=${action}`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            id: editId ? Number(editId) : null,
            location_code: locationCode,
            product_code: productCode,
            item_no: itemNo,
            item_code: itemCode,
            item_desc: itemDesc,
            plant_name: plantName,
            op_time_unit: bundleTimeUnit,
            operations: this.modalOps
          })
        });

        this.showToast(res.message || 'Routing saved successfully.', 'success');
        this.closeFormModal();
        await this.loadOptions(false);
        await this.loadRecords();
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Save Routing';
      }
    }

    /* ============================================================
       EDIT INDIVIDUAL OPERATION MODAL
       ============================================================ */
    async openSingleEditModal(id) {
      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=get&id=${Number(id)}`);
        const a = res.data.anchor;
        this.currentSingleEditId = Number(a.id);

        document.getElementById('rtSingleModalTitle').textContent = `Edit Operation — ${a.item_no || a.item_code || ('ID #' + a.id)} (OP ${a.op_no ?? ''})`;
        document.getElementById('rtSingleId').value = String(a.id);
        document.getElementById('rtSingleCompany').textContent = a.company_code || this.ctx.companyCode || '—';
        document.getElementById('rtSingleDivision').textContent = a.division_code || this.ctx.divisionCode || 'All Divisions';
        this.populateLocationSelect('rtSingleLocationCode', this.optionsCache.locations, '-- Select Location --', a.location_code || '');

        document.getElementById('rtSingleProductCode').value = a.product_code || '';
        document.getElementById('rtSingleItemNo').value = a.item_no || '';
        document.getElementById('rtSingleItemCode').value = a.item_code || '';
        document.getElementById('rtSingleItemDesc').value = a.item_desc || '';
        document.getElementById('rtSingleOpNo').value = a.op_no ?? '';
        document.getElementById('rtSingleOpName').value = a.op_name || '';
        document.getElementById('rtSingleOpTime').value = (a.op_time !== null && a.op_time !== undefined && a.op_time !== '') ? String(Number(a.op_time)) : '';
        const singleUnitEl = document.getElementById('rtSingleOpTimeUnit');
        if (singleUnitEl) singleUnitEl.value = a.op_time_unit || '';
        document.getElementById('rtSinglePlantName').value = a.plant_name || '';

        document.getElementById('routingSingleEditModal').classList.add('open');
      } catch (err) {
        this.showToast(err.message, 'error');
      }
    }

    closeSingleEditModal() {
      document.getElementById('routingSingleEditModal').classList.remove('open');
    }

    switchToBundleEdit() {
      const id = this.currentSingleEditId;
      this.closeSingleEditModal();
      if (id) this.openEditBundleModal(id);
    }

    async saveSingleOperation() {
      const id = Number(document.getElementById('rtSingleId').value);
      const btn = document.getElementById('btnSaveSingleOp');
      btn.disabled = true;
      btn.textContent = 'Saving...';

      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=update_single`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            id: id,
            location_code: document.getElementById('rtSingleLocationCode').value.trim(),
            product_code: document.getElementById('rtSingleProductCode').value.trim(),
            item_no: document.getElementById('rtSingleItemNo').value.trim(),
            item_code: document.getElementById('rtSingleItemCode').value.trim(),
            item_desc: document.getElementById('rtSingleItemDesc').value.trim(),
            op_no: document.getElementById('rtSingleOpNo').value.trim(),
            op_name: document.getElementById('rtSingleOpName').value.trim(),
            op_time: document.getElementById('rtSingleOpTime').value.trim(),
            op_time_unit: document.getElementById('rtSingleOpTimeUnit')?.value.trim() || '',
            plant_name: document.getElementById('rtSinglePlantName').value.trim()
          })
        });

        this.showToast(res.message || 'Operation updated successfully.', 'success');
        this.closeSingleEditModal();
        await this.loadOptions(false);
        await this.loadRecords();
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Save Operation';
      }
    }

    /* ============================================================
       VIEW COMPLETE ITEM ROUTING MODAL
       ============================================================ */
    async openViewModal(id) {
      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=get&id=${Number(id)}`);
        const a = res.data.anchor;
        const ops = res.data.operations || [];
        const totals = res.data.totals || {};
        this.currentViewId = Number(a.id);

        const itemLabel = a.item_no || a.item_code || a.product_code || ('ID #' + a.id);
        document.getElementById('rtViewTitle').textContent = `Complete Routing — ${itemLabel}`;

        const editBtn = document.getElementById('btnViewToEdit');
        if (editBtn) {
          editBtn.style.display = this.perms.canEdit ? 'inline-flex' : 'none';
          editBtn.onclick = () => {
            this.closeViewModal();
            this.openEditBundleModal(this.currentViewId);
          };
        }

        const delBtn = document.getElementById('btnViewDeleteComplete');
        if (delBtn) {
          delBtn.style.display = this.perms.canDelete ? 'inline-flex' : 'none';
          delBtn.onclick = () => {
            this.closeViewModal();
            this.openDeleteModal(this.currentViewId, 'item', itemLabel, '', ops.length);
          };
        }

        const opsRowsHtml = ops.map(op => {
          const rawCell = (op.op_time !== null && op.op_time !== undefined && op.op_time !== '')
            ? `${this.formatNumber(op.op_time)}${op.op_time_unit ? ' <span style="font-size:0.72rem; color:#033665; font-weight:700;">' + this.esc(op.op_time_unit) + '</span>' : ''}`
            : '—';
          const hrsCell = (op.op_time_hours !== null && op.op_time_hours !== undefined && op.op_time_hours !== '')
            ? `${this.formatHours(op.op_time_hours)} hrs`
            : '—';
          return `
            <tr>
              <td><span class="c360-op-seq-pill">${this.esc(op.op_no ?? '—')}</span></td>
              <td style="font-weight: 600;">${this.esc(op.op_name || '—')}</td>
              <td style="text-align: right; font-variant-numeric: tabular-nums;">${rawCell}</td>
              <td style="text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; color: #033665;">${hrsCell}</td>
              <td>${this.esc(op.plant_name || '—')}</td>
            </tr>
          `;
        }).join('');

        const exactHrsPerPiece = Number(totals.exact_total_op_time_hours || 0);
        const normalizedCount = Number(totals.normalized_ops_count || 0);
        const unconvertedCount = Number(totals.unconverted_ops_count || 0);
        const unitsLabel = (totals.units_used || []).length ? totals.units_used.join(', ') : 'Legacy / Unspecified';

        document.getElementById('rtViewBody').innerHTML = `
          <div class="c360-form-section">
            <div class="c360-form-section-title"><span>Organizational &amp; Item Details</span></div>
            <div class="c360-detail-grid">
              <div class="c360-detail-item"><div class="c360-detail-label">Company Code</div><div class="c360-detail-value">${this.esc(a.company_code || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Division Code</div><div class="c360-detail-value">${this.esc(a.division_code || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Location Code</div><div class="c360-detail-value">${this.esc(a.location_code || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Product Code</div><div class="c360-detail-value">${this.esc(a.product_code || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Item No</div><div class="c360-detail-value"><code>${this.esc(a.item_no || '—')}</code></div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Item Code</div><div class="c360-detail-value">${this.esc(a.item_code || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Item Description</div><div class="c360-detail-value">${this.esc(a.item_desc || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Plant Name</div><div class="c360-detail-value">${this.esc(a.plant_name || '—')}</div></div>
            </div>
          </div>

          <div class="c360-form-section">
            <div class="c360-form-section-title">
              <span>Manufacturing Operations Sequence (${ops.length})</span>
              <span style="font-size:0.75rem; font-weight:600; color:var(--c360-text-secondary);">Unit(s): ${this.esc(unitsLabel)}</span>
            </div>
            <div class="table-responsive">
              <table class="c360-rt-table">
                <thead>
                  <tr>
                    <th>OP No</th>
                    <th>Operation Name</th>
                    <th style="text-align:right;">OP Time</th>
                    <th style="text-align:right;">Normalized (Hours)</th>
                    <th>Plant Name</th>
                  </tr>
                </thead>
                <tbody>${opsRowsHtml}</tbody>
              </table>
            </div>
            <div style="margin-top:0.75rem; padding:0.75rem 0.9rem; background:#F0F9FF; border:1px solid #BAE6FD; border-radius:6px; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:0.75rem;">
              <div>
                <div style="font-size:0.72rem; font-weight:700; color:#0369A1; text-transform:uppercase;">Total Routing Hours Per Piece (Sales Labour Basis)</div>
                <div style="font-size:1rem; font-weight:800; color:#033665; margin-top:0.15rem;">
                  ${normalizedCount > 0 ? `${this.formatHours(exactHrsPerPiece)} Hours / piece` : 'No normalized unit assigned yet'}
                  ${unconvertedCount > 0 ? `<span style="font-size:0.74rem; font-weight:600; color:#B45309; margin-left:0.5rem;">(${unconvertedCount} legacy op(s) without unit)</span>` : ''}
                </div>
              </div>
              <div style="display:flex; align-items:center; gap:0.5rem; font-size:0.8rem;">
                <label for="rtViewSalesQty" style="font-weight:700; color:#033665;">Qty:</label>
                <input type="number" min="0" step="1" id="rtViewSalesQty" value="100" style="width:82px; height:30px; padding:0.2rem 0.45rem; border:1px solid #93C5FD; border-radius:5px; font-weight:700; text-align:right;" oninput="routingMaster.updateViewQtyTotal(${exactHrsPerPiece})">
                <span style="font-weight:700; color:#033665;">= <span id="rtViewQtyHoursTotal">${this.formatHours(exactHrsPerPiece * 100)}</span> hrs</span>
              </div>
            </div>
          </div>

          <div class="c360-form-section">
            <div class="c360-form-section-title"><span>Audit Information</span></div>
            <div class="c360-detail-grid">
              <div class="c360-detail-item"><div class="c360-detail-label">Created By</div><div class="c360-detail-value">${this.esc(a.created_by_name || 'System')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Created At</div><div class="c360-detail-value">${this.esc(this.formatTimestamp(a.created_at))}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Modified By</div><div class="c360-detail-value">${this.esc(a.modified_by_name || 'System')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Modified At</div><div class="c360-detail-value">${this.esc(this.formatTimestamp(a.modified_at))}</div></div>
            </div>
          </div>
        `;

        document.getElementById('routingViewModal').classList.add('open');
      } catch (err) {
        this.showToast(err.message, 'error');
      }
    }

    updateViewQtyTotal(exactHrsPerPiece) {
      const qtyEl = document.getElementById('rtViewSalesQty');
      const outEl = document.getElementById('rtViewQtyHoursTotal');
      if (!qtyEl || !outEl) return;
      const qty = Math.max(0, Number(qtyEl.value || 0));
      outEl.textContent = this.formatHours(Number(exactHrsPerPiece || 0) * qty);
    }

    closeViewModal() {
      document.getElementById('routingViewModal').classList.remove('open');
    }

    /* ============================================================
       EXPLICIT DELETE CONFIRMATION MODAL
       ============================================================ */
    openDeleteModal(id, scope, itemLabel, opNo, opCount) {
      this.deleteTarget = { id, scope, opCount };
      const title = document.getElementById('rtDeleteTitle');
      const body = document.getElementById('rtDeleteBody');
      const checkWrap = document.getElementById('rtDeleteConfirmCheckWrap');
      const check = document.getElementById('rtDeleteExplicitCheck');
      const btn = document.getElementById('btnConfirmDelete');

      if (scope === 'item') {
        title.textContent = 'Delete Complete Routing';
        body.innerHTML = `<p style="margin-top:0;">You are about to permanently delete the <strong>complete routing (${opCount} operation(s))</strong> for item <strong>${this.esc(itemLabel)}</strong>.</p>`;
        checkWrap.style.display = 'flex';
        check.checked = false;
        btn.disabled = true;
        btn.textContent = 'Delete Complete Routing';
      } else {
        title.textContent = 'Delete Individual Operation';
        body.innerHTML = `<p style="margin-top:0;">Are you sure you want to delete operation <strong>OP ${this.esc(opNo || '—')}</strong> for item <strong>${this.esc(itemLabel)}</strong>?</p>`;
        checkWrap.style.display = 'none';
        check.checked = false;
        btn.disabled = false;
        btn.textContent = 'Delete Operation';
      }

      document.getElementById('routingDeleteModal').classList.add('open');
    }

    onDeleteCheckChange() {
      const check = document.getElementById('rtDeleteExplicitCheck');
      const btn = document.getElementById('btnConfirmDelete');
      if (btn && this.deleteTarget?.scope === 'item') {
        btn.disabled = !check.checked;
      }
    }

    closeDeleteModal() {
      document.getElementById('routingDeleteModal').classList.remove('open');
      this.deleteTarget = null;
    }

    async confirmDelete() {
      if (!this.deleteTarget) return;
      if (this.deleteTarget.scope === 'item' && !document.getElementById('rtDeleteExplicitCheck').checked) {
        this.showToast('Please check the explicit confirmation box first.', 'warning');
        return;
      }

      const btn = document.getElementById('btnConfirmDelete');
      btn.disabled = true;
      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=delete`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: this.deleteTarget.id, scope: this.deleteTarget.scope })
        });
        this.showToast(res.message || 'Deleted successfully.', 'success');
        this.closeDeleteModal();
        await this.loadOptions(false);
        await this.loadRecords();
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
      }
    }

    /* ============================================================
       EXCEL IMPORT (PREVIEW + VALIDATION + CONFIRM) & EXPORT
       ============================================================ */
    bindDropzone() {
      const dz = document.getElementById('rtImportDropzone');
      if (!dz) return;
      ['dragenter', 'dragover'].forEach(ev => dz.addEventListener(ev, (e) => {
        e.preventDefault(); e.stopPropagation(); dz.classList.add('dragover');
      }));
      ['dragleave', 'drop'].forEach(ev => dz.addEventListener(ev, (e) => {
        e.preventDefault(); e.stopPropagation(); dz.classList.remove('dragover');
      }));
      dz.addEventListener('drop', (e) => {
        const files = e.dataTransfer?.files;
        if (files && files.length) this.onImportFileSelected(files[0]);
      });
    }

    openImportModal() {
      this.selectedImportFile = null;
      this.importPreviewRows = [];
      this.selectedImportUnit = '';
      document.getElementById('rtImportFileInput').value = '';
      const unitSel = document.getElementById('rtImportTimeUnit');
      if (unitSel) unitSel.value = '';
      const errBox = document.getElementById('rtImportUnitError');
      if (errBox) { errBox.style.display = 'none'; errBox.textContent = ''; }
      document.getElementById('rtSelectedFileBar').style.display = 'none';
      document.getElementById('rtImportPreviewSection').style.display = 'none';
      document.getElementById('rtImportConfirmCheck').checked = false;
      document.getElementById('btnCommitImport').disabled = true;
      document.getElementById('routingImportModal').classList.add('open');
    }

    closeImportModal() {
      document.getElementById('routingImportModal').classList.remove('open');
    }

    onImportUnitChange() {
      const unit = document.getElementById('rtImportTimeUnit')?.value.trim() || '';
      const errBox = document.getElementById('rtImportUnitError');
      if (errBox && unit) {
        errBox.style.display = 'none';
        errBox.textContent = '';
      }
      this.selectedImportUnit = unit;
      if (this.selectedImportFile) {
        if (unit) {
          this.previewImportFile();
        } else {
          document.getElementById('rtImportPreviewSection').style.display = 'none';
          document.getElementById('rtImportConfirmCheck').checked = false;
          document.getElementById('btnCommitImport').disabled = true;
        }
      }
    }

    onImportFileSelected(file) {
      if (!file) return;
      this.selectedImportFile = file;
      this.importPreviewRows = [];
      document.getElementById('rtSelectedFileName').textContent = `${file.name} (${Math.max(1, Math.round(file.size / 1024))} KB)`;
      document.getElementById('rtSelectedFileBar').style.display = 'flex';
      document.getElementById('rtImportPreviewSection').style.display = 'none';
      document.getElementById('rtImportConfirmCheck').checked = false;
      document.getElementById('btnCommitImport').disabled = true;
    }

    async previewImportFile() {
      const unit = document.getElementById('rtImportTimeUnit')?.value.trim() || '';
      const errBox = document.getElementById('rtImportUnitError');
      if (!unit) {
        const msg = 'Please select an OPTime Unit (Seconds, Minutes, or Hours) before previewing or importing.';
        if (errBox) {
          errBox.textContent = msg;
          errBox.style.display = 'block';
        }
        this.showToast(msg, 'warning');
        return;
      }
      if (errBox) {
        errBox.style.display = 'none';
        errBox.textContent = '';
      }
      if (!this.selectedImportFile) {
        this.showToast('Please select a file first.', 'warning');
        return;
      }

      const btn = document.getElementById('btnPreviewImport');
      btn.disabled = true;
      btn.textContent = 'Validating...';

      try {
        const formData = new FormData();
        formData.append('file', this.selectedImportFile);
        formData.append('op_time_unit', unit);

        const resp = await fetch(`${this.apiUrl}?action=import_preview`, {
          method: 'POST',
          body: formData
        });
        const res = await resp.json();
        if (!resp.ok || !res.success) {
          throw new Error(res.message || 'Failed to parse file.');
        }

        const activeUnit = res.op_time_unit || unit;
        this.selectedImportUnit = activeUnit;
        const rows = res.rows || [];
        this.importPreviewRows = rows.filter(r => r.valid);

        const summaryEl = document.getElementById('rtImportSummary');
        summaryEl.innerHTML = `
          <span class="c360-import-pill" style="background:#EFF6FF; color:#033665; border:1px solid #93C5FD;">OPTime Unit: ${this.esc(activeUnit)}</span>
          <span class="c360-import-pill" style="background:#EFF6FF; color:#1D4ED8; border:1px solid #BFDBFE;">Total Rows: ${res.total_rows}</span>
          <span class="c360-import-pill" style="background:#ECFDF5; color:#059669; border:1px solid #A7F3D0;">Valid: ${res.valid_rows}</span>
          <span class="c360-import-pill" style="background:${res.error_rows > 0 ? '#FEF2F2' : '#F1F5F9'}; color:${res.error_rows > 0 ? '#DC2626' : '#64748B'}; border:1px solid ${res.error_rows > 0 ? '#FECACA' : '#E2E8F0'};">Errors: ${res.error_rows}</span>
          <span class="c360-import-pill" style="background:#F0FDF4; color:#166534; border:1px solid #BBF7D0;">Valid Total: ${this.formatNumber(res.total_op_time ?? 0)} ${this.esc(activeUnit)} (${this.formatHours(res.exact_total_op_time_hours ?? res.total_op_time_hours ?? 0)} hrs)</span>
        `;

        const noticeEl = document.getElementById('rtImportUnitNotice');
        if (noticeEl) {
          noticeEl.innerHTML = `<strong>Selected Unit: ${this.esc(activeUnit)}</strong> &mdash; Selected unit applies to all OPTime values in this uploaded file.`;
        }

        const previewBody = document.getElementById('rtImportPreviewBody');
        previewBody.innerHTML = rows.length ? rows.map(r => `
          <tr style="background: ${r.valid ? '#FFFFFF' : '#FEF2F2'};">
            <td>${Number(r.row_number)}</td>
            <td>${this.esc(r.location_code || '—')}</td>
            <td>${this.esc(r.product_code || '—')}</td>
            <td><code>${this.esc(r.item_no || '—')}</code></td>
            <td>${this.esc(r.item_code || '—')}</td>
            <td><span class="c360-op-seq-pill">${this.esc(r.op_no ?? '—')}</span></td>
            <td>${this.esc(r.op_name || '—')}</td>
            <td style="text-align:right;">${(r.op_time !== null && r.op_time !== undefined && r.op_time !== '') ? this.formatNumber(r.op_time) : '—'}</td>
            <td>${this.esc(r.op_time_unit || activeUnit)}</td>
            <td style="text-align:right; font-weight:600; color:#033665;">${(r.op_time_hours !== null && r.op_time_hours !== undefined && r.op_time_hours !== '') ? this.formatHours(r.op_time_hours) : '—'}</td>
            <td>${this.esc(r.plant_name || '—')}</td>
            <td>
              ${r.valid
                ? '<span style="color:#059669; font-weight:700;">Valid</span>'
                : `<span style="color:#DC2626; font-weight:700;">${this.esc((r.errors || []).join('; '))}</span>`}
            </td>
          </tr>
        `).join('') : '<tr><td colspan="12" style="text-align:center; padding:1.5rem;">No data rows found in file.</td></tr>';

        const confirmWrap = document.getElementById('rtImportConfirmWrap');
        const confirmLabel = document.getElementById('rtImportConfirmLabel');
        const confirmCheck = document.getElementById('rtImportConfirmCheck');
        confirmCheck.checked = false;
        document.getElementById('btnCommitImport').disabled = true;

        if (this.importPreviewRows.length > 0) {
          confirmWrap.style.display = 'flex';
          confirmLabel.textContent = `I have reviewed the preview and confirm importing ${this.importPreviewRows.length} valid routing row(s) using unit "${activeUnit}"${res.error_rows > 0 ? ` (${res.error_rows} error row(s) will be skipped)` : ''}.`;
        } else {
          confirmWrap.style.display = 'none';
        }

        document.getElementById('rtImportPreviewSection').style.display = 'flex';
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Preview & Validate';
      }
    }

    onImportConfirmCheck() {
      const checked = document.getElementById('rtImportConfirmCheck').checked;
      document.getElementById('btnCommitImport').disabled = !(checked && this.importPreviewRows.length > 0);
    }

    async commitImport() {
      const unit = document.getElementById('rtImportTimeUnit')?.value.trim() || this.selectedImportUnit || '';
      if (!unit) {
        this.showToast('Please select an OPTime Unit before importing.', 'warning');
        return;
      }
      if (!this.importPreviewRows.length) return;
      const btn = document.getElementById('btnCommitImport');
      btn.disabled = true;
      btn.textContent = 'Importing...';

      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=import_commit`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ rows: this.importPreviewRows, op_time_unit: unit })
        });
        this.showToast(res.message || 'Routing imported successfully.', 'success');
        this.closeImportModal();
        await this.loadOptions(false);
        await this.loadRecords();
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Confirm & Import';
      }
    }

    downloadTemplate() {
      window.location.href = `${this.apiUrl}?action=download_template`;
    }

    exportExcel() {
      const params = this.buildCurrentFilterParams();
      params.set('action', 'export_excel');
      window.location.href = `${this.apiUrl}?${params.toString()}`;
    }

    /* ============================================================
       UTILITIES
       ============================================================ */
    formatNumber(val) {
      const n = Number(val);
      if (isNaN(n)) return this.esc(val);
      return Number.isInteger(n) ? n.toLocaleString() : n.toLocaleString(undefined, { maximumFractionDigits: 4 });
    }

    formatHours(val) {
      const n = Number(val);
      if (isNaN(n)) return this.esc(val);
      return n.toFixed(6);
    }

    formatTimestamp(ts) {
      if (!ts) return '—';
      const d = new Date(ts);
      if (isNaN(d.getTime())) return String(ts);
      return d.toLocaleString();
    }

    esc(str) {
      if (str === null || str === undefined) return '';
      return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    escAttr(str) {
      return this.esc(str);
    }

    showToast(message, type = 'info') {
      const container = document.getElementById('rtToastContainer');
      if (!container) return;
      const toast = document.createElement('div');
      toast.className = `c360-toast c360-toast-${type}`;
      toast.textContent = message;
      container.appendChild(toast);
      setTimeout(() => toast.remove(), 4500);
    }
  }

  window.routingMaster = new RoutingMasterController();
})(window);
