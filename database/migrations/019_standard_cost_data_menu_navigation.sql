-- =====================================================================
-- COST360 — MIGRATION 019: Standard Cost Data Menu Navigation & RBAC
-- Registers `STANDARD_COST_DATA` under top-level `COSTING` menu.
-- TARGET: Central Platform Database ONLY (cost360-neon-local).
-- Does NOT modify Product Master, Routing Master, or Sales Master schemas.
-- Does NOT create any duplicate consolidated table.
-- Safe and idempotent to execute repeatedly.
-- =====================================================================

DO $$
DECLARE
    v_costing_id  BIGINT;
    v_scd_menu_id BIGINT;
    v_next_order  INT;
BEGIN
    SELECT menu_id INTO v_costing_id
    FROM public.menus
    WHERE menu_code = 'COSTING'
    LIMIT 1;

    IF v_costing_id IS NULL THEN
        RAISE EXCEPTION 'Parent menu COSTING not found.';
    END IF;

    -- Ensure parent COSTING menu is Active so STANDARD_COST_DATA is visible in the sidebar
    UPDATE public.menus
    SET status = 'Active',
        updated_at = CURRENT_TIMESTAMP
    WHERE menu_id = v_costing_id
      AND COALESCE(status, '') <> 'Active';

    SELECT menu_id INTO v_scd_menu_id
    FROM public.menus
    WHERE menu_code = 'STANDARD_COST_DATA'
    LIMIT 1;

    IF v_scd_menu_id IS NULL THEN
        SELECT COALESCE(MAX(display_order), 0) + 1 INTO v_next_order
        FROM public.menus
        WHERE parent_menu_id = v_costing_id;

        INSERT INTO public.menus (
            parent_menu_id, menu_code, menu_name, route, icon,
            display_order, menu_type, status, created_at, updated_at
        )
        VALUES (
            v_costing_id, 'STANDARD_COST_DATA', 'Standard Cost Data',
            'costing/standard-cost-data', 'table_chart',
            v_next_order, 'Submenu', 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
        )
        RETURNING menu_id INTO v_scd_menu_id;
    ELSE
        UPDATE public.menus
        SET parent_menu_id = v_costing_id,
            menu_name      = 'Standard Cost Data',
            route          = 'costing/standard-cost-data',
            icon           = 'table_chart',
            menu_type      = 'Submenu',
            status         = 'Active',
            updated_at     = CURRENT_TIMESTAMP
        WHERE menu_id = v_scd_menu_id;
    END IF;

    -- Read-only consolidated view RBAC:
    --   Role 2 (CMA_ADMIN): View/Download/Export/Print
    --   Role 4 (CUSTOMER_ADMIN): View/Download/Export/Print
    --   Role 5 (AUDITOR): Read-only (View/Print)
    INSERT INTO public.role_menu (
        role_id, menu_id,
        can_view, can_create, can_edit, can_delete,
        can_upload, can_download, can_approve, can_export, can_print, can_configure,
        is_active
    )
    SELECT
        r.role_id, v_scd_menu_id,
        TRUE, FALSE, FALSE, FALSE,
        FALSE,
        CASE WHEN r.role_id IN (2, 4) THEN TRUE ELSE FALSE END,
        FALSE,
        CASE WHEN r.role_id IN (2, 4) THEN TRUE ELSE FALSE END,
        TRUE, FALSE,
        TRUE
    FROM public.roles r
    WHERE r.role_id IN (2, 4, 5)
    ON CONFLICT (role_id, menu_id) DO UPDATE SET
        can_view      = TRUE,
        can_create    = FALSE,
        can_edit      = FALSE,
        can_delete    = FALSE,
        can_upload    = FALSE,
        can_download  = EXCLUDED.can_download,
        can_approve   = FALSE,
        can_export    = EXCLUDED.can_export,
        can_print     = TRUE,
        can_configure = FALSE,
        is_active     = TRUE;
END $$;
