with open(r'config\upload_centre.php', 'r', encoding='utf-8') as f:
    content = f.read()

target = """        case 'trial_balance':
            return "
                CREATE TABLE IF NOT EXISTS public.trial_balance (
                    id                          BIGSERIAL PRIMARY KEY,
                    customer_code               VARCHAR(100),
                    company_code                VARCHAR(100),
                    division_code               VARCHAR(100),
                    location_code               VARCHAR(100),
                    acc_code                    VARCHAR(100) NOT NULL,
                    description                 TEXT,
                    opening_balance             NUMERIC(15,4) DEFAULT 0,
                    opening_balance_sign_d_c    VARCHAR(10),
                    opening_debit_opening_credit NUMERIC(15,4) DEFAULT 0,
                    transacted_debit            NUMERIC(15,4) DEFAULT 0,
                    transacted_credit           NUMERIC(15,4) DEFAULT 0,
                    closing_balance             NUMERIC(15,4) DEFAULT 0,
                    closing_balance_sign_d_c    VARCHAR(10),
                    closing_debit_closing_credit NUMERIC(15,4) DEFAULT 0,
                    status                      VARCHAR(50) DEFAULT 'Active',
                    created_at                  TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
                    created_by                  BIGINT,
                    modified_at                 TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
                    modified_by                 BIGINT
                );
                CREATE INDEX IF NOT EXISTS idx_tb_acc ON public.trial_balance(acc_code);
            ";"""

replacement = target + """

        case 'pl_group_master':
        case 'pl_groups':
            return "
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
                CREATE UNIQUE INDEX IF NOT EXISTS uq_pl_group_comp_code ON public.pl_group_master(company_code, pl_group_code);
                CREATE INDEX IF NOT EXISTS idx_pl_group_comp ON public.pl_group_master(company_code);
                CREATE INDEX IF NOT EXISTS idx_pl_group_status ON public.pl_group_master(status);
            ";

        case 'nature_of_expense_master':
        case 'nature_of_expenses':
            return "
                CREATE TABLE IF NOT EXISTS public.nature_of_expense_master (
                    id                BIGSERIAL PRIMARY KEY,
                    customer_code     VARCHAR(100),
                    company_code      VARCHAR(100) NOT NULL,
                    division_code     VARCHAR(100),
                    location_code     VARCHAR(100),
                    expense_code      VARCHAR(100) NOT NULL,
                    nature_of_expense VARCHAR(255) NOT NULL,
                    expense_category  VARCHAR(100),
                    description       TEXT,
                    display_order     INT DEFAULT 0,
                    status            VARCHAR(50) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active', 'Inactive')),
                    created_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    created_by        BIGINT,
                    updated_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_by        BIGINT
                );
                CREATE UNIQUE INDEX IF NOT EXISTS uq_noe_comp_code ON public.nature_of_expense_master(company_code, expense_code);
                CREATE INDEX IF NOT EXISTS idx_noe_comp ON public.nature_of_expense_master(company_code);
                CREATE INDEX IF NOT EXISTS idx_noe_status ON public.nature_of_expense_master(status);
            ";

        case 'trial_balance_mappings':
            return "
                CREATE TABLE IF NOT EXISTS public.trial_balance_mappings (
                    id                    BIGSERIAL PRIMARY KEY,
                    customer_code         VARCHAR(100),
                    company_code          VARCHAR(100) NOT NULL,
                    division_code         VARCHAR(100),
                    location_code         VARCHAR(100),
                    period_id             BIGINT,
                    period_code           VARCHAR(50),
                    tb_id                 BIGINT,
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
                CREATE INDEX IF NOT EXISTS idx_tbm_comp_acc ON public.trial_balance_mappings(company_code, acc_code);
                CREATE INDEX IF NOT EXISTS idx_tbm_tb_id ON public.trial_balance_mappings(tb_id);
                CREATE INDEX IF NOT EXISTS idx_tbm_status ON public.trial_balance_mappings(mapping_status);
            ";"""

content_norm = content.replace('\r\n', '\n')
target_norm = target.replace('\r\n', '\n')
replacement_norm = replacement.replace('\r\n', '\n')

if target_norm in content_norm:
    new_content = content_norm.replace(target_norm, replacement_norm, 1)
    with open(r'config\upload_centre.php', 'w', encoding='utf-8', newline='\r\n') as f:
        f.write(new_content.replace('\n', '\r\n'))
    print("Updated config/upload_centre.php successfully")
else:
    print("Target not found in content_norm")

