-- =====================================================================
-- COST360 — MIGRATION 012: Simplify public.routing to Final 16 Columns
-- Keeps strictly id (PK) + the 15 required business & audit columns.
-- Preserves all existing rows and does NOT touch any other table.
-- =====================================================================

-- 1. Preserve sequence value from operation_seq into op_no if op_no is NULL
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'routing' AND column_name = 'operation_seq'
    ) THEN
        UPDATE public.routing
        SET op_no = operation_seq
        WHERE op_no IS NULL AND operation_seq IS NOT NULL;
    END IF;
END $$;

-- 2. Drop index on status if present
DROP INDEX IF EXISTS public.idx_routing_status;

-- 3. Drop extra columns from public.routing only
ALTER TABLE public.routing DROP COLUMN IF EXISTS customer_code;
ALTER TABLE public.routing DROP COLUMN IF EXISTS cc_code;
ALTER TABLE public.routing DROP COLUMN IF EXISTS cost_center_code;
ALTER TABLE public.routing DROP COLUMN IF EXISTS work_center_code;
ALTER TABLE public.routing DROP COLUMN IF EXISTS machine_code;
ALTER TABLE public.routing DROP COLUMN IF EXISTS std_machine_hrs;
ALTER TABLE public.routing DROP COLUMN IF EXISTS std_labour_hrs;
ALTER TABLE public.routing DROP COLUMN IF EXISTS std_machine_hr_rate;
ALTER TABLE public.routing DROP COLUMN IF EXISTS std_labour_rate;
ALTER TABLE public.routing DROP COLUMN IF EXISTS std_conversion_cost;
ALTER TABLE public.routing DROP COLUMN IF EXISTS operation_seq;
ALTER TABLE public.routing DROP COLUMN IF EXISTS setup_time_mins;
ALTER TABLE public.routing DROP COLUMN IF EXISTS run_time_mins;
ALTER TABLE public.routing DROP COLUMN IF EXISTS status;
ALTER TABLE public.routing DROP COLUMN IF EXISTS period_id;
ALTER TABLE public.routing DROP COLUMN IF EXISTS period_code;
