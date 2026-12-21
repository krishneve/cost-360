<?php
/**
 * COST360 - Phase 2 Classification Masters Workspace View
 * Reusable for:
 *   1. MIS Master (mis-master)
 *   2. Schedule III Group Master (schedule-iii-groups)
 *   3. Costing Basis Master (costing-basis)
 *
 * Matches the existing Cost Center Master visual design system 1:1.
 */

require_once __DIR__ . '/../config/auth.php';

$currentMod = $currentPage;
$authUserId = (int)($user['user_id'] ?? 0);

$masterSpecs = [
    'mis-master' => [
        'module_key'   => 'mis-master',
        'menu_code'    => 'MIS_MASTER',
        'api_endpoint' => 'api/mis_master_api.php',
        'title'        => 'MIS Master',
        'description'  => 'Define and manage MIS classification groups and reporting hierarchies for management reporting and financial analysis.',
        'code_label'   => 'MIS Code',
        'name_label'   => 'MIS Name',
        'min_table_w'  => '1080px',
        'columns'      => [
            ['key' => 'code',           'label' => 'MIS Code',        'type' => 'text',   'width' => '130px', 'required' => true],
            ['key' => 'name',           'label' => 'MIS Name',        'type' => 'text',   'width' => '190px', 'required' => true],
            ['key' => 'parent_id',      'label' => 'Parent MIS Group','type' => 'parent', 'width' => '190px'],
            ['key' => 'group_category', 'label' => 'Group Category',  'type' => 'select', 'width' => '145px', 'options_key' => 'suggested_group_categories', 'default' => 'Expense'],
            ['key' => 'description',    'label' => 'Description',     'type' => 'text',   'width' => '210px'],
            ['key' => 'display_order',  'label' => 'Display Order',   'type' => 'number', 'width' => '100px', 'default' => 10],
            ['key' => 'is_active',      'label' => 'Status',          'type' => 'status', 'width' => '110px', 'default' => true],
        ],
        'sample_template' => "code,name,parent_code,group_category,description,display_order,status\nMIS-REV,Revenue,,Income,Top-level revenue group,10,Active\nMIS-REV-DOM,Domestic Sales,MIS-REV,Income,Domestic product sales,11,Active\nMIS-EXP,Expenses,,Expense,Top-level expense group,20,Active",
    ],
    'schedule-iii-groups' => [
        'module_key'   => 'schedule-iii-groups',
        'menu_code'    => 'SCHEDULE_III_GROUP_MASTER',
        'api_endpoint' => 'api/schedule_iii_group_master_api.php',
        'title'        => 'Schedule III Group Master',
        'description'  => 'Manage Schedule III financial statement classifications and reporting structures across Balance Sheet and Profit & Loss.',
        'code_label'   => 'Schedule Code',
        'name_label'   => 'Schedule Name',
        'min_table_w'  => '1240px',
        'columns'      => [
            ['key' => 'code',              'label' => 'Schedule Code',  'type' => 'text',   'width' => '130px', 'required' => true],
            ['key' => 'name',              'label' => 'Schedule Name',  'type' => 'text',   'width' => '190px', 'required' => true],
            ['key' => 'parent_id',         'label' => 'Parent Group',   'type' => 'parent', 'width' => '180px'],
            ['key' => 'schedule_type',     'label' => 'Statement Type', 'type' => 'select', 'width' => '145px', 'options_key' => 'schedule_type', 'default' => 'Balance Sheet'],
            ['key' => 'schedule_division', 'label' => 'Division',       'type' => 'select', 'width' => '120px', 'options_key' => 'schedule_division', 'default' => 'Division I'],
            ['key' => 'group_category',    'label' => 'Group Category', 'type' => 'select_compat', 'width' => '170px', 'default' => 'Assets'],
            ['key' => 'display_order',     'label' => 'Display Order',  'type' => 'number', 'width' => '100px', 'default' => 10],
            ['key' => 'is_active',         'label' => 'Status',         'type' => 'status', 'width' => '110px', 'default' => true],
        ],
        'sample_template' => "code,name,parent_code,schedule_type,schedule_division,group_category,display_order,status\nSCH3-BS,Balance Sheet,,Balance Sheet,Division I,Assets,10,Active\nSCH3-BS-CA,Current Assets,SCH3-BS,Balance Sheet,Division I,Current Assets,11,Active\nSCH3-PL,Profit and Loss,,Profit and Loss,Division II,Income,20,Active",
    ],
    'costing-basis' => [
        'module_key'   => 'costing-basis',
        'menu_code'    => 'COSTING_BASIS_MASTER',
        'api_endpoint' => 'api/costing_basis_master_api.php',
        'title'        => 'Costing Basis Master',
        'description'  => 'Define and manage cost classifications, allocation bases, and costing treatment for manufacturing product costing.',
        'code_label'   => 'Costing Code',
        'name_label'   => 'Costing Basis Name',
        'min_table_w'  => '1680px',
        'columns'      => [
            ['key' => 'code',                    'label' => 'Costing Code',            'type' => 'text',   'width' => '125px', 'required' => true],
            ['key' => 'name',                    'label' => 'Costing Basis Name',      'type' => 'text',   'width' => '180px', 'required' => true],
            ['key' => 'parent_id',               'label' => 'Parent Group',            'type' => 'parent', 'width' => '165px'],
            ['key' => 'cost_nature',             'label' => 'Cost Nature',             'type' => 'select', 'width' => '105px', 'options_key' => 'cost_nature', 'default' => 'Direct'],
            ['key' => 'cost_element',            'label' => 'Cost Element',            'type' => 'select', 'width' => '135px', 'options_key' => 'cost_element', 'default' => 'Material'],
            ['key' => 'cost_behavior',           'label' => 'Cost Behaviour',          'type' => 'select', 'width' => '125px', 'options_key' => 'cost_behavior', 'default' => 'Variable'],
            ['key' => 'functional_area',         'label' => 'Functional Area',         'type' => 'select', 'width' => '155px', 'options_key' => 'functional_area', 'default' => 'Production'],
            ['key' => 'allocation_required',     'label' => 'Allocation Required',     'type' => 'bool',   'width' => '115px', 'default' => false],
            ['key' => 'allocation_method',       'label' => 'Allocation Method',       'type' => 'select_alloc', 'width' => '160px', 'options_key' => 'allocation_method', 'default' => 'Not applicable'],
            ['key' => 'include_in_product_cost', 'label' => 'Include in Product Cost', 'type' => 'bool',   'width' => '125px', 'default' => true],
            ['key' => 'is_active',               'label' => 'Status',                  'type' => 'status', 'width' => '105px', 'default' => true],
        ],
        'sample_template' => "code,name,parent_code,cost_nature,cost_element,cost_behavior,functional_area,allocation_required,allocation_method,include_in_product_cost,status\nCB-DM,Direct Material,,Direct,Material,Variable,Production,No,Not applicable,Yes,Active\nCB-FOH,Factory Overhead,,Indirect,Overhead,Fixed,Production,Yes,Machine Hours,Yes,Active",
    ],
];

$masterConfig = $masterSpecs[$currentMod] ?? $masterSpecs['mis-master'];
$menuCode = $masterConfig['menu_code'];

$hasPerms = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId);
$canView   = $hasPerms || userHasPermission('VIEW', $menuCode, $authUserId) || userHasPermission('VIEW', 'MASTER_MANAGEMENT', $authUserId);
$canCreate = $hasPerms || userHasPermission('CREATE', $menuCode, $authUserId) || userHasPermission('CREATE', 'MASTER_MANAGEMENT', $authUserId);
$canEdit   = $hasPerms || userHasPermission('EDIT', $menuCode, $authUserId) || userHasPermission('EDIT', 'MASTER_MANAGEMENT', $authUserId);
$canDelete = $hasPerms || userHasPermission('DELETE', $menuCode, $authUserId) || userHasPermission('DELETE', 'MASTER_MANAGEMENT', $authUserId);
$canExport = $hasPerms || userHasPermission('EXPORT', $menuCode, $authUserId) || userHasPermission('EXPORT', 'MASTER_MANAGEMENT', $authUserId);

if (!$canView) {
    echo '<div class="c360-scope-banner" style="background: #FEF2F2; border-color: #FECACA; color: #DC2626;">';
    echo '<strong>Access Denied:</strong> You do not have view permissions for ' . htmlspecialchars($masterConfig['title']) . '.';
    echo '</div>';
    return;
}
?>

<link rel="stylesheet" href="<?= htmlspecialchars($baseUrlPrefix) ?>assets/css/cost360-core.css">
<style>
/* Matches COST360 Cost Center Master Design System */
.c360-master-container { display: flex; flex-direction: column; gap: 1.25rem; padding-bottom: 2rem; }
.c360-page-header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; }
.c360-breadcrumb { display: flex; align-items: center; gap: 0.4rem; font-size: 0.78rem; color: var(--c360-text-secondary); margin-bottom: 0.35rem; font-weight: 500; }
.c360-breadcrumb a { color: var(--c360-royal-blue); text-decoration: none; }
.c360-breadcrumb a:hover { text-decoration: underline; }
.c360-header-title { margin: 0; font-size: 1.45rem; font-weight: 700; color: var(--c360-text-primary); display: flex; align-items: center; gap: 0.65rem; }
.c360-header-desc { font-size: 0.85rem; color: var(--c360-text-secondary); margin-top: 0.25rem; }
.c360-scope-tag { display: inline-flex; align-items: center; padding: 0.32rem 0.7rem; background: #F1F5F9; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.78rem; color: var(--c360-text-primary); }

.c360-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1rem; }
@media (max-width: 1024px) { .c360-kpi-grid { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 600px)  { .c360-kpi-grid { grid-template-columns: 1fr; } }
.c360-kpi-card { background: #FFFFFF; border: 1px solid var(--c360-border); border-radius: var(--c360-radius-md); padding: 1rem 1.15rem; box-shadow: var(--c360-shadow-sm); display: flex; flex-direction: column; gap: 0.3rem; }
.c360-kpi-title { font-size: 0.73rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--c360-text-muted); }
.c360-kpi-val { font-size: 1.55rem; font-weight: 800; color: var(--c360-text-primary); line-height: 1.15; }
.c360-kpi-sub { font-size: 0.75rem; font-weight: 600; display: flex; align-items: center; gap: 0.3rem; }

.c360-unsaved-banner { display: none; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; padding: 0.75rem 1.1rem; background: #FFFBEB; border: 1px solid #FCD34D; border-left: 4px solid #F59E0B; border-radius: var(--c360-radius-sm); color: #92400E; font-size: 0.84rem; }
.c360-unsaved-banner.visible { display: flex; }

.c360-sheet-card { background: #FFFFFF; border: 1px solid var(--c360-border); border-radius: var(--c360-radius-md); box-shadow: var(--c360-shadow-sm); overflow: hidden; display: flex; flex-direction: column; }
.c360-sheet-toolbar { padding: 0.85rem 1.1rem; border-bottom: 1px solid var(--c360-border); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; }
.c360-tool-group-left, .c360-tool-group-right { display: flex; align-items: center; flex-wrap: wrap; gap: 0.45rem; }
.c360-search-input { height: 34px; width: 240px; padding: 0 0.75rem 0 2rem; border: 1px solid var(--c360-border); border-radius: 6px; font-size: 0.82rem; background: #FFFFFF; color: var(--c360-text-primary); }
.c360-search-input:focus { outline: none; border-color: var(--c360-royal-blue); }
.c360-search-icon { position: absolute; left: 0.65rem; top: 50%; transform: translateY(-50%); color: var(--c360-text-muted); pointer-events: none; }

.c360-filter-pill { height: 34px; padding: 0 0.8rem; border: 1px solid var(--c360-border); background: #FFFFFF; color: var(--c360-text-secondary); border-radius: 6px; font-size: 0.8rem; font-weight: 600; cursor: pointer; transition: all 0.15s; }
.c360-filter-pill:hover { background: #F1F5F9; }
.c360-filter-pill.active { background: var(--c360-royal-blue); color: #FFFFFF; border-color: var(--c360-royal-blue); }

.c360-btn-primary, .c360-btn-secondary { height: 34px; padding: 0 0.85rem; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; transition: all 0.15s; border: 1px solid transparent; }
.c360-btn-primary { background: var(--c360-royal-blue); color: #FFFFFF; }
.c360-btn-primary:hover:not(:disabled) { background: #005FA8; }
.c360-btn-primary:disabled { opacity: 0.5; cursor: not-allowed; }
.c360-btn-secondary { background: #FFFFFF; color: var(--c360-text-primary); border-color: var(--c360-border); }
.c360-btn-secondary:hover:not(:disabled) { background: #F1F5F9; }
.c360-btn-secondary:disabled { opacity: 0.5; cursor: not-allowed; }

.c360-grid-viewport { width: 100%; overflow-x: auto; max-height: 62vh; overflow-y: auto; }
.c360-excel-table { width: 100%; border-collapse: collapse; font-size: 0.81rem; table-layout: fixed; }
.c360-excel-table thead th { position: sticky; top: 0; z-index: 3; background: #F1F5F9; color: var(--c360-text-primary); font-weight: 700; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.03em; padding: 0.6rem 0.55rem; border-bottom: 2px solid #CBD5E1; border-right: 1px solid #E2E8F0; text-align: left; cursor: pointer; user-select: none; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.c360-excel-table thead th.no-sort { cursor: default; }
.c360-excel-table tbody td { padding: 0.32rem 0.4rem; border-bottom: 1px solid #E2E8F0; border-right: 1px solid #F1F5F9; vertical-align: middle; background: #FFFFFF; }
.c360-excel-table tbody tr:hover td { background: #F8FAFC; }
.c360-excel-table tbody tr.row-new td { background: #F0FDF4; }
.c360-excel-table tbody tr.row-modified td { background: #FFFBEB; }
.c360-excel-table tbody tr.row-deleted td { background: #FEF2F2; opacity: 0.65; text-decoration: line-through; }
.c360-excel-table tbody tr.row-error td { background: #FEF2F2; }

.c360-cell-index { width: 42px; text-align: center !important; color: var(--c360-text-muted); font-weight: 600; background: #F8FAFC !important; }
.c360-cell-select { width: 38px; text-align: center !important; }
.c360-cell-input, .c360-cell-select-input { width: 100%; height: 28px; padding: 0 0.4rem; border: 1px solid transparent; border-radius: 4px; font-size: 0.8rem; background: transparent; color: var(--c360-text-primary); font-family: inherit; }
.c360-cell-input:hover, .c360-cell-select-input:hover { border-color: #CBD5E1; background: #FFFFFF; }
.c360-cell-input:focus, .c360-cell-select-input:focus { outline: none; border-color: var(--c360-royal-blue); background: #FFFFFF; box-shadow: 0 0 0 2px rgba(0, 119, 215, 0.15); }
.c360-cell-input:disabled, .c360-cell-select-input:disabled { color: var(--c360-text-muted); cursor: not-allowed; }

.c360-status-pill { display: inline-flex; align-items: center; padding: 0.15rem 0.5rem; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
.c360-status-active { background: #DCFCE7; color: #166534; }
.c360-status-inactive { background: #F1F5F9; color: #475569; }
.c360-hierarchy-chip { font-size: 0.7rem; padding: 0.1rem 0.38rem; border-radius: 4px; background: #EFF6FF; color: #1D4ED8; font-weight: 700; margin-right: 4px; }

.c360-grid-footer { padding: 0.75rem 1.1rem; border-top: 1px solid var(--c360-border); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; font-size: 0.8rem; color: var(--c360-text-secondary); }
.c360-pagination-controls { display: flex; align-items: center; gap: 0.3rem; }
.c360-page-btn { min-width: 30px; height: 30px; padding: 0 0.55rem; border: 1px solid var(--c360-border); background: #FFFFFF; color: var(--c360-text-primary); border-radius: 5px; font-size: 0.78rem; font-weight: 600; cursor: pointer; }
.c360-page-btn.active { background: var(--c360-royal-blue); color: #FFFFFF; border-color: var(--c360-royal-blue); }
.c360-page-btn:disabled { opacity: 0.45; cursor: not-allowed; }

.c360-modal-overlay { display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55); z-index: 9999; align-items: center; justify-content: center; padding: 1rem; }
.c360-modal-overlay.open { display: flex; }
.c360-modal-dialog { background: #FFFFFF; border-radius: 10px; width: 100%; max-width: 480px; box-shadow: 0 20px 50px rgba(0,0,0,0.25); overflow: hidden; }
.c360-modal-header { background: var(--c360-navy-dark, #033665); color: #FFFFFF; padding: 0.95rem 1.35rem; display: flex; justify-content: space-between; align-items: center; }
.c360-modal-header h3 { margin: 0; font-size: 1.02rem; font-weight: 700; }
.c360-modal-close-btn { background: transparent; border: none; color: #FFFFFF; font-size: 1.35rem; cursor: pointer; opacity: 0.85; }
.c360-modal-body { padding: 1.25rem 1.35rem; color: var(--c360-text-primary); font-size: 0.86rem; max-height: 70vh; overflow-y: auto; }
.c360-modal-footer { padding: 0.85rem 1.35rem; background: #F8FAFC; border-top: 1px solid var(--c360-border); display: flex; justify-content: flex-end; gap: 0.5rem; }
.c360-dropzone { border: 2px dashed #CBD5E1; border-radius: 8px; padding: 1.8rem 1.2rem; text-align: center; background: #F8FAFC; cursor: pointer; }
.c360-dropzone:hover, .c360-dropzone.dragover { border-color: var(--c360-royal-blue); background: #EFF6FF; }

.c360-toast-container { position: fixed; bottom: 1.5rem; right: 1.5rem; display: flex; flex-direction: column; gap: 0.5rem; z-index: 10000; }
.c360-toast { padding: 0.8rem 1.2rem; border-radius: 6px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); font-size: 0.84rem; font-weight: 600; color: #FFFFFF; min-width: 280px; max-width: 440px; }
.c360-toast-success { background: #065F46; }
.c360-toast-error   { background: #991B1B; }
.c360-toast-warning { background: #92400E; }
.c360-toast-info    { background: #075985; }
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
      <div class="c360-header-desc"><?= htmlspecialchars($masterConfig['description']) ?></div>
    </div>

    <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
      <span class="c360-scope-tag" style="background: #EFF6FF; border-color: #BFDBFE; color: #1E40AF;"><span style="opacity: 0.75; margin-right: 4px;">Database:</span><strong>Global Masters</strong></span>
      <span class="c360-scope-tag"><span style="opacity: 0.7; margin-right: 4px;">Company:</span><strong><?= htmlspecialchars($activeCompanyCode ?: 'GLOBAL') ?></strong></span>
      <span class="c360-scope-tag" style="background: #F0FDF4; border-color: #BBF7D0; color: #15803D;"><span style="opacity: 0.7; margin-right: 4px;">Period:</span><strong><?= htmlspecialchars($activePeriodName ?: 'Active') ?></strong></span>
      <a href="<?= htmlspecialchars($baseUrlPrefix) ?>tb-mapping.php" class="c360-btn-secondary" style="text-decoration:none; height:32px; font-size:0.78rem;">Open TB Mapping &rarr;</a>
    </div>
  </div>

  <!-- DEACTIVATION REFERENCE WARNING BANNER -->
  <div id="cmDeactivationWarning" style="display:none; background:#FFFBEB; border:1px solid #FCD34D; border-left:4px solid #F59E0B; border-radius:6px; padding:0.75rem 1rem; color:#92400E; justify-content:space-between; align-items:center; gap:0.75rem;">
    <span id="cmDeactivationWarningText" style="font-size:0.84rem; font-weight:600;"></span>
    <div style="display:flex; gap:0.45rem; align-items:center;">
      <a href="<?= htmlspecialchars($baseUrlPrefix) ?>tb-mapping.php" class="c360-btn-secondary" style="text-decoration:none; height:30px; font-size:0.76rem; color:#92400E; border-color:#FCD34D;">Review in TB Mapping</a>
      <button type="button" class="c360-btn-secondary" style="height:30px; font-size:0.76rem;" onclick="document.getElementById('cmDeactivationWarning').style.display='none'">Dismiss</button>
    </div>
  </div>

  <!-- 4 SUMMARY CARDS -->
  <div class="c360-kpi-grid">
    <div class="c360-kpi-card" style="border-left: 4px solid var(--c360-royal-blue);">
      <div class="c360-kpi-title">Total Master Records</div>
      <div class="c360-kpi-val" id="kpiTotalCount">0</div>
      <div class="c360-kpi-sub" style="color: var(--c360-royal-blue);"><span>Configured in Database</span></div>
    </div>
    <div class="c360-kpi-card" style="border-left: 4px solid #059669;">
      <div class="c360-kpi-title">Active Records</div>
      <div class="c360-kpi-val" id="kpiActiveCount" style="color: #059669;">0</div>
      <div class="c360-kpi-sub" style="color: #059669;"><span>Available for Mapping</span></div>
    </div>
    <div class="c360-kpi-card" style="border-left: 4px solid #64748B;">
      <div class="c360-kpi-title">Inactive Records</div>
      <div class="c360-kpi-val" id="kpiInactiveCount" style="color: #64748B;">0</div>
      <div class="c360-kpi-sub" style="color: #64748B;"><span>Archived / Preserved for Audit</span></div>
    </div>
    <div class="c360-kpi-card" style="border-left: 4px solid #F59E0B;">
      <div class="c360-kpi-title">Unsaved Changes</div>
      <div class="c360-kpi-val" id="kpiUnsavedCount" style="color: #D97706;">0</div>
      <div class="c360-kpi-sub" style="color: #D97706;"><span>Ready to Persist</span></div>
    </div>
  </div>

  <!-- UNSAVED CHANGES ALERT BANNER -->
  <div class="c360-unsaved-banner" id="unsavedChangesBanner">
    <div>You have <strong id="unsavedCountText">0</strong> unsaved modification(s). Review and click <strong>Save Changes</strong> to persist.</div>
    <div style="display: flex; align-items: center; gap: 0.5rem;">
      <button type="button" class="c360-btn-secondary" style="height: 30px;" onclick="cmGrid.cancelChanges()">Cancel</button>
      <button type="button" class="c360-btn-primary" style="height: 30px;" onclick="cmGrid.saveChanges()">Save Changes</button>
    </div>
  </div>

  <!-- MAIN DATA TABLE CARD -->
  <div class="c360-sheet-card">
    <div class="c360-sheet-toolbar">
      <div class="c360-tool-group-left">
        <div style="position: relative;">
          <svg class="c360-search-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="cmSearchInput" class="c360-search-input" placeholder="Search by code, name, description..." oninput="cmGrid.onSearch(this.value)">
        </div>
        <button type="button" class="c360-filter-pill active" data-status="ALL" onclick="cmGrid.onFilterStatus('ALL', this)">All</button>
        <button type="button" class="c360-filter-pill" data-status="true" onclick="cmGrid.onFilterStatus('true', this)">Active</button>
        <button type="button" class="c360-filter-pill" data-status="false" onclick="cmGrid.onFilterStatus('false', this)">Inactive</button>
        <select id="cmSecondaryFilter" onchange="cmGrid.onSecondaryFilter(this.value)" style="height: 34px; padding: 0 0.55rem; font-size: 0.8rem; border: 1px solid var(--c360-border); border-radius: 6px; background: #FFF;">
          <option value="ALL">All Categories / Types</option>
        </select>
      </div>

      <div class="c360-tool-group-right">
        <?php if ($canCreate): ?>
          <button type="button" class="c360-btn-secondary" onclick="cmGrid.addRow()">+ Add Row</button>
          <button type="button" class="c360-btn-secondary" onclick="cmGrid.openAddMultipleModal()">Add Multiple Rows</button>
          <button type="button" class="c360-btn-secondary" onclick="cmGrid.openImportModal()">Import File</button>
        <?php endif; ?>
        <?php if ($canExport): ?>
          <button type="button" class="c360-btn-secondary" onclick="cmGrid.exportCsv()">Export</button>
        <?php endif; ?>
        <?php if ($canDelete): ?>
          <button type="button" id="cmBulkDeleteBtn" class="c360-btn-secondary" style="display:none; color:#DC2626; border-color:#FECACA; background:#FEF2F2;" onclick="cmGrid.markSelectedDeleted()">Delete (<span id="cmSelectedCount">0</span>)</button>
        <?php endif; ?>
        <?php if ($canEdit || $canCreate): ?>
          <button type="button" id="cmSaveBtn" class="c360-btn-primary" onclick="cmGrid.saveChanges()" disabled>
            Save Changes <span id="cmSaveBadge" style="display:none; background:#FFF; color:var(--c360-royal-blue); padding:0.05rem 0.38rem; border-radius:10px; font-size:0.72rem; font-weight:800;">0</span>
          </button>
          <button type="button" id="cmCancelBtn" class="c360-btn-secondary" onclick="cmGrid.cancelChanges()" disabled>Cancel</button>
        <?php endif; ?>
        <button type="button" class="c360-btn-secondary" onclick="cmGrid.refresh()" title="Refresh">&#x21BB; Refresh</button>
      </div>
    </div>

    <div class="c360-grid-viewport" id="cmGridViewport">
      <table class="c360-excel-table" id="cmTable" style="min-width: <?= htmlspecialchars($masterConfig['min_table_w']) ?>;">
        <thead>
          <tr>
            <th class="c360-cell-index no-sort">#</th>
            <th class="c360-cell-select no-sort"><input type="checkbox" id="cmSelectAll" onchange="cmGrid.toggleSelectAll(this.checked)"></th>
            <?php foreach ($masterConfig['columns'] as $col): ?>
              <th style="width: <?= htmlspecialchars($col['width']) ?>;" onclick="cmGrid.onSort('<?= htmlspecialchars($col['key']) ?>')"><?= htmlspecialchars($col['label']) ?></th>
            <?php endforeach; ?>
            <th style="width: 85px; text-align: center;" class="no-sort">Actions</th>
          </tr>
        </thead>
        <tbody id="cmTableBody"></tbody>
      </table>
    </div>

    <div class="c360-grid-footer">
      <div style="display: flex; align-items: center; gap: 0.75rem;">
        <span id="cmPaginationInfo">Showing 0 to 0 of 0 records</span>
        <span>|</span>
        <label style="display: flex; align-items: center; gap: 0.35rem;">
          <span>Per page:</span>
          <select id="cmPerPageSelect" onchange="cmGrid.onPerPageChange(this.value)" style="border: 1px solid var(--c360-border); border-radius: 4px; padding: 0.2rem 0.4rem; font-size: 0.78rem; background: #FFF;">
            <option value="15">15</option>
            <option value="25" selected>25</option>
            <option value="50">50</option>
            <option value="100">100</option>
          </select>
        </label>
      </div>
      <div class="c360-pagination-controls" id="cmPaginationControls"></div>
    </div>
  </div>
</div>

<!-- MODAL: ADD MULTIPLE ROWS -->
<div class="c360-modal-overlay" id="cmAddMultipleModal">
  <div class="c360-modal-dialog">
    <div class="c360-modal-header">
      <h3>Add Multiple Rows</h3>
      <button type="button" class="c360-modal-close-btn" onclick="cmGrid.closeAddMultipleModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <label style="display:block; font-weight:700; margin-bottom:0.4rem;">Number of blank editable rows to insert (1–100):</label>
      <input type="number" id="cmMultiRowCount" min="1" max="100" value="5" style="width:100%; padding:0.5rem 0.75rem; border:1px solid var(--c360-border); border-radius:6px;">
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="cmGrid.closeAddMultipleModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" onclick="cmGrid.confirmAddMultipleRows()">Insert Rows</button>
    </div>
  </div>
</div>

<!-- MODAL: IMPORT CSV -->
<div class="c360-modal-overlay" id="cmImportModal">
  <div class="c360-modal-dialog" style="max-width: 680px;">
    <div class="c360-modal-header">
      <h3>Import <?= htmlspecialchars($masterConfig['title']) ?></h3>
      <button type="button" class="c360-modal-close-btn" onclick="cmGrid.closeImportModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <p style="margin-top:0; color:var(--c360-text-secondary);">Upload a CSV file. Rows are validated and previewed below before loading into the editable table.</p>
      <div class="c360-dropzone" onclick="document.getElementById('cmFileInput').click()">
        <div style="font-weight:700;">Click to select a .csv file</div>
        <div style="font-size:0.78rem; color:var(--c360-text-muted); margin-top:0.25rem;">Download the template below for exact column headers</div>
        <input type="file" id="cmFileInput" accept=".csv" style="display:none;" onchange="cmGrid.onImportFileSelected(this.files[0])">
      </div>
      <div id="cmImportPreviewBox" style="display:none; margin-top:1rem;"></div>
      <div style="margin-top:1rem; display:flex; justify-content:space-between; align-items:center; border-top:1px solid var(--c360-border); padding-top:0.85rem;">
        <span style="font-size:0.78rem; color:var(--c360-text-secondary);">Need the official headers?</span>
        <button type="button" class="c360-btn-secondary" onclick="cmGrid.downloadTemplate()">Download CSV Template</button>
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="cmGrid.closeImportModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="cmConfirmImportBtn" onclick="cmGrid.confirmImportRows()" disabled>Load Valid Rows</button>
    </div>
  </div>
</div>

<!-- MODAL: SAVE RESULTS -->
<div class="c360-modal-overlay" id="cmResultsModal">
  <div class="c360-modal-dialog" style="max-width: 620px;">
    <div class="c360-modal-header">
      <h3>Persistence Results</h3>
      <button type="button" class="c360-modal-close-btn" onclick="cmGrid.closeResultsModal()">&times;</button>
    </div>
    <div class="c360-modal-body" id="cmResultsBody"></div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-primary" onclick="cmGrid.closeResultsModal()">Close</button>
    </div>
  </div>
</div>

<div class="c360-toast-container" id="cmToastContainer"></div>

<script>
window.c360ClassificationConfig = <?= json_encode($masterConfig, JSON_UNESCAPED_SLASHES) ?>;
window.c360ClassificationPerms = {
  canView:   <?= $canView ? 'true' : 'false' ?>,
  canCreate: <?= $canCreate ? 'true' : 'false' ?>,
  canEdit:   <?= $canEdit ? 'true' : 'false' ?>,
  canDelete: <?= $canDelete ? 'true' : 'false' ?>,
  canExport: <?= $canExport ? 'true' : 'false' ?>
};
window.c360BaseUrlPrefix = <?= json_encode($baseUrlPrefix) ?>;
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/classification_masters.js"></script>
