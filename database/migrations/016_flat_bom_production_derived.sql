-- =====================================================================
-- COST360 — MIGRATION 016: Flat BOM Quantity Reconciliation & Production (Derived)
-- Adds quantity component, stock, adjustment, and derived production columns
-- to public.flat_bom without dropping or truncating existing records.
-- Formula:
--   total_qty = COALESCE(domestic_qty,0) + COALESCE(jobwork_qty,0)
--             + COALESCE(iut_qty,0) + COALESCE(tool_sales_qty,0)
--             + COALESCE(export_qty,0) + COALESCE(scrap_qty,0)
--             + COALESCE(stock_trf_qty,0)
--   production_derived = total_qty + COALESCE(closing_stock_qty,0)
--                      - COALESCE(opening_stock_qty,0) - COALESCE(other_adjustments,0)
-- =====================================================================

ALTER TABLE public.flat_bom
    ADD COLUMN IF NOT EXISTS opening_stock_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS closing_stock_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS domestic_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS jobwork_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS iut_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS tool_sales_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS export_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS scrap_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS stock_trf_qty NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS total_qty NUMERIC(18,4) DEFAULT 0,
    ADD COLUMN IF NOT EXISTS other_adjustments NUMERIC(18,4),
    ADD COLUMN IF NOT EXISTS production_derived NUMERIC(18,4) DEFAULT 0;

UPDATE public.flat_bom
SET total_qty = ROUND(
        COALESCE(domestic_qty, 0)
        + COALESCE(jobwork_qty, 0)
        + COALESCE(iut_qty, 0)
        + COALESCE(tool_sales_qty, 0)
        + COALESCE(export_qty, 0)
        + COALESCE(scrap_qty, 0)
        + COALESCE(stock_trf_qty, 0),
        4
    ),
    production_derived = ROUND(
        (
            COALESCE(domestic_qty, 0)
            + COALESCE(jobwork_qty, 0)
            + COALESCE(iut_qty, 0)
            + COALESCE(tool_sales_qty, 0)
            + COALESCE(export_qty, 0)
            + COALESCE(scrap_qty, 0)
            + COALESCE(stock_trf_qty, 0)
        )
        + COALESCE(closing_stock_qty, 0)
        - COALESCE(opening_stock_qty, 0)
        - COALESCE(other_adjustments, 0),
        4
    )
WHERE total_qty IS NULL OR production_derived IS NULL;
