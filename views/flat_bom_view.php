<?php
/**
 * Cost360 - Flat BOM Master View
 * (views/flat_bom_view.php)
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? 0);
$menuCode = 'FLAT_BOM_MASTER';

$canView   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('VIEW', $menuCode, $authUserId);
$canCreate = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('CREATE', $menuCode, $authUserId);
$canEdit   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EDIT', $menuCode, $authUserId);
$canDelete = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('DELETE', $menuCode, $authUserId);
$canExport = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EXPORT', $menuCode, $authUserId) || $canView;

if (!$canView) {
    echo '<div class="c360-scope-banner" style="background: #FEF2F2; border-color: #FECACA; color: #DC2626;">';
    echo '<strong>Access Denied:</strong> You do not have permission to view Flat BOM Master.';
    echo '</div>';
    return;
}

$ctxCompanyCode  = (string)($activeCompanyCode ?? '');
$ctxCompanyName  = (string)($activeCompanyName ?? '');
$ctxDivisionCode = (string)($orgContext['division_code'] ?? '');
$ctxDivisionName = (string)($activeDivisionName ?? '');
$ctxPeriodName   = (string)($activePeriodName ?? '');
?>

<link rel="stylesheet" href="<?= htmlspecialchars($baseUrlPrefix) ?>assets/css/cost360-core.css">
<style>
.c360-fb-container {
  display: flex;
  flex-direction: column;
  gap: 1.15rem;
  padding-bottom: 2rem;
}
.c360-page-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 1rem;
}
.c360-breadcrumb {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.78rem;
  color: var(--c360-text-secondary);
  margin-bottom: 0.35rem;
  font-weight: 500;
}
.c360-breadcrumb a { color: var(--c360-royal-blue); text-decoration: none; }
.c360-breadcrumb a:hover { text-decoration: underline; }
.c360-header-title {
  font-size: 1.45rem;
  font-weight: 800;
  color: var(--c360-navy-dark);
  margin: 0;
  display: flex;
  align-items: center;
  gap: 0.65rem;
}
.c360-header-desc {
  font-size: 0.85rem;
  color: var(--c360-text-secondary);
  margin-top: 0.25rem;
  line-height: 1.45;
}

/* KPI Grid */
.c360-fb-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 1rem;
}
@media (max-width: 1024px) { .c360-fb-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 600px) { .c360-fb-kpi-grid { grid-template-columns: 1fr; } }
.c360-fb-kpi-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 1rem 1.2rem;
  box-shadow: var(--c360-shadow-xs);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}
.c360-fb-kpi-title {
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--c360-text-secondary);
}
.c360-fb-kpi-val {
  font-size: 1.5rem;
  font-weight: 800;
  color: var(--c360-text-primary);
  margin: 0.28rem 0;
}
.c360-fb-kpi-sub { font-size: 0.73rem; font-weight: 600; color: var(--c360-text-secondary); }

/* Filters */
.c360-fb-filter-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 1rem 1.25rem;
  box-shadow: var(--c360-shadow-xs);
}
.c360-fb-filter-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(160px, 1fr)) auto;
  gap: 0.85rem;
  align-items: end;
}
@media (max-width: 1100px) { .c360-fb-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 600px) { .c360-fb-filter-grid { grid-template-columns: 1fr; } }

.c360-field-group { display: flex; flex-direction: column; gap: 0.3rem; position: relative; }
.c360-field-label {
  font-size: 0.73rem;
  font-weight: 700;
  color: var(--c360-text-secondary);
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.c360-field-group .c360-input,
.c360-field-group .c360-select { width: 100%; height: 37px; }
.c360-input[readonly] {
  background: #F1F5F9;
  color: var(--c360-navy-deep);
  font-weight: 600;
  cursor: not-allowed;
}

/* Searchable Combobox */
.c360-combo-wrap { position: relative; width: 100%; }
.c360-combo-wrap .c360-input { padding-right: 2rem; }
.c360-combo-clear {
  position: absolute;
  right: 0.55rem;
  top: 50%;
  transform: translateY(-50%);
  background: transparent;
  border: none;
  color: var(--c360-text-muted);
  cursor: pointer;
  font-size: 1rem;
  line-height: 1;
  padding: 0.15rem;
  display: none;
}
.c360-combo-clear.visible { display: block; }
.c360-combo-menu {
  position: absolute;
  top: calc(100% + 4px);
  left: 0;
  right: 0;
  max-height: 220px;
  overflow-y: auto;
  background: #FFFFFF;
  border: 1px solid var(--c360-border-hover);
  border-radius: var(--c360-radius-sm);
  box-shadow: var(--c360-shadow-lg);
  z-index: 60;
  display: none;
}
.c360-combo-menu.open { display: block; }
.c360-combo-option {
  padding: 0.5rem 0.75rem;
  font-size: 0.82rem;
  cursor: pointer;
  border-bottom: 1px solid var(--c360-border-light);
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}
.c360-combo-option:last-child { border-bottom: none; }
.c360-combo-option:hover { background: var(--c360-royal-blue-subtle); color: var(--c360-navy-dark); }
.c360-combo-option small {
  color: var(--c360-text-muted);
  font-size: 0.75rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/* Table Card & Toolbar */
.c360-fb-table-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  overflow: hidden;
  box-shadow: var(--c360-shadow-card);
  position: relative;
}
.c360-fb-toolbar {
  padding: 0.85rem 1.25rem;
  border-bottom: 1px solid var(--c360-border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.75rem;
  background: #FFFFFF;
}
.c360-fb-global-search {
  position: relative;
  flex: 1;
  min-width: 240px;
  max-width: 440px;
}
.c360-fb-global-search input { width: 100%; height: 36px; padding-left: 2.2rem; padding-right: 2rem; }
.c360-fb-global-search .c360-search-icon {
  position: absolute;
  left: 0.75rem;
  top: 50%;
  transform: translateY(-50%);
  color: var(--c360-text-muted);
  pointer-events: none;
}

.c360-fb-table-wrap { width: 100%; overflow-x: auto; }
.c360-fb-table { width: 100%; border-collapse: collapse; font-size: 0.82rem; }
.c360-fb-table thead th {
  position: sticky;
  top: 0;
  z-index: 5;
  background: #F8FAFC;
  color: #334155;
  font-weight: 700;
  font-size: 0.71rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  padding: 0.72rem 0.75rem;
  border-bottom: 1px solid var(--c360-border);
  white-space: nowrap;
  cursor: pointer;
  user-select: none;
}
.c360-fb-table thead th.no-sort { cursor: default; }
.c360-fb-table thead th.sortable:hover { background: #EEF2F6; }
.c360-fb-table thead th.sort-asc::after { content: ' ▲'; font-size: 0.65rem; color: var(--c360-royal-blue); }
.c360-fb-table thead th.sort-desc::after { content: ' ▼'; font-size: 0.65rem; color: var(--c360-royal-blue); }
.c360-fb-table tbody td {
  padding: 0.68rem 0.75rem;
  border-bottom: 1px solid var(--c360-border-light);
  vertical-align: middle;
}
.c360-fb-table tbody tr:hover td { background: #F1F5F9; }
.num-cell { text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; }

/* Loading Bar */
.c360-loading-bar {
  display: none;
  height: 3px;
  width: 100%;
  background: linear-gradient(90deg, var(--c360-royal-blue), var(--c360-cyan), var(--c360-royal-blue));
  background-size: 200% 100%;
  animation: c360FbProg 1.2s linear infinite;
}
.c360-loading-bar.active { display: block; }
@keyframes c360FbProg { 0% { background-position: 0% 0%; } 100% { background-position: 200% 0%; } }

/* Pagination */
.c360-grid-footer {
  padding: 0.75rem 1.25rem;
  background: #F8FAFC;
  border-top: 1px solid var(--c360-border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.75rem;
  font-size: 0.8rem;
  color: var(--c360-text-secondary);
}
.c360-pagination-controls { display: flex; align-items: center; gap: 0.25rem; }
.c360-page-btn {
  padding: 0.35rem 0.65rem;
  border: 1px solid var(--c360-border);
  background: #FFFFFF;
  border-radius: var(--c360-radius-sm);
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
  color: var(--c360-text-primary);
}
.c360-page-btn:hover:not(:disabled) { background: #F1F5F9; }
.c360-page-btn:disabled { opacity: 0.45; cursor: not-allowed; }
.c360-page-btn.active { background: var(--c360-royal-blue); color: #FFFFFF; border-color: var(--c360-royal-blue); }

/* Modals */
.c360-modal-overlay {
  position: fixed;
  inset: 0;
  background: rgba(2, 30, 59, 0.6);
  backdrop-filter: blur(2px);
  z-index: 9999;
  display: flex;
  align-items: center;
  justify-content: center;
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.2s ease;
}
.c360-modal-overlay.open { opacity: 1; pointer-events: auto; }
.c360-modal-dialog {
  background: #FFFFFF;
  border-radius: var(--c360-radius-md);
  width: 94%;
  max-width: 900px;
  box-shadow: var(--c360-shadow-popover);
  border: 1px solid var(--c360-border);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.c360-modal-header {
  padding: 1rem 1.4rem;
  background: var(--c360-navy-surface);
  color: #FFFFFF;
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.c360-modal-header h3 { margin: 0; font-size: 1.05rem; font-weight: 700; }
.c360-modal-close-btn {
  background: transparent;
  border: none;
  color: #FFFFFF;
  font-size: 1.35rem;
  cursor: pointer;
  line-height: 1;
  opacity: 0.85;
}
.c360-modal-close-btn:hover { opacity: 1; }
.c360-modal-body {
  padding: 1.3rem 1.4rem;
  max-height: 76vh;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 1.15rem;
}
.c360-modal-footer {
  padding: 0.85rem 1.4rem;
  background: #F8FAFC;
  border-top: 1px solid var(--c360-border);
  display: flex;
  justify-content: flex-end;
  gap: 0.6rem;
  flex-wrap: wrap;
}

.c360-form-section {
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-sm);
  padding: 1rem 1.1rem;
  background: #FAFBFD;
}
.c360-form-section-title {
  font-size: 0.77rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--c360-navy-deep);
  margin-bottom: 0.85rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-bottom: 1px solid var(--c360-border-light);
  padding-bottom: 0.45rem;
}
.c360-form-grid-4 {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
  gap: 0.85rem;
}
.c360-form-grid-3 {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
  gap: 0.85rem;
}
.c360-btn-danger-sm {
  padding: 0.32rem 0.65rem;
  font-size: 0.78rem;
  font-weight: 600;
  border-radius: 6px;
  cursor: pointer;
  background: #FFFFFF;
  color: #DC2626;
  border: 1px solid #FECACA;
}
.c360-btn-danger-sm:hover { background: #FEE2E2; }

.c360-weight-warn {
  display: none;
  margin-top: 0.65rem;
  padding: 0.55rem 0.85rem;
  border-radius: 6px;
  background: #FEF2F2;
  border: 1px solid #FECACA;
  color: #991B1B;
  font-size: 0.82rem;
  font-weight: 600;
}
.c360-weight-warn.show { display: block; }

.c360-detail-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: 0.75rem;
}
.c360-detail-item {
  background: #FFFFFF;
  border: 1px solid var(--c360-border-light);
  border-radius: 6px;
  padding: 0.55rem 0.75rem;
}
.c360-detail-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: var(--c360-text-muted); }
.c360-detail-value { font-size: 0.86rem; font-weight: 700; color: var(--c360-text-primary); margin-top: 0.15rem; word-break: break-word; }

.c360-dropzone {
  border: 2px dashed #CBD5E1;
  border-radius: var(--c360-radius-md);
  padding: 1.5rem 1.25rem;
  text-align: center;
  background: #F8FAFC;
  cursor: pointer;
  transition: all 0.2s;
}
.c360-dropzone:hover, .c360-dropzone.dragover {
  border-color: var(--c360-royal-blue);
  background: var(--c360-royal-blue-subtle);
}
.c360-import-summary { display: flex; gap: 0.75rem; flex-wrap: wrap; }
.c360-import-pill { padding: 0.35rem 0.75rem; border-radius: 6px; font-size: 0.8rem; font-weight: 700; }

.c360-toast-container {
  position: fixed;
  bottom: 1.5rem;
  right: 1.5rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  z-index: 10000;
}
.c360-toast {
  padding: 0.85rem 1.25rem;
  border-radius: var(--c360-radius-sm);
  box-shadow: var(--c360-shadow-lg);
  font-size: 0.84rem;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 0.65rem;
  min-width: 280px;
  max-width: 460px;
}
.c360-toast-success { background: #065F46; color: #FFFFFF; }
.c360-toast-error   { background: #991B1B; color: #FFFFFF; }
.c360-toast-warning { background: #92400E; color: #FFFFFF; }
.c360-toast-info    { background: #075985; color: #FFFFFF; }
</style>

<div class="c360-fb-container" id="c360FlatBomContainer">

  <!-- TOP: HEADER & ADD BUTTON -->
  <div class="c360-page-header">
    <div>
      <div class="c360-breadcrumb">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>dashboard.php">Dashboard</a>
        <span>&rsaquo;</span>
        <span>Master Management</span>
        <span>&rsaquo;</span>
        <span style="color: var(--c360-text-primary); font-weight: 700;">Flat BOM Master</span>
      </div>
      <h1 class="c360-header-title">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="color: var(--c360-royal-blue);">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
          <polyline points="14 2 14 8 20 8"></polyline>
          <line x1="8" y1="13" x2="16" y2="13"></line>
          <line x1="8" y1="17" x2="16" y2="17"></line>
        </svg>
        Flat BOM Master
        <span class="c360-badge c360-badge-cyan" id="fbTotalBadge" style="font-size: 0.76rem; padding: 0.15rem 0.55rem;">Loading...</span>
      </h1>
      <div class="c360-header-desc">
        Manage flat bill of materials, material specifications, party details and weight-based costing information.
      </div>
    </div>

    <div style="display: flex; align-items: center; gap: 0.55rem; flex-wrap: wrap;">
      <span class="c360-scope-tag">
        <span style="opacity: 0.7; margin-right: 4px;">Company:</span>
        <strong><?= htmlspecialchars($ctxCompanyCode ?: '—') ?></strong>
      </span>
      <?php if ($ctxDivisionCode !== ''): ?>
        <span class="c360-scope-tag">
          <span style="opacity: 0.7; margin-right: 4px;">Division:</span>
          <strong><?= htmlspecialchars($ctxDivisionCode) ?></strong>
        </span>
      <?php endif; ?>
      <?php if ($ctxPeriodName !== ''): ?>
        <span class="c360-scope-tag" style="background: #F0FDF4; border-color: #BBF7D0; color: #15803D;">
          <span style="opacity: 0.7; margin-right: 4px;">Period:</span>
          <strong><?= htmlspecialchars($ctxPeriodName) ?></strong>
        </span>
      <?php endif; ?>
      <?php if ($canCreate): ?>
        <button type="button" class="c360-btn-primary" id="btnAddFlatBom" onclick="flatBomMaster.openAddModal()">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          Add Flat BOM
        </button>
      <?php endif; ?>
    </div>
  </div>

  <!-- SECTION 1: DASHBOARD SUMMARY CARDS -->
  <div class="c360-fb-kpi-grid">
    <div class="c360-fb-kpi-card" style="border-left: 4px solid var(--c360-royal-blue);">
      <div class="c360-fb-kpi-title">Total BOM Items</div>
      <div class="c360-fb-kpi-val" id="kpiFbTotalItems">0</div>
      <div class="c360-fb-kpi-sub">Flat BOM records matching filters</div>
    </div>
    <div class="c360-fb-kpi-card" style="border-left: 4px solid #059669;">
      <div class="c360-fb-kpi-title">Distinct Products</div>
      <div class="c360-fb-kpi-val" id="kpiFbDistinctProducts" style="color: #059669;">0</div>
      <div class="c360-fb-kpi-sub">Unique products in current scope</div>
    </div>
    <div class="c360-fb-kpi-card" style="border-left: 4px solid #7C3AED;">
      <div class="c360-fb-kpi-title">Total Parties</div>
      <div class="c360-fb-kpi-val" id="kpiFbTotalParties" style="color: #7C3AED;">0</div>
      <div class="c360-fb-kpi-sub">Distinct supplier / customer parties</div>
    </div>
    <div class="c360-fb-kpi-card" style="border-left: 4px solid #0284C7;">
      <div class="c360-fb-kpi-title">Total Material Weight</div>
      <div class="c360-fb-kpi-val" id="kpiFbTotalWeight" style="color: #0284C7;">0</div>
      <div class="c360-fb-kpi-sub">Cumulative Gross Weight across results</div>
    </div>
  </div>

  <!-- SECTION 2: FILTERS (Plant | Product Type | Item No | Item Code | Search | Reset) -->
  <div class="c360-fb-filter-card">
    <form id="flatBomFilterForm" onsubmit="event.preventDefault(); flatBomMaster.applyFilters();">
      <div class="c360-fb-filter-grid">
        <div class="c360-field-group">
          <label class="c360-field-label" for="fbFilterPlant">Plant</label>
          <select id="fbFilterPlant" class="c360-select">
            <option value="">All Plants</option>
          </select>
        </div>

        <div class="c360-field-group">
          <label class="c360-field-label" for="fbFilterProductType">Product Type</label>
          <div class="c360-combo-wrap">
            <input type="text" id="fbFilterProductType" class="c360-input" autocomplete="off" placeholder="Select or type product type...">
            <button type="button" class="c360-combo-clear" id="clearFbProductType" onclick="flatBomMaster.clearCombo('fbFilterProductType')" title="Clear">&times;</button>
            <div class="c360-combo-menu" id="fbFilterProductTypeMenu"></div>
          </div>
        </div>

        <div class="c360-field-group">
          <label class="c360-field-label" for="fbFilterItemNo">Item No</label>
          <div class="c360-combo-wrap">
            <input type="text" id="fbFilterItemNo" class="c360-input" autocomplete="off" placeholder="Search or select item no...">
            <button type="button" class="c360-combo-clear" id="clearFbItemNo" onclick="flatBomMaster.clearCombo('fbFilterItemNo')" title="Clear">&times;</button>
            <div class="c360-combo-menu" id="fbFilterItemNoMenu"></div>
          </div>
        </div>

        <div class="c360-field-group">
          <label class="c360-field-label" for="fbFilterItemCode">Item Code</label>
          <div class="c360-combo-wrap">
            <input type="text" id="fbFilterItemCode" class="c360-input" autocomplete="off" placeholder="Enter or select item code...">
            <button type="button" class="c360-combo-clear" id="clearFbItemCode" onclick="flatBomMaster.clearCombo('fbFilterItemCode')" title="Clear">&times;</button>
            <div class="c360-combo-menu" id="fbFilterItemCodeMenu"></div>
          </div>
        </div>

        <div style="display: flex; gap: 0.5rem; align-items: center;">
          <button type="submit" class="c360-btn-primary" style="height: 37px;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            Search
          </button>
          <button type="button" class="c360-btn-secondary" style="height: 37px;" onclick="flatBomMaster.resetFilters()">
            Reset
          </button>
        </div>
      </div>
    </form>
  </div>

  <!-- SECTION 3, 4 & 5: TOOLBAR + TABLE + PAGINATION -->
  <div class="c360-fb-table-card">
    <div class="c360-loading-bar" id="fbLoadingBar"></div>

    <div class="c360-fb-toolbar">
      <div class="c360-fb-global-search">
        <svg class="c360-search-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="text" id="fbGlobalSearch" class="c360-input" placeholder="Search across plant, item no, item code, description, party, material..." oninput="flatBomMaster.onGlobalSearch(this.value)">
        <button type="button" class="c360-combo-clear" id="clearFbGlobalSearch" onclick="flatBomMaster.clearGlobalSearch()" title="Clear search">&times;</button>
      </div>

      <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
        <?php if ($canCreate): ?>
          <button type="button" class="c360-btn-secondary" style="height: 36px; font-size: 0.82rem;" onclick="flatBomMaster.openImportModal()">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
            Import Excel
          </button>
        <?php endif; ?>
        <?php if ($canExport): ?>
          <button type="button" class="c360-btn-secondary" style="height: 36px; font-size: 0.82rem;" onclick="flatBomMaster.exportExcel()">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
            Export Excel
          </button>
        <?php endif; ?>
        <button type="button" class="c360-btn-secondary" style="height: 36px; font-size: 0.82rem;" onclick="flatBomMaster.loadRecords()">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
          Refresh
        </button>
      </div>
    </div>

    <div class="c360-fb-table-wrap">
      <table class="c360-fb-table" id="flatBomTable">
        <thead>
          <tr>
            <th class="sortable" data-sort="plant" onclick="flatBomMaster.onSort('plant')">Plant</th>
            <th class="sortable" data-sort="item_no" onclick="flatBomMaster.onSort('item_no')">Item No</th>
            <th class="sortable" data-sort="item_code" onclick="flatBomMaster.onSort('item_code')">Item Code</th>
            <th class="sortable" data-sort="item_desc" onclick="flatBomMaster.onSort('item_desc')">Item Description</th>
            <th class="sortable" data-sort="product_type" onclick="flatBomMaster.onSort('product_type')">Product Type</th>
            <th class="sortable" data-sort="party_name" onclick="flatBomMaster.onSort('party_name')">Party Name</th>
            <th class="sortable" data-sort="material_type" onclick="flatBomMaster.onSort('material_type')">Material Type</th>
            <th class="sortable" data-sort="job_work" onclick="flatBomMaster.onSort('job_work')">Job Work</th>
            <th class="sortable" data-sort="automotive_non_automotive" onclick="flatBomMaster.onSort('automotive_non_automotive')">Automotive / Non Automotive</th>
            <th class="sortable" data-sort="rm_rate_per_kg" style="text-align: right;" onclick="flatBomMaster.onSort('rm_rate_per_kg')">RM Rate per KG</th>
            <th class="sortable" data-sort="gross_weight" style="text-align: right;" onclick="flatBomMaster.onSort('gross_weight')">Gross Weight</th>
            <th class="sortable" data-sort="net_weight" style="text-align: right;" onclick="flatBomMaster.onSort('net_weight')">Net Weight</th>
            <th class="sortable" data-sort="scrap_weight" style="text-align: right;" onclick="flatBomMaster.onSort('scrap_weight')">Scrap Weight</th>
            <th class="sortable" data-sort="total_qty" style="text-align: right;" onclick="flatBomMaster.onSort('total_qty')">Total Qty</th>
            <th class="sortable" data-sort="opening_stock_qty" style="text-align: right;" onclick="flatBomMaster.onSort('opening_stock_qty')">Opening Stock Qty</th>
            <th class="sortable" data-sort="closing_stock_qty" style="text-align: right;" onclick="flatBomMaster.onSort('closing_stock_qty')">Closing Stock Qty</th>
            <th class="sortable" data-sort="other_adjustments" style="text-align: right;" onclick="flatBomMaster.onSort('other_adjustments')">Other Adjustments</th>
            <th class="sortable" data-sort="production_derived" style="text-align: right; color: var(--c360-navy-deep);" onclick="flatBomMaster.onSort('production_derived')">Production (Derived)</th>
            <th class="no-sort" style="text-align: right;">Actions</th>
          </tr>
        </thead>
        <tbody id="flatBomTableBody">
          <tr>
            <td colspan="19" style="text-align: center; padding: 2.5rem; color: var(--c360-text-muted);">Loading Flat BOM records...</td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="c360-grid-footer">
      <div style="display: flex; align-items: center; gap: 0.75rem;">
        <span id="fbPaginationInfo">Showing 0 to 0 of 0 records</span>
        <span style="opacity: 0.5;">|</span>
        <label style="display: flex; align-items: center; gap: 0.35rem;">
          <span>Per page:</span>
          <select id="fbPerPage" onchange="flatBomMaster.onPerPageChange(this.value)" style="border: 1px solid var(--c360-border); border-radius: 4px; padding: 0.2rem 0.4rem; font-size: 0.78rem; background: #FFF;">
            <option value="15">15</option>
            <option value="25" selected>25</option>
            <option value="50">50</option>
            <option value="100">100</option>
          </select>
        </label>
      </div>
      <div class="c360-pagination-controls" id="fbPaginationControls"></div>
    </div>
  </div>

</div>

<!-- MODAL 1: ADD / EDIT FLAT BOM -->
<div class="c360-modal-overlay" id="flatBomFormModal">
  <div class="c360-modal-dialog">
    <div class="c360-modal-header">
      <h3 id="fbModalTitle">Add Flat BOM</h3>
      <button type="button" class="c360-modal-close-btn" onclick="flatBomMaster.closeFormModal()">&times;</button>
    </div>
    <form id="flatBomForm" onsubmit="event.preventDefault(); flatBomMaster.saveRecord();">
      <div class="c360-modal-body">
        <input type="hidden" id="fbEditId" value="">

        <!-- Section A: Item Information (integrated with Routing Master) -->
        <div class="c360-form-section">
          <div class="c360-form-section-title">
            <span>Section A: Item Information (Linked to Routing Master)</span>
            <span style="font-size: 0.72rem; font-weight: 600; color: var(--c360-text-secondary); text-transform: none;">
              Company: <?= htmlspecialchars($ctxCompanyCode ?: '—') ?><?= $ctxDivisionCode !== '' ? ' · Division: ' . htmlspecialchars($ctxDivisionCode) : '' ?>
            </span>
          </div>
          <div class="c360-form-grid-4">
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbPlant">Plant</label>
              <select id="fbPlant" class="c360-select" onchange="flatBomMaster.onModalPlantChange()">
                <option value="">-- Select Plant --</option>
              </select>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbItemNoSelect">Item No <span style="color:#DC2626;">*</span></label>
              <select id="fbItemNoSelect" class="c360-select" required onchange="flatBomMaster.onModalItemSelect(this.value)">
                <option value="">-- Select Item No from Routing --</option>
              </select>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbItemCode">Item Code (Auto)</label>
              <input type="text" id="fbItemCode" class="c360-input" readonly placeholder="Auto-filled from Routing Master">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbItemDesc">Item Description (Auto)</label>
              <input type="text" id="fbItemDesc" class="c360-input" readonly placeholder="Auto-filled from Routing Master">
            </div>
          </div>
        </div>

        <!-- Section B: Product Information -->
        <div class="c360-form-section">
          <div class="c360-form-section-title">
            <span>Section B: Product Information</span>
          </div>
          <div class="c360-form-grid-3">
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbProductType">Product Type</label>
              <div class="c360-combo-wrap">
                <input type="text" id="fbProductType" class="c360-input" autocomplete="off" placeholder="Select or enter product type">
                <div class="c360-combo-menu" id="fbProductTypeMenu"></div>
              </div>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbPartyName">Party Name</label>
              <div class="c360-combo-wrap">
                <input type="text" id="fbPartyName" class="c360-input" autocomplete="off" placeholder="Select or enter party name">
                <div class="c360-combo-menu" id="fbPartyNameMenu"></div>
              </div>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbMaterialType">Material Type</label>
              <div class="c360-combo-wrap">
                <input type="text" id="fbMaterialType" class="c360-input" autocomplete="off" placeholder="Select or enter material type">
                <div class="c360-combo-menu" id="fbMaterialTypeMenu"></div>
              </div>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbJobWork">Job Work</label>
              <div class="c360-combo-wrap">
                <input type="text" id="fbJobWork" class="c360-input" autocomplete="off" placeholder="Enter job work detail">
                <div class="c360-combo-menu" id="fbJobWorkMenu"></div>
              </div>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbAutoNonAuto">Automotive / Non Automotive</label>
              <div class="c360-combo-wrap">
                <input type="text" id="fbAutoNonAuto" class="c360-input" autocomplete="off" placeholder="Enter segment">
                <div class="c360-combo-menu" id="fbAutoNonAutoMenu"></div>
              </div>
            </div>
          </div>
        </div>

        <!-- Section C: Weight and Cost Information -->
        <div class="c360-form-section">
          <div class="c360-form-section-title">
            <span>Section C: Weight and Cost Information</span>
          </div>
          <div class="c360-form-grid-4">
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbRmRate">RM Rate per KG</label>
              <input type="number" min="0" step="any" id="fbRmRate" class="c360-input" placeholder="0.00" oninput="flatBomMaster.validateWeightsLive()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbGrossWeight">Gross Weight</label>
              <input type="number" min="0" step="any" id="fbGrossWeight" class="c360-input" placeholder="0.00" oninput="flatBomMaster.validateWeightsLive()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbNetWeight">Net Weight</label>
              <input type="number" min="0" step="any" id="fbNetWeight" class="c360-input" placeholder="0.00" oninput="flatBomMaster.validateWeightsLive()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbScrapWeight">Scrap Weight</label>
              <input type="number" min="0" step="any" id="fbScrapWeight" class="c360-input" placeholder="0.00" oninput="flatBomMaster.validateWeightsLive()">
            </div>
          </div>
          <div id="fbWeightWarn" class="c360-weight-warn"></div>
        </div>

        <!-- Section D: Quantity Reconciliation & Production (Derived) -->
        <div class="c360-form-section">
          <div class="c360-form-section-title">
            <span>Section D: Quantity Reconciliation &amp; Production (Derived)</span>
            <span style="font-size: 0.7rem; font-weight: 600; color: var(--c360-text-muted); text-transform: none;">
              Total Qty + Closing Stock Qty &minus; Opening Stock Qty &minus; Other Adjustments
            </span>
          </div>
          <div class="c360-form-grid-4">
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbDomesticQty">Domestic Qty</label>
              <input type="number" min="0" step="any" id="fbDomesticQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbJobworkQty">Jobwork Qty</label>
              <input type="number" min="0" step="any" id="fbJobworkQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbIutQty">IUT</label>
              <input type="number" min="0" step="any" id="fbIutQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbToolSalesQty">Tool Sales</label>
              <input type="number" min="0" step="any" id="fbToolSalesQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbExportQty">Export Qty</label>
              <input type="number" min="0" step="any" id="fbExportQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbScrapQty">Scrap Qty</label>
              <input type="number" min="0" step="any" id="fbScrapQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbStockTrfQty">Stock Trf Qty</label>
              <input type="number" min="0" step="any" id="fbStockTrfQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbTotalQty">Total Qty (Auto)</label>
              <input type="text" id="fbTotalQty" class="c360-input" value="0" readonly aria-readonly="true" tabindex="-1" title="Auto-calculated sum of applicable clearance quantities">
            </div>
          </div>
          <div class="c360-form-grid-4" style="margin-top: 0.85rem;">
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbOpeningStockQty">Opening Stock Qty</label>
              <input type="number" min="0" step="any" id="fbOpeningStockQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbClosingStockQty">Closing Stock Qty</label>
              <input type="number" min="0" step="any" id="fbClosingStockQty" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbOtherAdjustments">Other Adjustments</label>
              <input type="number" step="any" id="fbOtherAdjustments" class="c360-input" placeholder="0" oninput="flatBomMaster.recalculateProductionDerived()">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="fbProductionDerived" style="color: var(--c360-navy-deep);">Production (Derived) (Auto)</label>
              <input type="text" id="fbProductionDerived" class="c360-input" value="0" readonly aria-readonly="true" tabindex="-1" style="font-weight: 800; color: var(--c360-navy-deep); border-color: var(--c360-royal-blue); background: #EFF6FF;" title="Auto-calculated: Total Qty + Closing Stock Qty - Opening Stock Qty - Other Adjustments">
            </div>
          </div>
          <div id="fbQtyWarn" class="c360-weight-warn"></div>
        </div>

      </div>
      <div class="c360-modal-footer">
        <button type="button" class="c360-btn-secondary" onclick="flatBomMaster.closeFormModal()">Cancel</button>
        <button type="submit" class="c360-btn-primary" id="btnSaveFlatBom">Save</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL 2: VIEW FLAT BOM DETAILS -->
<div class="c360-modal-overlay" id="flatBomViewModal">
  <div class="c360-modal-dialog" style="max-width: 820px;">
    <div class="c360-modal-header">
      <h3 id="fbViewTitle">Flat BOM Details</h3>
      <button type="button" class="c360-modal-close-btn" onclick="flatBomMaster.closeViewModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="fbViewBody"></div>
    <div class="c360-modal-footer">
      <?php if ($canEdit): ?>
        <button type="button" class="c360-btn-primary" id="btnFbViewToEdit" style="display: none;">Edit</button>
      <?php endif; ?>
      <button type="button" class="c360-btn-secondary" onclick="flatBomMaster.closeViewModal()">Close</button>
    </div>
  </div>
</div>

<!-- MODAL 3: DELETE CONFIRMATION -->
<div class="c360-modal-overlay" id="flatBomDeleteModal">
  <div class="c360-modal-dialog" style="max-width: 500px;">
    <div class="c360-modal-header" style="background: #991B1B;">
      <h3>Confirm Delete</h3>
      <button type="button" class="c360-modal-close-btn" onclick="flatBomMaster.closeDeleteModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="fbDeleteBody"></div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="flatBomMaster.closeDeleteModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnConfirmFbDelete" style="background: #DC2626;" onclick="flatBomMaster.confirmDelete()">Delete</button>
    </div>
  </div>
</div>

<!-- MODAL 4: EXCEL IMPORT WITH PREVIEW & VALIDATION -->
<div class="c360-modal-overlay" id="flatBomImportModal">
  <div class="c360-modal-dialog" style="max-width: 1020px;">
    <div class="c360-modal-header">
      <h3>Import Flat BOM from Excel / CSV</h3>
      <button type="button" class="c360-modal-close-btn" onclick="flatBomMaster.closeImportModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem;">
        <div style="font-size: 0.83rem; color: var(--c360-text-secondary);">
          All 13 Flat BOM headers are validated, and <strong>Item No / Item Code / Item Description</strong> are verified against Routing Master.
        </div>
        <button type="button" class="c360-btn-secondary" style="height: 32px; font-size: 0.78rem;" onclick="flatBomMaster.downloadTemplate()">
          Download Empty Template (.xlsx)
        </button>
      </div>

      <div class="c360-dropzone" id="fbImportDropzone" onclick="document.getElementById('fbImportFileInput').click()">
        <div style="font-weight: 700; color: var(--c360-text-primary);">Click to select an Excel (.xlsx) or CSV file, or drag &amp; drop here</div>
        <div style="font-size: 0.75rem; color: var(--c360-text-muted); margin-top: 0.25rem;">
          Required headers: Plant, Item No, Item Code, Item Description, Product Type, Party Name, Material Type, Job Work, Automotive / Non Automotive, RM Rate per KG, Gross Weight, Net Weight, Scrap Weight
        </div>
        <input type="file" id="fbImportFileInput" accept=".xlsx,.csv" style="display: none;" onchange="flatBomMaster.onImportFileSelected(this.files[0])">
      </div>

      <div id="fbSelectedFileBar" style="display: none; padding: 0.65rem 0.9rem; background: #F0F9FF; border: 1px solid #BAE6FD; border-radius: 6px; font-size: 0.82rem; justify-content: space-between; align-items: center;">
        <span>Selected file: <strong id="fbSelectedFileName"></strong></span>
        <button type="button" class="c360-btn-primary" id="btnPreviewFbImport" style="height: 32px; font-size: 0.8rem;" onclick="flatBomMaster.previewImportFile()">Preview &amp; Validate</button>
      </div>

      <div id="fbImportPreviewSection" style="display: none; flex-direction: column; gap: 0.75rem;">
        <div class="c360-import-summary" id="fbImportSummary"></div>
        <div class="table-responsive" style="max-height: 290px; overflow-y: auto;">
          <table class="c360-fb-table" style="font-size: 0.78rem;">
            <thead>
              <tr>
                <th>Row</th>
                <th>Plant</th>
                <th>Item No</th>
                <th>Item Code</th>
                <th>Item Desc</th>
                <th>Product Type</th>
                <th>Party Name</th>
                <th>Material Type</th>
                <th>RM Rate</th>
                <th>Gross</th>
                <th>Net</th>
                <th>Scrap</th>
                <th>Total Qty</th>
                <th>Prod. (Derived)</th>
                <th>Validation</th>
              </tr>
            </thead>
            <tbody id="fbImportPreviewBody"></tbody>
          </table>
        </div>
        <label id="fbImportConfirmWrap" style="display: flex; align-items: center; gap: 0.5rem; padding: 0.65rem 0.85rem; background: #ECFDF5; border: 1px solid #A7F3D0; border-radius: 6px; font-size: 0.83rem; font-weight: 600; color: #065F46; cursor: pointer;">
          <input type="checkbox" id="fbImportConfirmCheck" onchange="flatBomMaster.onImportConfirmCheck()">
          <span id="fbImportConfirmLabel">I confirm importing the validated Flat BOM rows.</span>
        </label>
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="flatBomMaster.closeImportModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnCommitFbImport" onclick="flatBomMaster.commitImport()" disabled>Confirm &amp; Import</button>
    </div>
  </div>
</div>

<div class="c360-toast-container" id="fbToastContainer"></div>

<script>
window.cost360FlatBomContext = {
  companyCode:  <?= json_encode($ctxCompanyCode) ?>,
  divisionCode: <?= json_encode($ctxDivisionCode) ?>,
  plantName:    <?= json_encode((string)($activePlantName ?? '')) ?>
};
window.cost360FlatBomPermissions = {
  canView:   <?= $canView ? 'true' : 'false' ?>,
  canCreate: <?= $canCreate ? 'true' : 'false' ?>,
  canEdit:   <?= $canEdit ? 'true' : 'false' ?>,
  canDelete: <?= $canDelete ? 'true' : 'false' ?>,
  canExport: <?= $canExport ? 'true' : 'false' ?>
};
window.cost360BaseUrlPrefix = "<?= htmlspecialchars($baseUrlPrefix) ?>";
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/flat_bom.js?v=<?= time() ?>"></script>
