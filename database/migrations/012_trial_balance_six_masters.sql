-- ============================================================================
-- COST360 Migration 012: Trial Balance Six-Master Integration
-- Adds logical global-master reference columns to public.trial_balance_mappings:
--   - mis_master_id         -> Global cost360-neon-local.public.mis_master(id)
--   - schedule_iii_group_id -> Global cost360-neon-local.public.schedule_iii_group_master(id)
--   - costing_basis_id      -> Global cost360-neon-local.public.costing_basis_master(id)
--
-- Note: Master tables live in Global DB; drops any obsolete local FK constraints
--       so Customer DBs never depend on local copies of Global Masters.
-- TARGET: Customer Database ONLY (e.g., cust74, cust79, ...).
-- ============================================================================

ALTER TABLE public.trial_balance_mappings
    ADD COLUMN IF NOT EXISTS mis_master_id         BIGINT NULL,
    ADD COLUMN IF NOT EXISTS schedule_iii_group_id BIGINT NULL,
    ADD COLUMN IF NOT EXISTS costing_basis_id      BIGINT NULL;

ALTER TABLE public.trial_balance_mappings DROP CONSTRAINT IF EXISTS fk_tbm_mis_master;
ALTER TABLE public.trial_balance_mappings DROP CONSTRAINT IF EXISTS fk_tbm_schedule_iii_group;
ALTER TABLE public.trial_balance_mappings DROP CONSTRAINT IF EXISTS fk_tbm_costing_basis;

CREATE INDEX IF NOT EXISTS idx_tbm_mis_master ON public.trial_balance_mappings (mis_master_id);
CREATE INDEX IF NOT EXISTS idx_tbm_schedule_iii ON public.trial_balance_mappings (schedule_iii_group_id);
CREATE INDEX IF NOT EXISTS idx_tbm_costing_basis ON public.trial_balance_mappings (costing_basis_id);
