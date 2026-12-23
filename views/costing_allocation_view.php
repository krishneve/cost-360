<?php
/**
 * COST360 - Dedicated Costing Allocation Review & Analysis Workspace
 */
require_once __DIR__ . '/../config/auth.php';
$authUserId = (int)($user['user_id'] ?? 0);
$canView = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId)
    || userHasPermission('VIEW', 'COSTING_ALLOCATION', $authUserId)
    || userHasPermission('VIEW', 'TB_MAPPING_MASTER', $authUserId)
    || userHasPermission('VIEW', 'MASTER_MANAGEMENT', $authUserId);
if (!$canView) {
    echo '<div class="c360-scope-banner" style="background:#FEF2F2;border-color:#FECACA;color:#DC2626;"><strong>Access Denied:</strong> You lack permission to view Costing Allocations.</div>';
    return;
}
?>
<link rel="stylesheet" href="<?= htmlspecialchars($baseUrlPrefix) ?>assets/css/cost360-core.css">
<style>
.c360-ca-wrap { display:flex; flex-direction:column; gap:1.15rem; padding-bottom:2rem; }
.c360-ca-kpi-grid { display:grid; grid-template-columns:repeat(5, minmax(0, 1fr)); gap:0.85rem; }
@media (max-width:1100px) { .c360-ca-kpi-grid { grid-template-columns:repeat(2, 1fr); } }
.c360-ca-kpi { background:#FFF; border:1px solid var(--c360-border); border-radius:8px; padding:0.9rem 1.05rem; box-shadow:var(--c360-shadow-sm); }
.c360-ca-kpi-lbl { font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--c360-text-muted); letter-spacing:0.04em; }
.c360-ca-kpi-val { font-size:1.45rem; font-weight:800; color:var(--c360-text-primary); margin-top:0.2rem; }
.c360-ca-filter-card { background:#FFF; border:1px solid var(--c360-border); border-radius:8px; padding:0.95rem 1.1rem; display:grid; grid-template-columns:repeat(auto-fit, minmax(165px, 1fr)); gap:0.65rem; align-items:end; }
.c360-ca-fg label { display:block; font-size:0.71rem; font-weight:700; color:var(--c360-text-secondary); margin-bottom:0.25rem; }
.c360-ca-fg input, .c360-ca-fg select { width:100%; height:32px; padding:0 0.5rem; border:1px solid var(--c360-border); border-radius:6px; font-size:0.8rem; background:#FFF; }
.c360-ca-card { background:#FFF; border:1px solid var(--c360-border); border-radius:8px; overflow:hidden; box-shadow:var(--c360-shadow-sm); }
.c360-ca-table { width:100%; border-collapse:collapse; font-size:0.8rem; min-width:1380px; }
.c360-ca-table th { background:#F1F5F9; padding:0.6rem 0.65rem; text-align:left; font-size:0.72rem; text-transform:uppercase; color:var(--c360-text-primary); border-bottom:2px solid #CBD5E1; white-space:nowrap; cursor:pointer; }
.c360-ca-table td { padding:0.55rem 0.65rem; border-bottom:1px solid #E2E8F0; vertical-align:middle; }
.c360-ca-group-start td { border-top:2px solid #CBD5E1; background:#FAFBFD; }
.c360-modal-overlay { display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:1rem; }
.c360-modal-overlay.open { display:flex; }
.c360-modal-dialog { background:#FFF; border-radius:10px; width:100%; max-width:680px; box-shadow:0 20px 50px rgba(0,0,0,0.25); overflow:hidden; }
.c360-modal-header { background:var(--c360-navy-dark, #033665); color:#FFF; padding:0.9rem 1.25rem; display:flex; justify-content:space-between; align-items:center; }
.c360-modal-body { padding:1.2rem; max-height:70vh; overflow-y:auto; font-size:0.84rem; }
.c360-modal-footer { padding:0.8rem 1.25rem; background:#F8FAFC; border-top:1px solid var(--c360-border); display:flex; justify-content:flex-end; gap:0.5rem; }
</style>

<div class="c360-ca-wrap">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem;">
    <div>
      <div style="font-size:0.78rem; color:var(--c360-text-secondary); margin-bottom:0.2rem;">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>dashboard.php" style="color:var(--c360-royal-blue); text-decoration:none;">Dashboard</a> &rsaquo; Master Management &rsaquo; <strong>Costing Allocation</strong>
      </div>
      <h1 style="margin:0; font-size:1.4rem; font-weight:800; color:var(--c360-text-primary);">Costing Allocation</h1>
    </div>
    <div style="display:flex; gap:0.5rem;">
      <button type="button" class="c360-btn-secondary" onclick="caPage.exportCsv()">Export CSV</button>
      <button type="button" class="c360-btn-primary" onclick="caPage.loadAllocations()">&#x21BB; Refresh</button>
    </div>
  </div>

  <!-- 5 Summary Cards -->
  <div class="c360-ca-kpi-grid">
    <div class="c360-ca-kpi" style="border-left:4px solid var(--c360-royal-blue);">
      <div class="c360-ca-kpi-lbl">Total Allocations</div>
      <div class="c360-ca-kpi-val" id="caKpiTotal">0</div>
    </div>
    <div class="c360-ca-kpi" style="border-left:4px solid #059669;">
      <div class="c360-ca-kpi-lbl">Total Allocated Amount</div>
      <div class="c360-ca-kpi-val" id="caKpiAmt" style="color:#059669;">₹0.00</div>
    </div>
    <div class="c360-ca-kpi" style="border-left:4px solid #0284C7;">
      <div class="c360-ca-kpi-lbl">Cost Centres Used</div>
      <div class="c360-ca-kpi-val" id="caKpiCcs" style="color:#0284C7;">0</div>
    </div>
    <div class="c360-ca-kpi" style="border-left:4px solid #16A34A;">
      <div class="c360-ca-kpi-lbl">Fully Allocated Records</div>
      <div class="c360-ca-kpi-val" id="caKpiFull" style="color:#16A34A;">0</div>
    </div>
    <div class="c360-ca-kpi" style="border-left:4px solid #D97706;">
      <div class="c360-ca-kpi-lbl">Pending / Draft</div>
      <div class="c360-ca-kpi-val" id="caKpiPending" style="color:#D97706;">0</div>
    </div>
  </div>

  <!-- 9 Filters -->
  <div class="c360-ca-filter-card">
    <div class="c360-ca-fg">
      <label>Company</label>
      <input type="text" id="caFilterCompany" value="<?= htmlspecialchars($activeCompanyCode ?: '') ?>" placeholder="Company Code" onchange="caPage.onFilterChange()">
    </div>
    <div class="c360-ca-fg">
      <label>Division</label>
      <select id="caFilterDivision" onchange="caPage.onFilterChange()"><option value="ALL">All Divisions</option></select>
    </div>
    <div class="c360-ca-fg">
      <label>Plant / Location</label>
      <select id="caFilterPlant" onchange="caPage.onFilterChange()"><option value="ALL">All Plants</option></select>
    </div>
    <div class="c360-ca-fg">
      <label>Financial Period</label>
      <select id="caFilterPeriod" onchange="caPage.onFilterChange()"><option value="ALL">All Periods</option></select>
    </div>
    <div class="c360-ca-fg">
      <label>Account Code</label>
      <input type="text" id="caFilterAccCode" placeholder="e.g. 5000012" oninput="caPage.onFilterDebounced()">
    </div>
    <div class="c360-ca-fg">
      <label>Account Name</label>
      <input type="text" id="caFilterAccName" placeholder="Search name..." oninput="caPage.onFilterDebounced()">
    </div>
    <div class="c360-ca-fg">
      <label>Costing Basis</label>
      <select id="caFilterCostingBasis" onchange="caPage.onFilterChange()"><option value="ALL">All Costing Basis</option></select>
    </div>
    <div class="c360-ca-fg">
      <label>Cost Centre</label>
      <select id="caFilterCostCentre" onchange="caPage.onFilterChange()"><option value="ALL">All Cost Centres</option></select>
    </div>
    <div class="c360-ca-fg">
      <label>Allocation Status</label>
      <select id="caFilterStatus" onchange="caPage.onFilterChange()">
        <option value="ALL">All Statuses</option>
        <option value="Saved">Saved</option>
        <option value="Approved">Approved</option>
        <option value="Draft">Draft</option>
      </select>
    </div>
    <div style="display:flex; gap:0.4rem;">
      <button type="button" class="c360-btn-secondary" style="height:32px; width:100%;" onclick="caPage.clearFilters()">Clear Filters</button>
    </div>
  </div>

  <!-- Table -->
  <div class="c360-ca-card">
    <div style="overflow-x:auto;">
      <table class="c360-ca-table">
        <thead>
          <tr>
            <th onclick="caPage.onSort('account_code')">Account Code</th>
            <th onclick="caPage.onSort('account_name')">Account Name</th>
            <th>P&amp;L Group</th>
            <th>Nature of Expense</th>
            <th>Costing Basis</th>
            <th onclick="caPage.onSort('location_code')">Plant</th>
            <th>Financial Period</th>
            <th style="text-align:right;">Original Closing</th>
            <th>Cost Centre</th>
            <th style="text-align:right;">Allocation %</th>
            <th style="text-align:right;" onclick="caPage.onSort('allocated_amount')">Allocated Amount</th>
            <th>Status</th>
            <th onclick="caPage.onSort('updated_at')">Updated At</th>
            <th>Updated By</th>
            <th style="text-align:center;">Action</th>
          </tr>
        </thead>
        <tbody id="caTableBody"></tbody>
      </table>
    </div>
    <div class="c360-grid-footer" style="padding:0.75rem 1rem; display:flex; justify-content:space-between; align-items:center; background:#F8FAFC; border-top:1px solid var(--c360-border); font-size:0.8rem;">
      <span id="caPaginationInfo">Showing 0 of 0 rows</span>
      <div id="caPaginationControls" style="display:flex; gap:0.3rem;"></div>
    </div>
  </div>
</div>

<!-- MODAL: ALLOCATION HISTORY -->
<div class="c360-modal-overlay" id="caHistoryModal">
  <div class="c360-modal-dialog">
    <div class="c360-modal-header">
      <h3 style="margin:0; font-size:1rem;">Costing Allocation History</h3>
      <button type="button" onclick="document.getElementById('caHistoryModal').classList.remove('open')" style="background:none;border:none;color:#FFF;font-size:1.3rem;cursor:pointer;">&times;</button>
    </div>
    <div class="c360-modal-body" id="caHistoryBody"></div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-primary" onclick="document.getElementById('caHistoryModal').classList.remove('open')">Close</button>
    </div>
  </div>
</div>

<script>
window.c360CostingAllocConfig = {
  apiUrl: <?= json_encode($baseUrlPrefix . 'api/costing_allocation_api.php') ?>,
  activePeriodId: <?= json_encode($activePeriodId ?? 'ALL') ?>
};
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/costing_allocation.js"></script>
