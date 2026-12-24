-- =====================================================================
-- COST360 — MIGRATION 015: Flexible OPTime Unit & Normalized Hours
-- Safely extends public.routing with op_time_unit and op_time_hours.
-- Preserves all existing routing records without altering legacy data
-- or assuming a default time unit for historical rows.
-- =====================================================================

ALTER TABLE public.routing
    ADD COLUMN IF NOT EXISTS op_time_unit VARCHAR(20);

ALTER TABLE public.routing
    ADD COLUMN IF NOT EXISTS op_time_hours NUMERIC(18,10);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_routing_op_time_unit'
          AND conrelid = 'public.routing'::regclass
    ) THEN
        ALTER TABLE public.routing
            ADD CONSTRAINT chk_routing_op_time_unit
            CHECK (op_time_unit IS NULL OR op_time_unit IN ('Seconds', 'Minutes', 'Hours'));
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_routing_op_time_non_negative'
          AND conrelid = 'public.routing'::regclass
    ) THEN
        ALTER TABLE public.routing
            ADD CONSTRAINT chk_routing_op_time_non_negative
            CHECK (op_time IS NULL OR op_time >= 0);
    END IF;
END $$;
