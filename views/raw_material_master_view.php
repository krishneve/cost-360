<?php
/**
 * Cost360 - Raw Material Master Frontend View (Phase 2)
 * Customer-specific Raw Material Master workspace operating on `public.items`
 * filtered to canonical `item_type = 'Raw Material'`.
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? 0);
$menuCode   = 'RAW_MATERIAL_MASTER';

$isAdmin   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId);
$canView   = $isAdmin || userHasPermission('can_view', $menuCode, $authUserId) || userHasMenuAccess($menuCode, $authUserId);
$canCreate = $isAdmin || userHasPermission('can_create', $menuCode, $authUserId);
$canEdit   = $isAdmin || userHasPermission('can_edit', $menuCode, $authUserId);

if (!$canView) {
    echo '<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:1rem 1.25rem;color:#DC2626;font-size:0.9rem;">';
    echo '<strong>Access Denied:</strong> You do not have view permissions for Raw Material Master.';
    echo '</div>';
    return;
}

$hasSelectedCustomer = (!empty($activeCustomerId) && is_numeric($activeCustomerId) && (int)$activeCustomerId > 0);
$customerContextLabel = $hasSelectedCustomer
    ? ($activeCustomerName ?: ('Customer #' . (int)$activeCustomerId))
    : 'No customer selected';

$rmClientConfig = [
    'baseUrlPrefix'   => $baseUrlPrefix,
    'apiEndpoint'     => $baseUrlPrefix . 'api/raw_material_master_api.php',
    'customerId'      => $hasSelectedCustomer ? (int)$activeCustomerId : null,
    'customerName'    => $hasSelectedCustomer ? (string)$activeCustomerName : '',
    'canonicalType'   => 'Raw Material',
    'defaultPageSize' => 25,
    'pageSizeOptions' => [25, 50, 100, 200],
    'permissions'     => [
        'view'   => $canView,
        'create' => $canCreate,
        'edit'   => $canEdit,
    ],
];
?>

<style>
.c360-rm-wrap { display: flex; flex-direction: column; gap: 1.15rem; padding-bottom: 2rem; min-width: 0; }
.c360-rm-header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; }
.c360-rm-breadcrumb { display: flex; align-items: center; gap: 0.4rem; font-size: 0.78rem; color: var(--c360-text-secondary, #587389); margin-bottom: 0.35rem; font-weight: 500; }
.c360-rm-breadcrumb a { color: var(--c360-royal-blue, #0077D7); text-decoration: none; }
.c360-rm-breadcrumb a:hover { text-decoration: underline; }
.c360-rm-title { margin: 0; font-size: 1.45rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); }
.c360-rm-subtitle { font-size: 0.85rem; color: var(--c360-text-secondary, #587389); margin-top: 0.25rem; }
.c360-rm-actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.c360-rm-scope { display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.36rem 0.72rem; border-radius: 6px; font-size: 0.78rem; font-weight: 600; background: #EFF6FF; border: 1px solid #BFDBFE; color: #1E40AF; }
.c360-rm-scope.warn { background: #FFFBEB; border-color: #FCD34D; color: #92400E; }

.c360-rm-btn { height: 34px; padding: 0 0.88rem; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; border: 1px solid var(--c360-border, #E2E8F0); background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; white-space: nowrap; transition: background 0.15s, border-color 0.15s; }
.c360-rm-btn:hover:not(:disabled) { background: #F1F5F9; border-color: #CBD5E1; }
.c360-rm-btn:disabled { opacity: 0.55; cursor: not-allowed; }
.c360-rm-btn-primary { background: var(--c360-royal-blue, #0077D7); color: #FFFFFF; border-color: var(--c360-royal-blue, #0077D7); }
.c360-rm-btn-primary:hover:not(:disabled) { background: var(--c360-royal-blue-hover, #0060B6); border-color: var(--c360-royal-blue-hover, #0060B6); }
.c360-rm-btn-xs { height: 26px; padding: 0 0.55rem; font-size: 0.73rem; border-radius: 5px; }
.c360-rm-btn-danger-soft { color: #B91C1C; border-color: #FECACA; background: #FEF2F2; }
.c360-rm-btn-danger-soft:hover:not(:disabled) { background: #FEE2E2; }
.c360-rm-btn-success-soft { color: #047857; border-color: #A7F3D0; background: #ECFDF5; }
.c360-rm-btn-success-soft:hover:not(:disabled) { background: #D1FAE5; }

.c360-rm-kpi-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0.9rem; }
@media (max-width: 720px) { .c360-rm-kpi-grid { grid-template-columns: 1fr; } }
.c360-rm-kpi { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; padding: 0.9rem 1.05rem; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); display: flex; flex-direction: column; gap: 0.25rem; }
.c360-rm-kpi-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--c360-text-secondary, #587389); }
.c360-rm-kpi-val { font-size: 1.5rem; font-weight: 800; color: var(--c360-text-primary, #0E2942); line-height: 1.2; font-variant-numeric: tabular-nums; }
.c360-rm-kpi-val.active { color: #059669; }
.c360-rm-kpi-val.inactive { color: #64748B; }
.c360-rm-kpi-sub { font-size: 0.73rem; color: var(--c360-text-muted, #8CA2B3); }

.c360-rm-notice { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.7rem 1rem; border-radius: 7px; font-size: 0.82rem; background: #FFFBEB; border: 1px solid #FDE68A; color: #92400E; }
.c360-rm-notice.err { background: #FEF2F2; border-color: #FECACA; color: #991B1B; }
.c360-rm-notice.ok  { background: #ECFDF5; border-color: #A7F3D0; color: #065F46; }

.c360-rm-filter-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); padding: 0.95rem 1.05rem; }
.c360-rm-filter-grid { display: grid; grid-template-columns: 1.6fr repeat(5, minmax(0, 1fr)) auto; gap: 0.7rem 0.75rem; align-items: end; }
@media (max-width: 1250px) { .c360-rm-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 680px)  { .c360-rm-filter-grid { grid-template-columns: 1fr; } }

.c360-rm-field { display: flex; flex-direction: column; gap: 0.28rem; min-width: 0; }
.c360-rm-field label { font-size: 0.73rem; font-weight: 600; color: var(--c360-text-secondary, #587389); }
.c360-rm-input, .c360-rm-select { width: 100%; height: 34px; padding: 0 0.65rem; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 6px; font-size: 0.81rem; background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; box-sizing: border-box; }
.c360-rm-input:focus, .c360-rm-select:focus { outline: none; border-color: var(--c360-royal-blue, #0077D7); box-shadow: 0 0 0 2px rgba(0, 119, 215, 0.14); }
.c360-rm-input[readonly] { background: #F8FAFC; color: #475569; }
.c360-rm-input.invalid { border-color: #DC2626; box-shadow: 0 0 0 2px rgba(220, 38, 38, 0.1); }
.c360-rm-field-err { font-size: 0.72rem; color: #DC2626; min-height: 0.85rem; }

.c360-rm-table-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); overflow: hidden; }
.c360-rm-table-scroll { overflow-x: auto; }
.c360-rm-table { width: 100%; border-collapse: collapse; font-size: 0.81rem; min-width: 980px; }
.c360-rm-table thead th { text-align: left; padding: 0.72rem 0.75rem; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; color: #475569; background: #F8FAFC; border-bottom: 1px solid #E2E8F0; white-space: nowrap; }
.c360-rm-table thead th.sortable { cursor: pointer; user-select: none; }
.c360-rm-table thead th.sortable:hover { color: #0077D7; }
.c360-rm-table thead th.num, .c360-rm-table tbody td.num { text-align: right; font-variant-numeric: tabular-nums; }
.c360-rm-table tbody td { padding: 0.65rem 0.75rem; border-bottom: 1px solid #F1F5F9; color: #1E293B; vertical-align: middle; }
.c360-rm-table tbody tr:hover { background: #F8FAFC; }
.c360-rm-code { font-weight: 700; color: #0E2942; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.79rem; }
.c360-rm-badge { display: inline-flex; align-items: center; padding: 0.18rem 0.55rem; border-radius: 999px; font-size: 0.72rem; font-weight: 600; }
.c360-rm-badge.active { background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; }
.c360-rm-badge.inactive { background: #F1F5F9; color: #475569; border: 1px solid #CBD5E1; }
.c360-rm-row-actions { display: inline-flex; align-items: center; gap: 0.35rem; white-space: nowrap; }
.c360-rm-empty { text-align: center; padding: 2.5rem 1rem; color: #64748B; font-size: 0.88rem; }

.c360-rm-pager { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; padding: 0.75rem 1rem; border-top: 1px solid #E2E8F0; background: #FAFBFD; font-size: 0.79rem; color: #475569; }
.c360-rm-pager-controls { display: flex; align-items: center; gap: 0.4rem; }

/* Modal */
.c360-rm-modal-backdrop { position: fixed; inset: 0; background: rgba(2, 30, 59, 0.48); display: none; align-items: center; justify-content: center; z-index: 1050; padding: 1rem; }
.c360-rm-modal-backdrop.open { display: flex; }
.c360-rm-modal { background: #FFFFFF; border-radius: 10px; width: 100%; max-width: 720px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 20px 50px rgba(2, 30, 59, 0.25); overflow: hidden; }
.c360-rm-modal-head { display: flex; justify-content: space-between; align-items: center; padding: 0.95rem 1.25rem; border-bottom: 1px solid #E2E8F0; background: #F8FAFC; }
.c360-rm-modal-title { margin: 0; font-size: 1.05rem; font-weight: 700; color: #0E2942; }
.c360-rm-modal-close { background: none; border: none; font-size: 1.35rem; color: #64748B; cursor: pointer; line-height: 1; padding: 0.1rem 0.35rem; }
.c360-rm-modal-body { padding: 1.1rem 1.25rem; overflow-y: auto; display: flex; flex-direction: column; gap: 1rem; }
.c360-rm-modal-foot { display: flex; justify-content: flex-end; align-items: center; gap: 0.5rem; padding: 0.85rem 1.25rem; border-top: 1px solid #E2E8F0; background: #FAFBFD; }
.c360-rm-section { border: 1px solid #E2E8F0; border-radius: 8px; padding: 0.85rem 0.95rem; }
.c360-rm-section-title { font-size: 0.74rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #0077D7; margin: 0 0 0.7rem 0; }
.c360-rm-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.7rem 0.9rem; }
@media (max-width: 600px) { .c360-rm-form-grid { grid-template-columns: 1fr; } }
.c360-rm-detail-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.65rem 1rem; font-size: 0.83rem; }
.c360-rm-detail-item strong { display: block; font-size: 0.71rem; text-transform: uppercase; color: #64748B; margin-bottom: 0.15rem; letter-spacing: 0.03em; }
</style>

<div class="c360-rm-wrap" id="c360RmApp">
  <div class="c360-rm-header">
    <div>
      <div class="c360-rm-breadcrumb">
        <a href="<?php echo htmlspecialchars($baseUrlPrefix); ?>dashboard.php">Dashboard</a>
        <span>/</span>
        <span>Master Management</span>
        <span>/</span>
        <span>Raw Material Master</span>
      </div>
      <h1 class="c360-rm-title">Raw Material Master</h1>
      <div class="c360-rm-subtitle">Manage raw material records stored in the active customer's <code>public.items</code> master (<code>item_type = 'Raw Material'</code>).</div>
    </div>
    <div class="c360-rm-actions">
      <span class="c360-rm-scope <?php echo $hasSelectedCustomer ? '' : 'warn'; ?>">
        <?php echo htmlspecialchars($customerContextLabel); ?>
      </span>
      <button type="button" class="c360-rm-btn" id="rmRefreshBtn">Refresh</button>
      <?php if ($canCreate): ?>
        <button type="button" class="c360-rm-btn c360-rm-btn-primary" id="rmAddBtn" <?php echo $hasSelectedCustomer ? '' : 'disabled'; ?>>+ Add Raw Material</button>
      <?php endif; ?>
    </div>
  </div>

  <div id="rmNotice" class="c360-rm-notice" style="display:none;"></div>

  <?php if (!$hasSelectedCustomer): ?>
    <div class="c360-rm-notice">
      <span>Please select an active customer from the header context switcher before viewing or managing Raw Material Master records.</span>
    </div>
  <?php endif; ?>

  <!-- Summary Cards -->
  <div class="c360-rm-kpi-grid">
    <div class="c360-rm-kpi">
      <span class="c360-rm-kpi-label">Total Raw Materials</span>
      <span class="c360-rm-kpi-val" id="rmKpiTotal">0</span>
      <span class="c360-rm-kpi-sub">In active customer &amp; org scope</span>
    </div>
    <div class="c360-rm-kpi">
      <span class="c360-rm-kpi-label">Active Materials</span>
      <span class="c360-rm-kpi-val active" id="rmKpiActive">0</span>
      <span class="c360-rm-kpi-sub">Available for BOM &amp; transactions</span>
    </div>
    <div class="c360-rm-kpi">
      <span class="c360-rm-kpi-label">Inactive Materials</span>
      <span class="c360-rm-kpi-val inactive" id="rmKpiInactive">0</span>
      <span class="c360-rm-kpi-sub">Soft-deactivated records</span>
    </div>
  </div>

  <!-- Filter Bar -->
  <div class="c360-rm-filter-card">
    <div class="c360-rm-filter-grid">
      <div class="c360-rm-field">
        <label for="rmSearch">Search Code / Description</label>
        <input type="text" id="rmSearch" class="c360-rm-input" placeholder="e.g. ITEM-001 or Steel Bar...">
      </div>
      <div class="c360-rm-field">
        <label for="rmFilterCategory">Material Category</label>
        <select id="rmFilterCategory" class="c360-rm-select"><option value="">All Categories</option></select>
      </div>
      <div class="c360-rm-field">
        <label for="rmFilterGroup">Material Group</label>
        <select id="rmFilterGroup" class="c360-rm-select"><option value="">All Groups</option></select>
      </div>
      <div class="c360-rm-field">
        <label for="rmFilterGrade">Grade</label>
        <select id="rmFilterGrade" class="c360-rm-select"><option value="">All Grades</option></select>
      </div>
      <div class="c360-rm-field">
        <label for="rmFilterUom">UOM</label>
        <select id="rmFilterUom" class="c360-rm-select"><option value="">All UOMs</option></select>
      </div>
      <div class="c360-rm-field">
        <label for="rmFilterStatus">Status</label>
        <select id="rmFilterStatus" class="c360-rm-select">
          <option value="">All Statuses</option>
          <option value="Active">Active</option>
          <option value="Inactive">Inactive</option>
        </select>
      </div>
      <div style="display:flex;gap:0.4rem;">
        <button type="button" class="c360-rm-btn c360-rm-btn-primary" id="rmApplyBtn">Apply</button>
        <button type="button" class="c360-rm-btn" id="rmResetBtn">Reset</button>
      </div>
    </div>
  </div>

  <!-- Main Table -->
  <div class="c360-rm-table-card">
    <div class="c360-rm-table-scroll">
      <table class="c360-rm-table">
        <thead>
          <tr>
            <th>Sr. No.</th>
            <th class="sortable" data-sort="item_code">Material Code</th>
            <th class="sortable" data-sort="item_name">Material Description</th>
            <th class="sortable" data-sort="category">Material Category</th>
            <th class="sortable" data-sort="item_group_name">Material Group</th>
            <th class="sortable" data-sort="grade">Grade</th>
            <th class="sortable" data-sort="unit_of_measure">UOM</th>
            <th class="sortable num" data-sort="net_weight_kg">Net Weight</th>
            <th class="sortable num" data-sort="gross_weight_kg">Gross Weight</th>
            <th class="sortable" data-sort="status">Status</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody id="rmTableBody">
          <tr><td colspan="11" class="c360-rm-empty">Loading raw materials...</td></tr>
        </tbody>
      </table>
    </div>
    <div class="c360-rm-pager">
      <div id="rmPagerInfo">Showing 0 of 0 records</div>
      <div class="c360-rm-pager-controls">
        <select id="rmPageSize" class="c360-rm-select" style="width:auto;height:30px;">
          <option value="25">25 / page</option>
          <option value="50">50 / page</option>
          <option value="100">100 / page</option>
          <option value="200">200 / page</option>
        </select>
        <button type="button" class="c360-rm-btn c360-rm-btn-xs" id="rmPrevBtn">Prev</button>
        <span id="rmPageLabel">Page 1 of 1</span>
        <button type="button" class="c360-rm-btn c360-rm-btn-xs" id="rmNextBtn">Next</button>
      </div>
    </div>
  </div>
</div>

<!-- Add / Edit Modal (verified public.items fields only) -->
<div class="c360-rm-modal-backdrop" id="rmFormModal" role="dialog" aria-modal="true" aria-labelledby="rmFormModalTitle">
  <div class="c360-rm-modal">
    <div class="c360-rm-modal-head">
      <h2 class="c360-rm-modal-title" id="rmFormModalTitle">Add Raw Material</h2>
      <button type="button" class="c360-rm-modal-close" id="rmFormCloseBtn" aria-label="Close">&times;</button>
    </div>
    <form id="rmForm" novalidate>
      <input type="hidden" id="rmItemId" value="">
      <div class="c360-rm-modal-body">
        <div id="rmFormAlert" class="c360-rm-notice err" style="display:none;"></div>

        <div class="c360-rm-section">
          <div class="c360-rm-section-title">Section 1 &ndash; Material Identification</div>
          <div class="c360-rm-form-grid">
            <div class="c360-rm-field">
              <label for="rmItemCode">Material Code *</label>
              <input type="text" id="rmItemCode" class="c360-rm-input" maxlength="100" required>
              <span class="c360-rm-field-err" data-err="item_code"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmItemType">Material Type</label>
              <input type="text" id="rmItemType" class="c360-rm-input" value="Raw Material" readonly>
            </div>
            <div class="c360-rm-field" style="grid-column: 1 / -1;">
              <label for="rmItemName">Material Description *</label>
              <input type="text" id="rmItemName" class="c360-rm-input" maxlength="255" required>
              <span class="c360-rm-field-err" data-err="item_name"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmCategory">Material Category</label>
              <input type="text" id="rmCategory" class="c360-rm-input" maxlength="100" list="rmCategoryList">
              <datalist id="rmCategoryList"></datalist>
              <span class="c360-rm-field-err" data-err="category"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmGroupCode">Material Group Code</label>
              <input type="text" id="rmGroupCode" class="c360-rm-input" maxlength="100">
              <span class="c360-rm-field-err" data-err="item_group_code"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmGroupName">Material Group</label>
              <input type="text" id="rmGroupName" class="c360-rm-input" maxlength="255" list="rmGroupList">
              <datalist id="rmGroupList"></datalist>
              <span class="c360-rm-field-err" data-err="item_group_name"></span>
            </div>
          </div>
        </div>

        <div class="c360-rm-section">
          <div class="c360-rm-section-title">Section 2 &ndash; Material Classification</div>
          <div class="c360-rm-form-grid">
            <div class="c360-rm-field">
              <label for="rmGrade">Grade</label>
              <input type="text" id="rmGrade" class="c360-rm-input" maxlength="100" list="rmGradeList">
              <datalist id="rmGradeList"></datalist>
              <span class="c360-rm-field-err" data-err="grade"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmStatus">Status</label>
              <select id="rmStatus" class="c360-rm-select">
                <option value="Active">Active</option>
                <option value="Inactive">Inactive</option>
              </select>
              <span class="c360-rm-field-err" data-err="status"></span>
            </div>
          </div>
        </div>

        <div class="c360-rm-section">
          <div class="c360-rm-section-title">Section 3 &ndash; Measurement Information</div>
          <div class="c360-rm-form-grid">
            <div class="c360-rm-field">
              <label for="rmUom">Base UOM</label>
              <input type="text" id="rmUom" class="c360-rm-input" maxlength="50" list="rmUomList" placeholder="e.g. KG, MT, NOS">
              <datalist id="rmUomList"></datalist>
              <span class="c360-rm-field-err" data-err="unit_of_measure"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmNetWeight">Net Weight (kg)</label>
              <input type="number" step="0.0001" min="0" id="rmNetWeight" class="c360-rm-input" placeholder="0.0000">
              <span class="c360-rm-field-err" data-err="net_weight_kg"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmGrossWeight">Gross Weight (kg)</label>
              <input type="number" step="0.0001" min="0" id="rmGrossWeight" class="c360-rm-input" placeholder="0.0000">
              <span class="c360-rm-field-err" data-err="gross_weight_kg"></span>
            </div>
            <div class="c360-rm-field">
              <label for="rmStdYield">Standard Yield %</label>
              <input type="number" step="0.0001" min="0" max="100" id="rmStdYield" class="c360-rm-input" placeholder="0.00">
              <span class="c360-rm-field-err" data-err="std_yield_pct"></span>
            </div>
          </div>
        </div>
      </div>
      <div class="c360-rm-modal-foot">
        <button type="button" class="c360-rm-btn" id="rmFormCancelBtn">Cancel</button>
        <button type="submit" class="c360-rm-btn c360-rm-btn-primary" id="rmFormSaveBtn">Save Raw Material</button>
      </div>
    </form>
  </div>
</div>

<!-- View Details Modal -->
<div class="c360-rm-modal-backdrop" id="rmViewModal" role="dialog" aria-modal="true" aria-labelledby="rmViewModalTitle">
  <div class="c360-rm-modal" style="max-width:600px;">
    <div class="c360-rm-modal-head">
      <h2 class="c360-rm-modal-title" id="rmViewModalTitle">Raw Material Details</h2>
      <button type="button" class="c360-rm-modal-close" id="rmViewCloseBtn" aria-label="Close">&times;</button>
    </div>
    <div class="c360-rm-modal-body" id="rmViewBody"></div>
    <div class="c360-rm-modal-foot">
      <button type="button" class="c360-rm-btn" id="rmViewDoneBtn">Close</button>
    </div>
  </div>
</div>

<script>
window.C360_RM_CONFIG = <?php echo json_encode($rmClientConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
</script>
<script src="<?php echo htmlspecialchars($baseUrlPrefix); ?>assets/js/raw_material_master.js"></script>
