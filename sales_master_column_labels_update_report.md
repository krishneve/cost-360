# Cost360 – Sales Master Column Display Names & Ordering Update Report

## 1. Files Inspected

- [sales-master.php](file:///c:/xampp/htdocs/cost-360/sales-master.php) — Route handler (no column labels).
- [index.php](file:///c:/xampp/htdocs/cost-360/master-management/sales-master/index.php) — Route alias including `sales-master.php` (no column labels).
- [sales_master_view.php](file:///c:/xampp/htdocs/cost-360/views/sales_master_view.php) — Primary Sales Master view defining `$salesColumns`, table headers, column toggle menu, filters, and `window.C360_SALES_CONFIG`.
- [sales_master.js](file:///c:/xampp/htdocs/cost-360/assets/js/sales_master.js) — Frontend controller rendering table rows, column toggles, pagination, filters, and the Record Details drawer.
- [sales_master_api.php](file:///c:/xampp/htdocs/cost-360/api/sales_master_api.php) — Read-only API returning exact database column names.
- [dashboard.php](file:///c:/xampp/htdocs/cost-360/dashboard.php) — Navigation and route integration for `sales-master` (no column labels).
- [upload_centre.php](file:///c:/xampp/htdocs/cost-360/config/upload_centre.php) — Sales Upload Centre (`10_SALES`) 24-column definition (`getFinalizedCategoryDefinitions()`) and `resolveSalesColumnMapping()` exact alias map.

## 2. Files Modified

Only **2 files** were modified (`git diff --stat`: `51 insertions(+), 64 deletions(-)`):

1. [sales_master_view.php](file:///c:/xampp/htdocs/cost-360/views/sales_master_view.php)
   - Replaced `$salesColumns` with the approved 24-column display names and ordering (`fg_code` first, `cpartno` last).
   - Adjusted minimum header widths (`inv_no`: 145px, `inv_dt`: 120px, `hscode`: 115px, `unit`: 165px, `irate`: 130px, `invoice_amt`: 140px, `tool_cost`: 150px, `cgst_rt`: 110px, `sgst_rate`: 110px, `igst_rt`: 110px, `cpartno`: 180px) so the full display names remain readable without crowding.
   - Updated the Customer filter label from `Customer Name` to **`Customer`** (placeholder `Customer`) per business decision #1.
   - Updated Global Search placeholder to `FG code, invoice, customer, item, part no...`.
   - Table headers (`<thead>`), column visibility toggle picker (`#smColList`), and `window.C360_SALES_CONFIG.columns` all derive dynamically from `$salesColumns`.
2. [sales_master.js](file:///c:/xampp/htdocs/cost-360/assets/js/sales_master.js)
   - Added a centralized, immutable display-label map `COLUMN_LABELS` and `getColumnLabel(key)` derived from `window.C360_SALES_CONFIG.columns`.
   - Updated `openRecordDetail(record)` to render all 24 fields inside the Record Details drawer in the **exact approved order (1–24)** using `getColumnLabel(col.key)` and `formatCellValue(col, raw)` so labels, formatting, and field associations stay 100% consistent with the listing table.
   - Preserved row selection, search, filters, pagination, refresh, and column visibility toggles unchanged.

No other files (API, migrations, Upload Centre, Product Master, dashboard) were modified.

## 3. Old and New Display-Name Mapping

| Position | Database Column | Old Display Name (Table) | New Approved Display Name |
|---:|---|---|---|
| 1 | `fg_code` | `fg code` | **FG Code** |
| 2 | `inv_no` | `INV_NO` | **Invoice Number** |
| 3 | `inv_dt` | `INV_DT` | **Invoice Date** |
| 4 | `customer` | `CUSTOMER` | **Customer** |
| 5 | `gst_no` | `GST_NO` | **GST Number** |
| 6 | `staten` | `STATEN` | **State Name** |
| 7 | `iname` | `INAME` | **Item Name** |
| 8 | `hscode` | `HSCODE` | **HSN Code** |
| 9 | `iqtyout` | `IQTYOUT` | **Quantity** |
| 10 | `unit` | `UNIT` | **Unit of Measurement** |
| 11 | `irate` | `IRATE` | **Per Unit Rate** |
| 12 | `disc` | `DISC` | **Discount** |
| 13 | `invoice_amt` | `Invoice Amt` | **Invoice Amount** |
| 14 | `iamount` | `IAMOUNT` | **Total Amount** |
| 15 | `tool_cost` | `TOOL_COST` | **Tool Amortisation** |
| 16 | `cgst_rt` | `CGST_RT` | **CGST Rate** |
| 17 | `cgst_amt` | `CGST_AMT` | **CGST Amount** |
| 18 | `sgst_rate` | `SGST_RATE` | **SGST Rate** |
| 19 | `sgst_amt` | `SGST_AMT` | **SGST Amount** |
| 20 | `igst_rt` | `IGST_RT` | **IGST Rate** |
| 21 | `igst_amt` | `IGST_AMT` | **IGST Amount** |
| 22 | `transport_cost` | `Transport Cost` | **Transport Cost** |
| 23 | `sales_type` | `sales TYPE` | **Sales Type** |
| 24 | `cpartno` | `CPARTNO` | **Customer Part Number** |

Previous inconsistent Details drawer labels (`State`, `Unit`, `Finished Goods Code`, `Item Rate`, `Item Amount`, `Tool Cost`) have been unified to the exact approved labels above.

## 4. Confirmation of New Column Order

Verified programmatically against `views/sales_master_view.php`:
- Total columns: **24**
- Position 1: `fg_code` => `FG Code`
- Position 4: `customer` => `Customer` (not `Customer Name`)
- Position 24: `cpartno` => `Customer Part Number`
- `part_no` field present: **NO**
- Both the Sales Master table and Details drawer read from the same ordered `$salesColumns` / `window.C360_SALES_CONFIG.columns` source, guaranteeing identical order and label-to-value binding.

## 5. API Field Names Compatibility

[sales_master_api.php](file:///c:/xampp/htdocs/cost-360/api/sales_master_api.php) was **not modified**. All SQL `SELECT` columns and JSON response keys (`fg_code`, `inv_no`, `inv_dt`, `customer`, `gst_no`, `staten`, `iname`, `hscode`, `iqtyout`, `unit`, `irate`, `disc`, `invoice_amt`, `iamount`, `tool_cost`, `cgst_rt`, `cgst_amt`, `sgst_rate`, `sgst_amt`, `igst_rt`, `igst_amt`, `transport_cost`, `sales_type`, `cpartno`) and query parameters remain completely unchanged.

## 6. Database Schema Confirmation

- No database migrations were created.
- No database column names were changed.
- No new columns (including `part_no`) were added.
- No customer data or numeric precision settings were modified.

## 7. Upload Centre Regression Verification

[upload_centre.php](file:///c:/xampp/htdocs/cost-360/config/upload_centre.php) was **not modified**. Verified programmatically via `getFinalizedCategoryDefinitions()`:

- Dataset key: `10_SALES`
- Header count: **24**
- Headers unchanged: `inv_no, inv_dt, customer, gst_no, staten, iname, hscode, iqtyout, unit, irate, disc, invoice_amt, iamount, tool_cost, cgst_rt, cgst_amt, sgst_rate, sgst_amt, igst_rt, igst_amt, transport_cost, sales_type, cpartno, fg_code`
- `part_no` present: **NO**
- `fg_code` present: **YES**
- `cpartno` present: **YES**
- `resolveSalesColumnMapping()` alias map unchanged (`fgcode` → `fg_code`, `cpartno` → `cpartno`).

## 8. Syntax & Static Checks

- `php -l views/sales_master_view.php` → **No syntax errors detected**
- `php -l api/sales_master_api.php` → **No syntax errors detected**
- `php -l config/upload_centre.php` → **No syntax errors detected**
- `node --check assets/js/sales_master.js` → **JS_SYNTAX_OK**
- `git status -s` → Only `views/sales_master_view.php` and `assets/js/sales_master.js` modified.

## 9. Browser Verification & Screenshots

> **Blocked:** Live browser verification and screenshot capture for `http://localhost/cost-360/sales-master.php` could not run because the browser subagent could not connect to Chrome remote debugging:
>
> `Could not connect to Chrome. Check if Chrome is running and remote debugging is enabled by going to chrome://inspect/#remote-debugging.`
> `Cause: Could not find DevToolsActivePort for chrome at C:\Users\shrut\AppData\Local\Google\Chrome\User Data\DevToolsActivePort`
> `Cause: Unexpected server response: 403`

## 10. Remaining Issues / Next Steps

- Enable remote debugging in Chrome (`chrome://inspect/#remote-debugging`) if you would like automated browser verification and screenshots of the live Sales Master table and open Details drawer.
- Code changes are currently local and uncommitted on branch `sales`, ready for your review.
