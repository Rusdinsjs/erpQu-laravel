-- ============================================================================
-- Migration 0500: Schema `pos` (Offline-First Multi-Store Retail Point of Sale)
-- Standalone-capable: `warehouse_id` is soft-linked via `bridge.pos_inventory`
-- ============================================================================

CREATE TABLE pos.terminals (
    id                      UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id               UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id              UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id               UUID NOT NULL REFERENCES kernel.branches(id),
    code                    VARCHAR(30) NOT NULL,
    name                    VARCHAR(100) NOT NULL,
    default_warehouse_id    UUID, -- Populated when `inventory` module is enabled
    default_price_list_id   UUID REFERENCES master.price_lists(id),
    receipt_header_text     TEXT,
    receipt_footer_text     TEXT,
    is_active               BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (branch_id, code)
);
SELECT kernel.attach_tenant_rls_policy('pos.terminals');

CREATE TABLE pos.shifts (
    id                      UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id               UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id              UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id               UUID NOT NULL REFERENCES kernel.branches(id),
    terminal_id             UUID NOT NULL REFERENCES pos.terminals(id),
    cashier_user_id         UUID NOT NULL REFERENCES kernel.users(id),
    opened_at               TIMESTAMPTZ NOT NULL,
    closed_at               TIMESTAMPTZ,
    opening_cash            NUMERIC(20, 4) NOT NULL DEFAULT 0,
    expected_closing_cash   NUMERIC(20, 4) NOT NULL DEFAULT 0,
    actual_closing_cash     NUMERIC(20, 4),
    cash_variance           NUMERIC(20, 4),
    status                  VARCHAR(25) NOT NULL DEFAULT 'OPEN'
                            CHECK (status IN ('OPEN', 'CLOSED_PENDING_RECON', 'SETTLED')),
    notes                   TEXT
);
SELECT kernel.attach_tenant_rls_policy('pos.shifts');

CREATE TABLE pos.transactions (
    id                      UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id               UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id              UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id               UUID NOT NULL REFERENCES kernel.branches(id),
    shift_id                UUID NOT NULL REFERENCES pos.shifts(id),
    client_offline_uuid     UUID NOT NULL, -- Guarantees idempotent offline->online sync!
    receipt_no              VARCHAR(50) NOT NULL,
    customer_id             UUID REFERENCES master.partners(id),
    sold_at                 TIMESTAMPTZ NOT NULL,
    subtotal                NUMERIC(20, 4) NOT NULL DEFAULT 0,
    discount_total          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_total               NUMERIC(20, 4) NOT NULL DEFAULT 0,
    grand_total             NUMERIC(20, 4) NOT NULL DEFAULT 0,
    payments_json           JSONB NOT NULL DEFAULT '[]', -- Multi-tender: Cash, QRIS, EDC Card, Change
    stock_sync_status       VARCHAR(30) NOT NULL DEFAULT 'NOT_APPLICABLE'
                            CHECK (stock_sync_status IN (
                                'NOT_APPLICABLE',
                                'PENDING_SYNC',
                                'STOCK_DEDUCTED',
                                'SHORTAGE_RECON_REQUIRED'
                            )),
    is_refund               BOOLEAN NOT NULL DEFAULT FALSE,
    refund_of_tx_id         UUID REFERENCES pos.transactions(id),
    created_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (tenant_id, client_offline_uuid)
);
CREATE INDEX idx_pos_tx_shift ON pos.transactions (tenant_id, shift_id, sold_at);
SELECT kernel.attach_tenant_rls_policy('pos.transactions');

CREATE TABLE pos.transaction_lines (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    transaction_id      UUID NOT NULL REFERENCES pos.transactions(id) ON DELETE CASCADE,
    line_no             SMALLINT NOT NULL,
    item_id             UUID NOT NULL REFERENCES master.items(id),
    uom_id              UUID NOT NULL REFERENCES master.uoms(id),
    conversion_factor   NUMERIC(20, 6) NOT NULL DEFAULT 1,
    qty                 NUMERIC(20, 4) NOT NULL,
    base_qty            NUMERIC(20, 6) NOT NULL,
    unit_price          NUMERIC(20, 4) NOT NULL,
    discount_amount     NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_amount          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    line_total          NUMERIC(20, 4) NOT NULL
);
SELECT kernel.attach_tenant_rls_policy('pos.transaction_lines');
