-- ============================================================================
-- Migration 0910: P1 100% Append-Only Immutable Ledgers, FIFO Consumption Audit,
--                 Financial Integrity Constraints & Extended Monthly Partitions
-- ============================================================================

-- 1. Extend COA Account Roles for Landed Cost Clearing, Stock In-Transit & Purchase Expense
ALTER TABLE accounting.chart_of_accounts
    DROP CONSTRAINT IF EXISTS chart_of_accounts_account_role_check;

ALTER TABLE accounting.chart_of_accounts
    ADD CONSTRAINT chart_of_accounts_account_role_check
    CHECK (account_role IN (
        'RECEIVABLE',
        'PAYABLE',
        'INVENTORY_ASSET',
        'GRIR_CLEARING',
        'FREIGHT_CLEARING',
        'STOCK_IN_TRANSIT',
        'COGS',
        'PURCHASE_EXPENSE',
        'SALES_REVENUE',
        'SALES_DISCOUNT',
        'CASH_BANK',
        'INPUT_TAX',
        'OUTPUT_TAX',
        'STOCK_ADJUSTMENT',
        'RETAINED_EARNINGS',
        'GENERAL'
    ));

-- 2. Deduplicate any repeated active Account Determination Rules before enforcing uniqueness
DELETE FROM accounting.account_determination_rules a
USING accounting.account_determination_rules b
WHERE a.id > b.id
  AND a.is_active = TRUE
  AND b.is_active = TRUE
  AND a.company_id = b.company_id
  AND a.event_key = b.event_key
  AND a.branch_id IS NOT DISTINCT FROM b.branch_id
  AND a.warehouse_id IS NOT DISTINCT FROM b.warehouse_id
  AND a.item_category_id IS NOT DISTINCT FROM b.item_category_id
  AND a.partner_group IS NOT DISTINCT FROM b.partner_group
  AND a.payment_method IS NOT DISTINCT FROM b.payment_method;

CREATE UNIQUE INDEX IF NOT EXISTS uq_account_determination_active_rule
    ON accounting.account_determination_rules (
        company_id, event_key, branch_id, warehouse_id, item_category_id, partner_group, payment_method
    )
    NULLS NOT DISTINCT
    WHERE is_active = TRUE;

-- 3. Double-Entry Line Sanity Checks (forbid positive debit AND credit on the same line)
ALTER TABLE accounting.gl_entries
    DROP CONSTRAINT IF EXISTS gl_entries_single_side_check;
ALTER TABLE accounting.gl_entries
    ADD CONSTRAINT gl_entries_single_side_check
    CHECK (NOT (debit > 0 AND credit > 0));

ALTER TABLE accounting.journal_voucher_lines
    DROP CONSTRAINT IF EXISTS journal_voucher_lines_single_side_check;
ALTER TABLE accounting.journal_voucher_lines
    ADD CONSTRAINT journal_voucher_lines_single_side_check
    CHECK (NOT (debit > 0 AND credit > 0));

-- 4. Stock Direction Override (enables both Surplus IN and Deficit OUT on STOCK_OPNAME_ADJ)
ALTER TABLE inventory.stock_document_lines
    ADD COLUMN IF NOT EXISTS qty_direction VARCHAR(3)
    CHECK (qty_direction IN ('IN', 'OUT'));

-- 5. Append-Only Valuation Adjustment Tracking on Stock Ledger & Batch-Aware Repost Queue
ALTER TABLE inventory.stock_ledger_entries
    ADD COLUMN IF NOT EXISTS is_adjustment BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS adjustment_of_sle_id UUID;

ALTER TABLE inventory.valuation_repost_queue
    ADD COLUMN IF NOT EXISTS batch_no VARCHAR(64) NOT NULL DEFAULT '';

-- 6. FIFO Layer Consumption Audit Table (enables exact FIFO layer restoration on Delivery Reversal!)
CREATE TABLE IF NOT EXISTS inventory.fifo_layer_consumptions (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    fifo_layer_id       UUID NOT NULL REFERENCES inventory.fifo_layers(id),
    consumer_doctype    VARCHAR(60) NOT NULL,
    consumer_id         UUID NOT NULL,
    sle_id              UUID NOT NULL,
    qty_consumed_base   NUMERIC(20, 6) NOT NULL CHECK (qty_consumed_base > 0),
    unit_cost_base      NUMERIC(20, 6) NOT NULL CHECK (unit_cost_base >= 0),
    is_reversed         BOOLEAN NOT NULL DEFAULT FALSE,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_fifo_consumptions_consumer
    ON inventory.fifo_layer_consumptions (tenant_id, consumer_doctype, consumer_id)
    WHERE is_reversed = FALSE;
SELECT kernel.attach_tenant_rls_policy('inventory.fifo_layer_consumptions');

-- 7. Operational Uniqueness Guards (Prevent overlapping OPEN POS shifts & duplicate shift invoices)
CREATE UNIQUE INDEX IF NOT EXISTS uq_pos_single_open_shift_per_terminal
    ON pos.shifts (terminal_id)
    WHERE status = 'OPEN';

CREATE UNIQUE INDEX IF NOT EXISTS uq_invoicing_single_pos_shift_invoice
    ON invoicing.invoices (company_id, source_doctype, source_id)
    WHERE source_doctype = 'pos.shift' AND status <> 'CANCELLED';

-- 8. Immutable Ledger Trigger Guard + Updated Partition Provisioner (100% Append-Only!)
CREATE OR REPLACE FUNCTION kernel.forbid_ledger_mutation() RETURNS TRIGGER AS $$
BEGIN
    RAISE EXCEPTION 'IMMUTABLE LEDGER VIOLATION: % on %.% is strictly prohibited (ErpQu append-only ledger policy).',
        TG_OP, TG_TABLE_SCHEMA, TG_TABLE_NAME;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION kernel.attach_immutable_ledger_guard(
    p_table REGCLASS,
    p_attach_trigger BOOLEAN DEFAULT TRUE
) RETURNS VOID AS $$
BEGIN
    EXECUTE format('REVOKE UPDATE, DELETE ON TABLE %s FROM erpqu_app;', p_table);
    EXECUTE format('GRANT SELECT, INSERT ON TABLE %s TO erpqu_app;', p_table);
    IF p_attach_trigger THEN
        EXECUTE format('DROP TRIGGER IF EXISTS trg_forbid_ledger_mutation ON %s;', p_table);
        EXECUTE format(
            'CREATE TRIGGER trg_forbid_ledger_mutation BEFORE UPDATE OR DELETE ON %s FOR EACH ROW EXECUTE FUNCTION kernel.forbid_ledger_mutation();',
            p_table
        );
    END IF;
END;
$$ LANGUAGE plpgsql;

-- Override partition provisioner so every ledger partition is automatically append-only for erpqu_app
CREATE OR REPLACE FUNCTION kernel.ensure_monthly_partitions(
    p_schema TEXT,
    p_table TEXT,
    p_start_month DATE,
    p_month_count INT
) RETURNS VOID AS $$
DECLARE
    i INT;
    v_from DATE;
    v_to DATE;
    v_part_name TEXT;
    v_is_immutable BOOLEAN;
BEGIN
    v_is_immutable := (p_schema = 'accounting' AND p_table = 'gl_entries')
                   OR (p_schema = 'inventory' AND p_table = 'stock_ledger_entries');

    FOR i IN 0..(p_month_count - 1) LOOP
        v_from := (DATE_TRUNC('month', p_start_month) + (i || ' months')::INTERVAL)::DATE;
        v_to := (v_from + INTERVAL '1 month')::DATE;
        v_part_name := format('%s_p%s', p_table, TO_CHAR(v_from, 'YYYY_MM'));

        EXECUTE format(
            'CREATE TABLE IF NOT EXISTS %I.%I PARTITION OF %I.%I FOR VALUES FROM (%L) TO (%L);',
            p_schema, v_part_name, p_schema, p_table, v_from, v_to
        );
        PERFORM kernel.attach_tenant_rls_policy(format('%I.%I', p_schema, v_part_name)::REGCLASS);
        IF v_is_immutable THEN
            -- Trigger is automatically inherited from parent partitioned table in PG17
            PERFORM kernel.attach_immutable_ledger_guard(format('%I.%I', p_schema, v_part_name)::REGCLASS, FALSE);
        ELSE
            EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE %I.%I TO erpqu_app;', p_schema, v_part_name);
        END IF;
    END LOOP;
END;
$$ LANGUAGE plpgsql;

-- Apply 100% Append-Only immutability guard (privileges + trigger) to parent ledgers & audit_logs FIRST
SELECT kernel.attach_immutable_ledger_guard('accounting.gl_entries', TRUE);
SELECT kernel.attach_immutable_ledger_guard('inventory.stock_ledger_entries', TRUE);
SELECT kernel.attach_immutable_ledger_guard('kernel.audit_logs', TRUE);

-- Pre-provision 48 monthly partitions (2025-01 .. 2028-12) for both immutable ledgers
SELECT kernel.ensure_monthly_partitions('inventory', 'stock_ledger_entries', '2025-01-01'::DATE, 48);
SELECT kernel.ensure_monthly_partitions('accounting', 'gl_entries', '2025-01-01'::DATE, 48);

-- Ensure all existing partitions of gl_entries & stock_ledger_entries have UPDATE/DELETE revoked
DO $$
DECLARE
    r RECORD;
BEGIN
    FOR r IN
        SELECT c.oid::REGCLASS AS tbl
        FROM pg_inherits inh
        JOIN pg_class c ON c.oid = inh.inhrelid
        JOIN pg_class p ON p.oid = inh.inhparent
        JOIN pg_namespace n ON n.oid = p.relnamespace
        WHERE (n.nspname = 'accounting' AND p.relname = 'gl_entries')
           OR (n.nspname = 'inventory' AND p.relname = 'stock_ledger_entries')
    LOOP
        PERFORM kernel.attach_immutable_ledger_guard(r.tbl, FALSE);
    END LOOP;
END
$$;
