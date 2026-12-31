<?php
/**
 * Cost360 - Standard Cost Data View
 * Consolidates Product Master, Routing Master, and Sales Master information
 * for the currently active customer ONLY (read-only view, no costing calculations).
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? ($_SESSION['user_id'] ?? 0));
$role = getCurrentUserRole($authUserId);
$roleCode = strtoupper(trim((string)($role['role_code'] ?? '')));
$canView = isCmaAdmin($authUserId) || in_array($roleCode, ['CUSTOMER_ADMIN', 'AUDITOR'], true);
if (!$canView && $role && !empty($role['role_id'])) {
    try {
        $gp = getDbConnection();
        $stmt = $gp->prepare("
            SELECT 1 FROM public.role_menu rm
            JOIN public.menus m ON m.menu_id = rm.menu_id
            WHERE rm.role_id = :rid
              AND UPPER(TRIM(m.menu_code)) = 'STANDARD_COST_DATA'
              AND rm.is_active = TRUE
              AND rm.can_view = TRUE
            LIMIT 1
        ");
        $stmt->execute([':rid' => (int)$role['role_id']]);
        $canView = (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        $canView = false;
    }
}

if (!$canView) {
    echo '<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:1rem 1.25rem;color:#DC2626;font-size:0.9rem;">';
    echo '<strong>Access Denied:</strong> You do not have permission to view Standard Cost Data.';
    echo '</div>';
    return;
}

$hasSelectedCustomer = (!empty($activeCustomerId) && is_numeric($activeCustomerId) && (int)$activeCustomerId > 0);
$customerContextLabel = $hasSelectedCustomer
    ? ($activeCustomerName ?: ('Customer #' . (int)$activeCustomerId))
    : 'No customer selected';

$scdClientConfig = [
    'baseUrlPrefix' => $baseUrlPrefix,
    'apiEndpoint'   => $baseUrlPrefix . 'api/standard_cost_data_api.php',
    'customerId'    => $hasSelectedCustomer ? (int)$activeCustomerId : null,
    'customerName'  => $hasSelectedCustomer ? (string)$activeCustomerName : '',
    'defaultPageSize' => 25,
];
?>

<style>
.c360-scd-wrap { display: flex; flex-direction: column; gap: 1.1rem; padding-bottom: 2.2rem; min-width: 0; }
.c360-scd-header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; }
.c360-scd-breadcrumb { display: flex; align-items: center; gap: 0.4rem; font-size: 0.78rem; color: var(--c360-text-secondary, #587389); margin-bottom: 0.35rem; font-weight: 500; }
.c360-scd-breadcrumb a { color: var(--c360-royal-blue, #0077D7); text-decoration: none; }
.c360-scd-breadcrumb a:hover { text-decoration: underline; }
.c360-scd-title { margin: 0; font-size: 1.45rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); display: flex; align-items: center; gap: 0.55rem; }
.c360-scd-subtitle { font-size: 0.85rem; color: var(--c360-text-secondary, #587389); margin-top: 0.2rem; }
.c360-scd-actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.c360-scd-scope { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.34rem 0.7rem; border-radius: 6px; font-size: 0.78rem; background: #EFF6FF; border: 1px solid #BFDBFE; color: #1E40AF; }
.c360-scd-scope.warn { background: #FFFBEB; border-color: #FCD34D; color: #92400E; }

.c360-scd-btn { height: 34px; padding: 0 0.85rem; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; border: 1px solid var(--c360-border, #E2E8F0); background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; white-space: nowrap; }
.c360-scd-btn:hover:not(:disabled) { background: #F1F5F9; border-color: #CBD5E1; }
.c360-scd-btn:disabled { opacity: 0.55; cursor: not-allowed; }
.c360-scd-btn-primary { background: var(--c360-royal-blue, #0077D7); color: #FFFFFF; border-color: var(--c360-royal-blue, #0077D7); }
.c360-scd-btn-primary:hover:not(:disabled) { background: #0060B6; }

/* KPIs */
.c360-scd-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.85rem; }
@media (max-width: 1100px) { .c360-scd-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px)  { .c360-scd-kpis { grid-template-columns: 1fr; } }
.c360-scd-kpi { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; padding: 0.9rem 1.05rem; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); }
.c360-scd-kpi-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--c360-text-secondary, #587389); }
.c360-scd-kpi-val { font-size: 1.45rem; font-weight: 800; color: var(--c360-text-primary, #0E2942); margin-top: 0.2rem; font-variant-numeric: tabular-nums; }
.c360-scd-kpi-sub { font-size: 0.73rem; color: var(--c360-text-muted, #8CA2B3); margin-top: 0.12rem; }

/* Notice */
.c360-scd-notice { padding: 0.65rem 1rem; border-radius: 7px; font-size: 0.8rem; background: #FFFBEB; border: 1px solid #FDE68A; color: #92400E; }

/* Tabs */
.c360-scd-tabs { display: flex; gap: 0.35rem; border-bottom: 2px solid #E2E8F0; }
.c360-scd-tab { padding: 0.6rem 1.1rem; font-size: 0.83rem; font-weight: 700; color: #64748B; background: none; border: none; border-bottom: 2px solid transparent; margin-bottom: -2px; cursor: pointer; font-family: inherit; display: inline-flex; align-items: center; gap: 0.45rem; }
.c360-scd-tab:hover { color: #032A52; }
.c360-scd-tab.active { color: #0077D7; border-bottom-color: #0077D7; }
.c360-scd-tab-badge { display: inline-flex; align-items: center; justify-content: center; min-width: 20px; height: 18px; padding: 0 5px; border-radius: 999px; font-size: 0.69rem; background: #E2E8F0; color: #334155; }
.c360-scd-tab.active .c360-scd-tab-badge { background: #EBF4FC; color: #0077D7; }
.c360-scd-tab-badge.warn { background: #FEF3C7; color: #92400E; }

/* Filters */
.c360-scd-filter-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; padding: 0.95rem 1.05rem; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); }
.c360-scd-filter-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.65rem 0.8rem; align-items: end; }
@media (max-width: 1200px) { .c360-scd-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 820px)  { .c360-scd-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 520px)  { .c360-scd-filter-grid { grid-template-columns: 1fr; } }
.c360-scd-field { display: flex; flex-direction: column; gap: 0.25rem; min-width: 0; }
.c360-scd-field label { font-size: 0.72rem; font-weight: 600; color: var(--c360-text-secondary, #587389); }
.c360-scd-input, .c360-scd-select { width: 100%; height: 34px; padding: 0 0.65rem; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 6px; font-size: 0.8rem; background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; box-sizing: border-box; }
.c360-scd-input:focus, .c360-scd-select:focus { outline: none; border-color: #0077D7; box-shadow: 0 0 0 2px rgba(0,119,215,0.14); }

/* Table Card */
.c360-scd-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); overflow: hidden; }
.c360-scd-toolbar { padding: 0.7rem 1.05rem; border-bottom: 1px solid var(--c360-border, #E2E8F0); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.6rem; font-size: 0.78rem; color: #587389; }
.c360-scd-grid-wrap { width: 100%; overflow-x: auto; max-height: 60vh; overflow-y: auto; }
.c360-scd-table { border-collapse: separate; border-spacing: 0; width: max-content; min-width: 100%; font-size: 0.78rem; }
.c360-scd-table thead tr.grp-row th { position: sticky; top: 0; z-index: 4; padding: 0.42rem 0.65rem; font-size: 0.68rem; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; text-align: center; border-bottom: 1px solid rgba(255,255,255,0.2); border-right: 1px solid rgba(255,255,255,0.22); }
.c360-scd-table thead tr.grp-row th.grp-product { background: #032A52; color: #FFFFFF; }
.c360-scd-table thead tr.grp-row th.grp-routing { background: #0C4A6E; color: #E0F2FE; }
.c360-scd-table thead tr.grp-row th.grp-sales   { background: #064E3B; color: #D1FAE5; }
.c360-scd-table thead tr.grp-row th.grp-status  { background: #312E81; color: #E0E7FF; }

.c360-scd-table thead tr.col-row th { position: sticky; top: 28px; z-index: 3; background: #063D70; color: #FFFFFF; font-size: 0.7rem; font-weight: 600; padding: 0.55rem 0.68rem; border-bottom: 2px solid #021E3B; border-right: 1px solid rgba(255,255,255,0.12); white-space: nowrap; text-align: left; }
.c360-scd-table thead tr.col-row th.sortable { cursor: pointer; }
.c360-scd-table thead tr.col-row th.sortable:hover { background: #084C8D; }
.c360-scd-table thead tr.col-row th.num { text-align: right; }

.c360-scd-table tbody td { padding: 0.45rem 0.68rem; border-bottom: 1px solid #E2E8F0; border-right: 1px solid #F1F5F9; white-space: nowrap; color: #0E2942; background: #FFFFFF; }
.c360-scd-table tbody td.num { text-align: right; font-variant-numeric: tabular-nums; }
.c360-scd-table tbody td.code { font-family: var(--c360-font-mono, monospace); font-size: 0.75rem; font-weight: 600; }
.c360-scd-table tbody td.null { color: #94A3B8; }
.c360-scd-table tbody tr.data-row { cursor: pointer; }
.c360-scd-table tbody tr.data-row:nth-child(even) td { background: #FAFBFD; }
.c360-scd-table tbody tr.data-row:hover td { background: #EBF4FC; }
.c360-scd-empty { text-align: center !important; padding: 2.5rem 1.2rem !important; color: #64748B !important; white-space: normal !important; cursor: default !important; }

.c360-scd-badge { display: inline-flex; align-items: center; padding: 0.14rem 0.5rem; border-radius: 999px; font-size: 0.69rem; font-weight: 700; white-space: nowrap; }
.c360-scd-badge.ok { background: #DCFCE7; color: #166534; }
.c360-scd-badge.warn { background: #FEF3C7; color: #92400E; }
.c360-scd-badge.miss { background: #F1F5F9; color: #475569; }
.c360-scd-badge.err { background: #FEE2E2; color: #991B1B; }

/* Pagination Footer */
.c360-scd-footer { padding: 0.7rem 1.05rem; border-top: 1px solid #E2E8F0; background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.65rem; font-size: 0.78rem; color: #587389; }
.c360-scd-page-btn { min-width: 30px; height: 30px; padding: 0 0.55rem; border: 1px solid #E2E8F0; background: #FFFFFF; border-radius: 5px; font-size: 0.76rem; font-weight: 600; cursor: pointer; font-family: inherit; }
.c360-scd-page-btn:disabled { opacity: 0.45; cursor: not-allowed; }

/* Details Drawer */
.c360-scd-backdrop { display: none; position: fixed; inset: 0; background: rgba(2,30,59,0.52); z-index: 9998; justify-content: flex-end; }
.c360-scd-backdrop.open { display: flex; }
.c360-scd-drawer { background: #FFFFFF; width: 100%; max-width: 780px; height: 100%; display: flex; flex-direction: column; box-shadow: -8px 0 32px rgba(2,30,59,0.24); }
.c360-scd-drawer-head { background: #032A52; color: #FFFFFF; padding: 1rem 1.35rem; display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; }
.c360-scd-drawer-head h2 { margin: 0; font-size: 1.05rem; font-weight: 700; }
.c360-scd-drawer-sub { font-size: 0.76rem; color: rgba(255,255,255,0.78); margin-top: 0.18rem; }
.c360-scd-drawer-close { background: transparent; border: none; color: #FFFFFF; font-size: 1.45rem; cursor: pointer; line-height: 1; }
.c360-scd-drawer-body { padding: 1.1rem 1.3rem; overflow-y: auto; flex: 1; display: flex; flex-direction: column; gap: 1rem; }
.c360-scd-dsec { border: 1px solid #E2E8F0; border-radius: 7px; overflow: hidden; }
.c360-scd-dsec-title { padding: 0.5rem 0.85rem; background: #F8FAFC; border-bottom: 1px solid #E2E8F0; font-size: 0.74rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #032A52; }
.c360-scd-dgrid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0.65rem 0.9rem; padding: 0.8rem 0.85rem; }
@media (max-width: 600px) { .c360-scd-dgrid { grid-template-columns: 1fr; } }
.c360-scd-dk { font-size: 0.68rem; font-weight: 700; color: #64748B; text-transform: uppercase; }
.c360-scd-dv { font-size: 0.82rem; font-weight: 500; color: #0E2942; word-break: break-word; }
.c360-scd-drawer-foot { padding: 0.75rem 1.3rem; background: #F8FAFC; border-top: 1px solid #E2E8F0; display: flex; justify-content: flex-end; }
</style>

<div class="c360-scd-wrap" id="c360StandardCostData">

  <!-- HEADER -->
  <div class="c360-scd-header">
    <div>
      <div class="c360-scd-breadcrumb">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>dashboard.php">Home</a>
        <span>&rsaquo;</span>
        <span>Costing</span>
        <span>&rsaquo;</span>
        <span style="color:#0E2942;font-weight:700;">Standard Cost Data</span>
      </div>
      <h1 class="c360-scd-title">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="color:#0077D7;">
          <rect x="3" y="3" width="18" height="18" rx="2"></rect>
          <line x1="3" y1="9" x2="21" y2="9"></line>
          <line x1="9" y1="21" x2="9" y2="9"></line>
        </svg>
        Standard Cost Data
      </h1>
      <div class="c360-scd-subtitle">Consolidated Product, Routing and Sales Information</div>
    </div>
    <div class="c360-scd-actions">
      <span class="c360-scd-scope <?= $hasSelectedCustomer ? '' : 'warn' ?>">
        <span>Customer:</span>
        <strong><?= htmlspecialchars($customerContextLabel) ?></strong>
      </span>
      <button type="button" class="c360-scd-btn" id="scdRefreshBtn">Refresh</button>
    </div>
  </div>

  <?php if (!$hasSelectedCustomer): ?>
    <div class="c360-scd-notice">No active customer selected. Please select a customer context via <a href="<?= htmlspecialchars($baseUrlPrefix) ?>customer-selection.php" style="color:#92400E;font-weight:700;">Customer Selection</a> to view Standard Cost Data.</div>
  <?php else: ?>

  <!-- TABLE AVAILABILITY NOTICE (populated dynamically) -->
  <div class="c360-scd-notice" id="scdTableNotice" style="display:none;"></div>

  <!-- 4 LIVE KPI CARDS -->
  <div class="c360-scd-kpis">
    <div class="c360-scd-kpi" style="border-left:4px solid #0077D7;">
      <div class="c360-scd-kpi-label">Total Products</div>
      <div class="c360-scd-kpi-val" id="scdKpiTotal">&mdash;</div>
      <div class="c360-scd-kpi-sub">Rows in Product Master</div>
    </div>
    <div class="c360-scd-kpi" style="border-left:4px solid #0284C7;">
      <div class="c360-scd-kpi-label">Products with Routing</div>
      <div class="c360-scd-kpi-val" id="scdKpiRouting">&mdash;</div>
      <div class="c360-scd-kpi-sub">Matched by Product Code</div>
    </div>
    <div class="c360-scd-kpi" style="border-left:4px solid #059669;">
      <div class="c360-scd-kpi-label">Products with Sales</div>
      <div class="c360-scd-kpi-val" id="scdKpiSales">&mdash;</div>
      <div class="c360-scd-kpi-sub">Matched by Sales FG Code</div>
    </div>
    <div class="c360-scd-kpi" style="border-left:4px solid #3730A3;">
      <div class="c360-scd-kpi-label">Products with Complete Data</div>
      <div class="c360-scd-kpi-val" id="scdKpiComplete">&mdash;</div>
      <div class="c360-scd-kpi-sub">Product + Complete Routing + Sales</div>
    </div>
  </div>

  <!-- TABS -->
  <div class="c360-scd-tabs">
    <button type="button" class="c360-scd-tab active" data-tab="consolidated" id="scdTabConsolidated">
      Consolidated View <span class="c360-scd-tab-badge" id="scdBadgeConsolidated">0</span>
    </button>
    <button type="button" class="c360-scd-tab" data-tab="unmatched" id="scdTabUnmatched">
      Unmatched Records <span class="c360-scd-tab-badge warn" id="scdBadgeUnmatched">0</span>
    </button>
  </div>

  <!-- CONSOLIDATED TAB -->
  <div id="scdPanelConsolidated">
    <form class="c360-scd-filter-card" id="scdFilterForm" autocomplete="off">
      <div class="c360-scd-filter-grid">
        <div class="c360-scd-field">
          <label for="scdGlobalSearch">Global Search</label>
          <input type="text" id="scdGlobalSearch" class="c360-scd-input" placeholder="Product code, name, part no, grade...">
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterCode">Product Code</label>
          <input type="text" id="scdFilterCode" class="c360-scd-input" placeholder="Exact or partial code">
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterName">Product Name</label>
          <input type="text" id="scdFilterName" class="c360-scd-input" placeholder="Product name">
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterPartNo">Part Number</label>
          <input type="text" id="scdFilterPartNo" class="c360-scd-input" placeholder="Part number">
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterGrade">Grade</label>
          <select id="scdFilterGrade" class="c360-scd-select"><option value="">All Grades</option></select>
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterPlant">Plant / Location</label>
          <select id="scdFilterPlant" class="c360-scd-select"><option value="">All Plants</option></select>
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterRoutingStatus">Routing Status</label>
          <select id="scdFilterRoutingStatus" class="c360-scd-select">
            <option value="">All</option>
            <option value="Matched">Matched</option>
            <option value="Incomplete Routing Data">Incomplete Routing Data</option>
            <option value="No Routing">No Routing</option>
          </select>
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterSalesStatus">Sales Status</label>
          <select id="scdFilterSalesStatus" class="c360-scd-select">
            <option value="">All</option>
            <option value="Matched">Matched</option>
            <option value="No Sales">No Sales</option>
          </select>
        </div>
        <div class="c360-scd-field">
          <label for="scdFilterOverallStatus">Overall Status</label>
          <select id="scdFilterOverallStatus" class="c360-scd-select">
            <option value="">All</option>
            <option value="Matched">Matched</option>
            <option value="Incomplete Routing Data">Incomplete Routing Data</option>
            <option value="No Routing">No Routing</option>
            <option value="No Sales">No Sales</option>
            <option value="No Routing / No Sales">No Routing / No Sales</option>
          </select>
        </div>
        <div class="c360-scd-field">
          <label for="scdDateFrom">Sales Date From</label>
          <input type="date" id="scdDateFrom" class="c360-scd-input">
        </div>
        <div class="c360-scd-field">
          <label for="scdDateTo">Sales Date To</label>
          <input type="date" id="scdDateTo" class="c360-scd-input">
        </div>
        <div style="display:flex;gap:0.45rem;">
          <button type="submit" class="c360-scd-btn c360-scd-btn-primary" style="flex:1;justify-content:center;">Apply Filters</button>
          <button type="button" class="c360-scd-btn" id="scdClearFiltersBtn">Clear Filters</button>
        </div>
      </div>
    </form>

    <div class="c360-scd-card" style="margin-top:0.9rem;">
      <div class="c360-scd-toolbar">
        <span id="scdMetaText">Loading consolidated products...</span>
        <span style="font-size:0.74rem;">Click any row to inspect Product, Routing, and Sales details</span>
      </div>
      <div class="c360-scd-grid-wrap">
        <table class="c360-scd-table" id="scdTable">
          <thead>
            <tr class="grp-row">
              <th colspan="9" class="grp-product">Product Details</th>
              <th colspan="5" class="grp-routing">Routing Details</th>
              <th colspan="7" class="grp-sales">Sales Details</th>
              <th colspan="4" class="grp-status">Integration Status</th>
            </tr>
            <tr class="col-row">
              <th class="sortable" data-sort="product_code">Product Code</th>
              <th class="sortable" data-sort="product_name">Product Name</th>
              <th class="sortable" data-sort="part_no">Part Number</th>
              <th>UOM</th>
              <th class="sortable" data-sort="grade">Grade</th>
              <th class="num">Net Weight</th>
              <th class="num">Pour Weight</th>
              <th class="num">Scrap Weight</th>
              <th class="num">Std Yield (%)</th>

              <th>Plant / Location</th>
              <th class="num sortable" data-sort="operation_count">No. of Ops</th>
              <th class="num sortable" data-sort="total_op_time_hours">Total Op Time (Hrs)</th>
              <th>Routing Status</th>
              <th>Data Completeness</th>

              <th class="num sortable" data-sort="invoice_count">No. of Invoices</th>
              <th class="num sortable" data-sort="total_sales_qty">Total Sales Qty</th>
              <th class="num sortable" data-sort="weighted_avg_rate">Weighted Avg Rate</th>
              <th class="num sortable" data-sort="total_basic_amount">Total Basic Amt</th>
              <th class="num sortable" data-sort="total_invoice_amount">Total Invoice Amt</th>
              <th class="sortable" data-sort="latest_invoice_date">Latest Invoice Date</th>
              <th class="num">Customers</th>

              <th>Product Status</th>
              <th>Routing Status</th>
              <th>Sales Status</th>
              <th class="sortable" data-sort="overall_status">Overall Status</th>
            </tr>
          </thead>
          <tbody id="scdTableBody">
            <tr><td colspan="25" class="c360-scd-empty">Loading consolidated records...</td></tr>
          </tbody>
        </table>
      </div>
      <div class="c360-scd-footer">
        <div style="display:flex;align-items:center;gap:0.65rem;flex-wrap:wrap;">
          <span id="scdRangeText">Showing 0 of 0 records</span>
          <label style="display:inline-flex;align-items:center;gap:0.35rem;">
            Rows:
            <select id="scdPageSize" class="c360-scd-select" style="width:auto;height:30px;">
              <option value="25" selected>25</option>
              <option value="50">50</option>
              <option value="100">100</option>
              <option value="250">250</option>
            </select>
          </label>
        </div>
        <div style="display:flex;align-items:center;gap:0.3rem;">
          <button type="button" class="c360-scd-page-btn" id="scdFirstBtn" disabled>&laquo;</button>
          <button type="button" class="c360-scd-page-btn" id="scdPrevBtn" disabled>Prev</button>
          <span id="scdPageText" style="padding:0 0.45rem;font-weight:600;">Page 0 of 0</span>
          <button type="button" class="c360-scd-page-btn" id="scdNextBtn" disabled>Next</button>
          <button type="button" class="c360-scd-page-btn" id="scdLastBtn" disabled>&raquo;</button>
        </div>
      </div>
    </div>
  </div>

  <!-- UNMATCHED RECORDS TAB -->
  <div id="scdPanelUnmatched" style="display:none;flex-direction:column;gap:1rem;">
    <div class="c360-scd-card">
      <div class="c360-scd-toolbar">
        <strong>Unmatched Routing Records</strong>
        <span id="scdUnmatchedRoutingCount">0 records</span>
      </div>
      <div class="c360-scd-grid-wrap">
        <table class="c360-scd-table">
          <thead>
            <tr class="col-row">
              <th>Routing ID</th>
              <th>Product Code (Source)</th>
              <th>Op No</th>
              <th>Operation Name</th>
              <th>Plant / Location</th>
              <th class="num">Op Time</th>
              <th>Unit</th>
              <th class="num">Op Time (Hrs)</th>
              <th>Issue</th>
            </tr>
          </thead>
          <tbody id="scdUnmatchedRoutingBody">
            <tr><td colspan="9" class="c360-scd-empty">Loading unmatched routing records...</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="c360-scd-card">
      <div class="c360-scd-toolbar">
        <strong>Unmatched Sales Records</strong>
        <span id="scdUnmatchedSalesCount">0 records</span>
      </div>
      <div class="c360-scd-grid-wrap">
        <table class="c360-scd-table">
          <thead>
            <tr class="col-row">
              <th>Sales ID</th>
              <th>FG Code (Source)</th>
              <th>Invoice No</th>
              <th>Invoice Date</th>
              <th>Customer</th>
              <th class="num">Quantity</th>
              <th class="num">Per Unit Rate</th>
              <th class="num">Basic Amount</th>
              <th class="num">Invoice Amount</th>
              <th>Customer Part No</th>
              <th>Issue</th>
            </tr>
          </thead>
          <tbody id="scdUnmatchedSalesBody">
            <tr><td colspan="11" class="c360-scd-empty">Loading unmatched sales records...</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <?php endif; ?>
</div>

<!-- DETAILS DRAWER -->
<div class="c360-scd-backdrop" id="scdDrawerBackdrop" aria-hidden="true">
  <div class="c360-scd-drawer" role="dialog" aria-modal="true">
    <div class="c360-scd-drawer-head">
      <div>
        <h2 id="scdDrawerTitle">Product Details</h2>
        <div class="c360-scd-drawer-sub" id="scdDrawerSub">Consolidated source records</div>
      </div>
      <button type="button" class="c360-scd-drawer-close" id="scdDrawerClose">&times;</button>
    </div>
    <div class="c360-scd-drawer-body" id="scdDrawerBody"></div>
    <div class="c360-scd-drawer-foot">
      <button type="button" class="c360-scd-btn" id="scdDrawerFootClose">Close</button>
    </div>
  </div>
</div>

<script>
  window.C360_SCD_CONFIG = <?= json_encode($scdClientConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/standard_cost_data.js"></script>
