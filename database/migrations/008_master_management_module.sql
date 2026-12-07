-- =====================================================================
-- COST360 — MIGRATION 008: Master Management Module & Trial Balance Mapping
-- Registers P&L Group, Cost Center, and Nature of Expense master menus,
-- establishes Customer DB schemas, and configures RBAC permissions.
-- =====================================================================

-- =====================================================================
-- 1. GLOBAL DB: MENU REGISTRATION
-- =====================================================================
DO $$
DECLARE
    v_data_mgmt_id BIGINT;
    v_costing_id   BIGINT;
    v_parent_id    BIGINT;
BEGIN
    -- Locate parent menu (DATA_MANAGEMENT or COSTING)
    SELECT menu_id INTO v_data_mgmt_id FROM public.menus WHERE menu_code = 'DATA_MANAGEMENT' LIMIT 1;
    SELECT menu_id INTO v_costing_id FROM public.menus WHERE menu_code = 'COSTING' LIMIT 1;
    v_parent_id := COALESCE(v_data_mgmt_id, v_costing_id);

    -- 1. P&L Group Master Menu
    IF NOT EXISTS (SELECT 1 FROM public.menus WHERE menu_code = 'PL_GROUP_MASTER') THEN
        INSERT INTO public.menus (parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status, created_at, updated_at)
        VALUES (v_parent_id, 'PL_GROUP_MASTER', 'P&L Group Master', 'api/masters_api.php?module=pl-groups', 'layers', 30, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
    END IF;

    -- 2. Cost Center Master Menu
    IF NOT EXISTS (SELECT 1 FROM public.menus WHERE menu_code = 'COST_CENTER_MASTER') THEN
        INSERT INTO public.menus (parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status, created_at, updated_at)
        VALUES (v_parent_id, 'COST_CENTER_MASTER', 'Cost Center Master', 'api/masters_api.php?module=cost-centers', 'briefcase', 31, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
    END IF;

    -- 3. Nature of Expense Master Menu
    IF NOT EXISTS (SELECT 1 FROM public.menus WHERE menu_code = 'NATURE_OF_EXPENSE_MASTER') THEN
        INSERT INTO public.menus (parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status, created_at, updated_at)
        VALUES (v_parent_id, 'NATURE_OF_EXPENSE_MASTER', 'Nature of Expense Master', 'api/masters_api.php?module=nature-of-expenses', 'tag', 32, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
    END IF;

    -- 4. Trial Balance Mapping Menu
    IF NOT EXISTS (SELECT 1 FROM public.menus WHERE menu_code = 'TB_MAPPING_MASTER') THEN
        INSERT INTO public.menus (parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status, created_at, updated_at)
        VALUES (v_parent_id, 'TB_MAPPING_MASTER', 'Trial Balance Mapping', 'api/tb_mapping_api.php', 'git-merge', 33, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
    END IF;

    -- =====================================================================
    -- 2. GLOBAL DB: RBAC PERMISSIONS ALLOCATION
    -- =====================================================================
    -- Grant permissions to Platform Admin (1), CMA Admin (2), Customer Admin (4), CMA User (7)
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT r.role_id, m.menu_id, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE, TRUE
    FROM public.roles r
    CROSS JOIN public.menus m
    WHERE r.role_id IN (1, 2)
      AND m.menu_code IN ('PL_GROUP_MASTER', 'COST_CENTER_MASTER', 'NATURE_OF_EXPENSE_MASTER', 'TB_MAPPING_MASTER')
    ON CONFLICT (role_id, menu_id) DO UPDATE SET can_view = TRUE, can_create = TRUE, can_edit = TRUE, can_delete = TRUE, is_active = TRUE;

    -- Customer Admin (4): can view, create, edit, download, export
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT 4, m.menu_id, TRUE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.menus m
    WHERE m.menu_code IN ('PL_GROUP_MASTER', 'COST_CENTER_MASTER', 'NATURE_OF_EXPENSE_MASTER', 'TB_MAPPING_MASTER')
    ON CONFLICT (role_id, menu_id) DO UPDATE SET can_view = TRUE, can_create = TRUE, can_edit = TRUE, is_active = TRUE;

    -- Customer Manager (3): can view, download, export
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT 3, m.menu_id, TRUE, FALSE, FALSE, FALSE, FALSE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.menus m
    WHERE m.menu_code IN ('PL_GROUP_MASTER', 'COST_CENTER_MASTER', 'NATURE_OF_EXPENSE_MASTER', 'TB_MAPPING_MASTER')
    ON CONFLICT (role_id, menu_id) DO UPDATE SET can_view = TRUE, is_active = TRUE;

    -- Auditor (5): can view, export, print only
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT 5, m.menu_id, TRUE, FALSE, FALSE, FALSE, FALSE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.menus m
    WHERE m.menu_code IN ('PL_GROUP_MASTER', 'COST_CENTER_MASTER', 'NATURE_OF_EXPENSE_MASTER', 'TB_MAPPING_MASTER')
    ON CONFLICT (role_id, menu_id) DO UPDATE SET can_view = TRUE, is_active = TRUE;

    -- CMA User (7): can view, create, edit, download, export
    INSERT INTO public.role_menu (role_id, menu_id, can_view, can_create, can_edit, can_delete, can_upload, can_download, can_approve, can_export, can_print, can_configure, is_active)
    SELECT 7, m.menu_id, TRUE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE, TRUE, FALSE, TRUE
    FROM public.menus m
    WHERE m.menu_code IN ('PL_GROUP_MASTER', 'COST_CENTER_MASTER', 'NATURE_OF_EXPENSE_MASTER', 'TB_MAPPING_MASTER')
    ON CONFLICT (role_id, menu_id) DO UPDATE SET can_view = TRUE, can_create = TRUE, can_edit = TRUE, is_active = TRUE;

END $$;

