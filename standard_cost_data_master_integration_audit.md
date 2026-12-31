# Cost360 – Standard Cost Data | Master Integration Audit Report

> **Scope:** Read-only architecture and database inspection. No database schemas, migrations, APIs, UI files, Upload Centre configs, or customer records were modified.

---

## 1. Executive Summary

All three target masters (**Product Master**, **Routing Master**, and **Sales Master**) already exist in the Cost360 codebase and follow the **customer-specific PostgreSQL database** architecture.

However, **live cross-master integration is currently blocked by three verified gaps**:

1. **Inconsistent Identifiers Across Masters:** There is no single enforced foreign key or canonical key connecting the three tables. `product_master` uses `product_code` (UNIQUE) and `part_no`; `routing` uses `product_code`, `item_no`, and `item_code`; `sales` uses `fg_code` and `cpartno`.
2. **Zero Verified Live Matches:** Across the four inspected customer databases (`cust001`, `cust002`, `cust_57`, `cust74`), `product_master` currently has **0 rows**, and in `cust74` (the only DB with both `routing` and `sales` rows) the values do **not** overlap (`PRD001` / `FG10001` / `ITM0001` / `0B080002` in `routing` vs `90020222` / `DBMPS463SD` and `90020224` / `DBPPS332SD` in `sales`).
3. **Asymmetric Org/Period Scoping & Simplified Routing Schema:** `routing` carries `company_code`, `division_code`, `location_code`, and `plant_name` (but no `period_id`, `work_center_code`, `machine_code`, or separate `labour_hrs`/`machine_hrs` after Migration `012`). `sales` and `product_master` have **no** org-scope columns (`company_code`, `division_code`, `location_code`) or `period_id`.

**Recommendation:** Build the future **Standard Cost Data** page on top of a **dedicated read-only API aggregation layer** inside the active customer's PostgreSQL database using `LEFT JOIN` / pre-aggregated subqueries (grouped by a confirmed canonical key) — do **not** create duplicate tables or materialize copies of master data.

---

## 2. Existing Product Master Analysis

- **Table:** `public.product_master` (customer-specific DB; provisioned by `016_customer_product_master_table.sql`)
- **API:** [product_master_api.php](file:///c:/xampp/htdocs/cost-360/api/product_master_api.php) (supports `list`, `get`, `filters`, `create`, `update`; rejects `DELETE` with `405`)
- **Frontend:** [product-master.php](file:///c:/xampp/htdocs/cost-360/product-master.php), [product_master_view.php](file:///c:/xampp/htdocs/cost-360/views/product_master_view.php), [product_master.js](file:///c:/xampp/htdocs/cost-360/assets/js/product_master.js)
- **Live Column Schema (14 columns, verified in `cost360_customer_cust001`):**

| Column | Data Type | Nullable | Notes |
|---|---|---|---|
| `id` | `BIGINT` (PK) | NO | Primary key (`BIGSERIAL`) |
| `product_code` | `VARCHAR(100)` | NO | **UNIQUE** per customer DB |
| `product_name` | `TEXT` | YES | Product description/name |
| `part_no` | `VARCHAR(100)` | YES | Optional; non-unique index `idx_product_master_part_no` |
| `uom` | `VARCHAR(30)` | YES | Unit of measure |
| `grade` | `VARCHAR(50)` | YES | Material/product grade |
| `net_weight_kg` | `NUMERIC(12,4)` | YES | Mapped to "Weight (Net Wt)" |
| `pour_weight_kg` | `NUMERIC(12,4)` | YES | Pour weight |
| `scrap_weight` | `NUMERIC(12,4)` | YES | Independent input (no auto-calc) |
| `std_yield_pct` | `NUMERIC(8,2)` | YES | Standard yield % (no auto-calc) |
| `created_by` | `BIGINT` | YES | Audit |
| `created_at` | `TIMESTAMPTZ` | YES | Audit |
| `updated_by` | `BIGINT` | YES | Audit |
| `updated_at` | `TIMESTAMPTZ` | YES | Audit |

- **Live Row Counts:** `0` rows in `cust001`, `cust002`, `cust_57`, and `cust74`.
- **Missing vs Requirements:** No `fg_code` column (unless `product_code` is designated as FG Code), no `company_code`/`division_code`/`location_code`, no `period_id`/`period_code`, and no soft-delete/status column.

---

## 3. Existing Routing Master Analysis

- **Status:** **EXISTS** in the application and customer DBs (not present yet in `cost360_customer_cust002`).
- **Table:** `public.routing` (customer-specific DB; migrations `010_routing_master_schema.sql`, `012_routing_master_simplify_schema.sql`, `015_routing_optime_units.sql`)
- **API:** [routing_api.php](file:///c:/xampp/htdocs/cost-360/api/routing_api.php) (`options`, `list`, `get`, `create`, `update`, `update_single`, `delete`, `import_preview`, `import_commit`, `export_excel`, `download_template`)
- **Backend/Frontend:** [routing_master.php](file:///c:/xampp/htdocs/cost-360/config/routing_master.php), [routing-master.php](file:///c:/xampp/htdocs/cost-360/routing-master.php), [routing_master_view.php](file:///c:/xampp/htdocs/cost-360/views/routing_master_view.php), [routing_master.js](file:///c:/xampp/htdocs/cost-360/assets/js/routing_master.js)
- **Live Column Schema (18 columns, verified in `cost360_customer_cust001`):**

| Column | Data Type | Nullable | Notes |
|---|---|---|---|
| `id` | `BIGINT` (PK) | NO | Primary key |
| `company_code` | `VARCHAR(100)` | YES | Org scope |
| `division_code` | `VARCHAR(100)` | YES | Org scope |
| `location_code` | `VARCHAR(100)` | YES | Plant/location scope |
| `product_code` | `VARCHAR(100)` | YES | Nullable; indexed |
| `item_no` | `VARCHAR(100)` | YES | Indexed (used for FG ref in `cust74`, e.g. `FG10001`) |
| `item_code` | `VARCHAR(100)` | YES | Indexed (e.g. `ITM0001`, `0B080002`) |
| `item_desc` | `TEXT` | YES | Item description |
| `op_no` | `INTEGER` | YES | Operation sequence number (`10`, `20`, etc.) |
| `op_name` | `VARCHAR(255)` | YES | Operation name (`BLANKING`, `CUTTING`, `BENDING`) |
| `op_time` | `NUMERIC(12,4)` | YES | Raw operation time |
| `op_time_unit` | `VARCHAR(20)` | YES | Added by Migration `015`: `Seconds` / `Minutes` / `Hours` (or `NULL` for legacy rows) |
| `op_time_hours` | `NUMERIC(18,10)` | YES | Normalized hours (added by Migration `015`) |
| `plant_name` | `VARCHAR(255)` | YES | Human-readable plant name |
| `created_at` | `TIMESTAMPTZ` | YES | Audit |
| `created_by` | `BIGINT` | YES | Audit |
| `modified_at` | `TIMESTAMPTZ` | YES | Audit |
| `modified_by` | `BIGINT` | YES | Audit |

- **Removed Columns (Migration `012`):** `customer_code`, `cc_code`, `cost_center_code`, `work_center_code`, `machine_code`, `std_machine_hrs`, `std_labour_hrs`, `std_machine_hr_rate`, `std_labour_rate`, `std_conversion_cost`, `operation_seq`, `setup_time_mins`, `run_time_mins`, `status`, `period_id`, `period_code`.
- **Stale Upload Centre Reference:** [upload_centre.php](file:///c:/xampp/htdocs/cost-360/config/upload_centre.php#L511) still lists `'business_key' => ['product_code', 'cc_code', 'machine_code']` for `routing` even though `cc_code` and `machine_code` were dropped.
- **Live Row Counts & Samples:**
  - `cust001`: `0` rows
  - `cust002`: table `NOT PRESENT`
  - `cust_57`: `110` rows (duplicate rows with `product_code = "FG-01"`, `item_code = NULL`, `item_no = NULL`, `op_no = 1`, `op_name = NULL`, `op_time = NULL`)
  - `cust74`: `6` rows (e.g. `id=1`: `product_code = NULL`, `item_no = "FG10001"`, `item_code = "0B080002"`, `op_no = 10`, `op_name = "BLANKING"`, `op_time = 10.0000`, `op_time_unit = NULL`, `op_time_hours = NULL`; `id=2,3`: `product_code = "PRD001"`, `item_no = "FG10001"`, `item_code = "ITM0001"`, `op_no = 10/20`, `CUTTING`/`BENDING`, `op_time = 8/12`).
- **Missing vs Requirements:** No `routing_code`, no `work_center_code`, no `machine_code`, no separate `std_labour_hrs` vs `std_machine_hrs` (only `op_time`, `op_time_unit`, `op_time_hours`), and legacy rows have `op_time_unit = NULL` / `op_time_hours = NULL`.

---

## 4. Existing Sales Master Analysis

- **Table:** `public.sales` (customer-specific DB; migrations `013_customer_sales_table.sql`, `018_sales_numeric_precision_enhancement.sql`)
- **API:** [sales_master_api.php](file:///c:/xampp/htdocs/cost-360/api/sales_master_api.php) (read-only `GET`: `list`, `summary`, `sales_types`)
- **Frontend:** [sales-master.php](file:///c:/xampp/htdocs/cost-360/sales-master.php), [sales_master_view.php](file:///c:/xampp/htdocs/cost-360/views/sales_master_view.php), [sales_master.js](file:///c:/xampp/htdocs/cost-360/assets/js/sales_master.js)
- **Upload Centre:** `10_SALES` in [upload_centre.php](file:///c:/xampp/htdocs/cost-360/config/upload_centre.php) maps all 24 columns (`fgcode` → `fg_code`, `cpartno` → `cpartno`); no deduplication on `inv_no`.
- **Live Column Schema (29 columns: `sales_id` PK + 24 business + 4 audit, verified in `cost360_customer_cust001`):**
  - Identifiers: `fg_code` (`VARCHAR(100)`), `cpartno` (`VARCHAR(100)`), `iname` (`TEXT`), `hscode` (`VARCHAR(30)`)
  - Invoice/Party: `inv_no` (`VARCHAR(100)`), `inv_dt` (`DATE`), `customer` (`VARCHAR(255)`), `gst_no` (`VARCHAR(30)`), `staten` (`VARCHAR(100)`), `sales_type` (`VARCHAR(50)`)
  - Qty/Rate/Amounts (`NUMERIC(20,6)`): `iqtyout`, `irate`, `disc`, `invoice_amt`, `iamount`, `tool_cost`, `cgst_amt`, `sgst_amt`, `igst_amt`, `transport_cost`
  - Unit: `unit` (`VARCHAR(30)`)
  - Tax Rates (`NUMERIC(12,6)`): `cgst_rt`, `sgst_rate`, `igst_rt`
  - Audit: `created_at`, `created_by`, `updated_at`, `updated_by`
- **Live Row Counts & Samples:**
  - `cust001`, `cust002`, `cust_57`: `0` rows
  - `cust74`: `5` rows, including:
    - `sales_id=1`: `inv_no="30001"`, `inv_dt="2025-04-01"`, `customer="tata"`, `fg_code="90020222"`, `cpartno="DBMPS463SD"`, `iqtyout=92`, `irate=2136.1655`, `iamount=196527.23`, `invoice_amt=231902.13`
    - `sales_id=2`: `inv_no="30002"`, `inv_dt="2025-04-02"`, `customer="tata"`, `fg_code="90020224"`, `cpartno="DBPPS332SD"`, `iqtyout=25`, `irate=797.2935`, `iamount=19932.34`, `invoice_amt=23520.16`
    - `sales_id=3`: all business columns `NULL` except `sales_type="domestic"`
- **Missing vs Requirements:** No `product_code` column (only `fg_code` and `cpartno`), no `company_code`/`division_code`/`location_code`, no `period_id`/`period_code` (only `inv_dt`).

---

## 5. Database Schema Comparison

| Aspect | `public.product_master` | `public.routing` | `public.sales` |
|---|---|---|---|
| Database Location | Customer DB | Customer DB | Customer DB |
| Total Columns | 14 | 18 | 29 |
| Primary Key | `id` (`BIGINT`) | `id` (`BIGINT`) | `sales_id` (`BIGINT`) |
| Unique Business Key | `product_code` | None | None |
| Org Scope Columns | None | `company_code`, `division_code`, `location_code`, `plant_name` | None |
| Period Columns | None | None | None (`inv_dt` only) |
| Primary Product Ref | `product_code` | `product_code`, `item_no`, `item_code` | `fg_code` |
| Part Number Ref | `part_no` | None | `cpartno` |
| Foreign Keys | None | None | None |

---

## 6. Common Identifier Analysis

| Master | Identifier Column | Example Data (Live DB) | Potential Relationship |
|---|---|---|---|
| Product Master | `product_code` (`UNIQUE`) | *(0 rows in inspected DBs)* | Best candidate master key (`1` side) if standardized with `fg_code` |
| Product Master | `part_no` | *(0 rows in inspected DBs)* | Potential secondary match to `sales.cpartno` |
| Routing Master | `product_code` | `PRD001` (`cust74`), `FG-01` (`cust_57`), `NULL` (`cust74 id=1`) | `N:1` to `product_master.product_code` (many operations per product) |
| Routing Master | `item_no` | `FG10001` (`cust74`) | Potential match to `fg_code` / `product_code` (ambiguous!) |
| Routing Master | `item_code` | `0B080002`, `ITM0001` (`cust74`), `NULL` (`cust_57`) | Component/item identifier; not unique per FG |
| Sales Master | `fg_code` | `90020222`, `90020224` (`cust74`), `NULL` (`sales_id=3`) | Best candidate link to `product_master.product_code` (`N:1` many sales lines per FG) |
| Sales Master | `cpartno` | `DBMPS463SD`, `DBPPS332SD` (`cust74`) | Potential match to `product_master.part_no` (not unique; may vary per customer) |
| Sales Master | `iname` | `P&S 63A 5PIN 4MOD SD IP30 - METAL CLAD` | Unsuitable as join key (free text, inconsistent punctuation/spacing) |

### Data Quality Issues Observed

- **Exact Matches Across Masters:** **0** in inspected customer DBs (no `product_master` rows; `routing` and `sales` codes in `cust74` use completely different code formats).
- **Missing Identifiers:** `routing.product_code` is `NULL` on `cust74 id=1`; `routing.item_no` and `routing.item_code` are `NULL` on `cust_57` rows; `sales.fg_code` and `sales.cpartno` are `NULL` on `cust74 sales_id=3`.
- **Duplicates:** `cust_57.routing` has 110 rows sharing `product_code = "FG-01"`; `cust74.routing` has multiple operations (`op_no` 10, 20) for `PRD001`.
- **Ambiguity:** `routing` has **three** code columns (`product_code`, `item_no`, `item_code`), and live data in `cust74` puts `FG10001` in `item_no` while putting `PRD001` in `product_code`.

---

## 7. Data Relationship Analysis

- **Product Master → Routing Master:** **One-to-Many (`1:N`)** — one product can have multiple sequential operations (`op_no = 10, 20, ...`) and potentially multiple plants (`location_code`).
- **Product Master → Sales Master:** **One-to-Many (`1:N`)** — one product (`fg_code`) can appear across many invoices, customers, and dates (`inv_dt`).
- **Direct Naive Join Risk:** Joining `product_master JOIN routing JOIN sales` directly without pre-aggregation would create a **Cartesian product** (e.g., 4 operations × 50 sales lines = 200 inflated rows per product, double-counting both hours and sales amounts!).

**Required Pattern:** Always **pre-aggregate** `routing` (e.g., `COUNT(*)` ops, `SUM(op_time_hours)`) and `sales` (e.g., `SUM(iqtyout)`, `AVG(irate)`, `SUM(iamount)`, `SUM(invoice_amt)`) **independently by product key** before joining to `product_master`.

---

## 8. Proposed Consolidated Table Structure (Conceptual)

| Category | Source Master | Recommended Field(s) | Source DB Column(s) |
|---|---|---|---|
| **Product** | Product Master | Product Code (FG Code) | `product_code` |
| **Product** | Product Master | Product Name | `product_name` |
| **Product** | Product Master | Part Number | `part_no` |
| **Product** | Product Master | UOM | `uom` |
| **Product** | Product Master | Grade | `grade` |
| **Product** | Product Master | Net Weight / Pour Weight / Scrap Weight / Std Yield % | `net_weight_kg`, `pour_weight_kg`, `scrap_weight`, `std_yield_pct` |
| **Routing** | Routing Master | Plant / Location | `location_code`, `plant_name` |
| **Routing** | Routing Master | Operation Count | `COUNT(op_no)` |
| **Routing** | Routing Master | Total Operation Time (Hours) | `SUM(op_time_hours)` *(only when `op_time_unit` is set)* |
| **Routing** | Routing Master | Data Completeness Flag | e.g. `Legacy Unit Missing` if `op_time_unit IS NULL` |
| **Sales** | Sales Master | Customer Part Number | `cpartno` (aggregated/distinct list or primary) |
| **Sales** | Sales Master | Invoice Count | `COUNT(DISTINCT inv_no)` |
| **Sales** | Sales Master | Total Sales Quantity | `SUM(iqtyout)` |
| **Sales** | Sales Master | Weighted Avg Per Unit Rate | `SUM(iamount) / NULLIF(SUM(iqtyout), 0)` |
| **Sales** | Sales Master | Total Taxable / Basic Amount | `SUM(iamount)` |
| **Sales** | Sales Master | Total Invoice Amount | `SUM(invoice_amt)` |
| **Status** | System | Match Status | `Matched` / `Missing Routing` / `Missing Sales` / `Unmatched Code` |

> *Excluded from Phase 1:* Tax columns (`cgst_*`, `sgst_*`, `igst_*`), `disc`, `transport_cost`, `tool_cost`, `gst_no`, `staten` (available via drill-down to Sales Master if needed).

---

## 9. Recommended Integration Architecture

**Recommended Approach: Dedicated Read-Only API Aggregation Layer** (e.g. future `api/standard_cost_data_api.php`) using **pre-aggregated SQL CTEs + `FULL OUTER JOIN` / `LEFT JOIN`** executed directly against the active customer's dedicated PostgreSQL database.

Why this is preferred over a DB view or duplicate table:
- **Zero schema duplication:** Reuses `public.product_master`, `public.routing`, and `public.sales` directly — changes in any source master reflect immediately.
- **No Cartesian explosion:** Separate CTEs aggregate `routing` and `sales` before joining to `product_master`.
- **Safe against missing tables:** In customer DBs where `routing` is not yet provisioned (e.g., `cust002`), the API can check table existence gracefully instead of failing a static SQL view.
- **Supports optional filters:** Dynamically filters `sales` by `inv_dt` date range and `routing` by `location_code` / `company_code` before aggregation.
- **Strict isolation:** Enforces existing Cost360 auth, RBAC, and `getCustomerDbConnection()` tenant isolation.

---

## 10. Customer Database Isolation Considerations

- Keep `product_master`, `routing`, and `sales` inside each customer's dedicated database (`cust<ID>` / `cost360_customer_cust<ID>`).
- Never store operational Standard Cost Data rows in the central platform database (`cost360-neon-local`).
- Always resolve the active customer from server-side session (`$_SESSION['active_customer_id']`), validate with `userCanAccessCustomerDb()`, and verify `current_database()` is not the central/system DB.
- Works seamlessly in both `INDIVIDUAL` and `CONSOLIDATED` working contexts (in consolidated mode, aggregates across all plants in the customer DB).

---

## 11. Missing Fields & Data Dependencies

| Area | Gap Identified | Impact on Standard Costing |
|---|---|---|
| `routing` | Missing `routing_code`, `work_center_code`, `machine_code` | Cannot distinguish routing versions or allocate machine/work-center costs later |
| `routing` | Missing separate `std_labour_hrs` vs `std_machine_hrs` | Only combined `op_time` / `op_time_hours` exists today |
| `routing` | Legacy rows have `op_time_unit = NULL` and `op_time_hours = NULL` | Cannot safely sum hours for legacy rows without guessing a unit |
| `routing` / `upload_centre.php` | Upload Centre `business_key` still references dropped `cc_code`, `machine_code` | Needs cleanup before relying on Routing Upload Centre imports |
| `sales` | Missing `company_code`, `division_code`, `location_code`, `period_id` | Cannot filter sales strictly by plant or accounting period (only `inv_dt`) |
| `product_master` | Empty in inspected customer DBs (`0` rows); no `fg_code` alias column | Product Master needs real data population & confirmed key mapping |
| Cross-Master | No matching identifier values across live `cust74` data | Integration will show unmatched rows until real aligned master data is loaded |

---

## 12. Unresolved Business Decisions (Requires Your Approval)

1. **Primary integration key:** Should `product_master.product_code` map directly to `sales.fg_code` and `routing.product_code`, OR should `routing.item_no` / `routing.item_code` be used?
2. **Customer Part Number (`cpartno`):** Should `sales.cpartno` be used as a fallback match to `product_master.part_no` when `fg_code` is blank or mismatched?
3. **Multiple routing operations:** Confirm whether the consolidated table should display **1 summary row per product** (total ops + total `op_time_hours`, with drill-down to individual ops) or **1 row per operation**.
4. **Multiple sales records:** Confirm whether sales should be rolled up **per product** (total qty, weighted avg rate, total amount) or broken down **by product + customer / invoice / month**.
5. **Sales aggregation scope:** Product-wide, per customer, per period (derived from `inv_dt`), or per invoice?
6. **Missing routing display:** Show `No Routing` / `—` and keep the product visible (`LEFT JOIN`), or hide it?
7. **Products without sales:** Show with `0` / `—` sales (`LEFT JOIN`), or filterable via a toggle (`All` / `Matched Only` / `Missing Routing` / `Missing Sales`)?
8. **Current vs historical values:** Use live current master records, or introduce period/effective-date versioning?
9. **Source-of-truth reflection:** Confirm live read-through (always reflects latest edits to Product, Routing, and Sales Masters) vs snapshot freezing per period.
10. **Legacy `op_time` units:** How should existing `routing` rows with `op_time_unit IS NULL` be treated (excluded from `SUM(op_time_hours)` with a warning badge)?

---

## 13. Recommended Implementation Sequence

1. **Approve Business Decisions** (Section 12) — especially the canonical key mapping and aggregation grain.
2. **Data Alignment & Cleanup (if needed):** Populate aligned `product_master` records, confirm/backfill `op_time_unit` on legacy `routing` rows, and update `upload_centre.php`'s stale `routing` `business_key`.
3. **Backend API:** Build read-only `api/standard_cost_data_api.php` using separate pre-aggregated CTEs for `product_master`, `routing`, and `sales` with customer DB isolation, safe `EXISTS` checks, and match-status indicators.
4. **UI Page:** Build `standard-cost-data.php`, `views/standard_cost_data_view.php`, and `assets/js/standard_cost_data.js` with source badges, match-status filters, and row drill-down into Product / Routing operations / Sales lines.
5. **Subsequent Phase (Out of Scope Now):** Only after the consolidated data foundation is validated, introduce labour/machine/material rates, BOM roll-up, overhead allocation, and standard vs actual variance.
