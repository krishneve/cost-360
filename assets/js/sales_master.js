/**
 * Cost360 - Sales Master Frontend Controller (Phase 3 Connected)
 *
 * Connects to `api/sales_master_api.php` for server-side filtered, paginated,
 * customer-isolated read-only sales records, summary KPIs, and dynamic sales types.
 */
(function () {
  'use strict';

  const cfg = window.C360_SALES_CONFIG || {};
  const columns = Array.isArray(cfg.columns) ? cfg.columns : [];

  const state = {
    rows: [],
    summary: null,
    page: 1,
    pageSize: Number(cfg.defaultPageSize) || 25,
    totalRecords: 0,
    totalPages: 0,
    hasAnyRecords: false,
    loading: false,
    errorMessage: null,
    selectedRowKey: null,
    visibleColumns: new Set(columns.map((c) => c.key)),
    filters: {
      search: '',
      inv_no: '',
      customer: '',
      inv_dt_from: '',
      inv_dt_to: '',
      gst_no: '',
      sales_type: '',
    },
    requestSeq: 0,
    abortController: null,
    searchTimer: null,
  };

  const el = {
    form: document.getElementById('smFilterForm'),
    search: document.getElementById('smGlobalSearch'),
    invNo: document.getElementById('smFilterInvNo'),
    customer: document.getElementById('smFilterCustomer'),
    gstNo: document.getElementById('smFilterGstNo'),
    dateFrom: document.getElementById('smFilterDateFrom'),
    dateTo: document.getElementById('smFilterDateTo'),
    salesType: document.getElementById('smFilterSalesType'),
    applyBtn: document.getElementById('smApplyFiltersBtn'),
    clearBtn: document.getElementById('smClearFiltersBtn'),
    filterBadge: document.getElementById('smActiveFilterBadge'),
    refreshBtn: document.getElementById('smRefreshBtn'),
    table: document.getElementById('smDataTable'),
    tbody: document.getElementById('smTableBody'),
    tableMeta: document.getElementById('smTableMeta'),
    rangeSummary: document.getElementById('smRangeSummary'),
    pageSizeSelect: document.getElementById('smPageSizeSelect'),
    pageIndicator: document.getElementById('smPageIndicator'),
    firstBtn: document.getElementById('smFirstPageBtn'),
    prevBtn: document.getElementById('smPrevPageBtn'),
    nextBtn: document.getElementById('smNextPageBtn'),
    lastBtn: document.getElementById('smLastPageBtn'),
    colPicker: document.getElementById('smColPicker'),
    colToggleBtn: document.getElementById('smColToggleBtn'),
    colMenu: document.getElementById('smColMenu'),
    colList: document.getElementById('smColList'),
    visibleColCount: document.getElementById('smVisibleColCount'),
    showAllColsBtn: document.getElementById('smShowAllColsBtn'),
    resetColsBtn: document.getElementById('smResetColsBtn'),
    detailBackdrop: document.getElementById('smDetailBackdrop'),
    detailSubtitle: document.getElementById('smDetailSubtitle'),
    detailBody: document.getElementById('smDetailBody'),
    detailCloseBtn: document.getElementById('smDetailCloseBtn'),
    detailFooterCloseBtn: document.getElementById('smDetailFooterCloseBtn'),
    toastContainer: document.getElementById('smToastContainer'),
    kpiTotalRecords: document.getElementById('smKpiTotalRecords'),
    kpiTotalRecordsSub: document.getElementById('smKpiTotalRecordsSub'),
    kpiUniqueInvoices: document.getElementById('smKpiUniqueInvoices'),
    kpiUniqueInvoicesSub: document.getElementById('smKpiUniqueInvoicesSub'),
    kpiUniqueCustomers: document.getElementById('smKpiUniqueCustomers'),
    kpiUniqueCustomersSub: document.getElementById('smKpiUniqueCustomersSub'),
    kpiTotalInvoiceAmt: document.getElementById('smKpiTotalInvoiceAmt'),
    kpiTotalInvoiceAmtSub: document.getElementById('smKpiTotalInvoiceAmtSub'),
  };

  function isNullishOrEmpty(val) {
    return val === null || val === undefined || String(val).trim() === '';
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  // Pure decimal-string formatter (zero JS Number() float drift, Indian grouping, preserves up to maxDecimals)
  function formatNumber(val, minDecimals, maxDecimals) {
    if (val === null || val === undefined) return '';
    const raw = String(val).trim();
    const match = raw.match(/^([+-]?)(\d+)(?:\.(\d*))?$/);
    if (!match) return raw;
    const sign = match[1] === '-' ? '-' : '';
    const intRaw = match[2].replace(/^0+/, '') || '0';
    let frac = match[3] || '';
    const maxD = maxDecimals !== undefined ? maxDecimals : minDecimals;

    // Trim trailing zeros beyond minDecimals while preserving all meaningful digits
    const trimmed = frac.replace(/0+$/, '');
    if (trimmed.length >= minDecimals) {
      frac = trimmed.slice(0, Math.max(trimmed.length, maxD));
    } else {
      frac = trimmed.padEnd(minDecimals, '0');
    }

    // en-IN digit grouping (last 3 digits, then pairs of 2) purely on strings
    let grouped = intRaw;
    if (intRaw.length > 3) {
      const last3 = intRaw.slice(-3);
      const rest = intRaw.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
      grouped = `${rest},${last3}`;
    }

    return frac.length > 0 ? `${sign}${grouped}.${frac}` : `${sign}${grouped}`;
  }

  function formatDate(val) {
    if (isNullishOrEmpty(val)) return '—';
    const raw = String(val).trim();
    const match = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!match) return raw;
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const mIdx = Number(match[2]) - 1;
    return mIdx >= 0 && mIdx < 12 ? `${match[3]}-${months[mIdx]}-${match[1]}` : raw;
  }

  function formatCellValue(col, val) {
    if (isNullishOrEmpty(val)) return '—';
    switch (col.type) {
      case 'date':
        return formatDate(val);
      case 'amount':
        return formatNumber(val, 2, 6);
      case 'qty':
      case 'rate':
        return formatNumber(val, 2, 6);
      case 'percent':
        return `${formatNumber(val, 2, 6)}%`;
      default:
        return String(val);
    }
  }

  function showToast(message, level = 'info') {
    if (!el.toastContainer) return;
    const toast = document.createElement('div');
    toast.className = `c360-sm-toast ${level}`;
    toast.textContent = message;
    el.toastContainer.appendChild(toast);
    window.setTimeout(() => {
      toast.remove();
    }, 3600);
  }

  function hasActiveFilters() {
    return Object.values(state.filters).some((v) => v !== '');
  }

  function readFiltersFromForm() {
    state.filters = {
      search: (el.search?.value || '').trim(),
      inv_no: (el.invNo?.value || '').trim(),
      customer: (el.customer?.value || '').trim(),
      inv_dt_from: (el.dateFrom?.value || '').trim(),
      inv_dt_to: (el.dateTo?.value || '').trim(),
      gst_no: (el.gstNo?.value || '').trim(),
      sales_type: (el.salesType?.value || '').trim(),
    };
    const activeCount = Object.values(state.filters).filter((v) => v !== '').length;
    if (el.filterBadge) {
      el.filterBadge.textContent = String(activeCount);
      el.filterBadge.style.display = activeCount > 0 ? 'inline-flex' : 'none';
    }
    return state.filters;
  }

  function populateSalesTypes(salesTypes) {
    if (!el.salesType || !Array.isArray(salesTypes)) return;
    const current = el.salesType.value;
    const frag = document.createDocumentFragment();

    const defaultOpt = document.createElement('option');
    defaultOpt.value = '';
    defaultOpt.textContent = 'All Sales Types';
    frag.appendChild(defaultOpt);

    const seen = new Set();
    salesTypes.forEach((raw) => {
      const val = String(raw || '').trim();
      if (!val || seen.has(val.toLowerCase())) return;
      seen.add(val.toLowerCase());
      const opt = document.createElement('option');
      opt.value = val;
      opt.textContent = val;
      frag.appendChild(opt);
    });

    el.salesType.innerHTML = '';
    el.salesType.appendChild(frag);

    if (current !== '') {
      const exists = Array.from(el.salesType.options).some((o) => o.value === current);
      if (exists) el.salesType.value = current;
    }
  }

  function updateSummaryCards(summary) {
    if (!summary) {
      if (el.kpiTotalRecords) el.kpiTotalRecords.textContent = '—';
      if (el.kpiUniqueInvoices) el.kpiUniqueInvoices.textContent = '—';
      if (el.kpiUniqueCustomers) el.kpiUniqueCustomers.textContent = '—';
      if (el.kpiTotalInvoiceAmt) el.kpiTotalInvoiceAmt.textContent = '—';
      return;
    }

    const filteredSuffix = hasActiveFilters() ? 'Matching current filters' : null;

    if (el.kpiTotalRecords) {
      el.kpiTotalRecords.textContent = summary.total_records != null ? formatNumber(summary.total_records, 0, 0) : '—';
      if (el.kpiTotalRecordsSub) el.kpiTotalRecordsSub.textContent = filteredSuffix || 'Total sales line items';
    }
    if (el.kpiUniqueInvoices) {
      el.kpiUniqueInvoices.textContent = summary.unique_invoices != null ? formatNumber(summary.unique_invoices, 0, 0) : '—';
      if (el.kpiUniqueInvoicesSub) el.kpiUniqueInvoicesSub.textContent = filteredSuffix || 'Distinct invoice numbers';
    }
    if (el.kpiUniqueCustomers) {
      el.kpiUniqueCustomers.textContent = summary.unique_customers != null ? formatNumber(summary.unique_customers, 0, 0) : '—';
      if (el.kpiUniqueCustomersSub) el.kpiUniqueCustomersSub.textContent = filteredSuffix || 'Distinct billed customers';
    }
    if (el.kpiTotalInvoiceAmt) {
      el.kpiTotalInvoiceAmt.textContent = summary.total_invoice_amt != null ? formatNumber(summary.total_invoice_amt, 2, 6) : '—';
      if (el.kpiTotalInvoiceAmtSub) el.kpiTotalInvoiceAmtSub.textContent = filteredSuffix || 'Sum of invoice amounts';
    }
  }

  function recordLabel(count) {
    return Number(count) === 1 ? 'record' : 'records';
  }

  function updateColumnVisibilityDom() {
    if (!el.table) return;
    columns.forEach((col) => {
      const visible = state.visibleColumns.has(col.key);
      el.table.querySelectorAll(`[data-col-key="${col.key}"]`).forEach((node) => {
        node.classList.toggle('col-hidden', !visible);
      });
    });

    if (el.visibleColCount) {
      el.visibleColCount.textContent = String(state.visibleColumns.size);
    }
    if (el.tableMeta) {
      el.tableMeta.textContent = `${formatNumber(state.totalRecords, 0, 0)} ${recordLabel(state.totalRecords)} · ${state.visibleColumns.size} of ${columns.length} columns visible`;
    }
    if (el.colList) {
      el.colList.querySelectorAll('.sm-col-checkbox').forEach((chk) => {
        chk.checked = state.visibleColumns.has(chk.getAttribute('data-col-key'));
      });
    }
  }

  function updatePaginationControls() {
    const start = state.totalRecords === 0 ? 0 : (state.page - 1) * state.pageSize + 1;
    const end = Math.min(state.totalRecords, state.page * state.pageSize);
    const displayPages = state.totalRecords === 0 ? 0 : state.totalPages;
    const displayPage = state.totalRecords === 0 ? 0 : state.page;

    if (el.rangeSummary) {
      el.rangeSummary.textContent = state.totalRecords === 0
        ? 'Showing 0 of 0 records'
        : `Showing ${formatNumber(start, 0, 0)}–${formatNumber(end, 0, 0)} of ${formatNumber(state.totalRecords, 0, 0)} ${recordLabel(state.totalRecords)}`;
    }
    if (el.pageIndicator) {
      el.pageIndicator.textContent = `Page ${displayPage} of ${displayPages}`;
    }

    const canPrev = !state.loading && state.totalRecords > 0 && state.page > 1;
    const canNext = !state.loading && state.totalRecords > 0 && state.page < state.totalPages;
    if (el.firstBtn) el.firstBtn.disabled = !canPrev;
    if (el.prevBtn) el.prevBtn.disabled = !canPrev;
    if (el.nextBtn) el.nextBtn.disabled = !canNext;
    if (el.lastBtn) el.lastBtn.disabled = !canNext;
  }

  function setLoadingState(isLoading) {
    state.loading = isLoading;
    if (el.refreshBtn) el.refreshBtn.disabled = isLoading;
    if (el.applyBtn) el.applyBtn.disabled = isLoading;

    if (isLoading && el.tbody) {
      const colspan = columns.length + 1;
      el.tbody.innerHTML = `
        <tr class="c360-sm-empty-row">
          <td colspan="${colspan}">
            <div class="c360-sm-empty-box">
              <div class="c360-sm-empty-title">Loading sales records...</div>
              <div class="c360-sm-empty-desc">Fetching customer-specific records from the server.</div>
            </div>
          </td>
        </tr>
      `;
    }
    updatePaginationControls();
  }

  function renderErrorState(message) {
    if (!el.tbody) return;
    const colspan = columns.length + 1;
    el.tbody.innerHTML = `
      <tr class="c360-sm-empty-row">
        <td colspan="${colspan}">
          <div class="c360-sm-empty-box">
            <div class="c360-sm-empty-icon" style="background:#FEF2F2;color:#DC2626;">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
            </div>
            <div class="c360-sm-empty-title" style="color:#991B1B;">Unable to load sales records</div>
            <div class="c360-sm-empty-desc">${escapeHtml(message)}</div>
            <button type="button" class="c360-sm-btn c360-sm-btn-primary" id="smRetryBtn" style="margin-top:0.5rem;">Retry</button>
          </div>
        </td>
      </tr>
    `;
    const retryBtn = document.getElementById('smRetryBtn');
    retryBtn?.addEventListener('click', () => requestSalesData());
    updateColumnVisibilityDom();
    updatePaginationControls();
  }

  function renderRows() {
    if (!el.tbody) return;
    const colspan = columns.length + 1;

    if (!cfg.customerId) {
      el.tbody.innerHTML = `
        <tr class="c360-sm-empty-row">
          <td colspan="${colspan}">
            <div class="c360-sm-empty-box">
              <div class="c360-sm-empty-title">No customer selected</div>
              <div class="c360-sm-empty-desc">Please select a customer using the customer selector to view sales records.</div>
            </div>
          </td>
        </tr>
      `;
      updateColumnVisibilityDom();
      updatePaginationControls();
      return;
    }

    if (!state.rows || state.rows.length === 0) {
      const noMatches = state.hasAnyRecords && hasActiveFilters();
      const title = noMatches ? 'No records match your search criteria.' : 'No sales records found.';
      const desc = noMatches
        ? 'Try adjusting or clearing one or more filters to view sales records.'
        : 'This customer\'s sales table currently contains no records.';

      el.tbody.innerHTML = `
        <tr class="c360-sm-empty-row">
          <td colspan="${colspan}">
            <div class="c360-sm-empty-box">
              <div class="c360-sm-empty-icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="13" y2="17"></line></svg>
              </div>
              <div class="c360-sm-empty-title">${escapeHtml(title)}</div>
              <div class="c360-sm-empty-desc">${escapeHtml(desc)}</div>
            </div>
          </td>
        </tr>
      `;
      updateColumnVisibilityDom();
      updatePaginationControls();
      return;
    }

    const offset = (state.page - 1) * state.pageSize;
    const frag = document.createDocumentFragment();

    state.rows.forEach((row, idx) => {
      const rowKey = row.sales_id != null ? String(row.sales_id) : `row-${offset + idx}`;
      const tr = document.createElement('tr');
      tr.className = 'data-row';
      tr.dataset.rowKey = rowKey;
      if (state.selectedRowKey === rowKey) {
        tr.classList.add('selected');
      }

      const idxTd = document.createElement('td');
      idxTd.className = 'sticky-idx';
      idxTd.textContent = String(offset + idx + 1);
      tr.appendChild(idxTd);

      columns.forEach((col) => {
        const td = document.createElement('td');
        td.dataset.colKey = col.key;
        const raw = row[col.key];
        const empty = isNullishOrEmpty(raw);

        td.classList.add(`align-${col.align}`);
        if (!state.visibleColumns.has(col.key)) td.classList.add('col-hidden');
        if (col.type === 'code' && !empty) td.classList.add('cell-code');

        if (empty) {
          td.classList.add('cell-null');
          td.textContent = '—';
        } else if (col.type === 'badge') {
          const span = document.createElement('span');
          span.className = 'c360-sm-type-badge';
          span.textContent = String(raw);
          td.appendChild(span);
          td.title = String(raw);
        } else {
          const formatted = formatCellValue(col, raw);
          td.textContent = formatted;
          if (col.type === 'wide' || col.type === 'text' || col.type === 'code') {
            td.title = String(raw);
          }
        }
        tr.appendChild(td);
      });

      tr.addEventListener('click', () => {
        state.selectedRowKey = rowKey;
        el.tbody.querySelectorAll('tr.data-row.selected').forEach((r) => r.classList.remove('selected'));
        tr.classList.add('selected');
        openRecordDetail(row);
      });

      frag.appendChild(tr);
    });

    el.tbody.innerHTML = '';
    el.tbody.appendChild(frag);
    updateColumnVisibilityDom();
    updatePaginationControls();
  }

  function renderDetailSection(title, items) {
    const cells = items.map((item) => {
      const empty = isNullishOrEmpty(item.value);
      const valText = empty ? '—' : item.value;
      const cls = `c360-sm-detail-val${empty ? ' null' : ''}`;
      const fullCls = item.full ? ' full' : '';
      return `
        <div class="c360-sm-detail-item${fullCls}">
          <span class="c360-sm-detail-key">${escapeHtml(item.label)}</span>
          <span class="${cls}">${escapeHtml(valText)}</span>
        </div>
      `;
    }).join('');

    return `
      <section class="c360-sm-detail-section">
        <div class="c360-sm-detail-section-title">${escapeHtml(title)}</div>
        <div class="c360-sm-detail-grid">${cells}</div>
      </section>
    `;
  }

  function openRecordDetail(record) {
    if (!el.detailBackdrop || !el.detailBody || !record) return;

    const invNoLabel = isNullishOrEmpty(record.inv_no) ? 'Sales Record' : `Invoice ${record.inv_no}`;
    if (el.detailSubtitle) {
      el.detailSubtitle.textContent = record.sales_id != null
        ? `${invNoLabel} · Record ID #${record.sales_id}`
        : invNoLabel;
    }

    const sections = [
      renderDetailSection('Invoice Information', [
        { label: 'Invoice Number', value: record.inv_no },
        { label: 'Invoice Date', value: isNullishOrEmpty(record.inv_dt) ? '' : formatDate(record.inv_dt) },
        { label: 'Customer', value: record.customer, full: true },
        { label: 'GST Number', value: record.gst_no },
        { label: 'State', value: record.staten },
        { label: 'Sales Type', value: record.sales_type },
      ]),
      renderDetailSection('Product Information', [
        { label: 'Item Name', value: record.iname, full: true },
        { label: 'HSN Code', value: record.hscode },
        { label: 'Quantity', value: isNullishOrEmpty(record.iqtyout) ? '' : formatNumber(record.iqtyout, 2, 6) },
        { label: 'Unit', value: record.unit },
        { label: 'Customer Part Number', value: record.cpartno },
        { label: 'Finished Goods Code', value: record.fg_code },
      ]),
      renderDetailSection('Pricing Information', [
        { label: 'Item Rate', value: isNullishOrEmpty(record.irate) ? '' : formatNumber(record.irate, 2, 6) },
        { label: 'Discount', value: isNullishOrEmpty(record.disc) ? '' : formatNumber(record.disc, 2, 6) },
        { label: 'Invoice Amount', value: isNullishOrEmpty(record.invoice_amt) ? '' : formatNumber(record.invoice_amt, 2, 6) },
        { label: 'Item Amount', value: isNullishOrEmpty(record.iamount) ? '' : formatNumber(record.iamount, 2, 6) },
        { label: 'Tool Cost', value: isNullishOrEmpty(record.tool_cost) ? '' : formatNumber(record.tool_cost, 2, 6) },
        { label: 'Transport Cost', value: isNullishOrEmpty(record.transport_cost) ? '' : formatNumber(record.transport_cost, 2, 6) },
      ]),
      renderDetailSection('Tax Information', [
        { label: 'CGST Rate', value: isNullishOrEmpty(record.cgst_rt) ? '' : `${formatNumber(record.cgst_rt, 2, 6)}%` },
        { label: 'CGST Amount', value: isNullishOrEmpty(record.cgst_amt) ? '' : formatNumber(record.cgst_amt, 2, 6) },
        { label: 'SGST Rate', value: isNullishOrEmpty(record.sgst_rate) ? '' : `${formatNumber(record.sgst_rate, 2, 6)}%` },
        { label: 'SGST Amount', value: isNullishOrEmpty(record.sgst_amt) ? '' : formatNumber(record.sgst_amt, 2, 6) },
        { label: 'IGST Rate', value: isNullishOrEmpty(record.igst_rt) ? '' : `${formatNumber(record.igst_rt, 2, 6)}%` },
        { label: 'IGST Amount', value: isNullishOrEmpty(record.igst_amt) ? '' : formatNumber(record.igst_amt, 2, 6) },
      ]),
    ];

    el.detailBody.innerHTML = sections.join('');
    el.detailBackdrop.classList.add('open');
    el.detailBackdrop.setAttribute('aria-hidden', 'false');
  }

  function closeRecordDetail() {
    if (!el.detailBackdrop) return;
    el.detailBackdrop.classList.remove('open');
    el.detailBackdrop.setAttribute('aria-hidden', 'true');
  }

  function buildQueryPayload() {
    return {
      page: state.page,
      limit: state.pageSize,
      filters: { ...state.filters },
    };
  }

  async function requestSalesData() {
    readFiltersFromForm();

    if (state.filters.inv_dt_from && state.filters.inv_dt_to && state.filters.inv_dt_from > state.filters.inv_dt_to) {
      showToast('Invoice Date From cannot be after Invoice Date To.', 'warning');
      return;
    }

    if (!cfg.customerId) {
      updateSummaryCards(null);
      renderRows();
      return;
    }

    if (!cfg.apiEndpoint) {
      renderRows();
      return;
    }

    // Cancel any in-flight request so stale responses never overwrite newer ones
    if (state.abortController) {
      state.abortController.abort();
    }
    const controller = new AbortController();
    state.abortController = controller;
    const reqId = ++state.requestSeq;

    state.errorMessage = null;
    setLoadingState(true);

    try {
      const params = new URLSearchParams({
        action: 'list',
        page: String(state.page),
        limit: String(state.pageSize),
      });
      Object.entries(state.filters).forEach(([k, v]) => {
        if (v !== '') params.set(k, v);
      });

      const res = await fetch(`${cfg.apiEndpoint}?${params.toString()}`, {
        method: 'GET',
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        signal: controller.signal,
      });

      let data = null;
      try {
        data = await res.json();
      } catch (_) {
        data = null;
      }

      // Ignore stale responses
      if (reqId !== state.requestSeq) return;

      if (!res.ok || !data || data.success === false) {
        const msg = (data && data.message) ? data.message : `Request failed (HTTP ${res.status}).`;
        throw new Error(msg);
      }

      state.rows = Array.isArray(data.records) ? data.records : [];
      const pagination = data.pagination || {};
      state.page = Number(pagination.current_page || state.page);
      state.pageSize = Number(pagination.page_size || state.pageSize);
      state.totalRecords = Number(pagination.total_records || 0);
      state.totalPages = Number(pagination.total_pages || 0);
      state.hasAnyRecords = Boolean(data.has_any_records);
      state.summary = data.summary || null;

      if (Array.isArray(data.sales_types)) {
        populateSalesTypes(data.sales_types);
      }

      updateSummaryCards(state.summary);
      setLoadingState(false);
      renderRows();
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      if (reqId !== state.requestSeq) return;

      const msg = (err && err.message) ? err.message : 'Unable to fetch sales records.';
      state.rows = [];
      state.totalRecords = 0;
      state.totalPages = 0;
      state.errorMessage = msg;
      updateSummaryCards(null);
      setLoadingState(false);
      renderErrorState(msg);
      showToast(msg, 'error');
    } finally {
      if (reqId === state.requestSeq && state.abortController === controller) {
        state.abortController = null;
      }
    }
  }

  function bindEvents() {
    el.form?.addEventListener('submit', (e) => {
      e.preventDefault();
      if (state.searchTimer) {
        window.clearTimeout(state.searchTimer);
        state.searchTimer = null;
      }
      state.page = 1;
      requestSalesData();
    });

    // Debounced global search (350ms) resets to page 1
    el.search?.addEventListener('input', () => {
      if (state.searchTimer) {
        window.clearTimeout(state.searchTimer);
      }
      state.searchTimer = window.setTimeout(() => {
        state.searchTimer = null;
        state.page = 1;
        requestSalesData();
      }, 350);
    });

    el.clearBtn?.addEventListener('click', () => {
      if (state.searchTimer) {
        window.clearTimeout(state.searchTimer);
        state.searchTimer = null;
      }
      el.form?.reset();
      state.page = 1;
      readFiltersFromForm();
      requestSalesData();
    });

    el.refreshBtn?.addEventListener('click', () => {
      requestSalesData();
    });

    el.pageSizeSelect?.addEventListener('change', () => {
      state.pageSize = Number(el.pageSizeSelect.value) || 25;
      state.page = 1;
      requestSalesData();
    });

    el.firstBtn?.addEventListener('click', () => {
      if (state.page > 1) {
        state.page = 1;
        requestSalesData();
      }
    });
    el.prevBtn?.addEventListener('click', () => {
      if (state.page > 1) {
        state.page -= 1;
        requestSalesData();
      }
    });
    el.nextBtn?.addEventListener('click', () => {
      if (state.page < state.totalPages) {
        state.page += 1;
        requestSalesData();
      }
    });
    el.lastBtn?.addEventListener('click', () => {
      if (state.page < state.totalPages) {
        state.page = state.totalPages;
        requestSalesData();
      }
    });

    // Column visibility toggle menu
    el.colToggleBtn?.addEventListener('click', (e) => {
      e.stopPropagation();
      const willOpen = !el.colMenu?.classList.contains('open');
      el.colMenu?.classList.toggle('open', willOpen);
      el.colToggleBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    });

    el.colMenu?.addEventListener('click', (e) => e.stopPropagation());

    document.addEventListener('click', () => {
      if (el.colMenu?.classList.contains('open')) {
        el.colMenu.classList.remove('open');
        el.colToggleBtn?.setAttribute('aria-expanded', 'false');
      }
    });

    el.colList?.addEventListener('change', (e) => {
      const target = e.target;
      if (!target || !target.classList.contains('sm-col-checkbox')) return;
      const key = target.getAttribute('data-col-key');
      if (!key) return;
      if (!target.checked && state.visibleColumns.size <= 1) {
        target.checked = true;
        showToast('At least one column must remain visible.', 'warning');
        return;
      }
      if (target.checked) state.visibleColumns.add(key);
      else state.visibleColumns.delete(key);
      updateColumnVisibilityDom();
    });

    el.showAllColsBtn?.addEventListener('click', () => {
      state.visibleColumns = new Set(columns.map((c) => c.key));
      updateColumnVisibilityDom();
    });

    el.resetColsBtn?.addEventListener('click', () => {
      state.visibleColumns = new Set(columns.map((c) => c.key));
      updateColumnVisibilityDom();
      showToast('All 24 columns restored.', 'info');
    });

    // Detail drawer close handlers
    el.detailCloseBtn?.addEventListener('click', closeRecordDetail);
    el.detailFooterCloseBtn?.addEventListener('click', closeRecordDetail);
    el.detailBackdrop?.addEventListener('click', (e) => {
      if (e.target === el.detailBackdrop) closeRecordDetail();
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        closeRecordDetail();
        if (el.colMenu?.classList.contains('open')) {
          el.colMenu.classList.remove('open');
          el.colToggleBtn?.setAttribute('aria-expanded', 'false');
        }
      }
    });
  }

  window.salesMaster = {
    getQueryPayload: buildQueryPayload,
    openRecordDetail,
    closeRecordDetail,
    refresh: () => requestSalesData(),
  };

  bindEvents();
  updateColumnVisibilityDom();
  updatePaginationControls();
  requestSalesData();
})();
