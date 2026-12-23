-- ============================================================================
-- COST360 — CUSTOMER DB MIGRATION: 018_sales_numeric_precision_enhancement.sql
--
-- Widens numeric columns in `public.sales` inside CUSTOMER-SPECIFIC databases
-- ONLY to support up to 6 meaningful decimal places without rounding or
-- truncation:
--   * Amounts / Rates / Qty / Disc -> NUMERIC(20,6)  (14 int + 6 frac digits)
--   * Tax Rates                    -> NUMERIC(12,6)  ( 6 int + 6 frac digits)
--
-- DO NOT run against the central platform database (cost360-neon-local).
-- Safe and idempotent: widens only when current precision or scale is smaller.
-- Preserves all existing rows, IDs, PK, indexes, constraints, and audit cols.
-- Does NOT drop/recreate the table or touch unrelated columns/tables.
-- ============================================================================

DO $$
DECLARE
    v_spec RECORD;
    v_curr_prec  INT;
    v_curr_scale INT;
BEGIN
    IF to_regclass('public.sales') IS NULL THEN
        RAISE NOTICE 'Table public.sales does not exist in %, skipping.', current_database();
        RETURN;
    END IF;

    FOR v_spec IN
        SELECT * FROM (VALUES
            ('iqtyout',        20, 6),
            ('irate',          20, 6),
            ('disc',           20, 6),
            ('invoice_amt',    20, 6),
            ('iamount',        20, 6),
            ('tool_cost',      20, 6),
            ('cgst_rt',        12, 6),
            ('cgst_amt',       20, 6),
            ('sgst_rate',      12, 6),
            ('sgst_amt',       20, 6),
            ('igst_rt',        12, 6),
            ('igst_amt',       20, 6),
            ('transport_cost', 20, 6)
        ) AS t(col_name, target_prec, target_scale)
    LOOP
        SELECT c.numeric_precision, c.numeric_scale
          INTO v_curr_prec, v_curr_scale
          FROM information_schema.columns c
         WHERE c.table_schema = 'public'
           AND c.table_name   = 'sales'
           AND c.column_name  = v_spec.col_name;

        IF NOT FOUND THEN
            RAISE NOTICE 'Column public.sales.% not found in %, skipping.', v_spec.col_name, current_database();
            CONTINUE;
        END IF;

        -- Only widen (never reduce precision or scale)
        IF COALESCE(v_curr_prec, 0) < v_spec.target_prec OR COALESCE(v_curr_scale, 0) < v_spec.target_scale THEN
            EXECUTE format(
                'ALTER TABLE public.sales ALTER COLUMN %I TYPE NUMERIC(%s,%s)',
                v_spec.col_name,
                GREATEST(COALESCE(v_curr_prec, 0), v_spec.target_prec),
                GREATEST(COALESCE(v_curr_scale, 0), v_spec.target_scale)
            );
            RAISE NOTICE 'Widened public.sales.% from NUMERIC(%,%) to NUMERIC(%,%) in %',
                v_spec.col_name, v_curr_prec, v_curr_scale,
                GREATEST(COALESCE(v_curr_prec, 0), v_spec.target_prec),
                GREATEST(COALESCE(v_curr_scale, 0), v_spec.target_scale),
                current_database();
        END IF;
    END LOOP;
END $$;
