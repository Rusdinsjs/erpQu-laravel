-- ============================================================================
-- Migration 0935: P3 Realized FX Gain/Loss PSAK COA Account & Determination Rule
--   Backfills COA 710100 (`FX_GAIN_LOSS`) idempotently for all existing companies.
-- ============================================================================

DO $$
DECLARE
    r RECORD;
    v_acc_fx UUID;
BEGIN
    FOR r IN SELECT id AS company_id, tenant_id FROM kernel.companies LOOP
        INSERT INTO accounting.chart_of_accounts (tenant_id, company_id, code, name, root_type, account_role, is_group)
        VALUES (r.tenant_id, r.company_id, '710100', 'Laba/Rugi Selisih Kurs Terealisasi (Realized FX)', 'EXPENSE', 'GENERAL', FALSE)
        ON CONFLICT (company_id, code) DO NOTHING;

        SELECT id INTO v_acc_fx
        FROM accounting.chart_of_accounts
        WHERE company_id = r.company_id AND code = '710100';

        IF v_acc_fx IS NOT NULL THEN
            INSERT INTO accounting.account_determination_rules (tenant_id, company_id, event_key, target_account_id)
            VALUES (r.tenant_id, r.company_id, 'FX_GAIN_LOSS', v_acc_fx)
            ON CONFLICT DO NOTHING;
        END IF;
    END LOOP;
END
$$;
