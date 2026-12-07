-- =====================================================================
-- COST360 — MIGRATION 009: Master Management Frontend Navigation & Hierarchy
-- Creates dedicated top-level 'Master Management' parent menu and re-parents
-- P&L Group, Cost Center, Nature of Expense, and Trial Balance Mapping masters.
-- =====================================================================

DO $$
DECLARE
    v_master_mgmt_id BIGINT;
BEGIN
    -- 1. Ensure Top-Level Parent Menu 'Master Management' exists
    IF NOT EXISTS (SELECT 1 FROM public.menus WHERE menu_code = 'MASTER_MANAGEMENT') THEN
        INSERT INTO public.menus (parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status, created_at, updated_at)
        VALUES (NULL, 'MASTER_MANAGEMENT', 'Master Management', 'master-management', 'business', 13, 'Module', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        RETURNING menu_id INTO v_master_mgmt_id;
    ELSE
        SELECT menu_id INTO v_master_mgmt_id FROM public.menus WHERE menu_code = 'MASTER_MANAGEMENT' LIMIT 1;
        UPDATE public.menus
        SET menu_name = 'Master Management',
            route = 'master-management',
            icon = 'business',
            display_order = 13,
            menu_type = 'Module',
            status = 'Active',
            updated_at = CURRENT_TIMESTAMP
        WHERE menu_id = v_master_mgmt_id;
    END IF;

    -- 2. Update P&L Group Master to nest under Master Management
    UPDATE public.menus
    SET parent_menu_id = v_master_mgmt_id,
        menu_name = 'P&L Group Master',
        route = 'master-management/pl-groups',
        icon = 'list',
        display_order = 1,
        status = 'Active',
        updated_at = CURRENT_TIMESTAMP
    WHERE menu_code = 'PL_GROUP_MASTER';

    -- 3. Update Cost Center Master to nest under Master Management
    UPDATE public.menus
    SET parent_menu_id = v_master_mgmt_id,
        menu_name = 'Cost Center Master',
        route = 'master-management/cost-centers',
        icon = 'calculator',
        display_order = 2,
        status = 'Active',
        updated_at = CURRENT_TIMESTAMP
    WHERE menu_code = 'COST_CENTER_MASTER';

    -- 4. Update Nature of Expense Master to nest under Master Management
    UPDATE public.menus
    SET parent_menu_id = v_master_mgmt_id,
        menu_name = 'Nature of Expense Master',
        route = 'master-management/nature-of-expenses',
        icon = 'tag',
        display_order = 3,
        status = 'Active',
        updated_at = CURRENT_TIMESTAMP
    WHERE menu_code = 'NATURE_OF_EXPENSE_MASTER';

    -- 5. Update Trial Balance Mapping to nest under Master Management
    UPDATE public.menus
    SET parent_menu_id = v_master_mgmt_id,
        menu_name = 'Trial Balance Mapping',
        route = 'master-management/tb-mapping',
        icon = 'assessment',
        display_order = 4,
        status = 'Active',
        updated_at = CURRENT_TIMESTAMP
    WHERE menu_code = 'TB_MAPPING_MASTER';

    -- 6. Allocate RBAC permissions for parent 'MASTER_MANAGEMENT' menu
    -- Platform Admin (1) & CMA Admin (2)
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT r.role_id, v_master_mgmt_id, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE
    FROM public.roles r
    WHERE r.role_id IN (1, 2)
    ON CONFLICT (role_id, menu_id) DO UPDATE
    SET can_view = TRUE, can_create = TRUE, can_edit = TRUE, can_delete = TRUE, is_active = TRUE;

    -- Customer Admin (4) & CMA User (7)
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT r.role_id, v_master_mgmt_id, TRUE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.roles r
    WHERE r.role_id IN (4, 7)
    ON CONFLICT (role_id, menu_id) DO UPDATE
    SET can_view = TRUE, can_create = TRUE, can_edit = TRUE, can_delete = FALSE, is_active = TRUE;

    -- Auditor / Reviewer (5) & Customer Management User (3)
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT r.role_id, v_master_mgmt_id, TRUE, FALSE, FALSE, FALSE, FALSE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.roles r
    WHERE r.role_id IN (3, 5)
    ON CONFLICT (role_id, menu_id) DO UPDATE
    SET can_view = TRUE, can_create = FALSE, can_edit = FALSE, can_delete = FALSE, is_active = TRUE;

END $$;

