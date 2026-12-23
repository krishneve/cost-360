-- ============================================================================
-- COST360 Migration 014: Costing Allocation & Dynamic Cost Centre Splits
--
-- TARGET: Customer Database ONLY (e.g., cust1, cust74, ...).
-- DO NOT run against the Global Database.
-- ============================================================================

CREATE TABLE IF NOT EXISTS public.costing_allocation (
    id                      BIGSERIAL PRIMARY KEY,
    allocation_group_id     VARCHAR(64) NOT NULL,
    trial_balance_id        BIGINT NOT NULL REFERENCES public.trial_balance(id) ON DELETE RESTRICT,
    customer_code           VARCHAR(100),
    company_id              BIGINT,
    company_code            VARCHAR(100) NOT NULL,
    division_id             BIGINT,
    division_code           VARCHAR(100),
    plant_id                BIGINT,
    location_code           VARCHAR(100),
    period_id               BIGINT NOT NULL,
    period_code             VARCHAR(100),
    account_code            VARCHAR(100) NOT NULL,
    account_name            VARCHAR(255) NOT NULL,
    pl_group_id             BIGINT,
    expense_id              BIGINT,
    costing_basis_id        BIGINT,
    cost_centre_id          BIGINT NOT NULL,
    allocation_percentage   NUMERIC(7,4) NOT NULL CHECK (allocation_percentage > 0 AND allocation_percentage <= 100),
    allocated_amount        NUMERIC(18,2) NOT NULL DEFAULT 0.00,
    original_closing_amount NUMERIC(18,2) NOT NULL DEFAULT 0.00,
    allocation_status       VARCHAR(40) NOT NULL DEFAULT 'Saved' CHECK (allocation_status IN ('Draft', 'Saved', 'Approved', 'Inactive')),
    version                 INT NOT NULL DEFAULT 1 CHECK (version >= 1),
    is_active               BOOLEAN NOT NULL DEFAULT TRUE,
    remarks                 TEXT,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by              BIGINT,
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by              BIGINT,
    deleted_at              TIMESTAMPTZ,
    deleted_by              BIGINT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_ca_group_cc
    ON public.costing_allocation (allocation_group_id, cost_centre_id)
    WHERE deleted_at IS NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_ca_active_tb_cc
    ON public.costing_allocation (trial_balance_id, cost_centre_id)
    WHERE is_active = TRUE AND deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_ca_tb_id ON public.costing_allocation (trial_balance_id);
CREATE INDEX IF NOT EXISTS idx_ca_group_id ON public.costing_allocation (allocation_group_id);
CREATE INDEX IF NOT EXISTS idx_ca_scope ON public.costing_allocation (company_code, division_code, location_code, period_id);
CREATE INDEX IF NOT EXISTS idx_ca_cc_id ON public.costing_allocation (cost_centre_id);
CREATE INDEX IF NOT EXISTS idx_ca_cb_id ON public.costing_allocation (costing_basis_id);
CREATE INDEX IF NOT EXISTS idx_ca_status ON public.costing_allocation (allocation_status, is_active);
CREATE INDEX IF NOT EXISTS idx_ca_deleted_at ON public.costing_allocation (deleted_at);

CREATE TABLE IF NOT EXISTS public.costing_allocation_history (
    history_id              BIGSERIAL PRIMARY KEY,
    allocation_group_id     VARCHAR(64) NOT NULL,
    trial_balance_id        BIGINT NOT NULL,
    company_code            VARCHAR(100) NOT NULL,
    location_code           VARCHAR(100),
    period_id               BIGINT NOT NULL,
    account_code            VARCHAR(100) NOT NULL,
    version                 INT NOT NULL DEFAULT 1,
    action                  VARCHAR(50) NOT NULL,
    previous_allocations    JSONB,
    new_allocations         JSONB,
    reason                  TEXT,
    changed_by              BIGINT,
    changed_at              TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_cah_tb ON public.costing_allocation_history (trial_balance_id, changed_at DESC);
CREATE INDEX IF NOT EXISTS idx_cah_group ON public.costing_allocation_history (allocation_group_id);

-- ============================================================================
-- ROLLBACK SQL (Run ONLY if reverting Migration 014)
-- ============================================================================
-- DROP TABLE IF EXISTS public.costing_allocation_history;
-- DROP TABLE IF EXISTS public.costing_allocation;
