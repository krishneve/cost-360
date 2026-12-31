-- =====================================================================
-- COST360 — MIGRATION 021: Raw Material Master Menu Navigation & RBAC
-- Registers `RAW_MATERIAL_MASTER` under top-level `MASTER_MANAGEMENT` menu.
-- TARGET: Central Platform Database ONLY (cost360-neon-local).
-- Does NOT modify `public.items` or customer databases.
-- Does NOT overwrite existing menu entries or unrelated role permissions.
-- Safe and idempotent to execute repeatedly.
-- =====================================================================

DO $$
DECLARE
    v_master_mgmt_id BIGINT;
    v_rm_menu_id     BIGINT;
    v_next_order     INT;
BEGIN
    SELECT menu_id INTO v_master_mgmt_id
    FROM public.menus
    WHERE menu_code = 'MASTER_MANAGEMENT'
    LIMIT 1;

    IF v_master_mgmt_id IS NULL THEN
        RAISE EXCEPTION 'Parent menu MASTER_MANAGEMENT not found.';
    END IF;

    SELECT menu_id INTO v_rm_menu_id
    FROM public.menus
    WHERE menu_code = 'RAW_MATERIAL_MASTER'
    LIMIT 1;

    IF v_rm_menu_id IS NULL THEN
        SELECT COALESCE(MAX(display_order), 0) + 1 INTO v_next_order
        FROM public.menus
        WHERE parent_menu_id = v_master_mgmt_id;

        INSERT INTO public.menus (
            parent_menu_id, menu_code, menu_name, route, icon,
            display_order, menu_type, status, created_at, updated_at
        )
        VALUES (
            v_master_mgmt_id, 'RAW_MATERIAL_MASTER', 'Raw Material Master',
            'master-management/raw-material-master', 'inventory',
            v_next_order, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
        )
        RETURNING menu_id INTO v_rm_menu_id;
    ELSE
        UPDATE public.menus
        SET parent_menu_id = v_master_mgmt_id,
            menu_name      = 'Raw Material Master',
            route          = 'master-management/raw-material-master',
            icon           = 'inventory',
            menu_type      = 'Submenu',
            status         = 'Active',
            updated_at     = CURRENT_TIMESTAMP
        WHERE menu_id = v_rm_menu_id;
    END IF;

    -- RBAC matrix aligned with implemented API capabilities (DELETE returns 405; soft deactivate uses can_edit):
    --   Roles 1 (Platform Admin), 2 (CMA Admin): View/Create/Edit/Download/Export/Print (can_delete = FALSE)
    --   Roles 4 (Customer Admin), 7 (CMA User):  View/Create/Edit/Download/Export/Print (can_delete = FALSE)
    --   Roles 3 (Customer Manager), 5 (Auditor): Read-only (View/Download/Export/Print)
    INSERT INTO public.role_menu (
        role_id, menu_id,
        can_view, can_create, can_edit, can_delete,
        can_upload, can_download, can_approve, can_export, can_print, can_configure,
        is_active
    )
    SELECT
        r.role_id, v_rm_menu_id,
        TRUE,
        CASE WHEN r.role_id IN (1, 2, 4, 7) THEN TRUE ELSE FALSE END,
        CASE WHEN r.role_id IN (1, 2, 4, 7) THEN TRUE ELSE FALSE END,
        FALSE,
        FALSE,
        TRUE,
        FALSE,
        TRUE,
        TRUE,
        FALSE,
        TRUE
    FROM public.roles r
    WHERE r.role_id IN (1, 2, 3, 4, 5, 7)
    ON CONFLICT (role_id, menu_id) DO UPDATE SET
        can_delete = FALSE;
END $$;
