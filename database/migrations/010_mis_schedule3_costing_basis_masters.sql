-- ============================================================================
-- COST360 Migration 010: Global Classification Masters
--   1. public.mis_master
--   2. public.schedule_iii_group_master
--   3. public.costing_basis_master
--
-- TARGET: Primary Global Database ONLY (cost360-neon-local).
-- DO NOT run against Customer Databases.
-- ============================================================================

-- 1. MIS Master
CREATE TABLE IF NOT EXISTS public.mis_master (
    id                 BIGSERIAL PRIMARY KEY,
    company_code       VARCHAR(100) NOT NULL DEFAULT 'GLOBAL',
    code               VARCHAR(100) NOT NULL,
    name               VARCHAR(255) NOT NULL,
    description        TEXT,
    parent_id          BIGINT REFERENCES public.mis_master(id) ON DELETE RESTRICT,
    level              INT NOT NULL DEFAULT 1 CHECK (level >= 1),
    display_order      INT NOT NULL DEFAULT 0,
    mis_type           VARCHAR(100) NOT NULL,
    group_category     VARCHAR(100) NOT NULL,
    is_header          BOOLEAN NOT NULL DEFAULT FALSE,
    is_posting_allowed BOOLEAN NOT NULL DEFAULT TRUE,
    normal_balance     VARCHAR(20) NOT NULL DEFAULT 'Debit' CHECK (normal_balance IN ('Debit', 'Credit', 'Neutral')),
    is_active          BOOLEAN NOT NULL DEFAULT TRUE,
    is_system_defined  BOOLEAN NOT NULL DEFAULT FALSE,
    is_editable        BOOLEAN NOT NULL DEFAULT TRUE,
    effective_from     DATE NOT NULL DEFAULT CURRENT_DATE,
    effective_to       DATE,
    version            INT NOT NULL DEFAULT 1 CHECK (version >= 1),
    remarks            TEXT,
    created_at         TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by         BIGINT,
    updated_at         TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by         BIGINT,
    deleted_at         TIMESTAMPTZ,
    deleted_by         BIGINT,
    CONSTRAINT chk_mis_effective_dates CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT chk_mis_no_self_parent CHECK (parent_id IS NULL OR parent_id <> id),
    CONSTRAINT chk_mis_header_posting CHECK (NOT (is_header = TRUE AND is_posting_allowed = TRUE))
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_mis_master_global_code
    ON public.mis_master (UPPER(code))
    WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_mis_master_code ON public.mis_master (code);
CREATE INDEX IF NOT EXISTS idx_mis_master_name ON public.mis_master (name);
CREATE INDEX IF NOT EXISTS idx_mis_master_parent_id ON public.mis_master (parent_id);
CREATE INDEX IF NOT EXISTS idx_mis_master_active ON public.mis_master (is_active);
CREATE INDEX IF NOT EXISTS idx_mis_master_deleted_at ON public.mis_master (deleted_at);
CREATE INDEX IF NOT EXISTS idx_mis_master_effective ON public.mis_master (effective_from, effective_to);
CREATE INDEX IF NOT EXISTS idx_mis_master_comp ON public.mis_master (company_code);

-- 2. Schedule III Group Master
CREATE TABLE IF NOT EXISTS public.schedule_iii_group_master (
    id                 BIGSERIAL PRIMARY KEY,
    company_code       VARCHAR(100) NOT NULL DEFAULT 'GLOBAL',
    code               VARCHAR(100) NOT NULL,
    name               VARCHAR(255) NOT NULL,
    description        TEXT,
    parent_id          BIGINT REFERENCES public.schedule_iii_group_master(id) ON DELETE RESTRICT,
    level              INT NOT NULL DEFAULT 1 CHECK (level >= 1),
    display_order      INT NOT NULL DEFAULT 0,
    schedule_type      VARCHAR(50) NOT NULL CHECK (schedule_type IN ('Balance Sheet', 'Profit and Loss')),
    schedule_division  VARCHAR(30) NOT NULL CHECK (schedule_division IN ('Division I', 'Division II', 'Division III')),
    group_category     VARCHAR(100) NOT NULL,
    is_header          BOOLEAN NOT NULL DEFAULT FALSE,
    is_posting_allowed BOOLEAN NOT NULL DEFAULT TRUE,
    normal_balance     VARCHAR(20) NOT NULL DEFAULT 'Debit' CHECK (normal_balance IN ('Debit', 'Credit', 'Neutral')),
    is_active          BOOLEAN NOT NULL DEFAULT TRUE,
    is_system_defined  BOOLEAN NOT NULL DEFAULT FALSE,
    is_editable        BOOLEAN NOT NULL DEFAULT TRUE,
    effective_from     DATE NOT NULL DEFAULT CURRENT_DATE,
    effective_to       DATE,
    version            INT NOT NULL DEFAULT 1 CHECK (version >= 1),
    remarks            TEXT,
    created_at         TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by         BIGINT,
    updated_at         TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by         BIGINT,
    deleted_at         TIMESTAMPTZ,
    deleted_by         BIGINT,
    CONSTRAINT chk_sch3_effective_dates CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT chk_sch3_no_self_parent CHECK (parent_id IS NULL OR parent_id <> id)
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_sch3_master_global_code
    ON public.schedule_iii_group_master (UPPER(code))
    WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_sch3_master_code ON public.schedule_iii_group_master (code);
CREATE INDEX IF NOT EXISTS idx_sch3_master_name ON public.schedule_iii_group_master (name);
CREATE INDEX IF NOT EXISTS idx_sch3_master_parent_id ON public.schedule_iii_group_master (parent_id);
CREATE INDEX IF NOT EXISTS idx_sch3_master_active ON public.schedule_iii_group_master (is_active);
CREATE INDEX IF NOT EXISTS idx_sch3_master_deleted_at ON public.schedule_iii_group_master (deleted_at);
CREATE INDEX IF NOT EXISTS idx_sch3_master_effective ON public.schedule_iii_group_master (effective_from, effective_to);
CREATE INDEX IF NOT EXISTS idx_sch3_type_div ON public.schedule_iii_group_master (schedule_type, schedule_division);
CREATE INDEX IF NOT EXISTS idx_sch3_master_comp ON public.schedule_iii_group_master (company_code);

-- 3. Costing Basis Master
CREATE TABLE IF NOT EXISTS public.costing_basis_master (
    id                      BIGSERIAL PRIMARY KEY,
    company_code            VARCHAR(100) NOT NULL DEFAULT 'GLOBAL',
    code                    VARCHAR(100) NOT NULL,
    name                    VARCHAR(255) NOT NULL,
    description             TEXT,
    parent_id               BIGINT REFERENCES public.costing_basis_master(id) ON DELETE RESTRICT,
    level                   INT NOT NULL DEFAULT 1 CHECK (level >= 1),
    display_order           INT NOT NULL DEFAULT 0,
    cost_nature             VARCHAR(30) NOT NULL CHECK (cost_nature IN ('Direct', 'Indirect')),
    cost_element            VARCHAR(50) NOT NULL CHECK (cost_element IN ('Material', 'Labour', 'Process / Machine', 'Overhead', 'Other')),
    cost_behavior           VARCHAR(30) NOT NULL CHECK (cost_behavior IN ('Fixed', 'Variable', 'Semi-variable', 'Not applicable')),
    functional_area         VARCHAR(50) NOT NULL CHECK (functional_area IN ('Production', 'Administration', 'Selling & Distribution', 'Finance', 'Other')),
    allocation_required     BOOLEAN NOT NULL DEFAULT FALSE,
    allocation_method       VARCHAR(60) DEFAULT 'Not applicable' CHECK (
        allocation_method IN (
            'Labour Hours', 'Machine Hours', 'Production Quantity',
            'Material Consumption', 'Revenue', 'Headcount', 'Area',
            'Activity Driver', 'Custom Percentage', 'Not applicable'
        )
    ),
    include_in_product_cost BOOLEAN NOT NULL DEFAULT TRUE,
    include_in_cost_sheet   BOOLEAN NOT NULL DEFAULT TRUE,
    is_active               BOOLEAN NOT NULL DEFAULT TRUE,
    is_system_defined       BOOLEAN NOT NULL DEFAULT FALSE,
    is_editable             BOOLEAN NOT NULL DEFAULT TRUE,
    effective_from          DATE NOT NULL DEFAULT CURRENT_DATE,
    effective_to            DATE,
    version                 INT NOT NULL DEFAULT 1 CHECK (version >= 1),
    remarks                 TEXT,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by              BIGINT,
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by              BIGINT,
    deleted_at              TIMESTAMPTZ,
    deleted_by              BIGINT,
    CONSTRAINT chk_cb_effective_dates CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT chk_cb_no_self_parent CHECK (parent_id IS NULL OR parent_id <> id),
    CONSTRAINT chk_cb_allocation_rule CHECK (
        (allocation_required = TRUE AND allocation_method IS NOT NULL AND allocation_method <> 'Not applicable')
        OR
        (allocation_required = FALSE AND (allocation_method IS NULL OR allocation_method = 'Not applicable'))
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_cb_master_global_code
    ON public.costing_basis_master (UPPER(code))
    WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_cb_master_code ON public.costing_basis_master (code);
CREATE INDEX IF NOT EXISTS idx_cb_master_name ON public.costing_basis_master (name);
CREATE INDEX IF NOT EXISTS idx_cb_master_parent_id ON public.costing_basis_master (parent_id);
CREATE INDEX IF NOT EXISTS idx_cb_master_active ON public.costing_basis_master (is_active);
CREATE INDEX IF NOT EXISTS idx_cb_master_deleted_at ON public.costing_basis_master (deleted_at);
CREATE INDEX IF NOT EXISTS idx_cb_master_effective ON public.costing_basis_master (effective_from, effective_to);
CREATE INDEX IF NOT EXISTS idx_cb_nature_element ON public.costing_basis_master (cost_nature, cost_element);
CREATE INDEX IF NOT EXISTS idx_cb_master_comp ON public.costing_basis_master (company_code);

-- ============================================================================
-- ROLLBACK SQL (Run ONLY if reverting Migration 010)
-- ============================================================================
-- DROP TABLE IF EXISTS public.costing_basis_master;
-- DROP TABLE IF EXISTS public.schedule_iii_group_master;
-- DROP TABLE IF EXISTS public.mis_master;
