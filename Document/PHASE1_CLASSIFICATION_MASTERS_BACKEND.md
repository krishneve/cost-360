# COST360 – Phase 1 Backend Technical Documentation
## Master Management Module: MIS Master, Schedule III Group Master & Costing Basis Master

---

## 1. Existing Architecture Assessment
- **Backend Stack:** Pure PHP 8.x procedural/modular services (`config/`) and REST JSON endpoints (`api/`). No external ORM; uses PHP `PDO` (`pgsql` driver) with parameterized prepared statements.
- **Multi-Tenant Architecture:**
  - **Global Database** (`getDbConnection()`): Stores `users`, `roles`, `menus`, `role_menu`, `customers`, `companies`, `divisions`, `plants`, `warehouses`, `periods`, `customer_databases`, and centralized `audit_logs` / `audit_log`.
  - **Customer Database** (`getCustomerDbConnection($customerId, $userId)`): Dedicated physical PostgreSQL database per customer (`cust1`, `cust2`, etc.). Multiple companies can exist within a single Customer Database, scoped by `company_code VARCHAR(100) NOT NULL`.
- **Authentication, RBAC & Audit:**
  - Session-based authentication (`isLoggedIn()`, `getAuthUser()`), tenant access verification (`userCanAccessCustomerDb()`), role-flag RBAC (`userHasPermission()`, `isPlatformAdmin()`, `isCmaAdmin()`), and centralized audit logging (`logMasterAudit()`).

---

## 2. Final Database Design (Customer Database Only)

All three masters live **exclusively in the Customer Database** (`public.mis_master`, `public.schedule_iii_group_master`, `public.costing_basis_master`). No tables were added to the Global Database.

### Entity Relationship Diagram

```mermaid
erDiagram
    mis_master {
        BIGSERIAL id PK
        VARCHAR company_code
        VARCHAR code
        VARCHAR name
        BIGINT parent_id FK
        INT level
        INT display_order
        VARCHAR mis_type
        VARCHAR group_category
        BOOLEAN is_header
        BOOLEAN is_posting_allowed
        VARCHAR normal_balance
        BOOLEAN is_active
        DATE effective_from
        DATE effective_to
        INT version
        TIMESTAMPTZ deleted_at
    }
    schedule_iii_group_master {
        BIGSERIAL id PK
        VARCHAR company_code
        VARCHAR code
        VARCHAR name
        BIGINT parent_id FK
        INT level
        INT display_order
        VARCHAR schedule_type
        VARCHAR schedule_division
        VARCHAR group_category
        BOOLEAN is_header
        BOOLEAN is_posting_allowed
        VARCHAR normal_balance
        BOOLEAN is_active
        DATE effective_from
        DATE effective_to
        INT version
        TIMESTAMPTZ deleted_at
    }
    costing_basis_master {
        BIGSERIAL id PK
        VARCHAR company_code
        VARCHAR code
        VARCHAR name
        BIGINT parent_id FK
        INT level
        INT display_order
        VARCHAR cost_nature
        VARCHAR cost_element
        VARCHAR cost_behavior
        VARCHAR functional_area
        BOOLEAN allocation_required
        VARCHAR allocation_method
        BOOLEAN include_in_product_cost
        BOOLEAN include_in_cost_sheet
        BOOLEAN is_active
        DATE effective_from
        DATE effective_to
        INT version
        TIMESTAMPTZ deleted_at
    }
    mis_master ||--o{ mis_master : "parent_id"
    schedule_iii_group_master ||--o{ schedule_iii_group_master : "parent_id"
    costing_basis_master ||--o{ costing_basis_master : "parent_id"
```

### Common Columns (All 3 Tables)
- `id` (`BIGSERIAL PRIMARY KEY`), `company_code` (`VARCHAR(100) NOT NULL`)
- `code` (`VARCHAR(100) NOT NULL`), `name` (`VARCHAR(255) NOT NULL`), `description` (`TEXT`)
- `parent_id` (`BIGINT NULL`, self-referencing FK `ON DELETE RESTRICT`), `level` (`INT NOT NULL DEFAULT 1`), `display_order` (`INT NOT NULL DEFAULT 0`)
- `is_active` (`BOOLEAN DEFAULT TRUE`), `is_system_defined` (`BOOLEAN DEFAULT FALSE`), `is_editable` (`BOOLEAN DEFAULT TRUE`)
- `effective_from` (`DATE DEFAULT CURRENT_DATE`), `effective_to` (`DATE NULL`), `version` (`INT DEFAULT 1`), `remarks` (`TEXT`)
- Audit/Soft-Delete (UTC): `created_at`, `created_by`, `updated_at`, `updated_by`, `deleted_at`, `deleted_by`

### Scope-Aware Uniqueness & Indexes
- Partial unique index per table: `UNIQUE (company_code, UPPER(code)) WHERE deleted_at IS NULL`
- Indexes on `code`, `name`, `parent_id`, `is_active`, `deleted_at`, `(effective_from, effective_to)`, `company_code`, `(schedule_type, schedule_division)`, and `(cost_nature, cost_element)`.

---

## 3. Master-Specific Business Rules

1. **MIS Master (`mis_master`)**:
   - `normal_balance` in `('Debit', 'Credit', 'Neutral')`.
   - `is_header = TRUE` cannot have `is_posting_allowed = TRUE` (`chk_mis_header_posting`).
2. **Schedule III Group Master (`schedule_iii_group_master`)**:
   - `schedule_type` in `('Balance Sheet', 'Profit and Loss')`.
   - `schedule_division` in `('Division I', 'Division II', 'Division III')`.
   - `group_category` validated for compatibility with `schedule_type` (e.g., Balance Sheet categories cannot be paired with Profit and Loss).
3. **Costing Basis Master (`costing_basis_master`)**:
   - `cost_nature`: `Direct`, `Indirect`.
   - `cost_element`: `Material`, `Labour`, `Process / Machine`, `Overhead`, `Other`.
   - `cost_behavior`: `Fixed`, `Variable`, `Semi-variable`, `Not applicable`.
   - `functional_area`: `Production`, `Administration`, `Selling & Distribution`, `Finance`, `Other`.
   - `allocation_method`: `Labour Hours`, `Machine Hours`, `Production Quantity`, `Material Consumption`, `Revenue`, `Headcount`, `Area`, `Activity Driver`, `Custom Percentage`, `Not applicable`.
   - `allocation_required = TRUE` requires a valid `allocation_method` other than `'Not applicable'`; `allocation_required = FALSE` enforces `'Not applicable'` (`chk_cb_allocation_rule`).
   - `cost_nature = 'Direct'` cannot be paired with `cost_element = 'Overhead'`.

---

## 4. Hierarchy Management & Sample SQL Queries

- Unlimited depth via `parent_id` self-reference.
- Circular references prevented by ancestor traversal on update + `CHECK (parent_id IS NULL OR parent_id <> id)`.
- Reparenting a node recalculates `level` for the node and all its descendants inside a database transaction (`WITH RECURSIVE`).

### Sample Recursive Hierarchy Query (PostgreSQL)
```sql
WITH RECURSIVE hierarchy AS (
    SELECT id, code, name, parent_id, level, display_order, ARRAY[display_order, id::int] AS sort_path
    FROM public.mis_master
    WHERE company_code = 'ABC01' AND parent_id IS NULL AND deleted_at IS NULL
    UNION ALL
    SELECT c.id, c.code, c.name, c.parent_id, c.level, c.display_order, h.sort_path || ARRAY[c.display_order, c.id::int]
    FROM public.mis_master c
    INNER JOIN hierarchy h ON c.parent_id = h.id
    WHERE c.deleted_at IS NULL
)
SELECT id, code, name, parent_id, level, display_order
FROM hierarchy
ORDER BY sort_path;
```
*(Replace `public.mis_master` with `public.schedule_iii_group_master` or `public.costing_basis_master` for the other two masters.)*

---

## 5. REST API Endpoints

All three endpoints share the controller `config/classification_masters_api_handler.php` and service `config/classification_masters.php`:
- `api/mis_master_api.php`
- `api/schedule_iii_group_master_api.php`
- `api/costing_basis_master_api.php`

### Supported Actions & Methods
| Action | HTTP Method | Query / Body | Permission Flag |
|---|---|---|---|
| `list` | `GET` | `?search=&is_active=&parent_id=&sort_by=&sort_dir=&page=1&per_page=25` | `can_view` |
| `get` | `GET` | `?action=get&id=1` | `can_view` |
| `roots` | `GET` | `?action=roots` | `can_view` |
| `children` | `GET` | `?action=children&parent_id=1` | `can_view` |
| `descendants` | `GET` | `?action=descendants&id=1` | `can_view` |
| `tree` / `hierarchy` | `GET` | `?action=tree` | `can_view` |
| `active` | `GET` | `?action=active` | `can_view` |
| `meta` | `GET` | `?action=meta` | `can_view` |
| `create` | `POST` | JSON payload | `can_create` |
| `update` | `PUT` / `PATCH` | `?id=1` + JSON payload | `can_edit` |
| `delete` | `DELETE` | `?id=1` | `can_delete` |

### Request / Response Example (`POST /api/costing_basis_master_api.php`)
Request:
```json
{
  "code": "CB-POWER",
  "name": "Factory Power & Fuel",
  "parent_id": 6,
  "cost_nature": "Indirect",
  "cost_element": "Overhead",
  "cost_behavior": "Semi-variable",
  "functional_area": "Production",
  "allocation_required": true,
  "allocation_method": "Machine Hours",
  "include_in_product_cost": true,
  "include_in_cost_sheet": true
}
```
Response (`201 Created`):
```json
{
  "success": true,
  "message": "Costing Basis Master created successfully.",
  "data": {
    "id": 11,
    "company_code": "ABC01",
    "code": "CB-POWER",
    "name": "Factory Power & Fuel",
    "parent_id": 6,
    "level": 3,
    "version": 1,
    "is_active": true
  },
  "errors": null
}
```

---

## 6. Security, Migration & Seeding

- **Security:** Unauthenticated requests return `401 UNAUTHENTICATED`. Unauthorized roles return `403 FORBIDDEN`. Tenant access verified via `userCanAccessCustomerDb()`. Frontend-supplied `customer_id`, `company_code`, `created_by`, `updated_by`, `deleted_by` are stripped and derived strictly from the authenticated session.
- **Migration:** `database/migrations/010_mis_schedule3_costing_basis_masters.sql` (includes rollback `DROP TABLE` statements at bottom). Also auto-applied idempotently by `ensureClassificationMastersTablesExist()`.
- **Seeding:**
  ```powershell
  c:\xampp\php\php.exe database\seed_classification_masters.php 1 ABC01
  ```
  Safe to re-run; skips existing codes without overwriting customer modifications.

---

## 7. Automated Test Results & Known Limitations
- **Test Suite (`test_classification_masters.php`):** 39 assertions executed — **39 Passed, 0 Failed** (DB isolation, CRUD, 4-level hierarchy & reparenting, cycle detection, enum/compatibility validation, soft-delete guards, SQLi parameterization, regression).
- **API Auth/RBAC Subprocess Checks:** Verified `401 UNAUTHENTICATED`, `403 FORBIDDEN`, and `200` `tree` responses.
- **Syntax Checks:** `php -l` passed across all `api/*.php` and `config/*.php`.
- **Known Limitations / Phase 2 Notes:**
  1. Dedicated menu rows (`MIS_MASTER`, `SCHEDULE_III_GROUP_MASTER`, `COSTING_BASIS_MASTER`) are not yet seeded into Global DB `public.menus` (deferred to Phase 2 UI/navigation); until then, standard non-admin roles fall back to `MASTER_MANAGEMENT` / `DATA_MANAGEMENT` RBAC permissions.
  2. Existing `listCostCenters()` in `config/masters.php` references `cost_center_code` which is absent on pre-existing `cust1.cost_center_master` (unrelated pre-existing issue, left untouched per scope rules).
