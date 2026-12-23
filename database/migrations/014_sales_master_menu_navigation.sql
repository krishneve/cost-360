-- =====================================================================
-- COST360 — MIGRATION 014: Sales Master Menu Navigation & RBAC
-- Registers `SALES_MASTER` under top-level `MASTER_MANAGEMENT` menu.
-- TARGET: Central Platform Database ONLY (cost360-neon-local).
-- Does NOT modify existing menu items or customer databases.
-- Safe and idempotent to execute more than once.
-- =====================================================================

DO $$
DECLARE
    v_master_mgmt_id BIGINT;
    v_sales_menu_id  BIGINT;
    v_next_order     INT;
BEGIN
    -- 1. Locate existing 'Master Management' parent menu
    SELECT menu_id INTO v_master_mgmt_id
    FROM public.menus
    WHERE menu_code = 'MASTER_MANAGEMENT'
    LIMIT 1;

    IF v_master_mgmt_id IS NULL THEN
        RAISE EXCEPTION 'Parent menu MASTER_MANAGEMENT not found. Run migration 009 first.';
    END IF;

    -- 2. Register or update 'Sales Master' child menu item (appended after existing items)
    SELECT menu_id INTO v_sales_menu_id
    FROM public.menus
    WHERE menu_code = 'SALES_MASTER'
    LIMIT 1;

    IF v_sales_menu_id IS NULL THEN
        SELECT COALESCE(MAX(display_order), 0) + 1 INTO v_next_order
        FROM public.menus
        WHERE parent_menu_id = v_master_mgmt_id;

        INSERT INTO public.menus (
            parent_menu_id, menu_code, menu_name, route, icon,
            display_order, menu_type, status, created_at, updated_at
        )
        VALUES (
            v_master_mgmt_id, 'SALES_MASTER', 'Sales Master',
            'master-management/sales-master', 'inventory',
            v_next_order, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
        )
        RETURNING menu_id INTO v_sales_menu_id;
    ELSE
        UPDATE public.menus
        SET parent_menu_id = v_master_mgmt_id,
            menu_name      = 'Sales Master',
            route          = 'master-management/sales-master',
            icon           = 'inventory',
            menu_type      = 'Submenu',
            status         = 'Active',
            updated_at     = CURRENT_TIMESTAMP
        WHERE menu_id = v_sales_menu_id;
    END IF;

    -- 3. Allocate RBAC permissions for SALES_MASTER (read-only phase: view/download/export/print)
    INSERT INTO public.role_menu (
        role_id, menu_id,
        can_view, can_create, can_edit, can_delete,
        can_upload, can_download, can_approve, can_export, can_print, can_configure,
        is_active
    )
    SELECT
        r.role_id, v_sales_menu_id,
        TRUE, FALSE, FALSE, FALSE,
        FALSE, TRUE, FALSE, TRUE, TRUE, FALSE,
        TRUE
    FROM public.roles r
    WHERE r.role_id IN (1, 2, 3, 4, 5, 7)
    ON CONFLICT (role_id, menu_id) DO UPDATE SET
        can_view      = TRUE,
        can_download  = TRUE,
        can_export    = TRUE,
        can_print     = TRUE,
        is_active     = TRUE;

END $$;
