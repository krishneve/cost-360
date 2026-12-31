/**
 * Cost360 - Consolidated Reports Frontend Controller (CMA Admin)
 */
(function () {
  'use strict';

  const cfg = window.C360_CONSOLIDATED_CONFIG || {};
  if (!cfg.customerId || !cfg.apiEndpoint) return;

  const state = {
    filters: {
      company_code: '',
      plant_code: '',
      financial_year: '',
      period_id: '',
      product_code: '',
    },
    activeReport: 'product_cost',
    filterOptions: null,
  };

  const el = {
    form: document.getElementById('crFilterForm'),
    company: document.getElementById('crFilterCompany'),
    plant: document.getElementById('crFilterPlant'),
    fy: document.getElementById('crFilterFy'),
    period: document.getElementById('crFilterPeriod'),
    product: document.getElementById('crFilterProduct'),
    resetBtn: document.getElementById('crResetFiltersBtn'),
    refreshBtn: document.getElementById('crRefreshBtn'),
    coverageStrip: document.getElementById('crCoverageStrip'),
    coverageText: document.getElementById('crCoverageText'),
    coveragePills: document.getElementById('crCoveragePills'),
    kpiMaterial: document.getElementById('crKpiMaterial'),
    kpiLabour: document.getElementById('crKpiLabour'),
    kpiOverhead: document.getElementById('crKpiOverhead'),
    kpiTotalMfg: document.getElementById('crKpiTotalMfg'),
    kpiProdQty: document.getElementById('crKpiProdQty'),
    plantBody: document.getElementById('crPlantTableBody'),
    periodBody: document.getElementById('crPeriodTableBody'),
    fyBody: document.getElementById('crFyTableBody'),
    trendBars: document.getElementById('crTrendBars'),
    reportTiles: document.getElementById('crReportTiles'),
    reportMeta: document.getElementById('crReportMeta'),
    reportThead: document.getElementById('crReportThead'),
    reportTbody: document.getElementById('crReportTbody'),
    drillSource: document.getElementById('crDrillSource'),
    loadDrillBtn: document.getElementById('crLoadDrillBtn'),
    drillCrumbs: document.getElementById('crDrillCrumbs'),
    drillCount: document.getElementById('crDrillCount'),
    drillThead: document.getElementById('crDrillThead'),
    drillTbody: document.getElementById('crDrillTbody'),
    drillCard: document.getElementById('crDrilldownCard'),
  };

  function esc(v) {
    return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function fmtMoney(v) {
    const num = Number(v || 0);
    return Number.isFinite(num)
      ? num.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
      : '0.00';
  }

  function fmtQty(v) {
    const num = Number(v || 0);
    return Number.isFinite(num)
      ? num.toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 4 })
      : '0';
  }

  function buildParams(extra = {}) {
    const p = new URLSearchParams(extra);
    Object.entries(state.filters).forEach(([k, v]) => {
      if (v !== '' && v != null) p.set(k, String(v));
    });
    return p.toString();
  }

  function statusBadge(status) {
    const s = String(status || 'No Data');
    const norm = s.toLowerCase();
    let cls = 'missing';
    if (norm === 'approved') cls = 'approved';
    else if (norm.includes('partial') || norm.includes('pending') || norm === 'unapproved') cls = 'partial';
    else if (norm === 'unmapped') cls = 'unmapped';
    return `<span class="c360-cr-status ${cls}">${esc(s)}</span>`;
  }

  function populateSelect(selectEl, items, valKey, labelFn, allLabel) {
    if (!selectEl) return;
    const prev = selectEl.value;
    selectEl.innerHTML = `<option value="">${esc(allLabel)}</option>`;
    items.forEach((it) => {
      const opt = document.createElement('option');
      opt.value = typeof it === 'string' ? it : String(it[valKey] ?? '');
      opt.textContent = typeof it === 'string' ? it : labelFn(it);
      selectEl.appendChild(opt);
    });
    if (prev && Array.from(selectEl.options).some((o) => o.value === prev)) {
      selectEl.value = prev;
    }
  }

  function renderFilterOptions(opts) {
    if (!opts) return;
    state.filterOptions = opts;
    populateSelect(el.company, opts.companies || [], 'company_code', (c) => `${c.company_name} (${c.company_code})`, 'All Companies');
    populateSelect(el.plant, opts.plants || [], 'plant_code', (p) => `${p.plant_name} (${p.plant_code})`, 'All Plants');
    populateSelect(el.fy, opts.financial_years || [], '', (x) => x, 'All Financial Years');
    populateSelect(el.period, opts.periods || [], 'period_id', (p) => `${p.period_name}${p.is_locked ? ' [Locked]' : ''}`, 'All Periods');
    populateSelect(el.product, opts.products || [], 'product_code', (p) => `${p.product_name} (${p.product_code})`, 'All Products');
  }

  function renderCoverage(cov, summary) {
    if (!cov) return;
    const hasApprovedData = cov.plants_approved > 0 || cov.periods_approved > 0 || (summary && summary.total_manufacturing_cost > 0);
    if (el.coverageStrip) el.coverageStrip.classList.toggle('warn', !hasApprovedData);
    if (el.coverageText) {
      el.coverageText.innerHTML = hasApprovedData
        ? `<strong>Data Coverage:</strong> Consolidating approved records from <strong>${cov.plants_with_data}</strong> of <strong>${cov.total_plants}</strong> plant(s) and <strong>${cov.periods_approved}</strong> approved period(s).`
        : `<strong>Data Coverage Notice:</strong> No approved costing figures found yet for the current filter scope (${cov.total_tb_rows} trial balance row(s) detected). Showing live database state with zero dummy data.`;
    }
    if (el.coveragePills) {
      el.coveragePills.innerHTML = [
        `<span class="c360-cr-pill">${cov.total_companies} Companies</span>`,
        `<span class="c360-cr-pill">${cov.total_plants} Plants</span>`,
        `<span class="c360-cr-pill ok">${cov.periods_approved} Approved Periods</span>`,
        `<span class="c360-cr-pill warn">${cov.periods_unapproved} Unapproved</span>`,
        `<span class="c360-cr-pill muted">${cov.periods_missing} Missing</span>`,
        `<span class="c360-cr-pill">${cov.periods_locked} Locked</span>`,
      ].join('');
    }
  }

  function renderSummary(s) {
    if (!s) return;
    if (el.kpiMaterial) el.kpiMaterial.textContent = fmtMoney(s.total_material_cost);
    if (el.kpiLabour) el.kpiLabour.textContent = fmtMoney(s.total_labour_cost);
    if (el.kpiOverhead) el.kpiOverhead.textContent = fmtMoney(s.total_overhead_cost);
    if (el.kpiTotalMfg) el.kpiTotalMfg.textContent = fmtMoney(s.total_manufacturing_cost);
    if (el.kpiProdQty) el.kpiProdQty.textContent = fmtQty(s.total_production_qty);
  }

  function renderPlants(plants) {
    if (!el.plantBody) return;
    if (!plants || plants.length === 0) {
      el.plantBody.innerHTML = '<tr><td colspan="11" class="c360-cr-empty">No authorized plants found for this customer and filter scope.</td></tr>';
      return;
    }
    el.plantBody.innerHTML = plants.map((p) => `
      <tr>
        <td>${esc(p.company_name || p.company_code)}</td>
        <td>${esc(p.division_name || p.division_code || '—')}</td>
        <td><strong>${esc(p.plant_name)}</strong> <span style="color:#64748B;font-size:0.72rem;">(${esc(p.plant_code)})</span></td>
        <td class="num">${fmtMoney(p.material_cost)}</td>
        <td class="num">${fmtMoney(p.labour_cost)}</td>
        <td class="num">${fmtMoney(p.overhead_cost)}</td>
        <td class="num"><strong>${fmtMoney(p.total_cost)}</strong></td>
        <td class="num">${p.tb_rows}</td>
        <td class="num">${p.approved_rows}</td>
        <td>${statusBadge(p.coverage_status)}</td>
        <td><button type="button" class="c360-cr-btn" style="height:26px;padding:0 0.55rem;font-size:0.72rem;" data-drill-plant="${esc(p.plant_code)}" data-drill-company="${esc(p.company_code)}">Drill-down</button></td>
      </tr>
    `).join('');

    el.plantBody.querySelectorAll('[data-drill-plant]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.filters.company_code = btn.getAttribute('data-drill-company') || '';
        state.filters.plant_code = btn.getAttribute('data-drill-plant') || '';
        if (el.company) el.company.value = state.filters.company_code;
        if (el.plant) el.plant.value = state.filters.plant_code;
        loadDrilldown();
        el.drillCard?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    });
  }

  function renderPeriods(periods) {
    if (el.trendBars) {
      const maxVal = Math.max(1, ...(periods || []).map((p) => Number(p.total_cost || 0)));
      const visible = (periods || []).slice(-12);
      el.trendBars.innerHTML = visible.length === 0
        ? '<div style="font-size:0.78rem;color:#64748B;">No periods configured.</div>'
        : visible.map((p) => {
            const pct = Math.max(0, Math.min(100, (Number(p.total_cost || 0) / maxVal) * 100));
            return `
              <div class="c360-cr-bar-row">
                <span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${esc(p.period_name)}">${esc(p.period_name)}</span>
                <div class="c360-cr-bar-track"><div class="c360-cr-bar-fill" style="width:${pct.toFixed(1)}%"></div></div>
                <span style="text-align:right;font-variant-numeric:tabular-nums;font-weight:600;">${fmtMoney(p.total_cost)}</span>
              </div>
            `;
          }).join('');
    }

    if (!el.periodBody) return;
    if (!periods || periods.length === 0) {
      el.periodBody.innerHTML = '<tr><td colspan="8" class="c360-cr-empty">No periods available.</td></tr>';
      return;
    }
    el.periodBody.innerHTML = periods.map((p) => {
      let delta = '—';
      if (p.prev_period_diff !== null && p.prev_period_diff !== undefined) {
        const sign = p.prev_period_diff > 0 ? '+' : '';
        const pct = p.prev_period_pct !== null ? ` (${sign}${Number(p.prev_period_pct).toFixed(1)}%)` : '';
        delta = `${sign}${fmtMoney(p.prev_period_diff)}${pct}`;
      }
      return `
        <tr>
          <td><strong>${esc(p.period_name)}</strong></td>
          <td>${esc(p.financial_year)}</td>
          <td>${p.is_locked ? '<span class="c360-cr-status approved">Locked</span>' : '<span class="c360-cr-status missing">Open</span>'}</td>
          <td class="num">${fmtMoney(p.total_cost)}</td>
          <td class="num">${esc(delta)}</td>
          <td class="num">${p.tb_rows}</td>
          <td>${statusBadge(p.coverage_status)}</td>
          <td><button type="button" class="c360-cr-btn" style="height:26px;padding:0 0.55rem;font-size:0.72rem;" data-drill-period="${p.period_id}" data-drill-fy="${esc(p.financial_year)}">View</button></td>
        </tr>
      `;
    }).join('');

    el.periodBody.querySelectorAll('[data-drill-period]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.filters.financial_year = btn.getAttribute('data-drill-fy') || '';
        state.filters.period_id = btn.getAttribute('data-drill-period') || '';
        if (el.fy) el.fy.value = state.filters.financial_year;
        if (el.period) el.period.value = state.filters.period_id;
        loadDrilldown();
        el.drillCard?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    });
  }

  function renderFyComparison(fys) {
    if (!el.fyBody) return;
    if (!fys || fys.length === 0) {
      el.fyBody.innerHTML = '<tr><td colspan="5" class="c360-cr-empty">No financial year data found.</td></tr>';
      return;
    }
    el.fyBody.innerHTML = fys.map((f) => `
      <tr>
        <td><strong>${esc(f.financial_year)}</strong></td>
        <td class="num">${f.period_count}</td>
        <td class="num">${f.locked_periods}</td>
        <td class="num"><strong>${fmtMoney(f.total_cost)}</strong></td>
        <td class="num">${f.tb_rows}</td>
      </tr>
    `).join('');
  }

  function updateDrillCrumbs() {
    if (!el.drillCrumbs) return;
    const crumbs = ['Consolidated Customer Data'];
    if (state.filters.company_code) crumbs.push(`Company: ${state.filters.company_code}`);
    if (state.filters.plant_code) crumbs.push(`Plant: ${state.filters.plant_code}`);
    if (state.filters.financial_year) crumbs.push(state.filters.financial_year);
    if (state.filters.period_id) crumbs.push(`Period #${state.filters.period_id}`);
    el.drillCrumbs.innerHTML = crumbs.map((c, i) =>
      i === crumbs.length - 1 ? `<strong>${esc(c)}</strong>` : `${esc(c)} <span style="color:#94A3B8;">&rsaquo;</span>`
    ).join(' ');
  }

  async function loadOverview() {
    try {
      const res = await fetch(`${cfg.apiEndpoint}?${buildParams({ action: 'overview' })}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.message || 'Failed to load consolidated overview.');

      renderFilterOptions(data.filter_options);
      renderCoverage(data.data_coverage, data.summary);
      renderSummary(data.summary);
      renderPlants(data.plant_comparison);
      renderPeriods(data.period_trends);
      renderFyComparison(data.fy_comparison);
      updateDrillCrumbs();
    } catch (err) {
      if (el.coverageText) el.coverageText.textContent = err.message || 'Error loading consolidated overview.';
    }
  }

  async function loadReport(type) {
    state.activeReport = type;
    if (el.reportTiles) {
      el.reportTiles.querySelectorAll('.c360-cr-report-tile').forEach((t) => {
        t.classList.toggle('active', t.getAttribute('data-report') === type);
      });
    }
    if (el.reportMeta) el.reportMeta.textContent = 'Loading report...';
    if (el.reportTbody) el.reportTbody.innerHTML = '<tr><td class="c360-cr-empty">Loading...</td></tr>';

    try {
      const res = await fetch(`${cfg.apiEndpoint}?${buildParams({ action: 'report', type })}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.message || 'Failed to load report.');

      if (el.reportMeta) el.reportMeta.textContent = `${data.title}: ${data.note || ''}`;

      if (data.use_overview_table) {
        el.reportThead.innerHTML = '';
        el.reportTbody.innerHTML = '<tr><td class="c360-cr-empty">See the live Plant-wise Comparison table in Section B above.</td></tr>';
        return;
      }

      const cols = Array.isArray(data.columns) ? data.columns : [];
      const rows = Array.isArray(data.rows) ? data.rows : [];
      el.reportThead.innerHTML = cols.length ? `<tr>${cols.map((c) => `<th>${esc(c.replace(/_/g, ' ').toUpperCase())}</th>`).join('')}</tr>` : '';
      if (!rows.length) {
        el.reportTbody.innerHTML = `<tr><td colspan="${Math.max(1, cols.length)}" class="c360-cr-empty">${esc(data.note || 'No records found.')}</td></tr>`;
        return;
      }
      el.reportTbody.innerHTML = rows.map((r) =>
        `<tr>${cols.map((c) => `<td>${esc(r[c] ?? '—')}</td>`).join('')}</tr>`
      ).join('');
    } catch (err) {
      if (el.reportMeta) el.reportMeta.textContent = err.message || 'Error loading report.';
    }
  }

  async function loadDrilldown() {
    updateDrillCrumbs();
    const source = el.drillSource?.value || 'trial_balance';
    if (el.drillTbody) el.drillTbody.innerHTML = '<tr><td class="c360-cr-empty">Loading underlying records...</td></tr>';
    try {
      const res = await fetch(`${cfg.apiEndpoint}?${buildParams({ action: 'drilldown', source })}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.message || 'Failed to load drill-down records.');

      const cols = Array.isArray(data.columns) ? data.columns : [];
      const rows = Array.isArray(data.rows) ? data.rows : [];
      if (el.drillCount) el.drillCount.textContent = `${rows.length} record(s) · ${data.message || ''}`;
      el.drillThead.innerHTML = cols.length ? `<tr>${cols.map((c) => `<th>${esc(c)}</th>`).join('')}</tr>` : '';
      if (!rows.length) {
        el.drillTbody.innerHTML = `<tr><td colspan="${Math.max(1, cols.length)}" class="c360-cr-empty">${esc(data.message || 'No records found.')}</td></tr>`;
        return;
      }
      el.drillTbody.innerHTML = rows.map((r) =>
        `<tr>${cols.map((c) => `<td>${esc(r[c] ?? '—')}</td>`).join('')}</tr>`
      ).join('');
    } catch (err) {
      if (el.drillCount) el.drillCount.textContent = err.message || 'Error loading drill-down records.';
    }
  }

  el.form?.addEventListener('submit', (e) => {
    e.preventDefault();
    state.filters = {
      company_code: el.company?.value || '',
      plant_code: el.plant?.value || '',
      financial_year: el.fy?.value || '',
      period_id: el.period?.value || '',
      product_code: el.product?.value || '',
    };
    loadOverview();
    loadReport(state.activeReport);
    loadDrilldown();
  });

  el.resetBtn?.addEventListener('click', () => {
    state.filters = { company_code: '', plant_code: '', financial_year: '', period_id: '', product_code: '' };
    if (el.company) el.company.value = '';
    if (el.plant) el.plant.value = '';
    if (el.fy) el.fy.value = '';
    if (el.period) el.period.value = '';
    if (el.product) el.product.value = '';
    loadOverview();
    loadReport(state.activeReport);
    loadDrilldown();
  });

  el.refreshBtn?.addEventListener('click', () => {
    loadOverview();
    loadReport(state.activeReport);
  });

  el.reportTiles?.addEventListener('click', (e) => {
    const tile = e.target.closest('[data-report]');
    if (!tile) return;
    loadReport(tile.getAttribute('data-report'));
  });

  el.loadDrillBtn?.addEventListener('click', loadDrilldown);
  el.drillSource?.addEventListener('change', loadDrilldown);

  loadOverview();
  loadReport('product_cost');
})();
