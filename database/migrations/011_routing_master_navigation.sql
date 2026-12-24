-- =====================================================================
-- COST360 — MIGRATION 011: Routing Master Frontend Navigation & RBAC
-- Registers 'Routing Master' under 'Master Management' in public.menus
-- and grants default RBAC permissions in public.role_menu.
-- =====================================================================

DO $$
DECLARE
    v_master_mgmt_id BIGINT;
    v_routing_menu_id BIGINT;
BEGIN
    -- 1. Ensure Parent Menu 'MASTER_MANAGEMENT' exists
    SELECT menu_id INTO v_master_mgmt_id
    FROM public.menus
    WHERE menu_code = 'MASTER_MANAGEMENT'
    LIMIT 1;

    IF v_master_mgmt_id IS NULL THEN
        INSERT INTO public.menus (parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status, created_at, updated_at)
        VALUES (NULL, 'MASTER_MANAGEMENT', 'Master Management', 'master-management', 'business', 13, 'Module', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        RETURNING menu_id INTO v_master_mgmt_id;
    END IF;

    -- 2. Register or Update 'ROUTING_MASTER' Submenu
    SELECT menu_id INTO v_routing_menu_id
    FROM public.menus
    WHERE menu_code = 'ROUTING_MASTER'
    LIMIT 1;

    IF v_routing_menu_id IS NULL THEN
        INSERT INTO public.menus (parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status, created_at, updated_at)
        VALUES (v_master_mgmt_id, 'ROUTING_MASTER', 'Routing Master', 'master-management/routing', 'list', 9, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        RETURNING menu_id INTO v_routing_menu_id;
    ELSE
        UPDATE public.menus
        SET parent_menu_id = v_master_mgmt_id,
            menu_name      = 'Routing Master',
            route          = 'master-management/routing',
            icon           = 'list',
            display_order  = 9,
            menu_type      = 'Submenu',
            status         = 'Active',
            updated_at     = CURRENT_TIMESTAMP
        WHERE menu_id = v_routing_menu_id;
    END IF;

    -- 3. Allocate RBAC permissions matching Master Management standards
    -- Platform Admin (1) & CMA Admin (2): Full CRUD + Export
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT r.role_id, v_routing_menu_id, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE
    FROM public.roles r
    WHERE r.role_id IN (1, 2)
    ON CONFLICT (role_id, menu_id) DO UPDATE
    SET can_view = TRUE, can_create = TRUE, can_edit = TRUE, can_delete = TRUE, can_export = TRUE, is_active = TRUE;

    -- Customer Admin (4) & CMA User (7): View, Create, Edit, Export
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT r.role_id, v_routing_menu_id, TRUE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.roles r
    WHERE r.role_id IN (4, 7)
    ON CONFLICT (role_id, menu_id) DO UPDATE
    SET can_view = TRUE, can_create = TRUE, can_edit = TRUE, can_delete = FALSE, can_export = TRUE, is_active = TRUE;

    -- Customer Management User (3) & Auditor / Reviewer (5): View & Export only
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT r.role_id, v_routing_menu_id, TRUE, FALSE, FALSE, FALSE, FALSE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.roles r
    WHERE r.role_id IN (3, 5)
    ON CONFLICT (role_id, menu_id) DO UPDATE
    SET can_view = TRUE, can_create = FALSE, can_edit = FALSE, can_delete = FALSE, can_export = TRUE, is_active = TRUE;
END $$;
