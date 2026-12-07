-- =====================================================================
-- COST360 — CUSTOMER DB MIGRATION: 008_customer_db_masters_schema.sql
-- Applies to all Customer Dedicated Databases (cust<ID> / cost360_customer_cust<ID>).
-- Creates and harmonizes P&L Group Master, Cost Center Master,
-- Nature of Expense Master, Trial Balance, and Trial Balance Mappings.
-- =====================================================================

-- 0. TRIAL BALANCE (Ensure baseline table exists in empty customer DBs)
CREATE TABLE IF NOT EXISTS public.trial_balance (
    id                           BIGSERIAL PRIMARY KEY,
    customer_code                VARCHAR(100),
    company_code                 VARCHAR(100),
    division_code                VARCHAR(100),
    location_code                VARCHAR(100),
    acc_code                     VARCHAR(100) NOT NULL,
    description                  TEXT,
    opening_balance              NUMERIC(15,4) DEFAULT 0,
    opening_balance_sign_d_c     VARCHAR(10),
    opening_debit_opening_credit NUMERIC(15,4) DEFAULT 0,
    transacted_debit             NUMERIC(15,4) DEFAULT 0,
    transacted_credit            NUMERIC(15,4) DEFAULT 0,
    closing_balance              NUMERIC(15,4) DEFAULT 0,
    closing_balance_sign_d_c     VARCHAR(10),
    closing_debit_closing_credit NUMERIC(15,4) DEFAULT 0,
    status                       VARCHAR(50) DEFAULT 'Active',
    created_at                   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    created_by                   BIGINT,
    modified_at                  TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    modified_by                  BIGINT,
    period_id                    BIGINT,
    period_code                  VARCHAR(50)
);
CREATE INDEX IF NOT EXISTS idx_tb_acc ON public.trial_balance(acc_code);

-- 1. P&L GROUP MASTER
CREATE TABLE IF NOT EXISTS public.pl_group_master (
    id            BIGSERIAL PRIMARY KEY,
    customer_code VARCHAR(100),
    company_code  VARCHAR(100) NOT NULL,
    division_code VARCHAR(100),
    location_code VARCHAR(100),
    pl_group_code VARCHAR(100) NOT NULL,
    pl_group_name VARCHAR(255) NOT NULL,
    description   TEXT,
    display_order INT DEFAULT 0,
    status        VARCHAR(50) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active', 'Inactive')),
    created_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by    BIGINT,
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by    BIGINT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_pl_group_comp_code ON public.pl_group_master (company_code, pl_group_code);
CREATE INDEX IF NOT EXISTS idx_pl_group_comp ON public.pl_group_master (company_code);
CREATE INDEX IF NOT EXISTS idx_pl_group_status ON public.pl_group_master (status);


-- 2. COST CENTER MASTER (Enhance existing table)
CREATE TABLE IF NOT EXISTS public.cost_center_master (
    id                           BIGSERIAL PRIMARY KEY,
    customer_code                VARCHAR(100),
    company_code                 VARCHAR(100),
    division_code                VARCHAR(100),
    location_code                VARCHAR(100),
    cc_code                      VARCHAR(100) NOT NULL,
    cc_name                      VARCHAR(255),
    cost_center_code             VARCHAR(100),
    cost_center_name             VARCHAR(255),
    name                         VARCHAR(255),
    department                   VARCHAR(100),
    cc_type                      VARCHAR(100) DEFAULT 'Production',
    is_production                INT DEFAULT 1,
    shift_capacity_hrs_per_month NUMERIC(15,4) DEFAULT 0,
    shift_capacity_hrs_month     NUMERIC(15,4) DEFAULT 0,
    description                  TEXT,
    effective_from               DATE DEFAULT CURRENT_DATE,
    effective_to                 DATE,
    status                       VARCHAR(50) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active', 'Inactive')),
    created_at                   TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by                   BIGINT,
    modified_at                  TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    modified_by                  BIGINT,
    updated_at                   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    updated_by                   BIGINT
);

ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS description TEXT;
ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS effective_from DATE DEFAULT CURRENT_DATE;
ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS effective_to DATE;
ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS updated_by BIGINT;

CREATE INDEX IF NOT EXISTS idx_cc_master_cc_code ON public.cost_center_master (cc_code);
CREATE INDEX IF NOT EXISTS idx_cc_master_comp ON public.cost_center_master (company_code);
CREATE INDEX IF NOT EXISTS idx_cc_master_status ON public.cost_center_master (status);


-- 3. NATURE OF EXPENSE MASTER
CREATE TABLE IF NOT EXISTS public.nature_of_expense_master (
    id                BIGSERIAL PRIMARY KEY,
    customer_code     VARCHAR(100),
    company_code      VARCHAR(100) NOT NULL,
    division_code     VARCHAR(100),
    location_code     VARCHAR(100),
    expense_code      VARCHAR(100) NOT NULL,
    nature_of_expense VARCHAR(255) NOT NULL, -- e.g. Variable, Fixed, Semi-Variable
    expense_category  VARCHAR(100),           -- e.g. Direct Material, Direct Labour, Overheads, Admin, Selling, Finance
    description       TEXT,
    display_order     INT DEFAULT 0,
    status            VARCHAR(50) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active', 'Inactive')),
    created_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by        BIGINT,
    updated_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by        BIGINT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_noe_comp_code ON public.nature_of_expense_master (company_code, expense_code);
CREATE INDEX IF NOT EXISTS idx_noe_comp ON public.nature_of_expense_master (company_code);
CREATE INDEX IF NOT EXISTS idx_noe_status ON public.nature_of_expense_master (status);
CREATE INDEX IF NOT EXISTS idx_noe_nature ON public.nature_of_expense_master (nature_of_expense);


-- 4. TRIAL BALANCE MAPPINGS (Multi-Granularity 1:Many Mapping Engine)
CREATE TABLE IF NOT EXISTS public.trial_balance_mappings (
    id                    BIGSERIAL PRIMARY KEY,
    customer_code         VARCHAR(100),
    company_code          VARCHAR(100) NOT NULL,
    division_code         VARCHAR(100),
    location_code         VARCHAR(100),
    period_id             BIGINT,
    period_code           VARCHAR(50),
    tb_id                 BIGINT REFERENCES public.trial_balance(id) ON DELETE CASCADE,
    acc_code              VARCHAR(100) NOT NULL,
    pl_group_id           BIGINT REFERENCES public.pl_group_master(id) ON DELETE RESTRICT,
    cost_center_id        BIGINT REFERENCES public.cost_center_master(id) ON DELETE RESTRICT,
    expense_id            BIGINT REFERENCES public.nature_of_expense_master(id) ON DELETE RESTRICT,
    allocation_ratio      NUMERIC(14,10) NOT NULL DEFAULT 1.0000000000,
    allocation_percentage NUMERIC(7,4) DEFAULT 100.0000,
    allocated_amount      NUMERIC(15,4) DEFAULT 0.0000,
    mapping_status        VARCHAR(50) NOT NULL DEFAULT 'Mapped' CHECK (mapping_status IN ('Mapped', 'Unmapped', 'Pending', 'Invalid')),
    version               INT NOT NULL DEFAULT 1,
    effective_from        DATE DEFAULT CURRENT_DATE,
    effective_to          DATE,
    notes                 TEXT,
    is_active             BOOLEAN NOT NULL DEFAULT TRUE,
    created_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by            BIGINT,
    updated_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by            BIGINT
);

CREATE INDEX IF NOT EXISTS idx_tbm_comp_acc ON public.trial_balance_mappings (company_code, acc_code);
CREATE INDEX IF NOT EXISTS idx_tbm_tb_id ON public.trial_balance_mappings (tb_id);
CREATE INDEX IF NOT EXISTS idx_tbm_pl_group ON public.trial_balance_mappings (pl_group_id);
CREATE INDEX IF NOT EXISTS idx_tbm_cost_center ON public.trial_balance_mappings (cost_center_id);
CREATE INDEX IF NOT EXISTS idx_tbm_expense ON public.trial_balance_mappings (expense_id);
CREATE INDEX IF NOT EXISTS idx_tbm_status ON public.trial_balance_mappings (mapping_status);
