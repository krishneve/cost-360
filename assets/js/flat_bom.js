/**
 * Cost360 - Flat BOM Master Frontend Controller
 * (assets/js/flat_bom.js)
 */
(function (window) {
  'use strict';

  class FlatBomController {
    constructor() {
      this.baseUrl = window.cost360BaseUrlPrefix || '';
      this.apiUrl = this.baseUrl + 'api/flat_bom_api.php';
      this.perms = window.cost360FlatBomPermissions || {
        canView: true, canCreate: false, canEdit: false, canDelete: false, canExport: true
      };
      this.ctx = window.cost360FlatBomContext || {};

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
        plants: [],
        routing_items: [],
        product_types: [],
        parties: [],
        material_types: [],
        job_works: [],
        automotive_segments: [],
        item_codes: []
      };

      this.deleteTargetId = null;
      this.currentViewId = null;
      this.selectedImportFile = null;
      this.importPreviewRows = [];

      this.init();
    }

    async init() {
      this.bindCombos();
      this.bindDropzone();
      await this.loadOptions();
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
      const bar = document.getElementById('fbLoadingBar');
      if (bar) bar.classList.toggle('active', !!loading);
    }

    /* ============================================================
       OPTIONS & ROUTING MASTER ITEM INTEGRATION
       ============================================================ */
    async loadOptions() {
      try {
        const url = new URL(this.apiUrl, window.location.href);
        url.searchParams.set('action', 'options');
        const data = await this.fetchJson(url.toString());

        this.optionsCache = {
          plants: data.plants || [],
          routing_items: data.routing_items || [],
          product_types: data.product_types || [],
          parties: data.parties || [],
          material_types: data.material_types || [],
          job_works: data.job_works || [],
          automotive_segments: data.automotive_segments || [],
          item_codes: data.item_codes || []
        };

        const curFilterPlant = document.getElementById('fbFilterPlant')?.value || '';
        this.populatePlantSelect('fbFilterPlant', 'All Plants', curFilterPlant);
        this.populatePlantSelect('fbPlant', '-- Select Plant --', '');
      } catch (err) {
        this.showToast(err.message, 'error');
      }
    }

    populatePlantSelect(elId, emptyLabel, selectedVal = '') {
      const el = document.getElementById(elId);
      if (!el) return;
      el.innerHTML = `<option value="">${this.esc(emptyLabel)}</option>`;
      (this.optionsCache.plants || []).forEach(p => {
        const name = p.plant_name || '';
        if (!name) return;
        const opt = document.createElement('option');
        opt.value = name;
        opt.textContent = p.plant_code ? `${name} (${p.plant_code})` : name;
        if (selectedVal && name.toLowerCase() === selectedVal.toLowerCase()) {
          opt.selected = true;
        }
        el.appendChild(opt);
      });
    }

    makeItemKey(itemNo, itemCode = '') {
      return `${String(itemNo || '').trim()}||${String(itemCode || '').trim()}`;
    }

    parseItemKey(rawVal) {
      const s = String(rawVal || '');
      const idx = s.indexOf('||');
      if (idx === -1) {
        return { itemNo: s.trim(), itemCode: '' };
      }
      return { itemNo: s.slice(0, idx).trim(), itemCode: s.slice(idx + 2).trim() };
    }

    findRoutingOption(itemNo, itemCode = '', plantName = '') {
      const targetNo = String(itemNo || '').trim().toLowerCase();
      if (!targetNo) return null;
      const targetCode = String(itemCode || '').trim().toLowerCase();
      const targetPlant = String(plantName || '').trim().toLowerCase();

      const matches = (this.optionsCache.routing_items || []).filter(
        it => String(it.item_no || '').trim().toLowerCase() === targetNo
      );
      if (!matches.length) return null;

      if (targetCode !== '') {
        const byCode = matches.filter(it => String(it.item_code || '').trim().toLowerCase() === targetCode);
        if (byCode.length) {
          if (targetPlant) {
            const byPlant = byCode.find(it => String(it.plant_name || '').trim().toLowerCase() === targetPlant);
            if (byPlant) return byPlant;
          }
          return byCode[0];
        }
      }

      if (targetPlant) {
        const byPlant = matches.find(it => String(it.plant_name || '').trim().toLowerCase() === targetPlant);
        if (byPlant) return byPlant;
      }
      return matches[0];
    }

    populateRoutingItemSelect(plantName = '', selectedItemNo = '', selectedItemCode = '') {
      const el = document.getElementById('fbItemNoSelect');
      if (!el) return;
      el.innerHTML = '<option value="">-- Select Item No from Routing --</option>';

      const targetPlant = String(plantName || '').trim().toLowerCase();
      const plantMatch = (this.optionsCache.plants || []).find(p => String(p.plant_name || '').toLowerCase() === targetPlant);
      const targetPlantCode = plantMatch ? String(plantMatch.plant_code || '').toLowerCase() : '';

      let items = this.optionsCache.routing_items || [];
      if (targetPlant) {
        const exact = items.filter(it =>
          String(it.plant_name || '').toLowerCase() === targetPlant ||
          (targetPlantCode && String(it.location_code || '').toLowerCase() === targetPlantCode) ||
          String(it.plant_name || '').trim() === ''
        );
        if (exact.length) items = exact;
      }

      const targetNo = String(selectedItemNo || '').trim().toLowerCase();
      const targetCode = String(selectedItemCode || '').trim().toLowerCase();
      let foundSelected = false;

      const appendOpt = (it, selectIt) => {
        const opt = document.createElement('option');
        opt.value = this.makeItemKey(it.item_no, it.item_code);
        opt.dataset.itemNo = it.item_no || '';
        opt.dataset.itemCode = it.item_code || '';
        opt.dataset.productCode = it.product_code || '';
        const parts = [it.item_no];
        if (it.item_code) parts.push(it.item_code);
        if (it.item_desc) parts.push(it.item_desc);
        if (it.product_code) parts.push(it.product_code);
        opt.textContent = parts.join(' — ');
        if (selectIt) opt.selected = true;
        el.appendChild(opt);
      };

      items.forEach(it => {
        const noMatch = targetNo && String(it.item_no || '').trim().toLowerCase() === targetNo;
        const codeMatch = !targetCode || String(it.item_code || '').trim().toLowerCase() === targetCode;
        const selectIt = !foundSelected && noMatch && codeMatch;
        if (selectIt) foundSelected = true;
        appendOpt(it, selectIt);
      });

      if (targetNo && !foundSelected) {
        // Fallback: check full routing items list if plant changed
        const fallback = this.findRoutingOption(selectedItemNo, selectedItemCode, plantName);
        if (fallback) {
          appendOpt(fallback, true);
        }
      }
    }

    onModalPlantChange() {
      const plant = document.getElementById('fbPlant').value;
      const prev = this.parseItemKey(document.getElementById('fbItemNoSelect').value);
      this.populateRoutingItemSelect(plant, prev.itemNo, prev.itemCode);
      const currentVal = document.getElementById('fbItemNoSelect').value;
      this.onModalItemSelect(currentVal);
    }

    onModalItemSelect(rawVal) {
      const codeEl = document.getElementById('fbItemCode');
      const descEl = document.getElementById('fbItemDesc');
      const plantEl = document.getElementById('fbPlant');
      const { itemNo, itemCode } = this.parseItemKey(rawVal);
      const match = this.findRoutingOption(itemNo, itemCode, plantEl ? plantEl.value : '');
      if (match) {
        codeEl.value = match.item_code || '';
        descEl.value = match.item_desc || '';
        if (plantEl && !plantEl.value && match.plant_name) {
          plantEl.value = match.plant_name;
        }
      } else {
        codeEl.value = '';
        descEl.value = '';
      }
    }

    bindCombos() {
      const stringItems = (arr) => (arr || []).map(v => ({ value: v, sub: '' }));

      this.setupCombo({
        inputId: 'fbFilterProductType', menuId: 'fbFilterProductTypeMenu', clearBtnId: 'clearFbProductType',
        getItems: () => stringItems(this.optionsCache.product_types)
      });
      this.setupCombo({
        inputId: 'fbFilterItemNo', menuId: 'fbFilterItemNoMenu', clearBtnId: 'clearFbItemNo',
        getItems: () => {
          const seen = new Set();
          const out = [];
          (this.optionsCache.routing_items || []).forEach(it => {
            const key = String(it.item_no || '').trim().toLowerCase();
            if (!key || seen.has(key)) return;
            seen.add(key);
            out.push({ value: it.item_no, sub: it.item_desc || it.item_code || '' });
          });
          return out;
        }
      });
      this.setupCombo({
        inputId: 'fbFilterItemCode', menuId: 'fbFilterItemCodeMenu', clearBtnId: 'clearFbItemCode',
        getItems: () => stringItems(this.optionsCache.item_codes)
      });

      this.setupCombo({
        inputId: 'fbProductType', menuId: 'fbProductTypeMenu',
        getItems: () => stringItems(this.optionsCache.product_types)
      });
      this.setupCombo({
        inputId: 'fbPartyName', menuId: 'fbPartyNameMenu',
        getItems: () => stringItems(this.optionsCache.parties)
      });
      this.setupCombo({
        inputId: 'fbMaterialType', menuId: 'fbMaterialTypeMenu',
        getItems: () => stringItems(this.optionsCache.material_types)
      });
      this.setupCombo({
        inputId: 'fbJobWork', menuId: 'fbJobWorkMenu',
        getItems: () => stringItems(this.optionsCache.job_works)
      });
      this.setupCombo({
        inputId: 'fbAutoNonAuto', menuId: 'fbAutoNonAutoMenu',
        getItems: () => stringItems(this.optionsCache.automotive_segments)
      });

      document.addEventListener('click', (e) => {
        if (!e.target.closest('.c360-combo-wrap')) {
          document.querySelectorAll('.c360-combo-menu.open').forEach(m => m.classList.remove('open'));
        }
      });
    }

    setupCombo({ inputId, menuId, clearBtnId = null, getItems }) {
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
            input.value = list[idx].value;
            menu.classList.remove('open');
            updateClearBtn();
          });
        });
        menu.classList.add('open');
      };

      input.addEventListener('focus', renderMenu);
      input.addEventListener('input', () => { updateClearBtn(); renderMenu(); });
      input.addEventListener('blur', () => setTimeout(() => menu.classList.remove('open'), 150));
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
       LISTING, FILTERING, SEARCH, SORT & PAGINATION
       ============================================================ */
    buildCurrentFilterParams() {
      const params = new URLSearchParams();
      const plant = document.getElementById('fbFilterPlant')?.value || '';
      const ptype = document.getElementById('fbFilterProductType')?.value.trim() || '';
      const itemNo = document.getElementById('fbFilterItemNo')?.value.trim() || '';
      const itemCode = document.getElementById('fbFilterItemCode')?.value.trim() || '';

      if (plant) params.set('plant', plant);
      if (ptype) params.set('product_type', ptype);
      if (itemNo) params.set('item_no', itemNo);
      if (itemCode) params.set('item_code', itemCode);
      if (this.globalSearch) params.set('search', this.globalSearch);
      if (this.sortBy) {
        params.set('sort_by', this.sortBy);
        params.set('sort_dir', this.sortDir);
      }
      return params;
    }

    async loadRecords() {
      const tbody = document.getElementById('flatBomTableBody');
      this.setLoading(true);
      if (tbody && !this.rows.length) {
        tbody.innerHTML = '<tr><td colspan="19" style="text-align:center; padding: 2.5rem; color: var(--c360-text-muted);">Loading Flat BOM records...</td></tr>';
      }

      try {
        const params = this.buildCurrentFilterParams();
        params.set('action', 'list');
        params.set('page', String(this.page));
        params.set('limit', String(this.limit));

        const url = new URL(this.apiUrl, window.location.href);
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
          tbody.innerHTML = `<tr><td colspan="19" style="text-align:center; padding: 2.5rem; color: #DC2626;">${this.esc(err.message)}</td></tr>`;
        }
        this.showToast(err.message, 'error');
      } finally {
        this.setLoading(false);
      }
    }

    updateKpis(summary) {
      const badge = document.getElementById('fbTotalBadge');
      if (badge) badge.textContent = `${this.total} Items`;
      document.getElementById('kpiFbTotalItems').textContent = Number(summary.total_bom_items || 0).toLocaleString();
      document.getElementById('kpiFbDistinctProducts').textContent = Number(summary.distinct_products || 0).toLocaleString();
      document.getElementById('kpiFbTotalParties').textContent = Number(summary.total_parties || 0).toLocaleString();
      const wt = Number(summary.total_material_weight || 0);
      document.getElementById('kpiFbTotalWeight').textContent = Number.isInteger(wt) ? wt.toLocaleString() : wt.toLocaleString(undefined, { maximumFractionDigits: 4 });
    }

    renderTable() {
      const tbody = document.getElementById('flatBomTableBody');
      if (!tbody) return;

      if (!this.rows.length) {
        tbody.innerHTML = `
          <tr>
            <td colspan="19" style="text-align: center; padding: 3rem 1rem; color: var(--c360-text-muted);">
              <div style="font-weight: 700; font-size: 0.95rem; color: var(--c360-text-secondary); margin-bottom: 0.35rem;">No Flat BOM records found</div>
              <div style="font-size: 0.82rem;">Adjust your filters or click <strong>Add Flat BOM</strong> / <strong>Import Excel</strong>.</div>
            </td>
          </tr>`;
        return;
      }

      tbody.innerHTML = this.rows.map(r => {
        const actions = [];
        actions.push(`<button type="button" class="btn-action-sm btn-action-secondary" onclick="flatBomMaster.openViewModal(${Number(r.id)})">View</button>`);
        if (this.perms.canEdit) {
          actions.push(`<button type="button" class="btn-action-sm btn-action-primary" onclick="flatBomMaster.openEditModal(${Number(r.id)})">Edit</button>`);
        }
        if (this.perms.canDelete) {
          actions.push(`<button type="button" class="c360-btn-danger-sm" onclick="flatBomMaster.openDeleteModal(${Number(r.id)}, '${this.escAttr(r.item_no || ('ID #' + r.id))}', '${this.escAttr(r.plant || '')}')">Delete</button>`);
        }

        const dash = '<span style="color:#94A3B8;">—</span>';
        return `
          <tr>
            <td>${r.plant ? this.esc(r.plant) : dash}</td>
            <td><code>${this.esc(r.item_no)}</code></td>
            <td>${r.item_code ? `<code>${this.esc(r.item_code)}</code>` : dash}</td>
            <td>${r.item_desc ? this.esc(r.item_desc) : dash}</td>
            <td>${r.product_type ? this.esc(r.product_type) : dash}</td>
            <td>${r.party_name ? this.esc(r.party_name) : dash}</td>
            <td>${r.material_type ? this.esc(r.material_type) : dash}</td>
            <td>${r.job_work ? this.esc(r.job_work) : dash}</td>
            <td>${r.automotive_non_automotive ? this.esc(r.automotive_non_automotive) : dash}</td>
            <td class="num-cell">${this.fmtNum(r.rm_rate_per_kg)}</td>
            <td class="num-cell">${this.fmtNum(r.gross_weight)}</td>
            <td class="num-cell">${this.fmtNum(r.net_weight)}</td>
            <td class="num-cell">${this.fmtNum(r.scrap_weight)}</td>
            <td class="num-cell">${this.fmtNum(r.total_qty ?? 0)}</td>
            <td class="num-cell">${this.fmtNum(r.opening_stock_qty)}</td>
            <td class="num-cell">${this.fmtNum(r.closing_stock_qty)}</td>
            <td class="num-cell">${this.fmtNum(r.other_adjustments)}</td>
            <td class="num-cell" style="color: var(--c360-navy-deep); font-weight: 700;">${this.fmtNum(r.production_derived ?? 0)}</td>
            <td class="actions-cell"><div class="table-action-group">${actions.join('')}</div></td>
          </tr>`;
      }).join('');
    }

    renderPagination() {
      const info = document.getElementById('fbPaginationInfo');
      const ctrl = document.getElementById('fbPaginationControls');
      const start = this.total === 0 ? 0 : ((this.page - 1) * this.limit) + 1;
      const end = Math.min(this.total, this.page * this.limit);
      if (info) info.textContent = `Showing ${start} to ${end} of ${this.total} records`;
      if (!ctrl) return;

      const btns = [];
      btns.push(`<button type="button" class="c360-page-btn" ${this.page <= 1 ? 'disabled' : ''} onclick="flatBomMaster.goToPage(${this.page - 1})">Prev</button>`);
      const maxBtns = 5;
      let pStart = Math.max(1, this.page - Math.floor(maxBtns / 2));
      let pEnd = Math.min(this.totalPages, pStart + maxBtns - 1);
      if (pEnd - pStart + 1 < maxBtns) pStart = Math.max(1, pEnd - maxBtns + 1);
      for (let p = pStart; p <= pEnd; p++) {
        btns.push(`<button type="button" class="c360-page-btn ${p === this.page ? 'active' : ''}" onclick="flatBomMaster.goToPage(${p})">${p}</button>`);
      }
      btns.push(`<button type="button" class="c360-page-btn" ${this.page >= this.totalPages ? 'disabled' : ''} onclick="flatBomMaster.goToPage(${this.page + 1})">Next</button>`);
      ctrl.innerHTML = btns.join('');
    }

    updateSortHeaders() {
      document.querySelectorAll('#flatBomTable thead th.sortable').forEach(th => {
        th.classList.remove('sort-asc', 'sort-desc');
        if (th.dataset.sort === this.sortBy) {
          th.classList.add(this.sortDir === 'DESC' ? 'sort-desc' : 'sort-asc');
        }
      });
    }

    onSort(col) {
      if (this.sortBy === col) this.sortDir = this.sortDir === 'ASC' ? 'DESC' : 'ASC';
      else { this.sortBy = col; this.sortDir = 'ASC'; }
      this.page = 1;
      this.loadRecords();
    }

    applyFilters() { this.page = 1; this.loadRecords(); }

    async resetFilters() {
      const p = document.getElementById('fbFilterPlant');
      if (p) p.value = '';
      this.clearCombo('fbFilterProductType');
      this.clearCombo('fbFilterItemNo');
      this.clearCombo('fbFilterItemCode');
      this.sortBy = '';
      this.sortDir = 'ASC';
      this.page = 1;
      await this.loadRecords();
    }

    onGlobalSearch(val) {
      const clearBtn = document.getElementById('clearFbGlobalSearch');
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
      const input = document.getElementById('fbGlobalSearch');
      const clearBtn = document.getElementById('clearFbGlobalSearch');
      if (input) input.value = '';
      if (clearBtn) clearBtn.classList.remove('visible');
      this.globalSearch = '';
      this.page = 1;
      this.loadRecords();
    }

    onPerPageChange(val) { this.limit = Number(val) || 25; this.page = 1; this.loadRecords(); }
    goToPage(p) { if (p >= 1 && p <= this.totalPages) { this.page = p; this.loadRecords(); } }

    /* ============================================================
       ADD / EDIT MODAL & WEIGHT VALIDATION
       ============================================================ */
    openAddModal() {
      document.getElementById('fbModalTitle').textContent = 'Add Flat BOM';
      document.getElementById('fbEditId').value = '';
      const defaultPlant = document.getElementById('fbFilterPlant')?.value || this.ctx.plantName || '';
      this.populatePlantSelect('fbPlant', '-- Select Plant --', defaultPlant);
      const selectedPlant = document.getElementById('fbPlant').value;
      this.populateRoutingItemSelect(selectedPlant, '');

      document.getElementById('fbItemCode').value = '';
      document.getElementById('fbItemDesc').value = '';
      document.getElementById('fbProductType').value = '';
      document.getElementById('fbPartyName').value = '';
      document.getElementById('fbMaterialType').value = '';
      document.getElementById('fbJobWork').value = '';
      document.getElementById('fbAutoNonAuto').value = '';
      document.getElementById('fbRmRate').value = '';
      document.getElementById('fbGrossWeight').value = '';
      document.getElementById('fbNetWeight').value = '';
      document.getElementById('fbScrapWeight').value = '';
      [
        'fbDomesticQty', 'fbJobworkQty', 'fbIutQty', 'fbToolSalesQty',
        'fbExportQty', 'fbScrapQty', 'fbStockTrfQty',
        'fbOpeningStockQty', 'fbClosingStockQty', 'fbOtherAdjustments'
      ].forEach(fid => {
        const el = document.getElementById(fid);
        if (el) el.value = '';
      });
      this.validateWeightsLive();
      this.recalculateProductionDerived();
      document.getElementById('flatBomFormModal').classList.add('open');
    }

    async openEditModal(id) {
      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=get&id=${Number(id)}`);
        const r = res.data;

        document.getElementById('fbModalTitle').textContent = `Edit Flat BOM — ${r.item_no}`;
        document.getElementById('fbEditId').value = String(r.id);

        this.populatePlantSelect('fbPlant', '-- Select Plant --', r.plant || '');
        this.populateRoutingItemSelect(r.plant || '', r.item_no || '', r.item_code || '');

        document.getElementById('fbItemCode').value = r.item_code || '';
        document.getElementById('fbItemDesc').value = r.item_desc || '';
        document.getElementById('fbProductType').value = r.product_type || '';
        document.getElementById('fbPartyName').value = r.party_name || '';
        document.getElementById('fbMaterialType').value = r.material_type || '';
        document.getElementById('fbJobWork').value = r.job_work || '';
        document.getElementById('fbAutoNonAuto').value = r.automotive_non_automotive || '';
        document.getElementById('fbRmRate').value = r.rm_rate_per_kg !== null && r.rm_rate_per_kg !== '' ? String(Number(r.rm_rate_per_kg)) : '';
        document.getElementById('fbGrossWeight').value = r.gross_weight !== null && r.gross_weight !== '' ? String(Number(r.gross_weight)) : '';
        document.getElementById('fbNetWeight').value = r.net_weight !== null && r.net_weight !== '' ? String(Number(r.net_weight)) : '';
        document.getElementById('fbScrapWeight').value = r.scrap_weight !== null && r.scrap_weight !== '' ? String(Number(r.scrap_weight)) : '';

        const setQtyInput = (elId, val) => {
          const el = document.getElementById(elId);
          if (!el) return;
          el.value = (val !== null && val !== undefined && val !== '') ? String(Number(val)) : '';
        };
        setQtyInput('fbDomesticQty', r.domestic_qty);
        setQtyInput('fbJobworkQty', r.jobwork_qty);
        setQtyInput('fbIutQty', r.iut_qty);
        setQtyInput('fbToolSalesQty', r.tool_sales_qty);
        setQtyInput('fbExportQty', r.export_qty);
        setQtyInput('fbScrapQty', r.scrap_qty);
        setQtyInput('fbStockTrfQty', r.stock_trf_qty);
        setQtyInput('fbOpeningStockQty', r.opening_stock_qty);
        setQtyInput('fbClosingStockQty', r.closing_stock_qty);
        setQtyInput('fbOtherAdjustments', r.other_adjustments);

        this.validateWeightsLive();
        this.recalculateProductionDerived();
        document.getElementById('flatBomFormModal').classList.add('open');
      } catch (err) {
        this.showToast(err.message, 'error');
      }
    }

    closeFormModal() {
      document.getElementById('flatBomFormModal').classList.remove('open');
    }

    validateWeightsLive() {
      const warn = document.getElementById('fbWeightWarn');
      const rateRaw = document.getElementById('fbRmRate').value.trim();
      const grossRaw = document.getElementById('fbGrossWeight').value.trim();
      const netRaw = document.getElementById('fbNetWeight').value.trim();
      const scrapRaw = document.getElementById('fbScrapWeight').value.trim();

      const msgs = [];
      const checkNonNeg = (raw, label) => {
        if (raw === '') return null;
        const n = Number(raw);
        if (isNaN(n) || n < 0) {
          msgs.push(`${label} must be greater than or equal to zero.`);
          return null;
        }
        return n;
      };

      checkNonNeg(rateRaw, 'RM Rate per KG');
      const gross = checkNonNeg(grossRaw, 'Gross Weight');
      const net = checkNonNeg(netRaw, 'Net Weight');
      const scrap = checkNonNeg(scrapRaw, 'Scrap Weight');

      if ((net !== null || scrap !== null)) {
        const sum = (net || 0) + (scrap || 0);
        if (gross === null && sum > 0) {
          msgs.push('Gross Weight is required when Net Weight or Scrap Weight is entered.');
        } else if (gross !== null && sum > gross + 0.0001) {
          msgs.push(`Net Weight + Scrap Weight (${sum.toFixed(4)}) cannot exceed Gross Weight (${gross.toFixed(4)}).`);
        }
      }

      if (msgs.length) {
        warn.textContent = msgs.join(' ');
        warn.classList.add('show');
        return false;
      }
      warn.textContent = '';
      warn.classList.remove('show');
      return true;
    }

    roundQty(val) {
      return Math.round((Number(val) + Number.EPSILON) * 10000) / 10000;
    }

    calculateProductionDerived(totalQty, closingStockQty, openingStockQty, otherAdjustments) {
      const t = Number(totalQty) || 0;
      const c = Number(closingStockQty) || 0;
      const o = Number(openingStockQty) || 0;
      const a = Number(otherAdjustments) || 0;
      return this.roundQty(t + c - o - a);
    }

    recalculateProductionDerived() {
      const qtyWarn = document.getElementById('fbQtyWarn');
      const totalEl = document.getElementById('fbTotalQty');
      const derivedEl = document.getElementById('fbProductionDerived');
      const msgs = [];

      const parseQtyField = (elId, label, allowNegative = false) => {
        const raw = document.getElementById(elId)?.value?.trim() ?? '';
        if (raw === '') return 0;
        const n = Number(raw);
        if (isNaN(n) || (!allowNegative && n < 0)) {
          msgs.push(`${label} must be ${allowNegative ? 'a valid number' : 'greater than or equal to zero'}.`);
          return 0;
        }
        return this.roundQty(n);
      };

      const totalQty = this.roundQty(
        parseQtyField('fbDomesticQty', 'Domestic Qty') +
        parseQtyField('fbJobworkQty', 'Jobwork Qty') +
        parseQtyField('fbIutQty', 'IUT') +
        parseQtyField('fbToolSalesQty', 'Tool Sales') +
        parseQtyField('fbExportQty', 'Export Qty') +
        parseQtyField('fbScrapQty', 'Scrap Qty') +
        parseQtyField('fbStockTrfQty', 'Stock Trf Qty')
      );

      const openingStockQty = parseQtyField('fbOpeningStockQty', 'Opening Stock Qty');
      const closingStockQty = parseQtyField('fbClosingStockQty', 'Closing Stock Qty');
      const otherAdjustments = parseQtyField('fbOtherAdjustments', 'Other Adjustments', true);

      const productionDerived = this.calculateProductionDerived(
        totalQty,
        closingStockQty,
        openingStockQty,
        otherAdjustments
      );

      if (totalEl) {
        totalEl.value = Number.isInteger(totalQty) ? totalQty.toLocaleString() : totalQty.toLocaleString(undefined, { maximumFractionDigits: 4 });
      }
      if (derivedEl) {
        derivedEl.value = Number.isInteger(productionDerived) ? productionDerived.toLocaleString() : productionDerived.toLocaleString(undefined, { maximumFractionDigits: 4 });
      }

      if (qtyWarn) {
        if (msgs.length) {
          qtyWarn.textContent = msgs.join(' ');
          qtyWarn.classList.add('show');
          return false;
        }
        qtyWarn.textContent = '';
        qtyWarn.classList.remove('show');
      }
      return true;
    }

    async saveRecord() {
      const selEl = document.getElementById('fbItemNoSelect');
      const { itemNo, itemCode: parsedCode } = this.parseItemKey(selEl.value);
      const selectedOpt = selEl.selectedOptions && selEl.selectedOptions[0] ? selEl.selectedOptions[0] : null;
      const itemCode = parsedCode || (selectedOpt?.dataset?.itemCode || document.getElementById('fbItemCode').value || '').trim();
      const productCode = (selectedOpt?.dataset?.productCode || '').trim();

      if (!itemNo) {
        this.showToast('Please select an Item No from Routing Master.', 'warning');
        return;
      }
      if (!this.validateWeightsLive()) {
        this.showToast(document.getElementById('fbWeightWarn').textContent, 'warning');
        return;
      }
      if (!this.recalculateProductionDerived()) {
        this.showToast(document.getElementById('fbQtyWarn').textContent, 'warning');
        return;
      }

      const editId = document.getElementById('fbEditId').value.trim();
      const btn = document.getElementById('btnSaveFlatBom');
      btn.disabled = true;
      btn.textContent = 'Saving...';

      try {
        const action = editId ? 'update' : 'create';
        const res = await this.fetchJson(`${this.apiUrl}?action=${action}`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            id: editId ? Number(editId) : null,
            plant: document.getElementById('fbPlant').value.trim(),
            item_no: itemNo,
            item_code: itemCode,
            product_code: productCode,
            product_type: document.getElementById('fbProductType').value.trim(),
            party_name: document.getElementById('fbPartyName').value.trim(),
            material_type: document.getElementById('fbMaterialType').value.trim(),
            job_work: document.getElementById('fbJobWork').value.trim(),
            automotive_non_automotive: document.getElementById('fbAutoNonAuto').value.trim(),
            rm_rate_per_kg: document.getElementById('fbRmRate').value.trim(),
            gross_weight: document.getElementById('fbGrossWeight').value.trim(),
            net_weight: document.getElementById('fbNetWeight').value.trim(),
            scrap_weight: document.getElementById('fbScrapWeight').value.trim(),
            opening_stock_qty: document.getElementById('fbOpeningStockQty').value.trim(),
            closing_stock_qty: document.getElementById('fbClosingStockQty').value.trim(),
            domestic_qty: document.getElementById('fbDomesticQty').value.trim(),
            jobwork_qty: document.getElementById('fbJobworkQty').value.trim(),
            iut_qty: document.getElementById('fbIutQty').value.trim(),
            tool_sales_qty: document.getElementById('fbToolSalesQty').value.trim(),
            export_qty: document.getElementById('fbExportQty').value.trim(),
            scrap_qty: document.getElementById('fbScrapQty').value.trim(),
            stock_trf_qty: document.getElementById('fbStockTrfQty').value.trim(),
            other_adjustments: document.getElementById('fbOtherAdjustments').value.trim()
          })
        });

        this.showToast(res.message || 'Flat BOM saved successfully.', 'success');
        this.closeFormModal();
        await this.loadOptions();
        await this.loadRecords();
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Save';
      }
    }

    /* ============================================================
       VIEW & DELETE MODALS
       ============================================================ */
    async openViewModal(id) {
      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=get&id=${Number(id)}`);
        const r = res.data;
        this.currentViewId = Number(r.id);

        document.getElementById('fbViewTitle').textContent = `Flat BOM — ${r.item_no}`;
        const editBtn = document.getElementById('btnFbViewToEdit');
        if (editBtn) {
          editBtn.style.display = this.perms.canEdit ? 'inline-flex' : 'none';
          editBtn.onclick = () => {
            this.closeViewModal();
            this.openEditModal(this.currentViewId);
          };
        }

        document.getElementById('fbViewBody').innerHTML = `
          <div class="c360-form-section">
            <div class="c360-form-section-title"><span>Organizational &amp; Item Information</span></div>
            <div class="c360-detail-grid">
              <div class="c360-detail-item"><div class="c360-detail-label">Company / Division</div><div class="c360-detail-value">${this.esc(r.company_code || '—')}${r.division_code ? ' / ' + this.esc(r.division_code) : ''}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Plant</div><div class="c360-detail-value">${this.esc(r.plant || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Item No</div><div class="c360-detail-value"><code>${this.esc(r.item_no)}</code></div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Item Code</div><div class="c360-detail-value">${this.esc(r.item_code || '—')}</div></div>
              <div class="c360-detail-item" style="grid-column: span 2;"><div class="c360-detail-label">Item Description</div><div class="c360-detail-value">${this.esc(r.item_desc || '—')}</div></div>
            </div>
          </div>
          <div class="c360-form-section">
            <div class="c360-form-section-title"><span>Product &amp; Material Details</span></div>
            <div class="c360-detail-grid">
              <div class="c360-detail-item"><div class="c360-detail-label">Product Type</div><div class="c360-detail-value">${this.esc(r.product_type || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Party Name</div><div class="c360-detail-value">${this.esc(r.party_name || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Material Type</div><div class="c360-detail-value">${this.esc(r.material_type || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Job Work</div><div class="c360-detail-value">${this.esc(r.job_work || '—')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Automotive / Non Automotive</div><div class="c360-detail-value">${this.esc(r.automotive_non_automotive || '—')}</div></div>
            </div>
          </div>
          <div class="c360-form-section">
            <div class="c360-form-section-title"><span>Weight &amp; Cost Information</span></div>
            <div class="c360-detail-grid">
              <div class="c360-detail-item"><div class="c360-detail-label">RM Rate per KG</div><div class="c360-detail-value">${this.fmtNumText(r.rm_rate_per_kg)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Gross Weight</div><div class="c360-detail-value">${this.fmtNumText(r.gross_weight)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Net Weight</div><div class="c360-detail-value">${this.fmtNumText(r.net_weight)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Scrap Weight</div><div class="c360-detail-value">${this.fmtNumText(r.scrap_weight)}</div></div>
            </div>
          </div>
          <div class="c360-form-section">
            <div class="c360-form-section-title"><span>Quantity Reconciliation &amp; Production (Derived)</span></div>
            <div class="c360-detail-grid">
              <div class="c360-detail-item"><div class="c360-detail-label">Domestic Qty</div><div class="c360-detail-value">${this.fmtNumText(r.domestic_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Jobwork Qty</div><div class="c360-detail-value">${this.fmtNumText(r.jobwork_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">IUT</div><div class="c360-detail-value">${this.fmtNumText(r.iut_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Tool Sales</div><div class="c360-detail-value">${this.fmtNumText(r.tool_sales_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Export Qty</div><div class="c360-detail-value">${this.fmtNumText(r.export_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Scrap Qty</div><div class="c360-detail-value">${this.fmtNumText(r.scrap_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Stock Trf Qty</div><div class="c360-detail-value">${this.fmtNumText(r.stock_trf_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Total Qty</div><div class="c360-detail-value">${this.fmtNumText(r.total_qty ?? 0)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Opening Stock Qty</div><div class="c360-detail-value">${this.fmtNumText(r.opening_stock_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Closing Stock Qty</div><div class="c360-detail-value">${this.fmtNumText(r.closing_stock_qty)}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Other Adjustments</div><div class="c360-detail-value">${this.fmtNumText(r.other_adjustments)}</div></div>
              <div class="c360-detail-item" style="border-color: var(--c360-royal-blue); background: #EFF6FF;"><div class="c360-detail-label" style="color: var(--c360-navy-deep);">Production (Derived)</div><div class="c360-detail-value" style="color: var(--c360-navy-deep);">${this.fmtNumText(r.production_derived ?? 0)}</div></div>
            </div>
          </div>
          <div class="c360-form-section">
            <div class="c360-form-section-title"><span>Audit Information</span></div>
            <div class="c360-detail-grid">
              <div class="c360-detail-item"><div class="c360-detail-label">Created By</div><div class="c360-detail-value">${this.esc(r.created_by_name || 'System')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Created At</div><div class="c360-detail-value">${this.esc(this.fmtTs(r.created_at))}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Modified By</div><div class="c360-detail-value">${this.esc(r.modified_by_name || 'System')}</div></div>
              <div class="c360-detail-item"><div class="c360-detail-label">Modified At</div><div class="c360-detail-value">${this.esc(this.fmtTs(r.modified_at))}</div></div>
            </div>
          </div>
        `;
        document.getElementById('flatBomViewModal').classList.add('open');
      } catch (err) {
        this.showToast(err.message, 'error');
      }
    }

    closeViewModal() { document.getElementById('flatBomViewModal').classList.remove('open'); }

    openDeleteModal(id, itemNo, plant) {
      this.deleteTargetId = id;
      document.getElementById('fbDeleteBody').innerHTML = `
        <p style="margin:0;">Are you sure you want to delete Flat BOM for Item No <strong>${this.esc(itemNo)}</strong>${plant ? ` (Plant: <strong>${this.esc(plant)}</strong>)` : ''}?</p>
      `;
      document.getElementById('flatBomDeleteModal').classList.add('open');
    }

    closeDeleteModal() {
      document.getElementById('flatBomDeleteModal').classList.remove('open');
      this.deleteTargetId = null;
    }

    async confirmDelete() {
      if (!this.deleteTargetId) return;
      const btn = document.getElementById('btnConfirmFbDelete');
      btn.disabled = true;
      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=delete`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: this.deleteTargetId })
        });
        this.showToast(res.message || 'Deleted successfully.', 'success');
        this.closeDeleteModal();
        await this.loadOptions();
        await this.loadRecords();
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
      }
    }

    /* ============================================================
       EXCEL IMPORT (PREVIEW + ROUTING VALIDATION) & EXPORT
       ============================================================ */
    bindDropzone() {
      const dz = document.getElementById('fbImportDropzone');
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
      document.getElementById('fbImportFileInput').value = '';
      document.getElementById('fbSelectedFileBar').style.display = 'none';
      document.getElementById('fbImportPreviewSection').style.display = 'none';
      document.getElementById('fbImportConfirmCheck').checked = false;
      document.getElementById('btnCommitFbImport').disabled = true;
      document.getElementById('flatBomImportModal').classList.add('open');
    }

    closeImportModal() { document.getElementById('flatBomImportModal').classList.remove('open'); }

    onImportFileSelected(file) {
      if (!file) return;
      this.selectedImportFile = file;
      this.importPreviewRows = [];
      document.getElementById('fbSelectedFileName').textContent = `${file.name} (${Math.max(1, Math.round(file.size / 1024))} KB)`;
      document.getElementById('fbSelectedFileBar').style.display = 'flex';
      document.getElementById('fbImportPreviewSection').style.display = 'none';
      document.getElementById('fbImportConfirmCheck').checked = false;
      document.getElementById('btnCommitFbImport').disabled = true;
    }

    async previewImportFile() {
      if (!this.selectedImportFile) {
        this.showToast('Please select a file first.', 'warning');
        return;
      }
      const btn = document.getElementById('btnPreviewFbImport');
      btn.disabled = true;
      btn.textContent = 'Validating...';

      try {
        const fd = new FormData();
        fd.append('file', this.selectedImportFile);
        const resp = await fetch(`${this.apiUrl}?action=import_preview`, { method: 'POST', body: fd });
        const res = await resp.json();
        if (!resp.ok || !res.success) throw new Error(res.message || 'Failed to parse file.');

        const rows = res.rows || [];
        this.importPreviewRows = rows.filter(r => r.valid);

        document.getElementById('fbImportSummary').innerHTML = `
          <span class="c360-import-pill" style="background:#EFF6FF; color:#1D4ED8; border:1px solid #BFDBFE;">Total Rows: ${res.total_rows}</span>
          <span class="c360-import-pill" style="background:#ECFDF5; color:#059669; border:1px solid #A7F3D0;">Valid: ${res.valid_rows}</span>
          <span class="c360-import-pill" style="background:${res.error_rows > 0 ? '#FEF2F2' : '#F1F5F9'}; color:${res.error_rows > 0 ? '#DC2626' : '#64748B'}; border:1px solid ${res.error_rows > 0 ? '#FECACA' : '#E2E8F0'};">Errors: ${res.error_rows}</span>
        `;

        document.getElementById('fbImportPreviewBody').innerHTML = rows.length ? rows.map(r => `
          <tr style="background: ${r.valid ? '#FFFFFF' : '#FEF2F2'};">
            <td>${Number(r.row_number)}</td>
            <td>${this.esc(r.plant || '—')}</td>
            <td><code>${this.esc(r.item_no || '—')}</code></td>
            <td>${this.esc(r.item_code || '—')}</td>
            <td>${this.esc(r.item_desc || '—')}</td>
            <td>${this.esc(r.product_type || '—')}</td>
            <td>${this.esc(r.party_name || '—')}</td>
            <td>${this.esc(r.material_type || '—')}</td>
            <td class="num-cell">${this.fmtNumText(r.rm_rate_per_kg)}</td>
            <td class="num-cell">${this.fmtNumText(r.gross_weight)}</td>
            <td class="num-cell">${this.fmtNumText(r.net_weight)}</td>
            <td class="num-cell">${this.fmtNumText(r.scrap_weight)}</td>
            <td class="num-cell">${this.fmtNumText(r.total_qty ?? 0)}</td>
            <td class="num-cell" style="font-weight:700; color: var(--c360-navy-deep);">${this.fmtNumText(r.production_derived ?? 0)}</td>
            <td>${r.valid ? '<span style="color:#059669; font-weight:700;">Valid</span>' : `<span style="color:#DC2626; font-weight:700;">${this.esc((r.errors || []).join('; '))}</span>`}</td>
          </tr>
        `).join('') : '<tr><td colspan="15" style="text-align:center; padding:1.5rem;">No data rows found in file.</td></tr>';

        const confirmWrap = document.getElementById('fbImportConfirmWrap');
        const confirmLabel = document.getElementById('fbImportConfirmLabel');
        const confirmCheck = document.getElementById('fbImportConfirmCheck');
        confirmCheck.checked = false;
        document.getElementById('btnCommitFbImport').disabled = true;

        if (this.importPreviewRows.length > 0) {
          confirmWrap.style.display = 'flex';
          confirmLabel.textContent = `I have reviewed the preview and confirm importing ${this.importPreviewRows.length} valid Flat BOM row(s)${res.error_rows > 0 ? ` (${res.error_rows} error row(s) will be skipped)` : ''}.`;
        } else {
          confirmWrap.style.display = 'none';
        }

        document.getElementById('fbImportPreviewSection').style.display = 'flex';
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Preview & Validate';
      }
    }

    onImportConfirmCheck() {
      const checked = document.getElementById('fbImportConfirmCheck').checked;
      document.getElementById('btnCommitFbImport').disabled = !(checked && this.importPreviewRows.length > 0);
    }

    async commitImport() {
      if (!this.importPreviewRows.length) return;
      const btn = document.getElementById('btnCommitFbImport');
      btn.disabled = true;
      btn.textContent = 'Importing...';

      try {
        const res = await this.fetchJson(`${this.apiUrl}?action=import_commit`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ rows: this.importPreviewRows })
        });
        this.showToast(res.message || 'Flat BOM imported successfully.', 'success');
        this.closeImportModal();
        await this.loadOptions();
        await this.loadRecords();
      } catch (err) {
        this.showToast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Confirm & Import';
      }
    }

    downloadTemplate() { window.location.href = `${this.apiUrl}?action=download_template`; }

    exportExcel() {
      const params = this.buildCurrentFilterParams();
      params.set('action', 'export_excel');
      window.location.href = `${this.apiUrl}?${params.toString()}`;
    }

    /* ============================================================
       UTILITIES
       ============================================================ */
    fmtNum(val) {
      if (val === null || val === undefined || val === '') return '<span style="color:#94A3B8;">—</span>';
      const n = Number(val);
      if (isNaN(n)) return this.esc(val);
      return Number.isInteger(n) ? n.toLocaleString() : n.toLocaleString(undefined, { maximumFractionDigits: 4 });
    }

    fmtNumText(val) {
      if (val === null || val === undefined || val === '') return '—';
      const n = Number(val);
      if (isNaN(n)) return this.esc(val);
      return Number.isInteger(n) ? n.toLocaleString() : n.toLocaleString(undefined, { maximumFractionDigits: 4 });
    }

    fmtTs(ts) {
      if (!ts) return '—';
      const d = new Date(ts);
      return isNaN(d.getTime()) ? String(ts) : d.toLocaleString();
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

    escAttr(str) { return this.esc(str); }

    showToast(message, type = 'info') {
      const container = document.getElementById('fbToastContainer');
      if (!container) return;
      const toast = document.createElement('div');
      toast.className = `c360-toast c360-toast-${type}`;
      toast.textContent = message;
      container.appendChild(toast);
      setTimeout(() => toast.remove(), 4500);
    }
  }

  window.flatBomMaster = new FlatBomController();
})(window);
