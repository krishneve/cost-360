-- =====================================================================
-- COST360 — MIGRATION 010: Routing Master Schema (16-Column Final Design)
-- Safely ensures public.routing contains strictly id (PK) + 15 required
-- business/audit columns without dropping or truncating existing data.
-- =====================================================================

CREATE TABLE IF NOT EXISTS public.routing (
    id            BIGSERIAL PRIMARY KEY,
    company_code  VARCHAR(100),
    division_code VARCHAR(100),
    location_code VARCHAR(100),
    product_code  VARCHAR(100),
    item_no       VARCHAR(100),
    item_code     VARCHAR(100),
    item_desc     TEXT,
    op_no         INT,
    op_name       VARCHAR(255),
    op_time       NUMERIC(12,4),
    plant_name    VARCHAR(255),
    created_at    TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    created_by    BIGINT,
    modified_at   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    modified_by   BIGINT
);

ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS company_code VARCHAR(100);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS division_code VARCHAR(100);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS location_code VARCHAR(100);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS product_code VARCHAR(100);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS item_no VARCHAR(100);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS item_code VARCHAR(100);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS item_desc TEXT;
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_no INT;
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_name VARCHAR(255);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_time NUMERIC(12,4);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS plant_name VARCHAR(255);
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS created_by BIGINT;
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS modified_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS modified_by BIGINT;

DO $$
DECLARE
    v_col TEXT;
BEGIN
    FOREACH v_col IN ARRAY ARRAY['item_code', 'product_code'] LOOP
        IF EXISTS (
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = 'public'
              AND table_name = 'routing'
              AND column_name = v_col
              AND is_nullable = 'NO'
        ) THEN
            EXECUTE format('ALTER TABLE public.routing ALTER COLUMN %I DROP NOT NULL', v_col);
        END IF;
    END LOOP;
END $$;

CREATE INDEX IF NOT EXISTS idx_routing_product_code ON public.routing (product_code);
CREATE INDEX IF NOT EXISTS idx_routing_company_code ON public.routing (company_code);
CREATE INDEX IF NOT EXISTS idx_routing_item_no ON public.routing (item_no);
CREATE INDEX IF NOT EXISTS idx_routing_item_code ON public.routing (item_code);
CREATE INDEX IF NOT EXISTS idx_routing_op_no ON public.routing (op_no);
CREATE INDEX IF NOT EXISTS idx_routing_org_item ON public.routing (company_code, division_code, location_code, product_code, item_no);
