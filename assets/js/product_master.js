/**
 * Cost360 - Product Master Frontend Controller (Phase 4)
 * Connects strictly to `api/product_master_api.php` (customer-specific DB).
 * Zero mock data, zero automatic scrap_weight calculation, zero customer_id overrides.
 */
(function () {
  'use strict';

  const root = document.getElementById('c360ProductMasterRoot');
  if (!root || !window.C360_PM_CONFIG) return;

  const cfg = window.C360_PM_CONFIG;
  const API = cfg.apiEndpoint;
  const hasCustomer = Boolean(cfg.customerId);
  const perms = cfg.permissions || { view: false, create: false, edit: false };

  const state = {
    page: 1,
    limit: cfg.defaultPageSize || 25,
    sort_by: 'id',
    sort_dir: 'DESC',
    filters: {
      search: '',
      product_code: '',
      product_name: '',
      part_no: '',
      grade: '',
      uom: ''
    },
    currentDetailId: null,
    isEditing: false,
    requestSeq: 0,
    abortCtrl: null,
    searchTimer: null
  };

  const $ = id => document.getElementById(id);

  function esc(val) {
    if (val === null || val === undefined) return '';
    return String(val)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatNumberPreserve(val) {
    if (val === null || val === undefined || val === '') return null;
    const str = String(val).trim();
    if (!str) return null;
    const parts = str.split('.');
    const intPart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return parts.length > 1 ? `${intPart}.${parts[1]}` : intPart;
  }

  function formatDateTime(val) {
    if (!val) return '—';
    const dt = new Date(val);
    if (isNaN(dt.getTime())) return String(val);
    return dt.toLocaleString(undefined, {
      year: 'numeric', month: 'short', day: '2-digit',
      hour: '2-digit', minute: '2-digit'
    });
  }

  function recordWord(n) {
    return n === 1 ? '1 product' : `${n.toLocaleString()} products`;
  }

  function showBanner(type, message, showRetry = false) {
    const banner = $('pmBanner');
    const txt = $('pmBannerText');
    const retry = $('pmBannerRetryBtn');
    if (!banner || !txt) return;
    banner.className = 'c360-pm-notice' + (type ? ` ${type}` : '');
    txt.textContent = message;
    banner.style.display = 'flex';
    if (retry) retry.style.display = showRetry ? 'inline-flex' : 'none';
  }

  function hideBanner() {
    const banner = $('pmBanner');
    if (banner) banner.style.display = 'none';
  }

  function setKpis(summary) {
    $('pmKpiTotal').textContent = summary ? Number(summary.total_products || 0).toLocaleString() : '—';
    $('pmKpiPartNo').textContent = summary ? Number(summary.with_part_no || 0).toLocaleString() : '—';
    $('pmKpiWeight').textContent = summary ? Number(summary.with_weight || 0).toLocaleString() : '—';
    $('pmKpiScrap').textContent = summary ? Number(summary.with_scrap_weight || 0).toLocaleString() : '—';
  }

  function renderSortIndicators() {
    root.querySelectorAll('#pmTable thead th.sortable').forEach(th => {
      const col = th.getAttribute('data-sort');
      const ind = th.querySelector('.sort-ind');
      if (!ind) return;
      if (col === state.sort_by) {
        ind.textContent = state.sort_dir === 'ASC' ? ' ▲' : ' ▼';
      } else {
        ind.textContent = '';
      }
    });
  }

  async function loadFilters() {
    if (!hasCustomer) return;
    try {
      const res = await fetch(`${API}?action=filters`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success) return;
      const gradeSel = $('pmFilterGrade');
      const uomSel = $('pmFilterUom');
      const curGrade = gradeSel.value;
      const curUom = uomSel.value;

      gradeSel.innerHTML = '<option value="">All Grades</option>' +
        (data.filters?.grades || []).map(g => `<option value="${esc(g)}">${esc(g)}</option>`).join('');
      uomSel.innerHTML = '<option value="">All UOMs</option>' +
        (data.filters?.uoms || []).map(u => `<option value="${esc(u)}">${esc(u)}</option>`).join('');

      if (curGrade) gradeSel.value = curGrade;
      if (curUom) uomSel.value = curUom;
    } catch (e) {
      // Non-blocking
    }
  }

  function renderTableRows(records, hasAnyRecords) {
    const tbody = $('pmTableBody');
    if (!records || !records.length) {
      const hasActiveFilters = Object.values(state.filters).some(v => v !== '');
      const msg = (!hasAnyRecords && !hasActiveFilters)
        ? 'No products found for this customer yet.' + (perms.create ? ' Click "+ Add Product" to create your first product.' : '')
        : 'No products match your search or filter criteria.';
      tbody.innerHTML = `<tr class="c360-pm-empty"><td colspan="10">${esc(msg)}</td></tr>`;
      return;
    }

    tbody.innerHTML = records.map(r => {
      const fmtCell = (val, cls = '') => {
        if (val === null || val === undefined || val === '') {
          return `<td class="null ${cls}">&mdash;</td>`;
        }
        return `<td class="${cls}" title="${esc(val)}">${esc(val)}</td>`;
      };
      const fmtNumCell = (val, suffix = '') => {
        const f = formatNumberPreserve(val);
        if (f === null) return `<td class="right null">&mdash;</td>`;
        return `<td class="right">${esc(f)}${suffix}</td>`;
      };

      const editBtn = perms.edit
        ? `<button type="button" class="c360-pm-btn c360-pm-btn-xs" data-action="edit" data-id="${r.id}">Edit</button>`
        : '';

      return `
        <tr class="pm-row" data-id="${r.id}">
          ${fmtCell(r.product_code, 'code')}
          ${fmtCell(r.product_name)}
          ${fmtCell(r.part_no, 'code')}
          ${fmtCell(r.uom, 'center')}
          ${fmtCell(r.grade)}
          ${fmtNumCell(r.net_weight_kg)}
          ${fmtNumCell(r.pour_weight_kg)}
          ${fmtNumCell(r.scrap_weight)}
          ${fmtNumCell(r.std_yield_pct, '%')}
          <td class="center" style="white-space:nowrap;">
            <button type="button" class="c360-pm-btn c360-pm-btn-xs" data-action="view" data-id="${r.id}">Details</button>
            ${editBtn}
          </td>
        </tr>
      `;
    }).join('');
  }

  async function loadProducts() {
    if (!hasCustomer) {
      $('pmTableBody').innerHTML = '<tr class="c360-pm-empty"><td colspan="10">No customer selected.</td></tr>';
      $('pmMetaText').textContent = 'No customer selected';
      setKpis(null);
      return;
    }

    if (state.abortCtrl) state.abortCtrl.abort();
    state.abortCtrl = new AbortController();
    const seq = ++state.requestSeq;

    const params = new URLSearchParams({
      action: 'list',
      page: String(state.page),
      limit: String(state.limit),
      sort_by: state.sort_by,
      sort_dir: state.sort_dir
    });
    Object.entries(state.filters).forEach(([k, v]) => {
      if (v !== '') params.set(k, v);
    });

    $('pmTableBody').innerHTML = '<tr class="c360-pm-empty"><td colspan="10">Loading products...</td></tr>';
    $('pmMetaText').textContent = 'Loading...';
    renderSortIndicators();

    try {
      const res = await fetch(`${API}?${params.toString()}`, {
        credentials: 'same-origin',
        signal: state.abortCtrl.signal
      });
      const data = await res.json();
      if (seq !== state.requestSeq) return;

      if (!res.ok || !data.success) {
        throw new Error(data.message || `Request failed (${res.status})`);
      }

      hideBanner();
      const records = data.records || [];
      const pg = data.pagination || { current_page: 1, page_size: state.limit, total_records: 0, total_pages: 0 };
      setKpis(data.summary || null);
      renderTableRows(records, Boolean(data.has_any_records));

      $('pmMetaText').textContent = recordWord(pg.total_records);
      if (pg.total_records === 0) {
        $('pmPagerInfo').textContent = 'Showing 0 products';
        $('pmPageIndicator').textContent = 'Page 0 of 0';
        $('pmPrevPageBtn').disabled = true;
        $('pmNextPageBtn').disabled = true;
      } else {
        const start = (pg.current_page - 1) * pg.page_size + 1;
        const end = Math.min(start + records.length - 1, pg.total_records);
        $('pmPagerInfo').textContent = `Showing ${start.toLocaleString()}–${end.toLocaleString()} of ${pg.total_records.toLocaleString()}`;
        $('pmPageIndicator').textContent = `Page ${pg.current_page} of ${pg.total_pages}`;
        $('pmPrevPageBtn').disabled = pg.current_page <= 1;
        $('pmNextPageBtn').disabled = pg.current_page >= pg.total_pages;
      }
    } catch (err) {
      if (err.name === 'AbortError' || seq !== state.requestSeq) return;
      setKpis(null);
      $('pmMetaText').textContent = 'Load failed';
      $('pmTableBody').innerHTML = `<tr class="c360-pm-empty"><td colspan="10" style="color:#DC2626;">${esc(err.message)}</td></tr>`;
      showBanner('err', err.message, true);
    }
  }

  // ---- Form Modal (Add / Edit) ----
  function clearFormErrors() {
    const banner = $('pmFormErrorBanner');
    banner.style.display = 'none';
    banner.textContent = '';
    document.querySelectorAll('#pmProductForm .c360-pm-field-err').forEach(el => { el.textContent = ''; });
    document.querySelectorAll('#pmProductForm .c360-pm-input').forEach(el => { el.classList.remove('invalid'); });
  }

  function showFormFieldErrors(errors, generalMessage) {
    if (generalMessage) {
      const banner = $('pmFormErrorBanner');
      banner.textContent = generalMessage;
      banner.style.display = 'flex';
    }
    if (errors && typeof errors === 'object') {
      Object.entries(errors).forEach(([field, msg]) => {
        const errEl = document.querySelector(`#pmProductForm [data-err="${field}"]`);
        const inpEl = document.querySelector(`#pmProductForm [name="${field}"]`);
        if (errEl) errEl.textContent = msg;
        if (inpEl) inpEl.classList.add('invalid');
      });
    }
  }

  function openAddModal() {
    if (!perms.create || !hasCustomer) return;
    state.isEditing = false;
    clearFormErrors();
    $('pmProductForm').reset();
    $('pmFieldId').value = '';
    $('pmModalTitle').textContent = 'Add Product';
    $('pmFormSaveBtn').textContent = 'Save Product';
    $('pmFormBackdrop').classList.add('open');
    $('pmFieldCode').focus();
  }

  async function openEditModal(id) {
    if (!perms.edit || !hasCustomer) return;
    clearFormErrors();
    $('pmProductForm').reset();
    $('pmFieldId').value = '';
    $('pmModalTitle').textContent = 'Edit Product';
    $('pmFormSaveBtn').textContent = 'Save Changes';
    $('pmFormSaveBtn').disabled = true;
    $('pmFormBackdrop').classList.add('open');

    try {
      const res = await fetch(`${API}?action=get&id=${encodeURIComponent(id)}`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success || !data.record) {
        throw new Error(data.message || 'Unable to load product details.');
      }
      const r = data.record;
      state.isEditing = true;
      $('pmFieldId').value = String(r.id);
      $('pmFieldCode').value = r.product_code || '';
      $('pmFieldName').value = r.product_name || '';
      $('pmFieldPartNo').value = r.part_no || '';
      $('pmFieldUom').value = r.uom || '';
      $('pmFieldGrade').value = r.grade || '';
      $('pmFieldNetWt').value = r.net_weight_kg ?? '';
      $('pmFieldPourWt').value = r.pour_weight_kg ?? '';
      $('pmFieldScrapWt').value = r.scrap_weight ?? '';
      $('pmFieldYield').value = r.std_yield_pct ?? '';
      $('pmFormSaveBtn').disabled = false;
    } catch (err) {
      showFormFieldErrors(null, err.message);
    }
  }

  function closeFormModal() {
    $('pmFormBackdrop').classList.remove('open');
  }

  function validateClientForm(payload) {
    const errors = {};
    if (!payload.product_code) errors.product_code = 'Product Code is required.';
    if (!payload.product_name) errors.product_name = 'Product Name is required.';

    const checkDecimal = (key, label, maxInt, maxScale, maxVal = null) => {
      const v = payload[key];
      if (v === null) return;
      if (!/^\d+(\.\d+)?$/.test(v)) {
        errors[key] = /^\-\d/.test(v) ? `${label} cannot be negative.` : `${label} must be a valid non-negative number.`;
        return;
      }
      const [intRaw, frac = ''] = v.split('.');
      const intNorm = intRaw.replace(/^0+/, '') || '0';
      if (intNorm.length > maxInt) {
        errors[key] = `${label} exceeds allowed precision.`;
        return;
      }
      if (frac.replace(/0+$/, '').length > maxScale) {
        errors[key] = `${label} allows at most ${maxScale} decimal places.`;
        return;
      }
      if (maxVal !== null && parseFloat(v) > maxVal) {
        errors[key] = `${label} must be between 0 and ${maxVal}.`;
      }
    };

    checkDecimal('net_weight_kg', 'Net Weight (kg)', 8, 4);
    checkDecimal('pour_weight_kg', 'Pour Weight (kg)', 8, 4);
    checkDecimal('scrap_weight', 'Scrap Weight (kg)', 8, 4);
    checkDecimal('std_yield_pct', 'Standard Yield (%)', 6, 2, 100);
    return errors;
  }

  async function handleFormSubmit(e) {
    e.preventDefault();
    clearFormErrors();

    const nullable = val => {
      const t = String(val ?? '').trim();
      return t === '' ? null : t;
    };

    const payload = {
      product_code: String($('pmFieldCode').value ?? '').trim(),
      product_name: String($('pmFieldName').value ?? '').trim(),
      part_no: nullable($('pmFieldPartNo').value),
      uom: nullable($('pmFieldUom').value),
      grade: nullable($('pmFieldGrade').value),
      net_weight_kg: nullable($('pmFieldNetWt').value),
      pour_weight_kg: nullable($('pmFieldPourWt').value),
      scrap_weight: nullable($('pmFieldScrapWt').value),
      std_yield_pct: nullable($('pmFieldYield').value)
    };

    const clientErrors = validateClientForm(payload);
    if (Object.keys(clientErrors).length > 0) {
      showFormFieldErrors(clientErrors, 'Please fix the highlighted validation errors.');
      return;
    }

    const isUpdate = state.isEditing && $('pmFieldId').value !== '';
    if (isUpdate) {
      payload.id = parseInt($('pmFieldId').value, 10);
    }

    const saveBtn = $('pmFormSaveBtn');
    const origText = saveBtn.textContent;
    saveBtn.disabled = true;
    saveBtn.textContent = 'Saving...';

    try {
      const res = await fetch(`${API}?action=${isUpdate ? 'update' : 'create'}`, {
        method: isUpdate ? 'PUT' : 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        showFormFieldErrors(data.errors || null, data.message || 'Save failed.');
        return;
      }

      closeFormModal();
      showBanner('ok', data.message || (isUpdate ? 'Product updated.' : 'Product created.'), false);
      setTimeout(() => {
        if ($('pmBanner')?.classList.contains('ok')) hideBanner();
      }, 3500);
      await loadFilters();
      await loadProducts();
    } catch (err) {
      showFormFieldErrors(null, err.message || 'Network error while saving product.');
    } finally {
      saveBtn.disabled = false;
      saveBtn.textContent = origText;
    }
  }

  // ---- Details Drawer ----
  async function openDetailsDrawer(id) {
    if (!hasCustomer) return;
    state.currentDetailId = id;
    $('pmDrawerBody').innerHTML = '<div style="color:#64748B;font-size:0.85rem;">Loading product details...</div>';
    $('pmDrawerBackdrop').classList.add('open');

    try {
      const res = await fetch(`${API}?action=get&id=${encodeURIComponent(id)}`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success || !data.record) {
        throw new Error(data.message || 'Unable to load product details.');
      }
      const r = data.record;
      const row = (lbl, val) => `
        <div class="c360-pm-detail-row">
          <span class="lbl">${esc(lbl)}</span>
          <span class="val">${val !== null && val !== undefined && val !== '' ? esc(val) : '<span style="color:#94A3B8;font-weight:400;">&mdash;</span>'}</span>
        </div>`;

      $('pmDrawerTitle').textContent = `${r.product_code}`;
      $('pmDrawerBody').innerHTML = `
        <div class="c360-pm-detail-sec">
          <h4>Product Information</h4>
          ${row('Product Code', r.product_code)}
          ${row('Product Name', r.product_name)}
          ${row('Part No', r.part_no)}
          ${row('UOM', r.uom)}
          ${row('Grade', r.grade)}
        </div>
        <div class="c360-pm-detail-sec">
          <h4>Weights &amp; Standard Yield</h4>
          ${row('Net Weight (kg)', formatNumberPreserve(r.net_weight_kg))}
          ${row('Pour Weight (kg)', formatNumberPreserve(r.pour_weight_kg))}
          ${row('Scrap Weight (kg)', formatNumberPreserve(r.scrap_weight))}
          ${row('Standard Yield (%)', r.std_yield_pct !== null ? `${formatNumberPreserve(r.std_yield_pct)}%` : null)}
        </div>
        <div class="c360-pm-detail-sec">
          <h4>Audit Information</h4>
          ${row('Created By (User ID)', r.created_by)}
          ${row('Created At', formatDateTime(r.created_at))}
          ${row('Last Updated By (User ID)', r.updated_by)}
          ${row('Last Updated At', formatDateTime(r.updated_at))}
        </div>
      `;
    } catch (err) {
      $('pmDrawerBody').innerHTML = `<div style="color:#DC2626;font-size:0.85rem;">${esc(err.message)}</div>`;
    }
  }

  function closeDetailsDrawer() {
    $('pmDrawerBackdrop').classList.remove('open');
    state.currentDetailId = null;
  }

  // ---- Wire Events ----
  $('pmRefreshBtn')?.addEventListener('click', () => { loadFilters(); loadProducts(); });
  $('pmBannerRetryBtn')?.addEventListener('click', () => { loadFilters(); loadProducts(); });
  $('pmAddBtn')?.addEventListener('click', openAddModal);
  $('pmModalCloseBtn')?.addEventListener('click', closeFormModal);
  $('pmFormCancelBtn')?.addEventListener('click', closeFormModal);
  $('pmProductForm')?.addEventListener('submit', handleFormSubmit);
  $('pmDrawerCloseBtn')?.addEventListener('click', closeDetailsDrawer);
  $('pmDrawerDoneBtn')?.addEventListener('click', closeDetailsDrawer);
  $('pmDrawerEditBtn')?.addEventListener('click', () => {
    const id = state.currentDetailId;
    closeDetailsDrawer();
    if (id) openEditModal(id);
  });

  $('pmFormBackdrop')?.addEventListener('click', e => {
    if (e.target === $('pmFormBackdrop')) closeFormModal();
  });
  $('pmDrawerBackdrop')?.addEventListener('click', e => {
    if (e.target === $('pmDrawerBackdrop')) closeDetailsDrawer();
  });

  $('pmFilterForm')?.addEventListener('submit', e => {
    e.preventDefault();
    state.filters.search = $('pmGlobalSearch').value.trim();
    state.filters.product_code = $('pmFilterCode').value.trim();
    state.filters.product_name = $('pmFilterName').value.trim();
    state.filters.part_no = $('pmFilterPartNo').value.trim();
    state.filters.grade = $('pmFilterGrade').value;
    state.filters.uom = $('pmFilterUom').value;
    state.page = 1;
    loadProducts();
  });

  $('pmGlobalSearch')?.addEventListener('input', () => {
    clearTimeout(state.searchTimer);
    state.searchTimer = setTimeout(() => {
      state.filters.search = $('pmGlobalSearch').value.trim();
      state.page = 1;
      loadProducts();
    }, 350);
  });

  $('pmClearFiltersBtn')?.addEventListener('click', () => {
    $('pmFilterForm').reset();
    Object.keys(state.filters).forEach(k => { state.filters[k] = ''; });
    state.page = 1;
    loadProducts();
  });

  $('pmPageSizeSelect')?.addEventListener('change', e => {
    state.limit = parseInt(e.target.value, 10) || 25;
    state.page = 1;
    loadProducts();
  });

  $('pmPrevPageBtn')?.addEventListener('click', () => {
    if (state.page > 1) { state.page--; loadProducts(); }
  });
  $('pmNextPageBtn')?.addEventListener('click', () => {
    state.page++; loadProducts();
  });

  root.querySelectorAll('#pmTable thead th.sortable').forEach(th => {
    th.addEventListener('click', () => {
      const col = th.getAttribute('data-sort');
      if (state.sort_by === col) {
        state.sort_dir = state.sort_dir === 'ASC' ? 'DESC' : 'ASC';
      } else {
        state.sort_by = col;
        state.sort_dir = 'ASC';
      }
      state.page = 1;
      loadProducts();
    });
  });

  $('pmTableBody')?.addEventListener('click', e => {
    const btn = e.target.closest('button[data-action]');
    if (!btn) return;
    const action = btn.getAttribute('data-action');
    const id = parseInt(btn.getAttribute('data-id'), 10);
    if (!id) return;
    if (action === 'view') openDetailsDrawer(id);
    if (action === 'edit') openEditModal(id);
  });

  // Initial load
  loadFilters();
  loadProducts();
})();
