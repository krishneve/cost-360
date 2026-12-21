/**
 * COST360 - Phase 2 Classification Masters Frontend Controller
 * Connects MIS Master, Schedule III Group Master, and Costing Basis Master
 * to their respective Phase 1 REST APIs.
 */
(function (window) {
  'use strict';

  class ClassificationMasterGrid {
    constructor() {
      this.cfg = window.c360ClassificationConfig || {};
      this.perms = window.c360ClassificationPerms || {};
      this.baseUrl = window.c360BaseUrlPrefix || '';
      this.apiUrl = this.baseUrl + (this.cfg.api_endpoint || '');

      this.meta = { enums: {} };
      this.treeNodes = [];
      this.flatParentOptions = [];
      this.rows = [];
      this.newRows = [];
      this.modifiedMap = new Map(); // id -> edited object
      this.deletedIds = new Set();
      this.selectedKeys = new Set();

      this.searchQuery = '';
      this.statusFilter = 'ALL';
      this.secondaryFilter = 'ALL';
      this.sortBy = 'display_order';
      this.sortDir = 'ASC';
      this.page = 1;
      this.perPage = 25;
      this.totalRecords = 0;
      this.activeCount = 0;
      this.inactiveCount = 0;
      this.searchTimer = null;

      this.parsedImportRows = [];
      this.init();
    }

    async init() {
      window.addEventListener('beforeunload', (e) => {
        if (this.getUnsavedCount() > 0) {
          e.preventDefault();
          e.returnValue = 'You have unsaved changes.';
        }
      });
      await this.loadMeta();
      await this.loadAllData();
    }

    async apiFetch(url, options = {}) {
      const res = await fetch(url, {
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
        ...options,
      });
      const json = await res.json().catch(() => ({ success: false, message: 'Invalid server response' }));
      return { status: res.status, ok: res.ok && json.success, body: json };
    }

    async loadMeta() {
      const r = await this.apiFetch(`${this.apiUrl}?action=meta`);
      if (r.ok && r.body.data) {
        this.meta = r.body.data;
        this.populateSecondaryFilter();
      }
    }

    populateSecondaryFilter() {
      const sel = document.getElementById('cmSecondaryFilter');
      if (!sel) return;
      const enums = this.meta.enums || {};
      let opts = [];
      if (this.cfg.module_key === 'mis-master') {
        opts = enums.suggested_group_categories || [];
        sel.options[0].text = 'All Group Categories';
      } else if (this.cfg.module_key === 'schedule-iii-groups') {
        opts = enums.schedule_type || [];
        sel.options[0].text = 'All Statement Types';
      } else if (this.cfg.module_key === 'costing-basis') {
        opts = enums.cost_nature || [];
        sel.options[0].text = 'All Cost Natures';
      }
      while (sel.options.length > 1) sel.remove(1);
      opts.forEach((o) => {
        const opt = document.createElement('option');
        opt.value = o;
        opt.textContent = o;
        sel.appendChild(opt);
      });
    }

    async loadAllData() {
      await this.loadTree();
      await Promise.all([this.loadList(), this.loadSummaryCounts()]);
    }

    async loadTree() {
      const r = await this.apiFetch(`${this.apiUrl}?action=tree`);
      if (r.ok && Array.isArray(r.body.data)) {
        this.treeNodes = r.body.data;
        this.flatParentOptions = [];
        const walk = (nodes, depth) => {
          nodes.forEach((n) => {
            this.flatParentOptions.push({
              id: n.id,
              code: n.code,
              name: n.name,
              level: n.level || depth + 1,
              is_active: n.is_active,
              schedule_type: n.schedule_type || null,
              indentLabel: `${'\u00A0\u00A0'.repeat(depth)}${depth > 0 ? '└ ' : ''}${n.code} — ${n.name}`,
            });
            if (Array.isArray(n.children) && n.children.length > 0) {
              walk(n.children, depth + 1);
            }
          });
        };
        walk(this.treeNodes, 0);
      }
    }

    async loadSummaryCounts() {
      const [allR, actR, inactR] = await Promise.all([
        this.apiFetch(`${this.apiUrl}?action=list&page=1&per_page=1`),
        this.apiFetch(`${this.apiUrl}?action=list&is_active=true&page=1&per_page=1`),
        this.apiFetch(`${this.apiUrl}?action=list&is_active=false&page=1&per_page=1`),
      ]);
      this.totalRecords = allR.ok ? (allR.body.pagination?.total || 0) : 0;
      this.activeCount = actR.ok ? (actR.body.pagination?.total || 0) : 0;
      this.inactiveCount = inactR.ok ? (inactR.body.pagination?.total || 0) : 0;
      this.updateKpis();
    }

    async loadList() {
      const tbody = document.getElementById('cmTableBody');
      if (tbody) {
        tbody.innerHTML = `<tr><td colspan="${this.cfg.columns.length + 3}" style="text-align:center; padding:1.5rem; color:var(--c360-text-muted);">Loading ${this.esc(this.cfg.title)}...</td></tr>`;
      }

      const params = new URLSearchParams({
        action: 'list',
        page: String(this.page),
        per_page: String(this.perPage),
        sort_by: this.sortBy,
        sort_dir: this.sortDir,
      });
      if (this.searchQuery) params.set('search', this.searchQuery);
      if (this.statusFilter !== 'ALL') params.set('is_active', this.statusFilter);
      if (this.secondaryFilter !== 'ALL') {
        if (this.cfg.module_key === 'mis-master') params.set('group_category', this.secondaryFilter);
        if (this.cfg.module_key === 'schedule-iii-groups') params.set('schedule_type', this.secondaryFilter);
        if (this.cfg.module_key === 'costing-basis') params.set('cost_nature', this.secondaryFilter);
      }

      const r = await this.apiFetch(`${this.apiUrl}?${params.toString()}`);
      if (!r.ok) {
        this.toast(r.body.message || 'Failed to load data.', 'error');
        if (tbody) tbody.innerHTML = `<tr><td colspan="${this.cfg.columns.length + 3}" style="text-align:center; padding:1.5rem; color:#DC2626;">${this.esc(r.body.message || 'Error loading records')}</td></tr>`;
        return;
      }

      this.rows = r.body.data || [];
      const pg = r.body.pagination || { page: 1, per_page: this.perPage, total: this.rows.length, total_pages: 1 };
      this.renderTable();
      this.renderPagination(pg);
    }

    refresh() {
      if (this.getUnsavedCount() > 0 && !confirm('You have unsaved changes. Refreshing will discard them. Continue?')) {
        return;
      }
      this.newRows = [];
      this.modifiedMap.clear();
      this.deletedIds.clear();
      this.selectedKeys.clear();
      this.loadAllData();
    }

    onSearch(val) {
      clearTimeout(this.searchTimer);
      this.searchTimer = setTimeout(() => {
        this.searchQuery = val.trim();
        this.page = 1;
        this.loadList();
      }, 280);
    }

    onFilterStatus(status, btn) {
      this.statusFilter = status;
      this.page = 1;
      document.querySelectorAll('.c360-filter-pill').forEach((b) => b.classList.remove('active'));
      if (btn) btn.classList.add('active');
      this.loadList();
    }

    onSecondaryFilter(val) {
      this.secondaryFilter = val;
      this.page = 1;
      this.loadList();
    }

    onSort(col) {
      if (['parent_id', 'is_active'].includes(col) && col === 'parent_id') return;
      const sortKey = col === 'is_active' ? 'id' : col;
      if (this.sortBy === sortKey) {
        this.sortDir = this.sortDir === 'ASC' ? 'DESC' : 'ASC';
      } else {
        this.sortBy = sortKey;
        this.sortDir = 'ASC';
      }
      this.loadList();
    }

    onPerPageChange(val) {
      this.perPage = parseInt(val, 10) || 25;
      this.page = 1;
      this.loadList();
    }

    goToPage(p) {
      this.page = p;
      this.loadList();
    }

    getDescendantIds(rootId) {
      const ids = new Set([rootId]);
      let added = true;
      while (added) {
        added = false;
        this.rows.concat(this.flatParentOptions).forEach((n) => {
          if (n.parent_id && ids.has(n.parent_id) && !ids.has(n.id)) {
            ids.add(n.id);
            added = true;
          }
        });
      }
      return ids;
    }

    getEffectiveRow(row) {
      if (row._isNew) return row;
      return this.modifiedMap.get(row.id) || row;
    }

    getUnsavedCount() {
      return this.newRows.length + this.modifiedMap.size + this.deletedIds.size;
    }

    updateKpis() {
      const unsaved = this.getUnsavedCount();
      const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = String(v); };
      setTxt('kpiTotalCount', this.totalRecords);
      setTxt('kpiActiveCount', this.activeCount);
      setTxt('kpiInactiveCount', this.inactiveCount);
      setTxt('kpiUnsavedCount', unsaved);
      setTxt('totalCountBadge', `${this.totalRecords} Records`);
      setTxt('unsavedCountText', unsaved);

      const banner = document.getElementById('unsavedChangesBanner');
      if (banner) banner.classList.toggle('visible', unsaved > 0);

      const saveBtn = document.getElementById('cmSaveBtn');
      const cancelBtn = document.getElementById('cmCancelBtn');
      const saveBadge = document.getElementById('cmSaveBadge');
      if (saveBtn) saveBtn.disabled = unsaved === 0;
      if (cancelBtn) cancelBtn.disabled = unsaved === 0;
      if (saveBadge) {
        saveBadge.style.display = unsaved > 0 ? 'inline-block' : 'none';
        saveBadge.textContent = String(unsaved);
      }

      const bulkBtn = document.getElementById('cmBulkDeleteBtn');
      const selTxt = document.getElementById('cmSelectedCount');
      if (bulkBtn) bulkBtn.style.display = this.selectedKeys.size > 0 ? 'inline-flex' : 'none';
      if (selTxt) selTxt.textContent = String(this.selectedKeys.size);
    }

    renderTable() {
      const tbody = document.getElementById('cmTableBody');
      if (!tbody) return;
      const combined = [...this.newRows, ...this.rows];

      if (combined.length === 0) {
        tbody.innerHTML = `<tr><td colspan="${this.cfg.columns.length + 3}" style="text-align:center; padding:2rem; color:var(--c360-text-muted);">No records found. Click <strong>+ Add Row</strong> to create one.</td></tr>`;
        this.updateKpis();
        return;
      }

      const html = combined.map((rawRow, idx) => {
        const row = this.getEffectiveRow(rawRow);
        const rowKey = row._isNew ? row._tempId : String(row.id);
        const isDel = !row._isNew && this.deletedIds.has(row.id);
        const isMod = !row._isNew && this.modifiedMap.has(row.id);
        const rowCls = row._isNew ? 'row-new' : (isDel ? 'row-deleted' : (isMod ? 'row-modified' : ''));
        const locked = (!row._isNew && row.is_editable === false) || isDel || (!row._isNew && !this.perms.canEdit) || (row._isNew && !this.perms.canCreate);

        const serial = row._isNew ? 'NEW' : ((this.page - 1) * this.perPage + (idx - this.newRows.length) + 1);
        const checked = this.selectedKeys.has(rowKey) ? 'checked' : '';

        const cells = this.cfg.columns.map((col) => this.renderCell(row, rowKey, col, locked)).join('');
        const actionBtn = row._isNew
          ? `<button type="button" class="c360-btn-secondary" style="height:26px; padding:0 0.45rem; color:#DC2626;" onclick="cmGrid.removeNewRow('${this.esc(row._tempId)}')" title="Remove unsaved row">&times;</button>`
          : (this.perms.canDelete && row.is_editable !== false
              ? `<button type="button" class="c360-btn-secondary" style="height:26px; padding:0 0.45rem; color:${isDel ? '#059669' : '#DC2626'};" onclick="cmGrid.toggleDeleteRow(${row.id})" title="${isDel ? 'Undo Delete' : 'Mark for Soft Delete'}">${isDel ? 'Undo' : 'Del'}</button>`
              : `<span style="font-size:0.72rem; color:var(--c360-text-muted);">Locked</span>`);

        return `<tr class="${rowCls}" data-row-key="${this.esc(rowKey)}">
          <td class="c360-cell-index">${serial}</td>
          <td class="c360-cell-select"><input type="checkbox" ${checked} onchange="cmGrid.toggleSelectRow('${this.esc(rowKey)}', this.checked)"></td>
          ${cells}
          <td style="text-align:center;">${actionBtn}</td>
        </tr>`;
      }).join('');

      tbody.innerHTML = html;
      this.updateKpis();
    }

    renderCell(row, rowKey, col, locked) {
      const val = row[col.key];
      const disAttr = locked ? 'disabled' : '';

      if (col.type === 'parent') {
        const excluded = row._isNew ? new Set() : this.getDescendantIds(row.id);
        let optsHtml = `<option value="">— Root (Top Level) —</option>`;
        this.flatParentOptions.forEach((p) => {
          if (excluded.has(p.id)) return;
          if (this.cfg.module_key === 'schedule-iii-groups' && row.schedule_type && p.schedule_type && p.schedule_type !== row.schedule_type) return;
          const sel = Number(val) === Number(p.id) ? 'selected' : '';
          optsHtml += `<option value="${p.id}" ${sel}>${this.esc(p.indentLabel)}</option>`;
        });
        const lvlBadge = row.level && row.level > 1 ? `<span class="c360-hierarchy-chip">L${row.level}</span>` : '';
        return `<td><div style="display:flex;align-items:center;">${lvlBadge}<select class="c360-cell-select-input" ${disAttr} onchange="cmGrid.onCellChange('${this.esc(rowKey)}', '${col.key}', this.value ? Number(this.value) : null)">${optsHtml}</select></div></td>`;
      }

      if (col.type === 'status') {
        const act = val !== false && val !== 'false' && val !== 0;
        return `<td><select class="c360-cell-select-input" ${disAttr} onchange="cmGrid.onCellChange('${this.esc(rowKey)}', 'is_active', this.value === 'true')">
          <option value="true" ${act ? 'selected' : ''}>Active</option>
          <option value="false" ${!act ? 'selected' : ''}>Inactive</option>
        </select></td>`;
      }

      if (col.type === 'bool') {
        const b = val === true || val === 'true' || val === 1;
        return `<td><select class="c360-cell-select-input" ${disAttr} onchange="cmGrid.onCellChange('${this.esc(rowKey)}', '${col.key}', this.value === 'true')">
          <option value="true" ${b ? 'selected' : ''}>Yes</option>
          <option value="false" ${!b ? 'selected' : ''}>No</option>
        </select></td>`;
      }

      if (col.type === 'select' || col.type === 'select_compat' || col.type === 'select_alloc') {
        let options = [];
        if (col.type === 'select_compat') {
          const compat = (this.meta.enums?.category_compatibility || {})[row.schedule_type || 'Balance Sheet'] || [];
          options = compat;
        } else {
          options = this.meta.enums?.[col.options_key] || [];
        }
        const isAllocDisabled = col.type === 'select_alloc' && !row.allocation_required;
        const optsHtml = options.map((o) => `<option value="${this.esc(o)}" ${String(val) === String(o) ? 'selected' : ''}>${this.esc(o)}</option>`).join('');
        return `<td><select class="c360-cell-select-input" ${(locked || isAllocDisabled) ? 'disabled' : ''} onchange="cmGrid.onCellChange('${this.esc(rowKey)}', '${col.key}', this.value)">${optsHtml}</select></td>`;
      }

      const inputType = col.type === 'number' ? 'number' : 'text';
      return `<td><input type="${inputType}" class="c360-cell-input" ${disAttr} value="${this.esc(val ?? '')}" onchange="cmGrid.onCellChange('${this.esc(rowKey)}', '${col.key}', ${col.type === 'number' ? 'Number(this.value || 0)' : 'this.value'})"></td>`;
    }

    onCellChange(rowKey, colKey, newVal) {
      let target = this.newRows.find((r) => r._tempId === rowKey);
      if (!target) {
        const id = Number(rowKey);
        const orig = this.rows.find((r) => r.id === id);
        if (!orig) return;
        if (!this.modifiedMap.has(id)) {
          this.modifiedMap.set(id, { ...orig });
        }
        target = this.modifiedMap.get(id);
      }

      target[colKey] = newVal;

      // Smart dependent field synchronization
      if (this.cfg.module_key === 'schedule-iii-groups' && colKey === 'schedule_type') {
        const compat = (this.meta.enums?.category_compatibility || {})[newVal] || [];
        if (compat.length > 0 && !compat.includes(target.group_category)) {
          target.group_category = compat[0];
        }
        this.renderTable();
        return;
      }
      if (this.cfg.module_key === 'costing-basis' && colKey === 'allocation_required') {
        if (!newVal) {
          target.allocation_method = 'Not applicable';
        } else if (target.allocation_method === 'Not applicable') {
          target.allocation_method = 'Machine Hours';
        }
        this.renderTable();
        return;
      }
      if (this.cfg.module_key === 'mis-master' && colKey === 'group_category' && !target.mis_type) {
        target.mis_type = newVal;
      }

      this.updateKpis();
      const tr = document.querySelector(`tr[data-row-key="${rowKey}"]`);
      if (tr && !target._isNew) tr.classList.add('row-modified');
    }

    buildBlankRow() {
      const row = {
        _isNew: true,
        _tempId: 'new_' + Date.now() + '_' + Math.random().toString(36).slice(2, 7),
      };
      this.cfg.columns.forEach((c) => {
        row[c.key] = c.default !== undefined ? c.default : (c.type === 'parent' ? null : '');
      });
      if (this.cfg.module_key === 'mis-master') {
        row.mis_type = row.group_category || 'Expense';
        row.is_header = false;
        row.is_posting_allowed = true;
        row.normal_balance = 'Debit';
      }
      return row;
    }

    addRow() {
      this.newRows.unshift(this.buildBlankRow());
      this.renderTable();
    }

    openAddMultipleModal() {
      document.getElementById('cmAddMultipleModal').classList.add('open');
    }
    closeAddMultipleModal() {
      document.getElementById('cmAddMultipleModal').classList.remove('open');
    }
    confirmAddMultipleRows() {
      const count = Math.max(1, Math.min(100, parseInt(document.getElementById('cmMultiRowCount').value, 10) || 5));
      for (let i = 0; i < count; i++) {
        this.newRows.unshift(this.buildBlankRow());
      }
      this.closeAddMultipleModal();
      this.renderTable();
      this.toast(`Added ${count} blank row(s).`, 'info');
    }

    removeNewRow(tempId) {
      this.newRows = this.newRows.filter((r) => r._tempId !== tempId);
      this.selectedKeys.delete(tempId);
      this.renderTable();
    }

    toggleDeleteRow(id) {
      if (this.deletedIds.has(id)) {
        this.deletedIds.delete(id);
      } else {
        this.deletedIds.add(id);
        this.modifiedMap.delete(id);
      }
      this.renderTable();
    }

    toggleSelectRow(key, checked) {
      if (checked) this.selectedKeys.add(key);
      else this.selectedKeys.delete(key);
      this.updateKpis();
    }

    toggleSelectAll(checked) {
      this.selectedKeys.clear();
      if (checked) {
        this.newRows.forEach((r) => this.selectedKeys.add(r._tempId));
        this.rows.forEach((r) => this.selectedKeys.add(String(r.id)));
      }
      this.renderTable();
    }

    markSelectedDeleted() {
      this.selectedKeys.forEach((k) => {
        if (k.startsWith('new_')) {
          this.newRows = this.newRows.filter((r) => r._tempId !== k);
        } else {
          const id = Number(k);
          this.deletedIds.add(id);
          this.modifiedMap.delete(id);
        }
      });
      this.selectedKeys.clear();
      this.renderTable();
    }

    cancelChanges() {
      if (this.getUnsavedCount() === 0) return;
      if (!confirm('Discard all unsaved additions, edits, and pending deletions?')) return;
      this.newRows = [];
      this.modifiedMap.clear();
      this.deletedIds.clear();
      this.selectedKeys.clear();
      this.renderTable();
      this.toast('Unsaved changes discarded.', 'info');
    }

    async saveChanges() {
      if (this.getUnsavedCount() === 0) return;

      // Client-side validation for new & modified rows
      const seenCodes = new Set();
      const validationErrors = [];
      const toValidate = [...this.newRows, ...Array.from(this.modifiedMap.values())];
      for (const r of toValidate) {
        const code = String(r.code || '').trim();
        const name = String(r.name || '').trim();
        if (!code || !name) {
          validationErrors.push(`Row (${code || 'blank code'}): Code and Name are mandatory.`);
        }
        const upper = code.toUpperCase();
        if (code && seenCodes.has(upper)) {
          validationErrors.push(`Duplicate code '${code}' in pending changes.`);
        }
        if (code) seenCodes.add(upper);
      }

      if (validationErrors.length > 0) {
        this.showResultsModal(validationErrors.map((m) => ({ ok: false, label: 'Validation', message: m })));
        return;
      }

      const saveBtn = document.getElementById('cmSaveBtn');
      if (saveBtn) saveBtn.disabled = true;

      const results = [];
      const warnings = [];

      // 1. Soft Deletes
      for (const id of Array.from(this.deletedIds)) {
        const r = await this.apiFetch(`${this.apiUrl}?action=delete&id=${id}`, { method: 'DELETE' });
        results.push({ ok: r.ok, label: `Delete ID ${id}`, message: r.body.message });
        if (r.ok) this.deletedIds.delete(id);
      }

      // 2. Updates
      for (const [id, payload] of Array.from(this.modifiedMap.entries())) {
        const clean = { ...payload };
        if (this.cfg.module_key === 'mis-master' && !clean.mis_type) clean.mis_type = clean.group_category || 'Expense';
        const r = await this.apiFetch(`${this.apiUrl}?action=update&id=${id}`, {
          method: 'PUT',
          body: JSON.stringify(clean),
        });
        results.push({ ok: r.ok, label: `Update ${clean.code}`, message: r.body.message });
        if (r.ok) {
          this.modifiedMap.delete(id);
          if (r.body.warning) warnings.push(r.body.warning);
        }
      }

      // 3. Creates (resolve parent_code if imported from CSV)
      const createdCodeToId = {};
      const remainingNew = [];
      for (const row of this.newRows) {
        const clean = { ...row };
        delete clean._isNew;
        delete clean._tempId;
        if (clean._parent_code && !clean.parent_id) {
          const match = this.flatParentOptions.find((p) => p.code.toUpperCase() === clean._parent_code.toUpperCase());
          if (match) clean.parent_id = match.id;
          else if (createdCodeToId[clean._parent_code.toUpperCase()]) clean.parent_id = createdCodeToId[clean._parent_code.toUpperCase()];
        }
        delete clean._parent_code;
        if (this.cfg.module_key === 'mis-master' && !clean.mis_type) clean.mis_type = clean.group_category || 'Expense';

        const r = await this.apiFetch(`${this.apiUrl}?action=create`, {
          method: 'POST',
          body: JSON.stringify(clean),
        });
        results.push({ ok: r.ok, label: `Create ${clean.code}`, message: r.body.message });
        if (r.ok && r.body.data?.id) {
          createdCodeToId[String(clean.code).toUpperCase()] = r.body.data.id;
        } else {
          remainingNew.push(row);
        }
      }
      this.newRows = remainingNew;

      const failCount = results.filter((x) => !x.ok).length;
      const warnBox = document.getElementById('cmDeactivationWarning');
      const warnTxt = document.getElementById('cmDeactivationWarningText');
      if (warnings.length > 0 && warnBox && warnTxt) {
        warnTxt.textContent = warnings[0] + (warnings.length > 1 ? ` (+${warnings.length - 1} more warning(s))` : '');
        warnBox.style.display = 'flex';
      }
      if (failCount === 0 && warnings.length === 0) {
        this.toast(`Saved ${results.length} change(s) successfully.`, 'success');
      } else if (failCount === 0 && warnings.length > 0) {
        this.toast(warnings[0], 'warning');
      } else {
        this.toast(`Completed with ${failCount} error(s). See details.`, 'warning');
        this.showResultsModal(results);
      }

      await this.loadAllData();
    }

    showResultsModal(items) {
      const body = document.getElementById('cmResultsBody');
      if (!body) return;
      body.innerHTML = items.map((it) => `
        <div style="padding:0.55rem 0.75rem; margin-bottom:0.45rem; border-radius:6px; border:1px solid ${it.ok ? '#BBF7D0' : '#FECACA'}; background:${it.ok ? '#F0FDF4' : '#FEF2F2'}; color:${it.ok ? '#166534' : '#991B1B'}; font-size:0.82rem;">
          <strong>${this.esc(it.label)}:</strong> ${this.esc(it.message)}
        </div>
      `).join('');
      document.getElementById('cmResultsModal').classList.add('open');
    }
    closeResultsModal() {
      document.getElementById('cmResultsModal').classList.remove('open');
    }

    // CSV Import & Export
    openImportModal() {
      this.parsedImportRows = [];
      document.getElementById('cmFileInput').value = '';
      document.getElementById('cmImportPreviewBox').style.display = 'none';
      document.getElementById('cmConfirmImportBtn').disabled = true;
      document.getElementById('cmImportModal').classList.add('open');
    }
    closeImportModal() {
      document.getElementById('cmImportModal').classList.remove('open');
    }

    parseCsvLine(line) {
      const out = [];
      let cur = '', inQ = false;
      for (let i = 0; i < line.length; i++) {
        const ch = line[i];
        if (ch === '"') {
          if (inQ && line[i + 1] === '"') { cur += '"'; i++; }
          else inQ = !inQ;
        } else if (ch === ',' && !inQ) {
          out.push(cur.trim()); cur = '';
        } else {
          cur += ch;
        }
      }
      out.push(cur.trim());
      return out;
    }

    onImportFileSelected(file) {
      if (!file) return;
      const reader = new FileReader();
      reader.onload = (e) => {
        const lines = String(e.target.result || '').split(/\r?\n/).filter((l) => l.trim() !== '');
        if (lines.length < 2) {
          this.toast('CSV file must include a header row and at least one data row.', 'error');
          return;
        }
        const headers = this.parseCsvLine(lines[0]).map((h) => h.toLowerCase().replace(/\s+/g, '_'));
        const existingCodes = new Set(this.flatParentOptions.map((p) => p.code.toUpperCase()));
        const preview = [];

        for (let i = 1; i < lines.length; i++) {
          const vals = this.parseCsvLine(lines[i]);
          const obj = {};
          headers.forEach((h, idx) => { obj[h] = vals[idx] ?? ''; });

          const row = this.buildBlankRow();
          row.code = obj.code || '';
          row.name = obj.name || '';
          row._parent_code = obj.parent_code || '';
          row.description = obj.description || '';
          row.display_order = Number(obj.display_order || 10);
          row.is_active = String(obj.status || 'Active').toLowerCase() !== 'inactive';

          if (this.cfg.module_key === 'mis-master') {
            row.group_category = obj.group_category || 'Expense';
            row.mis_type = obj.mis_type || row.group_category;
          } else if (this.cfg.module_key === 'schedule-iii-groups') {
            row.schedule_type = obj.schedule_type || 'Balance Sheet';
            row.schedule_division = obj.schedule_division || 'Division I';
            row.group_category = obj.group_category || 'Assets';
          } else if (this.cfg.module_key === 'costing-basis') {
            row.cost_nature = obj.cost_nature || 'Direct';
            row.cost_element = obj.cost_element || 'Material';
            row.cost_behavior = obj.cost_behavior || 'Variable';
            row.functional_area = obj.functional_area || 'Production';
            row.allocation_required = ['yes', 'true', '1'].includes(String(obj.allocation_required || '').toLowerCase());
            row.allocation_method = row.allocation_required ? (obj.allocation_method || 'Machine Hours') : 'Not applicable';
            row.include_in_product_cost = !['no', 'false', '0'].includes(String(obj.include_in_product_cost || 'yes').toLowerCase());
          }

          let err = '';
          if (!row.code || !row.name) err = 'Missing code or name';
          else if (existingCodes.has(row.code.toUpperCase())) err = 'Duplicate code already exists';
          preview.push({ row, err, lineNo: i + 1 });
        }

        this.parsedImportRows = preview;
        const box = document.getElementById('cmImportPreviewBox');
        const validCount = preview.filter((p) => !p.err).length;
        box.style.display = 'block';
        box.innerHTML = `<div style="margin-bottom:0.5rem; font-weight:700;">Preview: ${validCount} valid, ${preview.length - validCount} invalid row(s)</div>
          <div style="max-height:220px; overflow:auto; border:1px solid var(--c360-border); border-radius:6px;">
            <table style="width:100%; border-collapse:collapse; font-size:0.78rem;">
              <thead><tr style="background:#F1F5F9;"><th style="padding:0.4rem; text-align:left;">Line</th><th style="padding:0.4rem; text-align:left;">Code</th><th style="padding:0.4rem; text-align:left;">Name</th><th style="padding:0.4rem; text-align:left;">Validation</th></tr></thead>
              <tbody>${preview.map((p) => `<tr style="background:${p.err ? '#FEF2F2' : '#F0FDF4'};"><td style="padding:0.35rem 0.4rem;">${p.lineNo}</td><td style="padding:0.35rem 0.4rem;">${this.esc(p.row.code)}</td><td style="padding:0.35rem 0.4rem;">${this.esc(p.row.name)}</td><td style="padding:0.35rem 0.4rem; color:${p.err ? '#991B1B' : '#166534'};">${this.esc(p.err || 'Valid')}</td></tr>`).join('')}</tbody>
            </table>
          </div>`;
        document.getElementById('cmConfirmImportBtn').disabled = validCount === 0;
      };
      reader.readAsText(file);
    }

    confirmImportRows() {
      const valid = this.parsedImportRows.filter((p) => !p.err).map((p) => p.row);
      if (valid.length === 0) return;
      this.newRows = [...valid, ...this.newRows];
      this.closeImportModal();
      this.renderTable();
      this.toast(`Loaded ${valid.length} row(s) into table. Click Save Changes to persist.`, 'info');
    }

    downloadTemplate() {
      const blob = new Blob([this.cfg.sample_template || 'code,name\n'], { type: 'text/csv;charset=utf-8;' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `${this.cfg.module_key}_template.csv`;
      a.click();
    }

    async exportCsv() {
      const params = new URLSearchParams({
        action: 'list',
        page: '1',
        per_page: '1000',
        sort_by: this.sortBy,
        sort_dir: this.sortDir,
      });
      if (this.searchQuery) params.set('search', this.searchQuery);
      if (this.statusFilter !== 'ALL') params.set('is_active', this.statusFilter);
      if (this.secondaryFilter !== 'ALL') {
        if (this.cfg.module_key === 'mis-master') params.set('group_category', this.secondaryFilter);
        if (this.cfg.module_key === 'schedule-iii-groups') params.set('schedule_type', this.secondaryFilter);
        if (this.cfg.module_key === 'costing-basis') params.set('cost_nature', this.secondaryFilter);
      }
      const r = await this.apiFetch(`${this.apiUrl}?${params.toString()}`);
      const exportRows = (r.ok && Array.isArray(r.body.data)) ? r.body.data : this.rows;
      const cols = this.cfg.columns.map((c) => c.key);
      const header = cols.join(',');
      const lines = exportRows.map((row) => cols.map((k) => `"${String(row[k] ?? '').replace(/"/g, '""')}"`).join(','));
      const blob = new Blob([[header, ...lines].join('\n')], { type: 'text/csv;charset=utf-8;' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `${this.cfg.module_key}_export.csv`;
      a.click();
    }

    renderPagination(pg) {
      const info = document.getElementById('cmPaginationInfo');
      const ctrl = document.getElementById('cmPaginationControls');
      const start = pg.total === 0 ? 0 : (pg.page - 1) * pg.per_page + 1;
      const end = Math.min(pg.total, pg.page * pg.per_page);
      if (info) info.textContent = `Showing ${start} to ${end} of ${pg.total} records`;
      if (!ctrl) return;

      const totalPages = Math.max(1, pg.total_pages || 1);
      let html = `<button type="button" class="c360-page-btn" ${pg.page <= 1 ? 'disabled' : ''} onclick="cmGrid.goToPage(${pg.page - 1})">Prev</button>`;
      for (let p = 1; p <= totalPages; p++) {
        if (p === 1 || p === totalPages || Math.abs(p - pg.page) <= 2) {
          html += `<button type="button" class="c360-page-btn ${p === pg.page ? 'active' : ''}" onclick="cmGrid.goToPage(${p})">${p}</button>`;
        }
      }
      html += `<button type="button" class="c360-page-btn" ${pg.page >= totalPages ? 'disabled' : ''} onclick="cmGrid.goToPage(${pg.page + 1})">Next</button>`;
      ctrl.innerHTML = html;
    }

    toast(msg, type = 'info') {
      const box = document.getElementById('cmToastContainer');
      if (!box) return;
      const div = document.createElement('div');
      div.className = `c360-toast c360-toast-${type}`;
      div.textContent = msg;
      box.appendChild(div);
      setTimeout(() => div.remove(), 4000);
    }

    esc(s) {
      return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    window.cmGrid = new ClassificationMasterGrid();
  });
})(window);
