<?php
/**
 * Cost360 - Master Management Spreadsheet Workspace View
 * Reusable for: P&L Group Master, Cost Center Master, Nature of Expense Master.
 * Enterprise Excel-like inline editing, keyboard navigation, copy-paste, and bulk persistence.
 */

require_once __DIR__ . '/../config/auth.php';

$currentMod = $currentPage; // 'pl-groups', 'cost-centers', 'nature-of-expenses'
$authUserId = (int)($user['user_id'] ?? 0);

// Determine module metadata
$masterConfig = [];
if ($currentMod === 'pl-groups') {
    $masterConfig = [
        'module_key'    => 'pl-groups',
        'menu_code'     => 'PL_GROUP_MASTER',
        'title'         => 'P&L Group Master',
        'description'   => 'Define and manage Profit & Loss account statement groupings for manufacturing financial cost intelligence.',
        'code_col'      => 'pl_group_code',
        'code_label'    => 'P&L Group Code',
        'name_col'      => 'pl_group_name',
        'name_label'    => 'P&L Group Name',
        'desc_col'      => 'description',
        'desc_label'    => 'Description',
        'extra_cols'    => [
            [
                'key'         => 'display_order',
                'label'       => 'Display Order',
                'type'        => 'number',
                'default'     => 10,
                'placeholder' => '10'
            ]
        ],
        'sample_template' => "pl_group_code,pl_group_name,description,display_order,status\nPL_DIR_MAT,Direct Raw Materials,Primary raw material consumption,10,Active\nPL_DIR_LAB,Direct Manufacturing Wages,Factory floor technician wages,20,Active\nPL_FAC_OVH,Factory Overheads,Power and indirect consumables,30,Active"
    ];
} elseif ($currentMod === 'cost-centers') {
    $masterConfig = [
        'module_key'    => 'cost-centers',
        'menu_code'     => 'COST_CENTER_MASTER',
        'title'         => 'Cost Center Master',
        'description'   => 'Define independent operational, production, and service cost centers for overhead absorption and product costing.',
        'code_col'      => 'cost_center_code',
        'code_label'    => 'Cost Center Code',
        'name_col'      => 'cost_center_name',
        'name_label'    => 'Cost Center Name',
        'desc_col'      => 'description',
        'desc_label'    => 'Description',
        'extra_cols'    => [
            [
                'key'         => 'department',
                'label'       => 'Department',
                'type'        => 'text',
                'default'     => '',
                'placeholder' => 'e.g. Machining, Assembly'
            ]
        ],
        'sample_template' => "cost_center_code,cost_center_name,description,department,status\nCC_MILL_01,CNC Milling Shop,Heavy precision machining center,Machining,Active\nCC_PRESS_02,Press & Stamping Shop,Automated 500T metal press,Stamping,Active\nCC_PAINT_03,Paint & Coating Booth,Electrophoretic deposition line,Finishing,Active"
    ];
} elseif ($currentMod === 'nature-of-expenses') {
    $masterConfig = [
        'module_key'    => 'nature-of-expenses',
        'menu_code'     => 'NATURE_OF_EXPENSE_MASTER',
        'title'         => 'Nature of Expense Master',
        'description'   => 'Classify expenses by economic cost behavior (Variable, Fixed, Semi-Variable) and costing category.',
        'code_col'      => 'expense_code',
        'code_label'    => 'Expense Code',
        'name_col'      => 'nature_of_expense',
        'name_label'    => 'Nature of Expense',
        'desc_col'      => 'description',
        'desc_label'    => 'Description',
        'extra_cols'    => [
            [
                'key'         => 'expense_category',
                'label'       => 'Expense Category',
                'type'        => 'select',
                'default'     => 'Raw Material',
                'options'     => [
                    'Raw Material',
                    'Direct Labor',
                    'Direct Expense',
                    'Factory Overhead',
                    'Administrative Overhead',
                    'Selling & Distribution',
                    'Finance Cost',
                    'Depreciation',
                    'Other Operating Cost'
                ]
            ]
        ],
        'sample_template' => "expense_code,nature_of_expense,description,expense_category,status\nEXP_DIR_MAT,Variable,Direct raw material purchases,Raw Material,Active\nEXP_PWR_MFG,Semi-Variable,High-tension grid electricity for plant,Factory Overhead,Active\nEXP_DEP_PLANT,Fixed,Straight-line plant depreciation,Depreciation,Active"
    ];
}

// Permission Resolution (authoritative from DB)
$menuCode = $masterConfig['menu_code'];
$canView   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('VIEW', $menuCode, $authUserId);
$canCreate = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('CREATE', $menuCode, $authUserId);
$canEdit   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EDIT', $menuCode, $authUserId);
$canDelete = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('DELETE', $menuCode, $authUserId);
$canExport = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EXPORT', $menuCode, $authUserId);

// Ensure user has at least VIEW permission
if (!$canView) {
    echo '<div class="c360-scope-banner" style="background: #FEF2F2; border-color: #FECACA; color: #DC2626;">';
    echo '<strong>Access Denied:</strong> You do not have view permissions for ' . htmlspecialchars($masterConfig['title']) . '.';
    echo '</div>';
    return;
}
?>

<!-- Master Spreadsheet Custom Styles -->
<link rel="stylesheet" href="<?= htmlspecialchars($baseUrlPrefix) ?>assets/css/cost360-core.css">
<style>
/* ============================================================
   COST360 EXCEL-LIKE SPREADSHEET WORKSPACE STYLES
   ============================================================ */
.c360-master-container {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
  padding-bottom: 2rem;
}

/* Header & Breadcrumb */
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
  font-size: 0.84rem;
  color: var(--c360-text-secondary);
  margin-top: 0.3rem;
  max-width: 820px;
  line-height: 1.45;
}

/* KPI Summary Cards */
.c360-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
  gap: 1rem;
}
.c360-kpi-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 1rem 1.25rem;
  box-shadow: var(--c360-shadow-xs);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  transition: transform 0.15s, box-shadow 0.15s;
}
.c360-kpi-card:hover {
  transform: translateY(-2px);
  box-shadow: var(--c360-shadow-sm);
}
.c360-kpi-title {
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--c360-text-secondary);
}
.c360-kpi-val {
  font-size: 1.45rem;
  font-weight: 800;
  color: var(--c360-text-primary);
  margin: 0.3rem 0;
}
.c360-kpi-sub {
  font-size: 0.74rem;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 0.35rem;
}

/* Unsaved Changes Banner */
.c360-unsaved-banner {
  display: none;
  background: #FFFBEB;
  border: 1px solid #FCD34D;
  border-radius: var(--c360-radius-sm);
  padding: 0.75rem 1.25rem;
  color: #92400E;
  font-size: 0.84rem;
  font-weight: 600;
  align-items: center;
  justify-content: space-between;
  box-shadow: var(--c360-shadow-xs);
  animation: fadeIn 0.2s ease-in;
}
.c360-unsaved-banner.show {
  display: flex;
}

/* Main Spreadsheet Card */
.c360-sheet-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  overflow: hidden;
  box-shadow: var(--c360-shadow-card);
  display: flex;
  flex-direction: column;
}

/* Spreadsheet Toolbar */
.c360-sheet-toolbar {
  padding: 0.85rem 1.25rem;
  background: #FFFFFF;
  border-bottom: 1px solid var(--c360-border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.75rem;
}
.c360-tool-group-left,
.c360-tool-group-right {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.c360-filter-pill {
  padding: 0.35rem 0.75rem;
  border-radius: var(--c360-radius-sm);
  border: 1px solid var(--c360-border);
  background: #FFFFFF;
  color: var(--c360-text-secondary);
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s;
}
.c360-filter-pill:hover {
  background: #F1F5F9;
  color: var(--c360-text-primary);
}
.c360-filter-pill.active {
  background: var(--c360-royal-blue);
  color: #FFFFFF;
  border-color: var(--c360-royal-blue);
}

/* Spreadsheet Grid Viewport */
.c360-grid-viewport {
  width: 100%;
  overflow-x: auto;
  max-height: 620px;
  overflow-y: auto;
  position: relative;
  background: #FFFFFF;
}

.c360-excel-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 0.83rem;
  table-layout: fixed;
}

/* Header Row & Sticky Header */
.c360-excel-table thead th {
  position: sticky;
  top: 0;
  background: #F1F5F9;
  color: #334155;
  font-weight: 700;
  font-size: 0.74rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  padding: 0.65rem 0.75rem;
  border-bottom: 2px solid #CBD5E1;
  border-right: 1px solid #E2E8F0;
  white-space: nowrap;
  user-select: none;
  z-index: 10;
  cursor: pointer;
}
.c360-excel-table thead th:hover {
  background: #E2E8F0;
}
.c360-excel-table thead th.no-sort {
  cursor: default;
}
.c360-excel-table thead th.sort-asc::after {
  content: ' ▲';
  font-size: 0.65rem;
  color: var(--c360-royal-blue);
}
.c360-excel-table thead th.sort-desc::after {
  content: ' ▼';
  font-size: 0.65rem;
  color: var(--c360-royal-blue);
}

/* Cell Rows */
.c360-excel-table tbody tr {
  transition: background 0.1s;
}
.c360-excel-table tbody tr:hover {
  background: #F8FAFC;
}
.c360-excel-table tbody tr.row-selected {
  background: #EBF4FC !important;
}
.c360-excel-table tbody tr.row-new {
  background: #F0FDF4;
}
.c360-excel-table tbody tr.row-modified {
  background: #FFFBEB;
}

/* Individual Grid Cells */
.c360-excel-table td {
  padding: 0;
  border-bottom: 1px solid #EEF2F6;
  border-right: 1px solid #EEF2F6;
  vertical-align: middle;
  height: 38px;
  position: relative;
}

/* Selection / Row Number Columns */
.c360-cell-index {
  width: 48px;
  text-align: center;
  background: #F8FAFC;
  color: #94A3B8;
  font-size: 0.74rem;
  font-weight: 600;
  user-select: none;
}
.c360-cell-select {
  width: 38px;
  text-align: center;
}
.c360-cell-select input[type="checkbox"] {
  cursor: pointer;
  width: 15px;
  height: 15px;
  accent-color: var(--c360-royal-blue);
}

/* Cell Input / Editor */
.c360-grid-input {
  width: 100%;
  height: 100%;
  border: none;
  outline: none;
  padding: 0.45rem 0.75rem;
  font-family: inherit;
  font-size: 0.83rem;
  background: transparent;
  color: var(--c360-text-primary);
  box-sizing: border-box;
}
.c360-grid-input:disabled,
.c360-grid-input[readonly] {
  background: transparent;
  color: var(--c360-text-primary);
  cursor: default;
}
.c360-grid-input.code-font {
  font-family: var(--c360-font-mono);
  font-weight: 700;
  color: #0369A1;
}

/* Active Cell Outline (Excel Style) */
.c360-cell-active {
  outline: 2px solid var(--c360-royal-blue) !important;
  outline-offset: -2px;
  background: #FFFFFF !important;
  z-index: 2;
}

/* Validation Error Highlight */
.c360-cell-invalid {
  outline: 2px solid #DC2626 !important;
  outline-offset: -2px;
  background: #FEF2F2 !important;
}
.c360-cell-invalid::after {
  content: '!';
  position: absolute;
  right: 6px;
  top: 50%;
  transform: translateY(-50%);
  color: #DC2626;
  font-weight: 800;
  font-size: 0.75rem;
  pointer-events: none;
}

/* Cell Mod State Pill */
.c360-cell-mod-pill {
  position: absolute;
  top: 2px;
  left: 2px;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #F59E0B;
  pointer-events: none;
}

/* Select Dropdown within Cell */
.c360-grid-select {
  width: 100%;
  height: 100%;
  border: none;
  outline: none;
  padding: 0.35rem 0.65rem;
  font-family: inherit;
  font-size: 0.82rem;
  background: transparent;
  cursor: pointer;
  color: var(--c360-text-primary);
}

/* Status Badges in Grid */
.c360-status-badge {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  padding: 0.2rem 0.55rem;
  border-radius: 12px;
  font-size: 0.72rem;
  font-weight: 700;
}
.c360-status-active {
  background: #ECFDF5;
  color: #059669;
  border: 1px solid #A7F3D0;
}
.c360-status-inactive {
  background: #F1F5F9;
  color: #64748B;
  border: 1px solid #CBD5E1;
}

/* Action Buttons inside row */
.c360-row-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.35rem;
  padding: 0 0.5rem;
}
.c360-action-icon-btn {
  background: transparent;
  border: none;
  cursor: pointer;
  padding: 0.3rem;
  border-radius: 4px;
  color: #64748B;
  transition: all 0.15s;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.c360-action-icon-btn:hover {
  background: #F1F5F9;
  color: #0F172A;
}
.c360-action-icon-btn.btn-delete:hover {
  background: #FEE2E2;
  color: #DC2626;
}

/* Empty State */
.c360-empty-grid {
  padding: 3.5rem 1rem;
  text-align: center;
  color: var(--c360-text-muted);
}
.c360-empty-grid svg {
  margin-bottom: 0.75rem;
  opacity: 0.5;
}

/* Pagination Bar */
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
.c360-pagination-controls {
  display: flex;
  align-items: center;
  gap: 0.25rem;
}
.c360-page-btn {
  padding: 0.35rem 0.65rem;
  border: 1px solid var(--c360-border);
  background: #FFFFFF;
  border-radius: var(--c360-radius-sm);
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s;
  color: var(--c360-text-primary);
}
.c360-page-btn:hover:not(:disabled) {
  background: #F1F5F9;
  border-color: var(--c360-border-hover);
}
.c360-page-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}
.c360-page-btn.active {
  background: var(--c360-royal-blue);
  color: #FFFFFF;
  border-color: var(--c360-royal-blue);
}

/* Modal Windows */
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
.c360-modal-overlay.open {
  opacity: 1;
  pointer-events: auto;
}
.c360-modal-dialog {
  background: #FFFFFF;
  border-radius: var(--c360-radius-md);
  width: 90%;
  max-width: 580px;
  box-shadow: var(--c360-shadow-popover);
  border: 1px solid var(--c360-border);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  animation: slideUp 0.2s ease-out;
}
.c360-modal-header {
  padding: 1rem 1.4rem;
  background: var(--c360-navy-surface);
  color: #FFFFFF;
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.c360-modal-header h3 {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 700;
}
.c360-modal-close-btn {
  background: transparent;
  border: none;
  color: #FFFFFF;
  font-size: 1.35rem;
  cursor: pointer;
  opacity: 0.8;
}
.c360-modal-close-btn:hover {
  opacity: 1;
}
.c360-modal-body {
  padding: 1.4rem;
  color: var(--c360-text-primary);
  font-size: 0.88rem;
  max-height: 70vh;
  overflow-y: auto;
}
.c360-modal-footer {
  padding: 0.85rem 1.4rem;
  background: #F8FAFC;
  border-top: 1px solid var(--c360-border);
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}

/* File Drop Zone */
.c360-dropzone {
  border: 2px dashed #CBD5E1;
  border-radius: var(--c360-radius-md);
  padding: 2rem 1.5rem;
  text-align: center;
  background: #F8FAFC;
  cursor: pointer;
  transition: all 0.2s;
}
.c360-dropzone:hover,
.c360-dropzone.dragover {
  border-color: var(--c360-royal-blue);
  background: var(--c360-royal-blue-subtle);
}

/* Notification Toast */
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
  max-width: 450px;
  animation: slideInRight 0.25s ease-out;
}
.c360-toast-success { background: #065F46; color: #FFFFFF; }
.c360-toast-error   { background: #991B1B; color: #FFFFFF; }
.c360-toast-warning { background: #92400E; color: #FFFFFF; }
.c360-toast-info    { background: #075985; color: #FFFFFF; }

@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
@keyframes slideUp { from { transform: translateY(20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
@keyframes slideInRight { from { transform: translateX(50px); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
</style>

<div class="c360-master-container" id="c360MasterContainer">

  <!-- PAGE HEADER & BREADCRUMB -->
  <div class="c360-page-header">
    <div>
      <div class="c360-breadcrumb">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>dashboard.php">Dashboard</a>
        <span>&rsaquo;</span>
        <span>Master Management</span>
        <span>&rsaquo;</span>
        <span style="color: var(--c360-text-primary); font-weight: 700;"><?= htmlspecialchars($masterConfig['title']) ?></span>
      </div>
      <h1 class="c360-header-title">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="color: var(--c360-royal-blue);">
          <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
          <line x1="3" y1="9" x2="21" y2="9"></line>
          <line x1="9" y1="21" x2="9" y2="9"></line>
        </svg>
        <?= htmlspecialchars($masterConfig['title']) ?>
        <span class="c360-badge c360-badge-cyan" id="totalCountBadge" style="font-size: 0.76rem; padding: 0.15rem 0.55rem;">Loading...</span>
      </h1>
      <div class="c360-header-desc">
        <?= htmlspecialchars($masterConfig['description']) ?>
      </div>
    </div>

    <!-- Active Scope Pill -->
    <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
      <span class="c360-scope-tag" style="background: #EFF6FF; border-color: #BFDBFE; color: #1E40AF;">
        <span style="opacity: 0.75; margin-right: 4px;">Database:</span>
        <strong>Global Masters</strong>
      </span>
      <span class="c360-scope-tag">
        <span style="opacity: 0.7; margin-right: 4px;">Company:</span>
        <strong><?= htmlspecialchars($activeCompanyCode ?: '—') ?></strong>
      </span>
      <span class="c360-scope-tag" style="background: #F0FDF4; border-color: #BBF7D0; color: #15803D;">
        <span style="opacity: 0.7; margin-right: 4px;">Period:</span>
        <strong><?= htmlspecialchars($activePeriodName ?: 'Active') ?></strong>
      </span>
      <a href="<?= htmlspecialchars($baseUrlPrefix) ?>tb-mapping.php" class="c360-btn-secondary" style="text-decoration:none; height:32px; font-size:0.78rem;">Open TB Mapping &rarr;</a>
    </div>
  </div>

  <!-- DEACTIVATION REFERENCE WARNING BANNER -->
  <div id="masterDeactivationWarning" class="c360-scope-banner" style="display:none; background:#FFFBEB; border:1px solid #FCD34D; border-left:4px solid #F59E0B; border-radius:6px; padding:0.75rem 1rem; color:#92400E; justify-content:space-between; align-items:center; gap:0.75rem;">
    <span id="masterDeactivationWarningText" style="font-size:0.84rem; font-weight:600;"></span>
    <div style="display:flex; gap:0.45rem; align-items:center;">
      <a href="<?= htmlspecialchars($baseUrlPrefix) ?>tb-mapping.php" class="c360-btn-secondary" style="text-decoration:none; height:30px; font-size:0.76rem; color:#92400E; border-color:#FCD34D;">Review in TB Mapping</a>
      <button type="button" class="c360-btn-secondary" style="height:30px; font-size:0.76rem;" onclick="document.getElementById('masterDeactivationWarning').style.display='none'">Dismiss</button>
    </div>
  </div>

  <!-- KPI SUMMARY METRICS -->
  <div class="c360-kpi-grid">
    <div class="c360-kpi-card" style="border-left: 4px solid var(--c360-royal-blue);">
      <div class="c360-kpi-title">Total <?= htmlspecialchars($masterConfig['title']) ?></div>
      <div class="c360-kpi-val" id="kpiTotalCount">0</div>
      <div class="c360-kpi-sub" style="color: var(--c360-royal-blue);">
        <span>📊 Configured In Database</span>
      </div>
    </div>

    <div class="c360-kpi-card" style="border-left: 4px solid #059669;">
      <div class="c360-kpi-title">Active Records</div>
      <div class="c360-kpi-val" id="kpiActiveCount" style="color: #059669;">0</div>
      <div class="c360-kpi-sub" style="color: #059669;">
        <span>✔ Available for Costing &amp; Mapping</span>
      </div>
    </div>

    <div class="c360-kpi-card" style="border-left: 4px solid #64748B;">
      <div class="c360-kpi-title">Inactive Records</div>
      <div class="c360-kpi-val" id="kpiInactiveCount" style="color: #64748B;">0</div>
      <div class="c360-kpi-sub" style="color: #64748B;">
        <span>🔒 Archived / Preserved for Audit</span>
      </div>
    </div>

    <div class="c360-kpi-card" id="kpiUnsavedCard" style="border-left: 4px solid #F59E0B;">
      <div class="c360-kpi-title">Unsaved Changes</div>
      <div class="c360-kpi-val" id="kpiUnsavedCount" style="color: #D97706;">0</div>
      <div class="c360-kpi-sub" id="kpiUnsavedSub" style="color: #D97706;">
        <span>⚡ Ready to persist</span>
      </div>
    </div>
  </div>

  <!-- UNSAVED CHANGES ALERT BANNER -->
  <div class="c360-unsaved-banner" id="unsavedChangesBanner">
    <div style="display: flex; align-items: center; gap: 0.6rem;">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <span>You have <strong id="unsavedCountText">0</strong> unsaved modification(s). Changes will be lost if you navigate away without saving.</span>
    </div>
    <div style="display: flex; align-items: center; gap: 0.5rem;">
      <button type="button" class="c360-btn-secondary" style="height: 32px; font-size: 0.78rem;" onclick="masterGrid.cancelChanges()">Cancel Changes</button>
      <button type="button" class="c360-btn-primary" style="height: 32px; font-size: 0.78rem;" onclick="masterGrid.saveChanges()">Save Changes</button>
    </div>
  </div>

  <!-- MAIN SPREADSHEET CARD -->
  <div class="c360-sheet-card">

    <!-- TOOLBAR -->
    <div class="c360-sheet-toolbar">
      <!-- Search & Filters -->
      <div class="c360-tool-group-left">
        <div class="c360-search-box" style="position: relative;">
          <svg class="c360-search-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="masterSearchInput" class="c360-search-input" placeholder="Search by code, name, description..." oninput="masterGrid.onSearch(this.value)">
        </div>

        <button type="button" class="c360-filter-pill active" data-status="ALL" onclick="masterGrid.onFilterStatus('ALL', this)">All</button>
        <button type="button" class="c360-filter-pill" data-status="Active" onclick="masterGrid.onFilterStatus('Active', this)">Active</button>
        <button type="button" class="c360-filter-pill" data-status="Inactive" onclick="masterGrid.onFilterStatus('Inactive', this)">Inactive</button>

        <?php if ($currentMod === 'nature-of-expenses'): ?>
          <select id="categoryFilter" onchange="masterGrid.onFilterCategory(this.value)" style="height: 34px; padding: 0 0.5rem; font-size: 0.8rem; border: 1px solid var(--c360-border); border-radius: 6px; background: #FFF;">
            <option value="ALL">All Categories</option>
            <?php foreach ($masterConfig['extra_cols'][0]['options'] as $cat): ?>
              <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>

      <!-- Actions -->
      <div class="c360-tool-group-right">
        <?php if ($canCreate): ?>
          <button type="button" class="c360-btn-secondary" onclick="masterGrid.addRow()" title="Insert new row (Ctrl+Shift+A)">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
            Add Row
          </button>
          <button type="button" class="c360-btn-secondary" onclick="masterGrid.openAddMultipleModal()" title="Insert multiple blank rows">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
            Add Multiple Rows
          </button>
          <button type="button" class="c360-btn-secondary" onclick="masterGrid.openImportModal()" title="Upload CSV or Excel file">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
            Import File
          </button>
        <?php endif; ?>

        <?php if ($canExport): ?>
          <button type="button" class="c360-btn-secondary" onclick="masterGrid.exportCsv()" title="Export current dataset to CSV">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
            Export
          </button>
        <?php endif; ?>

        <?php if ($canDelete): ?>
          <button type="button" id="bulkDeleteBtn" class="c360-btn-secondary" style="display: none; color: #DC2626; border-color: #FECACA; background: #FEF2F2;" onclick="masterGrid.deleteSelectedRows()">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
            Delete (<span id="selectedCountText">0</span>)
          </button>
        <?php endif; ?>

        <?php if ($canEdit || $canCreate): ?>
          <button type="button" id="saveChangesBtn" class="c360-btn-primary" onclick="masterGrid.saveChanges()" disabled>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
            Save Changes
            <span id="saveBadgeCount" style="display: none; background: #FFFFFF; color: var(--c360-royal-blue); padding: 0.1rem 0.4rem; border-radius: 10px; font-size: 0.72rem; font-weight: 800;">0</span>
          </button>
          <button type="button" id="cancelChangesBtn" class="c360-btn-secondary" onclick="masterGrid.cancelChanges()" disabled>
            Cancel
          </button>
        <?php endif; ?>

        <button type="button" class="c360-btn-secondary" onclick="masterGrid.loadData()" title="Reload table from server">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
        </button>
      </div>
    </div>

    <!-- SPREADSHEET VIEWPORT -->
    <div class="c360-grid-viewport" id="gridViewport" tabindex="0">
      <table class="c360-excel-table" id="masterTable">
        <thead>
          <tr>
            <th class="c360-cell-index no-sort">#</th>
            <th class="c360-cell-select no-sort">
              <input type="checkbox" id="selectAllCheckbox" onchange="masterGrid.onToggleSelectAll(this.checked)" title="Select all rows">
            </th>
            <th style="width: 18%;" data-col="<?= htmlspecialchars($masterConfig['code_col']) ?>" onclick="masterGrid.onSort('<?= htmlspecialchars($masterConfig['code_col']) ?>')">
              <?= htmlspecialchars($masterConfig['code_label']) ?>
            </th>
            <th style="width: 25%;" data-col="<?= htmlspecialchars($masterConfig['name_col']) ?>" onclick="masterGrid.onSort('<?= htmlspecialchars($masterConfig['name_col']) ?>')">
              <?= htmlspecialchars($masterConfig['name_label']) ?>
            </th>
            <th style="width: 28%;" data-col="<?= htmlspecialchars($masterConfig['desc_col']) ?>" onclick="masterGrid.onSort('<?= htmlspecialchars($masterConfig['desc_col']) ?>')">
              <?= htmlspecialchars($masterConfig['desc_label']) ?>
            </th>

            <?php foreach ($masterConfig['extra_cols'] as $ec): ?>
              <th style="width: 15%;" data-col="<?= htmlspecialchars($ec['key']) ?>" onclick="masterGrid.onSort('<?= htmlspecialchars($ec['key']) ?>')">
                <?= htmlspecialchars($ec['label']) ?>
              </th>
            <?php endforeach; ?>

            <th style="width: 12%;" data-col="status" onclick="masterGrid.onSort('status')">
              Status
            </th>
            <th style="width: 80px; text-align: center;" class="no-sort">
              Actions
            </th>
          </tr>
        </thead>
        <tbody id="masterTableBody">
          <!-- Populated dynamically via master_spreadsheet.js -->
        </tbody>
      </table>
    </div>

    <!-- PAGINATION FOOTER -->
    <div class="c360-grid-footer">
      <div style="display: flex; align-items: center; gap: 0.75rem;">
        <span id="paginationInfo">Showing 0 to 0 of 0 records</span>
        <span style="opacity: 0.5;">|</span>
        <label style="display: flex; align-items: center; gap: 0.35rem;">
          <span>Per page:</span>
          <select id="perPageSelect" onchange="masterGrid.onPerPageChange(this.value)" style="border: 1px solid var(--c360-border); border-radius: 4px; padding: 0.2rem 0.4rem; font-size: 0.78rem; background: #FFF;">
            <option value="15">15</option>
            <option value="25" selected>25</option>
            <option value="50">50</option>
            <option value="100">100</option>
          </select>
        </label>
      </div>

      <div class="c360-pagination-controls" id="paginationControls">
        <!-- Rendered by JS -->
      </div>
    </div>

  </div>

</div>

<!-- MODAL 1: ADD MULTIPLE ROWS -->
<div class="c360-modal-overlay" id="addMultipleModal">
  <div class="c360-modal-dialog">
    <div class="c360-modal-header">
      <h3>Add Multiple Rows</h3>
      <button type="button" class="c360-modal-close-btn" onclick="masterGrid.closeAddMultipleModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <p style="margin-top: 0; color: var(--c360-text-secondary);">
        Specify how many blank editable rows you wish to insert into the spreadsheet. You can enter data manually or paste directly from Microsoft Excel.
      </p>
      <div style="margin-top: 1rem;">
        <label style="display: block; font-weight: 700; margin-bottom: 0.35rem;">Number of Rows:</label>
        <input type="number" id="multipleRowCountInput" min="1" max="100" value="5" style="width: 100%; padding: 0.5rem 0.75rem; border: 1.5px solid var(--c360-border); border-radius: 6px; font-size: 0.95rem;">
        <span style="font-size: 0.75rem; color: var(--c360-text-muted); margin-top: 0.25rem; display: block;">Maximum 100 rows per batch.</span>
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="masterGrid.closeAddMultipleModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" onclick="masterGrid.confirmAddMultipleRows()">Insert Rows</button>
    </div>
  </div>
</div>

<!-- MODAL 2: IMPORT CSV / EXCEL -->
<div class="c360-modal-overlay" id="importModal">
  <div class="c360-modal-dialog" style="max-width: 650px;">
    <div class="c360-modal-header">
      <h3>Import <?= htmlspecialchars($masterConfig['title']) ?></h3>
      <button type="button" class="c360-modal-close-btn" onclick="masterGrid.closeImportModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <p style="margin-top: 0; color: var(--c360-text-secondary);">
        Upload a CSV or Excel (.xlsx) file. Columns will be parsed into editable rows in the spreadsheet for your review before saving.
      </p>

      <div class="c360-dropzone" id="fileDropzone" onclick="document.getElementById('masterFileInput').click()">
        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#0077D7" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
        <div style="font-weight: 700; color: var(--c360-text-primary); margin-top: 0.5rem;">Click to select file or drag &amp; drop here</div>
        <div style="font-size: 0.78rem; color: var(--c360-text-muted); margin-top: 0.25rem;">Supported formats: .csv, .xlsx, .xls</div>
        <input type="file" id="masterFileInput" accept=".csv,.xlsx,.xls" style="display: none;" onchange="masterGrid.onFileSelected(this.files[0])">
      </div>

      <div id="fileSelectedInfo" style="display: none; margin-top: 1rem; padding: 0.75rem 1rem; background: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 6px; color: #166534; font-size: 0.82rem;">
        Selected: <strong id="selectedFileName">file.csv</strong> (<span id="selectedFileSize">0 KB</span>)
      </div>

      <div style="margin-top: 1.25rem; display: flex; justify-content: space-between; align-items: center; border-top: 1px solid var(--c360-border); padding-top: 1rem;">
        <span style="font-size: 0.78rem; color: var(--c360-text-secondary);">Need the official column headers?</span>
        <button type="button" class="c360-btn-secondary" style="font-size: 0.78rem; padding: 0.35rem 0.75rem;" onclick="masterGrid.downloadTemplate()">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
          Download Template
        </button>
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="masterGrid.closeImportModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnParseAndLoad" onclick="masterGrid.confirmImportFile()" disabled>Load Into Spreadsheet</button>
    </div>
  </div>
</div>

<!-- MODAL 3: BULK OPERATION RESULTS -->
<div class="c360-modal-overlay" id="resultsModal">
  <div class="c360-modal-dialog" style="max-width: 680px;">
    <div class="c360-modal-header" id="resultsModalHeader">
      <h3>Persistence Results</h3>
      <button type="button" class="c360-modal-close-btn" onclick="masterGrid.closeResultsModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="resultsModalBody">
      <!-- Dynamic list of row-wise results -->
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-primary" onclick="masterGrid.closeResultsModal()">Acknowledge</button>
    </div>
  </div>
</div>

<!-- TOAST NOTIFICATION CONTAINER -->
<div class="c360-toast-container" id="toastContainer"></div>

<!-- PASS PHP CONFIG TO CLIENTSIDE JAVASCRIPT -->
<script>
window.cost360MasterConfig = <?= json_encode($masterConfig, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>;
window.cost360Permissions = {
  canView:   <?= $canView ? 'true' : 'false' ?>,
  canCreate: <?= $canCreate ? 'true' : 'false' ?>,
  canEdit:   <?= $canEdit ? 'true' : 'false' ?>,
  canDelete: <?= $canDelete ? 'true' : 'false' ?>,
  canExport: <?= $canExport ? 'true' : 'false' ?>
};
window.cost360BaseUrlPrefix = "<?= htmlspecialchars($baseUrlPrefix) ?>";
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/master_spreadsheet.js?v=<?= @filemtime(__DIR__ . '/../assets/js/master_spreadsheet.js') ?: '1' ?>"></script>

