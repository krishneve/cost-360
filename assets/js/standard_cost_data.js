/**
 * Cost360 - Standard Cost Data Frontend Controller
 * Connects to api/standard_cost_data_api.php (read-only).
 */
(function () {
  'use strict';

  const cfg = window.C360_SCD_CONFIG || {};
  if (!cfg.customerId || !cfg.apiEndpoint) return;

  const state = {
    tab: 'consolidated',
    page: 1,
    pageSize: Number(cfg.defaultPageSize) || 25,
    totalRecords: 0,
    totalPages: 0,
    sortBy: 'product_code',
    sortDir: 'ASC',
    abortCtrl: null,
    searchTimer: null,
  };

  const el = {
    refreshBtn: document.getElementById('scdRefreshBtn'),
    tableNotice: document.getElementById('scdTableNotice'),
    kpiTotal: document.getElementById('scdKpiTotal'),
    kpiRouting: document.getElementById('scdKpiRouting'),
    kpiSales: document.getElementById('scdKpiSales'),
    kpiComplete: document.getElementById('scdKpiComplete'),
    tabConsolidated: document.getElementById('scdTabConsolidated'),
    tabUnmatched: document.getElementById('scdTabUnmatched'),
    badgeConsolidated: document.getElementById('scdBadgeConsolidated'),
    badgeUnmatched: document.getElementById('scdBadgeUnmatched'),
    panelConsolidated: document.getElementById('scdPanelConsolidated'),
    panelUnmatched: document.getElementById('scdPanelUnmatched'),
    form: document.getElementById('scdFilterForm'),
    search: document.getElementById('scdGlobalSearch'),
    code: document.getElementById('scdFilterCode'),
    name: document.getElementById('scdFilterName'),
    partNo: document.getElementById('scdFilterPartNo'),
    grade: document.getElementById('scdFilterGrade'),
    plant: document.getElementById('scdFilterPlant'),
    rStatus: document.getElementById('scdFilterRoutingStatus'),
    sStatus: document.getElementById('scdFilterSalesStatus'),
    oStatus: document.getElementById('scdFilterOverallStatus'),
    dateFrom: document.getElementById('scdDateFrom'),
    dateTo: document.getElementById('scdDateTo'),
    clearBtn: document.getElementById('scdClearFiltersBtn'),
    meta: document.getElementById('scdMetaText'),
    tbody: document.getElementById('scdTableBody'),
    rangeText: document.getElementById('scdRangeText'),
    pageSize: document.getElementById('scdPageSize'),
    pageText: document.getElementById('scdPageText'),
    firstBtn: document.getElementById('scdFirstBtn'),
    prevBtn: document.getElementById('scdPrevBtn'),
    nextBtn: document.getElementById('scdNextBtn'),
    lastBtn: document.getElementById('scdLastBtn'),
    unmatchedRBody: document.getElementById('scdUnmatchedRoutingBody'),
    unmatchedSBody: document.getElementById('scdUnmatchedSalesBody'),
    unmatchedRCount: document.getElementById('scdUnmatchedRoutingCount'),
    unmatchedSCount: document.getElementById('scdUnmatchedSalesCount'),
    backdrop: document.getElementById('scdDrawerBackdrop'),
    drawerTitle: document.getElementById('scdDrawerTitle'),
    drawerSub: document.getElementById('scdDrawerSub'),
    drawerBody: document.getElementById('scdDrawerBody'),
    drawerClose: document.getElementById('scdDrawerClose'),
    drawerFootClose: document.getElementById('scdDrawerFootClose'),
  };

  function esc(v) {
    return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function isEmpty(v) {
    return v === null || v === undefined || String(v).trim() === '';
  }

  // Exact string-based decimal formatting (no JS Number() float drift, preserves up to 6 decimals)
  function fmtDec(v) {
    if (isEmpty(v)) return '—';
    const raw = String(v).trim();
    const m = raw.match(/^([+-]?)(\d+)(?:\.(\d*))?$/);
    if (!m) return raw;
    const sign = m[1] === '-' ? '-' : '';
    const intRaw = m[2].replace(/^0+/, '') || '0';
    let frac = (m[3] || '').replace(/0+$/, '');
    let grouped = intRaw;
    if (intRaw.length > 3) {
      grouped = `${intRaw.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',')},${intRaw.slice(-3)}`;
    }
    return frac ? `${sign}${grouped}.${frac}` : `${sign}${grouped}`;
  }

  function fmtDate(v) {
    if (isEmpty(v)) return '—';
    const m = String(v).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return String(v);
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return `${m[3]}-${months[Number(m[2]) - 1] || m[2]}-${m[1]}`;
  }

  function badge(label) {
    const s = String(label || '—');
    const l = s.toLowerCase();
    let cls = 'miss';
    if (l === 'matched' || l === 'complete') cls = 'ok';
    else if (l.includes('incomplete') || l.includes('missing unit') || l.includes('potential')) cls = 'warn';
    else if (l.includes('missing product') || l.includes('unmatched')) cls = 'err';
    return `<span class="c360-scd-badge ${cls}">${esc(s)}</span>`;
  }

  function getFilterParams() {
    const p = new URLSearchParams();
    const map = {
      search: el.search?.value,
      product_code: el.code?.value,
      product_name: el.name?.value,
      part_no: el.partNo?.value,
      grade: el.grade?.value,
      plant: el.plant?.value,
      routing_status: el.rStatus?.value,
      sales_status: el.sStatus?.value,
      overall_status: el.oStatus?.value,
      sales_date_from: el.dateFrom?.value,
      sales_date_to: el.dateTo?.value,
    };
    Object.entries(map).forEach(([k, v]) => {
      if (v && String(v).trim() !== '') p.set(k, String(v).trim());
    });
    return p;
  }

  function updateTableNotices(tables) {
    if (!el.tableNotice || !tables) return;
    const msgs = [];
    if (!tables.product_master) msgs.push('Product Master table is not provisioned in this customer database.');
    if (!tables.routing) msgs.push('Routing table is not present in this customer database — products are shown with "No Routing" status.');
    if (!tables.sales) msgs.push('Sales table is not present in this customer database — products are shown with "No Sales" status.');
    if (msgs.length) {
      el.tableNotice.textContent = msgs.join(' ');
      el.tableNotice.style.display = 'block';
    } else {
      el.tableNotice.style.display = 'none';
    }
  }

  async function loadFilters() {
    try {
      const res = await fetch(`${cfg.apiEndpoint}?action=filters`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!data.success) return;
      updateTableNotices(data.tables);
      if (el.grade && Array.isArray(data.filters?.grades)) {
        data.filters.grades.forEach((g) => {
          const o = document.createElement('option');
          o.value = g;
          o.textContent = g;
          el.grade.appendChild(o);
        });
      }
      if (el.plant && Array.isArray(data.filters?.plants)) {
        data.filters.plants.forEach((p) => {
          const o = document.createElement('option');
          o.value = p;
          o.textContent = p;
          el.plant.appendChild(o);
        });
      }
    } catch (_) {}
  }

  async function loadSummary() {
    try {
      const p = getFilterParams();
      p.set('action', 'summary');
      const res = await fetch(`${cfg.apiEndpoint}?${p.toString()}`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success) return;
      updateTableNotices(data.tables);
      const s = data.summary || {};
      if (el.kpiTotal) el.kpiTotal.textContent = fmtDec(s.total_products ?? 0);
      if (el.kpiRouting) el.kpiRouting.textContent = fmtDec(s.products_with_routing ?? 0);
      if (el.kpiSales) el.kpiSales.textContent = fmtDec(s.products_with_sales ?? 0);
      if (el.kpiComplete) el.kpiComplete.textContent = fmtDec(s.products_with_complete_data ?? 0);
      if (el.badgeConsolidated) el.badgeConsolidated.textContent = String(s.total_products ?? 0);
      const uTot = Number(s.unmatched_routing_count || 0) + Number(s.unmatched_sales_count || 0);
      if (el.badgeUnmatched) el.badgeUnmatched.textContent = String(uTot);
    } catch (_) {}
  }

  function updatePager() {
    const start = state.totalRecords === 0 ? 0 : (state.page - 1) * state.pageSize + 1;
    const end = Math.min(state.totalRecords, state.page * state.pageSize);
    if (el.rangeText) el.rangeText.textContent = state.totalRecords === 0 ? 'Showing 0 of 0 records' : `Showing ${start}–${end} of ${state.totalRecords} products`;
    if (el.pageText) el.pageText.textContent = `Page ${state.totalRecords === 0 ? 0 : state.page} of ${state.totalPages}`;
    if (el.firstBtn) el.firstBtn.disabled = state.page <= 1;
    if (el.prevBtn) el.prevBtn.disabled = state.page <= 1;
    if (el.nextBtn) el.nextBtn.disabled = state.page >= state.totalPages;
    if (el.lastBtn) el.lastBtn.disabled = state.page >= state.totalPages;
  }

  async function loadList() {
    if (state.abortCtrl) state.abortCtrl.abort();
    const ctrl = new AbortController();
    state.abortCtrl = ctrl;

    if (el.tbody) el.tbody.innerHTML = '<tr><td colspan="25" class="c360-scd-empty">Loading consolidated records...</td></tr>';
    try {
      const p = getFilterParams();
      p.set('action', 'list');
      p.set('page', String(state.page));
      p.set('limit', String(state.pageSize));
      p.set('sort_by', state.sortBy);
      p.set('sort_dir', state.sortDir);

      const res = await fetch(`${cfg.apiEndpoint}?${p.toString()}`, { credentials: 'same-origin', signal: ctrl.signal });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.message || 'Failed to load Standard Cost Data.');

      updateTableNotices(data.tables);
      const rows = Array.isArray(data.records) ? data.records : [];
      const pg = data.pagination || {};
      state.page = Number(pg.current_page || state.page);
      state.totalRecords = Number(pg.total_records || 0);
      state.totalPages = Number(pg.total_pages || 0);
      if (el.meta) el.meta.textContent = `${state.totalRecords} product(s) · 1 summary row per Product Code`;

      if (!rows.length) {
        el.tbody.innerHTML = `<tr><td colspan="25" class="c360-scd-empty">${esc(data.message || 'No matching Product Master records found.')}</td></tr>`;
        updatePager();
        return;
      }

      el.tbody.innerHTML = rows.map((r) => `
        <tr class="data-row" data-pc="${esc(r.product_code)}">
          <td class="code">${esc(r.product_code)}</td>
          <td>${isEmpty(r.product_name) ? '<span class="null">—</span>' : esc(r.product_name)}</td>
          <td class="code">${isEmpty(r.part_no) ? '<span class="null">—</span>' : esc(r.part_no)}</td>
          <td>${isEmpty(r.uom) ? '<span class="null">—</span>' : esc(r.uom)}</td>
          <td>${isEmpty(r.grade) ? '<span class="null">—</span>' : esc(r.grade)}</td>
          <td class="num">${fmtDec(r.net_weight_kg)}</td>
          <td class="num">${fmtDec(r.pour_weight_kg)}</td>
          <td class="num">${fmtDec(r.scrap_weight)}</td>
          <td class="num">${isEmpty(r.std_yield_pct) ? '—' : `${fmtDec(r.std_yield_pct)}%`}</td>

          <td>${isEmpty(r.plants) ? '<span class="null">—</span>' : esc(r.plants)}</td>
          <td class="num">${isEmpty(r.operation_count) || Number(r.operation_count) === 0 ? '—' : esc(r.operation_count)}</td>
          <td class="num">${isEmpty(r.total_op_time_hours) ? '—' : fmtDec(r.total_op_time_hours)}</td>
          <td>${badge(r.routing_status)}</td>
          <td>${badge(r.routing_data_completeness)}</td>

          <td class="num">${isEmpty(r.invoice_count) || Number(r.invoice_count) === 0 ? '—' : esc(r.invoice_count)}</td>
          <td class="num">${fmtDec(r.total_sales_qty)}</td>
          <td class="num">${fmtDec(r.weighted_avg_rate)}</td>
          <td class="num">${fmtDec(r.total_basic_amount)}</td>
          <td class="num">${fmtDec(r.total_invoice_amount)}</td>
          <td>${fmtDate(r.latest_invoice_date)}</td>
          <td class="num">${isEmpty(r.customer_count) || Number(r.customer_count) === 0 ? '—' : esc(r.customer_count)}</td>

          <td>${badge(r.product_master_status)}</td>
          <td>${badge(r.routing_status)}</td>
          <td>${badge(r.sales_status)}</td>
          <td>${badge(r.overall_status)}</td>
        </tr>
      `).join('');

      el.tbody.querySelectorAll('tr.data-row').forEach((tr) => {
        tr.addEventListener('click', () => openDetails(tr.getAttribute('data-pc')));
      });
      updatePager();
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      el.tbody.innerHTML = `<tr><td colspan="25" class="c360-scd-empty" style="color:#991B1B;">${esc(err.message || 'Unable to load records.')}</td></tr>`;
    }
  }

  async function loadUnmatched() {
    if (el.unmatchedRBody) el.unmatchedRBody.innerHTML = '<tr><td colspan="9" class="c360-scd-empty">Loading...</td></tr>';
    if (el.unmatchedSBody) el.unmatchedSBody.innerHTML = '<tr><td colspan="11" class="c360-scd-empty">Loading...</td></tr>';
    try {
      const res = await fetch(`${cfg.apiEndpoint}?action=unmatched`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.message || 'Failed to load unmatched records.');

      const ur = Array.isArray(data.unmatched_routing) ? data.unmatched_routing : [];
      const us = Array.isArray(data.unmatched_sales) ? data.unmatched_sales : [];
      if (el.unmatchedRCount) el.unmatchedRCount.textContent = `${ur.length} record(s)`;
      if (el.unmatchedSCount) el.unmatchedSCount.textContent = `${us.length} record(s)`;

      el.unmatchedRBody.innerHTML = ur.length === 0
        ? '<tr><td colspan="9" class="c360-scd-empty">No unmatched Routing records.</td></tr>'
        : ur.map((r) => `
          <tr>
            <td class="code">${esc(r.id)}</td>
            <td class="code">${isEmpty(r.product_code) ? '—' : esc(r.product_code)}</td>
            <td class="num">${isEmpty(r.op_no) ? '—' : esc(r.op_no)}</td>
            <td>${isEmpty(r.op_name) ? '—' : esc(r.op_name)}</td>
            <td>${isEmpty(r.plant_name || r.location_code) ? '—' : esc(r.plant_name || r.location_code)}</td>
            <td class="num">${fmtDec(r.op_time)}</td>
            <td>${isEmpty(r.op_time_unit) ? '—' : esc(r.op_time_unit)}</td>
            <td class="num">${fmtDec(r.op_time_hours)}</td>
            <td>${badge(r.match_issue)}</td>
          </tr>
        `).join('');

      el.unmatchedSBody.innerHTML = us.length === 0
        ? '<tr><td colspan="11" class="c360-scd-empty">No unmatched Sales records.</td></tr>'
        : us.map((s) => `
          <tr>
            <td class="code">${esc(s.sales_id)}</td>
            <td class="code">${isEmpty(s.fg_code) ? '—' : esc(s.fg_code)}</td>
            <td class="code">${isEmpty(s.inv_no) ? '—' : esc(s.inv_no)}</td>
            <td>${fmtDate(s.inv_dt)}</td>
            <td>${isEmpty(s.customer) ? '—' : esc(s.customer)}</td>
            <td class="num">${fmtDec(s.iqtyout)}</td>
            <td class="num">${fmtDec(s.irate)}</td>
            <td class="num">${fmtDec(s.iamount)}</td>
            <td class="num">${fmtDec(s.invoice_amt)}</td>
            <td class="code">${isEmpty(s.cpartno) ? '—' : esc(s.cpartno)}</td>
            <td>${badge(s.match_issue)}</td>
          </tr>
        `).join('');
    } catch (err) {
      el.unmatchedRBody.innerHTML = `<tr><td colspan="9" class="c360-scd-empty" style="color:#991B1B;">${esc(err.message)}</td></tr>`;
    }
  }

  async function openDetails(productCode) {
    if (!productCode || !el.backdrop) return;
    el.drawerTitle.textContent = `Product: ${productCode}`;
    el.drawerSub.textContent = 'Loading Product, Routing, and Sales records...';
    el.drawerBody.innerHTML = '<div style="padding:1.5rem;color:#64748B;text-align:center;">Loading details...</div>';
    el.backdrop.classList.add('open');
    el.backdrop.setAttribute('aria-hidden', 'false');

    try {
      const p = new URLSearchParams({ action: 'details', product_code: productCode });
      if (el.dateFrom?.value) p.set('sales_date_from', el.dateFrom.value);
      if (el.dateTo?.value) p.set('sales_date_to', el.dateTo.value);

      const res = await fetch(`${cfg.apiEndpoint}?${p.toString()}`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.message || 'Unable to load product details.');

      const pr = data.product || {};
      const ops = Array.isArray(data.routing_operations) ? data.routing_operations : [];
      const sales = Array.isArray(data.sales_records) ? data.sales_records : [];
      el.drawerSub.textContent = `${pr.product_name || productCode} · ${ops.length} routing op(s) · ${sales.length} sales record(s)`;

      const pmHtml = `
        <section class="c360-scd-dsec">
          <div class="c360-scd-dsec-title">A. Product Master Details</div>
          <div class="c360-scd-dgrid">
            <div><div class="c360-scd-dk">Product Code</div><div class="c360-scd-dv">${esc(pr.product_code || '—')}</div></div>
            <div><div class="c360-scd-dk">Product Name</div><div class="c360-scd-dv">${esc(pr.product_name || '—')}</div></div>
            <div><div class="c360-scd-dk">Part Number</div><div class="c360-scd-dv">${esc(pr.part_no || '—')}</div></div>
            <div><div class="c360-scd-dk">UOM</div><div class="c360-scd-dv">${esc(pr.uom || '—')}</div></div>
            <div><div class="c360-scd-dk">Grade</div><div class="c360-scd-dv">${esc(pr.grade || '—')}</div></div>
            <div><div class="c360-scd-dk">Net Weight</div><div class="c360-scd-dv">${fmtDec(pr.net_weight_kg)}</div></div>
            <div><div class="c360-scd-dk">Pour Weight</div><div class="c360-scd-dv">${fmtDec(pr.pour_weight_kg)}</div></div>
            <div><div class="c360-scd-dk">Scrap Weight</div><div class="c360-scd-dv">${fmtDec(pr.scrap_weight)}</div></div>
            <div><div class="c360-scd-dk">Standard Yield (%)</div><div class="c360-scd-dv">${isEmpty(pr.std_yield_pct) ? '—' : `${fmtDec(pr.std_yield_pct)}%`}</div></div>
          </div>
        </section>
      `;

      const rtHtml = `
        <section class="c360-scd-dsec">
          <div class="c360-scd-dsec-title">B. Routing Details (${ops.length})</div>
          <div class="c360-scd-grid-wrap" style="max-height:240px;">
            <table class="c360-scd-table">
              <thead><tr class="col-row" style="top:0;">
                <th>Op No</th><th>Operation Name</th><th>Plant / Location</th><th class="num">Op Time</th><th>Unit</th><th class="num">Hours</th><th>Completeness</th>
              </tr></thead>
              <tbody>${ops.length === 0 ? '<tr><td colspan="7" class="c360-scd-empty">No routing operations matched for this Product Code.</td></tr>' : ops.map((o) => `
                <tr>
                  <td class="num">${isEmpty(o.op_no) ? '—' : esc(o.op_no)}</td>
                  <td>${isEmpty(o.op_name) ? '—' : esc(o.op_name)}</td>
                  <td>${isEmpty(o.plant_name || o.location_code) ? '—' : esc(o.plant_name || o.location_code)}</td>
                  <td class="num">${fmtDec(o.op_time)}</td>
                  <td>${isEmpty(o.op_time_unit) ? '—' : esc(o.op_time_unit)}</td>
                  <td class="num">${fmtDec(o.op_time_hours)}</td>
                  <td>${badge(o.data_completeness)}</td>
                </tr>`).join('')}
              </tbody>
            </table>
          </div>
        </section>
      `;

      const slHtml = `
        <section class="c360-scd-dsec">
          <div class="c360-scd-dsec-title">C. Sales Details (${sales.length})</div>
          <div class="c360-scd-grid-wrap" style="max-height:260px;">
            <table class="c360-scd-table">
              <thead><tr class="col-row" style="top:0;">
                <th>Invoice No</th><th>Invoice Date</th><th>Customer</th><th class="num">Qty</th><th class="num">Per Unit Rate</th><th class="num">Basic Amt</th><th class="num">Invoice Amt</th>
              </tr></thead>
              <tbody>${sales.length === 0 ? '<tr><td colspan="7" class="c360-scd-empty">No sales records matched for this Product Code.</td></tr>' : sales.map((s) => `
                <tr>
                  <td class="code">${isEmpty(s.inv_no) ? '—' : esc(s.inv_no)}</td>
                  <td>${fmtDate(s.inv_dt)}</td>
                  <td>${isEmpty(s.customer) ? '—' : esc(s.customer)}</td>
                  <td class="num">${fmtDec(s.iqtyout)}</td>
                  <td class="num">${fmtDec(s.irate)}</td>
                  <td class="num">${fmtDec(s.iamount)}</td>
                  <td class="num">${fmtDec(s.invoice_amt)}</td>
                </tr>`).join('')}
              </tbody>
            </table>
          </div>
        </section>
      `;

      el.drawerBody.innerHTML = pmHtml + rtHtml + slHtml;
    } catch (err) {
      el.drawerBody.innerHTML = `<div style="padding:1.5rem;color:#991B1B;">${esc(err.message)}</div>`;
    }
  }

  function closeDrawer() {
    el.backdrop?.classList.remove('open');
    el.backdrop?.setAttribute('aria-hidden', 'true');
  }

  function switchTab(tab) {
    state.tab = tab;
    el.tabConsolidated?.classList.toggle('active', tab === 'consolidated');
    el.tabUnmatched?.classList.toggle('active', tab === 'unmatched');
    if (el.panelConsolidated) el.panelConsolidated.style.display = tab === 'consolidated' ? 'block' : 'none';
    if (el.panelUnmatched) el.panelUnmatched.style.display = tab === 'unmatched' ? 'flex' : 'none';
    if (tab === 'unmatched') loadUnmatched();
  }

  el.tabConsolidated?.addEventListener('click', () => switchTab('consolidated'));
  el.tabUnmatched?.addEventListener('click', () => switchTab('unmatched'));
  el.form?.addEventListener('submit', (e) => {
    e.preventDefault();
    state.page = 1;
    loadSummary();
    loadList();
  });
  el.search?.addEventListener('input', () => {
    if (state.searchTimer) clearTimeout(state.searchTimer);
    state.searchTimer = setTimeout(() => { state.page = 1; loadSummary(); loadList(); }, 350);
  });
  el.clearBtn?.addEventListener('click', () => {
    el.form?.reset();
    state.page = 1;
    loadSummary();
    loadList();
  });
  el.refreshBtn?.addEventListener('click', () => {
    loadSummary();
    if (state.tab === 'unmatched') loadUnmatched();
    else loadList();
  });
  el.pageSize?.addEventListener('change', () => {
    state.pageSize = Number(el.pageSize.value) || 25;
    state.page = 1;
    loadList();
  });
  el.firstBtn?.addEventListener('click', () => { if (state.page > 1) { state.page = 1; loadList(); } });
  el.prevBtn?.addEventListener('click', () => { if (state.page > 1) { state.page -= 1; loadList(); } });
  el.nextBtn?.addEventListener('click', () => { if (state.page < state.totalPages) { state.page += 1; loadList(); } });
  el.lastBtn?.addEventListener('click', () => { if (state.page < state.totalPages) { state.page = state.totalPages; loadList(); } });
  document.querySelectorAll('#scdTable th.sortable').forEach((th) => {
    th.addEventListener('click', () => {
      const col = th.getAttribute('data-sort');
      if (state.sortBy === col) state.sortDir = state.sortDir === 'ASC' ? 'DESC' : 'ASC';
      else { state.sortBy = col; state.sortDir = 'ASC'; }
      state.page = 1;
      loadList();
    });
  });
  el.drawerClose?.addEventListener('click', closeDrawer);
  el.drawerFootClose?.addEventListener('click', closeDrawer);
  el.backdrop?.addEventListener('click', (e) => { if (e.target === el.backdrop) closeDrawer(); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeDrawer(); });

  loadFilters();
  loadSummary();
  loadList();
})();
