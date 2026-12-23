/**
 * COST360 - Dedicated Costing Allocation Review & Analysis Page
 */
(function (window) {
  'use strict';

  class CostingAllocationPage {
    constructor() {
      this.cfg = window.c360CostingAllocConfig || {};
      this.apiUrl = this.cfg.apiUrl || 'api/costing_allocation_api.php';
      this.records = [];
      this.page = 1;
      this.perPage = 25;
      this.sortBy = 'updated_at';
      this.sortDir = 'DESC';
      this.timer = null;
      this.init();
    }

    async init() {
      await this.loadFilterOptions();
      await this.loadAllocations();
    }

    async loadFilterOptions() {
      try {
        const res = await fetch(`${this.apiUrl}?action=filter_options`, { credentials: 'same-origin' });
        const data = await res.json();
        if (!data.success) return;

        const fill = (id, items, valFn, lblFn) => {
          const sel = document.getElementById(id);
          if (!sel) return;
          items.forEach(it => {
            const opt = document.createElement('option');
            opt.value = valFn(it);
            opt.textContent = lblFn(it);
            sel.appendChild(opt);
          });
        };

        fill('caFilterDivision', data.divisions || [], d => d, d => d);
        fill('caFilterPlant', data.plants || [], p => p, p => p);
        fill('caFilterPeriod', data.periods || [], p => p.period_id, p => p.period_name || p.period_code);
        fill('caFilterCostCentre', data.cost_centres || [], c => c.id, c => `${c.cc_code} — ${c.cc_name}`);
        fill('caFilterCostingBasis', data.costing_basis || [], b => b.id, b => `${b.code} — ${b.name}`);

        if (this.cfg.activePeriodId && this.cfg.activePeriodId !== 'ALL') {
          const pSel = document.getElementById('caFilterPeriod');
          if (pSel) pSel.value = String(this.cfg.activePeriodId);
        }
      } catch (_) {}
    }

    getParams() {
      return new URLSearchParams({
        action: 'list',
        company_code: document.getElementById('caFilterCompany')?.value.trim() || 'ALL',
        division_code: document.getElementById('caFilterDivision')?.value || 'ALL',
        plant: document.getElementById('caFilterPlant')?.value || 'ALL',
        period_id: document.getElementById('caFilterPeriod')?.value || 'ALL',
        account_code: document.getElementById('caFilterAccCode')?.value.trim() || '',
        account_name: document.getElementById('caFilterAccName')?.value.trim() || '',
        costing_basis_id: document.getElementById('caFilterCostingBasis')?.value || 'ALL',
        cost_centre_id: document.getElementById('caFilterCostCentre')?.value || 'ALL',
        allocation_status: document.getElementById('caFilterStatus')?.value || 'ALL',
        sort_by: this.sortBy,
        sort_dir: this.sortDir,
        page: String(this.page),
        per_page: String(this.perPage)
      });
    }

    async loadAllocations() {
      const tbody = document.getElementById('caTableBody');
      if (tbody) tbody.innerHTML = '<tr><td colspan="15" style="text-align:center; padding:2rem; color:#64748B;">Loading Costing Allocations...</td></tr>';

      const res = await fetch(`${this.apiUrl}?${this.getParams().toString()}`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!data.success) {
        if (tbody) tbody.innerHTML = `<tr><td colspan="15" style="text-align:center; padding:2rem; color:#DC2626;">${this.esc(data.message || 'Failed to load allocations.')}</td></tr>`;
        return;
      }

      const s = data.summary || {};
      document.getElementById('caKpiTotal').textContent = String(s.total_allocations ?? 0);
      document.getElementById('caKpiAmt').textContent = `₹${this.fmt(s.total_allocated_amount ?? 0)}`;
      document.getElementById('caKpiCcs').textContent = String(s.total_cost_centres_used ?? 0);
      document.getElementById('caKpiFull').textContent = String(s.fully_allocated_records ?? 0);
      document.getElementById('caKpiPending').textContent = String(s.pending_allocations ?? 0);

      this.records = data.records || [];
      this.renderTable();
      this.renderPagination(data.pagination || { page: 1, per_page: 25, total: 0, total_pages: 1 });
    }

    renderTable() {
      const tbody = document.getElementById('caTableBody');
      if (!tbody) return;
      if (this.records.length === 0) {
        tbody.innerHTML = '<tr><td colspan="15" style="text-align:center; padding:2.5rem; color:#64748B;">No saved Costing Allocations found for the selected filters.</td></tr>';
        return;
      }

      let prevGroup = null;
      tbody.innerHTML = this.records.map(r => {
        const isFirstInGroup = r.allocation_group_id !== prevGroup;
        prevGroup = r.allocation_group_id;
        return `
          <tr class="${isFirstInGroup ? 'c360-ca-group-start' : ''}">
            <td style="font-family:monospace; font-weight:700;">${isFirstInGroup ? this.esc(r.account_code) : '<span style="color:#94A3B8;">↳ split</span>'}</td>
            <td>${isFirstInGroup ? this.esc(r.account_name) : ''}</td>
            <td>${isFirstInGroup ? this.esc(r.pl_group_name) : ''}</td>
            <td>${isFirstInGroup ? this.esc(r.nature_of_expense) : ''}</td>
            <td>${isFirstInGroup ? this.esc(r.costing_basis_name) : ''}</td>
            <td>${isFirstInGroup ? this.esc(r.location_code || 'Company') : ''}</td>
            <td>${isFirstInGroup ? this.esc(r.period_name) : ''}</td>
            <td style="text-align:right; font-family:monospace; font-weight:700;">${isFirstInGroup ? '₹' + this.fmt(r.original_closing_amount) : ''}</td>
            <td><strong>${this.esc(r.cost_centre_name)}</strong> <span style="color:#64748B; font-size:0.72rem;">(${this.esc(r.cost_centre_code)})</span></td>
            <td style="text-align:right; font-family:monospace;">${Number(r.allocation_percentage).toFixed(2)}%</td>
            <td style="text-align:right; font-family:monospace; font-weight:700; color:#065F46;">₹${this.fmt(r.allocated_amount)}</td>
            <td><span class="c360-badge ${r.allocation_status === 'Approved' ? 'c360-badge-green' : 'c360-badge-cyan'}">${this.esc(r.allocation_status)}</span></td>
            <td style="font-size:0.75rem; color:#475569;">${this.esc(String(r.updated_at || '').slice(0, 19))}</td>
            <td style="font-size:0.75rem;">${this.esc(r.updated_by_name)}</td>
            <td style="text-align:center;">
              <button type="button" class="c360-btn-secondary" style="height:26px; padding:0 0.45rem; font-size:0.72rem;" onclick="caPage.viewHistory(${r.trial_balance_id})">History</button>
            </td>
          </tr>
        `;
      }).join('');
    }

    async viewHistory(tbId) {
      const body = document.getElementById('caHistoryBody');
      body.innerHTML = 'Loading history...';
      document.getElementById('caHistoryModal').classList.add('open');
      const res = await fetch(`${this.apiUrl}?action=history&trial_balance_id=${tbId}`, { credentials: 'same-origin' });
      const data = await res.json();
      const list = data.history || [];
      if (list.length === 0) {
        body.innerHTML = '<div style="color:#64748B;">No history records found.</div>';
        return;
      }
      body.innerHTML = list.map(h => `
        <div style="border:1px solid #E2E8F0; border-radius:6px; padding:0.7rem; margin-bottom:0.55rem;">
          <div style="display:flex; justify-content:space-between; font-weight:700;">
            <span>v${h.version} · ${this.esc(h.action)} (${this.esc(h.allocation_group_id)})</span>
            <span style="font-size:0.75rem; color:#64748B;">${this.esc(String(h.changed_at).slice(0, 19))}</span>
          </div>
          <div style="font-size:0.76rem; color:#334155; margin-top:0.35rem;">Splits: ${this.esc(h.new_allocations)}</div>
        </div>
      `).join('');
    }

    onFilterChange() { this.page = 1; this.loadAllocations(); }
    onFilterDebounced() { clearTimeout(this.timer); this.timer = setTimeout(() => this.onFilterChange(), 300); }
    clearFilters() {
      ['caFilterAccCode', 'caFilterAccName'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
      ['caFilterDivision', 'caFilterPlant', 'caFilterPeriod', 'caFilterCostingBasis', 'caFilterCostCentre', 'caFilterStatus'].forEach(id => {
        const el = document.getElementById(id); if (el) el.value = 'ALL';
      });
      this.page = 1;
      this.loadAllocations();
    }
    onSort(col) {
      if (this.sortBy === col) this.sortDir = this.sortDir === 'ASC' ? 'DESC' : 'ASC';
      else { this.sortBy = col; this.sortDir = 'ASC'; }
      this.loadAllocations();
    }
    goToPage(p) { this.page = p; this.loadAllocations(); }
    renderPagination(pg) {
      document.getElementById('caPaginationInfo').textContent = `Showing page ${pg.page} of ${pg.total_pages} (${pg.total} split rows)`;
      const c = document.getElementById('caPaginationControls');
      c.innerHTML = `<button type="button" class="c360-page-btn" ${pg.page <= 1 ? 'disabled' : ''} onclick="caPage.goToPage(${pg.page - 1})">Prev</button>
        <button type="button" class="c360-page-btn" ${pg.page >= pg.total_pages ? 'disabled' : ''} onclick="caPage.goToPage(${pg.page + 1})">Next</button>`;
    }
    exportCsv() {
      if (!this.records.length) return;
      const cols = ['allocation_group_id', 'account_code', 'account_name', 'pl_group_name', 'nature_of_expense', 'costing_basis_name', 'location_code', 'period_name', 'original_closing_amount', 'cost_centre_code', 'cost_centre_name', 'allocation_percentage', 'allocated_amount', 'allocation_status', 'updated_at', 'updated_by_name'];
      const lines = [cols.join(','), ...this.records.map(r => cols.map(k => `"${String(r[k] ?? '').replace(/"/g, '""')}"`).join(','))];
      const a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' }));
      a.download = 'costing_allocations_export.csv';
      a.click();
    }
    fmt(n) { return Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    esc(s) { return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
  }

  document.addEventListener('DOMContentLoaded', () => { window.caPage = new CostingAllocationPage(); });
})(window);
