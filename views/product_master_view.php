<?php
/**
 * Cost360 - Product Master Frontend View (Phase 4)
 * Customer-specific Product Master CRUD workspace under Master Management.
 * Connected to `api/product_master_api.php` (`public.product_master` in active customer DB).
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? 0);
$menuCode   = 'PRODUCT_MASTER';

$isAdmin   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId);
$canView   = $isAdmin || userHasPermission('can_view', $menuCode, $authUserId) || userHasMenuAccess($menuCode, $authUserId);
$canCreate = $isAdmin || userHasPermission('can_create', $menuCode, $authUserId);
$canEdit   = $isAdmin || userHasPermission('can_edit', $menuCode, $authUserId);

if (!$canView) {
    echo '<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:1rem 1.25rem;color:#DC2626;font-size:0.9rem;">';
    echo '<strong>Access Denied:</strong> You do not have view permissions for Product Master.';
    echo '</div>';
    return;
}

$hasSelectedCustomer = (!empty($activeCustomerId) && is_numeric($activeCustomerId) && (int)$activeCustomerId > 0);
$customerContextLabel = $hasSelectedCustomer
    ? ($activeCustomerName ?: ('Customer #' . (int)$activeCustomerId))
    : 'No customer selected';

$pmClientConfig = [
    'baseUrlPrefix'   => $baseUrlPrefix,
    'apiEndpoint'     => $baseUrlPrefix . 'api/product_master_api.php',
    'customerId'      => $hasSelectedCustomer ? (int)$activeCustomerId : null,
    'customerName'    => $hasSelectedCustomer ? (string)$activeCustomerName : '',
    'defaultPageSize' => 25,
    'pageSizeOptions' => [25, 50, 100, 250],
    'permissions'     => [
        'view'   => $canView,
        'create' => $canCreate,
        'edit'   => $canEdit,
    ],
];
?>

<style>
.c360-pm-wrap { display: flex; flex-direction: column; gap: 1.15rem; padding-bottom: 2rem; min-width: 0; }
.c360-pm-header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; }
.c360-pm-breadcrumb { display: flex; align-items: center; gap: 0.4rem; font-size: 0.78rem; color: var(--c360-text-secondary, #587389); margin-bottom: 0.35rem; font-weight: 500; }
.c360-pm-breadcrumb a { color: var(--c360-royal-blue, #0077D7); text-decoration: none; }
.c360-pm-breadcrumb a:hover { text-decoration: underline; }
.c360-pm-title { margin: 0; font-size: 1.45rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); }
.c360-pm-subtitle { font-size: 0.85rem; color: var(--c360-text-secondary, #587389); margin-top: 0.25rem; }
.c360-pm-actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.c360-pm-scope { display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.36rem 0.72rem; border-radius: 6px; font-size: 0.78rem; font-weight: 600; background: #EFF6FF; border: 1px solid #BFDBFE; color: #1E40AF; }
.c360-pm-scope.warn { background: #FFFBEB; border-color: #FCD34D; color: #92400E; }

.c360-pm-btn { height: 34px; padding: 0 0.88rem; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; border: 1px solid var(--c360-border, #E2E8F0); background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; white-space: nowrap; transition: background 0.15s, border-color 0.15s; }
.c360-pm-btn:hover:not(:disabled) { background: #F1F5F9; border-color: #CBD5E1; }
.c360-pm-btn:disabled { opacity: 0.55; cursor: not-allowed; }
.c360-pm-btn-primary { background: var(--c360-royal-blue, #0077D7); color: #FFFFFF; border-color: var(--c360-royal-blue, #0077D7); }
.c360-pm-btn-primary:hover:not(:disabled) { background: var(--c360-royal-blue-hover, #0060B6); border-color: var(--c360-royal-blue-hover, #0060B6); }
.c360-pm-btn-xs { height: 26px; padding: 0 0.55rem; font-size: 0.73rem; border-radius: 5px; }

.c360-pm-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.9rem; }
@media (max-width: 1100px) { .c360-pm-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px)  { .c360-pm-kpi-grid { grid-template-columns: 1fr; } }
.c360-pm-kpi { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; padding: 0.9rem 1.05rem; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); display: flex; flex-direction: column; gap: 0.25rem; }
.c360-pm-kpi-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--c360-text-secondary, #587389); }
.c360-pm-kpi-val { font-size: 1.45rem; font-weight: 800; color: var(--c360-text-primary, #0E2942); line-height: 1.2; font-variant-numeric: tabular-nums; }
.c360-pm-kpi-sub { font-size: 0.73rem; color: var(--c360-text-muted, #8CA2B3); }

.c360-pm-notice { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.7rem 1rem; border-radius: 7px; font-size: 0.82rem; background: #FFFBEB; border: 1px solid #FDE68A; color: #92400E; }
.c360-pm-notice.err { background: #FEF2F2; border-color: #FECACA; color: #991B1B; }
.c360-pm-notice.ok  { background: #ECFDF5; border-color: #A7F3D0; color: #065F46; }

.c360-pm-filter-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); padding: 0.95rem 1.05rem; }
.c360-pm-filter-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.7rem 0.85rem; align-items: end; }
@media (max-width: 1150px) { .c360-pm-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 800px)  { .c360-pm-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 520px)  { .c360-pm-filter-grid { grid-template-columns: 1fr; } }

.c360-pm-field { display: flex; flex-direction: column; gap: 0.28rem; min-width: 0; }
.c360-pm-field label { font-size: 0.73rem; font-weight: 600; color: var(--c360-text-secondary, #587389); }
.c360-pm-input, .c360-pm-select { width: 100%; height: 34px; padding: 0 0.65rem; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 6px; font-size: 0.81rem; background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; box-sizing: border-box; }
.c360-pm-input:focus, .c360-pm-select:focus { outline: none; border-color: var(--c360-royal-blue, #0077D7); box-shadow: 0 0 0 2px rgba(0, 119, 215, 0.14); }
.c360-pm-input.invalid { border-color: #DC2626; box-shadow: 0 0 0 2px rgba(220, 38, 38, 0.1); }
.c360-pm-field-err { font-size: 0.72rem; color: #DC2626; min-height: 0.9rem; }
.c360-pm-field-hint { font-size: 0.7rem; color: #64748B; }
.c360-pm-filter-actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }

.c360-pm-table-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); overflow: hidden; display: flex; flex-direction: column; min-width: 0; }
.c360-pm-toolbar { padding: 0.75rem 1.05rem; border-bottom: 1px solid var(--c360-border, #E2E8F0); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.65rem; }
.c360-pm-grid-wrap { width: 100%; overflow-x: auto; max-height: 58vh; -webkit-overflow-scrolling: touch; }
.c360-pm-table { border-collapse: separate; border-spacing: 0; width: max-content; min-width: 100%; font-size: 0.8rem; }
.c360-pm-table thead th { position: sticky; top: 0; z-index: 3; background: #032A52; color: #FFFFFF; font-weight: 600; font-size: 0.72rem; letter-spacing: 0.03em; padding: 0.62rem 0.75rem; border-bottom: 2px solid #021E3B; border-right: 1px solid rgba(255,255,255,0.12); white-space: nowrap; text-align: left; user-select: none; }
.c360-pm-table thead th.sortable { cursor: pointer; }
.c360-pm-table thead th.sortable:hover { background: #04386B; }
.c360-pm-table thead th.right { text-align: right; }
.c360-pm-table thead th.center { text-align: center; }
.c360-pm-table tbody td { padding: 0.5rem 0.75rem; border-bottom: 1px solid #E2E8F0; border-right: 1px solid #F1F5F9; color: var(--c360-text-primary, #0E2942); vertical-align: middle; white-space: nowrap; max-width: 260px; overflow: hidden; text-overflow: ellipsis; background: #FFFFFF; }
.c360-pm-table tbody td.right { text-align: right; font-variant-numeric: tabular-nums; }
.c360-pm-table tbody td.center { text-align: center; }
.c360-pm-table tbody td.code { font-family: var(--c360-font-mono, monospace); font-size: 0.76rem; font-weight: 600; }
.c360-pm-table tbody td.null { color: #94A3B8; }
.c360-pm-table tbody tr:nth-child(even) td { background: #FAFBFD; }
.c360-pm-table tbody tr.pm-row:hover td { background: #EBF4FC; }
.c360-pm-empty td { text-align: center !important; padding: 3rem 1.5rem !important; white-space: normal !important; max-width: none !important; color: #64748B; }

.c360-pm-pager { padding: 0.68rem 1.05rem; border-top: 1px solid var(--c360-border, #E2E8F0); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.65rem; font-size: 0.78rem; color: var(--c360-text-secondary, #587389); }
.c360-pm-pager-controls { display: flex; align-items: center; gap: 0.45rem; }

/* Modal (Add / Edit Product) */
.c360-pm-backdrop { display: none; position: fixed; inset: 0; background: rgba(2, 24, 48, 0.58); z-index: 9998; align-items: center; justify-content: center; padding: 1rem; backdrop-filter: blur(2px); }
.c360-pm-backdrop.open { display: flex; }
.c360-pm-modal { background: #FFFFFF; border-radius: 12px; width: 100%; max-width: 680px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 24px 60px rgba(2, 30, 59, 0.28); overflow: hidden; }
.c360-pm-modal-head { background: #032A52; color: #FFFFFF; padding: 1rem 1.35rem; display: flex; justify-content: space-between; align-items: center; }
.c360-pm-modal-head h3 { margin: 0; font-size: 1.05rem; font-weight: 700; }
.c360-pm-close { background: rgba(255,255,255,0.14); border: none; color: #FFFFFF; width: 30px; height: 30px; border-radius: 6px; font-size: 1.25rem; cursor: pointer; line-height: 1; }
.c360-pm-close:hover { background: rgba(255,255,255,0.28); }
.c360-pm-modal-body { padding: 1.25rem 1.35rem; overflow-y: auto; display: flex; flex-direction: column; gap: 0.9rem; }
.c360-pm-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.8rem 1rem; }
.c360-pm-form-grid .span-2 { grid-column: span 2; }
@media (max-width: 600px) { .c360-pm-form-grid { grid-template-columns: 1fr; } .c360-pm-form-grid .span-2 { grid-column: span 1; } }
.c360-pm-modal-foot { padding: 0.85rem 1.35rem; background: #F8FAFC; border-top: 1px solid #E2E8F0; display: flex; justify-content: flex-end; gap: 0.55rem; }

/* Details Drawer */
.c360-pm-drawer-backdrop { display: none; position: fixed; inset: 0; background: rgba(2, 24, 48, 0.45); z-index: 9997; justify-content: flex-end; }
.c360-pm-drawer-backdrop.open { display: flex; }
.c360-pm-drawer { background: #FFFFFF; width: 100%; max-width: 440px; height: 100%; display: flex; flex-direction: column; box-shadow: -8px 0 32px rgba(2, 30, 59, 0.22); }
.c360-pm-drawer-body { padding: 1.2rem 1.35rem; overflow-y: auto; flex: 1; display: flex; flex-direction: column; gap: 1.1rem; }
.c360-pm-detail-sec h4 { margin: 0 0 0.55rem 0; font-size: 0.76rem; text-transform: uppercase; letter-spacing: 0.04em; color: #587389; border-bottom: 1px solid #E2E8F0; padding-bottom: 0.3rem; }
.c360-pm-detail-row { display: flex; justify-content: space-between; gap: 1rem; padding: 0.34rem 0; font-size: 0.82rem; border-bottom: 1px dashed #F1F5F9; }
.c360-pm-detail-row .lbl { color: #64748B; font-weight: 500; }
.c360-pm-detail-row .val { color: #0E2942; font-weight: 600; text-align: right; word-break: break-word; }
.c360-pm-drawer-foot { padding: 0.85rem 1.35rem; border-top: 1px solid #E2E8F0; background: #F8FAFC; display: flex; justify-content: flex-end; gap: 0.5rem; }
.c360-pm-req { color: #DC2626; }
</style>

<div class="c360-pm-wrap" id="c360ProductMasterRoot">
  <!-- Header -->
  <div class="c360-pm-header">
    <div>
      <div class="c360-pm-breadcrumb">
        <a href="<?php echo htmlspecialchars($baseUrlPrefix); ?>dashboard.php">Home</a>
        <span>&rsaquo;</span>
        <span>Master Management</span>
        <span>&rsaquo;</span>
        <span style="color: var(--c360-text-primary, #0E2942); font-weight: 600;">Product Master</span>
      </div>
      <h1 class="c360-pm-title">Product Master</h1>
      <div class="c360-pm-subtitle">Manage customer-specific product specifications, weights, and standard yield.</div>
    </div>
    <div class="c360-pm-actions">
      <span class="c360-pm-scope <?php echo $hasSelectedCustomer ? '' : 'warn'; ?>" id="pmCustomerBadge">
        <?php echo $hasSelectedCustomer ? 'Customer: ' : ''; ?><strong><?php echo htmlspecialchars($customerContextLabel); ?></strong>
      </span>
      <button type="button" class="c360-pm-btn" id="pmRefreshBtn" <?php echo $hasSelectedCustomer ? '' : 'disabled'; ?>>Refresh</button>
      <?php if ($canCreate): ?>
        <button type="button" class="c360-pm-btn c360-pm-btn-primary" id="pmAddBtn" <?php echo $hasSelectedCustomer ? '' : 'disabled'; ?>>+ Add Product</button>
      <?php endif; ?>
    </div>
  </div>

  <!-- Feedback / Error Banner -->
  <div class="c360-pm-notice <?php echo $hasSelectedCustomer ? '' : ''; ?>" id="pmBanner" style="display: <?php echo $hasSelectedCustomer ? 'none' : 'flex'; ?>;">
    <span id="pmBannerText">No customer selected. Please select a customer using the Organization Scope selector to view or manage Product Master records.</span>
    <button type="button" class="c360-pm-btn c360-pm-btn-xs" id="pmBannerRetryBtn" style="display:none;">Retry</button>
  </div>

  <!-- Summary KPI Cards -->
  <div class="c360-pm-kpi-grid">
    <div class="c360-pm-kpi">
      <div class="c360-pm-kpi-label">Total Products</div>
      <div class="c360-pm-kpi-val" id="pmKpiTotal">&mdash;</div>
      <div class="c360-pm-kpi-sub">Active filter scope</div>
    </div>
    <div class="c360-pm-kpi">
      <div class="c360-pm-kpi-label">Products with Part Number</div>
      <div class="c360-pm-kpi-val" id="pmKpiPartNo">&mdash;</div>
      <div class="c360-pm-kpi-sub">Non-empty <code>part_no</code></div>
    </div>
    <div class="c360-pm-kpi">
      <div class="c360-pm-kpi-label">Products with Weight</div>
      <div class="c360-pm-kpi-val" id="pmKpiWeight">&mdash;</div>
      <div class="c360-pm-kpi-sub">Populated <code>net_weight_kg</code></div>
    </div>
    <div class="c360-pm-kpi">
      <div class="c360-pm-kpi-label">Products with Scrap Weight</div>
      <div class="c360-pm-kpi-val" id="pmKpiScrap">&mdash;</div>
      <div class="c360-pm-kpi-sub">Populated <code>scrap_weight</code></div>
    </div>
  </div>

  <!-- Search & Filter Card -->
  <div class="c360-pm-filter-card">
    <form id="pmFilterForm" autocomplete="off">
      <div class="c360-pm-filter-grid">
        <div class="c360-pm-field">
          <label for="pmGlobalSearch">Global Search</label>
          <input type="text" id="pmGlobalSearch" class="c360-pm-input" placeholder="Code, name, or part no...">
        </div>
        <div class="c360-pm-field">
          <label for="pmFilterCode">Product Code</label>
          <input type="text" id="pmFilterCode" class="c360-pm-input" placeholder="Filter by product code">
        </div>
        <div class="c360-pm-field">
          <label for="pmFilterName">Product Name</label>
          <input type="text" id="pmFilterName" class="c360-pm-input" placeholder="Filter by product name">
        </div>
        <div class="c360-pm-field">
          <label for="pmFilterPartNo">Part Number</label>
          <input type="text" id="pmFilterPartNo" class="c360-pm-input" placeholder="Filter by part no">
        </div>
        <div class="c360-pm-field">
          <label for="pmFilterGrade">Grade</label>
          <select id="pmFilterGrade" class="c360-pm-select">
            <option value="">All Grades</option>
          </select>
        </div>
        <div class="c360-pm-field">
          <label for="pmFilterUom">UOM</label>
          <select id="pmFilterUom" class="c360-pm-select">
            <option value="">All UOMs</option>
          </select>
        </div>
        <div class="c360-pm-filter-actions">
          <button type="submit" class="c360-pm-btn c360-pm-btn-primary" id="pmApplyFiltersBtn">Apply Filters</button>
          <button type="button" class="c360-pm-btn" id="pmClearFiltersBtn">Clear Filters</button>
        </div>
      </div>
    </form>
  </div>

  <!-- Data Table Card -->
  <div class="c360-pm-table-card">
    <div class="c360-pm-toolbar">
      <div style="display:flex;align-items:center;gap:0.6rem;flex-wrap:wrap;">
        <strong style="font-size:0.86rem;color:#0E2942;">Products</strong>
        <span style="font-size:0.76rem;color:#587389;" id="pmMetaText">Waiting for data...</span>
      </div>
      <div style="display:flex;align-items:center;gap:0.45rem;">
        <label for="pmPageSizeSelect" style="font-size:0.76rem;color:#587389;">Rows per page:</label>
        <select id="pmPageSizeSelect" class="c360-pm-select" style="width:auto;height:30px;padding:0 0.5rem;">
          <option value="25" selected>25</option>
          <option value="50">50</option>
          <option value="100">100</option>
          <option value="250">250</option>
        </select>
      </div>
    </div>

    <div class="c360-pm-grid-wrap">
      <table class="c360-pm-table" id="pmTable">
        <thead>
          <tr>
            <th class="sortable" data-sort="product_code">Product Code <span class="sort-ind"></span></th>
            <th class="sortable" data-sort="product_name">Product Name <span class="sort-ind"></span></th>
            <th class="sortable" data-sort="part_no">Part No <span class="sort-ind"></span></th>
            <th class="center sortable" data-sort="uom">UOM <span class="sort-ind"></span></th>
            <th class="sortable" data-sort="grade">Grade <span class="sort-ind"></span></th>
            <th class="right sortable" data-sort="net_weight_kg">Net Weight (kg) <span class="sort-ind"></span></th>
            <th class="right sortable" data-sort="pour_weight_kg">Pour Weight (kg) <span class="sort-ind"></span></th>
            <th class="right sortable" data-sort="scrap_weight">Scrap Weight (kg) <span class="sort-ind"></span></th>
            <th class="right sortable" data-sort="std_yield_pct">Standard Yield (%) <span class="sort-ind"></span></th>
            <th class="center">Actions</th>
          </tr>
        </thead>
        <tbody id="pmTableBody">
          <tr class="c360-pm-empty"><td colspan="10">Loading Product Master...</td></tr>
        </tbody>
      </table>
    </div>

    <div class="c360-pm-pager">
      <div id="pmPagerInfo">&mdash;</div>
      <div class="c360-pm-pager-controls">
        <button type="button" class="c360-pm-btn c360-pm-btn-xs" id="pmPrevPageBtn" disabled>&larr; Prev</button>
        <span id="pmPageIndicator" style="font-weight:600;color:#0E2942;">Page 1</span>
        <button type="button" class="c360-pm-btn c360-pm-btn-xs" id="pmNextPageBtn" disabled>Next &rarr;</button>
      </div>
    </div>
  </div>
</div>

<!-- Add / Edit Product Modal -->
<div class="c360-pm-backdrop" id="pmFormBackdrop" role="dialog" aria-modal="true" aria-labelledby="pmModalTitle">
  <div class="c360-pm-modal">
    <div class="c360-pm-modal-head">
      <h3 id="pmModalTitle">Add Product</h3>
      <button type="button" class="c360-pm-close" id="pmModalCloseBtn" aria-label="Close">&times;</button>
    </div>
    <form id="pmProductForm" novalidate>
      <div class="c360-pm-modal-body">
        <div class="c360-pm-notice err" id="pmFormErrorBanner" style="display:none;"></div>
        <input type="hidden" id="pmFieldId" name="id" value="">

        <div class="c360-pm-form-grid">
          <div class="c360-pm-field">
            <label for="pmFieldCode">Product Code <span class="c360-pm-req">*</span></label>
            <input type="text" id="pmFieldCode" name="product_code" maxlength="100" class="c360-pm-input" required placeholder="e.g. FG-1001">
            <div class="c360-pm-field-err" data-err="product_code"></div>
          </div>

          <div class="c360-pm-field">
            <label for="pmFieldPartNo">Part No</label>
            <input type="text" id="pmFieldPartNo" name="part_no" maxlength="100" class="c360-pm-input" placeholder="Optional part number">
            <div class="c360-pm-field-err" data-err="part_no"></div>
          </div>

          <div class="c360-pm-field span-2">
            <label for="pmFieldName">Product Name <span class="c360-pm-req">*</span></label>
            <input type="text" id="pmFieldName" name="product_name" class="c360-pm-input" required placeholder="Enter product description or name">
            <div class="c360-pm-field-err" data-err="product_name"></div>
          </div>

          <div class="c360-pm-field">
            <label for="pmFieldUom">UOM</label>
            <input type="text" id="pmFieldUom" name="uom" maxlength="30" class="c360-pm-input" placeholder="e.g. KG, NOS">
            <div class="c360-pm-field-err" data-err="uom"></div>
          </div>

          <div class="c360-pm-field">
            <label for="pmFieldGrade">Grade</label>
            <input type="text" id="pmFieldGrade" name="grade" maxlength="50" class="c360-pm-input" placeholder="e.g. SG500/7">
            <div class="c360-pm-field-err" data-err="grade"></div>
          </div>

          <div class="c360-pm-field">
            <label for="pmFieldNetWt">Net Weight (kg)</label>
            <input type="text" inputmode="decimal" id="pmFieldNetWt" name="net_weight_kg" class="c360-pm-input" placeholder="Optional (up to 4 decimals)">
            <div class="c360-pm-field-hint">Maps to <code>net_weight_kg</code>. Leave blank for NULL.</div>
            <div class="c360-pm-field-err" data-err="net_weight_kg"></div>
          </div>

          <div class="c360-pm-field">
            <label for="pmFieldPourWt">Pour Weight (kg)</label>
            <input type="text" inputmode="decimal" id="pmFieldPourWt" name="pour_weight_kg" class="c360-pm-input" placeholder="Optional (up to 4 decimals)">
            <div class="c360-pm-field-hint">Maps to <code>pour_weight_kg</code>. Leave blank for NULL.</div>
            <div class="c360-pm-field-err" data-err="pour_weight_kg"></div>
          </div>

          <div class="c360-pm-field">
            <label for="pmFieldScrapWt">Scrap Weight (kg)</label>
            <input type="text" inputmode="decimal" id="pmFieldScrapWt" name="scrap_weight" class="c360-pm-input" placeholder="Optional (up to 4 decimals)">
            <div class="c360-pm-field-hint">Independent input &mdash; not auto-calculated.</div>
            <div class="c360-pm-field-err" data-err="scrap_weight"></div>
          </div>

          <div class="c360-pm-field">
            <label for="pmFieldYield">Standard Yield (%)</label>
            <input type="text" inputmode="decimal" id="pmFieldYield" name="std_yield_pct" class="c360-pm-input" placeholder="0 to 100 (up to 2 decimals)">
            <div class="c360-pm-field-hint">Allowed range: 0&ndash;100%. Leave blank for NULL.</div>
            <div class="c360-pm-field-err" data-err="std_yield_pct"></div>
          </div>
        </div>
      </div>

      <div class="c360-pm-modal-foot">
        <button type="button" class="c360-pm-btn" id="pmFormCancelBtn">Cancel</button>
        <button type="submit" class="c360-pm-btn c360-pm-btn-primary" id="pmFormSaveBtn">Save Product</button>
      </div>
    </form>
  </div>
</div>

<!-- Product Details Drawer -->
<div class="c360-pm-drawer-backdrop" id="pmDrawerBackdrop">
  <div class="c360-pm-drawer" role="dialog" aria-modal="true" aria-labelledby="pmDrawerTitle">
    <div class="c360-pm-modal-head">
      <h3 id="pmDrawerTitle">Product Details</h3>
      <button type="button" class="c360-pm-close" id="pmDrawerCloseBtn" aria-label="Close">&times;</button>
    </div>
    <div class="c360-pm-drawer-body" id="pmDrawerBody"></div>
    <div class="c360-pm-drawer-foot">
      <?php if ($canEdit): ?>
        <button type="button" class="c360-pm-btn c360-pm-btn-primary" id="pmDrawerEditBtn">Edit Product</button>
      <?php endif; ?>
      <button type="button" class="c360-pm-btn" id="pmDrawerDoneBtn">Close</button>
    </div>
  </div>
</div>

<script>window.C360_PM_CONFIG = <?php echo json_encode($pmClientConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;</script>
<script src="<?php echo htmlspecialchars($baseUrlPrefix); ?>assets/js/product_master.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/product_master.js') ?: time(); ?>"></script>
