<?php
/**
 * Cost360 - Trial Balance Mapping Desk View
 * (views/tb_mapping_view.php)
 * 
 * Provides:
 * - Real-time Trial Balance GL Account mapping to P&L Groups, Nature of Expenses, and Cost Centers
 * - 1:1 and 1:many multi-Cost-Center split allocation engine with 100% sum verification
 * - Instant master addition without page reload
 * - Mapping status visibility (Mapped, Unmapped, Pending, Invalid)
 * - Auto-map and audit version history
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? 0);
$menuCode = 'TB_MAPPING_MASTER';

$canView   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('VIEW', $menuCode, $authUserId);
$canCreate = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('CREATE', $menuCode, $authUserId);
$canEdit   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EDIT', $menuCode, $authUserId);
$canDelete = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('DELETE', $menuCode, $authUserId);

if (!$canView) {
    echo '<div class="c360-scope-banner" style="background: #FEF2F2; border-color: #FECACA; color: #DC2626;">';
    echo '<strong>Access Denied:</strong> You do not have permission to view Trial Balance Mappings.';
    echo '</div>';
    return;
}
?>

<link rel="stylesheet" href="<?= htmlspecialchars($baseUrlPrefix) ?>assets/css/cost360-core.css">
<style>
/* ============================================================
   TRIAL BALANCE MAPPING DESK STYLES
   ============================================================ */
.c360-tb-container {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
  padding-bottom: 2rem;
}

/* KPI Cards */
.c360-tb-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 1rem;
}
.c360-tb-kpi-card {
  background: #FFFFFF;
  border: 1px solid var(--c360-border);
  border-radius: var(--c360-radius-md);
  padding: 1.1rem 1.35rem;
  box-shadow: var(--c360-shadow-xs);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}
.c360-tb-kpi-title {
  font-size: 0.74rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--c360-text-secondary);
}
.c360-tb-kpi-val {
  font-size: 1.45rem;
  font-weight: 800;
  color: var(--c360-text-primary);
  margin: 0.35rem 0;
}
.c360-tb-kpi-sub {
  font-size: 0.74rem;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 0.35rem;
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
  padding: 0.85rem 1.25rem;
  border-bottom: 1px solid var(--c360-border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.75rem;
}

/* Split Allocation Badges */
.c360-split-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  padding: 0.15rem 0.5rem;
  border-radius: 12px;
  background: #F3E8FF;
  border: 1px solid #E9D5FF;
  color: #7E22CE;
  font-size: 0.74rem;
  font-weight: 700;
  margin: 0.1rem 0.15rem;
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
</style>

<div class="c360-tb-container" id="c360TbContainer">

  <!-- PAGE HEADER & BREADCRUMB -->
  <div class="c360-page-header">
    <div>
      <div class="c360-breadcrumb">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>dashboard.php">Dashboard</a>
        <span>&rsaquo;</span>
        <span>Master Management</span>
        <span>&rsaquo;</span>
        <span style="color: var(--c360-text-primary); font-weight: 700;">Trial Balance Mapping</span>
      </div>
      <h1 class="c360-header-title">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="color: var(--c360-royal-blue);">
          <circle cx="18" cy="18" r="3"></circle>
          <circle cx="6" cy="6" r="3"></circle>
          <path d="M13 6h3a2 2 0 0 1 2 2v7"></path>
          <line x1="6" y1="9" x2="6" y2="21"></line>
        </svg>
        Trial Balance Mapping Desk
        <span class="c360-badge c360-badge-purple" id="tbTotalBadge" style="font-size: 0.76rem; padding: 0.15rem 0.55rem;">Loading...</span>
      </h1>
      <div class="c360-header-desc">
        Map financial General Ledger accounts to P&amp;L Groups, Nature of Expenses, and Cost Center operational absorption ratios with multi-granularity splits and full audit version tracking.
      </div>
    </div>

    <!-- Active Scope Pill -->
    <div style="display: flex; align-items: center; gap: 0.5rem;">
      <span class="c360-scope-tag">
        <span style="opacity: 0.7; margin-right: 4px;">Company:</span>
        <strong><?= htmlspecialchars($activeCompanyCode ?: '—') ?></strong>
      </span>
      <span class="c360-scope-tag" style="background: #F0FDF4; border-color: #BBF7D0; color: #15803D;">
        <span style="opacity: 0.7; margin-right: 4px;">Period:</span>
        <strong><?= htmlspecialchars($activePeriodName ?: 'Active') ?></strong>
      </span>
    </div>
  </div>

  <!-- KPI SUMMARY CARDS -->
  <div class="c360-tb-kpi-grid">
    <div class="c360-tb-kpi-card" style="border-left: 4px solid var(--c360-royal-blue);">
      <div class="c360-tb-kpi-title">Trial Balance Accounts</div>
      <div class="c360-tb-kpi-val" id="kpiTbTotal">0</div>
      <div class="c360-tb-kpi-sub" style="color: var(--c360-royal-blue);">
        <span>📖 Source GL Accounts in Period</span>
      </div>
    </div>

    <div class="c360-tb-kpi-card" style="border-left: 4px solid #059669;">
      <div class="c360-tb-kpi-title">Fully Mapped</div>
      <div class="c360-tb-kpi-val" id="kpiTbMapped" style="color: #059669;">0</div>
      <div class="c360-tb-kpi-sub" style="color: #059669;">
        <span id="kpiTbMappedPercent">0% Coverage</span>
      </div>
    </div>

    <div class="c360-tb-kpi-card" style="border-left: 4px solid #D97706;">
      <div class="c360-tb-kpi-title">Unmapped Exceptions</div>
      <div class="c360-tb-kpi-val" id="kpiTbUnmapped" style="color: #D97706;">0</div>
      <div class="c360-tb-kpi-sub" style="color: #D97706;">
        <span>⚡ Requires allocation before reconciliation</span>
      </div>
    </div>

    <div class="c360-tb-kpi-card" style="border-left: 4px solid #8B5CF6;">
      <div class="c360-tb-kpi-title">Active Split Rules</div>
      <div class="c360-tb-kpi-val" id="kpiTbSplits" style="color: #7C3AED;">0</div>
      <div class="c360-tb-kpi-sub" style="color: #7C3AED;">
        <span>⚙ Multi-Cost-Center allocations</span>
      </div>
    </div>
  </div>

  <!-- MAPPING TABLE CARD -->
  <div class="c360-tb-table-card">
    <div class="c360-tb-toolbar">
      <!-- Search & Filters -->
      <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
        <div class="c360-search-box" style="position: relative;">
          <svg class="c360-search-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="tbSearchInput" class="c360-search-input" placeholder="Search account code or name..." oninput="tbDesk.onSearch(this.value)">
        </div>

        <button type="button" class="c360-filter-pill active" data-status="ALL" onclick="tbDesk.onFilterStatus('ALL', this)">All</button>
        <button type="button" class="c360-filter-pill" data-status="UNMAPPED" onclick="tbDesk.onFilterStatus('UNMAPPED', this)">Unmapped Only</button>
        <button type="button" class="c360-filter-pill" data-status="MAPPED" onclick="tbDesk.onFilterStatus('MAPPED', this)">Mapped Only</button>
      </div>

      <!-- Actions -->
      <div style="display: flex; align-items: center; gap: 0.5rem;">
        <?php if ($canEdit): ?>
          <button type="button" class="c360-btn-secondary" onclick="tbDesk.autoMapAccounts()" title="Automatically reuse approved mappings from prior accounting periods">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg>
            Auto-Map from History
          </button>
        <?php endif; ?>
        <button type="button" class="c360-btn-secondary" onclick="tbDesk.loadMappingDesk()" title="Refresh Mapping Desk">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
          Refresh
        </button>
      </div>
    </div>

    <!-- Table -->
    <div style="overflow-x: auto; max-height: 600px; overflow-y: auto;">
      <table class="c360-mapping-table" style="font-size: 0.83rem;">
        <thead style="position: sticky; top: 0; z-index: 5;">
          <tr>
            <th style="width: 22%;">GL Account &amp; Description</th>
            <th style="width: 14%; text-align: right;">Closing Balance</th>
            <th style="width: 18%;">Mapped P&amp;L Group</th>
            <th style="width: 16%;">Mapped Nature of Expense</th>
            <th style="width: 18%;">Cost Center Allocation(s)</th>
            <th style="width: 8%; text-align: center;">Status</th>
            <th style="width: 80px; text-align: right;">Action</th>
          </tr>
        </thead>
        <tbody id="tbTableBody">
          <!-- Populated by tb_mapping_desk.js -->
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <div class="c360-grid-footer">
      <span id="tbPaginationInfo">Showing 0 of 0 accounts</span>
      <div class="c360-pagination-controls" id="tbPaginationControls"></div>
    </div>
  </div>

</div>

<!-- MODAL: ACCOUNT MAPPING & MULTI-SPLIT ALLOCATOR -->
<div class="c360-modal-overlay" id="mapAccountModal">
  <div class="c360-modal-dialog" style="max-width: 680px;">
    <div class="c360-modal-header">
      <h3 id="mapModalTitle">Map Trial Balance Account</h3>
      <button type="button" class="c360-modal-close-btn" onclick="tbDesk.closeMapModal()">&times;</button>
    </div>
    <div class="c360-modal-body">
      <!-- Target Account Info Banner -->
      <div style="background: #F1F5F9; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0.75rem 1rem; margin-bottom: 1.25rem;">
        <div style="font-size: 0.74rem; font-weight: 700; color: #64748B; text-transform: uppercase;">Selected Account</div>
        <div style="font-size: 1.1rem; font-weight: 800; color: #0F172A; margin-top: 0.2rem;" id="modalAccDisplay">
          GL_CODE — Description
        </div>
        <div style="font-size: 0.8rem; color: #334155; margin-top: 0.25rem;" id="modalBalanceDisplay">
          Closing Balance: ₹0.00
        </div>
      </div>

      <!-- 1. P&L Group Selection -->
      <div style="margin-bottom: 1.1rem;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
          <label style="font-weight: 700; font-size: 0.84rem;">P&amp;L Group Master:</label>
          <button type="button" class="c360-action-icon-btn" style="color: var(--c360-royal-blue); font-size: 0.75rem; font-weight: 700; padding: 0.1rem 0.4rem;" onclick="tbDesk.quickAddMaster('pl-group')">
            + Quick Add P&amp;L Group
          </button>
        </div>
        <select id="mapPlGroupSelect" class="c360-mapping-select">
          <option value="">-- Select P&amp;L Group --</option>
        </select>
      </div>

      <!-- 2. Nature of Expense Selection -->
      <div style="margin-bottom: 1.25rem;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
          <label style="font-weight: 700; font-size: 0.84rem;">Nature of Expense Master:</label>
          <button type="button" class="c360-action-icon-btn" style="color: var(--c360-royal-blue); font-size: 0.75rem; font-weight: 700; padding: 0.1rem 0.4rem;" onclick="tbDesk.quickAddMaster('nature-of-expense')">
            + Quick Add Nature of Expense
          </button>
        </div>
        <select id="mapNatureSelect" class="c360-mapping-select">
          <option value="">-- Select Nature of Expense --</option>
        </select>
      </div>

      <!-- 3. Cost Center Multi-Split Allocation Engine -->
      <div style="border-top: 1px solid var(--c360-border); padding-top: 1.1rem; margin-bottom: 1.1rem;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem;">
          <div>
            <label style="font-weight: 700; font-size: 0.86rem; color: #0F172A;">Cost Center Split Allocations (1:Many):</label>
            <div style="font-size: 0.76rem; color: #64748B;">Allocate across one or multiple operational Cost Centers (must total exactly 100%).</div>
          </div>
          <button type="button" class="c360-action-icon-btn" style="color: var(--c360-royal-blue); font-size: 0.75rem; font-weight: 700; padding: 0.1rem 0.4rem;" onclick="tbDesk.quickAddMaster('cost-center')">
            + Quick Add Cost Center
          </button>
        </div>

        <div id="allocRowsContainer">
          <!-- Allocation Rows dynamically rendered here -->
        </div>

        <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 0.75rem;">
          <button type="button" class="c360-btn-secondary" style="font-size: 0.78rem; padding: 0.35rem 0.75rem;" onclick="tbDesk.addAllocRow()">
            + Add Another Cost Center Split
          </button>
          <div style="font-weight: 800; font-size: 0.88rem;" id="allocSumIndicator">
            Total: <span id="allocSumVal" style="color: #059669;">100.00%</span>
          </div>
        </div>
      </div>

      <!-- Notes / Justification -->
      <div>
        <label style="font-weight: 700; font-size: 0.82rem; margin-bottom: 0.25rem; display: block;">Mapping Notes &amp; Audit Reference (Optional):</label>
        <input type="text" id="mapNotesInput" class="c360-search-input" style="width: 100%;" placeholder="e.g. Allocation based on machine hours / electricity submeter ratio">
      </div>
    </div>
    <div class="c360-modal-footer">
      <button type="button" class="c360-btn-secondary" onclick="tbDesk.closeMapModal()">Cancel</button>
      <button type="button" class="c360-btn-primary" id="btnSaveMapping" onclick="tbDesk.saveMapping()">Save Mapping</button>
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
  <div class="c360-modal-dialog" style="max-width: 680px;">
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

<script>
window.cost360Permissions = {
  canView:   <?= $canView ? 'true' : 'false' ?>,
  canCreate: <?= $canCreate ? 'true' : 'false' ?>,
  canEdit:   <?= $canEdit ? 'true' : 'false' ?>,
  canDelete: <?= $canDelete ? 'true' : 'false' ?>
};
window.cost360BaseUrlPrefix = "<?= htmlspecialchars($baseUrlPrefix) ?>";
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/tb_mapping_desk.js"></script>

