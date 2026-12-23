-- =====================================================================
-- COST360 — MIGRATION 015: Register Sales Dataset in Upload Centre
-- TARGET: Central Platform Database ONLY (cost360-neon-local).
-- Does NOT modify `public.sales` in customer databases or unrelated datasets.
-- Safe and idempotent to execute more than once.
-- =====================================================================

DO $$
DECLARE
    v_target_entity_id BIGINT;
    v_master_group_id  BIGINT;
    v_sub_cat_id       BIGINT;
BEGIN
    -- 1. Register target_entity for `sales`
    SELECT id INTO v_target_entity_id
    FROM public.target_entities
    WHERE LOWER(table_name) = 'sales'
    LIMIT 1;

    IF v_target_entity_id IS NULL THEN
        INSERT INTO public.target_entities (entity_name, table_name, description, status)
        VALUES ('sales', 'sales', 'Customer Sales and Invoice Line Items', 'Active')
        RETURNING id INTO v_target_entity_id;
    ELSE
        UPDATE public.target_entities
        SET status = 'Active',
            description = COALESCE(NULLIF(description, ''), 'Customer Sales and Invoice Line Items')
        WHERE id = v_target_entity_id;
    END IF;

    -- 2. Register Master Group for Sales
    SELECT id INTO v_master_group_id
    FROM public.master_groups
    WHERE UPPER(code) = 'SALES'
    LIMIT 1;

    IF v_master_group_id IS NULL THEN
        INSERT INTO public.master_groups (name, code, description, status)
        VALUES ('Sales', 'SALES', 'Customer Sales and Invoice Transactions', 'Active')
        RETURNING id INTO v_master_group_id;
    ELSE
        UPDATE public.master_groups
        SET name = 'Sales', status = 'Active'
        WHERE id = v_master_group_id;
    END IF;

    -- 3. Register Sub-Category for Sales (10_SALES -> public.sales)
    SELECT id INTO v_sub_cat_id
    FROM public.sub_categories
    WHERE UPPER(code) = '10_SALES'
    LIMIT 1;

    IF v_sub_cat_id IS NULL THEN
        INSERT INTO public.sub_categories (master_group_id, name, code, target_entity_id, status)
        VALUES (v_master_group_id, 'Sales', '10_SALES', v_target_entity_id, 'Active')
        RETURNING id INTO v_sub_cat_id;
    ELSE
        UPDATE public.sub_categories
        SET master_group_id  = v_master_group_id,
            name             = 'Sales',
            target_entity_id = v_target_entity_id,
            status           = 'Active'
        WHERE id = v_sub_cat_id;
    END IF;
END $$;
