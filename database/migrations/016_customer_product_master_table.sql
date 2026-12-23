-- ============================================================================
-- COST360 — CUSTOMER DB MIGRATION: 016_customer_product_master_table.sql
--
-- Creates/upgrades `public.product_master` inside CUSTOMER-SPECIFIC databases
-- ONLY (e.g. cust<ID> / cost360_customer_cust<ID>).
-- DO NOT run this migration against the central platform database
-- (cost360-neon-local / cost360-local).
--
-- Design Notes:
--   - Preserves all 10 baseline columns from the reference global
--     `public.product_master` schema (id, product_code, product_name, uom,
--     grade, net_weight_kg, pour_weight_kg, std_yield_pct, created_by,
--     created_at) including PK(id) and UNIQUE(product_code).
--   - Adds only missing, unambiguous fields:
--       * part_no       VARCHAR(100)  (nullable)
--       * scrap_weight  NUMERIC(12,4) (nullable; matches weight precision)
--       * updated_by    BIGINT        (Cost360 audit convention)
--       * updated_at    TIMESTAMPTZ   (Cost360 audit convention)
--   - Does NOT add an ambiguous `weight` column because `net_weight_kg` and
--     `pour_weight_kg` already exist and the final business definition of
--     `Weight` is pending confirmation.
--   - Does NOT add invoice-level fields (Invoice Qty, Basic Value, Tot Gross
--     Wt, Tot Net Wt, Tot Scrap Wt).
--   - Safe and idempotent to execute repeatedly.
--   - Does NOT modify `public.items`, `public.sales`, or insert mock data.
-- ============================================================================

CREATE TABLE IF NOT EXISTS public.product_master (
    id              BIGSERIAL PRIMARY KEY,
    product_code    VARCHAR(100) NOT NULL UNIQUE,
    product_name    TEXT,
    part_no         VARCHAR(100),
    uom             VARCHAR(30),
    grade           VARCHAR(50),
    net_weight_kg   NUMERIC(12,4),
    pour_weight_kg  NUMERIC(12,4),
    scrap_weight    NUMERIC(12,4),
    std_yield_pct   NUMERIC(8,2),
    created_by      BIGINT,
    created_at      TIMESTAMPTZ DEFAULT now(),
    updated_by      BIGINT,
    updated_at      TIMESTAMPTZ DEFAULT now()
);

-- Safe additive evolution if a customer DB already has the legacy 10-col table
ALTER TABLE public.product_master ADD COLUMN IF NOT EXISTS part_no      VARCHAR(100);
ALTER TABLE public.product_master ADD COLUMN IF NOT EXISTS scrap_weight NUMERIC(12,4);
ALTER TABLE public.product_master ADD COLUMN IF NOT EXISTS updated_by   BIGINT;
ALTER TABLE public.product_master ADD COLUMN IF NOT EXISTS updated_at   TIMESTAMPTZ DEFAULT now();

-- Non-unique lookup index on part_no (product_code already has UNIQUE index)
CREATE INDEX IF NOT EXISTS idx_product_master_part_no ON public.product_master (part_no);
