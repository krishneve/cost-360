-- =====================================================================
-- COST360 — MIGRATION 017: Product Master Menu Navigation & RBAC
-- Registers `PRODUCT_MASTER` under top-level `MASTER_MANAGEMENT` menu.
-- TARGET: Central Platform Database ONLY (cost360-neon-local).
-- Does NOT modify database table schemas or customer databases.
-- Safe and idempotent to execute more than once.
-- =====================================================================

DO $$
DECLARE
    v_master_mgmt_id BIGINT;
    v_pm_menu_id     BIGINT;
    v_next_order     INT;
BEGIN
    SELECT menu_id INTO v_master_mgmt_id
    FROM public.menus
    WHERE menu_code = 'MASTER_MANAGEMENT'
    LIMIT 1;

    IF v_master_mgmt_id IS NULL THEN
        RAISE EXCEPTION 'Parent menu MASTER_MANAGEMENT not found.';
    END IF;

    SELECT menu_id INTO v_pm_menu_id
    FROM public.menus
    WHERE menu_code = 'PRODUCT_MASTER'
    LIMIT 1;

    IF v_pm_menu_id IS NULL THEN
        SELECT COALESCE(MAX(display_order), 0) + 1 INTO v_next_order
        FROM public.menus
        WHERE parent_menu_id = v_master_mgmt_id;

        INSERT INTO public.menus (
            parent_menu_id, menu_code, menu_name, route, icon,
            display_order, menu_type, status, created_at, updated_at
        )
        VALUES (
            v_master_mgmt_id, 'PRODUCT_MASTER', 'Product Master',
            'master-management/product-master', 'inventory',
            v_next_order, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
        )
        RETURNING menu_id INTO v_pm_menu_id;
    ELSE
        UPDATE public.menus
        SET parent_menu_id = v_master_mgmt_id,
            menu_name      = 'Product Master',
            route          = 'master-management/product-master',
            icon           = 'inventory',
            menu_type      = 'Submenu',
            status         = 'Active',
            updated_at     = CURRENT_TIMESTAMP
        WHERE menu_id = v_pm_menu_id;
    END IF;

    -- RBAC matrix matching PL_GROUP_MASTER & ROUTING_MASTER (delete disabled in Phase 3/4)
    -- Roles 1 (Platform Admin), 2 (CMA Admin), 4 (Customer Admin), 7 (CMA User): View/Create/Edit
    INSERT INTO public.role_menu (
        role_id, menu_id,
        can_view, can_create, can_edit, can_delete,
        can_upload, can_download, can_approve, can_export, can_print, can_configure,
        is_active
    )
    SELECT
        r.role_id, v_pm_menu_id,
        TRUE,
        CASE WHEN r.role_id IN (1, 2, 4, 7) THEN TRUE ELSE FALSE END,
        CASE WHEN r.role_id IN (1, 2, 4, 7) THEN TRUE ELSE FALSE END,
        FALSE,
        FALSE, TRUE, FALSE, TRUE, TRUE, FALSE,
        TRUE
    FROM public.roles r
    WHERE r.role_id IN (1, 2, 3, 4, 5, 7)
    ON CONFLICT (role_id, menu_id) DO UPDATE SET
        can_view     = EXCLUDED.can_view,
        can_create   = EXCLUDED.can_create,
        can_edit     = EXCLUDED.can_edit,
        can_delete   = FALSE,
        can_download = TRUE,
        can_export   = TRUE,
        can_print    = TRUE,
        is_active    = TRUE;
END $$;
