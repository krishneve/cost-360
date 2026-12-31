-- ============================================================================
-- COST360 — CUSTOMER DB MIGRATION: 020_customer_raw_material_master_schema.sql
--
-- Ensures `public.items` exists with the canonical Cost360 schema inside
-- CUSTOMER-SPECIFIC databases ONLY (e.g. cust<ID> / cost360_customer_cust<ID>).
-- DO NOT run this migration against the central platform database
-- (cost360-neon-local).
--
-- Design Notes:
--   - Reuses the existing `public.items` table (NO separate raw_material_master table).
--   - Adds ONLY `category VARCHAR(100)` if missing, aligning `cust74` (and any
--     newly provisioned customer DBs) with `cost360_customer_cust001` (which
--     already has `category`) and `config/flat_bom.php`.
--   - Does NOT add unapproved optional columns (sub_category, specification,
--     make_brand, hsn_code, gst_rate, min/max/reorder/safety stock, remarks).
--   - Does NOT modify, rename, drop, or reclassify any existing rows or columns.
--   - Safe and idempotent to execute repeatedly.
-- ============================================================================

CREATE TABLE IF NOT EXISTS public.items (
    item_id          BIGSERIAL PRIMARY KEY,
    customer_code    VARCHAR(100),
    company_code     VARCHAR(100),
    division_code    VARCHAR(100),
    location_code    VARCHAR(100),
    item_type        VARCHAR(100),
    item_group_code  VARCHAR(100),
    item_group_name  VARCHAR(255),
    item_code        VARCHAR(100) NOT NULL,
    item_name        VARCHAR(255),
    category         VARCHAR(100),
    unit_of_measure  VARCHAR(50),
    std_rate         NUMERIC(15,4) DEFAULT 0,
    material_rate    NUMERIC(15,4) DEFAULT 0,
    labour_rate      NUMERIC(15,4) DEFAULT 0,
    overheads        NUMERIC(15,4) DEFAULT 0,
    actual_rate      NUMERIC(15,4) DEFAULT 0,
    total            NUMERIC(15,4) DEFAULT 0,
    grade            VARCHAR(100),
    net_weight_kg    NUMERIC(15,4) DEFAULT 0,
    gross_weight_kg  NUMERIC(15,4) DEFAULT 0,
    upload           VARCHAR(50),
    raw_material     VARCHAR(100),
    product          VARCHAR(100),
    std_yield_pct    NUMERIC(10,4) DEFAULT 0,
    status           VARCHAR(50) DEFAULT 'Active',
    created_at       TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    created_by       BIGINT,
    modified_at      TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    modified_by      BIGINT
);

-- Harmonize category column across customer DBs (already present in cust001; missing in cust74)
ALTER TABLE public.items ADD COLUMN IF NOT EXISTS category VARCHAR(100);

-- Preserve/ensure lookup indexes (non-unique, safe with existing data)
CREATE INDEX IF NOT EXISTS idx_items_code ON public.items (item_code);
CREATE INDEX IF NOT EXISTS idx_items_type ON public.items (item_type);
CREATE INDEX IF NOT EXISTS idx_items_status ON public.items (status);
