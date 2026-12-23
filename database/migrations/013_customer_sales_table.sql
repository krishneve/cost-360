-- ============================================================================
-- COST360 — CUSTOMER DB MIGRATION: 013_customer_sales_table.sql
--
-- Creates the `public.sales` table inside a CUSTOMER-SPECIFIC database ONLY
-- (e.g. cust<ID> / cost360_customer_cust<ID>).
-- DO NOT run this migration against the central platform database
-- (cost360-neon-local / cost360-local).
--
-- Requirements:
--   - Preserves all 24 business columns from worksheet `SAles` (111.xlsx).
--   - BIGSERIAL primary key `sales_id`.
--   - Standard Cost360 audit columns (created_at, created_by, updated_at, updated_by).
--   - Nullable business columns where source data may legitimately be missing.
--   - NO UNIQUE constraint on `inv_no` (one invoice can have multiple line items).
--   - NO foreign keys to unrelated tables.
--   - Safe and idempotent to execute multiple times (IF NOT EXISTS).
--   - Does NOT insert dummy data or modify unrelated tables.
-- ============================================================================

CREATE TABLE IF NOT EXISTS public.sales (
    sales_id        BIGSERIAL PRIMARY KEY,

    -- Business Columns (24 fields from SAles worksheet)
    inv_no          VARCHAR(100),
    inv_dt          DATE,
    customer        VARCHAR(255),
    gst_no          VARCHAR(30),
    staten          VARCHAR(100),
    iname           TEXT,
    hscode          VARCHAR(30),
    iqtyout         NUMERIC(18,4),
    unit            VARCHAR(30),
    irate           NUMERIC(18,4),
    disc            NUMERIC(18,4),
    invoice_amt     NUMERIC(18,2),
    iamount         NUMERIC(18,2),
    tool_cost       NUMERIC(18,2),
    cgst_rt         NUMERIC(8,4),
    cgst_amt        NUMERIC(18,2),
    sgst_rate       NUMERIC(8,4),
    sgst_amt        NUMERIC(18,2),
    igst_rt         NUMERIC(8,4),
    igst_amt        NUMERIC(18,2),
    transport_cost  NUMERIC(18,2),
    sales_type      VARCHAR(50),
    cpartno         VARCHAR(100),
    fg_code         VARCHAR(100),

    -- Standard Audit Columns (Cost360 customer table convention)
    created_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by      BIGINT,
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by      BIGINT
);

-- Indexes for common lookup & reporting patterns (no unique constraint on inv_no)
CREATE INDEX IF NOT EXISTS idx_sales_inv_no   ON public.sales (inv_no);
CREATE INDEX IF NOT EXISTS idx_sales_inv_dt   ON public.sales (inv_dt);
CREATE INDEX IF NOT EXISTS idx_sales_customer ON public.sales (customer);
CREATE INDEX IF NOT EXISTS idx_sales_cpartno  ON public.sales (cpartno);
CREATE INDEX IF NOT EXISTS idx_sales_fg_code  ON public.sales (fg_code);
