-- =====================================================================
-- COST360 — MIGRATION 022: Register Raw Material Master in Upload Centre
-- TARGET: Central Platform Database ONLY (cost360-neon-local).
-- Reuses existing `public.target_entities` ('items') and existing
-- `public.master_groups` ('ITEM_PRODUCT_MASTER').
-- Registers a distinct `public.sub_categories` row ('RAW_MATERIAL_MASTER')
-- so saved mappings and workflow tracking remain isolated from
-- `01_ITEM_PRODUCT_MASTER`.
-- Does NOT create any duplicate table or modify `public.items`.
-- Safe and idempotent to execute repeatedly.
-- =====================================================================

DO $$
DECLARE
    v_target_entity_id BIGINT;
    v_master_group_id  BIGINT;
    v_sub_cat_id       BIGINT;
BEGIN
    SELECT id INTO v_target_entity_id
    FROM public.target_entities
    WHERE LOWER(table_name) = 'items'
    LIMIT 1;

    IF v_target_entity_id IS NULL THEN
        INSERT INTO public.target_entities (entity_name, table_name, description, status)
        VALUES ('item_master_product_master', 'items', 'Item Master and Product Master combined', 'Active')
        RETURNING id INTO v_target_entity_id;
    END IF;

    SELECT id INTO v_master_group_id
    FROM public.master_groups
    WHERE UPPER(code) = 'ITEM_PRODUCT_MASTER'
    LIMIT 1;

    IF v_master_group_id IS NULL THEN
        INSERT INTO public.master_groups (name, code, description, status)
        VALUES ('Item Master & Product Master', 'ITEM_PRODUCT_MASTER', 'Item and product master definitions', 'Active')
        RETURNING id INTO v_master_group_id;
    END IF;

    SELECT id INTO v_sub_cat_id
    FROM public.sub_categories
    WHERE UPPER(code) = 'RAW_MATERIAL_MASTER'
    LIMIT 1;

    IF v_sub_cat_id IS NULL THEN
        INSERT INTO public.sub_categories (master_group_id, name, code, target_entity_id, status)
        VALUES (v_master_group_id, 'Raw Material Master', 'RAW_MATERIAL_MASTER', v_target_entity_id, 'Active')
        RETURNING id INTO v_sub_cat_id;
    ELSE
        UPDATE public.sub_categories
        SET master_group_id  = v_master_group_id,
            name             = 'Raw Material Master',
            target_entity_id = v_target_entity_id,
            status           = 'Active'
        WHERE id = v_sub_cat_id;
    END IF;
END $$;
