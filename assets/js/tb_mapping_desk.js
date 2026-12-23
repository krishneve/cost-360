/**
 * Cost360 — Trial Balance Mapping Desk Engine
 * (assets/js/tb_mapping_desk.js)
 *
 * Integrates with Phase 1 backend APIs (`api/tb_mapping_api.php`, `api/masters_api.php`):
 * - Dynamic Summary Dashboard (`action=summary`) & Mapping Coverage progress bar
 * - Plant-wise Trial Balance view tabs (`action=plant_accounts`) & Conso separation
 * - Sortable, filterable TB Mapping Table (Opening, Debit, Credit, Closing, P&L, Nature, CC, Source, Status)
 * - Automatic Mapping Suggestions review with Confidence & Accept / Edit / Reject (`action=auto_map_suggestions`, `action=auto_map`)
 * - Mapping Configuration Modal (`action=get`, `action=map`, `action=review`, `action=unmap`)
 * - 1:Many Cost Centre Split Validation (`action=validate_allocations`) & Active Split Rules (`action=active_split_rules`)
 * - Bulk Account Mapping with Unmapped selection & confirmation (`action=bulk_map`)
 * - Mapping Version History & Audit pairing (`action=history`)
 */

(function(window) {
  'use strict';

  class TbMappingDesk {
    constructor() {
      this.baseUrl = window.cost360BaseUrlPrefix || '';
      this.apiUrl = this.baseUrl + 'api/tb_mapping_api.php';
      this.mastersApiUrl = this.baseUrl + 'api/masters_api.php';
      this.permissions = window.cost360Permissions || { canView: true, canCreate: true, canEdit: true, canDelete: true };
      this.context = window.cost360TbContext || {};

      // Core State
      this.accounts = [];
      this.serverSummary = null;
      this.availablePlants = [];
      this.plantCounts = {};
      this.consoCount = 0;
      this.consoReconciliation = { has_conso: false };
      this.masterOptions = {
        pl_groups: [],
        cost_centers: [],
        nature_of_expenses: [],
        mis_groups: [],
        schedule_iii_groups: [],
        costing_basis: []
      };
      this.masterSelectFilters = { pl: '', noe: '', mis: '', sch3: '', cb: '' };

      // Filters & Sorting
      this.searchQuery = '';
      this.statusFilter = 'ALL';
      this.plantFilter = 'ALL';
      this.plGroupFilter = 'ALL';
      this.categoryFilter = 'ALL';
      this.periodFilter = null;
      this.sortBy = 'acc_code';
      this.sortDir = 'asc';
      this.currentPage = 1;
      this.perPage = 25;
      this.selectedRowIds = new Set();

      // Modal & Request Guards
      this.activeAccount = null;
      this.activeScopeDetails = null;
      this.currentAllocations = [];
      this.modalDirty = false;
      this.quickAddType = null;
      this.pendingSuggestions = [];
      this.isSavingMapping = false;
      this.isBulkSubmitting = false;
      this.isApplyingAutoMap = false;
      this.lastMastersSyncAt = 0;
      this.inlineEdits = new Map();
      this.costingAllocApiUrl = this.baseUrl + 'api/costing_allocation_api.php';
      this.dynamicCcColumns = [];
      this.savedCostingByTb = new Map();
      this.pendingCostingSplits = new Map();
      this.activeCostingSplitTbId = null;
      this.activeCostingSplitRows = [];

      // DOM
      this.tableBody = document.getElementById('tbTableBody');

      this.init();
    }

    init() {
      const pSel = document.getElementById('tbPeriodFilter');
      if (pSel && pSel.value) {
        this.periodFilter = pSel.value;
      }
      this.syncFyBadge();
      this.loadMasterOptions();
      this.loadMappingDesk();
      if (typeof window.addEventListener === 'function') {
        window.addEventListener('focus', () => {
          if (Date.now() - this.lastMastersSyncAt > 5000) {
            this.loadMasterOptions();
          }
        });
      }
    }

    esc(val) {
      return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    async parseJsonResponse(resp) {
      const ct = (resp.headers && resp.headers.get) ? (resp.headers.get('content-type') || '') : '';
      const text = typeof resp.text === 'function' ? await resp.text() : null;
      if (text === null && typeof resp.json === 'function') {
        return await resp.json();
      }
      try {
        return JSON.parse(text);
      } catch (e) {
        throw new Error(`Unexpected non-JSON response (HTTP ${resp.status}, ${ct || 'unknown'}): ${String(text || '').slice(0, 140)}`);
      }
    }

    buildPeriodQuery(qs) {
      if (this.periodFilter !== null && this.periodFilter !== '') {
        qs.set('period_id', this.periodFilter);
      }
      return qs;
    }

    syncFyBadge() {
      const fyEl = document.getElementById('tbFyDisplay');
      if (!fyEl) return;
      const pid = String(this.periodFilter || '');
      const periodsMap = this.context.periods || {};
      if (pid && pid !== 'ALL' && periodsMap[pid] && periodsMap[pid].fy_label) {
        fyEl.textContent = periodsMap[pid].fy_label;
      } else if (pid === 'ALL') {
        fyEl.textContent = 'All Financial Years';
      } else if (this.context.fyLabel) {
        fyEl.textContent = this.context.fyLabel;
      }
    }

    /* ============================================================
       DATA FETCHING: GLOBAL MASTERS, SUMMARY, PLANT ACCOUNTS & LIST
       ============================================================ */
    async loadMasterOptions() {
      try {
        const [optResp, plResp] = await Promise.allSettled([
          fetch(`${this.apiUrl}?action=six_master_options`),
          fetch(`${this.apiUrl}?action=pl_groups`)
        ]);

        if (optResp.status === 'fulfilled') {
          const json = await this.parseJsonResponse(optResp.value);
          if (json.success === true || json.status === 'success') {
            const payload = json.data || json;
            this.masterOptions = {
              pl_groups: payload.pl_groups || [],
              cost_centers: payload.cost_centers || [],
              nature_of_expenses: payload.nature_of_expenses || [],
              mis_groups: payload.mis_groups || [],
              schedule_iii_groups: payload.schedule_iii_groups || [],
              costing_basis: payload.costing_basis || []
            };
          }
        }
        if (plResp.status === 'fulfilled') {
          const plJson = await this.parseJsonResponse(plResp.value);
          if (plJson.success === true && Array.isArray(plJson.records)) {
            this.masterOptions.pl_groups = plJson.records;
          }
        }

        this.lastMastersSyncAt = Date.now();
        this.populateDropdowns();
        this.populateBulkDropdowns();
        this.populatePlGroupFilterDropdown();
      } catch (err) {
        console.error('Error fetching Six-Master options:', err);
      }
    }

    async reloadMastersInModal() {
      const saved = {
        pl: document.getElementById('mapPlGroupSelect')?.value || '',
        noe: document.getElementById('mapNatureSelect')?.value || '',
        mis: document.getElementById('mapMisSelect')?.value || '',
        sch3: document.getElementById('mapSch3Select')?.value || '',
        cb: document.getElementById('mapCbSelect')?.value || ''
      };
      await this.loadMasterOptions();
      if (saved.pl && document.getElementById('mapPlGroupSelect')) document.getElementById('mapPlGroupSelect').value = saved.pl;
      if (saved.noe && document.getElementById('mapNatureSelect')) document.getElementById('mapNatureSelect').value = saved.noe;
      if (saved.mis && document.getElementById('mapMisSelect')) document.getElementById('mapMisSelect').value = saved.mis;
      if (saved.sch3 && document.getElementById('mapSch3Select')) document.getElementById('mapSch3Select').value = saved.sch3;
      if (saved.cb && document.getElementById('mapCbSelect')) document.getElementById('mapCbSelect').value = saved.cb;
      this.renderAllocationRows();
      this.onCostingBasisChanged();
      this.showToast('Synchronized active options from Global Masters.', 'info');
    }

    normalizeRecords(rawRecords) {
      return rawRecords.map(rec => {
        const rawAllocs = Array.isArray(rec.allocations)
          ? rec.allocations
          : (Array.isArray(rec.mappings) ? rec.mappings : []);
        const normalizedAllocs = rawAllocs.map(al => ({
          ...al,
          cost_center_code: al.cost_center_code || al.cc_code || '',
          cost_center_name: al.cost_center_name || al.cc_name || ''
        }));
        const primary = normalizedAllocs[0] || {};
        const st = String(rec.status || 'Unmapped');
        const isMapped = typeof rec.is_mapped === 'boolean'
          ? rec.is_mapped
          : (st === 'Fully Mapped' || st === 'Mapped');

        return {
          ...rec,
          description: rec.description ?? rec.account_description ?? '',
          plant_code: rec.plant_code || rec.source_sheet_name || rec.location_code || 'DEFAULT',
          opening_balance: Number(rec.opening_balance ?? 0),
          transacted_debit: Number(rec.transacted_debit ?? 0),
          transacted_credit: Number(rec.transacted_credit ?? 0),
          closing_balance: Number(rec.closing_balance ?? 0),
          is_mapped: isMapped,
          pl_group_id: rec.pl_group_id ?? primary.pl_group_id ?? null,
          pl_group_code: rec.pl_group_code ?? primary.pl_group_code ?? '',
          pl_group_name: rec.pl_group_name ?? primary.pl_group_name ?? '',
          nature_of_expense_id: rec.nature_of_expense_id ?? primary.expense_id ?? null,
          expense_id: rec.expense_id ?? rec.nature_of_expense_id ?? primary.expense_id ?? null,
          expense_code: rec.expense_code ?? primary.expense_code ?? '',
          nature_of_expense: rec.nature_of_expense ?? primary.nature_of_expense ?? '',
          expense_category: rec.expense_category ?? primary.expense_category ?? '',
          mis_master_id: rec.mis_master_id ?? primary.mis_master_id ?? null,
          mis_code: rec.mis_code ?? primary.mis_code ?? '',
          mis_name: rec.mis_name ?? primary.mis_name ?? '',
          mis_type: rec.mis_type ?? primary.mis_type ?? '',
          mis_hierarchy_path: rec.mis_hierarchy_path ?? primary.mis_hierarchy_path ?? '',
          schedule_iii_group_id: rec.schedule_iii_group_id ?? primary.schedule_iii_group_id ?? null,
          schedule_iii_code: rec.schedule_iii_code ?? primary.schedule_iii_code ?? '',
          schedule_iii_name: rec.schedule_iii_name ?? primary.schedule_iii_name ?? '',
          schedule_iii_type: rec.schedule_iii_type ?? primary.schedule_iii_type ?? '',
          schedule_iii_division: rec.schedule_iii_division ?? primary.schedule_iii_division ?? '',
          schedule_iii_hierarchy_path: rec.schedule_iii_hierarchy_path ?? primary.schedule_iii_hierarchy_path ?? '',
          costing_basis_id: rec.costing_basis_id ?? primary.costing_basis_id ?? null,
          costing_basis_code: rec.costing_basis_code ?? primary.costing_basis_code ?? '',
          costing_basis_name: rec.costing_basis_name ?? primary.costing_basis_name ?? '',
          cb_cost_nature: rec.cb_cost_nature ?? primary.cb_cost_nature ?? '',
          cb_cost_element: rec.cb_cost_element ?? primary.cb_cost_element ?? '',
          cb_cost_behavior: rec.cb_cost_behavior ?? primary.cb_cost_behavior ?? '',
          cb_functional_area: rec.cb_functional_area ?? primary.cb_functional_area ?? '',
          cb_allocation_required: rec.cb_allocation_required ?? primary.cb_allocation_required ?? null,
          cb_allocation_method: rec.cb_allocation_method ?? primary.cb_allocation_method ?? '',
          cb_include_in_product_cost: rec.cb_include_in_product_cost ?? primary.cb_include_in_product_cost ?? null,
          cb_include_in_cost_sheet: rec.cb_include_in_cost_sheet ?? primary.cb_include_in_cost_sheet ?? null,
          six_master_status: rec.six_master_status || st,
          classification_statuses: rec.classification_statuses || {},
          notes: rec.notes ?? primary.notes ?? '',
          allocations: normalizedAllocs
        };
      });
    }

    async loadMappingDesk() {
      this.setLoading(true);
      this.hideErrorBanner();
      try {
        const listQs = this.buildPeriodQuery(new URLSearchParams({ action: 'list', limit: '1000' }));
        if (this.plantFilter && this.plantFilter !== 'ALL') {
          listQs.set('plant', this.plantFilter);
        }

        const sumQs = this.buildPeriodQuery(new URLSearchParams({ action: 'summary' }));
        if (this.plantFilter && this.plantFilter !== 'ALL' && this.plantFilter !== 'CONSO') {
          sumQs.set('plant', this.plantFilter);
        }

        const plantQs = this.buildPeriodQuery(new URLSearchParams({ action: 'plant_accounts' }));

        const [listSettled, sumSettled, plantSettled] = await Promise.allSettled([
          fetch(`${this.apiUrl}?${listQs.toString()}`),
          fetch(`${this.apiUrl}?${sumQs.toString()}`),
          fetch(`${this.apiUrl}?${plantQs.toString()}`)
        ]);

        if (listSettled.status !== 'fulfilled') {
          throw listSettled.reason || new Error('Network error loading Trial Balance desk.');
        }

        const listResp = listSettled.value;
        const listJson = await this.parseJsonResponse(listResp);
        if (!listResp.ok || (listJson.success !== true && listJson.status !== 'success')) {
          throw new Error(listJson.message || `HTTP ${listResp.status} loading Trial Balance desk`);
        }

        this.availablePlants = Array.isArray(listJson.available_plants) ? listJson.available_plants : [];
        this.consoReconciliation = listJson.conso_reconciliation || { has_conso: false };
        this.consoCount = Number(this.consoReconciliation.conso_rows || 0);
        this.serverSummary = listJson.summary || null;

        // Prefer dedicated action=summary endpoint if it returned valid summary payload
        if (sumSettled.status === 'fulfilled' && sumSettled.value.ok) {
          try {
            const sumJson = await this.parseJsonResponse(sumSettled.value);
            if (sumJson.success === true && sumJson.summary) {
              this.serverSummary = sumJson.summary;
              if (sumJson.conso_reconciliation) {
                this.consoReconciliation = sumJson.conso_reconciliation;
              }
            }
          } catch (_) { /* Fallback to listJson.summary already stored */ }
        }

        // Compute per-plant account counts cleanly from action=plant_accounts
        const nextPlantCounts = {};
        if (plantSettled.status === 'fulfilled' && plantSettled.value.ok) {
          try {
            const pJson = await this.parseJsonResponse(plantSettled.value);
            if (pJson.success === true && pJson.plants && typeof pJson.plants === 'object') {
              Object.keys(pJson.plants).forEach(pl => {
                if (Array.isArray(pJson.plants[pl])) {
                  nextPlantCounts[pl] = pJson.plants[pl].length;
                }
              });
              if (Array.isArray(pJson.available_plants) && pJson.available_plants.length > 0) {
                this.availablePlants = pJson.available_plants;
              }
            }
          } catch (_) { /* Optional enrichment */ }
        }
        this.plantCounts = nextPlantCounts;

        const rawRecords = listJson.records ?? listJson.data ?? [];
        this.accounts = this.normalizeRecords(rawRecords);

        // Clean stale checkbox selections
        const validIds = new Set(this.accounts.map(a => Number(a.tb_id)));
        this.selectedRowIds = new Set([...this.selectedRowIds].filter(id => validIds.has(id)));
        this.updateBulkButtonState();

        this.populatePlantDropdown();
        this.renderPlantTabs();
        this.renderConsoBanner();
        await this.loadDynamicCostingColumns();
        this.renderDesk();
        this.updateMetrics();
      } catch (err) {
        console.error('Error loading mapping desk:', err);
        this.accounts = [];
        this.serverSummary = null;
        this.showErrorBanner(err.message || 'Unable to load Trial Balance data.');
        this.renderErrorKpis();
        this.renderDesk();
        this.showToast(err.message || 'Error loading Trial Balance desk', 'error');
      } finally {
        this.setLoading(false);
      }
    }

    refreshDesk() {
      if (this.modalDirty && !confirm('You have unsaved changes inside the Account Mapping form. Discard them and refresh?')) {
        return;
      }
      if (this.modalDirty) {
        this.modalDirty = false;
        this.closeMapModal(true);
      }
      this.loadMasterOptions();
      return this.loadMappingDesk();
    }

    setLoading(loading) {
      const badge = document.getElementById('tbTotalBadge');
      if (badge && loading) badge.textContent = 'Loading...';
    }

    showErrorBanner(msg) {
      const b = document.getElementById('tbErrorBanner');
      const m = document.getElementById('tbErrorMessage');
      const badge = document.getElementById('tbTotalBadge');
      if (b && m) {
        m.textContent = msg;
        b.style.display = 'flex';
      }
      if (badge) badge.textContent = 'Load Error';
    }

    hideErrorBanner() {
      const b = document.getElementById('tbErrorBanner');
      if (b) b.style.display = 'none';
    }

    renderErrorKpis() {
      ['kpiTbTotal', 'kpiTbMapped', 'kpiTbPending', 'kpiTbUnmapped', 'kpiTbCoverage', 'kpiTbSplits',
       'kpiTbFullyClassified', 'kpiTbPartialClassified', 'kpiTbSuggested', 'kpiTbApproved', 'kpiTbCcExceptions'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.textContent = '—';
      });
      const pct = document.getElementById('kpiTbMappedPercent');
      if (pct) pct.textContent = 'Unavailable until data loads';
      const fill = document.getElementById('tbProgressFill');
      if (fill) fill.style.width = '0%';
      const lbl = document.getElementById('tbProgressLabel');
      if (lbl) lbl.textContent = 'Unable to calculate coverage';
    }

    populatePlantDropdown() {
      const sel = document.getElementById('tbPlantFilter');
      if (!sel) return;
      const prev = this.plantFilter || 'ALL';
      sel.innerHTML = '<option value="ALL">All Plants (Operational)</option>';
      this.availablePlants.forEach(pl => {
        const opt = document.createElement('option');
        opt.value = pl;
        opt.textContent = `Plant: ${pl}`;
        sel.appendChild(opt);
      });
      if (this.consoReconciliation && this.consoReconciliation.has_conso) {
        const opt = document.createElement('option');
        opt.value = 'CONSO';
        opt.textContent = 'Consolidated (Conso Sheet)';
        sel.appendChild(opt);
      }
      sel.value = [...sel.options].some(o => o.value === prev) ? prev : 'ALL';
    }

    populatePlGroupFilterDropdown() {
      const sel = document.getElementById('tbPlGroupFilter');
      if (!sel) return;
      const cur = this.plGroupFilter || 'ALL';
      sel.innerHTML = '<option value="ALL">All P&amp;L Groups</option><option value="NONE">Unassigned P&amp;L Group</option>';
      (this.masterOptions.pl_groups || []).forEach(pg => {
        const opt = document.createElement('option');
        opt.value = String(pg.id || pg.pl_group_id);
        opt.textContent = `${pg.pl_group_code} — ${pg.pl_group_name}`;
        sel.appendChild(opt);
      });
      sel.value = [...sel.options].some(o => o.value === cur) ? cur : 'ALL';
    }

    renderPlantTabs() {
      const cont = document.getElementById('tbPlantTabsContainer');
      if (!cont) return;

      const sumTotalPlants = Object.values(this.plantCounts).reduce((a, b) => a + b, 0);
      const totalLabel = sumTotalPlants > 0 ? sumTotalPlants : (this.serverSummary?.total_accounts ?? this.accounts.length);
      let html = `
        <button type="button" class="c360-plant-tab ${this.plantFilter === 'ALL' ? 'active' : ''}" data-plant="ALL" onclick="tbDesk.onFilterPlant('ALL')">
          All Plants <span class="c360-plant-count">${totalLabel}</span>
        </button>
      `;

      this.availablePlants.forEach(pl => {
        const cnt = this.plantCounts[pl];
        const countBadge = (cnt !== undefined) ? `<span class="c360-plant-count">${cnt}</span>` : '';
        html += `
          <button type="button" class="c360-plant-tab ${this.plantFilter === pl ? 'active' : ''}" data-plant="${this.esc(pl)}" onclick="tbDesk.onFilterPlant('${this.esc(pl)}')">
            Plant ${this.esc(pl)} ${countBadge}
          </button>
        `;
      });

      if (this.consoReconciliation && this.consoReconciliation.has_conso) {
        const cCnt = this.consoReconciliation.conso_rows || this.consoCount || 0;
        html += `
          <button type="button" class="c360-plant-tab ${this.plantFilter === 'CONSO' ? 'active' : ''}" data-plant="CONSO" onclick="tbDesk.onFilterPlant('CONSO')" title="Consolidated dataset kept strictly separate from plant balances">
            Conso Sheet <span class="c360-plant-count">${cCnt}</span>
          </button>
        `;
      }

      cont.innerHTML = html;
    }

    renderConsoBanner() {
      const b = document.getElementById('tbConsoBanner');
      const txt = document.getElementById('tbConsoSummaryText');
      if (!b || !txt) return;
      const cr = this.consoReconciliation || {};
      if (!cr.has_conso) {
        b.style.display = 'none';
        return;
      }
      const plantsStr = (cr.plants_included || []).join(', ') || 'None';
      txt.textContent = `Consolidated ('Conso') dataset kept separate from plant balances. Plants (${plantsStr}): ${this.formatINR(cr.sum_plants_closing)} vs Conso: ${this.formatINR(cr.conso_closing)} (Diff: ${this.formatINR(cr.net_variance)})`;
      b.style.display = 'flex';
    }

    formatINR(val) {
      if (val === null || val === undefined || isNaN(val)) return '₹0.00';
      const num = Number(val);
      const abs = Math.abs(num).toFixed(2);
      const parts = abs.split('.');
      let intPart = parts[0];
      const decPart = '.' + parts[1];

      if (intPart.length > 3) {
        const last3 = intPart.substring(intPart.length - 3);
        const others = intPart.substring(0, intPart.length - 3);
        intPart = others.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + last3;
      }
      return (num < 0 ? '-' : '') + '₹' + intPart + decPart;
    }

    /* ============================================================
       FILTERING, SORTING, TABLE RENDERING & PAGINATION
       ============================================================ */
    getFilteredAccounts() {
      let list = [...this.accounts];

      if (this.searchQuery) {
        const q = this.searchQuery.toLowerCase();
        list = list.filter(a => {
          const code = String(a.acc_code || '').toLowerCase();
          const desc = String(a.description || '').toLowerCase();
          const grp  = String(a.group_header || '').toLowerCase();
          const pl   = String(a.pl_group_name || '').toLowerCase();
          const mis  = String(a.mis_code || '') + ' ' + String(a.mis_name || '');
          const sch3 = String(a.schedule_iii_code || '') + ' ' + String(a.schedule_iii_name || '');
          const cb   = String(a.costing_basis_code || '') + ' ' + String(a.costing_basis_name || '');
          return code.includes(q) || desc.includes(q) || grp.includes(q) || pl.includes(q)
            || mis.toLowerCase().includes(q) || sch3.toLowerCase().includes(q) || cb.toLowerCase().includes(q);
        });
      }

      if (this.plGroupFilter && this.plGroupFilter !== 'ALL') {
        if (this.plGroupFilter === 'NONE') {
          list = list.filter(a => !a.pl_group_id);
        } else {
          list = list.filter(a => String(a.pl_group_id || '') === String(this.plGroupFilter));
        }
      }

      if (this.categoryFilter && this.categoryFilter !== 'ALL') {
        const cat = this.categoryFilter.toLowerCase();
        list = list.filter(a => String(a.account_category || '').toLowerCase().includes(cat));
      }

      if (this.statusFilter === 'UNMAPPED') {
        list = list.filter(a => a.status === 'Unmapped');
      } else if (this.statusFilter === 'PARTIAL') {
        list = list.filter(a => a.status === 'Partially Mapped' || a.six_master_status === 'Partially Classified');
      } else if (this.statusFilter === 'SUGGESTED') {
        list = list.filter(a => Boolean(a.has_suggestion) || a.six_master_status === 'Pending Review');
      } else if (this.statusFilter === 'APPROVED') {
        list = list.filter(a => Boolean(a.is_approved));
      } else if (this.statusFilter === 'MAPPED') {
        list = list.filter(a => a.status === 'Fully Mapped' || a.status === 'Mapped');
      } else if (this.statusFilter === 'FULLY_CLASSIFIED') {
        list = list.filter(a => a.six_master_status === 'Fully Classified');
      } else if (this.statusFilter === 'PENDING') {
        list = list.filter(a => a.status === 'Pending Review');
      } else if (this.statusFilter === 'INACTIVE_REF') {
        list = list.filter(a => Array.isArray(a.inactive_master_warnings) && a.inactive_master_warnings.length > 0);
      }

      // Column sorting
      const dir = this.sortDir === 'desc' ? -1 : 1;
      const col = this.sortBy || 'acc_code';
      list.sort((a, b) => {
        if (['opening_balance', 'transacted_debit', 'transacted_credit', 'closing_balance'].includes(col)) {
          return (Number(a[col] || 0) - Number(b[col] || 0)) * dir;
        }
        const av = String(a[col] ?? '').toLowerCase();
        const bv = String(b[col] ?? '').toLowerCase();
        if (av < bv) return -1 * dir;
        if (av > bv) return 1 * dir;
        return String(a.plant_code || '').localeCompare(String(b.plant_code || ''));
      });

      return list;
    }

    onSort(col) {
      if (this.sortBy === col) {
        this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
      } else {
        this.sortBy = col;
        this.sortDir = 'asc';
      }
      document.querySelectorAll('.c360-th-sort').forEach(th => {
        const isActive = th.dataset?.sort === this.sortBy;
        if (th.classList) th.classList.toggle('active-sort', isActive);
        const arrow = th.querySelector ? th.querySelector('.c360-sort-arrow') : null;
        if (arrow) {
          arrow.innerHTML = isActive ? (this.sortDir === 'asc' ? '&#9650;' : '&#9660;') : '&#8597;';
        }
      });
      this.renderDesk();
    }

    renderDimStatusPill(statusText) {
      const st = String(statusText || '');
      if (!st) return '';
      let style = 'background:#F1F5F9;color:#64748B;';
      if (st === 'Approved' || st === 'Mapped') style = 'background:#DCFCE7;color:#166534;';
      else if (st === 'Pending Review') style = 'background:#E0F2FE;color:#0369A1;';
      else if (st === 'Suggested') style = 'background:#EEF2FF;color:#4338CA;';
      else if (st === 'Inactive Master Reference' || st === 'Invalid') style = 'background:#FEE2E2;color:#B91C1C;';
      else if (st === 'Unmapped') style = 'background:#FEF3C7;color:#B45309;';
      return `<div style="margin-top:2px;"><span style="display:inline-block;padding:0.05rem 0.35rem;border-radius:4px;font-size:0.63rem;font-weight:700;${style}">${this.esc(st)}</span></div>`;
    }

    getStatusBadgeMeta(status) {
      switch (status) {
        case 'Fully Mapped':
        case 'Mapped':
          return { cls: 'c360-badge-green', label: 'Fully Mapped', rowCls: '' };
        case 'Partially Mapped':
          return { cls: 'c360-badge-amber', label: 'Partially Mapped', rowCls: 'tb-row-unmapped' };
        case 'Pending Review':
          return { cls: 'c360-badge-cyan', label: 'Pending Review', rowCls: 'tb-row-pending' };
        case 'Invalid':
          return { cls: 'c360-badge-red', label: 'Invalid', rowCls: 'tb-row-invalid' };
        case 'Non-Posting Header':
          return { cls: 'c360-badge-purple', label: 'Header', rowCls: '' };
        default:
          return { cls: 'c360-badge-amber', label: 'Unmapped', rowCls: 'tb-row-unmapped' };
      }
    }

    renderDesk() {
      const filtered = this.getFilteredAccounts();
      const total = filtered.length;
      const totalPages = Math.ceil(total / this.perPage) || 1;
      if (this.currentPage > totalPages) this.currentPage = totalPages;

      const startIndex = (this.currentPage - 1) * this.perPage;
      const endIndex = Math.min(startIndex + this.perPage, total);
      const pageAccounts = filtered.slice(startIndex, endIndex);

      const effDynCols = this.renderDynamicCcHeaders();
      this.tableBody.innerHTML = '';

      if (pageAccounts.length === 0) {
        this.tableBody.innerHTML = `
          <tr>
            <td colspan="${16 + effDynCols.length}" style="text-align: center; padding: 3rem 1rem; color: #94A3B8;">
              <div style="font-size: 1rem; font-weight: 700; color: #475569;">No Trial Balance accounts found</div>
              <div style="font-size: 0.8rem; margin-top: 0.35rem;">Adjust Plant/Period/Status filters or verify Trial Balance import in Upload Centre.</div>
            </td>
          </tr>
        `;
      } else {
        pageAccounts.forEach(acc => {
          const tr = document.createElement('tr');
          const tbId = Number(acc.tb_id);
          const isMappable = !acc.is_header && !acc.is_conso;
          const hasAnyMapping = Array.isArray(acc.allocations) && acc.allocations.length > 0;
          const stMeta = this.getStatusBadgeMeta(acc.status);
          if (stMeta.rowCls) tr.className = stMeta.rowCls;

          const openBal = Number(acc.opening_balance || 0);
          const drAmt = Number(acc.transacted_debit || 0);
          const crAmt = Number(acc.transacted_credit || 0);
          const closeBal = Number(acc.closing_balance || 0);
          const isCloseCredit = String(acc.closing_sign || '').toUpperCase().startsWith('C') || closeBal < 0;
          const isOpenCredit = String(acc.opening_sign || '').toUpperCase().startsWith('C') || openBal < 0;
          const isChecked = this.selectedRowIds.has(tbId);

          const cs = acc.classification_statuses || {};
          const inactiveWarnMap = {};
          (acc.inactive_master_warnings || []).forEach(w => { if (w && w.field) inactiveWarnMap[w.field] = w; });

          // Cost Centre splits
          let splitHtml = '';
          const ccAllocs = (acc.allocations || []).filter(al => al.cost_center_id || al.cost_center_code);
          if (ccAllocs.length > 0) {
            ccAllocs.forEach(al => {
              const pct = Number(al.allocation_percentage ?? (Number(al.allocation_ratio || 0) * 100)).toFixed(0);
              splitHtml += `<span class="c360-split-chip" title="${this.esc(al.cost_center_name)}">${this.esc(al.cost_center_code || al.cost_center_id)} (${pct}%)</span>`;
            });
            splitHtml += this.renderDimStatusPill(cs.cost_center);
          } else if (!acc.requires_cost_center) {
            splitHtml = `<span style="color:#64748B; font-size:0.73rem; font-style:italic;">Not Applicable</span>`;
          } else {
            splitHtml = this.renderDimStatusPill(cs.cost_center || 'Unmapped');
          }

          // Mapping Source column (Company Default vs Plant Override)
          let sourceHtml = '';
          if (acc.is_conso) {
            sourceHtml = `<span class="c360-badge c360-badge-purple" style="font-size:0.7rem;">Conso (Read-Only)</span>`;
          } else if (acc.mapping_scope === 'Plant Override') {
            sourceHtml = `<span class="c360-badge c360-badge-purple" style="font-size:0.7rem;">Plant Override (${this.esc(acc.plant_code)})</span>`;
          } else if (acc.mapping_scope === 'Company Default') {
            sourceHtml = `<span class="c360-badge c360-badge-cyan" style="font-size:0.7rem;">Company Default</span>`;
          } else {
            sourceHtml = `<span style="color:#94A3B8; font-size:0.74rem;">Not Mapped</span>`;
          }

          // Nature cell
          let natureHtml = '';
          if (acc.nature_of_expense) {
            natureHtml = `
              <span class="c360-badge c360-badge-cyan">${this.esc(acc.nature_of_expense)}</span>
              <div style="font-size: 0.7rem; color: #64748B; margin-top: 2px;">${this.esc(acc.expense_category || '')}</div>
              ${this.renderDimStatusPill(cs.nature_of_expense)}
            `;
          } else if (!acc.requires_expense_nature) {
            natureHtml = `<span style="color:#64748B; font-size:0.73rem; font-style:italic;">Not Applicable</span>`;
          } else {
            natureHtml = this.renderDimStatusPill(cs.nature_of_expense || 'Unmapped');
          }

          // MIS Group cell (Global DB)
          let misHtml = '';
          if (acc.mis_name || acc.mis_code || inactiveWarnMap.mis_group) {
            misHtml = `
              <div style="font-weight:700; color:#1E3A8A; font-size:0.78rem;" title="${this.esc(acc.mis_hierarchy_path || acc.mis_name || '')}">${this.esc(acc.mis_name || inactiveWarnMap.mis_group?.name || 'Inactive MIS')}</div>
              <code style="font-size:0.68rem; color:#2563EB;">${this.esc(acc.mis_code || inactiveWarnMap.mis_group?.code || '')}</code>
              ${this.renderDimStatusPill(cs.mis_group)}
            `;
          } else if (acc.requires_mis_group === false) {
            misHtml = `<span style="color:#64748B; font-size:0.72rem; font-style:italic;">Not Applicable</span>`;
          } else {
            misHtml = this.renderDimStatusPill(cs.mis_group || 'Unmapped');
          }

          // Schedule III cell (Global DB)
          let sch3Html = '';
          if (acc.schedule_iii_name || acc.schedule_iii_code || inactiveWarnMap.schedule_iii) {
            sch3Html = `
              <div style="font-weight:700; color:#312E81; font-size:0.78rem;" title="${this.esc(acc.schedule_iii_hierarchy_path || acc.schedule_iii_name || '')}">${this.esc(acc.schedule_iii_name || inactiveWarnMap.schedule_iii?.name || 'Inactive Sch III')}</div>
              <div style="font-size:0.68rem; color:#4338CA;">${this.esc(acc.schedule_iii_type || '')}${acc.schedule_iii_division ? ' · ' + this.esc(acc.schedule_iii_division) : ''}</div>
              ${this.renderDimStatusPill(cs.schedule_iii)}
            `;
          } else if (acc.requires_schedule_iii === false) {
            sch3Html = `<span style="color:#64748B; font-size:0.72rem; font-style:italic;">Not Applicable</span>`;
          } else {
            sch3Html = this.renderDimStatusPill(cs.schedule_iii || 'Unmapped');
          }

          // Costing Basis cell (Global DB)
          let cbHtml = '';
          if (acc.costing_basis_name || acc.costing_basis_code || inactiveWarnMap.costing_basis) {
            cbHtml = `
              <div style="font-weight:700; color:#115E59; font-size:0.78rem;">${this.esc(acc.costing_basis_name || inactiveWarnMap.costing_basis?.name || 'Inactive Costing')}</div>
              <div style="font-size:0.68rem; color:#0F766E;">${this.esc(acc.cb_cost_nature || '')}${acc.cb_include_in_product_cost ? ' · ProdCost' : ''}</div>
              ${this.renderDimStatusPill(cs.costing_basis)}
            `;
          } else if (acc.requires_costing_basis === false) {
            cbHtml = `<span style="color:#64748B; font-size:0.72rem; font-style:italic;">Not Applicable</span>`;
          } else {
            cbHtml = this.renderDimStatusPill(cs.costing_basis || 'Unmapped');
          }

          const plId = (this.inlineEdits.get(tbId)?.pl_group_id !== undefined) ? this.inlineEdits.get(tbId).pl_group_id : (acc.pl_group_id || '');
          const expId = (this.inlineEdits.get(tbId)?.expense_id !== undefined) ? this.inlineEdits.get(tbId).expense_id : (acc.expense_id || acc.nature_of_expense_id || '');
          const ccId = (this.inlineEdits.get(tbId)?.cost_center_id !== undefined) ? this.inlineEdits.get(tbId).cost_center_id : ((ccAllocs[0]?.cost_center_id) || '');
          const misId = (this.inlineEdits.get(tbId)?.mis_master_id !== undefined) ? this.inlineEdits.get(tbId).mis_master_id : (acc.mis_master_id || '');
          const sch3Id = (this.inlineEdits.get(tbId)?.schedule_iii_group_id !== undefined) ? this.inlineEdits.get(tbId).schedule_iii_group_id : (acc.schedule_iii_group_id || '');
          const cbId = (this.inlineEdits.get(tbId)?.costing_basis_id !== undefined) ? this.inlineEdits.get(tbId).costing_basis_id : (acc.costing_basis_id || '');
          const isDirtyRow = this.inlineEdits.has(tbId);
          if (isDirtyRow) tr.classList.add('row-dirty');
          tr.setAttribute('data-tb-id', String(tbId));

          const plCellHtml = !isMappable
            ? `<span style="color:#64748B; font-size:0.73rem; font-style:italic;">Header / Read-Only</span>`
            : this.buildInlineSelect(tbId, 'pl_group_id', plId, this.masterOptions.pl_groups || [], '-- P&L Group --', 'id', 'pl_group_code', 'pl_group_name', !this.permissions.canEdit);

          const natureCellHtml = !isMappable
            ? `<span style="color:#64748B; font-size:0.73rem; font-style:italic;">Header / Read-Only</span>`
            : this.buildInlineSelect(tbId, 'expense_id', expId, this.masterOptions.nature_of_expenses || [], '-- Nature --', 'id', 'expense_code', 'nature_of_expense', !this.permissions.canEdit);

          let ccCellHtml = '';
          if (!isMappable) {
            ccCellHtml = `<span style="color:#64748B; font-size:0.73rem; font-style:italic;">Header / Read-Only</span>`;
          } else if (ccAllocs.length > 1 && !isDirtyRow) {
            ccCellHtml = `<div style="display:flex; flex-direction:column; gap:2px;">
              <div>${splitHtml}</div>
              ${this.permissions.canEdit ? `<button type="button" class="c360-btn-secondary" style="height:22px; padding:0 0.4rem; font-size:0.7rem;" onclick="tbDesk.openMapModal(${tbId})">Edit Split (${ccAllocs.length})</button>` : ''}
            </div>`;
          } else {
            ccCellHtml = `<div style="display:flex; align-items:center; gap:3px;">
              ${this.buildInlineSelect(tbId, 'cost_center_id', ccId, this.masterOptions.cost_centers || [], '-- Cost Centre --', 'id', 'cc_code', 'cc_name', !this.permissions.canEdit)}
              ${this.permissions.canEdit ? `<button type="button" class="c360-btn-secondary" style="height:26px; padding:0 0.38rem; font-size:0.68rem; flex-shrink:0; border-color:#A7F3D0; color:#047857;" title="Configure Entry Cost Centre Allocation Split" onclick="tbDesk.openCostingSplitModal(${tbId})">Split</button>` : ''}
            </div>`;
          }

          const misOpts = (this.masterOptions.mis_groups || []).filter(m => !m.is_header && m.is_posting_allowed !== false);
          const misCellHtml = !isMappable
            ? `<span style="color:#64748B; font-size:0.72rem; font-style:italic;">Header / Read-Only</span>`
            : this.buildInlineSelect(tbId, 'mis_master_id', misId, misOpts, '-- MIS Group --', 'id', 'code', 'name', !this.permissions.canEdit);

          const sch3Opts = (this.masterOptions.schedule_iii_groups || []).filter(s => !s.is_header && s.is_posting_allowed !== false);
          const sch3CellHtml = !isMappable
            ? `<span style="color:#64748B; font-size:0.72rem; font-style:italic;">Header / Read-Only</span>`
            : this.buildInlineSelect(tbId, 'schedule_iii_group_id', sch3Id, sch3Opts, '-- Schedule III --', 'id', 'code', 'name', !this.permissions.canEdit);

          const cbCellHtml = !isMappable
            ? `<span style="color:#64748B; font-size:0.72rem; font-style:italic;">Header / Read-Only</span>`
            : this.buildInlineSelect(tbId, 'costing_basis_id', cbId, this.masterOptions.costing_basis || [], '-- Costing Basis --', 'id', 'code', 'name', !this.permissions.canEdit);

          const sixBadgeCls = acc.six_master_status === 'Fully Classified'
            ? 'c360-badge-green'
            : (acc.six_master_status === 'Pending Review' ? 'c360-badge-cyan' : 'c360-badge-amber');

          const dynCcCellsHtml = effDynCols.map(dc => {
            const allocRec = this.pendingCostingSplits.get(tbId) || this.savedCostingByTb.get(tbId);
            const sp = allocRec && Array.isArray(allocRec.splits)
              ? allocRec.splits.find(s => Number(s.cost_centre_id) === Number(dc.cost_centre_id))
              : null;
            if (!sp) {
              return `<td style="text-align:right; font-family:monospace; font-size:0.76rem; color:#94A3B8;">₹0.00</td>`;
            }
            const pctStr = Number(sp.allocation_percentage || 0).toFixed(2).replace(/\.00$/, '');
            return `<td style="text-align:right; font-family:monospace;" title="${this.esc(dc.cc_name)}: ${pctStr}%">
              <div style="font-weight:700; color:#065F46; font-size:0.78rem;">₹${this.formatINR(sp.allocated_amount)}</div>
              <div style="font-size:0.66rem; color:#059669;">${pctStr}%</div>
            </td>`;
          }).join('');

          tr.innerHTML = `
            <td style="text-align:center;">
              ${isMappable ? `<input type="checkbox" ${isChecked ? 'checked' : ''} onchange="tbDesk.toggleRowSelection(${tbId}, this.checked)">` : ''}
            </td>
            <td class="c360-sticky-col-1" style="font-family: monospace; font-weight: 700; color: #0F172A;">
              <div>${this.esc(acc.acc_code)}</div>
              <span class="c360-badge ${acc.is_conso ? 'c360-badge-purple' : 'c360-badge-cyan'}" style="font-size:0.65rem; padding:0.06rem 0.35rem; margin-top:2px;">
                ${this.esc(acc.plant_code)}
              </span>
            </td>
            <td class="c360-sticky-col-2">
              <div style="font-weight: 600; color: #0F172A; font-size: 0.81rem;">${this.esc(acc.description || 'General Ledger Account')}</div>
              <div style="display:flex; gap:0.3rem; flex-wrap:wrap; margin-top:2px; align-items:center;">
                <span class="c360-badge c360-badge-cyan" style="font-size:0.64rem; padding:0.05rem 0.32rem;">${this.esc(acc.account_category || 'Ledger')}</span>
                ${acc.group_header ? `<span style="font-size:0.69rem; color:#64748B;">${this.esc(acc.group_header)}</span>` : ''}
              </div>
            </td>
            <td style="text-align: right; font-family: monospace; font-size: 0.78rem; color: #334155;">
              <div>${this.formatINR(openBal)}</div>
              ${openBal !== 0 ? `<span style="font-size:0.65rem; color:#64748B;">${isOpenCredit ? 'CR' : 'DR'}</span>` : ''}
            </td>
            <td style="text-align: right; font-family: monospace; font-size: 0.78rem; color: #0F172A;">
              ${this.formatINR(drAmt)}
            </td>
            <td style="text-align: right; font-family: monospace; font-size: 0.78rem; color: #0F172A;">
              ${this.formatINR(crAmt)}
            </td>
            <td style="text-align: right; font-weight: 700; font-family: monospace;">
              <div>${this.formatINR(closeBal)}</div>
              <span class="c360-badge ${isCloseCredit ? 'c360-badge-purple' : 'c360-badge-cyan'}" style="font-size: 0.64rem; padding: 0.06rem 0.32rem;">
                ${isCloseCredit ? 'CR' : 'DR'}
              </span>
            </td>
            <td>${plCellHtml}</td>
            <td>${natureCellHtml}</td>
            <td>${ccCellHtml}</td>
            <td>${misCellHtml}</td>
            <td>${sch3CellHtml}</td>
            <td>${cbCellHtml}</td>
            ${dynCcCellsHtml}
            <td>${sourceHtml}</td>
            <td style="text-align: center;" class="tb-row-status-cell">
              ${isDirtyRow
                ? (this.inlineEdits.get(tbId)?._isAutoSuggested && !this.inlineEdits.get(tbId)?.is_manually_modified
                    ? `<span class="c360-badge c360-badge-cyan">Suggested (High)</span>`
                    : `<span class="c360-badge c360-badge-amber">Manually Changed</span>`)
                : `<span class="c360-badge ${stMeta.cls}">${this.esc(stMeta.label)}</span>`
              }
              ${!isDirtyRow && acc.six_master_status && acc.six_master_status !== stMeta.label ? `
                <div style="margin-top:2px;"><span class="c360-badge ${sixBadgeCls}" style="font-size:0.64rem; padding:0.04rem 0.35rem;">6M: ${this.esc(acc.six_master_status)}</span></div>
              ` : ''}
            </td>
            <td style="text-align: right;">
              <div style="display: inline-flex; align-items: center; gap: 0.25rem;">
                ${isDirtyRow && this.permissions.canEdit ? `
                  <button type="button" class="c360-btn-primary" style="height: 27px; padding: 0 0.5rem; font-size: 0.74rem;" onclick="tbDesk.saveInlineRow(${tbId})">Save</button>
                ` : ''}
                ${isMappable && this.permissions.canEdit ? `
                  <button type="button" class="c360-btn-secondary" style="height: 27px; padding: 0 0.45rem; font-size: 0.72rem;" onclick="tbDesk.openMapModal(${tbId})" title="Open detailed mapping & multi-CC split modal">
                    Modal
                  </button>
                ` : ''}
                ${isMappable && acc.status === 'Pending Review' && this.permissions.canEdit ? `
                  <button type="button" class="c360-btn-secondary" style="height: 27px; padding: 0 0.42rem; font-size: 0.72rem; color:#059669; border-color:#A7F3D0;" title="Approve Pending Mapping" onclick="tbDesk.reviewMapping(${tbId}, 'approve')">
                    &#10004;
                  </button>
                  <button type="button" class="c360-btn-secondary" style="height: 27px; padding: 0 0.42rem; font-size: 0.72rem; color:#DC2626; border-color:#FECACA;" title="Reject / Return for Revision" onclick="tbDesk.rejectMappingPrompt(${tbId})">
                    &#10006;
                  </button>
                ` : ''}
                ${isMappable && hasAnyMapping && this.permissions.canDelete ? `
                  <button type="button" class="c360-action-icon-btn btn-delete" title="${acc.mapping_scope === 'Plant Override' ? 'Revert Plant Override' : 'Remove Mapping'}" onclick="tbDesk.unmapAccount(${tbId})">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                  </button>
                ` : ''}
                <button type="button" class="c360-action-icon-btn" title="View Version History" onclick="tbDesk.openHistoryModal('${this.esc(acc.acc_code)}')">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                </button>
              </div>
            </td>
          `;
          this.tableBody.appendChild(tr);
        });
      }

      const info = document.getElementById('tbPaginationInfo');
      if (info) {
        info.textContent = `Showing ${total === 0 ? 0 : startIndex + 1} to ${endIndex} of ${total} accounts`;
      }
      this.updateInlineToolbarState();
      this.renderPagination(totalPages);
    }

    buildInlineSelect(tbId, fieldKey, currentVal, optionsList, placeholder, idKey, codeKey, nameKey, disabled) {
      let opts = `<option value="">${this.esc(placeholder)}</option>`;
      optionsList.forEach(o => {
        const oid = String(o[idKey]);
        const sel = String(currentVal || '') === oid ? 'selected' : '';
        const lbl = `${o[codeKey] || ''} — ${o[nameKey] || ''}`.replace(/^\s*—\s*/, '');
        opts += `<option value="${this.esc(oid)}" ${sel}>${this.esc(lbl)}</option>`;
      });
      return `<select class="c360-inline-select" ${disabled ? 'disabled' : ''} onchange="tbDesk.onInlineCellChange(${tbId}, '${fieldKey}', this.value ? Number(this.value) : null)">${opts}</select>`;
    }

    onInlineCellChange(tbId, fieldKey, newVal) {
      const acc = this.accounts.find(a => Number(a.tb_id) === Number(tbId));
      if (!acc) return;
      if (!this.inlineEdits.has(tbId)) {
        const ccAllocs = (acc.allocations || []).filter(al => al.cost_center_id);
        this.inlineEdits.set(tbId, {
          tb_id: tbId,
          acc_code: acc.acc_code,
          location_code: acc.plant_code || '',
          mapping_scope: acc.plant_code ? 'PLANT' : 'COMPANY',
          period_id: this.periodFilter !== 'ALL' ? Number(this.periodFilter) : (acc.period_id || null),
          pl_group_id: acc.pl_group_id || null,
          expense_id: acc.expense_id || acc.nature_of_expense_id || null,
          cost_center_id: ccAllocs.length === 1 ? Number(ccAllocs[0].cost_center_id) : null,
          mis_master_id: acc.mis_master_id || null,
          schedule_iii_group_id: acc.schedule_iii_group_id || null,
          costing_basis_id: acc.costing_basis_id || null,
          is_manually_modified: true
        });
      }
      const entry = this.inlineEdits.get(tbId);
      entry[fieldKey] = newVal;
      entry.is_manually_modified = true;

      const tr = this.tableBody?.querySelector(`tr[data-tb-id="${tbId}"]`);
      if (tr) {
        tr.classList.add('row-dirty');
        const stCell = tr.querySelector('.tb-row-status-cell');
        if (stCell) stCell.innerHTML = `<span class="c360-badge c360-badge-amber">Manually Changed</span>`;
      }
      this.updateInlineToolbarState();
    }

    updateInlineToolbarState() {
      const cnt = this.inlineEdits.size;
      const saveBtn = document.getElementById('btnSaveInlineChanges');
      const discBtn = document.getElementById('btnDiscardInlineChanges');
      const cntEl = document.getElementById('tbInlineDirtyCount');
      if (cntEl) cntEl.textContent = String(cnt);
      if (saveBtn) saveBtn.disabled = cnt === 0;
      if (discBtn) discBtn.disabled = cnt === 0;

      // Update Save Costing Allocation count (pending splits + inline single CC selections)
      let costingPending = this.pendingCostingSplits.size;
      this.inlineEdits.forEach((ed, id) => {
        if (ed.cost_center_id && !this.pendingCostingSplits.has(id)) costingPending++;
      });
      const cCntEl = document.getElementById('tbCostingDirtyCount');
      const cBtn = document.getElementById('btnSaveCostingAllocation');
      if (cCntEl) cCntEl.textContent = String(costingPending);
      if (cBtn) cBtn.disabled = costingPending === 0;
    }

    async loadDynamicCostingColumns() {
      try {
        const qs = this.buildPeriodQuery(new URLSearchParams({ action: 'dynamic_columns' }));
        if (this.plantFilter && this.plantFilter !== 'ALL' && this.plantFilter !== 'CONSO') {
          qs.set('plant', this.plantFilter);
        }
        const resp = await fetch(`${this.costingAllocApiUrl}?${qs.toString()}`, { credentials: 'same-origin' });
        const res = await this.parseJsonResponse(resp);
        if (resp.ok && res.success) {
          this.dynamicCcColumns = Array.isArray(res.columns) ? res.columns : [];
          this.savedCostingByTb.clear();
          const byTb = res.allocations_by_tb || {};
          Object.keys(byTb).forEach(k => {
            this.savedCostingByTb.set(Number(k), byTb[k]);
          });
        }
      } catch (_) { /* Non-fatal if no costing allocations yet */ }
    }

    getEffectiveDynamicCcColumns() {
      const map = new Map();
      (this.dynamicCcColumns || []).forEach(c => map.set(Number(c.cost_centre_id), c));
      this.pendingCostingSplits.forEach(rec => {
        (rec.splits || []).forEach(sp => {
          const id = Number(sp.cost_centre_id);
          if (id > 0 && !map.has(id)) {
            const m = (this.masterOptions.cost_centers || []).find(x => Number(x.id) === id);
            map.set(id, {
              cost_centre_id: id,
              cc_code: m ? m.cc_code : (`CC-${id}`),
              cc_name: m ? m.cc_name : (`Cost Centre #${id}`)
            });
          }
        });
      });
      return Array.from(map.values()).sort((a, b) => String(a.cc_code + a.cc_name).localeCompare(String(b.cc_code + b.cc_name)));
    }

    renderDynamicCcHeaders() {
      const headerRow = document.getElementById('tbTableHeaderRow');
      const cbTh = document.getElementById('tbCostingBasisTh');
      if (!headerRow || !cbTh) return [];
      headerRow.querySelectorAll('.tb-dyn-cc-col').forEach(el => el.remove());

      const cols = this.getEffectiveDynamicCcColumns();
      let anchor = cbTh;
      cols.forEach(c => {
        const th = document.createElement('th');
        th.className = 'tb-dyn-cc-col';
        th.style.cssText = 'min-width:125px; text-align:right; background:#ECFDF5; color:#065F46;';
        th.title = `${c.cc_code} — ${c.cc_name}`;
        th.textContent = c.cc_name || c.cc_code;
        anchor.insertAdjacentElement('afterend', th);
        anchor = th;
      });
      return cols;
    }

    /* ============================================================
       COST CENTRE ALLOCATION SPLIT MODAL (Reference Image 1)
       ============================================================ */
    openCostingSplitModal(tbId) {
      const acc = this.accounts.find(a => Number(a.tb_id) === Number(tbId));
      if (!acc) return;
      this.activeCostingSplitTbId = Number(tbId);

      const errEl = document.getElementById('csModalErrorBanner');
      if (errEl) { errEl.style.display = 'none'; errEl.textContent = ''; }

      document.getElementById('csTxnRefId').textContent = `TXN ID: #${tbId}`;
      document.getElementById('csAccName').textContent = acc.description || acc.acc_code;
      document.getElementById('csAccCode').textContent = acc.acc_code;
      document.getElementById('csPlClass').textContent = acc.pl_group_name || acc.account_category || '—';

      const closing = Number(acc.closing_balance || 0);
      document.getElementById('csClosingAmt').textContent = `₹${this.formatINR(closing)}`;
      document.getElementById('csCostingBasis').innerHTML = `<span class="c360-badge c360-badge-cyan">${this.esc(acc.costing_basis_name || 'Unassigned')}</span>`;
      document.getElementById('csNature').textContent = acc.nature_of_expense || '—';
      document.getElementById('csPlant').textContent = acc.plant_code || 'Company';
      document.getElementById('csPeriod').textContent = acc.period_code || (this.context.fyLabel || 'Active Period');

      const existing = this.pendingCostingSplits.get(Number(tbId)) || this.savedCostingByTb.get(Number(tbId));
      if (existing && Array.isArray(existing.splits) && existing.splits.length > 0) {
        this.activeCostingSplitRows = existing.splits.map(s => ({
          cost_centre_id: Number(s.cost_centre_id),
          allocation_percentage: Number(s.allocation_percentage)
        }));
      } else {
        const inlineCc = this.inlineEdits.get(Number(tbId))?.cost_center_id;
        const firstCc = inlineCc || (this.masterOptions.cost_centers?.[0]?.id ? Number(this.masterOptions.cost_centers[0].id) : '');
        this.activeCostingSplitRows = firstCc ? [{ cost_centre_id: firstCc, allocation_percentage: 100 }] : [];
      }

      this.renderCostingSplitRows();
      document.getElementById('costingSplitModal').classList.add('open');
    }

    closeCostingSplitModal() {
      document.getElementById('costingSplitModal').classList.remove('open');
      this.activeCostingSplitTbId = null;
    }

    addCostingSplitRow() {
      const used = new Set(this.activeCostingSplitRows.map(r => Number(r.cost_centre_id)));
      const nextCc = (this.masterOptions.cost_centers || []).find(c => !used.has(Number(c.id)));
      if (!nextCc) {
        this.showToast('All available Cost Centres are already added.', 'warning');
        return;
      }
      const curSum = this.activeCostingSplitRows.reduce((s, r) => s + Number(r.allocation_percentage || 0), 0);
      const rem = Math.max(0, Math.round((100 - curSum) * 100) / 100);
      this.activeCostingSplitRows.push({ cost_centre_id: Number(nextCc.id), allocation_percentage: rem });
      this.renderCostingSplitRows();
    }

    removeCostingSplitRow(idx) {
      this.activeCostingSplitRows.splice(idx, 1);
      this.renderCostingSplitRows();
    }

    onCostingSplitFieldChange(idx, key, val) {
      if (!this.activeCostingSplitRows[idx]) return;
      this.activeCostingSplitRows[idx][key] = key === 'cost_centre_id' ? (val ? Number(val) : '') : (val === '' ? 0 : Number(val));
      this.recalcCostingSplitModal();
    }

    renderCostingSplitRows() {
      const tbody = document.getElementById('csSplitsBody');
      if (!tbody) return;
      const ccs = this.masterOptions.cost_centers || [];
      tbody.innerHTML = this.activeCostingSplitRows.map((row, idx) => {
        const opts = ccs.map(c => {
          const sel = Number(row.cost_centre_id) === Number(c.id) ? 'selected' : '';
          return `<option value="${c.id}" ${sel}>${this.esc(c.cc_name)} (${this.esc(c.cc_code)})</option>`;
        }).join('');
        return `
          <tr style="border-bottom:1px solid #F1F5F9;">
            <td style="padding:0.55rem 0.75rem;">
              <select class="c360-inline-select" style="height:34px;" onchange="tbDesk.onCostingSplitFieldChange(${idx}, 'cost_centre_id', this.value)">
                <option value="">-- Select Cost Centre --</option>
                ${opts}
              </select>
            </td>
            <td style="padding:0.55rem 0.75rem;">
              <div style="display:flex; align-items:center; gap:0.35rem;">
                <input type="number" step="0.01" min="0.01" max="100" value="${row.allocation_percentage}" class="c360-inline-select" style="height:34px; text-align:right;" oninput="tbDesk.onCostingSplitFieldChange(${idx}, 'allocation_percentage', this.value)">
                <span style="color:#64748B; font-weight:700;">%</span>
              </div>
            </td>
            <td id="csRowAmt_${idx}" style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace; font-weight:700; color:#0F172A;">₹0.00</td>
            <td style="padding:0.55rem 0.75rem; text-align:center;">
              <button type="button" onclick="tbDesk.removeCostingSplitRow(${idx})" style="width:28px; height:28px; border-radius:6px; border:1px solid #FECACA; background:#FEF2F2; color:#DC2626; cursor:pointer; font-weight:700;">&times;</button>
            </td>
          </tr>
        `;
      }).join('');
      this.recalcCostingSplitModal();
    }

    recalcCostingSplitModal() {
      const acc = this.accounts.find(a => Number(a.tb_id) === Number(this.activeCostingSplitTbId));
      const origClosing = Number(acc?.closing_balance || 0);
      const totalPaise = Math.round(origClosing * 100);

      let totalPct = 0;
      let allocatedPaiseSum = 0;
      const seen = new Set();
      let hasDup = false;
      let hasInvalidRow = this.activeCostingSplitRows.length === 0;

      const rowAmounts = [];
      this.activeCostingSplitRows.forEach((r, idx) => {
        const ccId = Number(r.cost_centre_id);
        const pct = Number(r.allocation_percentage || 0);
        if (!ccId || pct <= 0 || pct > 100) hasInvalidRow = true;
        if (ccId) {
          if (seen.has(ccId)) hasDup = true;
          seen.add(ccId);
        }
        totalPct += pct;

        let rowPaise = 0;
        if (totalPaise !== 0) {
          if (idx === this.activeCostingSplitRows.length - 1 && Math.abs(totalPct - 100) < 0.0001) {
            rowPaise = totalPaise - allocatedPaiseSum;
          } else {
            rowPaise = Math.round(totalPaise * (pct / 100));
            allocatedPaiseSum += rowPaise;
          }
        }
        const amt = rowPaise / 100;
        rowAmounts.push(amt);
        const cell = document.getElementById(`csRowAmt_${idx}`);
        if (cell) cell.textContent = `₹${this.formatINR(amt)}`;
      });

      const totalAmt = rowAmounts.reduce((s, v) => s + v, 0);
      const remAmt = (totalPaise / 100) - totalAmt;

      document.getElementById('csSumOrig').textContent = `₹${this.formatINR(origClosing)}`;
      document.getElementById('csSumPct').textContent = `${totalPct.toFixed(2)}%`;
      document.getElementById('csSumAmt').textContent = `₹${this.formatINR(totalAmt)}`;
      document.getElementById('csSumRem').textContent = Math.abs(remAmt) < 0.005 ? '0' : `₹${this.formatINR(remAmt)}`;

      const banner = document.getElementById('csValidationBanner');
      const saveBtn = document.getElementById('btnSaveCostingSplitModal');
      const isBalanced = !hasInvalidRow && !hasDup && Math.abs(totalPct - 100) <= 0.0001 && Math.abs(remAmt) < 0.01;

      if (hasDup) {
        banner.style.cssText = 'padding:0.55rem 0.85rem; border-radius:6px; font-size:0.8rem; font-weight:700; background:#FEF2F2; border:1px solid #FECACA; color:#991B1B;';
        banner.textContent = 'Duplicate Cost Centre selected. Each Cost Centre can only appear once.';
      } else if (totalPct > 100.0001) {
        banner.style.cssText = 'padding:0.55rem 0.85rem; border-radius:6px; font-size:0.8rem; font-weight:700; background:#FEF2F2; border:1px solid #FECACA; color:#991B1B;';
        banner.textContent = `Total allocated percentage (${totalPct.toFixed(2)}%) exceeds 100.00%.`;
      } else if (!isBalanced) {
        banner.style.cssText = 'padding:0.55rem 0.85rem; border-radius:6px; font-size:0.8rem; font-weight:700; background:#FFFBEB; border:1px solid #FCD34D; color:#92400E;';
        banner.textContent = `Unbalanced (${totalPct.toFixed(2)}%) — Remaining ${(100 - totalPct).toFixed(2)}% (₹${this.formatINR(remAmt)}) must be allocated to reach 100.00%.`;
      } else {
        banner.style.cssText = 'padding:0.55rem 0.85rem; border-radius:6px; font-size:0.8rem; font-weight:700; background:#ECFDF5; border:1px solid #A7F3D0; color:#065F46;';
        banner.textContent = `✓ Balanced (100.00%) — Total allocated currency matches CLOSING (₹${this.formatINR(origClosing)}). Ready to save.`;
      }
      if (saveBtn) saveBtn.disabled = !isBalanced;
      return { isBalanced, rowAmounts };
    }

    async saveCostingSplitModal() {
      const tbId = this.activeCostingSplitTbId;
      if (!tbId) return;
      const { isBalanced, rowAmounts } = this.recalcCostingSplitModal();
      if (!isBalanced) return;

      const splits = this.activeCostingSplitRows.map((r, idx) => ({
        cost_centre_id: Number(r.cost_centre_id),
        allocation_percentage: Number(r.allocation_percentage),
        allocated_amount: rowAmounts[idx]
      }));

      try {
        const resp = await fetch(`${this.costingAllocApiUrl}?action=save`, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ trial_balance_id: tbId, splits })
        });
        const res = await resp.json();
        if (!resp.ok || !res.success) {
          const errEl = document.getElementById('csModalErrorBanner');
          if (errEl) { errEl.textContent = res.message || 'Failed to save allocation.'; errEl.style.display = 'block'; }
          return;
        }
        this.pendingCostingSplits.delete(tbId);
        this.closeCostingSplitModal();
        this.showToast(res.message || 'Costing allocation saved.', 'success');
        await this.loadDynamicCostingColumns();
        this.renderDesk();
      } catch (err) {
        this.showToast(err.message || 'Network error saving allocation.', 'error');
      }
    }

    async saveAllCostingAllocations() {
      const items = [];
      this.pendingCostingSplits.forEach((rec, tbId) => {
        items.push({ trial_balance_id: tbId, splits: rec.splits });
      });
      this.inlineEdits.forEach((ed, tbId) => {
        if (ed.cost_center_id && !this.pendingCostingSplits.has(tbId)) {
          items.push({
            trial_balance_id: tbId,
            costing_basis_id: ed.costing_basis_id || null,
            splits: [{ cost_centre_id: Number(ed.cost_center_id), allocation_percentage: 100 }]
          });
        }
      });
      if (items.length === 0) {
        this.showToast('No pending Costing Allocations to save. Use Split or select a Cost Centre first.', 'info');
        return;
      }

      try {
        const resp = await fetch(`${this.costingAllocApiUrl}?action=bulk_save`, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ items })
        });
        const res = await resp.json();
        if (!resp.ok || !res.success) {
          this.showToast(res.message || 'Failed to save costing allocations.', 'error');
          return;
        }
        this.pendingCostingSplits.clear();
        this.showToast(res.message || 'Costing allocations saved.', 'success');
        await this.loadDynamicCostingColumns();
        this.renderDesk();
      } catch (err) {
        this.showToast(err.message || 'Network error saving costing allocations.', 'error');
      }
    }

    discardInlineChanges() {
      if (this.inlineEdits.size === 0) return;
      if (!confirm(`Discard ${this.inlineEdits.size} unsaved inline row edit(s)?`)) return;
      this.inlineEdits.clear();
      this.renderDesk();
      this.showToast('Unsaved inline edits discarded.', 'info');
    }

    async saveInlineRow(tbId) {
      const entry = this.inlineEdits.get(tbId);
      if (!entry) return;
      await this.persistInlineRows([entry]);
    }

    async saveAllInlineChanges() {
      if (this.inlineEdits.size === 0) return;
      await this.persistInlineRows(Array.from(this.inlineEdits.values()));
    }

    async persistInlineRows(rowsPayload) {
      try {
        const res = await fetch(`${this.apiUrl}?action=bulk_inline_save`, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ rows: rowsPayload })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
          this.showToast(data.message || 'Failed to save inline mappings.', 'error');
          return;
        }
        (data.results || []).forEach(r => {
          if (r.status === 'SUCCESS') {
            const match = rowsPayload.find(p => p.acc_code === r.acc_code);
            if (match) this.inlineEdits.delete(match.tb_id);
          }
        });
        if (data.failure_count > 0) {
          const firstFail = (data.results || []).find(r => r.status === 'FAILED');
          this.showToast(`Saved ${data.success_count}, failed ${data.failure_count}: ${firstFail?.message || ''}`, 'warning');
        } else {
          this.showToast(data.message || `Saved ${data.success_count} row(s).`, 'success');
        }
        this.updateInlineToolbarState();
        await this.loadMappingDesk();
      } catch (err) {
        this.showToast(err.message || 'Network error saving inline mappings.', 'error');
      }
    }

    renderPagination(totalPages) {
      const ctrls = document.getElementById('tbPaginationControls');
      if (!ctrls) return;
      let html = '';
      if (totalPages > 1) {
        html += `<button type="button" class="c360-page-btn" ${this.currentPage === 1 ? 'disabled' : ''} onclick="tbDesk.goToPage(${this.currentPage - 1})">&lsaquo;</button>`;
        for (let p = 1; p <= totalPages; p++) {
          if (p === 1 || p === totalPages || Math.abs(p - this.currentPage) <= 1) {
            html += `<button type="button" class="c360-page-btn ${p === this.currentPage ? 'active' : ''}" onclick="tbDesk.goToPage(${p})">${p}</button>`;
          }
        }
        html += `<button type="button" class="c360-page-btn" ${this.currentPage === totalPages ? 'disabled' : ''} onclick="tbDesk.goToPage(${this.currentPage + 1})">&rsaquo;</button>`;
      }
      ctrls.innerHTML = html;
    }

    goToPage(p) {
      this.currentPage = p;
      this.renderDesk();
    }

    onPerPageChange(val) {
      this.perPage = parseInt(val, 10) || 25;
      this.currentPage = 1;
      this.renderDesk();
    }

    updateMetrics() {
      const s = this.serverSummary;
      if (!s) {
        this.renderErrorKpis();
        return;
      }

      const total = Number(s.total_accounts || 0);
      const distinct = Number(s.distinct_gl_accounts || 0);
      const mapped = Number(s.fully_mapped ?? s.mapped ?? 0);
      const pending = Number(s.pending_review ?? s.pending ?? 0);
      const unmapped = Number(s.unmapped || 0);
      const partial = Number(s.partially_mapped || 0);
      const exceptions = Number(s.unmapped_exceptions ?? (unmapped + partial));
      const splits = Number(s.active_split_rules || 0);
      const totalRules = Number(s.total_active_allocation_rules || 0);
      const compDefs = Number(s.company_defaults_count || 0);
      const overrides = Number(s.plant_overrides_count || 0);
      const pct = s.mapping_coverage_percent !== undefined
        ? Number(s.mapping_coverage_percent)
        : (total > 0 ? Math.round((mapped / total) * 10000) / 100 : 0);

      const bTotal = document.getElementById('tbTotalBadge');
      if (bTotal) bTotal.textContent = `${total} Rows · ${distinct} GL Accounts (${pct}% Mapped)`;

      const kTotal = document.getElementById('kpiTbTotal');
      if (kTotal) kTotal.textContent = total;
      const kDistSub = document.getElementById('kpiTbDistinctSub');
      if (kDistSub) kDistSub.textContent = `${distinct} distinct GL code(s) across plants`;

      const kMapped = document.getElementById('kpiTbMapped');
      if (kMapped) kMapped.textContent = mapped;
      const kPct = document.getElementById('kpiTbMappedPercent');
      if (kPct) kPct.textContent = `${compDefs} Company Defaults · ${overrides} Overrides`;

      const kPending = document.getElementById('kpiTbPending');
      if (kPending) kPending.textContent = pending;
      const kPendSub = document.getElementById('kpiTbPendingSub');
      if (kPendSub) kPendSub.textContent = pending > 0 ? 'Click checkmark in Action to approve' : 'No mappings pending review';

      const kUnmapped = document.getElementById('kpiTbUnmapped');
      if (kUnmapped) kUnmapped.textContent = exceptions;
      const kExSub = document.getElementById('kpiTbExceptionsSub');
      if (kExSub) kExSub.textContent = `${unmapped} Unmapped · ${partial} Partial`;

      const kCov = document.getElementById('kpiTbCoverage');
      if (kCov) kCov.textContent = `${pct}%`;
      const kCovSub = document.getElementById('kpiTbCoverageSub');
      if (kCovSub) kCovSub.textContent = `${mapped} of ${total} operational rows completed`;

      const kSplits = document.getElementById('kpiTbSplits');
      if (kSplits) kSplits.textContent = splits;
      const kRulesSub = document.getElementById('kpiTbRulesSub');
      if (kRulesSub) kRulesSub.textContent = `${totalRules || splits} total active allocation rule(s) (View)`;

      const fully6 = Number(s.fully_classified || 0);
      const partial6 = Number(s.partially_classified || 0);
      const suggestedCnt = Number(s.suggested_accounts || 0);
      const sixPct = s.six_master_coverage_percent !== undefined ? Number(s.six_master_coverage_percent) : 0;

      const k6Full = document.getElementById('kpiTbFullyClassified');
      if (k6Full) k6Full.textContent = fully6;
      const k6Sub = document.getElementById('kpiTbSixCoverageSub');
      if (k6Sub) k6Sub.textContent = `${sixPct}% full Six-Master coverage`;

      const k6Part = document.getElementById('kpiTbPartialClassified');
      if (k6Part) k6Part.textContent = partial6;

      const kSug = document.getElementById('kpiTbSuggested');
      if (kSug) kSug.textContent = suggestedCnt;

      const kAppr = document.getElementById('kpiTbApproved');
      if (kAppr) kAppr.textContent = Number(s.approved_accounts || 0);
      const kCcEx = document.getElementById('kpiTbCcExceptions');
      if (kCcEx) kCcEx.textContent = Number(s.cost_center_allocation_exceptions || 0);

      const inactRefCnt = Number(s.inactive_reference_accounts || 0);
      const inactBanner = document.getElementById('tbInactiveRefBanner');
      const inactText = document.getElementById('tbInactiveRefText');
      if (inactBanner && inactText) {
        if (inactRefCnt > 0) {
          inactText.textContent = `Warning: ${inactRefCnt} Trial Balance account mapping(s) currently reference an Inactive Global Master. Historical audit records remain preserved — please review and assign an active replacement.`;
          inactBanner.style.display = 'flex';
        } else {
          inactBanner.style.display = 'none';
        }
      }

      const fill = document.getElementById('tbProgressFill');
      if (fill) fill.style.width = `${Math.min(100, Math.max(0, pct))}%`;
      const lbl = document.getElementById('tbProgressLabel');
      if (lbl) lbl.textContent = `${pct}% (${mapped} of ${total} operational accounts fully mapped · 6-Master Full: ${fully6}/${total} (${sixPct}%) · ${pending} pending · ${exceptions} unmapped/partial)`;
    }

    /* ============================================================
       CHECKBOX SELECTION & BULK MAPPING
       ============================================================ */
    toggleRowSelection(tbId, checked) {
      if (checked) this.selectedRowIds.add(Number(tbId));
      else this.selectedRowIds.delete(Number(tbId));
      this.updateBulkButtonState();
    }

    toggleSelectAll(checked) {
      const filtered = this.getFilteredAccounts();
      const startIndex = (this.currentPage - 1) * this.perPage;
      const pageAccounts = filtered.slice(startIndex, startIndex + this.perPage);
      pageAccounts.forEach(acc => {
        if (!acc.is_header && !acc.is_conso) {
          if (checked) this.selectedRowIds.add(Number(acc.tb_id));
          else this.selectedRowIds.delete(Number(acc.tb_id));
        }
      });
      this.updateBulkButtonState();
      this.renderDesk();
    }

    selectUnmappedAccounts() {
      const filtered = this.getFilteredAccounts();
      let added = 0;
      filtered.forEach(acc => {
        if (!acc.is_header && !acc.is_conso && (acc.status === 'Unmapped' || acc.status === 'Partially Mapped')) {
          this.selectedRowIds.add(Number(acc.tb_id));
          added++;
        }
      });
      this.updateBulkButtonState();
      this.renderDesk();
      this.showToast(added > 0 ? `Selected ${added} unmapped/partial account(s). Click Bulk Map to classify.` : 'No unmapped accounts in current view.', added > 0 ? 'info' : 'warning');
    }

    updateBulkButtonState() {
      const count = this.selectedRowIds.size;
      const btn = document.getElementById('btnBulkMapOpen');
      const cntEl = document.getElementById('tbSelectedCount');
      if (cntEl) cntEl.textContent = count;
      if (btn) {
        btn.disabled = count === 0;
        btn.style.opacity = count === 0 ? '0.55' : '1';
      }
    }

    openBulkMapModal() {
      if (this.selectedRowIds.size === 0) return;
      this.populateBulkDropdowns();
      const selected = this.accounts.filter(a => this.selectedRowIds.has(Number(a.tb_id)));
      document.getElementById('bulkCountBadge').textContent = selected.length;
      document.getElementById('bulkSelectedPreview').innerHTML = selected
        .slice(0, 8)
        .map(a => `<span class="c360-split-chip">${this.esc(a.acc_code)} (${this.esc(a.plant_code)})</span>`)
        .join('') + (selected.length > 8 ? ` <span>+${selected.length - 8} more...</span>` : '');
      document.getElementById('bulkResultsBox').style.display = 'none';
      document.getElementById('bulkResultsBox').innerHTML = '';
      document.getElementById('bulkOverwriteChk').checked = false;
      document.getElementById('bulkMapModal').classList.add('open');
    }

    closeBulkMapModal() {
      document.getElementById('bulkMapModal').classList.remove('open');
    }

    populateBulkDropdowns() {
      const plSel = document.getElementById('bulkPlGroupSelect');
      if (plSel) {
        const cur = plSel.value;
        plSel.innerHTML = '<option value="">-- Optional / Leave Blank --</option>';
        (this.masterOptions.pl_groups || []).forEach(pg => {
          const opt = document.createElement('option');
          opt.value = pg.id || pg.pl_group_id;
          opt.textContent = `${pg.pl_group_code} — ${pg.pl_group_name}`;
          plSel.appendChild(opt);
        });
        if (cur) plSel.value = cur;
      }
      const natSel = document.getElementById('bulkNatureSelect');
      if (natSel) {
        const cur = natSel.value;
        natSel.innerHTML = '<option value="">-- Optional / Leave Blank for Balance Sheet --</option>';
        (this.masterOptions.nature_of_expenses || []).forEach(ne => {
          const opt = document.createElement('option');
          opt.value = ne.id || ne.expense_id;
          opt.textContent = `${ne.expense_code} — ${ne.nature_of_expense}`;
          natSel.appendChild(opt);
        });
        if (cur) natSel.value = cur;
      }
      const ccSel = document.getElementById('bulkCostCenterSelect');
      if (ccSel) {
        const cur = ccSel.value;
        ccSel.innerHTML = '<option value="">-- Optional Cost Center --</option>';
        (this.masterOptions.cost_centers || []).forEach(cc => {
          const opt = document.createElement('option');
          opt.value = cc.id || cc.cost_center_id;
          opt.textContent = `${cc.cc_code || cc.cost_center_code} — ${cc.cc_name || cc.cost_center_name}`;
          ccSel.appendChild(opt);
        });
        if (cur) ccSel.value = cur;
      }
      const misSel = document.getElementById('bulkMisSelect');
      if (misSel) {
        const cur = misSel.value;
        misSel.innerHTML = '<option value="">-- Leave Unchanged --</option>';
        (this.masterOptions.mis_groups || []).filter(m => m.is_selectable !== false).forEach(m => {
          const opt = document.createElement('option');
          opt.value = m.id;
          opt.textContent = `${'— '.repeat(Math.max(0, (Number(m.level) || 1) - 1))}${m.code} — ${m.name}`;
          misSel.appendChild(opt);
        });
        if (cur) misSel.value = cur;
      }
      const schSel = document.getElementById('bulkSch3Select');
      if (schSel) {
        const cur = schSel.value;
        schSel.innerHTML = '<option value="">-- Leave Unchanged --</option>';
        (this.masterOptions.schedule_iii_groups || []).filter(s => s.is_selectable !== false).forEach(s => {
          const opt = document.createElement('option');
          opt.value = s.id;
          opt.textContent = `${s.code} — ${s.name} (${s.schedule_type || ''})`;
          schSel.appendChild(opt);
        });
        if (cur) schSel.value = cur;
      }
      const cbSel = document.getElementById('bulkCbSelect');
      if (cbSel) {
        const cur = cbSel.value;
        cbSel.innerHTML = '<option value="">-- Leave Unchanged --</option>';
        (this.masterOptions.costing_basis || []).forEach(cb => {
          const opt = document.createElement('option');
          opt.value = cb.id;
          opt.textContent = `${cb.code} — ${cb.name} (${cb.cost_nature || ''})`;
          cbSel.appendChild(opt);
        });
        if (cur) cbSel.value = cur;
      }
    }

    async submitBulkMap() {
      if (this.isBulkSubmitting) return;
      const selected = this.accounts.filter(a => this.selectedRowIds.has(Number(a.tb_id)));
      const plId = document.getElementById('bulkPlGroupSelect').value;
      const expId = document.getElementById('bulkNatureSelect').value;
      const ccId = document.getElementById('bulkCostCenterSelect').value;
      const misId = document.getElementById('bulkMisSelect')?.value || '';
      const sch3Id = document.getElementById('bulkSch3Select')?.value || '';
      const cbId = document.getElementById('bulkCbSelect')?.value || '';
      const scope = document.getElementById('bulkScopeSelect').value || 'COMPANY';
      const notes = document.getElementById('bulkNotesInput').value.trim();
      const overwrite = document.getElementById('bulkOverwriteChk').checked;
      const partialMode = document.getElementById('bulkPartialModeChk')?.checked ?? false;

      if (!plId && !expId && !ccId && !misId && !sch3Id && !cbId) {
        alert('Please select at least one classification across the Six Masters.');
        return;
      }

      const confirmMsg = overwrite
        ? `Apply selected Six-Master classification(s) to ${selected.length} account(s) AND overwrite existing active mappings?`
        : `Apply selected Six-Master classification(s) to ${selected.length} account(s)? Existing mapped accounts will be preserved/skipped.`;
      if (!confirm(confirmMsg)) {
        return;
      }

      this.isBulkSubmitting = true;
      const btn = document.getElementById('btnRunBulkMap');
      btn.disabled = true;
      btn.textContent = 'Applying...';
      try {
        const template = {
          mapping_scope: scope,
          partial_update: Boolean(partialMode),
          notes: notes
        };
        if (plId) template.pl_group_id = parseInt(plId, 10);
        if (expId) template.expense_id = parseInt(expId, 10);
        if (misId) template.mis_master_id = parseInt(misId, 10);
        if (sch3Id) template.schedule_iii_group_id = parseInt(sch3Id, 10);
        if (cbId) template.costing_basis_id = parseInt(cbId, 10);
        if (ccId || !partialMode) {
          template.allocations = [{
            pl_group_id: plId ? parseInt(plId, 10) : null,
            expense_id: expId ? parseInt(expId, 10) : null,
            cost_center_id: ccId ? parseInt(ccId, 10) : null,
            mis_master_id: misId ? parseInt(misId, 10) : null,
            schedule_iii_group_id: sch3Id ? parseInt(sch3Id, 10) : null,
            costing_basis_id: cbId ? parseInt(cbId, 10) : null,
            allocation_ratio: 1.0,
            allocation_percentage: 100.0
          }];
        }

        const payload = {
          items: selected.map(a => ({
            acc_code: a.acc_code,
            plant_code: a.plant_code,
            tb_id: a.tb_id,
            period_id: a.period_id,
            period_code: a.period_code,
            mapping_scope: scope
          })),
          template: template,
          overwrite_existing: overwrite
        };

        const resp = await fetch(`${this.apiUrl}?action=bulk_map`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const res = await this.parseJsonResponse(resp);
        const box = document.getElementById('bulkResultsBox');
        box.style.display = 'block';

        if (!resp.ok && res.success === false && !Array.isArray(res.results)) {
          box.innerHTML = `<div style="color:#DC2626; font-weight:700;">${this.esc(res.message || 'Bulk mapping validation failed')}</div>`;
          this.showToast(res.message || 'Bulk mapping validation failed', 'error');
          return;
        }

        box.innerHTML = `<div style="font-weight:700; margin-bottom:0.4rem;">${this.esc(res.message || '')}</div>` +
          (res.results || []).map(r => `
            <div style="display:flex; justify-content:space-between; padding:0.2rem 0; border-bottom:1px solid #F1F5F9;">
              <span><strong>${this.esc(r.acc_code)}</strong> (${this.esc(r.status)})</span>
              <span style="color:#64748B;">${this.esc(r.message)}</span>
            </div>
          `).join('');

        if (Number(res.success_count || 0) > 0) {
          this.showToast(res.message || `Bulk mapped ${res.success_count} account(s).`, 'success');
          this.selectedRowIds.clear();
          this.updateBulkButtonState();
          await this.loadMappingDesk();
        } else {
          this.showToast(res.message || 'No accounts updated.', 'warning');
        }
      } catch (err) {
        alert('Bulk mapping failed: ' + err.message);
      } finally {
        this.isBulkSubmitting = false;
        btn.disabled = false;
        btn.textContent = 'Apply Bulk Mapping';
      }
    }

    /* ============================================================
       ACCOUNT MAPPING MODAL, ACTION=GET & 1:MANY VALIDATION
       ============================================================ */
    clearFieldHighlights() {
      ['mapSectionPlGroup', 'mapSectionNature', 'mapSectionCostCenter', 'mapSectionMis', 'mapSectionSch3', 'mapSectionCb'].forEach(id => {
        const el = document.getElementById(id);
        if (el && el.style) el.style.outline = '';
      });
    }

    showModalError(msg, field = null) {
      this.clearFieldHighlights();
      const box = document.getElementById('mapModalErrorBanner');
      if (box) {
        box.textContent = msg;
        box.style.display = 'block';
      }
      const fieldSectionMap = {
        pl_group_id: 'mapSectionPlGroup',
        expense_id: 'mapSectionNature',
        allocations: 'mapSectionCostCenter',
        mis_master_id: 'mapSectionMis',
        schedule_iii_group_id: 'mapSectionSch3',
        costing_basis_id: 'mapSectionCb'
      };
      const secId = field ? fieldSectionMap[field] : null;
      if (secId) {
        const sec = document.getElementById(secId);
        if (sec && sec.style) sec.style.outline = '2px solid #DC2626';
      }
    }

    hideModalError() {
      this.clearFieldHighlights();
      const box = document.getElementById('mapModalErrorBanner');
      if (box) {
        box.textContent = '';
        box.style.display = 'none';
      }
    }

    clearMasterSelection(masterKey) {
      const idMap = {
        pl_group: 'mapPlGroupSelect',
        nature_of_expense: 'mapNatureSelect',
        mis_group: 'mapMisSelect',
        schedule_iii: 'mapSch3Select',
        costing_basis: 'mapCbSelect'
      };
      const sel = document.getElementById(idMap[masterKey]);
      if (sel) {
        sel.value = '';
        if (masterKey === 'costing_basis') this.onCostingBasisChanged();
        this.onMappingFieldChanged();
      }
    }

    renderInactiveWarningsInModal(acc) {
      const warnBox = document.getElementById('mapInactiveWarningBanner');
      const warns = Array.isArray(acc?.inactive_master_warnings) ? acc.inactive_master_warnings : [];
      if (warnBox) {
        if (warns.length > 0) {
          warnBox.textContent = 'Inactive Master Warning: ' + warns.map(w => `${w.label} '${w.code} — ${w.name}' (${w.status})`).join('; ') + '. Please select an active master before saving.';
          warnBox.style.display = 'block';
        } else {
          warnBox.textContent = '';
          warnBox.style.display = 'none';
        }
      }

      const injectInactiveOpt = (selectId, curId, code, name, isInactive) => {
        if (!curId || !isInactive) return;
        const sel = document.getElementById(selectId);
        if (!sel) return;
        if ([...sel.options].some(o => String(o.value) === String(curId))) return;
        const opt = document.createElement('option');
        opt.value = String(curId);
        opt.textContent = `[INACTIVE] ${code || ('#' + curId)} — ${name || 'Deactivated Master'}`;
        opt.disabled = true;
        sel.appendChild(opt);
        sel.value = String(curId);
      };
      const warnFields = new Set(warns.map(w => w.field));
      injectInactiveOpt('mapPlGroupSelect', acc?.pl_group_id, acc?.pl_group_code, acc?.pl_group_name, warnFields.has('pl_group'));
      injectInactiveOpt('mapNatureSelect', acc?.nature_of_expense_id, acc?.expense_code, acc?.nature_of_expense, warnFields.has('nature_of_expense'));
      injectInactiveOpt('mapMisSelect', acc?.mis_master_id, acc?.mis_code, acc?.mis_name, warnFields.has('mis_group'));
      injectInactiveOpt('mapSch3Select', acc?.schedule_iii_group_id, acc?.schedule_iii_code, acc?.schedule_iii_name, warnFields.has('schedule_iii'));
      injectInactiveOpt('mapCbSelect', acc?.costing_basis_id, acc?.costing_basis_code, acc?.costing_basis_name, warnFields.has('costing_basis'));
    }

    applyAllocationsToModal(allocs, acc) {
      const ccAllocs = (allocs || []).filter(al => al.cost_center_id);
      if (ccAllocs.length > 0) {
        this.currentAllocations = ccAllocs.map(al => ({
          cost_center_id: String(al.cost_center_id),
          percentage: Number(al.allocation_percentage || (Number(al.allocation_ratio) * 100)).toFixed(2)
        }));
      } else if (acc && acc.requires_cost_center) {
        const firstCc = this.masterOptions.cost_centers[0]?.id || this.masterOptions.cost_centers[0]?.cost_center_id || '';
        this.currentAllocations = [{ cost_center_id: String(firstCc), percentage: '100.00' }];
      } else {
        this.currentAllocations = [{ cost_center_id: '', percentage: '100.00' }];
      }
      this.renderAllocationRows();
    }

    openMapModal(tbId, prefillSuggestion = null) {
      const acc = this.accounts.find(a => Number(a.tb_id) === Number(tbId));
      if (!acc) return;
      this.activeAccount = acc;
      this.activeScopeDetails = null;
      this.modalDirty = Boolean(prefillSuggestion);
      this.hideModalError();

      document.getElementById('mapModalTitle').textContent = `Map GL Account (Six Masters): ${acc.acc_code}`;
      document.getElementById('modalCategoryBadge').textContent = acc.account_category || 'Ledger';
      const sixStBadge = document.getElementById('modalSixStatusBadge');
      if (sixStBadge) sixStBadge.textContent = acc.six_master_status || acc.status || 'Unmapped';
      document.getElementById('modalAccDisplay').textContent = `${acc.acc_code} — ${acc.description || ''}`;
      document.getElementById('modalMetaDisplay').textContent =
        `Plant: ${acc.plant_code} | Opening: ${this.formatINR(acc.opening_balance)} | Debit: ${this.formatINR(acc.transacted_debit)} | Credit: ${this.formatINR(acc.transacted_credit)} | Closing: ${this.formatINR(acc.closing_balance)} | Period: ${acc.period_code || 'Active'}`;

      const hintEl = document.getElementById('modalClassificationHint');
      const natLabel = document.getElementById('mapNatureLabel');
      const ccLabel = document.getElementById('mapCcLabel');
      if (!acc.requires_expense_nature && !acc.requires_cost_center) {
        if (hintEl) hintEl.textContent = `${acc.account_category} — Focus on Schedule III (${acc.expected_schedule_type || 'Balance Sheet'}). Expense Nature & Costing Basis are optional/non-applicable.`;
        if (natLabel) natLabel.textContent = '2. Nature of Expense (Optional):';
        if (ccLabel) ccLabel.textContent = '3. Cost Center Allocations (Optional for BS / Revenue):';
      } else {
        if (hintEl) hintEl.textContent = `${acc.account_category} — Classify P&L, Nature of Expense, Cost Centre (100%), MIS, Schedule III (${acc.expected_schedule_type || 'P&L'}), and Costing Basis.`;
        if (natLabel) natLabel.textContent = '2. Nature of Expense (Required):';
        if (ccLabel) ccLabel.textContent = '3. Cost Center Split Allocations (1:Many, 100% Required):';
      }

      this.masterSelectFilters = { pl: '', noe: '', mis: '', sch3: '', cb: '' };
      ['mapPlSearchInput', 'mapNatureSearchInput', 'mapMisSearchInput', 'mapSch3SearchInput', 'mapCbSearchInput'].forEach(fid => {
        const fel = document.getElementById(fid);
        if (fel) fel.value = '';
      });
      const schTypeSel = document.getElementById('mapSch3TypeFilter');
      if (schTypeSel) {
        schTypeSel.value = acc.expected_schedule_type || 'ALL';
      }

      const plantAllowed = acc.plant_code && acc.plant_code !== 'DEFAULT' && !acc.is_conso;
      const scopePlantRadio = document.getElementById('mapScopePlant');
      const scopeCompRadio = document.getElementById('mapScopeCompany');
      const scopePlantText = document.getElementById('mapScopePlantText');
      if (scopePlantText) scopePlantText.innerHTML = `<strong>Plant Override</strong> (Plant ${this.esc(acc.plant_code)} only)`;
      if (scopePlantRadio) scopePlantRadio.disabled = !plantAllowed;

      const desiredScope = prefillSuggestion
        ? prefillSuggestion.mapping_scope
        : acc.mapping_scope;
      if ((desiredScope === 'Plant Override' || desiredScope === 'PLANT') && plantAllowed) {
        if (scopePlantRadio) scopePlantRadio.checked = true;
      } else {
        if (scopeCompRadio) scopeCompRadio.checked = true;
      }

      this.populateDropdowns();

      if (prefillSuggestion && Array.isArray(prefillSuggestion.allocations)) {
        const first = prefillSuggestion.allocations[0] || {};
        document.getElementById('mapPlGroupSelect').value = first.pl_group_id || '';
        document.getElementById('mapNatureSelect').value = first.expense_id || '';
        if (document.getElementById('mapMisSelect')) document.getElementById('mapMisSelect').value = first.mis_master_id || '';
        if (document.getElementById('mapSch3Select')) document.getElementById('mapSch3Select').value = first.schedule_iii_group_id || '';
        if (document.getElementById('mapCbSelect')) document.getElementById('mapCbSelect').value = first.costing_basis_id || '';
        document.getElementById('mapNotesInput').value = prefillSuggestion.match_reason || '';
        document.getElementById('mapStatusSelect').value = 'Mapped';
        this.renderSuggestionHints(prefillSuggestion.master_suggestions || null);
        this.applyAllocationsToModal(prefillSuggestion.allocations, acc);
      } else {
        document.getElementById('mapNotesInput').value = acc.notes || '';
        const firstStatus = (acc.allocations && acc.allocations[0]?.mapping_status) || 'Mapped';
        document.getElementById('mapStatusSelect').value = (firstStatus === 'Pending') ? 'Pending' : 'Mapped';
        document.getElementById('mapPlGroupSelect').value = acc.pl_group_id || '';
        document.getElementById('mapNatureSelect').value = acc.nature_of_expense_id || '';
        if (document.getElementById('mapMisSelect')) document.getElementById('mapMisSelect').value = acc.mis_master_id || '';
        if (document.getElementById('mapSch3Select')) document.getElementById('mapSch3Select').value = acc.schedule_iii_group_id || '';
        if (document.getElementById('mapCbSelect')) document.getElementById('mapCbSelect').value = acc.costing_basis_id || '';
        this.renderInactiveWarningsInModal(acc);
        this.renderSuggestionHints(null);
        this.applyAllocationsToModal(acc.allocations || [], acc);
        this.fetchAccountMappingContext(acc);
      }
      this.onCostingBasisChanged();

      document.getElementById('mapAccountModal').classList.add('open');
    }

    renderSuggestionHints(masterSugs) {
      const setHint = (id, s) => {
        const el = document.getElementById(id);
        if (!el) return;
        if (!s || !s.suggested_id) { el.textContent = ''; return; }
        el.innerHTML = `<span class="c360-badge c360-badge-cyan" style="font-size:0.66rem;">Suggested (${this.esc(s.confidence)} ${s.score}%)</span> ${this.esc(s.reason || '')}`;
      };
      if (!masterSugs) {
        ['mapPlSugHint', 'mapNoeSugHint', 'mapMisSugHint', 'mapSch3SugHint', 'mapCbSugHint'].forEach(id => setHint(id, null));
        return;
      }
      setHint('mapPlSugHint', masterSugs.pl_group);
      setHint('mapNoeSugHint', masterSugs.nature_of_expense);
      setHint('mapMisSugHint', masterSugs.mis_group);
      setHint('mapSch3SugHint', masterSugs.schedule_iii);
      setHint('mapCbSugHint', masterSugs.costing_basis);
    }

    async fetchAccountMappingContext(acc) {
      if (!acc || !acc.acc_code) return;
      try {
        const qs = this.buildPeriodQuery(new URLSearchParams({ action: 'get', acc_code: acc.acc_code }));
        if (acc.plant_code && acc.plant_code !== 'DEFAULT') {
          qs.set('plant', acc.plant_code);
        }
        const resp = await fetch(`${this.apiUrl}?${qs.toString()}`);
        const json = await this.parseJsonResponse(resp);
        if (json && json.success && this.activeAccount && this.activeAccount.acc_code === acc.acc_code) {
          this.activeScopeDetails = {
            company_default: json.company_default || [],
            plant_overrides: json.plant_overrides || {}
          };
        }
      } catch (_) { /* Non-fatal enrichment */ }
    }

    onMappingFieldChanged() {
      this.modalDirty = true;
      this.hideModalError();
    }

    closeMapModal(force = false) {
      if (!force && this.modalDirty && !confirm('Discard unsaved edits to this account mapping?')) {
        return;
      }
      this.modalDirty = false;
      this.hideModalError();
      document.getElementById('mapAccountModal').classList.remove('open');
      this.activeAccount = null;
      this.activeScopeDetails = null;
    }

    filterMasterSelect(key, term) {
      if (!this.masterSelectFilters) this.masterSelectFilters = {};
      this.masterSelectFilters[key] = String(term || '').trim().toLowerCase();
      if (key === 'pl') this.populatePlDropdown();
      else if (key === 'noe') this.populateNoeDropdown();
      else if (key === 'mis') this.populateMisDropdown();
      else if (key === 'sch3') this.populateSch3Dropdown();
      else if (key === 'cb') this.populateCbDropdown();
    }

    populateDropdowns() {
      this.populatePlDropdown();
      this.populateNoeDropdown();
      this.populateMisDropdown();
      this.populateSch3Dropdown();
      this.populateCbDropdown();
    }

    populatePlDropdown() {
      const plSelect = document.getElementById('mapPlGroupSelect');
      if (!plSelect) return;
      const curVal = plSelect.value;
      const q = (this.masterSelectFilters?.pl || '');
      plSelect.innerHTML = '<option value="">-- Select P&L Group --</option>';
      (this.masterOptions.pl_groups || []).filter(pg => !q || `${pg.pl_group_code} ${pg.pl_group_name}`.toLowerCase().includes(q)).forEach(pg => {
        const opt = document.createElement('option');
        opt.value = pg.id || pg.pl_group_id;
        opt.textContent = `${pg.pl_group_code} — ${pg.pl_group_name}`;
        plSelect.appendChild(opt);
      });
      if (curVal) plSelect.value = curVal;
    }

    populateNoeDropdown() {
      const natSelect = document.getElementById('mapNatureSelect');
      if (!natSelect) return;
      const curVal = natSelect.value;
      const q = (this.masterSelectFilters?.noe || '');
      natSelect.innerHTML = '<option value="">-- Select Nature of Expense --</option>';
      (this.masterOptions.nature_of_expenses || []).filter(ne => !q || `${ne.expense_code} ${ne.nature_of_expense} ${ne.expense_category || ''}`.toLowerCase().includes(q)).forEach(ne => {
        const opt = document.createElement('option');
        opt.value = ne.id || ne.expense_id;
        opt.textContent = `${ne.expense_code} — ${ne.nature_of_expense} (${ne.expense_category || ''})`;
        natSelect.appendChild(opt);
      });
      if (curVal) natSelect.value = curVal;
    }

    populateMisDropdown() {
      const sel = document.getElementById('mapMisSelect');
      if (!sel) return;
      const curVal = sel.value;
      const q = (this.masterSelectFilters?.mis || '');
      sel.innerHTML = '<option value="">-- Select Posting MIS Group --</option>';
      (this.masterOptions.mis_groups || []).filter(m => !q || `${m.code} ${m.name} ${m.hierarchy_path || ''}`.toLowerCase().includes(q)).forEach(m => {
        const opt = document.createElement('option');
        const indent = '— '.repeat(Math.max(0, (Number(m.level) || 1) - 1));
        const isPost = (m.is_selectable !== false) && !m.is_header && m.is_posting_allowed;
        opt.value = m.id;
        opt.textContent = `${indent}${m.code} — ${m.name}${isPost ? '' : ' [Header / Non-Posting]'}`;
        opt.disabled = !isPost;
        sel.appendChild(opt);
      });
      if (curVal) sel.value = curVal;
    }

    populateSch3Dropdown() {
      const sel = document.getElementById('mapSch3Select');
      if (!sel) return;
      const curVal = sel.value || (this.activeAccount?.schedule_iii_group_id ? String(this.activeAccount.schedule_iii_group_id) : '');
      const q = (this.masterSelectFilters?.sch3 || '');
      const typeFilter = document.getElementById('mapSch3TypeFilter')?.value || 'ALL';
      sel.innerHTML = '<option value="">-- Select Schedule III Group --</option>';
      (this.masterOptions.schedule_iii_groups || []).filter(s => {
        if (typeFilter !== 'ALL' && String(s.schedule_type || '').toLowerCase() !== typeFilter.toLowerCase()) return false;
        if (q && !`${s.code} ${s.name} ${s.schedule_type || ''} ${s.schedule_division || ''}`.toLowerCase().includes(q)) return false;
        return true;
      }).forEach(s => {
        const opt = document.createElement('option');
        const indent = '— '.repeat(Math.max(0, (Number(s.level) || 1) - 1));
        const isPost = (s.is_selectable !== false) && !s.is_header && s.is_posting_allowed;
        opt.value = s.id;
        opt.textContent = `${indent}${s.code} — ${s.name} [${s.schedule_division || s.schedule_type || ''}]${isPost ? '' : ' (Header)'}`;
        opt.disabled = !isPost;
        sel.appendChild(opt);
      });
      if (curVal) sel.value = curVal;
    }

    populateCbDropdown() {
      const sel = document.getElementById('mapCbSelect');
      if (!sel) return;
      const curVal = sel.value;
      const q = (this.masterSelectFilters?.cb || '');
      sel.innerHTML = '<option value="">-- Select Costing Basis --</option>';
      (this.masterOptions.costing_basis || []).filter(cb => !q || `${cb.code} ${cb.name} ${cb.cost_nature || ''} ${cb.functional_area || ''}`.toLowerCase().includes(q)).forEach(cb => {
        const opt = document.createElement('option');
        const indent = '— '.repeat(Math.max(0, (Number(cb.level) || 1) - 1));
        opt.value = cb.id;
        opt.textContent = `${indent}${cb.code} — ${cb.name} (${cb.cost_nature || ''})`;
        sel.appendChild(opt);
      });
      if (curVal) sel.value = curVal;
    }

    onCostingBasisChanged() {
      const sel = document.getElementById('mapCbSelect');
      const panel = document.getElementById('cbAttributesPanel');
      if (!sel || !panel) return;
      const cbId = sel.value;
      const cb = (this.masterOptions.costing_basis || []).find(c => String(c.id) === String(cbId));
      if (!cb) {
        panel.textContent = 'Select a Costing Basis to view Cost Nature, Behaviour, Functional Area, and Product Cost rules.';
        return;
      }
      panel.innerHTML = `
        <div style="display:flex; gap:0.45rem; flex-wrap:wrap; line-height:1.45;">
          <span><strong>Nature:</strong> ${this.esc(cb.cost_nature)}</span> ·
          <span><strong>Element:</strong> ${this.esc(cb.cost_element)}</span> ·
          <span><strong>Behaviour:</strong> ${this.esc(cb.cost_behavior)}</span> ·
          <span><strong>Area:</strong> ${this.esc(cb.functional_area)}</span> ·
          <span><strong>Alloc Req:</strong> ${cb.allocation_required ? `Yes (${this.esc(cb.allocation_method)})` : 'No'}</span> ·
          <span><strong>Prod Cost:</strong> ${cb.include_in_product_cost ? 'Yes' : 'No'}</span> ·
          <span><strong>Cost Sheet:</strong> ${cb.include_in_cost_sheet ? 'Yes' : 'No'}</span>
        </div>
      `;
    }

    renderAllocationRows() {
      const container = document.getElementById('allocRowsContainer');
      if (!container) return;
      container.innerHTML = '';

      this.currentAllocations.forEach((alloc, idx) => {
        const rowDiv = document.createElement('div');
        rowDiv.className = 'c360-alloc-row';

        const select = document.createElement('select');
        select.className = 'c360-mapping-select';
        select.style.flex = '2';
        select.innerHTML = '<option value="">-- Select Cost Center --</option>';
        (this.masterOptions.cost_centers || []).forEach(cc => {
          const opt = document.createElement('option');
          const ccId = String(cc.id || cc.cost_center_id);
          const ccCode = cc.cc_code || cc.cost_center_code;
          const ccName = cc.cc_name || cc.cost_center_name;
          opt.value = ccId;
          opt.textContent = `${ccCode} — ${ccName}`;
          if (ccId === String(alloc.cost_center_id)) opt.selected = true;
          select.appendChild(opt);
        });
        select.onchange = (e) => {
          this.currentAllocations[idx].cost_center_id = e.target.value;
          this.onMappingFieldChanged();
          this.updateAllocationSum();
        };

        const pctInput = document.createElement('input');
        pctInput.type = 'number';
        pctInput.step = '0.01';
        pctInput.min = '0.01';
        pctInput.max = '100';
        pctInput.className = 'c360-search-input';
        pctInput.style.flex = '1';
        pctInput.style.textAlign = 'right';
        pctInput.value = alloc.percentage;
        pctInput.placeholder = '100.00';
        pctInput.oninput = (e) => {
          this.currentAllocations[idx].percentage = e.target.value;
          this.onMappingFieldChanged();
          this.updateAllocationSum();
        };

        const pctLabel = document.createElement('span');
        pctLabel.textContent = '%';
        pctLabel.style.fontWeight = '700';
        pctLabel.style.color = '#64748B';

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'c360-action-icon-btn btn-delete';
        delBtn.innerHTML = '&#10006;';
        delBtn.title = 'Remove Split';
        if (this.currentAllocations.length <= 1) {
          delBtn.style.visibility = 'hidden';
        } else {
          delBtn.onclick = () => this.removeAllocRow(idx);
        }

        rowDiv.appendChild(select);
        rowDiv.appendChild(pctInput);
        rowDiv.appendChild(pctLabel);
        rowDiv.appendChild(delBtn);
        container.appendChild(rowDiv);
      });

      this.updateAllocationSum();
    }

    addAllocRow() {
      let currentTotal = 0;
      this.currentAllocations.forEach(a => currentTotal += Number(a.percentage || 0));
      const remaining = Math.max(0, 100 - currentTotal);
      const used = new Set(this.currentAllocations.map(a => String(a.cost_center_id)));
      const nextCc = (this.masterOptions.cost_centers || []).find(c => !used.has(String(c.id || c.cost_center_id)));
      this.currentAllocations.push({
        cost_center_id: nextCc ? String(nextCc.id || nextCc.cost_center_id) : '',
        percentage: remaining > 0 ? remaining.toFixed(2) : '0.00'
      });
      this.onMappingFieldChanged();
      this.renderAllocationRows();
    }

    removeAllocRow(idx) {
      if (this.currentAllocations.length <= 1) return;
      this.currentAllocations.splice(idx, 1);
      this.onMappingFieldChanged();
      this.renderAllocationRows();
    }

    updateAllocationSum() {
      const activeSplits = this.currentAllocations.filter(a => a.cost_center_id);
      const needsSum = (this.activeAccount && this.activeAccount.requires_cost_center) || activeSplits.length > 0;
      let sum = 0;
      this.currentAllocations.forEach(a => {
        if (!needsSum || a.cost_center_id || this.currentAllocations.length > 1) {
          sum += Number(a.percentage || 0);
        }
      });

      const sumRounded = Math.round(sum * 100) / 100;
      const sumValEl = document.getElementById('allocSumVal');
      if (sumValEl) {
        if (!needsSum && activeSplits.length === 0) {
          sumValEl.textContent = 'Optional';
          sumValEl.style.color = '#64748B';
        } else {
          sumValEl.textContent = sumRounded.toFixed(2) + '%';
          sumValEl.style.color = Math.abs(sumRounded - 100.0) < 0.01 ? '#059669' : '#DC2626';
        }
      }
    }

    buildValidatedPayloadAllocations(plGroupId, natureId, notes) {
      const activeRows = this.currentAllocations.filter(a => a.cost_center_id);
      if (this.activeAccount && this.activeAccount.requires_cost_center && activeRows.length === 0) {
        throw new Error('Please select at least one Cost Center.');
      }

      if (activeRows.length > 0) {
        let sum = 0;
        const seenCc = new Set();
        const formatted = [];
        for (const al of this.currentAllocations) {
          if (!al.cost_center_id) {
            throw new Error('Please select a Cost Center for every split row.');
          }
          if (seenCc.has(String(al.cost_center_id))) {
            throw new Error('Duplicate Cost Center selected. Each split row must use a distinct Cost Center.');
          }
          seenCc.add(String(al.cost_center_id));

          const pct = parseFloat(al.percentage);
          if (isNaN(pct) || pct <= 0) {
            throw new Error('Every Cost Center split percentage must be greater than 0%. Zero and negative percentages are not allowed.');
          }
          sum += pct;
          formatted.push({
            pl_group_id: plGroupId ? parseInt(plGroupId, 10) : null,
            cost_center_id: parseInt(al.cost_center_id, 10),
            expense_id: natureId ? parseInt(natureId, 10) : null,
            allocation_ratio: (pct / 100).toFixed(4),
            allocation_percentage: pct.toFixed(2),
            notes: notes
          });
        }
        if (Math.abs(sum - 100.0) > 0.01) {
          throw new Error(`Allocation split sum must equal exactly 100.00%. Current total is ${sum.toFixed(2)}%`);
        }
        return formatted;
      }

      const misId = document.getElementById('mapMisSelect')?.value || '';
      const sch3Id = document.getElementById('mapSch3Select')?.value || '';
      const cbId = document.getElementById('mapCbSelect')?.value || '';
      if (!plGroupId && !natureId && !misId && !sch3Id && !cbId) {
        throw new Error('Select at least one classification across the Six Masters before saving.');
      }
      return [{
        pl_group_id: plGroupId ? parseInt(plGroupId, 10) : null,
        cost_center_id: null,
        expense_id: natureId ? parseInt(natureId, 10) : null,
        mis_master_id: misId ? parseInt(misId, 10) : null,
        schedule_iii_group_id: sch3Id ? parseInt(sch3Id, 10) : null,
        costing_basis_id: cbId ? parseInt(cbId, 10) : null,
        allocation_ratio: '1.0000',
        allocation_percentage: '100.00',
        notes: notes
      }];
    }

    async validateSplitsViaApi(silentSuccess = false) {
      this.hideModalError();
      const plGroupId = document.getElementById('mapPlGroupSelect')?.value || '';
      const natureId = document.getElementById('mapNatureSelect')?.value || '';
      const notes = document.getElementById('mapNotesInput')?.value.trim() || '';

      const rawAllocs = this.currentAllocations
        .filter(a => a.cost_center_id || a.percentage !== '')
        .map(a => ({
          pl_group_id: plGroupId ? parseInt(plGroupId, 10) : null,
          cost_center_id: a.cost_center_id ? parseInt(a.cost_center_id, 10) : null,
          expense_id: natureId ? parseInt(natureId, 10) : null,
          allocation_percentage: Number(a.percentage || 0),
          notes: notes
        }));

      try {
        const resp = await fetch(`${this.apiUrl}?action=validate_allocations`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            pl_group_id: plGroupId ? parseInt(plGroupId, 10) : null,
            expense_id: natureId ? parseInt(natureId, 10) : null,
            allocations: rawAllocs
          })
        });
        const res = await this.parseJsonResponse(resp);
        if (!resp.ok || res.success === false) {
          const msg = res.message || `Allocation validation failed (HTTP ${resp.status}).`;
          this.showModalError(msg);
          alert(msg);
          return false;
        }
        if (!silentSuccess) {
          this.showToast(`Allocation splits validated (${Number(res.total_percentage ?? 100).toFixed(2)}%).`, 'success');
        }
        return true;
      } catch (err) {
        const msg = err.message || 'Unable to validate allocation splits.';
        this.showModalError(msg);
        alert(msg);
        return false;
      }
    }

    async saveSingleClassification(masterKey) {
      if (!this.activeAccount || this.isSavingMapping) return;
      this.hideModalError();

      const mappingScope = document.getElementById('mapScopePlant')?.checked ? 'PLANT' : 'COMPANY';
      const notes = document.getElementById('mapNotesInput')?.value.trim() || '';
      const payload = {
        acc_code: this.activeAccount.acc_code,
        tb_id: this.activeAccount.tb_id || null,
        period_id: this.activeAccount.period_id || null,
        period_code: this.activeAccount.period_code || '',
        mapping_scope: mappingScope,
        location_code: mappingScope === 'PLANT' ? this.activeAccount.plant_code : '',
        partial_update: true,
        allow_overwrite: true,
        notes: notes
      };

      if (masterKey === 'pl_group') {
        const v = document.getElementById('mapPlGroupSelect')?.value || '';
        payload.pl_group_id = v ? parseInt(v, 10) : null;
      } else if (masterKey === 'nature_of_expense') {
        const v = document.getElementById('mapNatureSelect')?.value || '';
        payload.expense_id = v ? parseInt(v, 10) : null;
      } else if (masterKey === 'mis_group') {
        const v = document.getElementById('mapMisSelect')?.value || '';
        payload.mis_master_id = v ? parseInt(v, 10) : null;
      } else if (masterKey === 'schedule_iii') {
        const v = document.getElementById('mapSch3Select')?.value || '';
        payload.schedule_iii_group_id = v ? parseInt(v, 10) : null;
      } else if (masterKey === 'costing_basis') {
        const v = document.getElementById('mapCbSelect')?.value || '';
        payload.costing_basis_id = v ? parseInt(v, 10) : null;
      } else if (masterKey === 'cost_center') {
        try {
          payload.allocations = this.buildValidatedPayloadAllocations(
            this.activeAccount.pl_group_id || null,
            this.activeAccount.nature_of_expense_id || null,
            notes
          );
        } catch (ve) {
          this.showModalError(ve.message);
          alert(ve.message);
          return;
        }
      }

      this.isSavingMapping = true;
      try {
        const resp = await fetch(`${this.apiUrl}?action=map`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const res = await this.parseJsonResponse(resp);
        if (resp.ok && res.success === true) {
          this.modalDirty = false;
          this.showToast(`Updated ${masterKey.replace('_', ' ')} for ${this.activeAccount.acc_code} without touching other 5 masters.`, 'success');
          await this.loadMappingDesk();
          const refreshed = this.accounts.find(a => Number(a.tb_id) === Number(this.activeAccount?.tb_id));
          if (refreshed) {
            this.activeAccount = refreshed;
            const sixStBadge = document.getElementById('modalSixStatusBadge');
            if (sixStBadge) sixStBadge.textContent = refreshed.six_master_status || refreshed.status;
          }
        } else {
          const msg = res.message || `Failed to save ${masterKey}`;
          this.showModalError(msg, res.field || null);
          alert(msg);
        }
      } catch (err) {
        this.showModalError(err.message || 'Network error');
        alert(err.message || 'Network error');
      } finally {
        this.isSavingMapping = false;
      }
    }

    async saveMapping() {
      if (!this.activeAccount || this.isSavingMapping) return;
      this.hideModalError();

      const plGroupId = document.getElementById('mapPlGroupSelect').value;
      const natureId = document.getElementById('mapNatureSelect').value;
      const misId = document.getElementById('mapMisSelect')?.value || '';
      const sch3Id = document.getElementById('mapSch3Select')?.value || '';
      const cbId = document.getElementById('mapCbSelect')?.value || '';
      const notes = document.getElementById('mapNotesInput').value.trim();
      const mapStatus = document.getElementById('mapStatusSelect')?.value || 'Mapped';
      const mappingScope = document.getElementById('mapScopePlant')?.checked ? 'PLANT' : 'COMPANY';

      if (this.activeAccount.requires_pl_group && !plGroupId && !misId && !sch3Id && !cbId) {
        const msg = 'Please select a P&L Group.';
        this.showModalError(msg);
        alert(msg);
        return;
      }
      if (this.activeAccount.requires_expense_nature && !natureId && plGroupId) {
        // Keep existing requirement unless CMA is performing customer-master-only save on MIS/Sch3/CB
        const msg = 'Please select a Nature of Expense.';
        this.showModalError(msg);
        alert(msg);
        return;
      }

      let formattedAllocations;
      try {
        formattedAllocations = this.buildValidatedPayloadAllocations(plGroupId, natureId, notes).map(row => ({
          ...row,
          mis_master_id: misId ? parseInt(misId, 10) : null,
          schedule_iii_group_id: sch3Id ? parseInt(sch3Id, 10) : null,
          costing_basis_id: cbId ? parseInt(cbId, 10) : null
        }));
      } catch (ve) {
        this.showModalError(ve.message);
        alert(ve.message);
        return;
      }

      this.isSavingMapping = true;
      const saveBtn = document.getElementById('btnSaveMapping');
      saveBtn.disabled = true;
      saveBtn.textContent = 'Validating & Saving...';

      try {
        // Pre-validate Six-Master rules & Cost Center splits via Phase 1 action=validate_allocations API
        const hasCcOrCustMasters = formattedAllocations.some(a => a.cost_center_id !== null || a.mis_master_id || a.schedule_iii_group_id || a.costing_basis_id);
        if (hasCcOrCustMasters) {
          const valResp = await fetch(`${this.apiUrl}?action=validate_allocations`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              acc_code: this.activeAccount.acc_code,
              tb_id: this.activeAccount.tb_id || null,
              pl_group_id: plGroupId ? parseInt(plGroupId, 10) : null,
              expense_id: natureId ? parseInt(natureId, 10) : null,
              mis_master_id: misId ? parseInt(misId, 10) : null,
              schedule_iii_group_id: sch3Id ? parseInt(sch3Id, 10) : null,
              costing_basis_id: cbId ? parseInt(cbId, 10) : null,
              allocations: formattedAllocations
            })
          });
          const valRes = await this.parseJsonResponse(valResp);
          if (!valResp.ok || valRes.success === false) {
            const msg = valRes.message || 'Six-Master validation failed.';
            this.showModalError(msg, valRes.field || null);
            alert(msg);
            return;
          }
        }

        const payload = {
          acc_code: this.activeAccount.acc_code,
          tb_id: this.activeAccount.tb_id || null,
          period_id: this.activeAccount.period_id || null,
          period_code: this.activeAccount.period_code || '',
          mapping_scope: mappingScope,
          location_code: mappingScope === 'PLANT' ? this.activeAccount.plant_code : '',
          pl_group_id: plGroupId ? parseInt(plGroupId, 10) : null,
          expense_id: natureId ? parseInt(natureId, 10) : null,
          mis_master_id: misId ? parseInt(misId, 10) : null,
          schedule_iii_group_id: sch3Id ? parseInt(sch3Id, 10) : null,
          costing_basis_id: cbId ? parseInt(cbId, 10) : null,
          mapping_status: mapStatus,
          notes: notes,
          allocations: formattedAllocations
        };

        const resp = await fetch(`${this.apiUrl}?action=map`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const res = await this.parseJsonResponse(resp);

        if (resp.ok && (res.success === true || res.status === 'success')) {
          this.modalDirty = false;
          this.showToast(res.message || `Account ${this.activeAccount.acc_code} mapped successfully across Six Masters!`, 'success');
          this.closeMapModal(true);
          await this.loadMappingDesk();
        } else {
          const msg = res.message || `Mapping failed (HTTP ${resp.status})`;
          this.showModalError(msg, res.field || null);
          alert(msg);
        }
      } catch (err) {
        console.error('Error saving mapping:', err);
        const msg = err.message || 'Network error while saving mapping';
        this.showModalError(msg);
        alert(msg);
      } finally {
        this.isSavingMapping = false;
        saveBtn.disabled = false;
        saveBtn.textContent = 'Save Mapping';
      }
    }

    rejectMappingPrompt(tbId) {
      const reason = typeof window.prompt === 'function'
        ? window.prompt('Enter rejection / revision reason for CMA review:', 'Requires classification correction')
        : (typeof prompt === 'function' ? prompt('Enter rejection / revision reason for CMA review:', 'Requires classification correction') : 'Returned for revision');
      if (reason === null) return;
      return this.reviewMapping(tbId, 'reject', reason);
    }

    async reviewMapping(tbId, decision, reviewNote = '') {
      const acc = this.accounts.find(a => Number(a.tb_id) === Number(tbId));
      if (!acc) return;
      const isOverride = acc.mapping_scope === 'Plant Override';
      try {
        const resp = await fetch(`${this.apiUrl}?action=review`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            acc_code: acc.acc_code,
            location_code: isOverride ? acc.plant_code : '',
            decision: decision,
            review_note: reviewNote
          })
        });
        const res = await this.parseJsonResponse(resp);
        if (resp.ok && res.success) {
          this.showToast(res.message, 'success');
          await this.loadMappingDesk();
        } else {
          alert(res.message || 'Review update failed');
        }
      } catch (err) {
        alert('Error updating review status: ' + err.message);
      }
    }

    async unmapAccount(tbId) {
      const acc = this.accounts.find(a => Number(a.tb_id) === Number(tbId));
      if (!acc) return;
      const isOverride = acc.mapping_scope === 'Plant Override';
      const msg = isOverride
        ? `Revert Plant '${acc.plant_code}' override for '${acc.acc_code}' back to Company Default (or Unmapped)?`
        : `Remove Company Default mapping for GL account '${acc.acc_code}'?`;
      if (!confirm(msg)) return;

      try {
        const resp = await fetch(`${this.apiUrl}?action=unmap`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            acc_code: acc.acc_code,
            location_code: isOverride ? acc.plant_code : ''
          })
        });
        const res = await this.parseJsonResponse(resp);
        if (resp.ok && (res.success === true || res.status === 'success')) {
          this.showToast(res.message || `Account ${acc.acc_code} updated`, 'info');
          await this.loadMappingDesk();
        } else {
          alert(res.message || 'Unmap failed');
        }
      } catch (err) {
        console.error('Error unmapping account:', err);
      }
    }

    /* ============================================================
       AUTOMATIC MAPPING SUGGESTIONS (CONFIDENCE + ACCEPT / EDIT / REJECT)
       ============================================================ */
    getConfidenceBadgeMeta(conf) {
      switch (String(conf || 'Low')) {
        case 'High':
          return { cls: 'c360-badge-green', label: 'High' };
        case 'Medium':
          return { cls: 'c360-badge-cyan', label: 'Medium' };
        case 'Low':
          return { cls: 'c360-badge-amber', label: 'Low' };
        default:
          return { cls: 'c360-badge-purple', label: 'Unmapped' };
      }
    }

    async openAutoMapPreview() {
      this.showToast('Fetching high-confidence Global Master suggestions...', 'info');

      try {
        const qs = this.buildPeriodQuery(new URLSearchParams({ action: 'auto_map_suggestions', include_all: '1' }));
        if (this.plantFilter && this.plantFilter !== 'ALL' && this.plantFilter !== 'CONSO') {
          qs.set('plant', this.plantFilter);
        }

        const resp = await fetch(`${this.apiUrl}?${qs.toString()}`);
        const res = await this.parseJsonResponse(resp);
        if (!resp.ok || res.success === false) {
          throw new Error(res.message || 'Failed to load suggestions.');
        }

        const rawList = Array.isArray(res.suggestions) ? res.suggestions : [];
        let highApplied = 0;
        let otherCount = 0;

        rawList.forEach(s => {
          const isHigh = String(s.confidence || '').toLowerCase() === 'high' || Number(s.confidence_score || 0) >= 80;
          const firstAlloc = Array.isArray(s.allocations) && s.allocations.length > 0 ? s.allocations[0] : null;
          if (!isHigh || !firstAlloc) {
            otherCount++;
            return;
          }

          // Match row in loaded accounts (prefer tb_id, fallback to acc_code + plant_code)
          const acc = this.accounts.find(a =>
            (s.tb_id && Number(a.tb_id) === Number(s.tb_id)) ||
            (String(a.acc_code).toUpperCase() === String(s.acc_code || '').toUpperCase() &&
             (!s.plant_code || String(a.plant_code || '').toUpperCase() === String(s.plant_code || '').toUpperCase()))
          );
          if (!acc || acc.is_header || acc.is_conso) return;

          const tbId = Number(acc.tb_id);
          // Do not overwrite rows the user already edited or already mapped
          if (this.inlineEdits.has(tbId)) return;
          if (Array.isArray(acc.allocations) && acc.allocations.length > 0 && acc.status === 'Mapped') return;

          const entry = {
            tb_id: tbId,
            acc_code: acc.acc_code,
            location_code: acc.plant_code || '',
            mapping_scope: acc.plant_code ? 'PLANT' : 'COMPANY',
            period_id: this.periodFilter !== 'ALL' ? Number(this.periodFilter) : (acc.period_id || null),
            pl_group_id: firstAlloc.pl_group_id ? Number(firstAlloc.pl_group_id) : (acc.pl_group_id || null),
            expense_id: firstAlloc.expense_id ? Number(firstAlloc.expense_id) : (acc.expense_id || null),
            cost_center_id: firstAlloc.cost_center_id ? Number(firstAlloc.cost_center_id) : null,
            mis_master_id: firstAlloc.mis_master_id ? Number(firstAlloc.mis_master_id) : (acc.mis_master_id || null),
            schedule_iii_group_id: firstAlloc.schedule_iii_group_id ? Number(firstAlloc.schedule_iii_group_id) : (acc.schedule_iii_group_id || null),
            costing_basis_id: firstAlloc.costing_basis_id ? Number(firstAlloc.costing_basis_id) : (acc.costing_basis_id || null),
            is_manually_modified: false,
            _isAutoSuggested: true,
            suggestion_metadata: {
              confidence: s.confidence,
              source: s.suggestion_source || 'auto_suggest',
              reason: s.match_reason || ''
            }
          };

          const hasAnySuggestedId = entry.pl_group_id || entry.expense_id || entry.cost_center_id || entry.mis_master_id || entry.schedule_iii_group_id || entry.costing_basis_id;
          if (hasAnySuggestedId) {
            this.inlineEdits.set(tbId, entry);
            highApplied++;
          } else {
            otherCount++;
          }
        });

        this.renderDesk();
        if (highApplied > 0) {
          this.showToast(`Auto-mapped ${highApplied} high-confidence account(s) into the grid (${otherCount} left for manual selection). Edit any dropdown or click Save All.`, 'success');
        } else {
          this.showToast(`No new high-confidence matches found (${otherCount} account(s) available for manual selection from Global Masters).`, 'info');
        }
      } catch (err) {
        this.showToast(err.message || 'Failed to generate suggestions.', 'error');
      }
    }

    renderAutoMapSuggestions() {
      const body = document.getElementById('autoMapPreviewBody');
      const btn = document.getElementById('btnApplyAutoMap');
      if (!body) return;

      if (this.pendingSuggestions.length === 0) {
        if (btn) btn.style.display = 'none';
        body.innerHTML = `<div style="padding:1.5rem; text-align:center; color:#64748B;">All applicable Trial Balance accounts already have mappings or no unmapped accounts were found.</div>`;
        return;
      }

      const cs = this.lastConfidenceSummary || {
        High: this.pendingSuggestions.filter(s => s.confidence === 'High').length,
        Medium: this.pendingSuggestions.filter(s => s.confidence === 'Medium').length,
        Low: this.pendingSuggestions.filter(s => s.confidence === 'Low').length,
        Unmapped: this.pendingSuggestions.filter(s => !s.confidence || s.confidence === 'Unmapped').length
      };
      const acceptedCount = this.pendingSuggestions.filter(s => s._reviewDecision === 'Accepted').length;
      if (btn) {
        btn.style.display = 'inline-flex';
        btn.disabled = acceptedCount === 0;
        btn.textContent = `Save ${acceptedCount} Accepted Suggestion(s) (Pending Review)`;
      }

      body.innerHTML = `
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.75rem;">
          <div style="display:flex; gap:0.4rem; flex-wrap:wrap; font-size:0.76rem;">
            <span class="c360-badge c360-badge-green">High: ${cs.High || 0}</span>
            <span class="c360-badge c360-badge-cyan">Medium: ${cs.Medium || 0}</span>
            <span class="c360-badge c360-badge-amber">Low: ${cs.Low || 0}</span>
            <span class="c360-badge c360-badge-purple">Unmapped: ${cs.Unmapped || 0}</span>
          </div>
          <div style="font-size:0.76rem; color:#475569;">
            Review each suggestion: <strong>Accept</strong>, <strong>Edit</strong> in modal, or <strong>Reject</strong>. Existing mappings are never overwritten.
          </div>
        </div>
        <div style="max-height:420px; overflow:auto; border:1px solid #E2E8F0; border-radius:6px;">
          <table style="width:100%; border-collapse:collapse; font-size:0.78rem;">
            <thead style="background:#F8FAFC; position:sticky; top:0;">
              <tr style="border-bottom:2px solid #CBD5E1;">
                <th style="padding:0.45rem; text-align:left;">Account</th>
                <th style="padding:0.45rem; text-align:left;">Suggested P&amp;L / Nature</th>
                <th style="padding:0.45rem; text-align:left;">Suggested Cost Centre</th>
                <th style="padding:0.45rem; text-align:center;">Confidence</th>
                <th style="padding:0.45rem; text-align:left;">Mapping Reason</th>
                <th style="padding:0.45rem; text-align:center;">Review Status</th>
                <th style="padding:0.45rem; text-align:right;">Action</th>
              </tr>
            </thead>
            <tbody>
              ${this.pendingSuggestions.map((s, idx) => {
                const confMeta = this.getConfidenceBadgeMeta(s.confidence);
                const allocList = Array.isArray(s.allocations) ? s.allocations.filter(a => a.cost_center_id || a.cc_code) : [];
                const ccHtml = allocList.length > 0
                  ? allocList.map(a => `<span class="c360-split-chip">${this.esc(a.cc_code || a.cost_center_id)} (${Number(a.allocation_percentage || 100).toFixed(0)}%)</span>`).join('')
                  : '<span style="color:#94A3B8;">—</span>';
                const revCls = s._reviewDecision === 'Accepted'
                  ? 'c360-badge-green'
                  : (s._reviewDecision === 'Rejected' ? 'c360-badge-red' : 'c360-badge-amber');

                return `
                  <tr style="border-bottom:1px solid #EEF2F6; ${s._reviewDecision === 'Rejected' ? 'opacity:0.55;' : ''}">
                    <td style="padding:0.45rem;">
                      <strong>${this.esc(s.acc_code)}</strong> <span style="color:#64748B;">(${this.esc(s.plant_code)})</span>
                      <div style="color:#64748B;">${this.esc(s.account_description)}</div>
                      <div style="font-size:0.7rem; color:#0284C7;">${this.esc(s.mapping_scope || 'Company Default')}</div>
                    </td>
                    <td style="padding:0.45rem;">
                      <div style="font-weight:600;">${this.esc(s.pl_group_label || '—')}</div>
                      <div style="color:#64748B;">${this.esc(s.nature_label || '—')}</div>
                      <div style="font-size:0.7rem; color:#1E3A8A;">MIS: ${this.esc(s.mis_label || '—')}</div>
                      <div style="font-size:0.7rem; color:#312E81;">Sch III: ${this.esc(s.schedule_iii_label || '—')}</div>
                      <div style="font-size:0.7rem; color:#115E59;">Costing: ${this.esc(s.costing_basis_label || '—')}</div>
                    </td>
                    <td style="padding:0.45rem;">${ccHtml}</td>
                    <td style="padding:0.45rem; text-align:center;">
                      <span class="c360-badge ${confMeta.cls}">${this.esc(confMeta.label)}</span>
                    </td>
                    <td style="padding:0.45rem; max-width:210px; color:#334155;">
                      <div style="font-weight:600; font-size:0.73rem;">${this.esc(s.suggestion_source || '')}</div>
                      <div style="font-size:0.71rem; color:#64748B;">${this.esc(s.match_reason || '')}</div>
                    </td>
                    <td style="padding:0.45rem; text-align:center;">
                      <span class="c360-badge ${revCls}">${this.esc(s._reviewDecision)}</span>
                    </td>
                    <td style="padding:0.45rem; text-align:right; white-space:nowrap;">
                      ${s._canAccept ? `<button type="button" class="c360-btn-secondary" style="height:25px; padding:0 0.45rem; font-size:0.71rem; color:#059669;" onclick="tbDesk.setSuggestionDecision(${idx}, 'Accepted')">Accept</button>` : ''}
                      <button type="button" class="c360-btn-secondary" style="height:25px; padding:0 0.45rem; font-size:0.71rem;" onclick="tbDesk.editSuggestion(${idx})">Edit</button>
                      <button type="button" class="c360-btn-secondary" style="height:25px; padding:0 0.45rem; font-size:0.71rem; color:#DC2626;" onclick="tbDesk.setSuggestionDecision(${idx}, 'Rejected')">Reject</button>
                    </td>
                  </tr>
                `;
              }).join('')}
            </tbody>
          </table>
        </div>
      `;
    }

    setSuggestionDecision(idx, decision) {
      if (!this.pendingSuggestions[idx]) return;
      this.pendingSuggestions[idx]._reviewDecision = decision;
      this.renderAutoMapSuggestions();
    }

    editSuggestion(idx) {
      const sug = this.pendingSuggestions[idx];
      if (!sug) return;
      const target = this.accounts.find(a =>
        String(a.acc_code) === String(sug.acc_code) &&
        (!sug.plant_code || String(a.plant_code) === String(sug.plant_code))
      ) || this.accounts.find(a => Number(a.tb_id) === Number(sug.tb_id));
      if (!target) {
        alert('Target Trial Balance row not found in active view.');
        return;
      }
      this.closeAutoMapModal();
      this.openMapModal(target.tb_id, sug);
    }

    closeAutoMapModal() {
      document.getElementById('autoMapPreviewModal').classList.remove('open');
    }

    async applyAutoMapSuggestions() {
      if (this.isApplyingAutoMap) return;
      const accepted = this.pendingSuggestions.filter(s => s._reviewDecision === 'Accepted' && s._canAccept);
      if (accepted.length === 0) {
        alert('Accept at least one High/Medium suggestion (or click Edit to manually classify Low/Unmapped accounts).');
        return;
      }
      if (!confirm(`Stage ${accepted.length} accepted suggestion(s) as Pending Review? Existing mapped accounts will not be overwritten.`)) {
        return;
      }

      this.isApplyingAutoMap = true;
      const btn = document.getElementById('btnApplyAutoMap');
      btn.disabled = true;
      btn.textContent = 'Saving...';
      try {
        const resp = await fetch(`${this.apiUrl}?action=auto_map`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            period_id: this.periodFilter,
            plant: this.plantFilter,
            selected_items: accepted.map(s => ({ acc_code: s.acc_code, plant_code: s.plant_code }))
          })
        });
        const res = await this.parseJsonResponse(resp);
        if (resp.ok && (res.success === true || res.status === 'success')) {
          this.showToast(res.message || `Staged ${res.auto_mapped || 0} suggestion(s)`, 'success');
          this.closeAutoMapModal();
          await this.loadMappingDesk();
        } else {
          alert(res.message || 'Auto-map failed');
        }
      } catch (err) {
        alert('Auto-map failed: ' + err.message);
      } finally {
        this.isApplyingAutoMap = false;
        btn.disabled = false;
        btn.textContent = 'Save Accepted Suggestions (Pending Review)';
      }
    }

    /* ============================================================
       ACTIVE SPLIT RULES MODAL (action=active_split_rules)
       ============================================================ */
    async openActiveSplitsModal() {
      const modal = document.getElementById('activeSplitsModal');
      const body = document.getElementById('activeSplitsBody');
      if (!modal || !body) return;
      body.innerHTML = '<div style="padding:1.5rem; text-align:center; color:#64748B;">Loading active Cost Centre split rules...</div>';
      modal.classList.add('open');

      try {
        const qs = this.buildPeriodQuery(new URLSearchParams({ action: 'active_split_rules' }));
        if (this.plantFilter && this.plantFilter !== 'ALL' && this.plantFilter !== 'CONSO') {
          qs.set('plant', this.plantFilter);
        }
        const resp = await fetch(`${this.apiUrl}?${qs.toString()}`);
        const res = await this.parseJsonResponse(resp);
        const rules = Array.isArray(res.rules) ? res.rules : [];
        if (rules.length === 0) {
          body.innerHTML = '<div style="padding:1.5rem; text-align:center; color:#94A3B8;">No active Cost Centre split rules configured in this scope.</div>';
          return;
        }
        body.innerHTML = `
          <div style="margin-bottom:0.65rem; font-size:0.8rem; color:#475569;">
            <strong>${res.total_rules || rules.length}</strong> active rule(s) · <strong>${res.multi_split_rules || 0}</strong> multi-Cost-Centre split(s)
          </div>
          <table style="width:100%; border-collapse:collapse; font-size:0.79rem;">
            <thead style="background:#F8FAFC;">
              <tr style="border-bottom:2px solid #CBD5E1;">
                <th style="padding:0.45rem; text-align:left;">Account</th>
                <th style="padding:0.45rem; text-align:left;">Scope</th>
                <th style="padding:0.45rem; text-align:left;">P&amp;L Group</th>
                <th style="padding:0.45rem; text-align:left;">Cost Centre Splits</th>
                <th style="padding:0.45rem; text-align:center;">Status</th>
              </tr>
            </thead>
            <tbody>
              ${rules.map(r => `
                <tr style="border-bottom:1px solid #EEF2F6;">
                  <td style="padding:0.45rem; font-family:monospace; font-weight:700;">${this.esc(r.acc_code)}</td>
                  <td style="padding:0.45rem;">${this.esc(r.mapping_scope)}${r.location_code ? ` (${this.esc(r.location_code)})` : ''}</td>
                  <td style="padding:0.45rem;">${this.esc(r.pl_group_name || r.pl_group_code || '—')}</td>
                  <td style="padding:0.45rem;">${(r.splits || []).map(sp => `<span class="c360-split-chip">${this.esc(sp.cc_code || sp.cost_center_id)} (${Number(sp.allocation_percentage || 0).toFixed(0)}%)</span>`).join('')}</td>
                  <td style="padding:0.45rem; text-align:center;">v${r.version || 1} · ${this.esc(r.mapping_status || 'Mapped')}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        `;
      } catch (err) {
        body.innerHTML = `<div style="padding:1.5rem; text-align:center; color:#DC2626;">${this.esc(err.message)}</div>`;
      }
    }

    closeActiveSplitsModal() {
      const m = document.getElementById('activeSplitsModal');
      if (m) m.classList.remove('open');
    }

    /* ============================================================
       CONSOLIDATED (CONSO) RECONCILIATION MODAL
       ============================================================ */
    openConsoModal() {
      const modal = document.getElementById('consoReconModal');
      const body = document.getElementById('consoReconBody');
      const cr = this.consoReconciliation || {};
      const mismatches = cr.mismatches_sample || [];
      body.innerHTML = `
        <div style="display:grid; grid-template-columns:repeat(3,1fr); gap:0.75rem; margin-bottom:1rem;">
          <div style="padding:0.75rem; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:6px;">
            <div style="font-size:0.72rem; color:#64748B;">SUM OF UPLOADED PLANTS</div>
            <div style="font-size:1.05rem; font-weight:800;">${this.formatINR(cr.sum_plants_closing)}</div>
          </div>
          <div style="padding:0.75rem; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:6px;">
            <div style="font-size:0.72rem; color:#64748B;">CONSO SHEET CLOSING</div>
            <div style="font-size:1.05rem; font-weight:800;">${this.formatINR(cr.conso_closing)}</div>
          </div>
          <div style="padding:0.75rem; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px;">
            <div style="font-size:0.72rem; color:#1E40AF;">CONSOLIDATION DIFF</div>
            <div style="font-size:1.05rem; font-weight:800;">${this.formatINR(cr.net_variance)}</div>
          </div>
        </div>
        <div style="font-size:0.8rem; color:#475569; margin-bottom:0.75rem;">
          Plants included: <strong>${this.esc((cr.plants_included || []).join(', '))}</strong> | Matched accounts: ${cr.matched_accounts || 0} | Differing accounts: ${cr.mismatch_count || 0}
        </div>
        ${mismatches.length === 0
          ? '<div style="padding:1rem; text-align:center; color:#059669; font-weight:600;">Plant balances reconcile cleanly with Conso.</div>'
          : `<table style="width:100%; border-collapse:collapse; font-size:0.79rem;">
              <thead style="background:#F8FAFC;">
                <tr style="border-bottom:2px solid #CBD5E1;">
                  <th style="padding:0.4rem; text-align:left;">Account</th>
                  <th style="padding:0.4rem; text-align:right;">Plants Sum</th>
                  <th style="padding:0.4rem; text-align:right;">Conso</th>
                  <th style="padding:0.4rem; text-align:right;">Variance</th>
                </tr>
              </thead>
              <tbody>
                ${mismatches.map(m => `
                  <tr style="border-bottom:1px solid #EEF2F6;">
                    <td style="padding:0.4rem;"><strong>${this.esc(m.acc_code)}</strong> — ${this.esc(m.description)}</td>
                    <td style="padding:0.4rem; text-align:right; font-family:monospace;">${this.formatINR(m.plants_sum)}</td>
                    <td style="padding:0.4rem; text-align:right; font-family:monospace;">${this.formatINR(m.conso_total)}</td>
                    <td style="padding:0.4rem; text-align:right; font-family:monospace; font-weight:700; color:#D97706;">${this.formatINR(m.variance)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>`}
      `;
      modal.classList.add('open');
    }

    closeConsoModal() {
      document.getElementById('consoReconModal').classList.remove('open');
    }

    /* ============================================================
       QUICK ADD GLOBAL MASTER
       ============================================================ */
    quickAddMaster(type) {
      this.quickAddType = type;
      const modal = document.getElementById('quickAddMasterModal');
      const title = document.getElementById('quickAddTitle');
      const extraGroup = document.getElementById('qaExtraGroup');
      const extraLabel = document.getElementById('qaExtraLabel');

      document.getElementById('qaCodeInput').value = '';
      document.getElementById('qaNameInput').value = '';
      document.getElementById('qaDescInput').value = '';
      document.getElementById('qaExtraInput').value = '';

      if (type === 'pl-group') {
        title.textContent = 'Quick Add Global P&L Group';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Display Order:';
        document.getElementById('qaExtraInput').value = '10';
      } else if (type === 'cost-center') {
        title.textContent = 'Quick Add Global Cost Center';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Department:';
      } else if (type === 'nature-of-expense') {
        title.textContent = 'Quick Add Global Nature of Expense';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Expense Category (e.g. Direct, Indirect, Factory Overhead):';
        document.getElementById('qaExtraInput').value = 'Direct';
      } else if (type === 'mis') {
        title.textContent = 'Quick Add Global MIS Group (Posting-Level)';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Group Category (Expense / Income / Asset / Liability):';
        document.getElementById('qaExtraInput').value = 'Expense';
      } else if (type === 'schedule-iii') {
        title.textContent = 'Quick Add Global Schedule III Group (Posting-Level)';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Statement Type (Balance Sheet / Profit and Loss):';
        document.getElementById('qaExtraInput').value = this.activeAccount?.expected_schedule_type || 'Profit and Loss';
      } else if (type === 'costing-basis') {
        title.textContent = 'Quick Add Global Costing Basis';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Cost Nature (Direct / Indirect / Non-Cost):';
        document.getElementById('qaExtraInput').value = 'Indirect';
      }

      modal.classList.add('open');
      document.getElementById('qaCodeInput').focus();
    }

    closeQuickAddModal() {
      document.getElementById('quickAddMasterModal').classList.remove('open');
      this.quickAddType = null;
    }

    async submitQuickAddMaster() {
      const type = this.quickAddType;
      const code = document.getElementById('qaCodeInput').value.trim();
      const name = document.getElementById('qaNameInput').value.trim();
      const desc = document.getElementById('qaDescInput').value.trim();
      const extra = document.getElementById('qaExtraInput').value.trim();

      if (!code || !name) {
        alert('Code and Name are required.');
        return;
      }

      let endpointUrl = '';
      const payload = { status: 'Active' };

      if (type === 'pl-group') {
        endpointUrl = `${this.mastersApiUrl}?module=pl-groups&action=create`;
        payload.pl_group_code = code.toUpperCase();
        payload.pl_group_name = name;
        payload.description = desc;
        payload.display_order = parseInt(extra, 10) || 10;
      } else if (type === 'cost-center') {
        endpointUrl = `${this.mastersApiUrl}?module=cost-centers&action=create`;
        payload.cost_center_code = code.toUpperCase();
        payload.cost_center_name = name;
        payload.description = desc;
        payload.department = extra;
      } else if (type === 'nature-of-expense') {
        endpointUrl = `${this.mastersApiUrl}?module=nature-of-expenses&action=create`;
        payload.expense_code = code.toUpperCase();
        payload.nature_of_expense = name;
        payload.description = desc;
        payload.expense_category = extra || 'Direct';
      } else if (type === 'mis') {
        endpointUrl = `${this.baseUrl}api/mis_master_api.php?action=create`;
        Object.assign(payload, {
          code: code.toUpperCase(), name: name, description: desc,
          group_category: extra || 'Expense', mis_type: extra || 'Expense',
          is_header: false, is_posting_allowed: true, normal_balance: 'Debit', is_active: true
        });
      } else if (type === 'schedule-iii') {
        endpointUrl = `${this.baseUrl}api/schedule_iii_group_master_api.php?action=create`;
        const isBs = String(extra || '').toLowerCase().includes('balance');
        Object.assign(payload, {
          code: code.toUpperCase(), name: name, description: desc,
          schedule_type: isBs ? 'Balance Sheet' : 'Profit and Loss',
          schedule_division: isBs ? 'Division I' : 'Division II',
          group_category: isBs ? 'Assets' : 'Expenses',
          is_header: false, is_posting_allowed: true, normal_balance: isBs ? 'Debit' : 'Debit', is_active: true
        });
      } else if (type === 'costing-basis') {
        endpointUrl = `${this.baseUrl}api/costing_basis_master_api.php?action=create`;
        const cn = ['Direct', 'Indirect', 'Non-Cost'].includes(extra) ? extra : 'Indirect';
        Object.assign(payload, {
          code: code.toUpperCase(), name: name, description: desc,
          cost_nature: cn, cost_element: cn === 'Direct' ? 'Material' : 'Overhead',
          cost_behavior: cn === 'Direct' ? 'Variable' : 'Fixed',
          functional_area: cn === 'Non-Cost' ? 'Administration' : 'Production',
          allocation_required: false, allocation_method: 'Not applicable',
          include_in_product_cost: cn !== 'Non-Cost', include_in_cost_sheet: true, is_active: true
        });
      }

      try {
        const resp = await fetch(endpointUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const res = await this.parseJsonResponse(resp);

        if (resp.ok && (res.success === true || res.status === 'success')) {
          const newId = res.id ?? res.data?.id ?? res.data?.pl_group_id ?? '';
          this.showToast(`Created global master '${name}'! Available immediately.`, 'success');
          this.closeQuickAddModal();

          await this.loadMasterOptions();
          this.modalDirty = true;

          if (type === 'pl-group') {
            document.getElementById('mapPlGroupSelect').value = newId;
          } else if (type === 'nature-of-expense') {
            document.getElementById('mapNatureSelect').value = newId;
          } else if (type === 'mis' && document.getElementById('mapMisSelect')) {
            document.getElementById('mapMisSelect').value = newId;
          } else if (type === 'schedule-iii' && document.getElementById('mapSch3Select')) {
            document.getElementById('mapSch3Select').value = newId;
          } else if (type === 'costing-basis' && document.getElementById('mapCbSelect')) {
            document.getElementById('mapCbSelect').value = newId;
            this.onCostingBasisChanged();
          } else if (type === 'cost-center' && this.currentAllocations.length > 0) {
            this.currentAllocations[this.currentAllocations.length - 1].cost_center_id = String(newId);
            this.renderAllocationRows();
          }
        } else {
          alert(res.message || 'Creation failed');
        }
      } catch (err) {
        console.error('Error creating master:', err);
        alert(err.message || 'Network error while creating master');
      }
    }

    /* ============================================================
       MAPPING HISTORY & AUDIT (Previous -> Updated per Scope/Version)
       ============================================================ */
    formatHistoryVersionSummary(lines) {
      if (!lines || lines.length === 0) return '<span style="color:#94A3B8; font-style:italic;">Unmapped / Initial</span>';
      const first = lines[0];
      const pl = first.pl_group_name || first.pl_group_code || '—';
      const nat = first.nature_of_expense || '—';
      const mis = first.mis_name || first.mis_code || '—';
      const sch3 = first.schedule_iii_name || first.schedule_iii_code || '—';
      const cb = first.costing_basis_name || first.costing_basis_code || '—';
      const splits = lines
        .filter(l => l.cc_code || l.cost_center_id)
        .map(l => `${l.cc_code || l.cost_center_id} (${(Number(l.allocation_ratio || 0) * 100).toFixed(0)}%)`)
        .join(', ');
      return `
        <div style="font-weight:600; color:#0F172A;">P&amp;L: ${this.esc(pl)}</div>
        <div style="font-size:0.72rem; color:#475569;">Nature: ${this.esc(nat)}</div>
        <div style="font-size:0.71rem; color:#1E3A8A;">MIS: ${this.esc(mis)}</div>
        <div style="font-size:0.71rem; color:#312E81;">Sch III: ${this.esc(sch3)}</div>
        <div style="font-size:0.71rem; color:#115E59;">Costing: ${this.esc(cb)}</div>
        <div style="font-size:0.71rem; color:#7E22CE; font-family:monospace;">CC: ${this.esc(splits || 'None')}</div>
      `;
    }

    exportFilteredCsv() {
      const rows = this.getFilteredAccounts();
      const headers = [
        'Account Code', 'Account Name', 'Plant', 'Category',
        'Opening Balance', 'Debit', 'Credit', 'Closing Balance',
        'P&L Group', 'Nature of Expense', 'Cost Centres',
        'MIS Group', 'Schedule III Group', 'Costing Basis',
        'Mapping Source', 'Status', 'Six-Master Status'
      ];
      const csvEsc = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
      const lines = [headers.map(csvEsc).join(',')];
      rows.forEach(a => {
        const ccs = (a.allocations || []).filter(al => al.cost_center_id || al.cost_center_code)
          .map(al => `${al.cost_center_code || al.cc_code}(${Number(al.allocation_percentage || 0).toFixed(0)}%)`).join('; ');
        const fmtPair = (code, name) => (code && name) ? `${code} — ${name}` : (name || code || '');
        lines.push([
          a.acc_code, a.description, a.plant_code, a.account_category,
          a.opening_balance, a.transacted_debit, a.transacted_credit, a.closing_balance,
          fmtPair(a.pl_group_code, a.pl_group_name),
          fmtPair(a.expense_code, a.nature_of_expense),
          ccs,
          fmtPair(a.mis_code, a.mis_name),
          fmtPair(a.schedule_iii_code, a.schedule_iii_name),
          fmtPair(a.costing_basis_code, a.costing_basis_name),
          a.mapping_scope || '', a.status || '', a.six_master_status || ''
        ].map(csvEsc).join(','));
      });
      const csv = lines.join('\r\n');
      if (typeof Blob !== 'undefined' && typeof URL !== 'undefined' && URL.createObjectURL) {
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `tb_six_masters_${(this.context.companyCode || 'G001')}.csv`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
      }
      return csv;
    }

    async openHistoryModal(accCode) {
      const modal = document.getElementById('mappingHistoryModal');
      const body = document.getElementById('historyModalBody');
      document.getElementById('historyModalTitle').textContent = `Mapping Version History: ${accCode}`;

      body.innerHTML = '<div style="padding: 2rem; text-align: center; color: #64748B;">Loading version history...</div>';
      modal.classList.add('open');

      try {
        const resp = await fetch(`${this.apiUrl}?action=history&acc_code=${encodeURIComponent(accCode)}`);
        const json = await this.parseJsonResponse(resp);

        if (json.success === true || json.status === 'success') {
          const list = json.history ?? json.data ?? [];
          if (list.length === 0) {
            body.innerHTML = '<div style="padding: 2rem; text-align: center; color: #94A3B8;">No mapping history records found.</div>';
          } else {
            // Group lines by (mapping_scope + version) so 1:Many splits render as one coherent version entry
            const byScope = {};
            list.forEach(item => {
              const scope = item.mapping_scope || 'Company Default';
              const ver = Number(item.version || item.mapping_version || 1);
              if (!byScope[scope]) byScope[scope] = {};
              if (!byScope[scope][ver]) byScope[scope][ver] = [];
              byScope[scope][ver].push(item);
            });

            const entries = [];
            Object.keys(byScope).forEach(scope => {
              const versAsc = Object.keys(byScope[scope]).map(Number).sort((a, b) => a - b);
              versAsc.forEach((v, idx) => {
                const lines = byScope[scope][v];
                const prevLines = idx > 0 ? byScope[scope][versAsc[idx - 1]] : [];
                const head = lines[0];
                entries.push({
                  accCode: head.acc_code || accCode,
                  version: v,
                  scope: scope,
                  isActive: Boolean(head.is_active),
                  status: head.mapping_status || 'Mapped',
                  prevLines: prevLines,
                  currLines: lines,
                  changedBy: head.changed_by_name || 'System',
                  approverName: head.approver_name || null,
                  rejectionReason: head.rejection_reason || null,
                  changedFields: Array.isArray(head.changed_fields) ? head.changed_fields : [],
                  sourceType: head.source_type || 'Manual',
                  notes: head.notes || '',
                  ts: head.updated_at || head.created_at || ''
                });
              });
            });
            entries.sort((a, b) => b.version - a.version);

            body.innerHTML = `
              <table style="width: 100%; border-collapse: collapse; font-size: 0.78rem;">
                <thead style="background: #F8FAFC;">
                  <tr style="border-bottom: 2px solid #CBD5E1;">
                    <th style="padding: 0.45rem; text-align: left;">Account Code</th>
                    <th style="padding: 0.45rem; text-align: left;">Previous Mapping</th>
                    <th style="padding: 0.45rem; text-align: left;">Updated Mapping &amp; Field Changes</th>
                    <th style="padding: 0.45rem; text-align: left;">Changed / Approved By</th>
                    <th style="padding: 0.45rem; text-align: left;">Changed Date</th>
                    <th style="padding: 0.45rem; text-align: left;">Mapping Scope</th>
                  </tr>
                </thead>
                <tbody>
                  ${entries.map(en => `
                    <tr style="border-bottom: 1px solid #EEF2F6; vertical-align: top;">
                      <td style="padding: 0.45rem; font-family: monospace; font-weight: 700;">
                        <div>${this.esc(en.accCode)}</div>
                        <span class="c360-badge ${en.isActive ? 'c360-badge-green' : 'c360-badge-purple'}" style="font-size:0.65rem;">
                          v${en.version} · ${en.isActive ? 'Active' : 'Archived'}
                        </span>
                      </td>
                      <td style="padding: 0.45rem;">${this.formatHistoryVersionSummary(en.prevLines)}</td>
                      <td style="padding: 0.45rem;">
                        ${this.formatHistoryVersionSummary(en.currLines)}
                        ${en.changedFields.length > 0 ? `<div style="margin-top:4px; padding:0.25rem 0.4rem; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:4px; font-size:0.68rem; color:#334155;"><strong>Changed:</strong> ${en.changedFields.map(cf => this.esc(cf)).join(' | ')}</div>` : ''}
                        ${en.rejectionReason ? `<div style="font-size:0.69rem; color:#B91C1C; margin-top:2px;"><strong>Rejection Reason:</strong> ${this.esc(en.rejectionReason)}</div>` : ''}
                        ${en.notes ? `<div style="font-size:0.69rem; color:#64748B; margin-top:2px;">Note: ${this.esc(en.notes)}</div>` : ''}
                      </td>
                      <td style="padding: 0.45rem;">
                        <div style="font-weight: 600;">${this.esc(en.changedBy)}</div>
                        <div style="font-size: 0.7rem; color: #64748B;">${this.esc(en.sourceType)} (${this.esc(en.status)})</div>
                        ${en.approverName ? `<div style="font-size:0.68rem; color:#15803D;">Approver: ${this.esc(en.approverName)}</div>` : ''}
                      </td>
                      <td style="padding: 0.45rem; font-size: 0.73rem; color: #475569;">${en.ts ? this.esc(String(en.ts).slice(0, 19).replace('T', ' ')) : '—'}</td>
                      <td style="padding: 0.45rem;">
                        <span class="c360-badge ${en.scope.includes('Plant') ? 'c360-badge-purple' : 'c360-badge-cyan'}" style="font-size:0.7rem;">${this.esc(en.scope)}</span>
                      </td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            `;
          }
        }
      } catch (err) {
        body.innerHTML = `<div style="padding: 2rem; text-align: center; color: #DC2626;">Error loading version trail: ${this.esc(err.message)}</div>`;
      }
    }

    closeHistoryModal() {
      document.getElementById('mappingHistoryModal').classList.remove('open');
    }

    async openDownstreamModal() {
      const modal = document.getElementById('downstreamModal');
      const body = document.getElementById('downstreamModalBody');
      if (!modal || !body) return;
      body.innerHTML = '<div style="padding:1.5rem; text-align:center; color:#64748B;">Aggregating approved Six-Master classifications...</div>';
      modal.classList.add('open');

      try {
        const qs = this.buildPeriodQuery(new URLSearchParams({ action: 'downstream_summary' }));
        if (this.plantFilter && this.plantFilter !== 'ALL' && this.plantFilter !== 'CONSO') {
          qs.set('plant', this.plantFilter);
        }
        const resp = await fetch(`${this.apiUrl}?${qs.toString()}`);
        const res = await this.parseJsonResponse(resp);
        if (!resp.ok || res.success === false) {
          throw new Error(res.message || 'Failed to compute downstream summary.');
        }

        const sc = res.scope || {};
        const renderTbl = (title, cols, rowsHtml) => `
          <div style="margin-bottom:1rem;">
            <h4 style="margin:0 0 0.4rem 0; font-size:0.86rem; color:#0F172A;">${title}</h4>
            <div style="border:1px solid #E2E8F0; border-radius:6px; overflow:auto; max-height:180px;">
              <table style="width:100%; border-collapse:collapse; font-size:0.76rem;">
                <thead style="background:#F8FAFC;"><tr>${cols.map(c => `<th style="padding:0.4rem; text-align:left; border-bottom:1px solid #CBD5E1;">${c}</th>`).join('')}</tr></thead>
                <tbody>${rowsHtml || `<tr><td colspan="${cols.length}" style="padding:0.65rem; text-align:center; color:#94A3B8;">No approved mappings in this dimension yet.</td></tr>`}</tbody>
              </table>
            </div>
          </div>
        `;

        const misRows = (res.mis_reporting || []).map(r => `<tr><td style="padding:0.35rem 0.4rem;"><code>${this.esc(r.mis_code)}</code> ${this.esc(r.mis_name)}</td><td style="padding:0.35rem 0.4rem;">${r.account_count}</td><td style="padding:0.35rem 0.4rem;font-family:monospace;">${this.formatINR(r.closing_sum)}</td></tr>`).join('');
        const schRows = (res.schedule_iii_reporting || []).map(r => `<tr><td style="padding:0.35rem 0.4rem;"><code>${this.esc(r.schedule_iii_code)}</code> ${this.esc(r.schedule_iii_name)}</td><td style="padding:0.35rem 0.4rem;">${this.esc(r.schedule_type)} (${this.esc(r.schedule_division)})</td><td style="padding:0.35rem 0.4rem;">${r.account_count}</td><td style="padding:0.35rem 0.4rem;font-family:monospace;">${this.formatINR(r.closing_sum)}</td></tr>`).join('');
        const cbRows = (res.product_costing_pools || []).map(r => `<tr><td style="padding:0.35rem 0.4rem;"><code>${this.esc(r.costing_basis_code)}</code> ${this.esc(r.costing_basis_name)}</td><td style="padding:0.35rem 0.4rem;">${this.esc(r.cost_nature)} · ${this.esc(r.functional_area)}</td><td style="padding:0.35rem 0.4rem;">${r.include_in_product_cost ? 'Yes' : 'No'} / ${r.include_in_cost_sheet ? 'Yes' : 'No'}</td><td style="padding:0.35rem 0.4rem;font-family:monospace;">${this.formatINR(r.closing_sum)}</td></tr>`).join('');
        const ccRows = (res.cost_center_analytics || []).map(r => `<tr><td style="padding:0.35rem 0.4rem;"><code>${this.esc(r.cc_code)}</code> ${this.esc(r.cc_name)}</td><td style="padding:0.35rem 0.4rem;">${r.allocation_lines}</td><td style="padding:0.35rem 0.4rem;font-family:monospace;">${this.formatINR(r.allocated_debit)}</td><td style="padding:0.35rem 0.4rem;font-family:monospace;">${this.formatINR(r.allocated_closing)}</td></tr>`).join('');

        body.innerHTML = `
          <div style="padding:0.6rem 0.85rem; margin-bottom:0.85rem; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; font-size:0.78rem; color:#1E40AF;">
            <strong>Approved Rows:</strong> ${sc.approved_rows || 0} | <strong>Unapproved / Unmapped Excluded:</strong> ${sc.unapproved_or_unmapped || 0} | <strong>Conso Excluded:</strong> ${sc.conso_rows_excluded || 0}
            <div style="margin-top:0.25rem; font-size:0.73rem; color:#334155;">${this.esc(sc.product_costing_disclaimer || '')}</div>
          </div>
          ${renderTbl('1. MIS Reporting (Approved)', ['MIS Group', 'Accounts', 'Closing Sum'], misRows)}
          ${renderTbl('2. Schedule III Statutory Reporting (Approved)', ['Schedule III Group', 'Statement / Division', 'Accounts', 'Closing Sum'], schRows)}
          ${renderTbl('3. Product Costing Eligible GL Pools (Approved)', ['Costing Basis', 'Nature / Area', 'ProdCost / CostSheet', 'Closing Sum'], cbRows)}
          ${renderTbl('4. Cost Centre Analytics (Weighted by Split %)', ['Cost Centre', 'Split Lines', 'Allocated Debit', 'Allocated Closing'], ccRows)}
        `;
      } catch (err) {
        body.innerHTML = `<div style="padding:1.5rem; text-align:center; color:#DC2626;">${this.esc(err.message)}</div>`;
      }
    }

    closeDownstreamModal() {
      const m = document.getElementById('downstreamModal');
      if (m) m.classList.remove('open');
    }

    /* ============================================================
       SEARCH & FILTERS
       ============================================================ */
    onSearch(q) {
      this.searchQuery = q.trim();
      this.currentPage = 1;
      this.renderDesk();
    }

    onFilterStatus(st, btn) {
      this.statusFilter = st;
      document.querySelectorAll('.c360-filter-pill[data-status]').forEach(el => el.classList.remove('active'));
      if (btn) btn.classList.add('active');
      this.currentPage = 1;
      this.renderDesk();
    }

    onFilterPlant(plantCode) {
      this.plantFilter = plantCode || 'ALL';
      this.currentPage = 1;
      return this.loadMappingDesk();
    }

    onFilterPlGroup(plId) {
      this.plGroupFilter = plId || 'ALL';
      this.currentPage = 1;
      this.renderDesk();
    }

    onFilterPeriod(periodId) {
      this.periodFilter = periodId || 'ALL';
      this.syncFyBadge();
      this.currentPage = 1;
      return this.loadMappingDesk();
    }

    onFilterCategory(cat) {
      this.categoryFilter = cat || 'ALL';
      this.currentPage = 1;
      this.renderDesk();
    }

    showToast(message, type = 'info') {
      const container = document.getElementById('toastContainer') || document.body;
      const toast = document.createElement('div');
      toast.className = `c360-toast c360-toast-${type}`;

      let icon = '&#8505;';
      if (type === 'success') icon = '&#10004;';
      if (type === 'error')   icon = '&#10006;';
      if (type === 'warning') icon = '&#9888;';

      toast.innerHTML = `<span>${icon}</span><span style="flex: 1;">${this.esc(message)}</span>`;
      container.appendChild(toast);

      setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transition = 'opacity 0.3s ease';
        setTimeout(() => toast.remove(), 300);
      }, 4000);
    }
  }

  window.addEventListener('DOMContentLoaded', () => {
    window.tbDesk = new TbMappingDesk();
  });

})(window);
