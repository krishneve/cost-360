-- =====================================================================
-- COST360 — MIGRATION 013: Flat BOM Master Schema
-- Creates public.flat_bom in Customer Databases without altering or
-- dropping any existing tables or inserting dummy data.
-- =====================================================================

CREATE TABLE IF NOT EXISTS public.flat_bom (
    id                        BIGSERIAL PRIMARY KEY,
    company_code              VARCHAR(100),
    division_code             VARCHAR(100),
    location_code             VARCHAR(100),
    product_code              VARCHAR(100),
    plant                     VARCHAR(255),
    item_no                   VARCHAR(100) NOT NULL,
    item_code                 VARCHAR(100),
    item_desc                 TEXT,
    product_type              VARCHAR(100),
    party_name                VARCHAR(255),
    material_type             VARCHAR(100),
    job_work                  VARCHAR(100),
    automotive_non_automotive VARCHAR(100),
    rm_rate_per_kg            NUMERIC(14,4),
    gross_weight              NUMERIC(14,4),
    net_weight                NUMERIC(14,4),
    scrap_weight              NUMERIC(14,4),
    created_at                TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    created_by                BIGINT,
    modified_at               TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    modified_by               BIGINT
);

CREATE INDEX IF NOT EXISTS idx_flat_bom_company_code ON public.flat_bom (company_code);
CREATE INDEX IF NOT EXISTS idx_flat_bom_plant ON public.flat_bom (plant);
CREATE INDEX IF NOT EXISTS idx_flat_bom_product_type ON public.flat_bom (product_type);
CREATE INDEX IF NOT EXISTS idx_flat_bom_item_no ON public.flat_bom (item_no);
CREATE INDEX IF NOT EXISTS idx_flat_bom_item_code ON public.flat_bom (item_code);
CREATE INDEX IF NOT EXISTS idx_flat_bom_party_name ON public.flat_bom (party_name);
CREATE INDEX IF NOT EXISTS idx_flat_bom_org_item ON public.flat_bom (company_code, division_code, plant, item_no);
