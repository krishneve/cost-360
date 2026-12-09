-- =====================================================================
-- COST360 — PHASE 3.4: INDIVIDUAL ENTRY-LEVEL COST CENTRE ALLOCATIONS
-- Migration: 008_individual_entry_allocations.sql
-- Enables persistent, independent Cost Centre percentage splits for
-- individual Quantity Reco source transactions.
-- =====================================================================

CREATE TABLE IF NOT EXISTS public.quantity_reco_entry_allocations (
    entry_alloc_id BIGSERIAL PRIMARY KEY,
    plant_id BIGINT NOT NULL REFERENCES public.plants(plant_id) ON DELETE CASCADE,
    period_id BIGINT NOT NULL REFERENCES public.periods(period_id) ON DELETE CASCADE,
    source_txn_id BIGINT NOT NULL REFERENCES public.quantity_reco_source_transactions(source_txn_id) ON DELETE CASCADE,
    target_cost_centre_id BIGINT NOT NULL REFERENCES public.cost_center_master(id) ON DELETE CASCADE,
    allocation_percentage NUMERIC(7,4) NOT NULL, -- e.g. 50.0000 = 50.00%
    allocation_ratio NUMERIC(14,10) NOT NULL,    -- e.g. 0.5000000000
    allocated_amount NUMERIC(18,4) NOT NULL DEFAULT 0.0,
    notes TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by BIGINT REFERENCES public.users(user_id),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by BIGINT REFERENCES public.users(user_id),
    CONSTRAINT uq_entry_alloc_txn_cc UNIQUE (source_txn_id, target_cost_centre_id)
);

CREATE INDEX IF NOT EXISTS idx_qrea_plant_period 
ON public.quantity_reco_entry_allocations(plant_id, period_id);

CREATE INDEX IF NOT EXISTS idx_qrea_source_txn 
ON public.quantity_reco_entry_allocations(source_txn_id);

CREATE INDEX IF NOT EXISTS idx_qrea_target_cc 
ON public.quantity_reco_entry_allocations(target_cost_centre_id);

CREATE INDEX IF NOT EXISTS idx_qrea_active 
ON public.quantity_reco_entry_allocations(is_active);

