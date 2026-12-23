<?php
/**
 * Cost360 - Trial Balance Mapping Desk View
 * (views/tb_mapping_view.php)
 *
 * Provides:
 * - Trial Balance Mapping Desk with Customer, Company, FY & Period context
 * - Dynamic Summary Dashboard (6 KPIs + Mapping Progress Bar via action=summary)
 * - Plant-wise Trial Balance view tabs & Conso separation (action=plant_accounts)
 * - Sortable, searchable, filterable TB Mapping Table (Opening, Debit, Credit, Closing)
 * - Automatic Mapping Suggestions review with Confidence & Accept/Edit/Reject workflow
 * - 1:1 & 1:Many Cost Center split allocation modal with validate_allocations pre-check
 * - Bulk Mapping for unmapped accounts & full Mapping Version History / Audit trail
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? 0);
$menuCode = 'TB_MAPPING_MASTER';

$canView   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('VIEW', $menuCode, $authUserId) || userHasPermission('VIEW', 'MASTER_MANAGEMENT', $authUserId) || userHasPermission('VIEW', 'DATA_MANAGEMENT', $authUserId);
$canCreate = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('CREATE', $menuCode, $authUserId) || userHasPermission('CREATE', 'DATA_MANAGEMENT', $authUserId);
$canEdit   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EDIT', $menuCode, $authUserId) || userHasPermission('EDIT', 'DATA_MANAGEMENT', $authUserId);
$canDelete = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('DELETE', $menuCode, $authUserId) || userHasPermission('DELETE', 'DATA_MANAGEMENT', $authUserId);

if (!$canView) {
    echo '<div class="c360-scope-banner" style="background: #FEF2F2; border-color: #FECACA; color: #DC2626;">';
    echo '<strong>Access Denied:</strong> You do not have permission to view Trial Balance Mappings.';
    echo '</div>';
    return;
}

// Compute active Financial Year dynamically from selected period metadata
$computeFyFromPeriod = static function (?array $periodRow, ?string $fallbackName): string {
    if (!empty($periodRow['start_date'])) {
        $ts = strtotime((string)$periodRow['start_date']);
        if ($ts !== false) {
            $yr = (int)date('Y', $ts);
            $mo = (int)date('n', $ts);
            $fyStart = ($mo >= 4) ? $yr : ($yr - 1);
            return 'FY ' . $fyStart . '-' . substr((string)($fyStart + 1), -2);
        }
    }
    $name = (string)($periodRow['period_name'] ?? $fallbackName ?? '');
    if (preg_match('/(20\d{2}\s*[-–]\s*\d{2,4})/', $name, $m)) {
        return 'FY ' . preg_replace('/\s+/', '', $m[1]);
    }
    return $name !== '' ? $name : 'All Financial Years';
};

$periodsForJs = [];
$activePeriodRow = null;
if (!empty($availablePeriods) && is_array($availablePeriods)) {
    foreach ($availablePeriods as $per) {
        $pid = (int)($per['period_id'] ?? 0);
        if ($pid === (int)($activePeriodId ?? 0)) {
            $activePeriodRow = $per;
        }
        $periodsForJs[(string)$pid] = [
            'period_id'   => $pid,
            'period_name' => (string)($per['period_name'] ?? ('Period ' . $pid)),
            'start_date'  => (string)($per['start_date'] ?? ''),
            'end_date'    => (string)($per['end_date'] ?? ''),
            'fy_label'    => $computeFyFromPeriod($per, (string)($per['period_name'] ?? ''))
        ];
    }
}
$activeFyLabel = $computeFyFromPeriod($activePeriodRow, $activePeriodName ?? '');
?>

<link rel="stylesheet" href="<?= htmlspecialchars($baseUrlPrefix) ?>assets/css/cost360-core.css">
<style>
/* ============================================================
   TRIAL BALANCE MAPPING DESK STYLES
   ============================================================ */
.c360-tb-container {
  display: flex;
  flex-direction: column;
  gap: 1.15rem;
  padding-bottom: 2rem;
}

/* KPI Grid (6 Dashboard Cards) */
.c360-tb-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
  gap: 0.85rem;
}
.c360-tb-kpi-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 0.95rem 1.1rem;
  box-shadow: var(--c360-shadow-xs);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.c360-tb-kpi-card.clickable { cursor: pointer; }
.c360-tb-kpi-card.clickable:hover {
  border-color: var(--c360-royal-blue);
  box-shadow: var(--c360-shadow-sm);
}
.c360-tb-kpi-title {
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--c360-text-secondary);
}
.c360-tb-kpi-val {
  font-size: 1.4rem;
  font-weight: 800;
  color: var(--c360-text-primary);
  margin: 0.25rem 0;
}
.c360-tb-kpi-sub {
  font-size: 0.72rem;
  font-weight: 600;
}
.c360-inline-select {
  width: 100%;
  min-width: 125px;
  height: 28px;
  padding: 0 0.35rem;
  font-size: 0.74rem;
  border: 1px solid #CBD5E1;
  border-radius: 5px;
  background: #FFFFFF;
  color: #0F172A;
  font-family: inherit;
}
.c360-inline-select:focus {
  outline: none;
  border-color: var(--c360-royal-blue);
  box-shadow: 0 0 0 2px rgba(0, 119, 215, 0.15);
}
.c360-inline-select:disabled {
  background: #F8FAFC;
  color: #94A3B8;
  cursor: not-allowed;
}
tr.row-dirty td {
  background: #FFFBEB !important;
}
.c360-sticky-col-1 {
  position: sticky;
  left: 0;
  z-index: 3;
  background: #FFFFFF;
}
.c360-sticky-col-2 {
  position: sticky;
  left: 105px;
  z-index: 3;
  background: #FFFFFF;
  box-shadow: 2px 0 4px rgba(15, 23, 42, 0.05);
}
thead th.c360-sticky-col-1,
thead th.c360-sticky-col-2 {
  z-index: 6;
  background: #F1F5F9;
}
  display: flex;
  align-items: center;
  gap: 0.35rem;
}

/* Coverage Progress Card */
.c360-tb-progress-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 0.75rem 1.15rem;
  box-shadow: var(--c360-shadow-xs);
}
.c360-tb-progress-track {
  width: 100%;
  height: 9px;
  border-radius: 999px;
  background: #E2E8F0;
  overflow: hidden;
  margin-top: 0.45rem;
}
.c360-tb-progress-fill {
  height: 100%;
  width: 0%;
  border-radius: 999px;
  background: linear-gradient(90deg, #0077D7 0%, #059669 100%);
  transition: width 0.35s ease;
}

/* Plant-wise Tabs Bar */
.c360-tb-plant-bar {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 0.65rem 1rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.65rem;
  box-shadow: var(--c360-shadow-xs);
}
.c360-tb-plant-tabs {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  flex-wrap: wrap;
}
.c360-plant-tab {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.36rem 0.78rem;
  border-radius: var(--c360-radius-sm);
  border: 1px solid var(--c360-border);
  background: #F8FAFC;
  color: var(--c360-text-primary);
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}
.c360-plant-tab:hover {
  border-color: var(--c360-royal-blue);
  background: var(--c360-royal-blue-subtle);
}
.c360-plant-tab.active {
  background: var(--c360-navy-deep);
  border-color: var(--c360-navy-deep);
  color: #FFFFFF;
}
.c360-plant-count {
  font-size: 0.69rem;
  font-weight: 700;
  padding: 0.08rem 0.42rem;
  border-radius: 999px;
  background: rgba(2, 30, 59, 0.08);
  color: inherit;
}
.c360-plant-tab.active .c360-plant-count {
  background: rgba(255, 255, 255, 0.22);
}

/* Mapping Table Card */
.c360-tb-table-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  overflow: hidden;
  box-shadow: var(--c360-shadow-card);
}
.c360-tb-toolbar {
  padding: 0.8rem 1.15rem;
  border-bottom: 1px solid var(--c360-border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.65rem;
}
.c360-search-box {
  position: relative;
  display: inline-flex;
  align-items: center;
}
.c360-search-box .c360-search-icon {
  position: absolute;
  left: 0.65rem;
  color: var(--c360-text-secondary);
  pointer-events: none;
  opacity: 0.7;
}
.c360-search-box .c360-search-input {
  padding-left: 2rem;
  min-width: 220px;
}
.c360-filter-pill {
  height: 32px;
  padding: 0 0.72rem;
  border-radius: 999px;
  border: 1px solid var(--c360-border);
  background: #F8FAFC;
  color: var(--c360-text-secondary);
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}
.c360-filter-pill:hover {
  border-color: var(--c360-royal-blue);
  color: var(--c360-royal-blue);
  background: var(--c360-royal-blue-subtle);
}
.c360-filter-pill.active {
  background: var(--c360-navy-deep);
  border-color: var(--c360-navy-deep);
  color: #FFFFFF;
}

/* Sortable Table Headers */
.c360-th-sort {
  cursor: pointer;
  user-select: none;
  white-space: nowrap;
}
.c360-th-sort:hover { color: var(--c360-royal-blue); }
.c360-sort-arrow {
  display: inline-block;
  margin-left: 3px;
  font-size: 0.68rem;
  opacity: 0.55;
}
.c360-th-sort.active-sort .c360-sort-arrow {
  opacity: 1;
  color: var(--c360-royal-blue);
}

/* Visual Row Status Cues */
tr.tb-row-unmapped { background: #FFFDF7; }
tr.tb-row-unmapped td:first-child { border-left: 3px solid #D97706; }
tr.tb-row-pending { background: #F7FCFF; }
tr.tb-row-pending td:first-child { border-left: 3px solid #0284C7; }
tr.tb-row-invalid { background: #FEF2F2; }
tr.tb-row-invalid td:first-child { border-left: 3px solid #DC2626; }

/* Split Allocation Badges */
.c360-split-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  padding: 0.14rem 0.45rem;
  border-radius: 12px;
  background: #F3E8FF;
  border: 1px solid #E9D5FF;
  color: #7E22CE;
  font-size: 0.72rem;
  font-weight: 700;
  margin: 0.08rem 0.12rem;
}

/* Split Builder Row */
.c360-alloc-row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-bottom: 0.5rem;
  padding: 0.5rem 0.75rem;
  background: #F8FAFC;
  border: 1px solid #E2E8F0;
  border-radius: 6px;
}

/* Modal Overlay & Toast Styles */
.c360-modal-overlay {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  z-index: 9999;
  align-items: center;
  justify-content: center;
  padding: 1rem;
}
.c360-modal-overlay.open {
  display: flex;
}
.c360-modal-dialog {
  background: #FFFFFF;
  border-radius: 10px;
  width: 100%;
  max-width: 640px;
  box-shadow: 0 20px 50px rgba(0,0,0,0.25);
  overflow: hidden;
}
.c360-modal-header {
  background: var(--c360-navy-dark, #033665);
  color: #FFFFFF;
  padding: 0.95rem 1.35rem;
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.c360-modal-header h3 {
  margin: 0;
  font-size: 1.02rem;
  font-weight: 700;
}
.c360-modal-close-btn {
  background: transparent;
  border: none;
  color: #FFFFFF;
  font-size: 1.35rem;
  cursor: pointer;
  opacity: 0.85;
}
.c360-modal-body {
  padding: 1.25rem 1.35rem;
  color: var(--c360-text-primary);
  font-size: 0.86rem;
  max-height: 75vh;
  overflow-y: auto;
}
.c360-modal-footer {
  padding: 0.85rem 1.35rem;
  background: #F8FAFC;
  border-top: 1px solid var(--c360-border);
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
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
  padding: 0.8rem 1.2rem;
  border-radius: 6px;
  box-shadow: 0 10px 25px rgba(0,0,0,0.2);
  font-size: 0.84rem;
  font-weight: 600;
  color: #FFFFFF;
  min-width: 280px;
  max-width: 440px;
}
.c360-toast-success { background: #065F46; }
.c360-toast-error   { background: #991B1B; }
.c360-toast-warning { background: #92400E; }
.c360-toast-info    { background: #075985; }

/* Modal Validation Error Banner */
.c360-modal-error-banner {
  display: none;
  background: #FEF2F2;
  border: 1px solid #FECACA;
  color: #991B1B;
  border-radius: 6px;
  padding: 0.55rem 0.85rem;
  font-size: 0.8rem;
  font-weight: 600;
  margin-bottom: 0.85rem;
}
</style>

<div class="c360-tb-container" id="c360TbContainer">

  <!-- ERROR / DIAGNOSTIC BANNER (shown only on API / DB errors) -->
  <div id="tbErrorBanner" class="c360-scope-banner" style="display:none; background:#FEF2F2; border-color:#FECACA; color:#991B1B; justify-content:space-between; align-items:center; gap:1rem;">
    <div id="tbErrorMessage" style="font-weight:600;">Unable to load Trial Balance data.</div>
    <button type="button" class="c360-btn-secondary" onclick="tbDesk.loadMappingDesk()" style="border-color:#FCA5A5; color:#991B1B;">Retry</button>
  </div>

  <!-- PLANT-WISE TRIAL BALANCE TABS (action=plant_accounts) -->
  <div class="c360-tb-plant-bar" id="tbPlantTabsBar">
    <div style="display:flex; align-items:center; gap:0.65rem; flex-wrap:wrap;">
      <span style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:var(--c360-text-secondary); letter-spacing:0.04em;">Plant View:</span>
      <div class="c360-tb-plant-tabs" id="tbPlantTabsContainer">
        <button type="button" class="c360-plant-tab active" data-plant="ALL" onclick="tbDesk.onFilterPlant('ALL')">All Plants</button>
      </div>
    </div>
    <div style="font-size:0.74rem; color:var(--c360-text-secondary); font-weight:600;" id="tbPlantPrecedenceNote">
      Plant Overrides take precedence over Company Defaults per plant.
    </div>
  </div>

  <!-- MAPPING TABLE CARD -->
  <div class="c360-tb-table-card">
    <div class="c360-tb-toolbar">
      <!-- Search & Filters -->
      <div style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap;">
        <div class="c360-search-box" style="position: relative;">
          <svg class="c360-search-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="tbSearchInput" class="c360-search-input" placeholder="Search account code or name..." oninput="tbDesk.onSearch(this.value)">
        </div>

        <select id="tbPlantFilter" class="c360-mapping-select" style="width:auto; min-width:130px; height:34px; font-size:0.79rem;" onchange="tbDesk.onFilterPlant(this.value)">
          <option value="ALL">All Plants</option>
        </select>

        <select id="tbPlGroupFilter" class="c360-mapping-select" style="width:auto; min-width:155px; height:34px; font-size:0.79rem;" onchange="tbDesk.onFilterPlGroup(this.value)">
          <option value="ALL">All P&amp;L Groups</option>
        </select>

        <select id="tbCategoryFilter" class="c360-mapping-select" style="width:auto; min-width:140px; height:34px; font-size:0.79rem;" onchange="tbDesk.onFilterCategory(this.value)">
          <option value="ALL">All Account Types</option>
          <option value="Expense">Expense &amp; Overheads</option>
          <option value="Revenue">Revenue &amp; Income</option>
          <option value="Balance Sheet">Balance Sheet</option>
        </select>

        <button type="button" class="c360-filter-pill active" data-status="ALL" onclick="tbDesk.onFilterStatus('ALL', this)">All</button>
        <button type="button" class="c360-filter-pill" data-status="UNMAPPED" onclick="tbDesk.onFilterStatus('UNMAPPED', this)">Unmapped</button>
        <button type="button" class="c360-filter-pill" data-status="PARTIAL" onclick="tbDesk.onFilterStatus('PARTIAL', this)">Partially Mapped</button>
        <button type="button" class="c360-filter-pill" data-status="SUGGESTED" onclick="tbDesk.onFilterStatus('SUGGESTED', this)">Suggested</button>
        <button type="button" class="c360-filter-pill" data-status="PENDING" onclick="tbDesk.onFilterStatus('PENDING', this)">Pending Review</button>
        <button type="button" class="c360-filter-pill" data-status="APPROVED" onclick="tbDesk.onFilterStatus('APPROVED', this)">Approved</button>
        <button type="button" class="c360-filter-pill" data-status="MAPPED" onclick="tbDesk.onFilterStatus('MAPPED', this)">Fully Mapped</button>
        <button type="button" class="c360-filter-pill" data-status="FULLY_CLASSIFIED" onclick="tbDesk.onFilterStatus('FULLY_CLASSIFIED', this)">Fully Classified (6M)</button>
        <button type="button" class="c360-filter-pill" data-status="INACTIVE_REF" onclick="tbDesk.onFilterStatus('INACTIVE_REF', this)" style="color:#B45309;">Inactive Refs</button>
      </div>

      <!-- Actions -->
      <div style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap;">
        <?php if ($canEdit): ?>
          <button type="button" class="c360-btn-primary" id="btnSaveInlineChanges" onclick="tbDesk.saveAllInlineChanges()" disabled style="height: 34px; font-size: 0.78rem;" title="Save all inline row changes">
            Save All (<span id="tbInlineDirtyCount">0</span>)
          </button>
          <button type="button" class="c360-btn-primary" id="btnSaveCostingAllocation" onclick="tbDesk.saveAllCostingAllocations()" style="height: 34px; font-size: 0.78rem; background:#059669; border-color:#059669;" title="Save Costing Allocations to Customer Database">
            Save Costing Allocation (<span id="tbCostingDirtyCount">0</span>)
          </button>
          <button type="button" class="c360-btn-secondary" id="btnDiscardInlineChanges" onclick="tbDesk.discardInlineChanges()" disabled style="height: 34px; font-size: 0.78rem;" title="Discard unsaved inline edits">
            Discard
          </button>
          <button type="button" class="c360-btn-secondary" id="btnSelectUnmapped" onclick="tbDesk.selectUnmappedAccounts()" title="Select all unmapped mappable rows in current view" style="height: 34px; font-size: 0.78rem;">
            Select Unmapped
          </button>
          <button type="button" class="c360-btn-secondary" id="btnBulkMapOpen" onclick="tbDesk.openBulkMapModal()" disabled style="opacity:0.55; height: 34px; font-size: 0.78rem;" title="Assign shared classifications to checked accounts">
            Bulk Map (<span id="tbSelectedCount">0</span>)
          </button>
          <button type="button" class="c360-btn-secondary" onclick="tbDesk.openAutoMapPreview()" title="Review and confirm Six-Master auto-classification suggestions" style="height: 34px; font-size: 0.78rem;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg>
            Auto-Map Suggestions
          </button>
        <?php endif; ?>
        <button type="button" class="c360-btn-secondary" onclick="tbDesk.openDownstreamModal()" title="Preview Approved MIS, Schedule III, Costing Pools & Cost Centre Analytics" style="height: 34px; font-size: 0.78rem;">
          Downstream Reports
        </button>
        <button type="button" class="c360-btn-secondary" onclick="tbDesk.exportFilteredCsv()" title="Export filtered Six-Master Trial Balance view as CSV" style="height: 34px; font-size: 0.78rem;">
          Export CSV
        </button>
        <button type="button" class="c360-btn-secondary" onclick="tbDesk.refreshDesk()" title="Refresh Mapping Desk" style="height: 34px; font-size: 0.78rem;">
          Refresh
        </button>
      </div>
    </div>

    <!-- Table -->
    <div style="overflow-x: auto; max-height: 600px; overflow-y: auto;">
      <table class="c360-mapping-table" style="font-size: 0.81rem;">
        <thead style="position: sticky; top: 0; z-index: 5;">
          <tr id="tbTableHeaderRow">
            <th style="width: 32px; text-align: center;">
              <input type="checkbox" id="tbSelectAllChk" onchange="tbDesk.toggleSelectAll(this.checked)" title="Select all mappable accounts on page">
            </th>
            <th class="c360-th-sort" data-sort="acc_code" onclick="tbDesk.onSort('acc_code')" style="min-width: 105px;">
              Account Code <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th class="c360-th-sort" data-sort="description" onclick="tbDesk.onSort('description')" style="min-width: 185px;">
              Account Name <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th class="c360-th-sort" data-sort="opening_balance" onclick="tbDesk.onSort('opening_balance')" style="min-width: 110px; text-align: right;">
              Opening Balance <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th class="c360-th-sort" data-sort="transacted_debit" onclick="tbDesk.onSort('transacted_debit')" style="min-width: 100px; text-align: right;">
              Debit <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th class="c360-th-sort" data-sort="transacted_credit" onclick="tbDesk.onSort('transacted_credit')" style="min-width: 100px; text-align: right;">
              Credit <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th class="c360-th-sort" data-sort="closing_balance" onclick="tbDesk.onSort('closing_balance')" style="min-width: 115px; text-align: right;">
              Closing Balance <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th class="c360-th-sort" data-sort="pl_group_name" onclick="tbDesk.onSort('pl_group_name')" style="min-width: 135px;">
              P&amp;L Group <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th style="min-width: 120px;">Nature</th>
            <th style="min-width: 145px;">Cost Centre</th>
            <th style="min-width: 140px;">MIS Group</th>
            <th style="min-width: 145px;">Schedule III</th>
            <th id="tbCostingBasisTh" style="min-width: 145px;">Costing Basis</th>
            <th style="min-width: 115px;">Mapping Source</th>
            <th class="c360-th-sort" data-sort="status" onclick="tbDesk.onSort('status')" style="min-width: 130px; text-align: center;">
              Mapping Status <span class="c360-sort-arrow">&#8597;</span>
            </th>
            <th style="min-width: 135px; text-align: right;">Action</th>
          </tr>
        </thead>
        <tbody id="tbTableBody">
          <!-- Populated dynamically by tb_mapping_desk.js -->
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <div class="c360-grid-footer">
      <div style="display:flex; align-items:center; gap:0.75rem; flex-wrap:wrap;">
        <span id="tbPaginationInfo">Showing 0 of 0 accounts</span>
        <label style="font-size:0.78rem; color:var(--c360-text-secondary); display:inline-flex; align-items:center; gap:0.3rem;">
          Rows:
          <select id="tbPerPageSelect" class="c360-mapping-select" style="width:auto; height:28px; font-size:0.76rem;" onchange="tbDesk.onPerPageChange(this.value)">
            <option value="25" selected>25</option>
            <option value="50">50</option>
            <option value="100">100</option>
          </select>
        </label>
      </div>
      <div class="c360-pagination-controls" id="tbPaginationControls"></div>
    </div>
  </div>

</div>

<!-- MODAL: CONFIGURE ENTRY COST CENTRE ALLOCATION (Reference Image 1) -->
<div class="c360-modal-overlay" id="costingSplitModal">
  <div class="c360-modal-dialog" style="max-width: 880px;">
    <div style="background:#ECFDF5; border-bottom:1px solid #A7F3D0; padding:1rem 1.35rem; display:flex; justify-content:space-between; align-items:flex-start; gap:1rem;">
      <div>
        <div style="display:flex; align-items:center; gap:0.6rem; flex-wrap:wrap;">
          <h3 style="margin:0; font-size:1.08rem; font-weight:800; color:#065F46;">Configure Entry Cost Centre Allocation</h3>
          <span style="font-size:0.68rem; font-weight:800; padding:0.15rem 0.55rem; border-radius:999px; background:#D1FAE5; border:1px solid #6EE7B7; color:#065F46; letter-spacing:0.03em;">AUTOMATIC RULES ACTIVE</span>
        </div>
        <div style="font-size:0.8rem; color:#047857; margin-top:0.25rem;">
          Set explicit Cost Centre percentages for this individual transaction. Overrides automatic rules for this entry.
        </div>
      </div>
      <button type="button" onclick="tbDesk.closeCostingSplitModal()" style="background:transparent; border:none; font-size:1.4rem; color:#065F46; cursor:pointer; line-height:1;">&times;</button>
    </div>

    <div class="c360-modal-body" style="padding:1.25rem 1.35rem;">
      <div id="csModalErrorBanner" class="c360-modal-error-banner"></div>

      <!-- Source Transaction Details (Read-Only) -->
      <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:0.9rem 1.1rem; margin-bottom:1.15rem;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.65rem;">
          <span style="font-size:0.72rem; font-weight:800; color:#475569; letter-spacing:0.04em; text-transform:uppercase;">Source Transaction Details (Read-Only)</span>
          <span id="csTxnRefId" style="font-size:0.74rem; font-family:monospace; font-weight:700; color:#64748B;">TXN ID: #—</span>
        </div>
        <div style="display:grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap:0.75rem 1rem;">
          <div>
            <div style="font-size:0.7rem; color:#64748B;">Account Name (ANAME)</div>
            <div id="csAccName" style="font-size:0.84rem; font-weight:800; color:#0F172A; margin-top:2px;">—</div>
          </div>
          <div>
            <div style="font-size:0.7rem; color:#64748B;">Account Code (ACODE)</div>
            <div id="csAccCode" style="font-size:0.84rem; font-weight:700; font-family:monospace; color:#0F172A; margin-top:2px;">—</div>
          </div>
          <div>
            <div style="font-size:0.7rem; color:#64748B;">P&amp;L Classification</div>
            <div id="csPlClass" style="font-size:0.84rem; font-weight:700; color:#0F172A; margin-top:2px;">—</div>
          </div>
          <div>
            <div style="font-size:0.7rem; color:#64748B;">CLOSING Amount</div>
            <div id="csClosingAmt" style="font-size:0.95rem; font-weight:800; color:#059669; margin-top:2px;">₹0.00</div>
          </div>
          <div>
            <div style="font-size:0.7rem; color:#64748B;">Costing Basis</div>
            <div id="csCostingBasis" style="margin-top:3px;"><span class="c360-badge c360-badge-cyan">—</span></div>
          </div>
          <div>
            <div style="font-size:0.7rem; color:#64748B;">Nature</div>
            <div id="csNature" style="font-size:0.84rem; font-weight:700; color:#0F172A; margin-top:2px;">—</div>
          </div>
          <div>
            <div style="font-size:0.7rem; color:#64748B;">Plant</div>
            <div id="csPlant" style="font-size:0.84rem; font-weight:700; color:#0F172A; margin-top:2px;">—</div>
          </div>
          <div>
            <div style="font-size:0.7rem; color:#64748B;">Financial Period</div>
            <div id="csPeriod" style="font-size:0.84rem; font-weight:700; color:#0F172A; margin-top:2px;">—</div>
          </div>
        </div>
      </div>

      <!-- Cost Centre Allocation Splits -->
      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.65rem;">
        <h4 style="margin:0; font-size:0.92rem; font-weight:800; color:#0F172A;">Cost Centre Allocation Splits</h4>
        <button type="button" class="c360-btn-secondary" style="height:32px; border-color:#6EE7B7; color:#047857; background:#FFFFFF; font-weight:700;" onclick="tbDesk.addCostingSplitRow()">
          + Add Cost Centre
        </button>
      </div>

      <div style="border:1px solid #E2E8F0; border-radius:8px; overflow:hidden; margin-bottom:1rem;">
        <table style="width:100%; border-collapse:collapse; font-size:0.82rem;">
          <thead>
            <tr style="background:#F8FAFC; border-bottom:1px solid #E2E8F0;">
              <th style="padding:0.6rem 0.75rem; text-align:left; font-size:0.72rem; color:#475569; text-transform:uppercase;">Target Cost Centre</th>
              <th style="padding:0.6rem 0.75rem; text-align:left; font-size:0.72rem; color:#475569; text-transform:uppercase; width:165px;">Percentage (%)</th>
              <th style="padding:0.6rem 0.75rem; text-align:right; font-size:0.72rem; color:#475569; text-transform:uppercase; width:165px;">Calculated Amount</th>
              <th style="padding:0.6rem 0.75rem; text-align:center; font-size:0.72rem; color:#475569; text-transform:uppercase; width:80px;">Action</th>
            </tr>
          </thead>
          <tbody id="csSplitsBody"></tbody>
        </table>
      </div>

      <!-- Allocation Summary & Validation Card -->
      <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:0.9rem 1.1rem;">
        <div style="display:grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap:0.75rem 1rem; margin-bottom:0.75rem;">
          <div>
            <div style="font-size:0.72rem; color:#64748B;">Original CLOSING</div>
            <div id="csSumOrig" style="font-size:0.98rem; font-weight:800; color:#0F172A; margin-top:2px;">₹0.00</div>
          </div>
          <div>
            <div style="font-size:0.72rem; color:#64748B;">Total Allocated %</div>
            <div id="csSumPct" style="font-size:0.98rem; font-weight:800; color:#0284C7; margin-top:2px;">0.00%</div>
          </div>
          <div>
            <div style="font-size:0.72rem; color:#64748B;">Total Allocated Amount</div>
            <div id="csSumAmt" style="font-size:0.98rem; font-weight:800; color:#0F172A; margin-top:2px;">₹0.00</div>
          </div>
          <div>
            <div style="font-size:0.72rem; color:#64748B;">Remaining Unallocated</div>
            <div id="csSumRem" style="font-size:0.98rem; font-weight:800; color:#64748B; margin-top:2px;">₹0.00</div>
          </div>
        </div>
        <div id="csValidationBanner" style="padding:0.55rem 0.85rem; border-radius:6px; font-size:0.8rem; font-weight:700;"></div>
      </div>
    </div>

    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeCostingSplitModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnSaveCostingSplitModal" style="background:#059669; border-color:#059669;" onclick="tbDesk.saveCostingSplitModal()">
        Save Allocation
      </button>
    </div>
  </div>
</div>

<!-- MODAL: SIX-MASTER ACCOUNT MAPPING & MULTI-SPLIT ALLOCATOR -->
<div class="c360-modal-overlay" id="mapAccountModal">
  <div class="c360-modal-dialog" style="max-width: 920px;">
    <div class="c360-modal-header">
      <div style="display:flex; align-items:center; gap:0.75rem;">
        <h3 id="mapModalTitle">Map Trial Balance Account (Six Masters)</h3>
        <button type="button" class="c360-btn-secondary" style="height:26px; padding:0 0.55rem; font-size:0.72rem; background:rgba(255,255,255,0.14); color:#FFF; border-color:rgba(255,255,255,0.35);" onclick="tbDesk.reloadMastersInModal()" title="Sync latest Active records from all Six Global Master pages">&#x21BB; Reload Masters</button>
      </div>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeMapModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <div id="mapModalErrorBanner" class="c360-modal-error-banner"></div>
      <div id="mapInactiveWarningBanner" class="c360-modal-error-banner" style="background:#FFFBEB; border-color:#FCD34D; color:#92400E;"></div>

      <!-- Target Account Info Banner -->
      <div style="background: #F1F5F9; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0.75rem 1rem; margin-bottom: 1rem;">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem;">
          <div style="font-size: 0.74rem; font-weight: 700; color: #64748B; text-transform: uppercase;">Selected Account</div>
          <div style="display:flex; gap:0.4rem; align-items:center;">
            <span class="c360-badge c360-badge-cyan" id="modalCategoryBadge" style="font-size:0.72rem;">Operating Expense</span>
            <span class="c360-badge c360-badge-purple" id="modalSixStatusBadge" style="font-size:0.72rem;">Unmapped</span>
          </div>
        </div>
        <div style="font-size: 1.05rem; font-weight: 800; color: #0F172A; margin-top: 0.2rem;" id="modalAccDisplay">
          GL_CODE — Description
        </div>
        <div style="font-size: 0.8rem; color: #334155; margin-top: 0.25rem;" id="modalMetaDisplay">
          Plant: — | Debit: ₹0.00 | Credit: ₹0.00 | Closing Balance: ₹0.00 | Period: —
        </div>
        <div id="modalClassificationHint" style="font-size:0.76rem; color:#0369A1; margin-top:0.35rem; font-weight:600;"></div>
      </div>

      <!-- 0. Mapping Scope: Company-Level Default vs Plant Override -->
      <div style="margin-bottom: 1rem; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:6px; padding:0.65rem 0.85rem;">
        <label style="font-weight:700; font-size:0.82rem; display:block; margin-bottom:0.35rem;">Mapping Scope:</label>
        <div style="display:flex; gap:1rem; flex-wrap:wrap; font-size:0.82rem;">
          <label style="display:inline-flex; align-items:center; gap:0.35rem; cursor:pointer;">
            <input type="radio" name="mapScopeRadio" id="mapScopeCompany" value="COMPANY" checked onchange="tbDesk.onMappingFieldChanged()">
            <span><strong>Company Default</strong> (Applies to all plants unless overridden)</span>
          </label>
          <label style="display:inline-flex; align-items:center; gap:0.35rem; cursor:pointer;" id="mapScopePlantLabel">
            <input type="radio" name="mapScopeRadio" id="mapScopePlant" value="PLANT" onchange="tbDesk.onMappingFieldChanged()">
            <span id="mapScopePlantText"><strong>Plant Override</strong> (This plant only)</span>
          </label>
        </div>
      </div>

      <!-- GLOBAL MASTERS GRID (Sections 1 & 2) -->
      <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 0.9rem; margin-bottom: 0.95rem;">
        <!-- SECTION 1: P&L GROUP MASTER (Global) -->
        <div id="mapSectionPlGroup" style="border: 1px solid #E2E8F0; border-radius: 6px; padding: 0.7rem 0.85rem; background: #FFFFFF;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem; gap:0.4rem;">
            <label style="font-weight: 700; font-size: 0.83rem;" id="mapPlLabel">1. P&amp;L Group Master (Global):</label>
            <div style="display:flex; gap:0.3rem; align-items:center;">
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.45rem; font-size:0.7rem;" onclick="tbDesk.saveSingleClassification('pl_group')" title="Update only P&L Group without resetting the other 5 masters">Save P&amp;L Only</button>
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.38rem; font-size:0.7rem;" onclick="tbDesk.clearMasterSelection('pl_group')" title="Clear P&amp;L selection">Clear</button>
              <button type="button" class="c360-action-icon-btn" style="color: var(--c360-royal-blue); font-size: 0.73rem; font-weight: 700; padding: 0.1rem 0.35rem;" onclick="tbDesk.quickAddMaster('pl-group')">+ Add</button>
            </div>
          </div>
          <input type="text" id="mapPlSearchInput" class="c360-search-input" style="width:100%; height:28px; font-size:0.75rem; margin-bottom:0.35rem;" placeholder="Filter P&amp;L groups..." oninput="tbDesk.filterMasterSelect('pl', this.value)">
          <select id="mapPlGroupSelect" class="c360-mapping-select" onchange="tbDesk.onMappingFieldChanged()">
            <option value="">-- Select P&amp;L Group --</option>
          </select>
          <div id="mapPlSugHint" style="font-size:0.72rem; color:#475569; margin-top:0.3rem;"></div>
        </div>

        <!-- SECTION 2: NATURE OF EXPENSE MASTER (Global) -->
        <div id="mapSectionNature" style="border: 1px solid #E2E8F0; border-radius: 6px; padding: 0.7rem 0.85rem; background: #FFFFFF;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem; gap:0.4rem;">
            <label style="font-weight: 700; font-size: 0.83rem;" id="mapNatureLabel">2. Nature of Expense Master (Global):</label>
            <div style="display:flex; gap:0.3rem; align-items:center;">
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.45rem; font-size:0.7rem;" onclick="tbDesk.saveSingleClassification('nature_of_expense')" title="Update only Nature of Expense without resetting other 5 masters">Save Nature Only</button>
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.38rem; font-size:0.7rem;" onclick="tbDesk.clearMasterSelection('nature_of_expense')" title="Clear Nature of Expense">Clear</button>
              <button type="button" class="c360-action-icon-btn" style="color: var(--c360-royal-blue); font-size: 0.73rem; font-weight: 700; padding: 0.1rem 0.35rem;" onclick="tbDesk.quickAddMaster('nature-of-expense')">+ Add</button>
            </div>
          </div>
          <input type="text" id="mapNatureSearchInput" class="c360-search-input" style="width:100%; height:28px; font-size:0.75rem; margin-bottom:0.35rem;" placeholder="Filter natures of expense..." oninput="tbDesk.filterMasterSelect('noe', this.value)">
          <select id="mapNatureSelect" class="c360-mapping-select" onchange="tbDesk.onMappingFieldChanged()">
            <option value="">-- Select Nature of Expense --</option>
          </select>
          <div id="mapNoeSugHint" style="font-size:0.72rem; color:#475569; margin-top:0.3rem;"></div>
        </div>
      </div>

      <!-- SECTION 3: COST CENTER MULTI-SPLIT ALLOCATION ENGINE (Global) -->
      <div id="mapSectionCostCenter" style="border: 1px solid #E2E8F0; border-radius: 6px; padding: 0.75rem 0.9rem; margin-bottom: 0.95rem; background: #FFFFFF;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem; flex-wrap:wrap; gap:0.4rem;">
          <div>
            <label style="font-weight: 700; font-size: 0.85rem; color: #0F172A;" id="mapCcLabel">3. Cost Center Split Allocations (1:Many, Global):</label>
            <div style="font-size: 0.75rem; color: #64748B;">Allocate across distinct Cost Centers (validated via <code>validate_allocations</code> to equal 100.00%).</div>
          </div>
          <div style="display:flex; gap:0.35rem; align-items:center;">
            <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.45rem; font-size:0.7rem;" onclick="tbDesk.saveSingleClassification('cost_center')" title="Save Cost Center splits without changing the other 5 classifications">Save CC Splits Only</button>
            <button type="button" class="c360-action-icon-btn" style="color: var(--c360-royal-blue); font-size: 0.74rem; font-weight: 700; padding: 0.1rem 0.4rem;" onclick="tbDesk.quickAddMaster('cost-center')">
              + Quick Add Cost Center
            </button>
          </div>
        </div>

        <div id="allocRowsContainer">
          <!-- Allocation Rows dynamically rendered here -->
        </div>

        <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 0.75rem; flex-wrap: wrap; gap: 0.5rem;">
          <div style="display:flex; gap:0.45rem; align-items:center;">
            <button type="button" class="c360-btn-secondary" style="font-size: 0.78rem; padding: 0.35rem 0.75rem;" onclick="tbDesk.addAllocRow()">
              + Add Cost Center Split
            </button>
            <button type="button" class="c360-btn-secondary" style="font-size: 0.76rem; padding: 0.32rem 0.65rem;" onclick="tbDesk.validateSplitsViaApi()">
              Validate Splits
            </button>
          </div>
          <div style="font-weight: 800; font-size: 0.88rem;" id="allocSumIndicator">
            Total: <span id="allocSumVal" style="color: #059669;">100.00%</span>
          </div>
        </div>
      </div>

      <!-- GLOBAL CLASSIFICATION MASTERS GRID (Sections 4, 5, 6) -->
      <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 0.9rem; margin-bottom: 0.95rem;">
        <!-- SECTION 4: MIS GROUP MASTER (Global DB) -->
        <div id="mapSectionMis" style="border: 1px solid #DBEAFE; border-radius: 6px; padding: 0.7rem 0.85rem; background: #F8FAFC;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem; gap:0.35rem;">
            <label style="font-weight: 700; font-size: 0.82rem; color:#1E3A8A;" id="mapMisLabel">4. MIS Group (Global):</label>
            <div style="display:flex; gap:0.25rem; align-items:center;">
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.45rem; font-size:0.7rem;" onclick="tbDesk.saveSingleClassification('mis_group')" title="Update only MIS Group without resetting other 5 masters">Save MIS Only</button>
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.35rem; font-size:0.7rem;" onclick="tbDesk.clearMasterSelection('mis_group')" title="Clear MIS selection">Clear</button>
              <button type="button" class="c360-action-icon-btn" style="color: #1D4ED8; font-size: 0.72rem; font-weight: 700; padding: 0.1rem 0.3rem;" onclick="tbDesk.quickAddMaster('mis')">+ Add</button>
              <a href="mis-master.php" target="_blank" style="font-size:0.71rem; color:#1D4ED8; font-weight:600; text-decoration:none;" title="Open MIS Master">&#8599;</a>
            </div>
          </div>
          <input type="text" id="mapMisSearchInput" class="c360-search-input" style="width:100%; height:28px; font-size:0.75rem; margin-bottom:0.35rem;" placeholder="Search MIS code/name..." oninput="tbDesk.filterMasterSelect('mis', this.value)">
          <select id="mapMisSelect" class="c360-mapping-select" onchange="tbDesk.onMappingFieldChanged()">
            <option value="">-- Select Posting MIS Group --</option>
          </select>
          <div id="mapMisMeta" style="font-size:0.71rem; color:#475569; margin-top:0.3rem;">Only active posting-level groups allowed.</div>
          <div id="mapMisSugHint" style="font-size:0.71rem; color:#475569; margin-top:0.2rem;"></div>
        </div>

        <!-- SECTION 5: SCHEDULE III GROUP MASTER (Global DB) -->
        <div id="mapSectionSch3" style="border: 1px solid #E0E7FF; border-radius: 6px; padding: 0.7rem 0.85rem; background: #F8FAFC;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem; gap:0.35rem;">
            <label style="font-weight: 700; font-size: 0.82rem; color:#312E81;" id="mapSch3Label">5. Schedule III Group (Global):</label>
            <div style="display:flex; gap:0.25rem; align-items:center;">
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.45rem; font-size:0.7rem;" onclick="tbDesk.saveSingleClassification('schedule_iii')" title="Update only Schedule III Group without resetting other 5 masters">Save Sch III Only</button>
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.35rem; font-size:0.7rem;" onclick="tbDesk.clearMasterSelection('schedule_iii')" title="Clear Schedule III selection">Clear</button>
              <button type="button" class="c360-action-icon-btn" style="color: #4338CA; font-size: 0.72rem; font-weight: 700; padding: 0.1rem 0.3rem;" onclick="tbDesk.quickAddMaster('schedule-iii')">+ Add</button>
              <a href="schedule-iii-groups.php" target="_blank" style="font-size:0.71rem; color:#4338CA; font-weight:600; text-decoration:none;" title="Open Schedule III Master">&#8599;</a>
            </div>
          </div>
          <div style="display:flex; gap:0.3rem; margin-bottom:0.35rem;">
            <input type="text" id="mapSch3SearchInput" class="c360-search-input" style="flex:1; height:28px; font-size:0.75rem;" placeholder="Search Sch III..." oninput="tbDesk.filterMasterSelect('sch3', this.value)">
            <select id="mapSch3TypeFilter" class="c360-mapping-select" style="width:105px; height:28px; font-size:0.72rem;" onchange="tbDesk.populateSch3Dropdown()">
              <option value="ALL">All Types</option>
              <option value="Balance Sheet">Balance Sheet</option>
              <option value="Profit and Loss">P&amp;L</option>
            </select>
          </div>
          <select id="mapSch3Select" class="c360-mapping-select" onchange="tbDesk.onMappingFieldChanged()">
            <option value="">-- Select Schedule III Group --</option>
          </select>
          <div id="mapSch3Meta" style="font-size:0.71rem; color:#475569; margin-top:0.3rem;">Must match Balance Sheet vs Profit &amp; Loss compatibility.</div>
          <div id="mapSch3SugHint" style="font-size:0.71rem; color:#475569; margin-top:0.2rem;"></div>
        </div>

        <!-- SECTION 6: COSTING BASIS MASTER (Global DB) -->
        <div id="mapSectionCb" style="border: 1px solid #CCFBF1; border-radius: 6px; padding: 0.7rem 0.85rem; background: #F0FDFA;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem; gap:0.35rem;">
            <label style="font-weight: 700; font-size: 0.82rem; color:#115E59;" id="mapCbLabel">6. Costing Basis (Global):</label>
            <div style="display:flex; gap:0.25rem; align-items:center;">
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.45rem; font-size:0.7rem;" onclick="tbDesk.saveSingleClassification('costing_basis')" title="Update only Costing Basis without resetting other 5 masters">Save Costing Only</button>
              <button type="button" class="c360-btn-secondary" style="height:24px; padding:0 0.35rem; font-size:0.7rem;" onclick="tbDesk.clearMasterSelection('costing_basis')" title="Clear Costing Basis selection">Clear</button>
              <button type="button" class="c360-action-icon-btn" style="color: #0F766E; font-size: 0.72rem; font-weight: 700; padding: 0.1rem 0.3rem;" onclick="tbDesk.quickAddMaster('costing-basis')">+ Add</button>
              <a href="costing-basis.php" target="_blank" style="font-size:0.71rem; color:#0F766E; font-weight:600; text-decoration:none;" title="Open Costing Basis Master">&#8599;</a>
            </div>
          </div>
          <input type="text" id="mapCbSearchInput" class="c360-search-input" style="width:100%; height:28px; font-size:0.75rem; margin-bottom:0.35rem;" placeholder="Search costing basis..." oninput="tbDesk.filterMasterSelect('cb', this.value)">
          <select id="mapCbSelect" class="c360-mapping-select" onchange="tbDesk.onCostingBasisChanged(); tbDesk.onMappingFieldChanged()">
            <option value="">-- Select Costing Basis --</option>
          </select>
          <div id="cbAttributesPanel" style="font-size:0.71rem; color:#134E4A; margin-top:0.35rem; background:#FFFFFF; border:1px solid #99F6E4; border-radius:4px; padding:0.35rem 0.45rem;">
            Select a Costing Basis to view Cost Nature, Behaviour, Functional Area, and Product Cost rules.
          </div>
          <div id="mapCbSugHint" style="font-size:0.71rem; color:#475569; margin-top:0.2rem;"></div>
        </div>
      </div>

      <!-- Workflow State & Notes / Justification -->
      <div style="display:grid; grid-template-columns: 1fr 2fr; gap: 0.75rem;">
        <div>
          <label style="font-weight: 700; font-size: 0.82rem; margin-bottom: 0.25rem; display: block;">Workflow Status:</label>
          <select id="mapStatusSelect" class="c360-mapping-select" onchange="tbDesk.onMappingFieldChanged()">
            <option value="Mapped">Mapped (Finalize)</option>
            <option value="Pending">Pending Review</option>
          </select>
        </div>
        <div>
          <label style="font-weight: 700; font-size: 0.82rem; margin-bottom: 0.25rem; display: block;">Mapping Notes &amp; Audit Reference:</label>
          <input type="text" id="mapNotesInput" class="c360-search-input" style="width: 100%;" oninput="tbDesk.onMappingFieldChanged()" placeholder="e.g. Sub-meter electricity allocation">
        </div>
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeMapModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnSaveMapping" onclick="tbDesk.saveMapping()">Save Mapping</button>
    </div>
  </div>
</div>

<!-- MODAL: SIX-MASTER BULK ACCOUNT MAPPING -->
<div class="c360-modal-overlay" id="bulkMapModal">
  <div class="c360-modal-dialog" style="max-width: 760px;">
    <div class="c360-modal-header">
      <h3>Bulk Assign Six-Master Classifications (<span id="bulkCountBadge">0</span> Selected)</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeBulkMapModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <div style="margin-bottom:0.85rem; padding:0.65rem 0.85rem; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:6px; font-size:0.8rem;" id="bulkSelectedPreview"></div>

      <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 0.75rem; margin-bottom:0.75rem;">
        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">Mapping Scope:</label>
          <select id="bulkScopeSelect" class="c360-mapping-select">
            <option value="COMPANY">Company Default (Applies across all plants)</option>
            <option value="PLANT">Plant Override (Each row's own plant)</option>
          </select>
        </div>

        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">1. P&amp;L Group Master (Global):</label>
          <select id="bulkPlGroupSelect" class="c360-mapping-select">
            <option value="">-- Leave Unchanged --</option>
          </select>
        </div>

        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">2. Nature of Expense Master (Global):</label>
          <select id="bulkNatureSelect" class="c360-mapping-select">
            <option value="">-- Leave Unchanged / Optional --</option>
          </select>
        </div>

        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">3. Default Cost Center (100% Global):</label>
          <select id="bulkCostCenterSelect" class="c360-mapping-select">
            <option value="">-- Leave Unchanged --</option>
          </select>
        </div>

        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">4. MIS Group (Global Posting-Level):</label>
          <select id="bulkMisSelect" class="c360-mapping-select">
            <option value="">-- Leave Unchanged --</option>
          </select>
        </div>

        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">5. Schedule III Group (Global):</label>
          <select id="bulkSch3Select" class="c360-mapping-select">
            <option value="">-- Leave Unchanged --</option>
          </select>
        </div>

        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">6. Costing Basis (Global):</label>
          <select id="bulkCbSelect" class="c360-mapping-select">
            <option value="">-- Leave Unchanged --</option>
          </select>
        </div>

        <div>
          <label style="font-weight:700; font-size:0.81rem; display:block; margin-bottom:0.25rem;">Notes:</label>
          <input type="text" id="bulkNotesInput" class="c360-search-input" style="width:100%;" placeholder="e.g. Bulk classification for utilities">
        </div>
      </div>

      <div style="display:flex; flex-direction:column; gap:0.35rem; margin-bottom:0.4rem;">
        <label style="display:inline-flex; align-items:center; gap:0.4rem; font-size:0.8rem; color:#0F766E; font-weight:600; cursor:pointer;">
          <input type="checkbox" id="bulkPartialModeChk" checked>
          <span>Independent / Partial Update (update only chosen masters above; preserve existing selections &amp; CC splits)</span>
        </label>
        <label style="display:inline-flex; align-items:center; gap:0.4rem; font-size:0.8rem; color:#B45309; font-weight:600; cursor:pointer;">
          <input type="checkbox" id="bulkOverwriteChk">
          <span>Overwrite accounts that already have an active mapped classification</span>
        </label>
      </div>

      <div id="bulkResultsBox" style="display:none; margin-top:0.85rem; max-height:180px; overflow-y:auto; border:1px solid #E2E8F0; border-radius:6px; padding:0.5rem; font-size:0.78rem;"></div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeBulkMapModal()">Close</button>
      <button type="button" class="c360-btn-primary" id="btnRunBulkMap" onclick="tbDesk.submitBulkMap()">Apply Bulk Mapping</button>
    </div>
  </div>
</div>

<!-- MODAL: AUTO-MAP HISTORICAL & CONFIDENCE SUGGESTIONS PREVIEW -->
<div class="c360-modal-overlay" id="autoMapPreviewModal">
  <div class="c360-modal-dialog" style="max-width: 920px;">
    <div class="c360-modal-header">
      <h3>Automatic Mapping Suggestions — CMA Review</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeAutoMapModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="autoMapPreviewBody">
      <div style="padding:1.5rem; text-align:center; color:#64748B;">Generating automatic mapping suggestions...</div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeAutoMapModal()">Close</button>
      <button type="button" class="c360-btn-primary" id="btnApplyAutoMap" onclick="tbDesk.applyAutoMapSuggestions()" style="display:none;">Save Accepted Suggestions (Pending Review)</button>
    </div>
  </div>
</div>

<!-- MODAL: ACTIVE SPLIT RULES -->
<div class="c360-modal-overlay" id="activeSplitsModal">
  <div class="c360-modal-dialog" style="max-width: 780px;">
    <div class="c360-modal-header">
      <h3>Active Cost Centre Split Rules</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeActiveSplitsModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="activeSplitsBody">
      <div style="padding:1.5rem; text-align:center; color:#64748B;">Loading active split rules...</div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeActiveSplitsModal()">Close</button>
    </div>
  </div>
</div>

<!-- MODAL: CONSO VS PLANTS RECONCILIATION -->
<div class="c360-modal-overlay" id="consoReconModal">
  <div class="c360-modal-dialog" style="max-width: 740px;">
    <div class="c360-modal-header">
      <h3>Consolidated (Conso) vs Uploaded Plants Reconciliation</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeConsoModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="consoReconBody"></div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeConsoModal()">Close</button>
    </div>
  </div>
</div>

<!-- MODAL: QUICK ADD MASTER -->
<div class="c360-modal-overlay" id="quickAddMasterModal">
  <div class="c360-modal-dialog">
    <div class="c360-modal-header">
      <h3 id="quickAddTitle">Quick Add Master</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeQuickAddModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <div style="margin-bottom: 0.85rem;">
        <label style="display: block; font-weight: 700; font-size: 0.82rem; margin-bottom: 0.25rem;">Code (Required):</label>
        <input type="text" id="qaCodeInput" class="c360-search-input code-font" style="width: 100%; text-transform: uppercase;" placeholder="e.g. CC_PRESS_01">
      </div>
      <div style="margin-bottom: 0.85rem;">
        <label style="display: block; font-weight: 700; font-size: 0.82rem; margin-bottom: 0.25rem;">Name (Required):</label>
        <input type="text" id="qaNameInput" class="c360-search-input" style="width: 100%;" placeholder="e.g. Press Shop">
      </div>
      <div style="margin-bottom: 0.85rem;" id="qaExtraGroup">
        <label style="display: block; font-weight: 700; font-size: 0.82rem; margin-bottom: 0.25rem;" id="qaExtraLabel">Extra:</label>
        <input type="text" id="qaExtraInput" class="c360-search-input" style="width: 100%;">
      </div>
      <div>
        <label style="display: block; font-weight: 700; font-size: 0.82rem; margin-bottom: 0.25rem;">Description:</label>
        <input type="text" id="qaDescInput" class="c360-search-input" style="width: 100%;" placeholder="Description of master entity...">
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeQuickAddModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" onclick="tbDesk.submitQuickAddMaster()">Create &amp; Use Immediately</button>
    </div>
  </div>
</div>

<!-- MODAL: MAPPING HISTORY -->
<div class="c360-modal-overlay" id="mappingHistoryModal">
  <div class="c360-modal-dialog" style="max-width: 920px;">
    <div class="c360-modal-header">
      <h3 id="historyModalTitle">Mapping Version History</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeHistoryModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="historyModalBody">
      <!-- Populated dynamically -->
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeHistoryModal()">Close</button>
    </div>
  </div>
</div>

<!-- MODAL: DOWNSTREAM REPORTING & COSTING POOLS PREVIEW -->
<div class="c360-modal-overlay" id="downstreamModal">
  <div class="c360-modal-dialog" style="max-width: 960px;">
    <div class="c360-modal-header">
      <h3>Downstream Six-Master Reporting &amp; Costing Preview (Approved Mappings)</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeDownstreamModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="downstreamModalBody">
      <div style="padding:1.5rem; text-align:center; color:#64748B;">Aggregating approved Trial Balance classifications...</div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeDownstreamModal()">Close</button>
    </div>
  </div>
</div>

<script>
window.cost360Permissions = {
  canView:   <?= $canView ? 'true' : 'false' ?>,
  canCreate: <?= $canCreate ? 'true' : 'false' ?>,
  canEdit:   <?= $canEdit ? 'true' : 'false' ?>,
  canDelete: <?= $canDelete ? 'true' : 'false' ?>
};
window.cost360BaseUrlPrefix = "<?= htmlspecialchars($baseUrlPrefix) ?>";
window.cost360TbContext = {
  customerId: <?= json_encode((int)($activeCustomerId ?? 0)) ?>,
  customerName: <?= json_encode((string)($activeCustomerName ?? '')) ?>,
  companyCode: <?= json_encode((string)($activeCompanyCode ?? '')) ?>,
  fyLabel: <?= json_encode($activeFyLabel) ?>,
  periods: <?= json_encode($periodsForJs) ?>
};
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/tb_mapping_desk.js?v=<?= (int)(@filemtime(__DIR__ . '/../assets/js/tb_mapping_desk.js') ?: time()) ?>"></script>
