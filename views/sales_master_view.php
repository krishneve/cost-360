<?php
/**
 * Cost360 - Sales Master Frontend View (Phase 2)
 * Customer-specific sales & invoice viewer under Master Management.
 *
 * Strictly frontend-only in Phase 2:
 * - Zero hardcoded/mock records or fabricated summary metrics.
 * - Clean Phase 3 API integration boundary via assets/js/sales_master.js.
 * - Scoped to the active customer context selected in the session.
 */

require_once __DIR__ . '/../config/auth.php';

$authUserId = (int)($user['user_id'] ?? 0);
$menuCode   = 'SALES_MASTER';

$canView     = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('VIEW', $menuCode, $authUserId);
$canExport   = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('EXPORT', $menuCode, $authUserId);
$canDownload = isPlatformAdmin($authUserId) || isCmaAdmin($authUserId) || userHasPermission('DOWNLOAD', $menuCode, $authUserId);

if (!$canView) {
    echo '<div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;padding:1rem 1.25rem;color:#DC2626;font-size:0.9rem;">';
    echo '<strong>Access Denied:</strong> You do not have view permissions for Sales Master.';
    echo '</div>';
    return;
}

$hasSelectedCustomer = (!empty($activeCustomerId) && is_numeric($activeCustomerId) && (int)$activeCustomerId > 0);
$customerContextLabel = $hasSelectedCustomer
    ? ($activeCustomerName ?: ('Customer #' . (int)$activeCustomerId))
    : 'No customer selected';

// Exact 24 business columns in approved display order mapped to existing DB column names
$salesColumns = [
    ['key' => 'fg_code',        'label' => 'FG Code',              'align' => 'left',   'type' => 'code',     'width' => 140],
    ['key' => 'inv_no',         'label' => 'Invoice Number',       'align' => 'left',   'type' => 'code',     'width' => 145],
    ['key' => 'inv_dt',         'label' => 'Invoice Date',         'align' => 'left',   'type' => 'date',     'width' => 120],
    ['key' => 'customer',       'label' => 'Customer',             'align' => 'left',   'type' => 'wide',     'width' => 220],
    ['key' => 'gst_no',         'label' => 'GST Number',           'align' => 'left',   'type' => 'code',     'width' => 160],
    ['key' => 'staten',         'label' => 'State Name',           'align' => 'left',   'type' => 'text',     'width' => 130],
    ['key' => 'iname',          'label' => 'Item Name',            'align' => 'left',   'type' => 'wide',     'width' => 240],
    ['key' => 'hscode',         'label' => 'HSN Code',             'align' => 'left',   'type' => 'code',     'width' => 115],
    ['key' => 'iqtyout',        'label' => 'Quantity',             'align' => 'right',  'type' => 'qty',      'width' => 115],
    ['key' => 'unit',           'label' => 'Unit of Measurement',  'align' => 'center', 'type' => 'text',     'width' => 165],
    ['key' => 'irate',          'label' => 'Per Unit Rate',        'align' => 'right',  'type' => 'rate',     'width' => 130],
    ['key' => 'disc',           'label' => 'Discount',             'align' => 'right',  'type' => 'rate',     'width' => 110],
    ['key' => 'invoice_amt',    'label' => 'Invoice Amount',       'align' => 'right',  'type' => 'amount',   'width' => 140],
    ['key' => 'iamount',        'label' => 'Total Amount',         'align' => 'right',  'type' => 'amount',   'width' => 130],
    ['key' => 'tool_cost',      'label' => 'Tool Amortisation',    'align' => 'right',  'type' => 'amount',   'width' => 150],
    ['key' => 'cgst_rt',        'label' => 'CGST Rate',            'align' => 'right',  'type' => 'percent',  'width' => 110],
    ['key' => 'cgst_amt',       'label' => 'CGST Amount',          'align' => 'right',  'type' => 'amount',   'width' => 125],
    ['key' => 'sgst_rate',      'label' => 'SGST Rate',            'align' => 'right',  'type' => 'percent',  'width' => 110],
    ['key' => 'sgst_amt',       'label' => 'SGST Amount',          'align' => 'right',  'type' => 'amount',   'width' => 125],
    ['key' => 'igst_rt',        'label' => 'IGST Rate',            'align' => 'right',  'type' => 'percent',  'width' => 110],
    ['key' => 'igst_amt',       'label' => 'IGST Amount',          'align' => 'right',  'type' => 'amount',   'width' => 125],
    ['key' => 'transport_cost', 'label' => 'Transport Cost',       'align' => 'right',  'type' => 'amount',   'width' => 135],
    ['key' => 'sales_type',     'label' => 'Sales Type',           'align' => 'left',   'type' => 'badge',    'width' => 125],
    ['key' => 'cpartno',        'label' => 'Customer Part Number', 'align' => 'left',   'type' => 'code',     'width' => 180],
];

$salesClientConfig = [
    'baseUrlPrefix'        => $baseUrlPrefix,
    'apiEndpoint'          => $baseUrlPrefix . 'api/sales_master_api.php',
    'customerId'           => $hasSelectedCustomer ? (int)$activeCustomerId : null,
    'customerName'         => $hasSelectedCustomer ? (string)$activeCustomerName : '',
    'companyCode'          => (string)($activeCompanyCode ?? ''),
    'periodName'           => (string)($activePeriodName ?? ''),
    'columns'              => $salesColumns,
    'defaultPageSize'      => 25,
    'pageSizeOptions'      => [25, 50, 100, 250],
    'permissions'          => [
        'view'     => $canView,
        'export'   => $canExport,
        'download' => $canDownload,
    ],
];
?>

<style>
/* Scoped Sales Master styles using Cost360 design tokens */
.c360-sm-container { display: flex; flex-direction: column; gap: 1.15rem; padding-bottom: 2rem; min-width: 0; }

.c360-sm-header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; }
.c360-sm-breadcrumb { display: flex; align-items: center; gap: 0.4rem; font-size: 0.78rem; color: var(--c360-text-secondary, #587389); margin-bottom: 0.35rem; font-weight: 500; }
.c360-sm-breadcrumb a { color: var(--c360-royal-blue, #0077D7); text-decoration: none; }
.c360-sm-breadcrumb a:hover { text-decoration: underline; }
.c360-sm-title { margin: 0; font-size: 1.45rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); display: flex; align-items: center; gap: 0.6rem; }
.c360-sm-subtitle { font-size: 0.85rem; color: var(--c360-text-secondary, #587389); margin-top: 0.25rem; }

.c360-sm-header-actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.c360-sm-scope-tag { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.34rem 0.7rem; background: #F1F5F9; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.78rem; color: var(--c360-text-primary, #0E2942); }
.c360-sm-scope-tag.customer { background: #EFF6FF; border-color: #BFDBFE; color: #1E40AF; }
.c360-sm-scope-tag.warning { background: #FFFBEB; border-color: #FCD34D; color: #92400E; }

.c360-sm-btn { height: 34px; padding: 0 0.85rem; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; transition: background 0.15s, border-color 0.15s, color 0.15s; border: 1px solid var(--c360-border, #E2E8F0); background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; white-space: nowrap; }
.c360-sm-btn:hover:not(:disabled) { background: #F1F5F9; border-color: #CBD5E1; }
.c360-sm-btn:disabled { opacity: 0.55; cursor: not-allowed; }
.c360-sm-btn-primary { background: var(--c360-royal-blue, #0077D7); color: #FFFFFF; border-color: var(--c360-royal-blue, #0077D7); }
.c360-sm-btn-primary:hover:not(:disabled) { background: var(--c360-royal-blue-hover, #0060B6); border-color: var(--c360-royal-blue-hover, #0060B6); }

/* Summary KPI Cards */
.c360-sm-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.9rem; }
@media (max-width: 1100px) { .c360-sm-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px)  { .c360-sm-kpi-grid { grid-template-columns: 1fr; } }
.c360-sm-kpi-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; padding: 0.9rem 1.05rem; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); display: flex; flex-direction: column; gap: 0.25rem; min-width: 0; }
.c360-sm-kpi-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--c360-text-secondary, #587389); }
.c360-sm-kpi-val { font-size: 1.45rem; font-weight: 800; color: var(--c360-text-primary, #0E2942); line-height: 1.2; font-variant-numeric: tabular-nums; }
.c360-sm-kpi-sub { font-size: 0.74rem; color: var(--c360-text-muted, #8CA2B3); font-weight: 500; }

/* Status / Integration notice strip */
.c360-sm-notice { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; flex-wrap: wrap; padding: 0.65rem 1rem; border-radius: 7px; font-size: 0.81rem; background: #F0F9FF; border: 1px solid #BAE6FD; color: #075985; }
.c360-sm-notice.warn { background: #FFFBEB; border-color: #FDE68A; color: #92400E; }
.c360-sm-notice-left { display: flex; align-items: center; gap: 0.5rem; }

/* Filter Card */
.c360-sm-filter-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); padding: 0.95rem 1.05rem; }
.c360-sm-filter-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.7rem 0.85rem; align-items: end; }
@media (max-width: 1200px) { .c360-sm-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 820px)  { .c360-sm-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 520px)  { .c360-sm-filter-grid { grid-template-columns: 1fr; } }

.c360-sm-field { display: flex; flex-direction: column; gap: 0.28rem; min-width: 0; }
.c360-sm-field label { font-size: 0.73rem; font-weight: 600; color: var(--c360-text-secondary, #587389); }
.c360-sm-input, .c360-sm-select { width: 100%; height: 34px; padding: 0 0.65rem; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 6px; font-size: 0.81rem; background: #FFFFFF; color: var(--c360-text-primary, #0E2942); font-family: inherit; box-sizing: border-box; }
.c360-sm-input:focus, .c360-sm-select:focus { outline: none; border-color: var(--c360-royal-blue, #0077D7); box-shadow: 0 0 0 2px rgba(0, 119, 215, 0.14); }
.c360-sm-search-wrap { position: relative; }
.c360-sm-search-wrap svg { position: absolute; left: 0.6rem; top: 50%; transform: translateY(-50%); color: var(--c360-text-muted, #8CA2B3); pointer-events: none; }
.c360-sm-search-wrap .c360-sm-input { padding-left: 1.95rem; }
.c360-sm-filter-actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.c360-sm-filter-count { display: inline-flex; align-items: center; justify-content: center; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #EBF4FC; color: var(--c360-royal-blue, #0077D7); font-size: 0.7rem; font-weight: 700; }

/* Table Card */
.c360-sm-table-card { background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: var(--c360-shadow-sm, 0 2px 6px rgba(2,30,59,0.04)); overflow: hidden; display: flex; flex-direction: column; min-width: 0; }
.c360-sm-toolbar { padding: 0.75rem 1.05rem; border-bottom: 1px solid var(--c360-border, #E2E8F0); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.65rem; }
.c360-sm-toolbar-left, .c360-sm-toolbar-right { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.c360-sm-table-title { font-size: 0.86rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); }
.c360-sm-table-meta { font-size: 0.76rem; color: var(--c360-text-secondary, #587389); }

/* Column Visibility Dropdown */
.c360-sm-col-picker { position: relative; }
.c360-sm-col-menu { display: none; position: absolute; right: 0; top: calc(100% + 6px); width: 270px; background: #FFFFFF; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 8px; box-shadow: 0 12px 28px rgba(2, 30, 59, 0.16); z-index: 40; overflow: hidden; }
.c360-sm-col-menu.open { display: block; }
.c360-sm-col-menu-head { padding: 0.55rem 0.75rem; background: #F8FAFC; border-bottom: 1px solid var(--c360-border, #E2E8F0); display: flex; justify-content: space-between; align-items: center; font-size: 0.74rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); }
.c360-sm-col-menu-actions { display: flex; gap: 0.5rem; }
.c360-sm-link-btn { background: none; border: none; padding: 0; font-size: 0.72rem; font-weight: 600; color: var(--c360-royal-blue, #0077D7); cursor: pointer; font-family: inherit; }
.c360-sm-link-btn:hover { text-decoration: underline; }
.c360-sm-col-list { max-height: 280px; overflow-y: auto; padding: 0.35rem 0; }
.c360-sm-col-item { display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; padding: 0.34rem 0.75rem; font-size: 0.78rem; color: var(--c360-text-primary, #0E2942); cursor: pointer; }
.c360-sm-col-item:hover { background: #F1F5F9; }
.c360-sm-col-item label { display: flex; align-items: center; gap: 0.5rem; cursor: pointer; flex: 1; min-width: 0; }
.c360-sm-col-item .col-db { font-family: var(--c360-font-mono, monospace); font-size: 0.68rem; color: var(--c360-text-muted, #8CA2B3); }

/* Data Grid Viewport */
.c360-sm-grid-wrap { width: 100%; overflow-x: auto; overflow-y: auto; max-height: 58vh; -webkit-overflow-scrolling: touch; }
.c360-sm-table { border-collapse: separate; border-spacing: 0; width: max-content; min-width: 100%; font-size: 0.79rem; }
.c360-sm-table thead th { position: sticky; top: 0; z-index: 3; background: #032A52; color: #FFFFFF; font-weight: 600; font-size: 0.71rem; letter-spacing: 0.03em; padding: 0.62rem 0.7rem; border-bottom: 2px solid #021E3B; border-right: 1px solid rgba(255, 255, 255, 0.12); white-space: nowrap; user-select: none; }
.c360-sm-table thead th:last-child { border-right: none; }
.c360-sm-table thead th.align-right { text-align: right; }
.c360-sm-table thead th.align-center { text-align: center; }
.c360-sm-table thead th.align-left { text-align: left; }
.c360-sm-table thead th.col-hidden, .c360-sm-table tbody td.col-hidden { display: none; }
.c360-sm-table thead th.sticky-idx { left: 0; z-index: 4; width: 46px; min-width: 46px; text-align: center; }

.c360-sm-table tbody td { padding: 0.44rem 0.7rem; border-bottom: 1px solid #E2E8F0; border-right: 1px solid #F1F5F9; color: var(--c360-text-primary, #0E2942); vertical-align: middle; white-space: nowrap; max-width: 260px; overflow: hidden; text-overflow: ellipsis; background: #FFFFFF; }
.c360-sm-table tbody td.sticky-idx { position: sticky; left: 0; z-index: 2; background: #F8FAFC; text-align: center; color: var(--c360-text-muted, #8CA2B3); font-weight: 600; font-size: 0.73rem; border-right: 1px solid #CBD5E1; }
.c360-sm-table tbody td.align-right { text-align: right; font-variant-numeric: tabular-nums; }
.c360-sm-table tbody td.align-center { text-align: center; }
.c360-sm-table tbody td.cell-code { font-family: var(--c360-font-mono, monospace); font-size: 0.75rem; }
.c360-sm-table tbody td.cell-null { color: #94A3B8; }
.c360-sm-table tbody tr.data-row { cursor: pointer; }
.c360-sm-table tbody tr.data-row:nth-child(even) td { background: #FAFBFD; }
.c360-sm-table tbody tr.data-row:nth-child(even) td.sticky-idx { background: #F1F5F9; }
.c360-sm-table tbody tr.data-row:hover td { background: #EBF4FC; }
.c360-sm-table tbody tr.data-row.selected td { background: #DBEAFE; }
.c360-sm-table tbody tr.data-row.selected td.sticky-idx { background: #BFDBFE; color: #1E3A8A; }

.c360-sm-type-badge { display: inline-flex; align-items: center; padding: 0.14rem 0.5rem; border-radius: 999px; font-size: 0.7rem; font-weight: 600; background: #EBF4FC; color: #0369A1; }

/* Empty State */
.c360-sm-empty-row td { background: #FFFFFF !important; text-align: center; padding: 3.1rem 1.5rem !important; white-space: normal !important; max-width: none !important; cursor: default !important; }
.c360-sm-empty-box { display: flex; flex-direction: column; align-items: center; gap: 0.45rem; max-width: 520px; margin: 0 auto; color: var(--c360-text-secondary, #587389); }
.c360-sm-empty-icon { width: 44px; height: 44px; border-radius: 10px; background: #F1F5F9; display: flex; align-items: center; justify-content: center; color: #64748B; margin-bottom: 0.25rem; }
.c360-sm-empty-title { font-size: 0.95rem; font-weight: 700; color: var(--c360-text-primary, #0E2942); }
.c360-sm-empty-desc { font-size: 0.81rem; line-height: 1.5; color: var(--c360-text-secondary, #587389); }

/* Pagination Footer */
.c360-sm-footer { padding: 0.7rem 1.05rem; border-top: 1px solid var(--c360-border, #E2E8F0); background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; font-size: 0.79rem; color: var(--c360-text-secondary, #587389); }
.c360-sm-footer-left, .c360-sm-footer-right { display: flex; align-items: center; gap: 0.65rem; flex-wrap: wrap; }
.c360-sm-page-size { height: 30px; padding: 0 0.45rem; border: 1px solid var(--c360-border, #E2E8F0); border-radius: 5px; background: #FFFFFF; font-size: 0.78rem; color: var(--c360-text-primary, #0E2942); font-family: inherit; }
.c360-sm-pager { display: flex; align-items: center; gap: 0.28rem; }
.c360-sm-page-btn { min-width: 30px; height: 30px; padding: 0 0.55rem; border: 1px solid var(--c360-border, #E2E8F0); background: #FFFFFF; color: var(--c360-text-primary, #0E2942); border-radius: 5px; font-size: 0.77rem; font-weight: 600; cursor: pointer; font-family: inherit; }
.c360-sm-page-btn:hover:not(:disabled) { background: #F1F5F9; }
.c360-sm-page-btn.active { background: var(--c360-royal-blue, #0077D7); border-color: var(--c360-royal-blue, #0077D7); color: #FFFFFF; }
.c360-sm-page-btn:disabled { opacity: 0.45; cursor: not-allowed; }

/* Record Detail Slide-Over Modal */
.c360-sm-modal-backdrop { display: none; position: fixed; inset: 0; background: rgba(2, 30, 59, 0.5); z-index: 9998; justify-content: flex-end; }
.c360-sm-modal-backdrop.open { display: flex; }
.c360-sm-drawer { background: #FFFFFF; width: 100%; max-width: 620px; height: 100%; display: flex; flex-direction: column; box-shadow: -8px 0 32px rgba(2, 30, 59, 0.24); }
.c360-sm-drawer-header { background: var(--c360-navy-deep, #032A52); color: #FFFFFF; padding: 1rem 1.35rem; display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; }
.c360-sm-drawer-header h2 { margin: 0; font-size: 1.05rem; font-weight: 700; }
.c360-sm-drawer-sub { font-size: 0.76rem; color: rgba(255, 255, 255, 0.78); margin-top: 0.2rem; }
.c360-sm-drawer-close { background: transparent; border: none; color: #FFFFFF; font-size: 1.45rem; line-height: 1; cursor: pointer; opacity: 0.85; padding: 0 0.2rem; }
.c360-sm-drawer-close:hover { opacity: 1; }
.c360-sm-drawer-body { padding: 1.15rem 1.35rem; overflow-y: auto; flex: 1; display: flex; flex-direction: column; gap: 1rem; }
.c360-sm-detail-section { border: 1px solid var(--c360-border, #E2E8F0); border-radius: 7px; overflow: hidden; }
.c360-sm-detail-section-title { padding: 0.5rem 0.85rem; background: #F8FAFC; border-bottom: 1px solid var(--c360-border, #E2E8F0); font-size: 0.74rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--c360-navy-deep, #032A52); }
.c360-sm-detail-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.7rem 1rem; padding: 0.8rem 0.85rem; }
@media (max-width: 520px) { .c360-sm-detail-grid { grid-template-columns: 1fr; } }
.c360-sm-detail-item { display: flex; flex-direction: column; gap: 0.16rem; min-width: 0; }
.c360-sm-detail-item.full { grid-column: 1 / -1; }
.c360-sm-detail-key { font-size: 0.7rem; font-weight: 600; color: var(--c360-text-muted, #8CA2B3); text-transform: uppercase; letter-spacing: 0.03em; }
.c360-sm-detail-val { font-size: 0.83rem; font-weight: 500; color: var(--c360-text-primary, #0E2942); word-break: break-word; font-variant-numeric: tabular-nums; }
.c360-sm-detail-val.null { color: #94A3B8; font-style: italic; }
.c360-sm-drawer-footer { padding: 0.8rem 1.35rem; background: #F8FAFC; border-top: 1px solid var(--c360-border, #E2E8F0); display: flex; justify-content: flex-end; gap: 0.5rem; }

/* Inline feedback toast */
.c360-sm-toast-container { position: fixed; bottom: 1.4rem; right: 1.4rem; display: flex; flex-direction: column; gap: 0.45rem; z-index: 10000; pointer-events: none; }
.c360-sm-toast { padding: 0.72rem 1rem; border-radius: 6px; box-shadow: 0 10px 24px rgba(2, 30, 59, 0.22); font-size: 0.81rem; font-weight: 600; color: #FFFFFF; max-width: 390px; pointer-events: auto; }
.c360-sm-toast.info { background: #075985; }
.c360-sm-toast.warning { background: #92400E; }
.c360-sm-toast.error { background: #991B1B; }
</style>

<div class="c360-sm-container" id="c360SalesMaster">

  <!-- A. PAGE HEADER -->
  <div class="c360-sm-header">
    <div>
      <div class="c360-sm-breadcrumb">
        <a href="<?= htmlspecialchars($baseUrlPrefix) ?>dashboard.php">Home</a>
        <span>&rsaquo;</span>
        <span>Master Management</span>
        <span>&rsaquo;</span>
        <span style="color: var(--c360-text-primary, #0E2942); font-weight: 700;">Sales Master</span>
      </div>
      <h1 class="c360-sm-title">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--c360-royal-blue, #0077D7);">
          <path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
          <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
          <line x1="12" y1="22.08" x2="12" y2="12"></line>
        </svg>
        Sales Master
      </h1>
      <div class="c360-sm-subtitle">Manage and view customer sales and invoice information.</div>
    </div>

    <div class="c360-sm-header-actions">
      <span class="c360-sm-scope-tag <?= $hasSelectedCustomer ? 'customer' : 'warning' ?>" id="smCustomerScopeTag">
        <span style="opacity:0.75;">Customer:</span>
        <strong><?= htmlspecialchars($customerContextLabel) ?></strong>
      </span>
      <button type="button" class="c360-sm-btn" id="smRefreshBtn" title="Refresh sales data">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <polyline points="23 4 23 10 17 10"></polyline>
          <polyline points="1 20 1 14 7 14"></polyline>
          <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
        </svg>
        Refresh
      </button>
    </div>
  </div>

  <!-- B. SUMMARY CARDS (Populated dynamically from customer-specific sales API) -->
  <div class="c360-sm-kpi-grid" aria-label="Sales Summary">
    <div class="c360-sm-kpi-card" style="border-left: 4px solid var(--c360-royal-blue, #0077D7);">
      <div class="c360-sm-kpi-label">Total Sales Records</div>
      <div class="c360-sm-kpi-val" id="smKpiTotalRecords">&mdash;</div>
      <div class="c360-sm-kpi-sub" id="smKpiTotalRecordsSub">Filtered line items</div>
    </div>
    <div class="c360-sm-kpi-card" style="border-left: 4px solid #0284C7;">
      <div class="c360-sm-kpi-label">Unique Invoices</div>
      <div class="c360-sm-kpi-val" id="smKpiUniqueInvoices">&mdash;</div>
      <div class="c360-sm-kpi-sub" id="smKpiUniqueInvoicesSub">Distinct invoice numbers</div>
    </div>
    <div class="c360-sm-kpi-card" style="border-left: 4px solid #059669;">
      <div class="c360-sm-kpi-label">Unique Customers</div>
      <div class="c360-sm-kpi-val" id="smKpiUniqueCustomers">&mdash;</div>
      <div class="c360-sm-kpi-sub" id="smKpiUniqueCustomersSub">Distinct billed customers</div>
    </div>
    <div class="c360-sm-kpi-card" style="border-left: 4px solid #032A52;">
      <div class="c360-sm-kpi-label">Total Invoice Amount</div>
      <div class="c360-sm-kpi-val" id="smKpiTotalInvoiceAmt">&mdash;</div>
      <div class="c360-sm-kpi-sub" id="smKpiTotalInvoiceAmtSub">Sum of invoice amounts</div>
    </div>
  </div>

  <!-- CONTEXT NOTICE (shown only when no customer is selected) -->
  <?php if (!$hasSelectedCustomer): ?>
    <div class="c360-sm-notice warn" id="smStatusNotice">
      <div class="c360-sm-notice-left">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
        <span>Please select a customer using the customer selector to view tenant-specific sales records.</span>
      </div>
    </div>
  <?php endif; ?>

  <!-- C. SEARCH AND FILTER SECTION -->
  <form class="c360-sm-filter-card" id="smFilterForm" autocomplete="off">
    <div class="c360-sm-filter-grid">
      <div class="c360-sm-field">
        <label for="smGlobalSearch">Global Search</label>
        <div class="c360-sm-search-wrap">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
          <input type="text" id="smGlobalSearch" name="search" class="c360-sm-input" placeholder="FG code, invoice, customer, item, part no...">
        </div>
      </div>

      <div class="c360-sm-field">
        <label for="smFilterInvNo">Invoice Number</label>
        <input type="text" id="smFilterInvNo" name="inv_no" class="c360-sm-input" placeholder="e.g. INV-2026-001">
      </div>

      <div class="c360-sm-field">
        <label for="smFilterCustomer">Customer</label>
        <input type="text" id="smFilterCustomer" name="customer" class="c360-sm-input" placeholder="Customer">
      </div>

      <div class="c360-sm-field">
        <label for="smFilterGstNo">GST Number</label>
        <input type="text" id="smFilterGstNo" name="gst_no" class="c360-sm-input" placeholder="15-character GSTIN" maxlength="30">
      </div>

      <div class="c360-sm-field">
        <label for="smFilterDateFrom">Invoice Date From</label>
        <input type="date" id="smFilterDateFrom" name="inv_dt_from" class="c360-sm-input">
      </div>

      <div class="c360-sm-field">
        <label for="smFilterDateTo">Invoice Date To</label>
        <input type="date" id="smFilterDateTo" name="inv_dt_to" class="c360-sm-input">
      </div>

      <div class="c360-sm-field">
        <label for="smFilterSalesType">Sales Type</label>
        <select id="smFilterSalesType" name="sales_type" class="c360-sm-select">
          <option value="">All Sales Types</option>
        </select>
      </div>

      <div class="c360-sm-filter-actions">
        <button type="submit" class="c360-sm-btn c360-sm-btn-primary" id="smApplyFiltersBtn" title="Apply selected filters">
          Apply Filters
          <span class="c360-sm-filter-count" id="smActiveFilterBadge" style="display:none;">0</span>
        </button>
        <button type="button" class="c360-sm-btn" id="smClearFiltersBtn">Clear Filters</button>
      </div>
    </div>
  </form>

  <!-- D. SALES DATA TABLE (All 24 business columns in exact required order) -->
  <div class="c360-sm-table-card">
    <div class="c360-sm-toolbar">
      <div class="c360-sm-toolbar-left">
        <span class="c360-sm-table-title">Sales Invoice Line Items</span>
        <span class="c360-sm-table-meta" id="smTableMeta">0 records &middot; 24 columns</span>
      </div>

      <div class="c360-sm-toolbar-right">
        <div class="c360-sm-col-picker" id="smColPicker">
          <button type="button" class="c360-sm-btn" id="smColToggleBtn" aria-expanded="false" aria-haspopup="true">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="3" width="18" height="18" rx="2"></rect><line x1="9" y1="3" x2="9" y2="21"></line><line x1="15" y1="3" x2="15" y2="21"></line></svg>
            Columns (<span id="smVisibleColCount">24</span>/24)
          </button>
          <div class="c360-sm-col-menu" id="smColMenu" role="menu">
            <div class="c360-sm-col-menu-head">
              <span>Toggle Columns</span>
              <div class="c360-sm-col-menu-actions">
                <button type="button" class="c360-sm-link-btn" id="smShowAllColsBtn">Show All</button>
                <button type="button" class="c360-sm-link-btn" id="smResetColsBtn">Reset</button>
              </div>
            </div>
            <div class="c360-sm-col-list" id="smColList">
              <?php foreach ($salesColumns as $col): ?>
                <div class="c360-sm-col-item">
                  <label>
                    <input type="checkbox" class="sm-col-checkbox" data-col-key="<?= htmlspecialchars($col['key']) ?>" checked>
                    <span><?= htmlspecialchars($col['label']) ?></span>
                  </label>
                  <span class="col-db"><?= htmlspecialchars($col['key']) ?></span>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="c360-sm-grid-wrap" id="smGridWrap">
      <table class="c360-sm-table" id="smDataTable">
        <thead>
          <tr>
            <th class="sticky-idx">#</th>
            <?php foreach ($salesColumns as $col): ?>
              <th
                class="align-<?= htmlspecialchars($col['align']) ?>"
                data-col-key="<?= htmlspecialchars($col['key']) ?>"
                style="min-width: <?= (int)$col['width'] ?>px;"
                title="DB column: <?= htmlspecialchars($col['key']) ?>"
              ><?= htmlspecialchars($col['label']) ?></th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody id="smTableBody">
          <tr class="c360-sm-empty-row">
            <td colspan="<?= count($salesColumns) + 1 ?>">
              <div class="c360-sm-empty-box">
                <div class="c360-sm-empty-icon">
                  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="13" y2="17"></line></svg>
                </div>
                <div class="c360-sm-empty-title"><?= $hasSelectedCustomer ? 'Loading sales records...' : 'No customer selected' ?></div>
                <div class="c360-sm-empty-desc">
                  <?= $hasSelectedCustomer
                      ? 'Fetching sales data from the selected customer database.'
                      : 'Please select a customer using the customer selector to view sales records.' ?>
                </div>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Pagination Footer -->
    <div class="c360-sm-footer">
      <div class="c360-sm-footer-left">
        <span id="smRangeSummary">Showing 0 of 0 records</span>
        <label style="display:inline-flex;align-items:center;gap:0.4rem;">
          <span>Rows per page:</span>
          <select id="smPageSizeSelect" class="c360-sm-page-size">
            <option value="25" selected>25</option>
            <option value="50">50</option>
            <option value="100">100</option>
            <option value="250">250</option>
          </select>
        </label>
      </div>
      <div class="c360-sm-footer-right">
        <div class="c360-sm-pager" id="smPager">
          <button type="button" class="c360-sm-page-btn" id="smFirstPageBtn" disabled>&laquo;</button>
          <button type="button" class="c360-sm-page-btn" id="smPrevPageBtn" disabled>Prev</button>
          <span style="padding: 0 0.45rem; font-weight: 600;" id="smPageIndicator">Page 0 of 0</span>
          <button type="button" class="c360-sm-page-btn" id="smNextPageBtn" disabled>Next</button>
          <button type="button" class="c360-sm-page-btn" id="smLastPageBtn" disabled>&raquo;</button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- E. RECORD DETAILS DRAWER / MODAL -->
<div class="c360-sm-modal-backdrop" id="smDetailBackdrop" aria-hidden="true">
  <div class="c360-sm-drawer" role="dialog" aria-modal="true" aria-labelledby="smDetailTitle">
    <div class="c360-sm-drawer-header">
      <div>
        <h2 id="smDetailTitle">Sales Record Details</h2>
        <div class="c360-sm-drawer-sub" id="smDetailSubtitle">Selected invoice line item</div>
      </div>
      <button type="button" class="c360-sm-drawer-close" id="smDetailCloseBtn" aria-label="Close details">&times;</button>
    </div>

    <div class="c360-sm-drawer-body" id="smDetailBody">
      <!-- Populated dynamically from the selected record object -->
    </div>

    <div class="c360-sm-drawer-footer">
      <button type="button" class="c360-sm-btn" id="smDetailFooterCloseBtn">Close</button>
    </div>
  </div>
</div>

<div class="c360-sm-toast-container" id="smToastContainer" aria-live="polite"></div>

<script>
  window.C360_SALES_CONFIG = <?= json_encode($salesClientConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= htmlspecialchars($baseUrlPrefix) ?>assets/js/sales_master.js"></script>
