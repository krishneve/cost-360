-- ============================================================================
-- COST360 Migration 013: Rebuild Trial Balance Six-Master Mapping Schema
--
-- TARGET: Customer Database ONLY (e.g., cust1, cust74, ...).
-- DO NOT run against the Global Database.
--
-- Safe Backup & Reset:
--   1. Preserves public.trial_balance (real uploaded Trial Balance records),
--      uploads, upload_files, organizations, users, and permissions.
--   2. Backs up any existing public.trial_balance_mappings rows into
--      public.trial_balance_mappings_backup_013 before truncating obsolete
--      mapping rows.
--   3. Upgrades public.trial_balance_mappings with approval_status,
--      suggestion_metadata, and is_manually_modified.
--   4. Creates normalized public.trial_balance_cost_centre_allocations and
--      immutable public.trial_balance_mapping_history tables.
-- ============================================================================

-- 1. Backup existing mapping rows (if any) before reset
CREATE TABLE IF NOT EXISTS public.trial_balance_mappings_backup_013 AS
SELECT * FROM public.trial_balance_mappings WHERE 1=0;

INSERT INTO public.trial_balance_mappings_backup_013
SELECT * FROM public.trial_balance_mappings
WHERE NOT EXISTS (SELECT 1 FROM public.trial_balance_mappings_backup_013);

-- 2. Safely reset obsolete mapping data ONLY (preserve public.trial_balance)
TRUNCATE TABLE public.trial_balance_mappings RESTART IDENTITY CASCADE;

-- 3. Upgrade trial_balance_mappings with workflow & suggestion metadata
ALTER TABLE public.trial_balance_mappings
    ADD COLUMN IF NOT EXISTS approval_status      VARCHAR(50) NOT NULL DEFAULT 'Draft',
    ADD COLUMN IF NOT EXISTS suggestion_metadata  JSONB,
    ADD COLUMN IF NOT EXISTS is_manually_modified BOOLEAN NOT NULL DEFAULT FALSE;

CREATE INDEX IF NOT EXISTS idx_tbm_approval_status ON public.trial_balance_mappings (approval_status);

-- 4. Dedicated Cost Centre Multi-Allocation Table
CREATE TABLE IF NOT EXISTS public.trial_balance_cost_centre_allocations (
    allocation_id         BIGSERIAL PRIMARY KEY,
    mapping_id            BIGINT NOT NULL REFERENCES public.trial_balance_mappings(id) ON DELETE CASCADE,
    cost_centre_global_id BIGINT NOT NULL,
    allocation_percentage NUMERIC(7,4) NOT NULL CHECK (allocation_percentage > 0 AND allocation_percentage <= 100),
    allocated_amount      NUMERIC(18,4) NOT NULL DEFAULT 0,
    created_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by            BIGINT,
    updated_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by            BIGINT,
    CONSTRAINT uq_tb_cc_alloc_mapping_cc UNIQUE (mapping_id, cost_centre_global_id)
);

CREATE INDEX IF NOT EXISTS idx_tb_cc_alloc_mapping ON public.trial_balance_cost_centre_allocations (mapping_id);
CREATE INDEX IF NOT EXISTS idx_tb_cc_alloc_cc ON public.trial_balance_cost_centre_allocations (cost_centre_global_id);

-- 5. Immutable Mapping Audit History Table
CREATE TABLE IF NOT EXISTS public.trial_balance_mapping_history (
    history_id     BIGSERIAL PRIMARY KEY,
    mapping_id     BIGINT,
    tb_id          BIGINT,
    acc_code       VARCHAR(100) NOT NULL,
    company_code   VARCHAR(100) NOT NULL,
    division_code  VARCHAR(100),
    location_code  VARCHAR(100),
    period_id      BIGINT,
    master_type    VARCHAR(60) NOT NULL,
    previous_value TEXT,
    new_value      TEXT,
    action         VARCHAR(50) NOT NULL,
    reason         TEXT,
    changed_by     BIGINT,
    changed_at     TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_tb_hist_comp_acc ON public.trial_balance_mapping_history (company_code, acc_code);
CREATE INDEX IF NOT EXISTS idx_tb_hist_changed_at ON public.trial_balance_mapping_history (changed_at DESC);

-- ============================================================================
-- ROLLBACK SQL (Run ONLY if reverting Migration 013)
-- ============================================================================
-- DROP TABLE IF EXISTS public.trial_balance_mapping_history;
-- DROP TABLE IF EXISTS public.trial_balance_cost_centre_allocations;
-- ALTER TABLE public.trial_balance_mappings
--     DROP COLUMN IF EXISTS is_manually_modified,
--     DROP COLUMN IF EXISTS suggestion_metadata,
--     DROP COLUMN IF EXISTS approval_status;
