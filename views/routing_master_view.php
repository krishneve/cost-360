<?php
/**
 * Cost360 - Routing Master View
 * (views/routing_master_view.php)
 *
 * Enterprise Routing Master workspace scoped automatically to the global
 * organizational context (Company, Division, Financial Year/Period).
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? 0);
$menuCode = 'ROUTING_MASTER';

$canView   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('VIEW', $menuCode, $authUserId);
$canCreate = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('CREATE', $menuCode, $authUserId);
$canEdit   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EDIT', $menuCode, $authUserId);
$canDelete = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('DELETE', $menuCode, $authUserId);
$canExport = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EXPORT', $menuCode, $authUserId) || $canView;

if (!$canView) {
    echo '<div class="c360-scope-banner" style="background: #FEF2F2; border-color: #FECACA; color: #DC2626;">';
    echo '<strong>Access Denied:</strong> You do not have permission to view Routing Master.';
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
.c360-routing-container {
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
.c360-breadcrumb a {
  color: var(--c360-royal-blue);
  text-decoration: none;
}
.c360-breadcrumb a:hover {
  text-decoration: underline;
}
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
.c360-rt-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 1rem;
}
@media (max-width: 1024px) {
  .c360-rt-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 600px) {
  .c360-rt-kpi-grid { grid-template-columns: 1fr; }
}
.c360-rt-kpi-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 1rem 1.2rem;
  box-shadow: var(--c360-shadow-xs);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}
.c360-rt-kpi-title {
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--c360-text-secondary);
}
.c360-rt-kpi-val {
  font-size: 1.5rem;
  font-weight: 800;
  color: var(--c360-text-primary);
  margin: 0.28rem 0;
}
.c360-rt-kpi-sub {
  font-size: 0.73rem;
  font-weight: 600;
  color: var(--c360-text-secondary);
}

/* Filter Panel */
.c360-rt-filter-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 1rem 1.25rem;
  box-shadow: var(--c360-shadow-xs);
}
.c360-rt-filter-grid {
  display: grid;
  grid-template-columns: minmax(190px, 1.2fr) minmax(190px, 1.1fr) minmax(190px, 1.1fr) auto;
  gap: 0.85rem;
  align-items: end;
}
@media (max-width: 980px) {
  .c360-rt-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 600px) {
  .c360-rt-filter-grid { grid-template-columns: 1fr; }
}
.c360-field-group {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  position: relative;
}
.c360-field-label {
  font-size: 0.73rem;
  font-weight: 700;
  color: var(--c360-text-secondary);
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.c360-field-group .c360-input,
.c360-field-group .c360-select {
  width: 100%;
  height: 37px;
}

/* Searchable Combobox / Autocomplete Dropdown */
.c360-combo-wrap {
  position: relative;
  width: 100%;
}
.c360-combo-wrap .c360-input {
  padding-right: 2rem;
}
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
.c360-combo-option:hover {
  background: var(--c360-royal-blue-subtle);
  color: var(--c360-navy-dark);
}
.c360-combo-option small {
  color: var(--c360-text-muted);
  font-size: 0.75rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/* Table Card */
.c360-rt-table-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  overflow: hidden;
  box-shadow: var(--c360-shadow-card);
  position: relative;
}
.c360-rt-toolbar {
  padding: 0.85rem 1.25rem;
  border-bottom: 1px solid var(--c360-border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.75rem;
  background: #FFFFFF;
}
.c360-rt-toolbar-left {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  flex: 1;
  min-width: 260px;
  flex-wrap: wrap;
}
.c360-rt-global-search {
  position: relative;
  flex: 1;
  min-width: 240px;
  max-width: 420px;
}
.c360-rt-global-search input {
  width: 100%;
  height: 36px;
  padding-left: 2.2rem;
  padding-right: 2rem;
}
.c360-rt-global-search .c360-search-icon {
  position: absolute;
  left: 0.75rem;
  top: 50%;
  transform: translateY(-50%);
  color: var(--c360-text-muted);
  pointer-events: none;
}

.c360-rt-table-wrap {
  width: 100%;
  overflow-x: auto;
}
.c360-rt-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.84rem;
}
.c360-rt-table thead th {
  position: sticky;
  top: 0;
  z-index: 5;
  background: #F8FAFC;
  color: #334155;
  font-weight: 700;
  font-size: 0.73rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  padding: 0.75rem 0.9rem;
  border-bottom: 1px solid var(--c360-border);
  white-space: nowrap;
  cursor: pointer;
  user-select: none;
}
.c360-rt-table thead th.no-sort { cursor: default; }
.c360-rt-table thead th.sortable:hover { background: #EEF2F6; }
.c360-rt-table thead th.sort-asc::after { content: ' ▲'; font-size: 0.65rem; color: var(--c360-royal-blue); }
.c360-rt-table thead th.sort-desc::after { content: ' ▼'; font-size: 0.65rem; color: var(--c360-royal-blue); }
.c360-rt-table tbody td {
  padding: 0.72rem 0.9rem;
  border-bottom: 1px solid var(--c360-border-light);
  vertical-align: middle;
}
.c360-rt-table tbody tr.item-group-start td { border-top: 2px solid #E2E8F0; }
.c360-rt-table tbody tr.item-group-cont td { background: #FCFDFE; }
.c360-rt-table tbody tr:hover td { background: #F1F5F9; }

.c360-op-seq-pill {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 38px;
  padding: 0.18rem 0.55rem;
  border-radius: 6px;
  background: var(--c360-royal-blue-subtle);
  color: var(--c360-royal-blue);
  border: 1px solid #BFDBFE;
  font-family: var(--c360-font-mono);
  font-weight: 700;
  font-size: 0.8rem;
}
.c360-op-count-badge {
  display: inline-flex;
  align-items: center;
  margin-left: 0.35rem;
  padding: 0.12rem 0.45rem;
  border-radius: 999px;
  background: #E0F2FE;
  color: #0369A1;
  font-size: 0.7rem;
  font-weight: 700;
}
.c360-item-meta {
  font-size: 0.72rem;
  color: var(--c360-text-muted);
  margin-top: 0.15rem;
}

.c360-filter-pill {
  padding: 0.35rem 0.7rem;
  border-radius: var(--c360-radius-sm);
  border: 1px solid var(--c360-border);
  background: #FFFFFF;
  color: var(--c360-text-secondary);
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
}
.c360-filter-pill:hover { background: #F1F5F9; color: var(--c360-text-primary); }
.c360-filter-pill.active {
  background: var(--c360-royal-blue);
  color: #FFFFFF;
  border-color: var(--c360-royal-blue);
}

/* Loading Overlay */
.c360-loading-bar {
  display: none;
  height: 3px;
  width: 100%;
  background: linear-gradient(90deg, var(--c360-royal-blue), var(--c360-cyan), var(--c360-royal-blue));
  background-size: 200% 100%;
  animation: c360Progress 1.2s linear infinite;
}
.c360-loading-bar.active { display: block; }
@keyframes c360Progress {
  0% { background-position: 0% 0%; }
  100% { background-position: 200% 0%; }
}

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
.c360-page-btn.active {
  background: var(--c360-royal-blue);
  color: #FFFFFF;
  border-color: var(--c360-royal-blue);
}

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
  max-width: 880px;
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
.c360-readonly-box {
  height: 37px;
  padding: 0 0.75rem;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-sm);
  background: #F1F5F9;
  color: var(--c360-navy-deep);
  font-size: 0.84rem;
  font-weight: 700;
  display: flex;
  align-items: center;
}
.c360-ops-builder-table {
  width: 100%;
  border-collapse: collapse;
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: 6px;
  overflow: hidden;
}
.c360-ops-builder-table th {
  background: #F1F5F9;
  padding: 0.55rem 0.75rem;
  font-size: 0.73rem;
  text-transform: uppercase;
  color: #334155;
  border-bottom: 1px solid var(--c360-border);
}
.c360-ops-builder-table td {
  padding: 0.45rem 0.6rem;
  border-bottom: 1px solid var(--c360-border-light);
  vertical-align: middle;
}
.c360-ops-builder-table td .c360-input {
  width: 100%;
  height: 34px;
  font-size: 0.83rem;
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
.c360-detail-label {
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  color: var(--c360-text-muted);
}
.c360-detail-value {
  font-size: 0.86rem;
  font-weight: 700;
  color: var(--c360-text-primary);
  margin-top: 0.15rem;
  word-break: break-word;
}

/* Dropzone & Import Preview */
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
.c360-import-summary {
  display: flex;
  gap: 0.75rem;
  flex-wrap: wrap;
}
.c360-import-pill {
  padding: 0.35rem 0.75rem;
  border-radius: 6px;
  font-size: 0.8rem;
  font-weight: 700;
}

/* Toast Notifications */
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

<div class="c360-routing-container" id="c360RoutingContainer">

  <!-- TOP: HEADER & ADD BUTTON -->
  <div class="c360-page-header">
    <div>
      <div class="c360-breadcrumb">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>dashboard.php">Dashboard</a>
        <span>&rsaquo;</span>
        <span>Master Management</span>
        <span>&rsaquo;</span>
        <span style="color: var(--c360-text-primary); font-weight: 700;">Routing Master</span>
      </div>
      <h1 class="c360-header-title">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="color: var(--c360-royal-blue);">
          <circle cx="6" cy="6" r="3"></circle>
          <circle cx="18" cy="12" r="3"></circle>
          <circle cx="6" cy="18" r="3"></circle>
          <path d="M8.7 7.3L15.3 10.7"></path>
          <path d="M15.3 13.3L8.7 16.7"></path>
        </svg>
        Routing Master
        <span class="c360-badge c360-badge-cyan" id="rtTotalBadge" style="font-size: 0.76rem; padding: 0.15rem 0.55rem;">Loading...</span>
      </h1>
      <div class="c360-header-desc">
        Manage manufacturing operations and product routing sequences.
      </div>
    </div>

    <div style="display: flex; align-items: center; gap: 0.55rem; flex-wrap: wrap;">
      <span class="c360-scope-tag" title="Controlled by global organizational hierarchy">
        <span style="opacity: 0.7; margin-right: 4px;">Company:</span>
        <strong><?= htmlspecialchars($ctxCompanyCode ?: '—') ?></strong>
      </span>
      <?php if ($ctxDivisionCode !== ''): ?>
        <span class="c360-scope-tag" title="Controlled by global organizational hierarchy">
          <span style="opacity: 0.7; margin-right: 4px;">Division:</span>
          <strong><?= htmlspecialchars($ctxDivisionCode) ?></strong>
        </span>
      <?php endif; ?>
      <?php if ($ctxPeriodName !== ''): ?>
        <span class="c360-scope-tag" style="background: #F0FDF4; border-color: #BBF7D0; color: #15803D;" title="Selected financial year / period">
          <span style="opacity: 0.7; margin-right: 4px;">Period:</span>
          <strong><?= htmlspecialchars($ctxPeriodName) ?></strong>
        </span>
      <?php endif; ?>
      <?php if ($canCreate): ?>
        <button type="button" class="c360-btn-primary" id="btnOpenAddRouting" onclick="routingMaster.openAddModal()">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          Add Routing
        </button>
      <?php endif; ?>
    </div>
  </div>

  <!-- SECTION 1: FOUR SUMMARY CARDS -->
  <div class="c360-rt-kpi-grid">
    <div class="c360-rt-kpi-card" style="border-left: 4px solid var(--c360-royal-blue);">
      <div class="c360-rt-kpi-title">Total Routing Operations</div>
      <div class="c360-rt-kpi-val" id="kpiTotalOps">0</div>
      <div class="c360-rt-kpi-sub">Active operations in current scope</div>
    </div>
    <div class="c360-rt-kpi-card" style="border-left: 4px solid #059669;">
      <div class="c360-rt-kpi-title">Distinct Items</div>
      <div class="c360-rt-kpi-val" id="kpiDistinctItems" style="color: #059669;">0</div>
      <div class="c360-rt-kpi-sub">Unique items with routing steps</div>
    </div>
    <div class="c360-rt-kpi-card" style="border-left: 4px solid #7C3AED;">
      <div class="c360-rt-kpi-title">Distinct Products</div>
      <div class="c360-rt-kpi-val" id="kpiDistinctProducts" style="color: #7C3AED;">0</div>
      <div class="c360-rt-kpi-sub">Products matching active filters</div>
    </div>
    <div class="c360-rt-kpi-card" style="border-left: 4px solid #0284C7;">
      <div class="c360-rt-kpi-title">Total Operation Time</div>
      <div class="c360-rt-kpi-val" id="kpiTotalOpTime" style="color: #0284C7;">0</div>
      <div class="c360-rt-kpi-sub">Cumulative OP Time across results</div>
    </div>
  </div>

  <!-- SECTION 2: FILTER BAR (Location Code | Product Code | Item Code | Search | Reset) -->
  <div class="c360-rt-filter-card">
    <form id="routingFilterForm" onsubmit="event.preventDefault(); routingMaster.applyFilters();">
      <div class="c360-rt-filter-grid">
        <div class="c360-field-group">
          <label class="c360-field-label" for="filterLocationCode">Location Code</label>
          <select id="filterLocationCode" class="c360-select">
            <option value="">All Locations</option>
          </select>
        </div>

        <div class="c360-field-group">
          <label class="c360-field-label" for="filterProductCode">Product Code</label>
          <div class="c360-combo-wrap" data-combo="filterProduct">
            <input type="text" id="filterProductCode" class="c360-input" autocomplete="off" placeholder="Search or select product...">
            <button type="button" class="c360-combo-clear" id="clearFilterProduct" onclick="routingMaster.clearCombo('filterProductCode')" title="Clear">&times;</button>
            <div class="c360-combo-menu" id="filterProductMenu"></div>
          </div>
        </div>

        <div class="c360-field-group">
          <label class="c360-field-label" for="filterItemCode">Item Code</label>
          <div class="c360-combo-wrap" data-combo="filterItem">
            <input type="text" id="filterItemCode" class="c360-input" autocomplete="off" placeholder="Enter or select item code...">
            <button type="button" class="c360-combo-clear" id="clearFilterItem" onclick="routingMaster.clearCombo('filterItemCode')" title="Clear">&times;</button>
            <div class="c360-combo-menu" id="filterItemMenu"></div>
          </div>
        </div>

        <div style="display: flex; gap: 0.5rem; align-items: center;">
          <button type="submit" class="c360-btn-primary" style="height: 37px;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            Search
          </button>
          <button type="button" class="c360-btn-secondary" style="height: 37px;" onclick="routingMaster.resetFilters()">
            Reset
          </button>
        </div>
      </div>
    </form>
  </div>

  <!-- SECTION 3, 4 & 5: TOOLBAR + ROUTING TABLE + PAGINATION -->
  <div class="c360-rt-table-card">
    <div class="c360-loading-bar" id="rtLoadingBar"></div>

    <!-- SECTION 3: Global Search | Import Excel | Export Excel | Refresh -->
    <div class="c360-rt-toolbar">
      <div class="c360-rt-toolbar-left">
        <div class="c360-rt-global-search">
          <svg class="c360-search-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="rtGlobalSearch" class="c360-input" placeholder="Search across item no, item code, description, operation, plant..." oninput="routingMaster.onGlobalSearch(this.value)">
          <button type="button" class="c360-combo-clear" id="clearGlobalSearch" onclick="routingMaster.clearGlobalSearch()" title="Clear global search">&times;</button>
        </div>
      </div>

      <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
        <?php if ($canCreate): ?>
          <button type="button" class="c360-btn-secondary" style="height: 36px; font-size: 0.82rem;" onclick="routingMaster.openImportModal()">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
            Import Excel
          </button>
        <?php endif; ?>
        <?php if ($canExport): ?>
          <button type="button" class="c360-btn-secondary" style="height: 36px; font-size: 0.82rem;" onclick="routingMaster.exportExcel()">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
            Export Excel
          </button>
        <?php endif; ?>
        <button type="button" class="c360-btn-secondary" style="height: 36px; font-size: 0.82rem;" onclick="routingMaster.loadRecords()" title="Refresh routing records">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
          Refresh
        </button>
      </div>
    </div>

    <!-- SECTION 4: ROUTING OPERATIONS TABLE -->
    <div class="c360-rt-table-wrap">
      <table class="c360-rt-table" id="routingTable">
        <thead>
          <tr>
            <th class="sortable" data-sort="item_no" onclick="routingMaster.onSort('item_no')">Item No</th>
            <th class="sortable" data-sort="item_code" onclick="routingMaster.onSort('item_code')">Item Code</th>
            <th class="sortable" data-sort="item_desc" onclick="routingMaster.onSort('item_desc')">Item Description</th>
            <th class="sortable" data-sort="op_no" onclick="routingMaster.onSort('op_no')">OP No</th>
            <th class="sortable" data-sort="op_name" onclick="routingMaster.onSort('op_name')">Operation Name</th>
            <th class="sortable" data-sort="op_time" style="text-align: right;" onclick="routingMaster.onSort('op_time')">OP Time</th>
            <th class="sortable" data-sort="plant_name" onclick="routingMaster.onSort('plant_name')">Plant Name</th>
            <th class="no-sort" style="text-align: right;">Actions</th>
          </tr>
        </thead>
        <tbody id="routingTableBody">
          <tr>
            <td colspan="8" style="text-align: center; padding: 2.5rem; color: var(--c360-text-muted);">Loading routing records...</td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- SECTION 5: PAGINATION AND RECORD COUNT -->
    <div class="c360-grid-footer">
      <div style="display: flex; align-items: center; gap: 0.75rem;">
        <span id="rtPaginationInfo">Showing 0 to 0 of 0 records</span>
        <span style="opacity: 0.5;">|</span>
        <label style="display: flex; align-items: center; gap: 0.35rem;">
          <span>Per page:</span>
          <select id="rtPerPage" onchange="routingMaster.onPerPageChange(this.value)" style="border: 1px solid var(--c360-border); border-radius: 4px; padding: 0.2rem 0.4rem; font-size: 0.78rem; background: #FFF;">
            <option value="15">15</option>
            <option value="25" selected>25</option>
            <option value="50">50</option>
            <option value="100">100</option>
          </select>
        </label>
      </div>
      <div class="c360-pagination-controls" id="rtPaginationControls"></div>
    </div>
  </div>

</div>

<!-- MODAL 1: ADD / EDIT COMPLETE ROUTING BUNDLE -->
<div class="c360-modal-overlay" id="routingFormModal">
  <div class="c360-modal-dialog">
    <div class="c360-modal-header">
      <h3 id="rtModalTitle">Add Routing</h3>
      <button type="button" class="c360-modal-close-btn" onclick="routingMaster.closeFormModal()">&times;</button>
    </div>
    <form id="routingBundleForm" onsubmit="event.preventDefault(); routingMaster.saveRouting();">
      <div class="c360-modal-body">
        <input type="hidden" id="rtEditId" value="">

        <!-- Organizational Context (Company & Division Read-Only) -->
        <div class="c360-form-section">
          <div class="c360-form-section-title">
            <span>Organizational Context</span>
          </div>
          <div class="c360-form-grid-4">
            <div class="c360-field-group">
              <label class="c360-field-label">Company (Selected)</label>
              <div class="c360-readonly-box" id="rtReadonlyCompany"><?= htmlspecialchars($ctxCompanyCode ? ($ctxCompanyCode . ($ctxCompanyName ? ' — ' . $ctxCompanyName : '')) : '—') ?></div>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label">Division (Selected)</label>
              <div class="c360-readonly-box" id="rtReadonlyDivision"><?= htmlspecialchars($ctxDivisionCode ? ($ctxDivisionCode . ($ctxDivisionName ? ' — ' . $ctxDivisionName : '')) : 'All Divisions') ?></div>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="rtLocationCode">Location Code</label>
              <select id="rtLocationCode" class="c360-select">
                <option value="">-- Select Location --</option>
              </select>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="rtProductCode">Product Code</label>
              <div class="c360-combo-wrap" data-combo="modalProduct">
                <input type="text" id="rtProductCode" class="c360-input" autocomplete="off" placeholder="Search or enter product">
                <div class="c360-combo-menu" id="modalProductMenu"></div>
              </div>
            </div>
          </div>
        </div>

        <!-- Item Details -->
        <div class="c360-form-section">
          <div class="c360-form-section-title">
            <span>Item Details</span>
          </div>
          <div class="c360-form-grid-4">
            <div class="c360-field-group">
              <label class="c360-field-label" for="rtItemNo">Item No <span style="color:#DC2626;">*</span></label>
              <div class="c360-combo-wrap" data-combo="modalItem">
                <input type="text" id="rtItemNo" class="c360-input" autocomplete="off" required placeholder="e.g. FG10004">
                <div class="c360-combo-menu" id="modalItemMenu"></div>
              </div>
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="rtItemCode">Item Code</label>
              <input type="text" id="rtItemCode" class="c360-input" placeholder="Optional item code">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="rtItemDesc">Item Description</label>
              <input type="text" id="rtItemDesc" class="c360-input" placeholder="Item description">
            </div>
            <div class="c360-field-group">
              <label class="c360-field-label" for="rtPlantName">Plant Name</label>
              <input type="text" id="rtPlantName" class="c360-input" list="modalPlantList" placeholder="Optional plant name">
              <datalist id="modalPlantList"></datalist>
            </div>
          </div>
        </div>

        <!-- Manufacturing Operations -->
        <div class="c360-form-section">
          <div class="c360-form-section-title">
            <span>Manufacturing Operations</span>
            <div style="display: flex; align-items: center; gap: 0.5rem;">
              <label for="rtBundleTimeUnit" style="font-size: 0.74rem; color: var(--c360-text-secondary); font-weight: 700;">OPTime Unit:</label>
              <select id="rtBundleTimeUnit" class="c360-select" style="height: 30px; min-width: 130px; font-size: 0.76rem; padding: 0 0.5rem;">
                <option value="">-- Optional / Unset --</option>
                <option value="Seconds">Seconds</option>
                <option value="Minutes">Minutes</option>
                <option value="Hours">Hours</option>
              </select>
              <button type="button" class="c360-btn-secondary" style="height: 30px; font-size: 0.76rem; padding: 0 0.75rem;" onclick="routingMaster.addOperationRow()">
                + Add Operation
              </button>
            </div>
          </div>

          <div style="overflow-x: auto;">
            <table class="c360-ops-builder-table">
              <thead>
                <tr>
                  <th style="width: 110px;">OP No <span style="color:#DC2626;">*</span></th>
                  <th>Operation Name <span style="color:#DC2626;">*</span></th>
                  <th style="width: 150px;">OP Time</th>
                  <th style="width: 145px; text-align: center;">Action</th>
                </tr>
              </thead>
              <tbody id="rtOperationsBody"></tbody>
            </table>
          </div>
          <div style="font-size: 0.75rem; color: var(--c360-text-muted); margin-top: 0.5rem;">
            OP No controls the operation sequence (e.g., 10, 20, 30). OP Time accepts numeric values or may be left blank.
          </div>
        </div>

      </div>
      <div class="c360-modal-footer">
        <button type="button" class="c360-btn-secondary" onclick="routingMaster.closeFormModal()">Cancel</button>
        <button type="submit" class="c360-btn-primary" id="btnSaveRouting">Save Routing</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL 2: EDIT INDIVIDUAL OPERATION -->
<div class="c360-modal-overlay" id="routingSingleEditModal">
  <div class="c360-modal-dialog" style="max-width: 680px;">
    <div class="c360-modal-header">
      <h3 id="rtSingleModalTitle">Edit Operation</h3>
      <button type="button" class="c360-modal-close-btn" onclick="routingMaster.closeSingleEditModal()">&times;</button>
    </div>
    <form id="routingSingleForm" onsubmit="event.preventDefault(); routingMaster.saveSingleOperation();">
      <div class="c360-modal-body">
        <input type="hidden" id="rtSingleId" value="">
        <div class="c360-form-grid-4" style="grid-template-columns: repeat(2, minmax(0, 1fr));">
          <div class="c360-field-group">
            <label class="c360-field-label">Company (Read-only)</label>
            <div class="c360-readonly-box" id="rtSingleCompany">—</div>
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label">Division (Read-only)</label>
            <div class="c360-readonly-box" id="rtSingleDivision">—</div>
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleLocationCode">Location Code</label>
            <select id="rtSingleLocationCode" class="c360-select"></select>
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleProductCode">Product Code</label>
            <input type="text" id="rtSingleProductCode" class="c360-input" placeholder="Product code">
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleItemNo">Item No <span style="color:#DC2626;">*</span></label>
            <input type="text" id="rtSingleItemNo" class="c360-input" required>
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleItemCode">Item Code</label>
            <input type="text" id="rtSingleItemCode" class="c360-input">
          </div>
          <div class="c360-field-group" style="grid-column: span 2;">
            <label class="c360-field-label" for="rtSingleItemDesc">Item Description</label>
            <input type="text" id="rtSingleItemDesc" class="c360-input">
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleOpNo">OP No <span style="color:#DC2626;">*</span></label>
            <input type="number" min="1" step="1" id="rtSingleOpNo" class="c360-input" required>
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleOpName">Operation Name <span style="color:#DC2626;">*</span></label>
            <input type="text" id="rtSingleOpName" class="c360-input" required>
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleOpTime">OP Time</label>
            <input type="number" min="0" step="any" id="rtSingleOpTime" class="c360-input" placeholder="Optional">
          </div>
          <div class="c360-field-group">
            <label class="c360-field-label" for="rtSingleOpTimeUnit">OP Time Unit</label>
            <select id="rtSingleOpTimeUnit" class="c360-select">
              <option value="">-- Unspecified / Preserve --</option>
              <option value="Seconds">Seconds</option>
              <option value="Minutes">Minutes</option>
              <option value="Hours">Hours</option>
            </select>
          </div>
          <div class="c360-field-group" style="grid-column: span 2;">
            <label class="c360-field-label" for="rtSinglePlantName">Plant Name</label>
            <input type="text" id="rtSinglePlantName" class="c360-input" list="modalPlantList" placeholder="Optional">
          </div>
        </div>
      </div>
      <div class="c360-modal-footer" style="justify-content: space-between;">
        <button type="button" class="c360-btn-secondary" id="btnSwitchToBundleEdit" onclick="routingMaster.switchToBundleEdit()">Edit Complete Item Routing</button>
        <div style="display: flex; gap: 0.5rem;">
          <button type="button" class="c360-btn-secondary" onclick="routingMaster.closeSingleEditModal()">Cancel</button>
          <button type="submit" class="c360-btn-primary" id="btnSaveSingleOp">Save Operation</button>
        </div>
      </div>
    </form>
  </div>
</div>

<!-- MODAL 3: VIEW COMPLETE ROUTING & AUDIT DETAILS -->
<div class="c360-modal-overlay" id="routingViewModal">
  <div class="c360-modal-dialog" style="max-width: 840px;">
    <div class="c360-modal-header">
      <h3 id="rtViewTitle">Complete Item Routing</h3>
      <button type="button" class="c360-modal-close-btn" onclick="routingMaster.closeViewModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="rtViewBody"></div>
    <div class="c360-modal-footer" style="justify-content: space-between;">
      <div>
        <?php if ($canDelete): ?>
          <button type="button" class="c360-btn-danger-sm" id="btnViewDeleteComplete" style="height: 36px; padding: 0 0.9rem; display: none;">Delete Complete Routing</button>
        <?php endif; ?>
      </div>
      <div style="display: flex; gap: 0.5rem;">
        <?php if ($canEdit): ?>
          <button type="button" class="c360-btn-primary" id="btnViewToEdit" style="display: none;">Edit Complete Routing</button>
        <?php endif; ?>
        <button type="button" class="c360-btn-secondary" onclick="routingMaster.closeViewModal()">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- MODAL 4: EXPLICIT DELETE CONFIRMATION -->
<div class="c360-modal-overlay" id="routingDeleteModal">
  <div class="c360-modal-dialog" style="max-width: 540px;">
    <div class="c360-modal-header" style="background: #991B1B;">
      <h3 id="rtDeleteTitle">Confirm Deletion</h3>
      <button type="button" class="c360-modal-close-btn" onclick="routingMaster.closeDeleteModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <div id="rtDeleteBody"></div>
      <label id="rtDeleteConfirmCheckWrap" style="display: none; align-items: center; gap: 0.5rem; margin-top: 0.25rem; padding: 0.65rem 0.85rem; background: #FEF2F2; border: 1px solid #FECACA; border-radius: 6px; font-size: 0.83rem; font-weight: 600; color: #991B1B; cursor: pointer;">
        <input type="checkbox" id="rtDeleteExplicitCheck" onchange="routingMaster.onDeleteCheckChange()">
        <span>I explicitly confirm deleting the complete routing and all its operations.</span>
      </label>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="routingMaster.closeDeleteModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnConfirmDelete" style="background: #DC2626;" onclick="routingMaster.confirmDelete()">Confirm Delete</button>
    </div>
  </div>
</div>

<!-- MODAL 5: EXCEL IMPORT WITH PREVIEW & VALIDATION -->
<div class="c360-modal-overlay" id="routingImportModal">
  <div class="c360-modal-dialog" style="max-width: 1020px;">
    <div class="c360-modal-header">
      <h3>Upload Routing Excel / CSV</h3>
      <button type="button" class="c360-modal-close-btn" onclick="routingMaster.closeImportModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem;">
        <div style="font-size: 0.83rem; color: var(--c360-text-secondary);">
          Upload an <strong>.xlsx</strong> or <strong>.csv</strong> file. Imported rows will be scoped to Company <strong><?= htmlspecialchars($ctxCompanyCode ?: '—') ?></strong><?= $ctxDivisionCode !== '' ? ' / Division <strong>' . htmlspecialchars($ctxDivisionCode) . '</strong>' : '' ?>.
        </div>
        <button type="button" class="c360-btn-secondary" style="height: 32px; font-size: 0.78rem;" onclick="routingMaster.downloadTemplate()">
          Download Empty Template (.xlsx)
        </button>
      </div>

      <!-- Mandatory OPTime Unit Selector -->
      <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.75rem 0.95rem; background: #F8FAFC; border: 1px solid var(--c360-border); border-left: 4px solid #033665; border-radius: 6px;">
        <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
          <label for="rtImportTimeUnit" style="font-size: 0.82rem; font-weight: 700; color: #033665;">
            Select OPTime Unit <span style="color:#DC2626;">*</span>
          </label>
          <select id="rtImportTimeUnit" class="c360-select" style="min-width: 190px; height: 34px; font-weight: 600;" onchange="routingMaster.onImportUnitChange()">
            <option value="">-- Select OPTime Unit --</option>
            <option value="Seconds">Seconds</option>
            <option value="Minutes">Minutes</option>
            <option value="Hours">Hours</option>
          </select>
        </div>
        <div style="font-size: 0.76rem; color: var(--c360-text-secondary); font-weight: 500;">
          Selected unit applies to all OPTime values in this uploaded file. (Standard internal unit: <strong>Hours</strong>)
        </div>
      </div>

      <div id="rtImportUnitError" style="display: none; padding: 0.55rem 0.8rem; background: #FEF2F2; border: 1px solid #FECACA; color: #DC2626; border-radius: 6px; font-size: 0.8rem; font-weight: 600;"></div>

      <div class="c360-dropzone" id="rtImportDropzone" onclick="document.getElementById('rtImportFileInput').click()">
        <div style="font-weight: 700; color: var(--c360-text-primary);">Click to choose an Excel (.xlsx) or CSV file, or drag &amp; drop here</div>
        <div style="font-size: 0.78rem; color: var(--c360-text-muted); margin-top: 0.25rem;">
          Columns: <code>ItemNo</code>, <code>ItemCode</code>, <code>ItemDesc</code>, <code>OPNo</code>, <code>OPName</code>, <code>OPTime</code>, <code>Plant Name</code> &bull; Optional: <code>Location Code</code>, <code>Product Code</code>
        </div>
        <input type="file" id="rtImportFileInput" accept=".xlsx,.csv" style="display: none;" onchange="routingMaster.onImportFileSelected(this.files[0])">
      </div>

      <div id="rtSelectedFileBar" style="display: none; padding: 0.65rem 0.9rem; background: #F0F9FF; border: 1px solid #BAE6FD; border-radius: 6px; font-size: 0.82rem; justify-content: space-between; align-items: center;">
        <span>Selected file: <strong id="rtSelectedFileName"></strong></span>
        <button type="button" class="c360-btn-primary" id="btnPreviewImport" style="height: 32px; font-size: 0.8rem;" onclick="routingMaster.previewImportFile()">Preview &amp; Validate</button>
      </div>

      <div id="rtImportPreviewSection" style="display: none; flex-direction: column; gap: 0.75rem;">
        <div class="c360-import-summary" id="rtImportSummary"></div>
        <div style="font-size: 0.76rem; color: var(--c360-text-secondary); background: #F8FAFC; border: 1px solid var(--c360-border); padding: 0.45rem 0.75rem; border-radius: 6px;" id="rtImportUnitNotice">
          Selected unit applies to all OPTime values in this uploaded file.
        </div>
        <div class="table-responsive" style="max-height: 290px; overflow-y: auto;">
          <table class="c360-rt-table" style="font-size: 0.8rem;">
            <thead>
              <tr>
                <th>Row</th>
                <th>Location</th>
                <th>Product</th>
                <th>Item No</th>
                <th>Item Code</th>
                <th>OP No</th>
                <th>Operation Name</th>
                <th style="text-align: right;">OP Time</th>
                <th>Unit</th>
                <th style="text-align: right;">Time (Hours)</th>
                <th>Plant Name</th>
                <th>Validation</th>
              </tr>
            </thead>
            <tbody id="rtImportPreviewBody"></tbody>
          </table>
        </div>
        <label id="rtImportConfirmWrap" style="display: flex; align-items: center; gap: 0.5rem; padding: 0.65rem 0.85rem; background: #ECFDF5; border: 1px solid #A7F3D0; border-radius: 6px; font-size: 0.83rem; font-weight: 600; color: #065F46; cursor: pointer;">
          <input type="checkbox" id="rtImportConfirmCheck" onchange="routingMaster.onImportConfirmCheck()">
          <span id="rtImportConfirmLabel">I have reviewed the preview and confirm importing the valid routing rows.</span>
        </label>
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="routingMaster.closeImportModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnCommitImport" onclick="routingMaster.commitImport()" disabled>Confirm &amp; Import</button>
    </div>
  </div>
</div>

<!-- TOAST NOTIFICATION CONTAINER -->
<div class="c360-toast-container" id="rtToastContainer"></div>

<script>
window.cost360RoutingContext = {
  companyCode:  <?= json_encode($ctxCompanyCode) ?>,
  companyName:  <?= json_encode($ctxCompanyName) ?>,
  divisionCode: <?= json_encode($ctxDivisionCode) ?>,
  divisionName: <?= json_encode($ctxDivisionName) ?>,
  locationCode: <?= json_encode((string)($orgContext['location_code'] ?? '')) ?>,
  plantName:    <?= json_encode((string)($activePlantName ?? '')) ?>,
  periodName:   <?= json_encode($ctxPeriodName) ?>
};
window.cost360RoutingPermissions = {
  canView:   <?= $canView ? 'true' : 'false' ?>,
  canCreate: <?= $canCreate ? 'true' : 'false' ?>,
  canEdit:   <?= $canEdit ? 'true' : 'false' ?>,
  canDelete: <?= $canDelete ? 'true' : 'false' ?>,
  canExport: <?= $canExport ? 'true' : 'false' ?>
};
window.cost360BaseUrlPrefix = "<?= htmlspecialchars($baseUrlPrefix) ?>";
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/routing_master.js?v=<?= time() ?>"></script>
