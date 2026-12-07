-- ============================================================================
-- Migration 0930: P3 Production Database Operations & Integrity Hardening
--   1. Non-overlapping fiscal accounting periods (btree_gist EXCLUDE constraint)
--   2. Legacy index typo cleanup (`idx_sle_vouche` / `idx_gl_vouche`)
--   3. Rolling monthly partition provisioner (`kernel.provision_upcoming_ledger_partitions`)
-- ============================================================================

-- 1. Prevent overlapping Accounting Periods per company at the database engine level
CREATE EXTENSION IF NOT EXISTS btree_gist;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'ex_accounting_periods_no_overlap'
          AND conrelid = 'accounting.accounting_periods'::regclass
    ) THEN
        ALTER TABLE accounting.accounting_periods
            ADD CONSTRAINT ex_accounting_periods_no_overlap
            EXCLUDE USING gist (
                company_id WITH =,
                daterange(start_date, end_date, '[]') WITH &&
            );
    END IF;
END
$$;

-- 2. Fix legacy voucher index typos cleanly (idempotent)
DO $$
BEGIN
    IF to_regclass('inventory.idx_sle_vouche') IS NOT NULL
       AND to_regclass('inventory.idx_sle_voucher') IS NULL THEN
        ALTER INDEX inventory.idx_sle_vouche RENAME TO idx_sle_voucher;
    END IF;

    IF to_regclass('accounting.idx_gl_vouche') IS NOT NULL
       AND to_regclass('accounting.idx_gl_voucher') IS NULL THEN
        ALTER INDEX accounting.idx_gl_vouche RENAME TO idx_gl_voucher;
    END IF;
END
$$;

-- 3. Automated rolling monthly partition provisioner for append-only ledgers
CREATE OR REPLACE FUNCTION kernel.provision_upcoming_ledger_partitions(
    p_months_ahead INT DEFAULT 18
) RETURNS JSONB AS $$
DECLARE
    v_start DATE := DATE_TRUNC('month', CURRENT_DATE)::DATE;
    v_count INT := GREATEST(p_months_ahead, 6);
BEGIN
    PERFORM kernel.ensure_monthly_partitions('inventory', 'stock_ledger_entries', v_start, v_count);
    PERFORM kernel.ensure_monthly_partitions('accounting', 'gl_entries', v_start, v_count);

    RETURN jsonb_build_object(
        'start_month', v_start,
        'months_provisioned', v_count,
        'tables', jsonb_build_array('inventory.stock_ledger_entries', 'accounting.gl_entries')
    );
END;
$$ LANGUAGE plpgsql;

-- Immediately guarantee at least 18 upcoming months of append-only partitions exist
SELECT kernel.provision_upcoming_ledger_partitions(18);
