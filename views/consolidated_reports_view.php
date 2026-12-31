<?php
/**
 * Cost360 - Customer-Level Consolidated Reports Dashboard (CMA Admin)
 *
 * Strictly restricted to CMA Admin users (or roles explicitly granted
 * CONSOLIDATED_REPORTS VIEW permission). Consolidates customer-specific data
 * across all companies, divisions, authorized plants, financial years, and
 * periods without requiring an individual plant or period selection.
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? ($_SESSION['user_id'] ?? 0));
if (!canAccessConsolidatedReports($authUserId)) {
    echo '<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:1rem 1.25rem;color:#DC2626;font-size:0.9rem;">';
    echo '<strong>Access Denied:</strong> Consolidated Reports is restricted to CMA Admin and Customer Admin users, or explicitly authorized roles.';
    echo '</div>';
    return;
}

$hasSelectedCustomer = (!empty($activeCustomerId) && is_numeric($activeCustomerId) && (int)$activeCustomerId > 0);
$customerContextLabel = $hasSelectedCustomer
    ? ($activeCustomerName ?: ('Customer #' . (int)$activeCustomerId))
    : 'No customer selected';

$crClientConfig = [
    'baseUrlPrefix' => $baseUrlPrefix,
    'apiEndpoint'   => $baseUrlPrefix . 'api/consolidated_reports_api.php',
    'customerId'    => $hasSelectedCustomer ? (int)$activeCustomerId : null,
    'customerName'  => $hasSelectedCustomer ? (string)$activeCustomerName : '',
];
?>

<style>
.c360-cr-wrap { display: flex; flex-direction: column; gap: 1.15rem; padding-bottom: 2.25rem; min-width: 0; }
.c360-cr-header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; }
.c360-cr-breadcrumb { display: flex; align-items: center; gap: 0.4rem; font-size: 0.78rem; color: var(--c360-text-secondary, #587389); margin-bottom: 0.35rem; font-weight: 500; flex-wrap: wrap; }
.c360-cr-breadcrumb a { color: var(--c360-royal-blue, #0077D7); text-decoration: none; }
.c360-cr-breadcrumb a:hover { text-decoration: underline; }
.c360-cr-title { margin: 0; font-size: 1.48rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); display: flex; align-items: center; gap: 0.6rem; }
.c360-cr-subtitle { font-size: 0.85rem; color: var(--c360-text-secondary, #587389); margin-top: 0.25rem; }
.c360-cr-badge { display: inline-flex; align-items: center; padding: 0.2rem 0.6rem; border-radius: 999px; font-size: 0.68rem; font-weight: 700; letter-spacing: 0.04em; background: #E0E7FF; color: #3730A3; border: 1px solid #C7D2FE; text-transform: uppercase; }

.c360-cr-header-actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.c360-cr-scope-tag { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.36rem 0.75rem; background: #EFF6FF; border: 1px solid #BFDBFE; border-radius: 6px; font-size: 0.78rem; color: #1E40AF; }
.c360-cr-scope-tag.warn { background: #FFFBEB; border-color: #FCD34D; color: #92400E; }

.c360-cr-btn { height: 34px; padding: 0 0.85rem; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; border: 1px solid var(--c360-border, #E2E8F0); background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; white-space: nowrap; text-decoration: none; }
.c360-cr-btn:hover:not(:disabled) { background: #F1F5F9; border-color: #CBD5E1; }
.c360-cr-btn-primary { background: var(--c360-royal-blue, #0077D7); color: #FFFFFF; border-color: var(--c360-royal-blue, #0077D7); }
.c360-cr-btn-primary:hover:not(:disabled) { background: #0060B6; }

/* Filter Bar */
.c360-cr-filter-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; padding: 0.95rem 1.05rem; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); }
.c360-cr-filter-grid { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 0.7rem; align-items: end; }
@media (max-width: 1200px) { .c360-cr-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 640px)  { .c360-cr-filter-grid { grid-template-columns: 1fr; } }
.c360-cr-field { display: flex; flex-direction: column; gap: 0.25rem; min-width: 0; }
.c360-cr-field label { font-size: 0.72rem; font-weight: 600; color: var(--c360-text-secondary, #587389); }
.c360-cr-select { height: 34px; width: 100%; padding: 0 0.6rem; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 6px; font-size: 0.8rem; background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; }

/* Coverage Strip */
.c360-cr-coverage { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.65rem; padding: 0.7rem 1rem; border-radius: 8px; background: #F0F9FF; border: 1px solid #BAE6FD; color: #075985; font-size: 0.8rem; }
.c360-cr-coverage.warn { background: #FFFBEB; border-color: #FDE68A; color: #92400E; }
.c360-cr-coverage-pills { display: flex; flex-wrap: wrap; gap: 0.45rem; }
.c360-cr-pill { display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.2rem 0.55rem; border-radius: 999px; font-size: 0.72rem; font-weight: 600; background: #FFFFFF; border: 1px solid #CBD5E1; color: #0E2942; }
.c360-cr-pill.ok { background: #ECFDF5; border-color: #A7F3D0; color: #065F46; }
.c360-cr-pill.warn { background: #FFFBEB; border-color: #FDE68A; color: #92400E; }
.c360-cr-pill.muted { background: #F1F5F9; border-color: #CBD5E1; color: #475569; }

/* KPI Grid (Section A) */
.c360-cr-kpi-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 0.85rem; }
@media (max-width: 1200px) { .c360-cr-kpi-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 640px)  { .c360-cr-kpi-grid { grid-template-columns: 1fr; } }
.c360-cr-kpi-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; padding: 0.9rem 1rem; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); display: flex; flex-direction: column; gap: 0.22rem; min-width: 0; }
.c360-cr-kpi-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--c360-text-secondary, #587389); }
.c360-cr-kpi-val { font-size: 1.32rem; font-weight: 800; color: var(--c360-text-primary, #0E2942); font-variant-numeric: tabular-nums; line-height: 1.25; }
.c360-cr-kpi-sub { font-size: 0.72rem; color: var(--c360-text-muted, #8CA2B3); }

/* Section Cards */
.c360-cr-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); overflow: hidden; }
.c360-cr-card-head { padding: 0.85rem 1.05rem; border-bottom: 1px solid var(--c360-border, #E2E8F0); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.65rem; }
.c360-cr-card-title { margin: 0; font-size: 0.92rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); }
.c360-cr-card-sub { font-size: 0.75rem; color: var(--c360-text-secondary, #587389); }

.c360-cr-table-wrap { width: 100%; overflow-x: auto; }
.c360-cr-table { width: 100%; border-collapse: collapse; font-size: 0.8rem; }
.c360-cr-table th { background: #032A52; color: #FFFFFF; font-size: 0.71rem; font-weight: 600; padding: 0.6rem 0.75rem; text-align: left; white-space: nowrap; }
.c360-cr-table th.num, .c360-cr-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
.c360-cr-table td { padding: 0.55rem 0.75rem; border-bottom: 1px solid #E2E8F0; color: var(--c360-text-primary, #0E2942); white-space: nowrap; }
.c360-cr-table tbody tr:hover td { background: #F1F7FD; }
.c360-cr-empty { text-align: center; padding: 1.8rem 1rem !important; color: #64748B; font-size: 0.82rem; white-space: normal !important; }

.c360-cr-status { display: inline-flex; padding: 0.14rem 0.5rem; border-radius: 999px; font-size: 0.69rem; font-weight: 700; }
.c360-cr-status.approved { background: #DCFCE7; color: #166534; }
.c360-cr-status.partial, .c360-cr-status.pending { background: #FEF3C7; color: #92400E; }
.c360-cr-status.missing { background: #F1F5F9; color: #475569; }
.c360-cr-status.unmapped { background: #DBEAFE; color: #1E40AF; }

/* Trend Bars */
.c360-cr-bars { display: flex; flex-direction: column; gap: 0.45rem; padding: 0.9rem 1.05rem; }
.c360-cr-bar-row { display: grid; grid-template-columns: 120px 1fr 120px; align-items: center; gap: 0.75rem; font-size: 0.76rem; }
.c360-cr-bar-track { height: 12px; background: #E2E8F0; border-radius: 999px; overflow: hidden; }
.c360-cr-bar-fill { height: 100%; background: linear-gradient(90deg, #0077D7 0%, #0284C7 100%); border-radius: 999px; min-width: 2px; }

/* Section D Reports Hub */
.c360-cr-report-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.7rem; padding: 0.95rem 1.05rem; }
@media (max-width: 1100px) { .c360-cr-report-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px)  { .c360-cr-report-grid { grid-template-columns: 1fr; } }
.c360-cr-report-tile { border: 1px solid #E2E8F0; border-radius: 8px; padding: 0.75rem 0.9rem; background: #FFFFFF; cursor: pointer; text-align: left; font-family: inherit; transition: border-color 0.15s, background 0.15s; display: flex; flex-direction: column; gap: 0.25rem; }
.c360-cr-report-tile:hover { border-color: #0077D7; background: #F0F7FD; }
.c360-cr-report-tile.active { border-color: #0077D7; background: #EBF4FC; box-shadow: inset 0 0 0 1px #0077D7; }
.c360-cr-report-tile strong { font-size: 0.83rem; color: #0E2942; }
.c360-cr-report-tile span { font-size: 0.72rem; color: #64748B; }

.c360-cr-split { display: grid; grid-template-columns: 1.5fr 1fr; gap: 1rem; }
@media (max-width: 1024px) { .c360-cr-split { grid-template-columns: 1fr; } }
.c360-cr-drill-bar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.5rem; padding: 0.65rem 1.05rem; background: #F8FAFC; border-bottom: 1px solid #E2E8F0; font-size: 0.77rem; }
.c360-cr-drill-crumbs { display: flex; align-items: center; gap: 0.35rem; flex-wrap: wrap; }
.c360-cr-drill-link { background: none; border: none; color: #0077D7; font-weight: 600; cursor: pointer; padding: 0; font-family: inherit; font-size: 0.77rem; }
.c360-cr-drill-link:hover { text-decoration: underline; }
</style>

<div class="c360-cr-wrap" id="c360ConsolidatedReports">

  <!-- HEADER & BREADCRUMB -->
  <div class="c360-cr-header">
    <div>
      <div class="c360-cr-breadcrumb">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>organization-selection.php">Available Locations</a>
        <span>&rsaquo;</span>
        <span style="color: var(--c360-text-primary, #0E2942); font-weight: 700;">Consolidated Reports</span>
      </div>
      <h1 class="c360-cr-title">
        <svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="color: #3730A3;">
          <line x1="18" y1="20" x2="18" y2="10"></line>
          <line x1="12" y1="20" x2="12" y2="4"></line>
          <line x1="6" y1="20" x2="6" y2="14"></line>
        </svg>
        Consolidated Reports
        <span class="c360-cr-badge">CONSOLIDATED VIEW</span>
      </h1>
      <div class="c360-cr-subtitle">Customer-level view combining approved costing data across all authorized companies, plants, and financial periods.</div>
    </div>

    <div class="c360-cr-header-actions">
      <span class="c360-cr-scope-tag <?= $hasSelectedCustomer ? '' : 'warn' ?>">
        <span>Customer:</span>
        <strong><?= htmlspecialchars($customerContextLabel) ?></strong>
      </span>
      <a href="<?= htmlspecialchars($baseUrlPrefix) ?>organization-selection.php" class="c360-cr-btn">&larr; Available Locations</a>
      <button type="button" class="c360-cr-btn c360-cr-btn-primary" id="crRefreshBtn">Refresh</button>
    </div>
  </div>

  <?php if (!$hasSelectedCustomer): ?>
    <div class="c360-cr-coverage warn">
      <span>Please select a customer first via <a href="<?= htmlspecialchars($baseUrlPrefix) ?>customer-selection.php" style="color:#92400E;font-weight:700;">Customer Selection</a> to view Consolidated Reports.</span>
    </div>
  <?php else: ?>

  <!-- OPTIONAL FILTERS (Default: All) -->
  <form class="c360-cr-filter-card" id="crFilterForm">
    <div class="c360-cr-filter-grid">
      <div class="c360-cr-field">
        <label for="crFilterCompany">Company</label>
        <select id="crFilterCompany" class="c360-cr-select"><option value="">All Companies</option></select>
      </div>
      <div class="c360-cr-field">
        <label for="crFilterPlant">Plant</label>
        <select id="crFilterPlant" class="c360-cr-select"><option value="">All Plants</option></select>
      </div>
      <div class="c360-cr-field">
        <label for="crFilterFy">Financial Year</label>
        <select id="crFilterFy" class="c360-cr-select"><option value="">All Financial Years</option></select>
      </div>
      <div class="c360-cr-field">
        <label for="crFilterPeriod">Period</label>
        <select id="crFilterPeriod" class="c360-cr-select"><option value="">All Periods</option></select>
      </div>
      <div class="c360-cr-field">
        <label for="crFilterProduct">Product</label>
        <select id="crFilterProduct" class="c360-cr-select"><option value="">All Products</option></select>
      </div>
      <div style="display:flex;gap:0.45rem;">
        <button type="submit" class="c360-cr-btn c360-cr-btn-primary" style="flex:1;justify-content:center;">Apply</button>
        <button type="button" class="c360-cr-btn" id="crResetFiltersBtn">Reset</button>
      </div>
    </div>
  </form>

  <!-- DATA COVERAGE & VALIDATION STRIP -->
  <div class="c360-cr-coverage" id="crCoverageStrip">
    <span id="crCoverageText">Loading consolidated data coverage across plants and periods...</span>
    <div class="c360-cr-coverage-pills" id="crCoveragePills"></div>
  </div>

  <!-- A. OVERALL COST SUMMARY -->
  <div class="c360-cr-kpi-grid" aria-label="Overall Cost Summary">
    <div class="c360-cr-kpi-card" style="border-left: 4px solid #0077D7;">
      <div class="c360-cr-kpi-label">Total Material Cost</div>
      <div class="c360-cr-kpi-val" id="crKpiMaterial">&mdash;</div>
      <div class="c360-cr-kpi-sub">Approved material cost</div>
    </div>
    <div class="c360-cr-kpi-card" style="border-left: 4px solid #0284C7;">
      <div class="c360-cr-kpi-label">Total Labour Cost</div>
      <div class="c360-cr-kpi-val" id="crKpiLabour">&mdash;</div>
      <div class="c360-cr-kpi-sub">Approved labour cost</div>
    </div>
    <div class="c360-cr-kpi-card" style="border-left: 4px solid #7C3AED;">
      <div class="c360-cr-kpi-label">Total Production Overhead</div>
      <div class="c360-cr-kpi-val" id="crKpiOverhead">&mdash;</div>
      <div class="c360-cr-kpi-sub">Approved overhead cost</div>
    </div>
    <div class="c360-cr-kpi-card" style="border-left: 4px solid #032A52;">
      <div class="c360-cr-kpi-label">Total Manufacturing Cost</div>
      <div class="c360-cr-kpi-val" id="crKpiTotalMfg">&mdash;</div>
      <div class="c360-cr-kpi-sub">Material + Labour + Overhead</div>
    </div>
    <div class="c360-cr-kpi-card" style="border-left: 4px solid #059669;">
      <div class="c360-cr-kpi-label">Total Production Quantity</div>
      <div class="c360-cr-kpi-val" id="crKpiProdQty">&mdash;</div>
      <div class="c360-cr-kpi-sub">Combined produced quantity</div>
    </div>
  </div>

  <!-- B. PLANT-WISE COMPARISON -->
  <section class="c360-cr-card" id="crPlantSection">
    <div class="c360-cr-card-head">
      <div>
        <h2 class="c360-cr-card-title">B. Plant-wise Comparison</h2>
        <div class="c360-cr-card-sub">Compare manufacturing costs, production, and approval coverage across all authorized plants.</div>
      </div>
    </div>
    <div class="c360-cr-table-wrap">
      <table class="c360-cr-table">
        <thead>
          <tr>
            <th>Company</th>
            <th>Division</th>
            <th>Plant</th>
            <th class="num">Material Cost</th>
            <th class="num">Labour Cost</th>
            <th class="num">Overhead</th>
            <th class="num">Total Cost</th>
            <th class="num">TB Rows</th>
            <th class="num">Approved</th>
            <th>Coverage</th>
            <th>Drill-down</th>
          </tr>
        </thead>
        <tbody id="crPlantTableBody">
          <tr><td colspan="11" class="c360-cr-empty">Loading plant comparison...</td></tr>
        </tbody>
      </table>
    </div>
  </section>

  <!-- C. PERIOD-WISE ANALYSIS -->
  <div class="c360-cr-split">
    <section class="c360-cr-card">
      <div class="c360-cr-card-head">
        <div>
          <h2 class="c360-cr-card-title">C. Period-wise Analysis &amp; Cost Movement</h2>
          <div class="c360-cr-card-sub">Monthly trend, lock status, approval coverage, and previous-period movement.</div>
        </div>
      </div>
      <div class="c360-cr-bars" id="crTrendBars"></div>
      <div class="c360-cr-table-wrap">
        <table class="c360-cr-table">
          <thead>
            <tr>
              <th>Period</th>
              <th>FY</th>
              <th>Lock</th>
              <th class="num">Total Cost</th>
              <th class="num">vs Prev Period</th>
              <th class="num">TB Rows</th>
              <th>Status</th>
              <th>Drill-down</th>
            </tr>
          </thead>
          <tbody id="crPeriodTableBody">
            <tr><td colspan="8" class="c360-cr-empty">Loading period analysis...</td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="c360-cr-card">
      <div class="c360-cr-card-head">
        <div>
          <h2 class="c360-cr-card-title">Financial Year Comparison</h2>
          <div class="c360-cr-card-sub">Aggregated cost summary grouped by Indian FY (Apr&ndash;Mar).</div>
        </div>
      </div>
      <div class="c360-cr-table-wrap">
        <table class="c360-cr-table">
          <thead>
            <tr>
              <th>Financial Year</th>
              <th class="num">Periods</th>
              <th class="num">Locked</th>
              <th class="num">Total Cost</th>
              <th class="num">TB Rows</th>
            </tr>
          </thead>
          <tbody id="crFyTableBody">
            <tr><td colspan="5" class="c360-cr-empty">Loading FY comparison...</td></tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>

  <!-- D. CONSOLIDATED REPORTS HUB -->
  <section class="c360-cr-card">
    <div class="c360-cr-card-head">
      <div>
        <h2 class="c360-cr-card-title">D. Consolidated Reports</h2>
        <div class="c360-cr-card-sub">Select a report below to view consolidated customer data under the current filter scope.</div>
      </div>
      <div style="display:flex;gap:0.45rem;flex-wrap:wrap;">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>reconciliation.php" class="c360-cr-btn">Open Reconciliation Module</a>
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>quantity-reco.php" class="c360-cr-btn">Quantity Reco</a>
      </div>
    </div>
    <div class="c360-cr-report-grid" id="crReportTiles">
      <button type="button" class="c360-cr-report-tile active" data-report="product_cost"><strong>Product Cost Report</strong><span>Standard material, conversion &amp; total cost</span></button>
      <button type="button" class="c360-cr-report-tile" data-report="plant_cost_comparison"><strong>Plant Cost Comparison</strong><span>Cross-plant cost &amp; approval view</span></button>
      <button type="button" class="c360-cr-report-tile" data-report="inventory_valuation"><strong>Inventory Valuation</strong><span>Material quantity, rate &amp; valuation</span></button>
      <button type="button" class="c360-cr-report-tile" data-report="standard_vs_actual"><strong>Standard vs Actual Report</strong><span>Compare standard &amp; actual rates</span></button>
      <button type="button" class="c360-cr-report-tile" data-report="variance_analysis"><strong>Variance Analysis</strong><span>Favourable / unfavourable variances</span></button>
      <button type="button" class="c360-cr-report-tile" data-report="material_consumption"><strong>Material Consumption Report</strong><span>Consolidated material issue log</span></button>
      <button type="button" class="c360-cr-report-tile" data-report="reconciliation"><strong>Reconciliation Report</strong><span>TB closing vs mapped allocations</span></button>
    </div>
    <div style="padding:0.45rem 1.05rem;font-size:0.78rem;color:#475569;background:#F8FAFC;border-top:1px solid #E2E8F0;border-bottom:1px solid #E2E8F0;" id="crReportMeta">Loading report...</div>
    <div class="c360-cr-table-wrap">
      <table class="c360-cr-table" id="crReportTable">
        <thead id="crReportThead"></thead>
        <tbody id="crReportTbody"><tr><td class="c360-cr-empty">Select a report to load data.</td></tr></tbody>
      </table>
    </div>
  </section>

  <!-- DRILL-DOWN PANEL -->
  <section class="c360-cr-card" id="crDrilldownCard">
    <div class="c360-cr-card-head">
      <div>
        <h2 class="c360-cr-card-title">Drill-down: Underlying Records</h2>
        <div class="c360-cr-card-sub">Navigate Customer &rarr; Company &rarr; Plant &rarr; Financial Year &rarr; Period &rarr; Detailed Records.</div>
      </div>
      <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;">
        <select id="crDrillSource" class="c360-cr-select" style="width:auto;min-width:190px;">
          <option value="trial_balance">Trial Balance</option>
          <option value="trial_balance_mappings">Trial Balance Mappings</option>
          <option value="costing_allocation">Costing Allocations</option>
          <option value="material_transaction">Material Transactions</option>
          <option value="production_transaction">Production Transactions</option>
          <option value="standard_cost">Standard Cost</option>
        </select>
        <button type="button" class="c360-cr-btn" id="crLoadDrillBtn">Load Records</button>
      </div>
    </div>
    <div class="c360-cr-drill-bar">
      <div class="c360-cr-drill-crumbs" id="crDrillCrumbs">Consolidated Customer Data</div>
      <span id="crDrillCount" style="color:#64748B;">0 records</span>
    </div>
    <div class="c360-cr-table-wrap" style="max-height:360px;overflow-y:auto;">
      <table class="c360-cr-table">
        <thead id="crDrillThead"></thead>
        <tbody id="crDrillTbody"><tr><td class="c360-cr-empty">Click "Drill-down" on any plant or period above, or click "Load Records".</td></tr></tbody>
      </table>
    </div>
  </section>

  <?php endif; ?>
</div>

<script>
  window.C360_CONSOLIDATED_CONFIG = <?= json_encode($crClientConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/consolidated_reports.js"></script>
