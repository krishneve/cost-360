# Cost360 – Consolidated Reports Testing & Multi-Customer Data Accuracy Audit Report

> **Execution Mode:** Strictly read-only against all central and customer PostgreSQL databases. Zero financial records, approval statuses, locked periods, or schemas were modified.

---

## 1. Customer-wise Testing Summary (All 13 Customers Discovered)

| CID | Customer Name | Database | Companies | Plants | Key Non-Zero Tables | Result |
|---:|---|---|---:|---:|---|---|
| 1 | ABC Manufacturing Pvt Ltd | `cost360_customer_cust001` | 2 | 13 | `trial_balance=1` | **PASS** *(no approved costs yet)* |
| 2 | Precision Components India Ltd | `cost360_customer_cust002` | 1 | 1 | All 0 | **WARNING** *(empty DB)* |
| 3 | Omkar Auto Pvt Ltd | `cust3` | 1 | 1 | All 0 | **WARNING** *(empty DB)* |
| 4 | Shruti Chandwadkar | `cust_4` | 0 | 0 | All 0 | **WARNING** *(empty DB)* |
| 11 | Automated Tenant 1790682118 | `cust_11` | 1 | 0 | All 0 | **WARNING** *(empty DB)* |
| 52 | abc manufac | `cust52` | 1 | 0 | All 0 | **WARNING** *(empty DB)* |
| 55 | MadhurM | `cust_55` | 0 | 0 | All 0 | **WARNING** *(empty DB)* |
| 56 | Gauri chavan | `cust_56` | 0 | 0 | All 0 | **WARNING** *(empty DB)* |
| 57 | gauri | `cust_57` | 1 | 1 | `standard_cost=12`, `routing=110` | **WARNING** *(no assigned test user; SQL verified)* |
| 62 | Neumann | `cust62` | 1 | 1 | All 0 | **WARNING** *(empty DB)* |
| 66 | DB CUS TEST 1 | `cust66` | 0 | 0 | All 0 | **WARNING** *(empty DB)* |
| 74 | Galaxy Limited | `cust74` | 1 | 4 | `costing_allocation=6`, `trial_balance_mappings=481`, `trial_balance=1080`, `sales=5`, `routing=11` | **PASS with WARNINGs** *(see Section 3)* |
| 995 | Test Customer 995 | `cust995` | 0 | 0 | All 0 | **WARNING** *(empty DB)* |

**Global Periods (7 total):** `id=6` (`P_20260401_20260930`, Open), `id=7` (`P_20260515_20260815`, Open), `id=1` (`2026-07`, Open), `id=2` (`2026-08`, Open), `id=3` (`2026-09`, **Locked**), `id=4` (`2026-10`, Open), `id=5` (`2026-11`, Open).

---

## 2. Independent Mathematical Reconciliation (`Galaxy Limited`, `CID=74`, `cust74`)

| Metric / Report | Independent SQL Expected | Consolidated API Actual | Difference | Status |
|---|---:|---:|---:|---|
| TB Rows (Plant `B1`, Pune) | `540` | `540` | `0` | **PASS** |
| TB Rows (Plant `C1`, Mumbai) | `540` | `540` | `0` | **PASS** |
| Total TB Rows | `1,080` | `1,080` | `0` | **PASS** |
| TB Closing Total (`B1`, `P_20260401_20260930`) | `63,927,219.69` | `63,927,219.69` | `0.00` | **PASS** |
| TB Closing Total (`C1`, `P_20260401_20260930`) | `664,255,856.41` | `664,255,856.41` | `0.00` | **PASS** |
| Active Duplicate `costing_allocation` `(tb_id, period, loc)` | `0` | `0` | `0` | **PASS** |
| Approved Manufacturing Cost (`Saved` / `Draft` excluded) | `0.00` | `0.00` | `0.00` | **PASS** |
| Reconciliation Report Row Joining (`B1`/`C1`) | 2 combined rows | **4 split rows** *(see Issue #1)* | `+2 split rows` | **WARNING** |
| Product Cost Report (`cust74`) | `0` rows | `0` rows | `0` | **PASS** *(no data)* |
| Inventory Valuation (`cust74`) | `0` rows | `0` rows | `0` | **PASS** *(no data)* |
| Standard vs Actual (`cust74`) | `0` rows | `0` rows | `0` | **PASS** *(no data)* |
| Variance Analysis (`cust74`) | `0` rows | `0` rows | `0` | **PASS** *(no data)* |
| Material Consumption (`cust74`) | `0` rows | `0` rows | `0` | **PASS** *(no data)* |

### `cust74` `costing_allocation` Approval Verification
- `3` inactive rows (`is_active=false`, total `-45,382,976.36`) → **properly excluded**.
- `3` active rows (`is_active=true`, `deleted_at IS NULL`, `allocation_status='Saved'` — `v1: 0.00`, `v2: -13,446.00`, `v3: -22,684,765.18`) → **properly excluded from final approved cost totals** and surfaced as `Pending Approval` / `periods_unapproved: 1`.

### `cust001` (`ABC Manufacturing Pvt Ltd`, `CID=1`)
- Independent SQL: `trial_balance = 1`, approved costs = `0`.
- API (`uid=2`): `total_companies = 2`, `total_divisions = 3`, `total_plants = 13`, `total_tb_rows = 1`, `total_manufacturing_cost = 0`. **PASS**

### `cust_57` (`gauri`, `CID=57`)
- `standard_cost` has `12` active rows where `std_material_cost = 0.0000` and `std_conversion_cost = 0.0000`, while `std_total_cost` holds populated totals (e.g., `FG-01: 1128.05`, `FG-02: 2457.02`, `FG-03: 784.47`, `FG-04: 2918.17`, `FG-05: 716.04`).

---

## 3. Issues & Warnings Found

| # | Severity | Customer / Module | Root Cause | File / Query Responsible | Recommended Correction |
|---:|---|---|---|---|---|
| 1 | **HIGH (Data)** | `Galaxy Limited` (`CID=74`) — Reconciliation Report | All 481 `trial_balance_mappings` rows have `period_id = 0` and `period_code = NULL`, while `trial_balance` has `period_id = 6` (`P_20260401_20260930`). Joining on `location_code \| period_code` splits `B1` and `C1` into 4 rows instead of 2 (`mapped_rows=0` on the period row, `mapped_rows=200/146` on the blank-period row). | `cust74.public.trial_balance_mappings` + [consolidated_reports_api.php](file:///c:/xampp/htdocs/cost-360/api/consolidated_reports_api.php) | Backfill `period_id`/`period_code` on `trial_balance_mappings` (upstream mapping workflow), or surface a clear `"Unassigned Period"` warning badge in Reconciliation. |
| 2 | **MEDIUM (Logic)** | `Galaxy Limited` (`CID=74`) — Plant Coverage Status | When `B1` has `costing_allocation` rows, global flag `$usedCostingAlloc = true` skips `trial_balance_mappings` coverage counting for **other** plants like `C1`. On unfiltered `overview`, `C1` displays `status = Unmapped` even though it has 146 active `Draft` mappings (`C1` filter test showed `sources_used: ["trial_balance_mappings", "trial_balance"]`). | [consolidated_reports_api.php](file:///c:/xampp/htdocs/cost-360/api/consolidated_reports_api.php) | Track `$usedCostingAlloc` **per plant/period** rather than globally so `C1`'s Draft mappings reflect `Pending Approval` accurately. |
| 3 | **MEDIUM (Data Model)** | Global `public.periods` | Overlapping date ranges exist: `id=6` (`2026-04-01..2026-09-30`) overlaps `id=7` (`2026-05-15..2026-08-15`), `id=1` (Jul), `id=2` (Aug), and `id=3` (Sep). No double-counting occurs today because only `id=6` holds data, but future multi-period loads would risk double-counting. | `public.periods` | Add overlap warning/exclusion logic in consolidated totals when both summary-range and monthly periods contain data. |
| 4 | **LOW (Data)** | `gauri` (`CID=57`) — Product Cost | `standard_cost` stores `std_total_cost` without component breakdown (`std_material_cost = 0`, `std_conversion_cost = 0`). | `cust_57.public.standard_cost` | Upstream data enrichment; do not fabricate splits. |
| 5 | **LOW (Pre-existing)** | Consolidated Mode (`active_company_id='ALL'`) | Existing division/plant/warehouse helper queries throw non-fatal `SQLSTATE[22P02]: invalid input syntax for type bigint: "ALL"` notices in Apache logs. | Existing helpers in `config/auth.php` | Cast/guard `'ALL'` before binding as `bigint`. |

---

## 4. Security, RBAC & Multi-Customer Isolation

- **RBAC Matrix (`canAccessConsolidatedReports()`):**
  - `CMA_ADMIN` (`uid=2`) → **Allowed**
  - `CUSTOMER_ADMIN` (`uid=4`, `uid=162`) → **Allowed**
  - `PLATFORM_ADMIN` (`uid=1`) → **Denied**
  - `CUSTOMER_MANAGER` (`uid=3`) → **Denied**
  - `CMA_USER` (`uid=140`) → **Denied**
  - `AUDITOR` (`uid=5`) → **Denied**
- **Tenant Isolation:**
  - `milind@galaxy.com` (`uid=162`, `cid=74`) cannot activate or query `cid=1` (`setConsolidatedContext(1) = FALSE`, `userCanAccessCustomerDb(162, 1) = NO`).
  - `clearConsolidatedContext()` cleanly restores `INDIVIDUAL` mode.

---

## 5. Files Modified

- **None** (strictly read-only audit; awaiting your approval before applying fixes for Issues #1–#5).

---

## 6. Final Status by Report Category

| Report / Component | Status | Notes |
|---|---|---|
| Overall Cost Summary (KPIs) | **PASS** | Independently reconciled; unapproved `Saved`/`Draft` excluded |
| Plant-wise Comparison | **WARNING** | Totals exact (`0.00` diff); Issue #2 affects `C1` coverage label |
| Period-wise Analysis & FY Comparison | **WARNING** | Totals exact today; Issue #3 warns of overlapping period dates |
| Reconciliation Report | **WARNING** | TB totals exact (`0.00` diff); Issue #1 splits blank-period mappings |
| Product Cost / Inventory / Std vs Actual / Variance / Material Consumption | **PASS / WARNING** | Verified zero errors; empty across `cust74`/`cust001` (no mock data); `cust_57` noted |
| Live Browser UI & Visual Checks | **NOT TESTED** | Chrome remote debugging unavailable in this environment |
