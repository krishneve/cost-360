/**
 * Cost360 — Master Management Spreadsheet Engine
 * (assets/js/master_spreadsheet.js)
 * 
 * Implements:
 * - Full Excel-like inline editing & visual active cell outline
 * - Keyboard navigation (Tab, Shift+Tab, Enter down, Arrows, Escape)
 * - Microsoft Excel Copy-Paste (clipboard TSV/CSV across rows and columns)
 * - Add Row & Add Multiple Rows with row-wise validation
 * - Delete / Deactivate with confirmation & soft-deactivation protection
 * - Search, Multi-Column Sorting, Status / Category Filtering, Pagination
 * - Change Tracking (New, Modified, Deleted diffs) with Save/Cancel lifecycle
 * - Excel / CSV File Import & Template Download
 * - Strict Role Permission Checks (Authoritative server RBAC)
 */

(function(window) {
  'use strict';

  class MasterSpreadsheetGrid {
    constructor() {
      this.config = window.cost360MasterConfig || {};
      this.permissions = window.cost360Permissions || {
        canView: true, canCreate: true, canEdit: true, canDelete: true, canExport: true
      };
      this.baseUrl = window.cost360BaseUrlPrefix || '';
      this.apiUrl = this.baseUrl + 'api/masters_api.php';

      // State
      this.allRows = [];        // Working copy of server rows
      this.originalRowsMap = new Map(); // id -> pristine server row snapshot for Cancel/diff
      this.newRows = [];        // Unsaved newly added rows: { _tempId, isNew: true, ...fields }
      this.modifiedMap = new Map(); // id -> { ...updatedFields }
      this.deletedIds = new Set();  // ids marked for deletion
      this.selectedRows = new Set(); // normalized string row ids or tempIds

      // Navigation & Active Cell
      this.activeCell = { rowIndex: -1, colKey: null };
      this.isEditing = false;

      // Filter, Sort, Pagination
      this.searchQuery = '';
      this.statusFilter = 'ALL';
      this.categoryFilter = 'ALL';
      this.sortBy = this.config.code_col || 'id';
      this.sortOrder = 'ASC';
      this.currentPage = 1;
      this.perPage = 25;
      this.totalRecords = 0;

      // Import file cache
      this.selectedImportFile = null;

      // DOM Elements
      this.tableBody = document.getElementById('masterTableBody');
      this.saveBtn = document.getElementById('saveChangesBtn');
      this.cancelBtn = document.getElementById('cancelChangesBtn');
      this.saveBadge = document.getElementById('saveBadgeCount');
      this.unsavedBanner = document.getElementById('unsavedChangesBanner');
      this.unsavedText = document.getElementById('unsavedCountText');
      this.bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
      this.selectedCountText = document.getElementById('selectedCountText');

      this.init();
    }

    init() {
      this.bindEvents();
      this.loadData();

      // Warn before navigating away if unsaved changes exist
      window.addEventListener('beforeunload', (e) => {
        if (this.hasUnsavedChanges()) {
          e.preventDefault();
          e.returnValue = 'You have unsaved changes in Master Management. Are you sure you want to leave?';
          return e.returnValue;
        }
      });
    }

    bindEvents() {
      const viewport = document.getElementById('gridViewport');

      // Global Keydown Handler for Spreadsheet Keyboard Navigation
      viewport.addEventListener('keydown', (e) => this.handleGridKeydown(e));

      // Global Clipboard Paste Handler
      window.addEventListener('paste', (e) => this.handleClipboardPaste(e));

      // Drag and drop for import modal
      const dropzone = document.getElementById('fileDropzone');
      if (dropzone) {
        ['dragenter', 'dragover'].forEach(eventName => {
          dropzone.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzone.classList.add('dragover');
          });
        });
        ['dragleave', 'drop'].forEach(eventName => {
          dropzone.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzone.classList.remove('dragover');
          });
        });
        dropzone.addEventListener('drop', (e) => {
          const dt = e.dataTransfer;
          const files = dt.files;
          if (files && files.length > 0) {
            this.onFileSelected(files[0]);
          }
        });
      }
    }

    /* ============================================================
       DATA LOADING & API PERSISTENCE
       ============================================================ */
    escapeHtml(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    async parseJsonResponse(resp) {
      const contentType = (resp.headers.get('content-type') || '').toLowerCase();
      const rawText = await resp.text();

      if (!rawText || !rawText.trim()) {
        throw new Error(`Empty response from server (HTTP ${resp.status})`);
      }

      if (!contentType.includes('application/json')) {
        const snippet = rawText.trim().slice(0, 120).replace(/\s+/g, ' ');
        throw new Error(`Unexpected non-JSON response (HTTP ${resp.status}): ${snippet}`);
      }

      try {
        return JSON.parse(rawText);
      } catch (e) {
        throw new Error(`Invalid JSON response from server (HTTP ${resp.status}): ${e.message}`);
      }
    }

    buildRowPayload(row) {
      const payload = {};
      Object.keys(row || {}).forEach(k => {
        if (k === '_tempId' || k === 'isNew') return;
        payload[k] = row[k];
      });
      return payload;
    }

    async loadData(force = false) {
      if (!force && this.hasUnsavedChanges()) {
        if (!confirm('You have unsaved changes. Reloading from server will discard these changes. Continue?')) {
          return;
        }
      }

      this.setLoading(true);
      const url = new URL(this.apiUrl, window.location.href);
      url.searchParams.set('module', this.config.module_key);
      url.searchParams.set('action', 'list');
      url.searchParams.set('page', '1');
      url.searchParams.set('limit', '1000'); // Fetch full tenant dataset for rapid client spreadsheet responsiveness
      url.searchParams.set('per_page', '1000');

      const preservedNewRows = force ? [...this.newRows] : [];
      const preservedModifiedMap = force ? new Map(this.modifiedMap) : new Map();
      const preservedDeletedIds = force ? new Set(this.deletedIds) : new Set();

      try {
        const resp = await fetch(url.toString(), {
          headers: { 'Accept': 'application/json' }
        });
        const json = await this.parseJsonResponse(resp);
        const isSuccess = resp.ok && (json.success === true || json.status === 'success');

        if (isSuccess) {
          const rows = Array.isArray(json.records)
            ? json.records
            : (Array.isArray(json.data) ? json.data : []);
          this.originalRowsMap = new Map(rows.map(r => [Number(r.id), { ...r }]));
          this.allRows = rows.map(r => ({ ...r }));

          if (force && (preservedNewRows.length > 0 || preservedModifiedMap.size > 0 || preservedDeletedIds.size > 0)) {
            this.newRows = preservedNewRows;
            this.modifiedMap = new Map();
            preservedModifiedMap.forEach((modRow, id) => {
              const serverRow = this.allRows.find(r => Number(r.id) === Number(id));
              if (serverRow) {
                Object.assign(serverRow, modRow);
                this.modifiedMap.set(id, { ...serverRow });
              }
            });
            this.deletedIds = preservedDeletedIds;
          } else {
            this.newRows = [];
            this.modifiedMap.clear();
            this.deletedIds.clear();
          }

          this.selectedRows.clear();
          const selectAllEl = document.getElementById('selectAllCheckbox');
          if (selectAllEl) selectAllEl.checked = false;
          this.updateBulkDeleteButton();
          this.updateSaveButtonState();
          this.updateMetrics();
          this.renderGrid();
        } else {
          this.showToast(json.message || `Failed to load master records (HTTP ${resp.status})`, 'error');
        }
      } catch (err) {
        console.error('Error fetching master records:', err);
        this.showToast(err.message || 'Network error loading master data', 'error');
      } finally {
        this.setLoading(false);
      }
    }

    setLoading(loading) {
      const badge = document.getElementById('totalCountBadge');
      if (!badge) return;
      if (loading) {
        badge.textContent = 'Loading...';
      } else {
        const count = this.allRows.filter(r => !this.deletedIds.has(Number(r.id))).length + this.newRows.length;
        badge.textContent = `${count} Total`;
      }
    }

    /* ============================================================
       SPREADSHEET RENDERING & VIRTUALIZATION
       ============================================================ */
    getProcessedRows() {
      const filterList = (list) => {
        let filtered = [...list];

        // Apply Search
        if (this.searchQuery) {
          const q = this.searchQuery.toLowerCase();
          const codeCol = this.config.code_col;
          const nameCol = this.config.name_col;
          const descCol = this.config.desc_col;

          filtered = filtered.filter(r => {
            const c = String(r[codeCol] || '').toLowerCase();
            const n = String(r[nameCol] || '').toLowerCase();
            const d = String(r[descCol] || '').toLowerCase();
            return c.includes(q) || n.includes(q) || d.includes(q);
          });
        }

        // Apply Status Filter (case-insensitive)
        if (this.statusFilter !== 'ALL') {
          const targetStatus = this.statusFilter.toLowerCase();
          filtered = filtered.filter(r => String(r.status || 'Active').toLowerCase() === targetStatus);
        }

        // Apply Category Filter (for nature-of-expenses)
        if (this.categoryFilter !== 'ALL' && this.config.module_key === 'nature-of-expenses') {
          filtered = filtered.filter(r => (r.expense_category || '') === this.categoryFilter);
        }

        return filtered;
      };

      const filteredNew = filterList(this.newRows);
      const filteredExisting = filterList(
        this.allRows.filter(r => !this.deletedIds.has(Number(r.id)))
      );

      const isNumericCol = this.sortBy === 'id' ||
        (this.config.extra_cols && this.config.extra_cols.some(ec => ec.key === this.sortBy && ec.type === 'number'));

      // Sort existing records (keep newly added unsaved rows pinned at the top)
      filteredExisting.sort((a, b) => {
        let valA = a[this.sortBy];
        let valB = b[this.sortBy];

        if (valA === undefined || valA === null) valA = isNumericCol ? 0 : '';
        if (valB === undefined || valB === null) valB = isNumericCol ? 0 : '';

        if (isNumericCol) {
          const numA = Number(valA) || 0;
          const numB = Number(valB) || 0;
          if (numA < numB) return this.sortOrder === 'ASC' ? -1 : 1;
          if (numA > numB) return this.sortOrder === 'ASC' ? 1 : -1;
          return 0;
        }

        valA = String(valA).toLowerCase();
        valB = String(valB).toLowerCase();

        if (valA < valB) return this.sortOrder === 'ASC' ? -1 : 1;
        if (valA > valB) return this.sortOrder === 'ASC' ? 1 : -1;
        return 0;
      });

      return [...filteredNew, ...filteredExisting];
    }

    renderGrid() {
      const processed = this.getProcessedRows();
      this.totalRecords = processed.length;

      // Calculate Pagination Slice
      const totalPages = Math.ceil(this.totalRecords / this.perPage) || 1;
      if (this.currentPage > totalPages) this.currentPage = totalPages;

      const startIndex = (this.currentPage - 1) * this.perPage;
      const endIndex = Math.min(startIndex + this.perPage, this.totalRecords);
      const pageRows = processed.slice(startIndex, endIndex);

      this.tableBody.innerHTML = '';

      if (pageRows.length === 0) {
        const colCount = 6 + (this.config.extra_cols ? this.config.extra_cols.length : 0);
        this.tableBody.innerHTML = `
          <tr>
            <td colspan="${colCount}" class="c360-empty-grid">
              <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                <line x1="9" y1="9" x2="15" y2="15"></line>
                <line x1="15" y1="9" x2="9" y2="15"></line>
              </svg>
              <div style="font-size: 0.95rem; font-weight: 700; color: #475569;">No records found</div>
              <div style="font-size: 0.8rem; margin-top: 0.35rem;">
                ${this.permissions.canCreate ? 'Click "Add Row" or paste rows directly from Microsoft Excel (Ctrl+V).' : 'No master records are currently configured.'}
              </div>
            </td>
          </tr>
        `;
      } else {
        pageRows.forEach((row, pageRowIndex) => {
          const globalIndex = startIndex + pageRowIndex;
          const tr = this.createRowElement(row, globalIndex, pageRowIndex);
          this.tableBody.appendChild(tr);
        });
      }

      this.renderPagination(totalPages, startIndex, endIndex);
      this.updateMetrics();
      this.updateSortHeaders();
    }

    createRowElement(row, globalIndex, pageRowIndex) {
      const isNew = Boolean(row.isNew);
      const rowId = String(row.id ?? row._tempId);
      const isModified = !isNew && this.modifiedMap.has(Number(row.id));
      const isSelected = this.selectedRows.has(rowId);

      const tr = document.createElement('tr');
      tr.dataset.id = rowId;
      tr.dataset.rowIndex = pageRowIndex;
      tr.className = isNew ? 'row-new' : (isModified ? 'row-modified' : '');
      if (isSelected) tr.classList.add('row-selected');

      // # Column
      const tdIdx = document.createElement('td');
      tdIdx.className = 'c360-cell-index';
      tdIdx.textContent = globalIndex + 1;
      tr.appendChild(tdIdx);

      // Checkbox Column
      const tdSelect = document.createElement('td');
      tdSelect.className = 'c360-cell-select';
      const chk = document.createElement('input');
      chk.type = 'checkbox';
      chk.checked = isSelected;
      chk.onchange = (e) => this.onToggleRowSelect(rowId, e.target.checked);
      tdSelect.appendChild(chk);
      tr.appendChild(tdSelect);

      // 1. Code Column (Primary Unique Identifier)
      const codeKey = this.config.code_col;
      const tdCode = this.createEditableCell(row, codeKey, 'text', true, pageRowIndex);
      tr.appendChild(tdCode);

      // 2. Name Column
      const nameKey = this.config.name_col;
      const tdName = this.createEditableCell(row, nameKey, 'text', false, pageRowIndex);
      tr.appendChild(tdName);

      // 3. Description Column
      const descKey = this.config.desc_col;
      const tdDesc = this.createEditableCell(row, descKey, 'text', false, pageRowIndex);
      tr.appendChild(tdDesc);

      // 4. Extra Columns (e.g. department, display_order, expense_category)
      if (this.config.extra_cols) {
        this.config.extra_cols.forEach(ec => {
          const tdExtra = this.createEditableCell(row, ec.key, ec.type, false, pageRowIndex, ec.options);
          tr.appendChild(tdExtra);
        });
      }

      // 5. Status Column
      const tdStatus = this.createStatusCell(row, pageRowIndex);
      tr.appendChild(tdStatus);

      // 6. Actions Column
      const tdActions = document.createElement('td');
      tdActions.style.textAlign = 'center';
      tdActions.innerHTML = `
        <div class="c360-row-actions">
          ${this.permissions.canDelete ? `
            <button type="button" class="c360-action-icon-btn btn-delete" title="Delete or Deactivate Record" onclick="masterGrid.deleteSingleRow('${rowId}')">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
            </button>
          ` : `
            <span style="font-size: 0.72rem; color: #94A3B8;">—</span>
          `}
        </div>
      `;
      tr.appendChild(tdActions);

      return tr;
    }

    createEditableCell(row, colKey, type, isCodeCol, rowIndex, options = null) {
      const td = document.createElement('td');
      td.dataset.col = colKey;
      td.dataset.row = rowIndex;
      td.tabIndex = -1;

      const currentValue = row[colKey] !== undefined && row[colKey] !== null ? row[colKey] : '';
      const canEdit = this.permissions.canEdit || (row.isNew && this.permissions.canCreate);

      if (type === 'select' && options) {
        const select = document.createElement('select');
        select.className = 'c360-grid-select';
        select.disabled = !canEdit;

        let matchedCurrent = false;
        options.forEach(opt => {
          const optEl = document.createElement('option');
          optEl.value = opt;
          optEl.textContent = opt;
          if (String(opt).toLowerCase() === String(currentValue).toLowerCase()) {
            optEl.selected = true;
            matchedCurrent = true;
          }
          select.appendChild(optEl);
        });

        if (currentValue !== '' && !matchedCurrent) {
          const customOpt = document.createElement('option');
          customOpt.value = currentValue;
          customOpt.textContent = currentValue;
          customOpt.selected = true;
          select.appendChild(customOpt);
        }

        select.onchange = (e) => {
          this.onCellChange(row, colKey, e.target.value, td);
        };
        select.onfocus = () => this.setActiveCell(rowIndex, colKey, td);

        td.appendChild(select);
      } else {
        const input = document.createElement('input');
        input.type = type === 'number' ? 'number' : 'text';
        input.className = 'c360-grid-input' + (isCodeCol ? ' code-font' : '');
        input.value = currentValue;
        input.readOnly = !canEdit;
        input.placeholder = isCodeCol ? 'REQUIRED' : 'Enter value...';

        input.onfocus = () => this.setActiveCell(rowIndex, colKey, td);
        input.oninput = (e) => {
          let val = e.target.value;
          if (isCodeCol) {
            val = val.toUpperCase().replace(/\s+/g, '_');
            input.value = val;
          }
          this.onCellChange(row, colKey, val, td);
        };

        td.appendChild(input);
      }

      // Indicator for modified cell
      if (this.isCellModified(row, colKey)) {
        const modDot = document.createElement('span');
        modDot.className = 'c360-cell-mod-pill';
        td.appendChild(modDot);
      }

      return td;
    }

    createStatusCell(row, rowIndex) {
      const td = document.createElement('td');
      td.dataset.col = 'status';
      td.dataset.row = rowIndex;

      const currentStatus = (row.status || 'Active');
      const canEdit = this.permissions.canEdit || (row.isNew && this.permissions.canCreate);

      const select = document.createElement('select');
      select.className = 'c360-grid-select';
      select.disabled = !canEdit;

      ['Active', 'Inactive'].forEach(st => {
        const opt = document.createElement('option');
        opt.value = st;
        opt.textContent = st;
        if (st.toLowerCase() === currentStatus.toLowerCase()) opt.selected = true;
        select.appendChild(opt);
      });

      select.onchange = (e) => {
        this.onCellChange(row, 'status', e.target.value, td);
      };
      select.onfocus = () => this.setActiveCell(rowIndex, 'status', td);

      td.appendChild(select);
      return td;
    }

    setActiveCell(rowIndex, colKey, tdElement) {
      // Remove old active classes
      document.querySelectorAll('.c360-cell-active').forEach(el => el.classList.remove('c360-cell-active'));

      this.activeCell = { rowIndex, colKey };
      if (tdElement) {
        tdElement.classList.add('c360-cell-active');
      }
    }

    /* ============================================================
       INLINE CHANGE TRACKING & VALIDATION
       ============================================================ */
    onCellChange(row, colKey, newVal, tdElement) {
      row[colKey] = newVal;

      let rowIsModified = true;
      if (!row.isNew) {
        const id = Number(row.id);
        const orig = this.originalRowsMap.get(id);
        const editableCols = this.getEditableColumns();
        rowIsModified = !orig || editableCols.some(c => String(orig[c] ?? '') !== String(row[c] ?? ''));

        if (rowIsModified) {
          this.modifiedMap.set(id, { ...row });
        } else {
          this.modifiedMap.delete(id);
        }
      }

      // Validate cell in real-time
      const errorMsg = this.validateCell(colKey, newVal, row);
      if (errorMsg) {
        tdElement.classList.add('c360-cell-invalid');
        tdElement.title = errorMsg;
      } else {
        tdElement.classList.remove('c360-cell-invalid');
        tdElement.removeAttribute('title');
      }

      // Add or remove visual mod dot
      const existingDot = tdElement.querySelector('.c360-cell-mod-pill');
      if (this.isCellModified(row, colKey)) {
        if (!existingDot) {
          const modDot = document.createElement('span');
          modDot.className = 'c360-cell-mod-pill';
          tdElement.appendChild(modDot);
        }
      } else if (existingDot) {
        existingDot.remove();
      }

      const tr = tdElement.closest ? tdElement.closest('tr') : null;
      if (tr && !row.isNew) {
        if (rowIsModified) tr.classList.add('row-modified');
        else tr.classList.remove('row-modified');
      }

      this.updateSaveButtonState();
      this.updateMetrics();
    }

    isCellModified(row, colKey) {
      if (row.isNew) return true;
      const orig = this.originalRowsMap.get(Number(row.id));
      if (!orig) return false;
      return String(orig[colKey] ?? '') !== String(row[colKey] ?? '');
    }

    validateCell(colKey, value, row) {
      const v = String(value ?? '').trim();

      if (colKey === this.config.code_col) {
        if (!v) return 'Code cannot be empty';
        if (v.length > 50) return 'Code cannot exceed 50 characters';
        // Duplicate detection across dataset
        const isDup = this.allRows.some(r => Number(r.id) !== Number(row.id) && String(r[colKey] || '').toUpperCase() === v.toUpperCase())
                   || this.newRows.some(r => r._tempId !== row._tempId && String(r[colKey] || '').toUpperCase() === v.toUpperCase());
        if (isDup) return 'Duplicate code already exists in dataset';
      }

      if (colKey === this.config.name_col) {
        if (!v) return 'Name cannot be empty';
      }

      if (colKey === 'display_order' && v !== '') {
        if (!/^-?\d+$/.test(v)) return 'Display Order must be an integer';
      }

      if (colKey === 'status') {
        const lower = v.toLowerCase();
        if (lower !== 'active' && lower !== 'inactive') return 'Status must be Active or Inactive';
      }

      return null;
    }

    /* ============================================================
       KEYBOARD NAVIGATION (TAB, ENTER, ARROWS)
       ============================================================ */
    handleGridKeydown(e) {
      const active = this.activeCell;
      if (active.rowIndex === -1 || !active.colKey) return;

      const currentInput = document.activeElement;
      const isInput = currentInput && (currentInput.tagName === 'INPUT' || currentInput.tagName === 'SELECT');

      // 1. TAB: Move horizontally to next cell
      if (e.key === 'Tab') {
        e.preventDefault();
        const nextCol = this.getNextEditableCol(active.colKey, e.shiftKey ? -1 : 1);
        if (nextCol) {
          this.focusCell(active.rowIndex, nextCol);
        } else {
          // Wrap to next/previous row
          const nextRowIdx = active.rowIndex + (e.shiftKey ? -1 : 1);
          const firstCol = e.shiftKey ? this.getLastEditableCol() : this.getFirstEditableCol();
          this.focusCell(nextRowIdx, firstCol);
        }
        return;
      }

      // 2. ENTER: Move vertically to same column in the row below (Excel behavior)
      if (e.key === 'Enter') {
        e.preventDefault();
        if (e.shiftKey) {
          this.focusCell(active.rowIndex - 1, active.colKey);
        } else {
          // If on the last row and user has Create permission, auto-add a new row!
          const maxRow = document.querySelectorAll('#masterTableBody tr').length - 1;
          if (active.rowIndex >= maxRow && this.permissions.canCreate) {
            this.addRow();
            this.focusCell(0, active.colKey);
          } else {
            this.focusCell(active.rowIndex + 1, active.colKey);
          }
        }
        return;
      }

      // 3. ESCAPE: Revert / unfocus
      if (e.key === 'Escape') {
        currentInput?.blur();
        document.getElementById('gridViewport')?.focus();
        return;
      }

      // 4. ARROWS: Navigate when not typing
      if (!isInput || currentInput.selectionStart === undefined) {
        if (e.key === 'ArrowRight') {
          e.preventDefault();
          this.focusCell(active.rowIndex, this.getNextEditableCol(active.colKey, 1));
        } else if (e.key === 'ArrowLeft') {
          e.preventDefault();
          this.focusCell(active.rowIndex, this.getNextEditableCol(active.colKey, -1));
        } else if (e.key === 'ArrowDown') {
          e.preventDefault();
          this.focusCell(active.rowIndex + 1, active.colKey);
        } else if (e.key === 'ArrowUp') {
          e.preventDefault();
          this.focusCell(active.rowIndex - 1, active.colKey);
        }
      }
    }

    getEditableColumns() {
      const cols = [this.config.code_col, this.config.name_col, this.config.desc_col];
      if (this.config.extra_cols) {
        this.config.extra_cols.forEach(ec => cols.push(ec.key));
      }
      cols.push('status');
      return cols;
    }

    getFirstEditableCol() {
      const cols = this.getEditableColumns();
      return cols[0];
    }

    getLastEditableCol() {
      const cols = this.getEditableColumns();
      return cols[cols.length - 1];
    }

    getNextEditableCol(currentCol, direction = 1) {
      const cols = this.getEditableColumns();
      const idx = cols.indexOf(currentCol);
      if (idx === -1) return cols[0];
      const target = idx + direction;
      if (target >= 0 && target < cols.length) return cols[target];
      return null;
    }

    focusCell(rowIndex, colKey) {
      if (!colKey) return;
      const tr = document.querySelector(`#masterTableBody tr[data-row-index="${rowIndex}"]`);
      if (!tr) return;
      const td = tr.querySelector(`td[data-col="${colKey}"]`);
      if (!td) return;

      const input = td.querySelector('input, select');
      if (input) {
        input.focus();
        if (input.select && input.tagName === 'INPUT') input.select();
      } else {
        td.focus();
      }
      this.setActiveCell(rowIndex, colKey, td);
    }

    /* ============================================================
       MICROSOFT EXCEL COPY & PASTE (TSV / CSV CLIPBOARD)
       ============================================================ */
    handleClipboardPaste(e) {
      // If user is editing a standard input outside table, let default paste happen
      if (!e.clipboardData) return;

      const target = e.target;
      const isInsideGrid = target.closest('#gridViewport');
      if (!isInsideGrid && target.id !== 'fileDropzone') return;

      if (!this.permissions.canCreate) {
        this.showToast('You do not have permission to paste/create new rows', 'warning');
        return;
      }

      const rawText = e.clipboardData.getData('text/plain');
      if (!rawText || !rawText.trim()) return;

      // Detect if multi-row or tab-separated Excel copy
      if (rawText.includes('\t') || rawText.includes('\n')) {
        e.preventDefault();
        this.processExcelPastedData(rawText);
      }
    }

    processExcelPastedData(text) {
      if (!text || !text.trim()) return;

      // Reject binary data immediately (e.g. accidental binary stream copy)
      if (/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/.test(text.substring(0, 500))) {
        this.showToast('Corrupted or binary data detected in clipboard. For Excel files (.xlsx), please use the "Import File" button.', 'error');
        return;
      }

      const lines = text.trim().split(/\r\n|\n|\r/);
      if (lines.length === 0) return;

      const cols = this.getEditableColumns();
      let importedCount = 0;
      let invalidCount = 0;

      lines.forEach((line, idx) => {
        if (!line.trim()) return;
        if (/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/.test(line)) return; // Skip corrupted binary fragment

        const tokens = line.split('\t');

        // Check if header row was accidentally pasted
        const firstToken = (tokens[0] || '').trim().toLowerCase();
        const codeLabel = (this.config.code_label || '').toLowerCase();
        if (
          firstToken === 'code' ||
          firstToken === this.config.code_col.toLowerCase() ||
          (codeLabel && firstToken === codeLabel) ||
          firstToken === 'p&l group code' ||
          firstToken === 'cost center code' ||
          firstToken === 'cost centre code' ||
          firstToken === 'expense code'
        ) {
          return; // Skip header row
        }

        const newRow = {
          _tempId: 'new_' + Date.now() + '_' + Math.random().toString(36).substr(2, 5),
          isNew: true,
          status: 'Active'
        };

        // Map tokens by column position
        newRow[this.config.code_col] = (tokens[0] || '').trim().toUpperCase().replace(/\s+/g, '_');
        newRow[this.config.name_col] = (tokens[1] || '').trim();
        newRow[this.config.desc_col] = (tokens[2] || '').trim();

        // Extra columns
        if (this.config.extra_cols && this.config.extra_cols.length > 0) {
          this.config.extra_cols.forEach((ec, ecIdx) => {
            const tokenVal = tokens[3 + ecIdx] !== undefined ? tokens[3 + ecIdx].trim() : ec.default;
            newRow[ec.key] = tokenVal;
          });
        }

        // Status column (often last column in paste)
        const statusIdx = 3 + (this.config.extra_cols ? this.config.extra_cols.length : 0);
        if (tokens[statusIdx] !== undefined && tokens[statusIdx].trim()) {
          const st = tokens[statusIdx].trim();
          newRow.status = (st.toLowerCase() === 'inactive') ? 'Inactive' : 'Active';
        }

        // Validate
        if (!newRow[this.config.code_col] || !newRow[this.config.name_col]) {
          invalidCount++;
        }

        this.newRows.unshift(newRow);
        importedCount++;
      });

      this.updateSaveButtonState();
      this.updateMetrics();
      this.renderGrid();

      this.showToast(`Pasted ${importedCount} rows from Excel. Review values and click Save Changes.`, 'info');
      if (invalidCount > 0) {
        this.showToast(`${invalidCount} row(s) have missing required fields and must be corrected before saving`, 'warning');
      }
    }

    /* ============================================================
       ROW ADDITION & DELETION
       ============================================================ */
    addRow() {
      if (!this.permissions.canCreate) {
        this.showToast('You do not have permission to add new records', 'warning');
        return;
      }

      const newRow = {
        _tempId: 'new_' + Date.now() + '_' + Math.random().toString(36).substr(2, 5),
        isNew: true,
        status: 'Active'
      };

      newRow[this.config.code_col] = '';
      newRow[this.config.name_col] = '';
      newRow[this.config.desc_col] = '';

      if (this.config.extra_cols) {
        this.config.extra_cols.forEach(ec => {
          newRow[ec.key] = ec.default;
        });
      }

      this.newRows.unshift(newRow);
      this.currentPage = 1;
      this.updateSaveButtonState();
      this.updateMetrics();
      this.renderGrid();

      // Focus first editable cell of the new row
      setTimeout(() => {
        this.focusCell(0, this.config.code_col);
      }, 50);
    }

    openAddMultipleModal() {
      if (!this.permissions.canCreate) return;
      document.getElementById('addMultipleModal').classList.add('open');
      const input = document.getElementById('multipleRowCountInput');
      input.value = 5;
      input.focus();
    }

    closeAddMultipleModal() {
      document.getElementById('addMultipleModal').classList.remove('open');
    }

    confirmAddMultipleRows() {
      const input = document.getElementById('multipleRowCountInput');
      const count = Math.min(Math.max(parseInt(input.value, 10) || 1, 1), 100);

      for (let i = 0; i < count; i++) {
        const newRow = {
          _tempId: 'new_' + Date.now() + '_' + i + '_' + Math.random().toString(36).substr(2, 5),
          isNew: true,
          status: 'Active'
        };
        newRow[this.config.code_col] = '';
        newRow[this.config.name_col] = '';
        newRow[this.config.desc_col] = '';
        if (this.config.extra_cols) {
          this.config.extra_cols.forEach(ec => {
            newRow[ec.key] = ec.default;
          });
        }
        this.newRows.unshift(newRow);
      }

      this.closeAddMultipleModal();
      this.currentPage = 1;
      this.updateSaveButtonState();
      this.updateMetrics();
      this.renderGrid();
      this.showToast(`Added ${count} blank editable rows. Ready for inline data entry.`, 'info');
    }

    deleteSingleRow(rowId) {
      if (!this.permissions.canDelete) {
        this.showToast('You do not have permission to delete master records', 'warning');
        return;
      }

      const key = String(rowId);
      if (key.startsWith('new_')) {
        // Unsaved row: remove directly
        this.newRows = this.newRows.filter(r => String(r._tempId) !== key);
        this.selectedRows.delete(key);
        this.updateBulkDeleteButton();
        this.updateSaveButtonState();
        this.updateMetrics();
        this.renderGrid();
        return;
      }

      const id = Number(rowId);
      if (!confirm(`Are you sure you want to deactivate record #${id}? Records referenced by Trial Balance or costing mappings will be soft-deactivated for audit preservation.`)) {
        return;
      }

      this.deletedIds.add(id);
      this.modifiedMap.delete(id);
      this.selectedRows.delete(key);
      this.updateBulkDeleteButton();
      this.updateSaveButtonState();
      this.updateMetrics();
      this.renderGrid();
    }

    deleteSelectedRows() {
      if (!this.permissions.canDelete) return;
      if (this.selectedRows.size === 0) return;

      const count = this.selectedRows.size;
      if (!confirm(`Are you sure you want to delete / deactivate the ${count} selected records?`)) {
        return;
      }

      this.selectedRows.forEach(rowId => {
        const key = String(rowId);
        if (key.startsWith('new_')) {
          this.newRows = this.newRows.filter(r => String(r._tempId) !== key);
        } else {
          const id = Number(rowId);
          this.deletedIds.add(id);
          this.modifiedMap.delete(id);
        }
      });

      this.selectedRows.clear();
      const selectAllEl = document.getElementById('selectAllCheckbox');
      if (selectAllEl) selectAllEl.checked = false;
      this.updateBulkDeleteButton();
      this.updateSaveButtonState();
      this.updateMetrics();
      this.renderGrid();
      this.showToast(`Marked ${count} record(s) for deletion. Click Save Changes to commit.`, 'info');
    }

    onToggleRowSelect(rowId, checked) {
      const key = String(rowId);
      if (checked) {
        this.selectedRows.add(key);
      } else {
        this.selectedRows.delete(key);
      }
      this.updateBulkDeleteButton();

      const tr = document.querySelector(`#masterTableBody tr[data-id="${key}"]`);
      if (tr) {
        if (checked) tr.classList.add('row-selected');
        else tr.classList.remove('row-selected');
      }
    }

    onToggleSelectAll(checked) {
      const processed = this.getProcessedRows();
      if (checked) {
        processed.forEach(r => this.selectedRows.add(String(r.id ?? r._tempId)));
      } else {
        this.selectedRows.clear();
      }
      this.updateBulkDeleteButton();
      this.renderGrid();
    }

    updateBulkDeleteButton() {
      const count = this.selectedRows.size;
      if (this.bulkDeleteBtn && this.selectedCountText) {
        if (count > 0 && this.permissions.canDelete) {
          this.bulkDeleteBtn.style.display = 'inline-flex';
          this.selectedCountText.textContent = count;
        } else {
          this.bulkDeleteBtn.style.display = 'none';
        }
      }
    }

    /* ============================================================
       SAVE & CANCEL CHANGES LIFECYCLE
       ============================================================ */
    hasUnsavedChanges() {
      return this.newRows.length > 0 || this.modifiedMap.size > 0 || this.deletedIds.size > 0;
    }

    updateSaveButtonState() {
      const count = this.newRows.length + this.modifiedMap.size + this.deletedIds.size;

      if (this.saveBtn) {
        this.saveBtn.disabled = (count === 0);
      }
      if (this.cancelBtn) {
        this.cancelBtn.disabled = (count === 0);
      }
      if (this.saveBadge) {
        if (count > 0) {
          this.saveBadge.style.display = 'inline-block';
          this.saveBadge.textContent = count;
        } else {
          this.saveBadge.style.display = 'none';
        }
      }
      if (this.unsavedBanner && this.unsavedText) {
        if (count > 0) {
          this.unsavedBanner.classList.add('show');
          this.unsavedText.textContent = count;
        } else {
          this.unsavedBanner.classList.remove('show');
        }
      }

      const unsavedCardVal = document.getElementById('kpiUnsavedCount');
      if (unsavedCardVal) {
        unsavedCardVal.textContent = count;
      }
    }

    cancelChanges() {
      if (!this.hasUnsavedChanges()) return;
      if (!confirm('Are you sure you want to discard all unsaved modifications and newly added rows?')) {
        return;
      }

      this.allRows = Array.from(this.originalRowsMap.values()).map(r => ({ ...r }));
      this.newRows = [];
      this.modifiedMap.clear();
      this.deletedIds.clear();
      this.selectedRows.clear();
      const selectAllEl = document.getElementById('selectAllCheckbox');
      if (selectAllEl) selectAllEl.checked = false;
      this.updateBulkDeleteButton();
      this.updateSaveButtonState();
      this.updateMetrics();
      this.renderGrid();
      this.showToast('Unsaved changes discarded', 'info');
    }

    async saveChanges() {
      if (!this.hasUnsavedChanges()) return;

      // 1. Client-Side Pre-Validation for all new & modified rows
      const validationErrors = [];
      const codeCol = this.config.code_col;
      const nameCol = this.config.name_col;

      this.newRows.forEach((r, idx) => {
        const c = String(r[codeCol] || '').trim();
        const n = String(r[nameCol] || '').trim();
        if (!c) validationErrors.push(`New Row ${idx + 1}: ${this.config.code_label} cannot be empty`);
        if (!n) validationErrors.push(`New Row ${idx + 1}: ${this.config.name_label} cannot be empty`);
      });

      this.modifiedMap.forEach((r, id) => {
        const c = String(r[codeCol] || '').trim();
        const n = String(r[nameCol] || '').trim();
        if (!c) validationErrors.push(`Record #${id}: ${this.config.code_label} cannot be empty`);
        if (!n) validationErrors.push(`Record #${id}: ${this.config.name_label} cannot be empty`);
      });

      if (validationErrors.length > 0) {
        alert('Validation Errors Detected:\n\n' + validationErrors.slice(0, 8).join('\n') + (validationErrors.length > 8 ? `\n...and ${validationErrors.length - 8} more` : ''));
        return;
      }

      const origSaveHtml = this.saveBtn ? this.saveBtn.innerHTML : '';
      if (this.saveBtn) {
        this.saveBtn.disabled = true;
        this.saveBtn.textContent = 'Saving Changes...';
      }

      const results = {
        created: { success: 0, failed: 0, details: [] },
        updated: { success: 0, failed: 0, details: [] },
        deleted: { success: 0, failed: 0, details: [] }
      };

      try {
        // Step A: Bulk Create
        if (this.newRows.length > 0) {
          const newRowsSnapshot = [...this.newRows];
          const payloadRows = newRowsSnapshot.map(r => this.buildRowPayload(r));
          const resp = await fetch(`${this.apiUrl}?module=${encodeURIComponent(this.config.module_key)}&action=bulk_create`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json'
            },
            body: JSON.stringify({ rows: payloadRows })
          });
          const res = await this.parseJsonResponse(resp);
          const bulkData = (res.data && typeof res.data === 'object' && !Array.isArray(res.data)) ? res.data : res;
          const hasBatchResults = Array.isArray(bulkData.results);

          if ((resp.ok || resp.status === 422) && hasBatchResults && (res.success === true || res.status === 'success')) {
            results.created.success = Number(bulkData.success_count || 0);
            results.created.failed = Number(bulkData.failure_count || 0);
            results.created.details = bulkData.results;

            if (results.created.failed === 0) {
              this.newRows = [];
            } else if (bulkData.results.length === newRowsSnapshot.length) {
              this.newRows = newRowsSnapshot.filter((_, idx) => {
                const rowRes = bulkData.results[idx];
                return !(rowRes && String(rowRes.status || '').toUpperCase() === 'SUCCESS');
              });
            }
          } else {
            results.created.failed = newRowsSnapshot.length;
            results.created.details = [{ status: 'FAILED', message: res.message || `Bulk creation failed (HTTP ${resp.status})` }];
          }
        }

        // Step B: Bulk Update
        if (this.modifiedMap.size > 0) {
          const modifiedEntries = Array.from(this.modifiedMap.entries());
          const payloadRows = modifiedEntries.map(([, r]) => this.buildRowPayload(r));
          const resp = await fetch(`${this.apiUrl}?module=${encodeURIComponent(this.config.module_key)}&action=bulk_update`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json'
            },
            body: JSON.stringify({ rows: payloadRows })
          });
          const res = await this.parseJsonResponse(resp);
          const bulkData = (res.data && typeof res.data === 'object' && !Array.isArray(res.data)) ? res.data : res;
          const hasBatchResults = Array.isArray(bulkData.results);

          if ((resp.ok || resp.status === 422) && hasBatchResults && (res.success === true || res.status === 'success')) {
            results.updated.success = Number(bulkData.success_count || 0);
            results.updated.failed = Number(bulkData.failure_count || 0);
            results.updated.details = bulkData.results;

            if (results.updated.failed === 0) {
              this.modifiedMap.clear();
            } else if (bulkData.results.length === modifiedEntries.length) {
              modifiedEntries.forEach(([id], idx) => {
                const rowRes = bulkData.results[idx];
                if (rowRes && String(rowRes.status || '').toUpperCase() === 'SUCCESS') {
                  this.modifiedMap.delete(id);
                }
              });
            }
          } else {
            results.updated.failed = modifiedEntries.length;
            results.updated.details = [{ status: 'FAILED', message: res.message || `Bulk update failed (HTTP ${resp.status})` }];
          }
        }

        // Step C: Bulk Delete
        if (this.deletedIds.size > 0) {
          const delIds = Array.from(this.deletedIds);
          const resp = await fetch(`${this.apiUrl}?module=${encodeURIComponent(this.config.module_key)}&action=bulk_delete`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json'
            },
            body: JSON.stringify({ ids: delIds })
          });
          const res = await this.parseJsonResponse(resp);
          const bulkData = (res.data && typeof res.data === 'object' && !Array.isArray(res.data)) ? res.data : res;
          const hasBatchResults = Array.isArray(bulkData.results);

          if (resp.ok && hasBatchResults && (res.success === true || res.status === 'success')) {
            results.deleted.success = Number(bulkData.success_count || 0);
            results.deleted.failed = Number(bulkData.failure_count || 0);
            results.deleted.details = bulkData.results;

            if (results.deleted.failed === 0) {
              this.deletedIds.clear();
            } else {
              bulkData.results.forEach(rowRes => {
                if (rowRes && String(rowRes.status || '').toUpperCase() === 'SUCCESS' && rowRes.id !== undefined) {
                  this.deletedIds.delete(Number(rowRes.id));
                }
              });
            }
          } else {
            results.deleted.failed = delIds.length;
            results.deleted.details = [{ status: 'FAILED', message: res.message || `Bulk delete failed (HTTP ${resp.status})` }];
          }
        }

        // Show comprehensive results
        this.openResultsModal(results);

        // Surface any deactivation reference warnings for customer Trial Balance mappings
        const warnings = [];
        [...results.updated.details, ...results.deleted.details].forEach(d => {
          if (d && d.warning) warnings.push(d.warning);
          else if (d && d.referenced && Number(d.ref_count || 0) > 0 && d.message) warnings.push(d.message);
        });
        const warnBanner = document.getElementById('masterDeactivationWarning');
        const warnText = document.getElementById('masterDeactivationWarningText');
        if (warnings.length > 0) {
          if (warnBanner && warnText) {
            warnText.textContent = warnings[0] + (warnings.length > 1 ? ` (+${warnings.length - 1} more warning(s))` : '');
            warnBanner.style.display = 'flex';
          }
          this.showToast(warnings[0], 'warning');
        }

        const totalSuccess = results.created.success + results.updated.success + results.deleted.success;
        const totalFailed = results.created.failed + results.updated.failed + results.deleted.failed;
        if (totalSuccess > 0 && totalFailed === 0 && warnings.length === 0) {
          this.showToast(`Successfully saved ${totalSuccess} record(s).`, 'success');
        } else if (totalFailed > 0) {
          this.showToast(`${totalSuccess} saved, ${totalFailed} failed. Review details in the results dialog.`, 'warning');
        }

        // Reload data from DB without triggering discard confirmation
        await this.loadData(true);

      } catch (err) {
        console.error('Error executing saveChanges:', err);
        this.showToast(err.message || 'Network error persistence failure', 'error');
      } finally {
        if (this.saveBtn) {
          this.saveBtn.innerHTML = origSaveHtml;
          this.saveBadge = document.getElementById('saveBadgeCount');
        }
        this.updateSaveButtonState();
      }
    }

    openResultsModal(results) {
      const modal = document.getElementById('resultsModal');
      const body = document.getElementById('resultsModalBody');

      const totalSuccess = results.created.success + results.updated.success + results.deleted.success;
      const totalFailed  = results.created.failed + results.updated.failed + results.deleted.failed;

      let html = `
        <div style="display: flex; gap: 1rem; margin-bottom: 1.25rem;">
          <div style="flex: 1; background: #ECFDF5; border: 1px solid #A7F3D0; border-radius: 8px; padding: 0.75rem 1rem; text-align: center;">
            <div style="font-size: 1.35rem; font-weight: 800; color: #059669;">${totalSuccess}</div>
            <div style="font-size: 0.74rem; font-weight: 700; color: #065F46; text-transform: uppercase;">Successfully Persisted</div>
          </div>
          <div style="flex: 1; background: ${totalFailed > 0 ? '#FEF2F2' : '#F8FAFC'}; border: 1px solid ${totalFailed > 0 ? '#FECACA' : '#E2E8F0'}; border-radius: 8px; padding: 0.75rem 1rem; text-align: center;">
            <div style="font-size: 1.35rem; font-weight: 800; color: ${totalFailed > 0 ? '#DC2626' : '#64748B'};">${totalFailed}</div>
            <div style="font-size: 0.74rem; font-weight: 700; color: ${totalFailed > 0 ? '#991B1B' : '#64748B'}; text-transform: uppercase;">Failed / Rejected</div>
          </div>
        </div>
      `;

      html += `<div style="max-height: 320px; overflow-y: auto; border: 1px solid var(--c360-border); border-radius: 6px;">
        <table style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
          <thead style="background: #F8FAFC; position: sticky; top: 0;">
            <tr>
              <th style="padding: 0.5rem 0.75rem; text-align: left;">Operation</th>
              <th style="padding: 0.5rem 0.75rem; text-align: left;">Record Code</th>
              <th style="padding: 0.5rem 0.75rem; text-align: center;">Status</th>
              <th style="padding: 0.5rem 0.75rem; text-align: left;">Message</th>
            </tr>
          </thead>
          <tbody>
      `;

      const allDetails = [
        ...results.created.details.map(d => ({ ...d, op: 'Create' })),
        ...results.updated.details.map(d => ({ ...d, op: 'Update' })),
        ...results.deleted.details.map(d => ({ ...d, op: 'Delete' }))
      ];

      if (allDetails.length === 0) {
        html += `<tr><td colspan="4" style="padding: 1rem; text-align: center; color: #64748B;">No changes were persisted.</td></tr>`;
      } else {
        allDetails.forEach(item => {
          const isOk = item.status
            ? String(item.status).toUpperCase() === 'SUCCESS'
            : (item.success !== false);
          const codeText = this.escapeHtml(item.code || item.id || '—');
          const msgText = this.escapeHtml(item.message || (isOk ? 'Success' : 'Failed'));
          html += `
            <tr style="border-bottom: 1px solid #EEF2F6;">
              <td style="padding: 0.45rem 0.75rem; font-weight: 600;">${this.escapeHtml(item.op)}</td>
              <td style="padding: 0.45rem 0.75rem; font-family: monospace; font-weight: 700; color: #0369A1;">${codeText}</td>
              <td style="padding: 0.45rem 0.75rem; text-align: center;">
                <span class="c360-badge ${isOk ? 'c360-badge-green' : 'c360-badge-gray'}" style="${!isOk ? 'background: #FEF2F2; color: #DC2626; border-color: #FECACA;' : ''}">
                  ${isOk ? '✔ OK' : '✖ Rejected'}
                </span>
              </td>
              <td style="padding: 0.45rem 0.75rem; color: ${isOk ? '#065F46' : '#991B1B'};">${msgText}</td>
            </tr>
          `;
        });
      }

      html += `</tbody></table></div>`;
      body.innerHTML = html;
      modal.classList.add('open');
    }

    closeResultsModal() {
      document.getElementById('resultsModal').classList.remove('open');
    }

    /* ============================================================
       FILE IMPORT & TEMPLATE DOWNLOAD
       ============================================================ */
    openImportModal() {
      if (!this.permissions.canCreate) return;
      document.getElementById('importModal').classList.add('open');
      document.getElementById('fileSelectedInfo').style.display = 'none';
      document.getElementById('btnParseAndLoad').disabled = true;
      this.selectedImportFile = null;
      const fileInput = document.getElementById('masterFileInput');
      if (fileInput) fileInput.value = '';
    }

    closeImportModal() {
      document.getElementById('importModal').classList.remove('open');
    }

    onFileSelected(file) {
      if (!file) return;
      this.selectedImportFile = file;

      const infoBox = document.getElementById('fileSelectedInfo');
      const nameEl = document.getElementById('selectedFileName');
      const sizeEl = document.getElementById('selectedFileSize');

      nameEl.textContent = file.name;
      sizeEl.textContent = Math.round(file.size / 1024) + ' KB';
      infoBox.style.display = 'block';

      document.getElementById('btnParseAndLoad').disabled = false;
    }

    async confirmImportFile() {
      if (!this.selectedImportFile) return;

      const file = this.selectedImportFile;
      const btn = document.getElementById('btnParseAndLoad');
      const originalText = btn ? btn.textContent : 'Load Into Spreadsheet';

      if (btn) {
        btn.disabled = true;
        btn.innerHTML = `<span style="display:inline-block; animation: c360-spin 1s linear infinite; margin-right: 6px;">⟳</span> Parsing ${file.name}...`;
      }

      try {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('module', this.config.module_key);
        formData.append('action', 'parse_file');
        if (this.config.active_company_code) {
          formData.append('company_code', this.config.active_company_code);
        }

        const endpoint = `${this.apiUrl}?module=${encodeURIComponent(this.config.module_key)}&action=parse_file`;
        const resp = await fetch(endpoint, {
          method: 'POST',
          headers: { 'Accept': 'application/json' },
          body: formData
        });

        const json = await this.parseJsonResponse(resp);

        if (!resp.ok || !json.success) {
          throw new Error(json.message || 'Server error while parsing spreadsheet file.');
        }

        const rows = json.rows || [];
        if (rows.length === 0) {
          this.showToast('No valid data records were found in the uploaded file.', 'warning');
          return;
        }

        let importedCount = 0;
        let invalidCount = 0;

        rows.forEach(item => {
          const newRow = {
            _tempId: 'new_' + Date.now() + '_' + Math.random().toString(36).substr(2, 6),
            isNew: true,
            status: item.status || 'Active'
          };

          newRow[this.config.code_col] = item[this.config.code_col] || '';
          newRow[this.config.name_col] = item[this.config.name_col] || '';
          newRow[this.config.desc_col] = item[this.config.desc_col] || '';

          if (this.config.extra_cols && this.config.extra_cols.length > 0) {
            this.config.extra_cols.forEach(ec => {
              newRow[ec.key] = (item[ec.key] !== undefined && item[ec.key] !== '') ? item[ec.key] : ec.default;
            });
          }

          if (!newRow[this.config.code_col] || !newRow[this.config.name_col]) {
            invalidCount++;
          }

          this.newRows.unshift(newRow);
          importedCount++;
        });

        this.closeImportModal();
        this.updateSaveButtonState();
        this.updateMetrics();
        this.renderGrid();

        this.showToast(`Successfully parsed and loaded ${importedCount} row(s) from "${file.name}". Click Save Changes to persist.`, 'info');
        if (invalidCount > 0) {
          this.showToast(`${invalidCount} row(s) are missing required Code or Name. Please review them before saving.`, 'warning');
        }

      } catch (err) {
        console.error('File import error:', err);
        this.showToast(`Import Error: ${err.message}`, 'error');
      } finally {
        if (btn) {
          btn.disabled = false;
          btn.textContent = originalText;
        }
      }
    }

    downloadTemplate() {
      const csvContent = this.config.sample_template || "code,name,description,status\n";
      const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.setAttribute('href', url);
      link.setAttribute('download', `${this.config.module_key}_template.csv`);
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
    }

    exportCsv() {
      const processed = this.getProcessedRows();
      if (processed.length === 0) {
        this.showToast('No records to export', 'info');
        return;
      }

      const cols = this.getEditableColumns();
      let csv = cols.join(',') + '\n';

      processed.forEach(row => {
        const line = cols.map(c => {
          let val = String(row[c] ?? '').replace(/"/g, '""');
          if (val.includes(',') || val.includes('\n') || val.includes('"')) val = `"${val}"`;
          return val;
        }).join(',');
        csv += line + '\n';
      });

      const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.setAttribute('href', url);
      link.setAttribute('download', `${this.config.module_key}_export_${new Date().toISOString().slice(0, 10)}.csv`);
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
    }

    /* ============================================================
       SEARCH, FILTERING, SORTING, PAGINATION
       ============================================================ */
    onSearch(query) {
      this.searchQuery = query.trim();
      this.currentPage = 1;
      this.renderGrid();
    }

    onFilterStatus(status, btnElement) {
      this.statusFilter = status;
      document.querySelectorAll('.c360-filter-pill[data-status]').forEach(el => el.classList.remove('active'));
      if (btnElement) btnElement.classList.add('active');
      this.currentPage = 1;
      this.renderGrid();
    }

    onFilterCategory(category) {
      this.categoryFilter = category;
      this.currentPage = 1;
      this.renderGrid();
    }

    onSort(colKey) {
      if (this.sortBy === colKey) {
        this.sortOrder = this.sortOrder === 'ASC' ? 'DESC' : 'ASC';
      } else {
        this.sortBy = colKey;
        this.sortOrder = 'ASC';
      }
      this.renderGrid();
    }

    updateSortHeaders() {
      document.querySelectorAll('#masterTable thead th[data-col]').forEach(th => {
        th.classList.remove('sort-asc', 'sort-desc');
        if (th.dataset.col === this.sortBy) {
          th.classList.add(this.sortOrder === 'ASC' ? 'sort-asc' : 'sort-desc');
        }
      });
    }

    onPerPageChange(val) {
      this.perPage = parseInt(val, 10) || 25;
      this.currentPage = 1;
      this.renderGrid();
    }

    goToPage(p) {
      this.currentPage = p;
      this.renderGrid();
    }

    renderPagination(totalPages, startIndex, endIndex) {
      const info = document.getElementById('paginationInfo');
      if (info) {
        info.textContent = `Showing ${this.totalRecords > 0 ? startIndex + 1 : 0} to ${endIndex} of ${this.totalRecords} records`;
      }

      const ctrls = document.getElementById('paginationControls');
      if (!ctrls) return;

      let html = '';
      html += `<button type="button" class="c360-page-btn" onclick="masterGrid.goToPage(1)" ${this.currentPage === 1 ? 'disabled' : ''}>&laquo;</button>`;
      html += `<button type="button" class="c360-page-btn" onclick="masterGrid.goToPage(${this.currentPage - 1})" ${this.currentPage === 1 ? 'disabled' : ''}>&lsaquo;</button>`;

      // Page numbers (up to 5 page chips)
      const startP = Math.max(1, this.currentPage - 2);
      const endP = Math.min(totalPages, startP + 4);

      for (let p = startP; p <= endP; p++) {
        html += `<button type="button" class="c360-page-btn ${p === this.currentPage ? 'active' : ''}" onclick="masterGrid.goToPage(${p})">${p}</button>`;
      }

      html += `<button type="button" class="c360-page-btn" onclick="masterGrid.goToPage(${this.currentPage + 1})" ${this.currentPage === totalPages ? 'disabled' : ''}>&rsaquo;</button>`;
      html += `<button type="button" class="c360-page-btn" onclick="masterGrid.goToPage(${totalPages})" ${this.currentPage === totalPages ? 'disabled' : ''}>&raquo;</button>`;

      ctrls.innerHTML = html;
    }

    updateMetrics() {
      const allActiveDataset = [
        ...this.newRows,
        ...this.allRows.filter(r => !this.deletedIds.has(Number(r.id)))
      ];
      const totalCount = allActiveDataset.length;
      const activeCount = allActiveDataset.filter(r => String(r.status || 'Active').toLowerCase() === 'active').length;
      const inactiveCount = allActiveDataset.filter(r => String(r.status || 'Active').toLowerCase() === 'inactive').length;
      const unsavedCount = this.newRows.length + this.modifiedMap.size + this.deletedIds.size;

      const totalBadge = document.getElementById('totalCountBadge');
      if (totalBadge) totalBadge.textContent = `${totalCount} Total`;

      const kpiTotal = document.getElementById('kpiTotalCount');
      if (kpiTotal) kpiTotal.textContent = totalCount;

      const kpiActive = document.getElementById('kpiActiveCount');
      if (kpiActive) kpiActive.textContent = activeCount;

      const kpiInactive = document.getElementById('kpiInactiveCount');
      if (kpiInactive) kpiInactive.textContent = inactiveCount;

      const kpiUnsaved = document.getElementById('kpiUnsavedCount');
      if (kpiUnsaved) kpiUnsaved.textContent = unsavedCount;
    }

    /* ============================================================
       TOAST SYSTEM
       ============================================================ */
    showToast(message, type = 'info') {
      const container = document.getElementById('toastContainer');
      if (!container) return;

      const toast = document.createElement('div');
      toast.className = `c360-toast c360-toast-${type}`;

      let icon = 'ℹ️';
      if (type === 'success') icon = '✔';
      if (type === 'error')   icon = '✖';
      if (type === 'warning') icon = '⚠';

      toast.innerHTML = `<span>${icon}</span><span style="flex: 1;">${this.escapeHtml(message)}</span>`;
      container.appendChild(toast);

      setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transition = 'opacity 0.3s ease';
        setTimeout(() => toast.remove(), 300);
      }, 4000);
    }
  }

  // Instantiate globally
  window.addEventListener('DOMContentLoaded', () => {
    window.masterGrid = new MasterSpreadsheetGrid();
  });

})(window);
