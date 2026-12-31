# Cost360 – Standard Cost Data Implementation Report

## 1. Files Created and Modified

### Created
- [standard_cost_data_api.php](file:///c:/xampp/htdocs/cost-360/api/standard_cost_data_api.php) — Read-only REST API (`list`, `summary`, `filters`, `details`, `unmatched`).
- [standard-cost-data.php](file:///c:/xampp/htdocs/cost-360/standard-cost-data.php) — Route handler with auth & RBAC guard.
- [index.php](file:///c:/xampp/htdocs/cost-360/costing/standard-cost-data/index.php) — Subfolder route alias.
- [standard_cost_data_view.php](file:///c:/xampp/htdocs/cost-360/views/standard_cost_data_view.php) — Consolidated UI view (KPIs, filters, grouped-header table, Unmatched Records tab, Product Details drawer).
- [standard_cost_data.js](file:///c:/xampp/htdocs/cost-360/assets/js/standard_cost_data.js) — Frontend controller with exact string-based decimal formatting (no JS float rounding).
- [019_standard_cost_data_menu_navigation.sql](file:///c:/xampp/htdocs/cost-360/database/migrations/019_standard_cost_data_menu_navigation.sql) — Central DB navigation & RBAC migration ONLY (applied to `cost360-neon-local`).

### Modified
- [dashboard.php](file:///c:/xampp/htdocs/cost-360/dashboard.php) — Added `standard-cost-data` title, route map, active menu highlight, and view include.
- [auth.php](file:///c:/xampp/htdocs/cost-360/config/auth.php) — Mapped `costing/standard-cost-data` and `standard-cost-data` in `formatMenuRouteUrl()`.
- [.htaccess](file:///c:/xampp/htdocs/cost-360/.htaccess) — Added `RewriteRule ^costing/standard-cost-data/?$ standard-cost-data.php [L,QSA]`.

**Unchanged:** `product_master`, `routing`, and `sales` schemas, existing master logic, Upload Centre mappings, and no duplicate consolidated database table was created.

---

## 2. API Endpoints & Response Structure

All endpoints are **read-only `GET`** at `api/standard_cost_data_api.php`:

| Action | Query Params | Response Highlights |
|---|---|---|
| `list` | `page`, `limit` (`25/50/100/250`), `sort_by`, `sort_dir`, `search`, `product_code`, `product_name`, `part_no`, `grade`, `plant`, `routing_status`, `sales_status`, `overall_status`, `sales_date_from`, `sales_date_to` | `success`, `tables`, `records[]` (1 row per `product_code`), `pagination` |
| `summary` | Same filters as `list` | `total_products`, `products_with_routing`, `products_with_sales`, `products_with_complete_data`, `unmatched_routing_count`, `unmatched_sales_count` |
| `filters` | — | Distinct `grades`, `plants`, and status option lists |
| `details` | `product_code`, optional `sales_date_from`, `sales_date_to` | `product`, `routing_operations[]` (with `data_completeness`), `sales_records[]` |
| `unmatched` | — | `unmatched_routing[]` and `unmatched_sales[]` with `match_issue` |

---

## 3. Product Code Matching Implementation

Exact equality only (no `cpartno` fallback, no fuzzy/whitespace/case coercion that creates false matches):
- **Product Master:** `public.product_master.product_code`
- **Routing Master:** `public.routing.product_code`
- **Sales Master:** `public.sales.fg_code`

Leading zeros are preserved verbatim (tested with `'00123'`). Potential whitespace/case differences are surfaced separately in the **Unmatched Records** tab as `Potential Whitespace/Case Mismatch`.

---

## 4. SQL Aggregation Approach & Duplicate Prevention

Raw tables are **never** directly joined together. Instead, `scdBuildConsolidatedCte()` builds:
1. **`routing_agg` CTE** — Grouped independently by `product_code` (`COUNT(id)`, `SUM(op_time_hours) FILTER (WHERE op_time_hours IS NOT NULL AND op_time_unit IS NOT NULL)`, incomplete/missing-unit counts, aggregated plant names).
2. **`sales_agg` CTE** — Grouped independently by `fg_code` with optional `inv_dt` date filters applied **strictly inside `sales_agg`** (`COUNT(DISTINCT inv_no)`, `SUM(iqtyout)`, quantity-weighted average `irate`, `SUM(iamount)`, `SUM(invoice_amt)`, `MAX(inv_dt)`, `COUNT(DISTINCT customer)`).
3. **Final `LEFT JOIN`** onto `public.product_master` — guarantees **exactly 1 summary row per Product Code**, preserves products with missing routing or sales, and never drops products when Sales date filters are applied.

---

## 5. Missing & Unmatched Record Handling

- Missing numeric/text values render as `—` (never `0`).
- `op_time_unit IS NULL` excludes the row from `SUM(op_time_hours)` and marks `Incomplete Routing Data` / `Missing Unit`.
- If `public.routing` (or `public.sales`) does not exist in a customer DB, the API checks `information_schema.tables` and returns an empty CTE gracefully with a notice banner.
- **Unmatched Records** tab lists all `routing` rows whose `product_code` is missing/unmatched in `product_master` and all `sales` rows whose `fg_code` is missing/unmatched in `product_master`.

---

## 6. Menu & RBAC Changes

Applied Migration `019_standard_cost_data_menu_navigation.sql` to **`cost360-neon-local`** only:
- Menu created: `menu_id = 62`, `parent_menu_id = 16` (`COSTING`), `menu_code = 'STANDARD_COST_DATA'`, `menu_name = 'Standard Cost Data'`, `route = 'costing/standard-cost-data'`, `display_order = 5`.
- `role_menu` entries:
  - Role `2` (`CMA_ADMIN`): View, Download, Export, Print
  - Role `4` (`CUSTOMER_ADMIN`): View, Download, Export, Print
  - Role `5` (`AUDITOR`): Read-only (View, Print)
  - All write flags (`can_create`, `can_edit`, `can_delete`, `can_upload`, `can_approve`, `can_configure`) are `FALSE`.

---

## 7. Customer Isolation & Security Verification

- Active customer resolved strictly from `$_SESSION['active_customer_id']` (no default to Customer ID `1`).
- Missing `active_customer_id` returns `400 NO_ACTIVE_CUSTOMER`.
- Client `customer_id` override (e.g., `?customer_id=1` while active is `74`) returns `403 TENANT_ISOLATION_VIOLATION`.
- Cross-customer DB access verified with `userCanAccessCustomerDb()` — `user_id = 2` blocked from `cust74` and `cust002`.
- Connected DB verified not to be the central platform DB.

---

## 8. Phase 2 Backend RBAC, Isolation & API Matrix Results

### Passed Backend Tests

| Test Case | User / Role | Expected | Actual | Status |
|---|---|---|---|---|
| `CMA_ADMIN` summary (`cust001`) | `uid=2` (`CMA_ADMIN`) | `200`, `success:true` | `success:true`, `tables: all true`, `0` products | **PASS** |
| `CUSTOMER_ADMIN` summary (`cust74`) | `uid=162` (`CUSTOMER_ADMIN`) | `200`, `success:true` | `success:true`, `unmatched_routing_count:6`, `unmatched_sales_count:5` | **PASS** |
| `AUDITOR` summary (`cust001`) | `uid=5` (`AUDITOR`) | `200`, read-only `success:true` | `success:true`, read-only | **PASS** |
| `CUSTOMER_ADMIN` `list` (`cust74`) | `uid=162` | `200`, `records:[]` | `records:[]`, `total_records:0` | **PASS** |
| `CUSTOMER_ADMIN` `filters` (`cust74`) | `uid=162` | `200`, distinct options | `plants:["Mumbai Plant"]`, status lists returned | **PASS** |
| `CUSTOMER_ADMIN` `unmatched` (`cust74`) | `uid=162` | `200`, unmatched rows | Returned unmatched routing (`PRD003`, etc.) & sales rows | **PASS** |
| `CUSTOMER_ADMIN` `details` missing code | `uid=162` | `404 NOT_FOUND` | `{"success":false,"error_code":"NOT_FOUND"}` | **PASS** |
| Missing `active_customer_id` | `uid=162`, no `cid` | `400 NO_ACTIVE_CUSTOMER` (no `cid=1` fallback) | `{"success":false,"error_code":"NO_ACTIVE_CUSTOMER"}` | **PASS** |
| `customer_id=1` override attempt | `uid=162`, active `74` | `403 TENANT_ISOLATION_VIOLATION` | `{"success":false,"error_code":"TENANT_ISOLATION_VIOLATION"}` | **PASS** |
| Cross-tenant DB access | `uid=2`, active `74` | `403 TENANT_ISOLATION_VIOLATION` | `{"success":false,"error_code":"TENANT_ISOLATION_VIOLATION"}` | **PASS** |
| Non-GET write attempt (`POST`) | `uid=162` | `405 METHOD_NOT_ALLOWED` | `{"success":false,"error_code":"METHOD_NOT_ALLOWED"}` | **PASS** |
| Unauthorized `CUSTOMER_MANAGER` (after fix) | `uid=3` (`CUSTOMER_MANAGER`) | `403 FORBIDDEN` | `{"success":false,"error_code":"FORBIDDEN"}` | **PASS** |
| Unauthorized `CMA_USER` (after fix) | `uid=140` (`CMA_USER`) | `403 FORBIDDEN` | `{"success":false,"error_code":"FORBIDDEN"}` | **PASS** |
| `PLATFORM_ADMIN` not granted in `role_menu` | `uid=1` (`PLATFORM_ADMIN`) | `403 FORBIDDEN` | `{"success":false,"error_code":"FORBIDDEN"}` | **PASS** |
| SQL CTE anti-inflation test (rolled back) | `cust001` synthetic tx | 5 ops × 10 sales = **1 row** | 1 row (`op_cnt=5`, `tot_hrs=3.0`, `inv_cnt=10`, `tot_qty=100`, `cust_cnt=2`), rolled back (`0/0/0`) | **PASS** |
| No `cpartno` fallback & `NULL` unit handling | `cust001` synthetic tx | Unmatched & `tot_hrs=NULL` | Verified & rolled back | **PASS** |
| PHP/JS syntax lint | All 5 PHP + 1 JS file | 0 errors | 0 errors (`JS_SYNTAX_OK`) | **PASS** |

### Failed Backend Test Found & Fixed

- **Issue:** On the initial RBAC matrix run, `CUSTOMER_MANAGER` (`uid=3`) and `CMA_USER` (`uid=140`) received `success:true` instead of `403 FORBIDDEN`.
- **Root Cause:** `userHasPermission('VIEW', 'STANDARD_COST_DATA')` and `userHasMenuAccess('STANDARD_COST_DATA')` in `config/auth.php` matched the existing `STANDARD_COST` menu (`menu_id=20`) via substring/normalized matching.
- **Fix Applied:** Replaced those calls in [standard_cost_data_api.php](file:///c:/xampp/htdocs/cost-360/api/standard_cost_data_api.php), [standard-cost-data.php](file:///c:/xampp/htdocs/cost-360/standard-cost-data.php), and [standard_cost_data_view.php](file:///c:/xampp/htdocs/cost-360/views/standard_cost_data_view.php) with an exact SQL check against `public.role_menu` + `public.menus` (`UPPER(TRIM(m.menu_code)) = 'STANDARD_COST_DATA'`).
- **Retest Result:** `CUSTOMER_MANAGER` (`uid=3`), `CMA_USER` (`uid=140`), and `PLATFORM_ADMIN` (`uid=1`) all now return `{"success":false,"error_code":"FORBIDDEN"}`, while `CMA_ADMIN`, `CUSTOMER_ADMIN`, and `AUDITOR` continue returning `success:true`.

---

## 9. Browser Tests — NOT EXECUTED

Automated browser verification and screenshots **could not be executed** because Chrome remote debugging was unavailable:

`Could not connect to Chrome. Check if Chrome is running and remote debugging is enabled by going to chrome://inspect/#remote-debugging. Cause: Could not find DevToolsActivePort for chrome at C:\Users\shrut\AppData\Local\Google\Chrome\User Data\DevToolsActivePort`

**No frontend/browser test below is marked as passed.**

### Manual Browser Testing Instructions

1. **URL:** `http://localhost/cost-360/costing/standard-cost-data/`
2. **Test Accounts:**
   - `CUSTOMER_ADMIN`: `milind@galaxy.com` (Customer `74` — has 6 unmatched routing rows, 5 unmatched sales rows, 0 product master rows).
   - `CMA_ADMIN`: `aarav.cma@cost360.com` (Customer `1` — empty state).
   - `AUDITOR`: `sneha.auditor@cost360.com` (read-only access).
   - Unauthorized: `CUSTOMER_MANAGER` (`meera.management@cost360.com`) / `CMA_USER` (`rahul.test`) — confirm `403 Access Denied`.
3. **Steps & Expected Results:**
   - Open the page → confirm title `Standard Cost Data`, breadcrumb `Home › Costing › Standard Cost Data`, no 404s or console errors in DevTools.
   - Check 4 KPI cards match API values (`Total Products: 0`, `Unmatched Records` badge: `11` for `cust74`).
   - Test Global Search, individual filters, `Clear Filters`, pagination, sorting, and `Refresh`.
   - Click the **Unmatched Records** tab → confirm 6 routing rows and 5 sales rows appear for `cust74` with `Missing Product Master` / `Missing Product Code` badges.
   - On a customer with matching Product Master rows, click a row → confirm **Product Details drawer** shows Sections A (Product), B (Routing Ops), and C (Sales Invoices).
   - Check `Sales Master`, `Product Master`, `Routing Master`, and `Upload Centre` still load with no 404s.
4. **Screenshots to Capture:** Main page + KPIs, filters & table empty state, Unmatched Records tab, Product Details drawer (once products exist), and 403 Access Denied screen for an unauthorized role.

---

## 10. Synthetic Data Cleanup Confirmation

All synthetic test inserts into `cost360_customer_cust001` were executed inside a PostgreSQL transaction and **rolled back** in `finally`. Verified counts after test:
- `product_master`: `0` (unchanged)
- `routing`: `0` (unchanged)
- `sales`: `0` (unchanged)

---

## 12. Page Accessibility Investigation & Fix

### Root Cause
Parent menu **`COSTING` (`menu_id = 16`)** in `public.menus` had **`status = 'Inactive'`**. Even though `STANDARD_COST_DATA` (`menu_id = 62`) was `Active` and correctly mapped in `public.role_menu`, `getUserAuthorizedMenus()` filtered out the `Inactive` parent menu (`hasCOSTING = N`, `hasSCD = Y`), making **Standard Cost Data** completely hidden in the sidebar for every role.

Additionally, the Apache logs showed the active browser session switched from `admin@cost360.com` (`PLATFORM_ADMIN`, correctly denied by RBAC) to `milind@galaxy.com` (`CUSTOMER_ADMIN`, allowed).

### Exact Fix Applied
- Activated parent menu `menu_id = 16` (`COSTING`) in the central platform DB (`cost360-neon-local`):
  `UPDATE public.menus SET status = 'Active', updated_at = CURRENT_TIMESTAMP WHERE menu_id = 16;`
- Updated [019_standard_cost_data_menu_navigation.sql](file:///c:/xampp/htdocs/cost-360/database/migrations/019_standard_cost_data_menu_navigation.sql) to include this idempotent `UPDATE` so future deployments keep `COSTING` active.
- No duplicate menu entries created; no Product/Routing/Sales Master schemas or security checks changed.

### Verified Sidebar Visibility (`getUserAuthorizedMenus()`)
| Role | Test User | `COSTING` (`menu_id=16`) | `STANDARD_COST_DATA` (`menu_id=62`) |
|---|---|---|---|
| `CMA_ADMIN` | `uid=2` (`aarav.cma@cost360.com`) | **Visible** | **Visible** |
| `CUSTOMER_ADMIN` | `uid=162` (`milind@galaxy.com`) | **Visible** | **Visible** |
| `AUDITOR` | `uid=5` (`sneha.auditor@cost360.com`) | **Visible** | **Visible (Read-only)** |
| `PLATFORM_ADMIN` | `uid=1` (`admin@cost360.com`) | Visible | **Hidden (Not granted)** |
| `CUSTOMER_MANAGER` | `uid=3` (`meera.management@cost360.com`) | Visible | **Hidden (Not granted)** |
| `CMA_USER` | `uid=140` (`rahul.test`) | Visible | **Hidden (Not granted)** |

### Direct URLs
- `http://localhost/cost-360/costing/standard-cost-data/` (rewritten via `.htaccess` → `standard-cost-data.php`, with `$baseUrlPrefix = '../../'`)
- `http://localhost/cost-360/standard-cost-data.php`

### Remaining Issues
- Non-fatal PHP notices observed in Apache logs when `active_company_id = 'ALL'` is passed to existing division/plant/warehouse helpers (`invalid input syntax for type bigint: "ALL"`). Separate pre-existing helper behavior; not changed in this fix.
- Automated browser screenshot check remains unavailable (Chrome remote debugging disabled). Please refresh your browser while logged in as `milind@galaxy.com` (`CUSTOMER_ADMIN`) or `aarav.cma@cost360.com` (`CMA_ADMIN`).
- Full final functional, SQL aggregation, HTTP method, RBAC, isolation, and regression test suite results are documented in [standard_cost_data_testing_report.md](file:///c:/xampp/htdocs/cost-360/standard_cost_data_testing_report.md) (`PASS=16/16` SQL/edge-case tests, `PASS=10/10` API/method/auth tests, `PASS=6/6` RBAC roles, `PASS=3/3` isolation tests, `PASS=13/13` PHP/JS lint checks; automated browser UI marked `NOT EXECUTED`).

