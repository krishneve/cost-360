# Cost360 – Standard Cost Data Final Testing Report

**Module:** Standard Cost Data (`public.product_master.product_code` = `public.routing.product_code` = `public.sales.fg_code`)
**Target Environment:** `c:\xampp\htdocs\cost-360` · PostgreSQL (Neon) · PHP 8.2

---

## 1. Executive Test Summary

| Category | Passed | Failed | Not Executed | Notes |
|---|---:|---:|---:|---|
| SQL Aggregation & Edge Cases (`cust001`, rolled back) | 16 | 0 | 0 | Zero Cartesian inflation; 6-decimal precision preserved |
| HTTP Methods & Auth Guards | 5 | 0 | 0 | `POST/PUT/PATCH/DELETE` → `405`, unauth → `401` |
| RBAC Matrix (6 roles) | 6 | 0 | 0 | Exact `menu_code = 'STANDARD_COST_DATA'` check (after fix) |
| Tenant Isolation | 3 | 0 | 0 | No `cid=1` fallback; override & cross-tenant → `403` |
| Sidebar Visibility (`getUserAuthorizedMenus`) | 6 | 0 | 0 | Fixed by activating parent `COSTING` (`menu_id=16`) |
| PHP Lint & JS Syntax Regression | 13 | 0 | 0 | 10 PHP files + 3 JS files clean |
| Automated Live Browser UI Tests | 0 | 0 | All | Chrome remote debugging unavailable (`DevToolsActivePort` not found) |

---

## 2. Detailed Test Case Results

### A. SQL Aggregation, Matching & Edge Cases (`cust001` — Rolled-Back Transaction)

| ID | Description | Expected | Actual | Status |
|---|---|---|---|---|
| `AGG-01` | Exact 1 consolidated row per Product Code (6 products) | 6 rows | 6 rows (`605.2ms`) | **PASS** |
| `AGG-02` | `TEST001` no Cartesian inflation (5 ops × 10 inv) | `ops=5, inv=10` | `ops=5, inv=10` | **PASS** |
| `AGG-03` | `TEST001` exact routing hours (`Seconds` + `Minutes` + `Hours`) | `3.0000000000` | `3.0000000000` | **PASS** |
| `AGG-04` | `TEST001` multi-plant display | `Mumbai Plant, Pune Plant` | `Mumbai Plant, Pune Plant` | **PASS** |
| `AGG-05` | `TEST001` total sales qty & customer count | `qty=150, cust=3` | `qty=150.000000, cust=3` | **PASS** |
| `AGG-06` | `TEST001` weighted avg rate (6-decimal precision) | `167.144033` | `167.144033` | **PASS** |
| `AGG-07` | `TEST001` latest invoice date | `2026-02-05` | `2026-02-05` | **PASS** |
| `PM-01` | Leading zero code (`00987`) & zero weight (`0.0000`) preserved | `00987, wt=0.0000` | `00987, wt=0.0000` | **PASS** |
| `RT-01` | Special chars/long name + `NULL` `op_time` flagged incomplete | `Incomplete Routing Data, hrs=NULL` | `Incomplete Routing Data, hrs=NULL` | **PASS** |
| `RT-02` | `NO-SALES`: 1 valid + 1 `NULL` unit; no `cpartno` fallback | `Incomplete, hrs=0.5, No Sales` | `Incomplete Routing Data, hrs=0.5000000000, sales=No Sales` | **PASS** |
| `SL-01` | `NO-ROUTING` keeps product visible with sales | `No Routing, inv=1` | `No Routing, inv=1` | **PASS** |
| `INT-01` | `NO-BOTH` stays visible without `NULL`→`0` coercion | `No Routing, No Sales, qty=NULL` | `No Routing, No Sales, qty=NULL` | **PASS** |
| `FLT-01` | Sales date filter (Feb 2026) does not drop Product Master rows | `6 rows, TEST001 inv=5 qty=100` | `6 rows, inv=5 qty=100.000000` | **PASS** |
| `UNM-01` | Unmatched Routing classifies Missing PM / Missing PC / Whitespace-Case | `total=4 (1/1/2)` | `total=4 {"Missing Product Code":1,"Potential Whitespace/Case Mismatch":2,"Missing Product Master":1}` | **PASS** |
| `UNM-02` | Unmatched Sales classifies Missing PM / Missing PC / Whitespace-Case | `total=3 (1/1/1)` | `total=3 {"Missing Product Master":1,"Missing Product Code":1,"Potential Whitespace/Case Mismatch":1}` | **PASS** |
| `CLN-01` | Synthetic data rolled back completely | `0/0/0` | `0/0/0` | **PASS** |

### B. API HTTP Method, Auth & Endpoint Matrix

| ID | Description | Expected | Actual | Status |
|---|---|---|---|---|
| `API-01` | `GET action=summary` (`cust74`, `uid=162`) | `200`, `success:true` | `unmatched_routing_count:6, unmatched_sales_count:5` | **PASS** |
| `API-02` | `GET action=list` (`cust74`, `uid=162`) | `200`, `records:[]` | `records:[], total_records:0` | **PASS** |
| `API-03` | `GET action=filters` (`cust74`, `uid=162`) | `200`, filter options | `plants:["Mumbai Plant"]` + status lists | **PASS** |
| `API-04` | `GET action=unmatched` (`cust74`, `uid=162`) | `200`, unmatched rows | Returned unmatched routing & sales rows | **PASS** |
| `API-05` | `GET action=details` missing code | `404 NOT_FOUND` | `{"success":false,"error_code":"NOT_FOUND"}` | **PASS** |
| `API-06` | `POST` request rejected (read-only) | `405 METHOD_NOT_ALLOWED` | `{"success":false,"error_code":"METHOD_NOT_ALLOWED"}` | **PASS** |
| `API-07` | `PUT` request rejected (read-only) | `405 METHOD_NOT_ALLOWED` | `{"success":false,"error_code":"METHOD_NOT_ALLOWED"}` | **PASS** |
| `API-08` | `PATCH` request rejected (read-only) | `405 METHOD_NOT_ALLOWED` | `{"success":false,"error_code":"METHOD_NOT_ALLOWED"}` | **PASS** |
| `API-09` | `DELETE` request rejected (read-only) | `405 METHOD_NOT_ALLOWED` | `{"success":false,"error_code":"METHOD_NOT_ALLOWED"}` | **PASS** |
| `API-10` | Unauthenticated request (`uid=0`) | `401 UNAUTHENTICATED` | `{"success":false,"error_code":"UNAUTHENTICATED"}` | **PASS** |

### C. RBAC & Sidebar Visibility Matrix (Exact `menu_code = 'STANDARD_COST_DATA'`)

| ID | Role / Test User | API Result | Sidebar (`COSTING` / `SCD`) | Status |
|---|---|---|---|---|
| `RBAC-01` | `CMA_ADMIN` (`uid=2`, `aarav.cma@cost360.com`) | `200 success:true` | `Y` / `Y` | **PASS** |
| `RBAC-02` | `CUSTOMER_ADMIN` (`uid=162`, `milind@galaxy.com`) | `200 success:true` | `Y` / `Y` | **PASS** |
| `RBAC-03` | `AUDITOR` (`uid=5`, `sneha.auditor@cost360.com`) | `200 success:true` (read-only) | `Y` / `Y` | **PASS** |
| `RBAC-04` | `CUSTOMER_MANAGER` (`uid=3`, `meera.management@cost360.com`) | `403 FORBIDDEN` | `Y` / `N` | **PASS** *(fixed)* |
| `RBAC-05` | `CMA_USER` (`uid=140`, `rahul.test`) | `403 FORBIDDEN` | `Y` / `N` | **PASS** *(fixed)* |
| `RBAC-06` | `PLATFORM_ADMIN` (`uid=1`, `admin@cost360.com`) | `403 FORBIDDEN` | `Y` / `N` | **PASS** |

### D. Tenant Isolation

| ID | Description | Expected | Actual | Status |
|---|---|---|---|---|
| `ISO-01` | Missing `active_customer_id` (no `cid=1` fallback) | `400 NO_ACTIVE_CUSTOMER` | `NO_ACTIVE_CUSTOMER` | **PASS** |
| `ISO-02` | Client `customer_id=1` override while active is `74` | `403 TENANT_ISOLATION_VIOLATION` | `TENANT_ISOLATION_VIOLATION` | **PASS** |
| `ISO-03` | Cross-tenant `uid=2` attempting `active_customer_id=74` | `403 TENANT_ISOLATION_VIOLATION` | `TENANT_ISOLATION_VIOLATION` | **PASS** |

### E. Regression Syntax Checks

- **PHP lint (`php -l`):** Zero errors across `api/standard_cost_data_api.php`, `standard-cost-data.php`, `views/standard_cost_data_view.php`, `api/product_master_api.php`, `api/routing_api.php`, `api/sales_master_api.php`, `api/upload_api.php`, `config/upload_centre.php`, `dashboard.php`, `config/auth.php`.
- **JS syntax (`node --check`):** Zero errors across `assets/js/standard_cost_data.js`, `assets/js/sales_master.js`, `assets/js/product_master.js`.

### F. Browser UI Tests — **NOT EXECUTED**

Automated live browser UI testing (visual layout, horizontal scroll, header/breadcrumb clicks, drawer interactions, console/network inspection, screenshots) was **NOT EXECUTED** because Chrome remote debugging was unavailable (`DevToolsActivePort` not found).

---

## 3. Defects Found & Fixed During Earlier Testing

1. **RBAC Substring Match Defect (FIXED):** `userHasPermission()` / `userHasMenuAccess()` matched `STANDARD_COST` (`menu_id=20`) when checking `STANDARD_COST_DATA` (`menu_id=62`), letting `CUSTOMER_MANAGER` and `CMA_USER` in. Fixed via exact SQL match (`UPPER(TRIM(m.menu_code)) = 'STANDARD_COST_DATA'`) in `api/standard_cost_data_api.php`, `standard-cost-data.php`, and `views/standard_cost_data_view.php`.
2. **Hidden Sidebar Parent Menu (FIXED):** Parent menu `COSTING` (`menu_id=16`) had `status = 'Inactive'`, hiding `Standard Cost Data` from every user's sidebar. Activated `menu_id=16` in `cost360-neon-local` and added the idempotent `UPDATE` to `database/migrations/019_standard_cost_data_menu_navigation.sql`.
3. **Wrong Menu Link Clicked (CLARIFIED):** `/costing/standard-cost` (`menu_id=20`, `"Standard Cost"`) is an old unimplemented placeholder (404). The implemented page is **`/costing/standard-cost-data/`** (`menu_id=62`, `"Standard Cost Data"`).

*(No new defects were discovered in this test run.)*

---

## 4. Synthetic Data Cleanup Confirmation

All 6 synthetic `product_master` rows, 13 synthetic `routing` rows, and 16 synthetic `sales` rows in `cost360_customer_cust001` were executed inside a PostgreSQL transaction and **rolled back** in `finally`. Post-test counts verified: **`product_master = 0`, `routing = 0`, `sales = 0`**.

---

## 5. Remaining Limitations

- Automated browser verification & screenshots remain **NOT EXECUTED** (Chrome remote debugging disabled). Please verify `http://localhost/cost-360/costing/standard-cost-data/` manually in Chrome as `milind@galaxy.com` (`CUSTOMER_ADMIN`) or `aarav.cma@cost360.com` (`CMA_ADMIN`).
- Missing `routing` table path (`cust002`) is implemented via `information_schema.tables` guard; not exercised via an authenticated `cust002`-owned session in this run.
- Legacy placeholder menu `menu_id=20` (`Standard Cost`, `/costing/standard-cost`) still returns 404 if clicked.
- No costing calculations were implemented (out of scope for this phase).
