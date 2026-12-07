-- ============================================================================
-- Migration 0700: Schema `invoicing` (Standalone Lite Billing & AR/AP Sub-Ledger)
-- Operates 100% WITHOUT `accounting` module for SMEs; upgrades seamlessly via Bridge!
-- ============================================================================

CREATE TABLE invoicing.invoices (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id           UUID NOT NULL REFERENCES kernel.branches(id),
    invoice_no          VARCHAR(50) NOT NULL,
    invoice_direction   VARCHAR(15) NOT NULL CHECK (invoice_direction IN ('AR_SALES', 'AP_PURCHASE')),
    invoice_kind        VARCHAR(20) NOT NULL DEFAULT 'INVOICE'
                        CHECK (invoice_kind IN ('INVOICE', 'CREDIT_NOTE', 'DEBIT_NOTE', 'DOWN_PAYMENT')),
    partner_id          UUID NOT NULL REFERENCES master.partners(id),
    invoice_date        DATE NOT NULL,
    due_date            DATE NOT NULL,
    status              VARCHAR(20) NOT NULL DEFAULT 'DRAFT'
                        CHECK (status IN ('DRAFT', 'POSTED', 'PARTIALLY_PAID', 'PAID', 'CANCELLED')),
    source_doctype      VARCHAR(60), -- 'sales.order', 'procurement.po', 'pos.shift'
    source_id           UUID,
    three_way_match_ok  BOOLEAN,
    tax_invoice_no      VARCHAR(40), -- Nomor Seri Faktur Pajak (NSFP / Coretax)
    currency            CHAR(3) NOT NULL DEFAULT 'IDR',
    exchange_rate       NUMERIC(20, 6) NOT NULL DEFAULT 1,
    subtotal            NUMERIC(20, 4) NOT NULL DEFAULT 0,
    discount_total      NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_total           NUMERIC(20, 4) NOT NULL DEFAULT 0,
    withholding_tax     NUMERIC(20, 4) NOT NULL DEFAULT 0,
    grand_total         NUMERIC(20, 4) NOT NULL DEFAULT 0,
    outstanding_amount  NUMERIC(20, 4) NOT NULL DEFAULT 0,
    gl_posted           BOOLEAN NOT NULL DEFAULT FALSE, -- Flipped to TRUE by `bridge.invoicing_accounting`
    custom_data         JSONB NOT NULL DEFAULT '{}',
    created_by          UUID,
    posted_at           TIMESTAMPTZ,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, invoice_no)
);
CREATE INDEX idx_invoices_aging
    ON invoicing.invoices (tenant_id, company_id, invoice_direction, status, due_date)
    WHERE outstanding_amount > 0;
SELECT kernel.attach_tenant_rls_policy('invoicing.invoices');

CREATE TABLE invoicing.invoice_lines (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    invoice_id          UUID NOT NULL REFERENCES invoicing.invoices(id) ON DELETE CASCADE,
    line_no             SMALLINT NOT NULL,
    item_id             UUID REFERENCES master.items(id),
    description         VARCHAR(250) NOT NULL,
    uom_id              UUID REFERENCES master.uoms(id),
    qty                 NUMERIC(20, 4) NOT NULL DEFAULT 1,
    unit_price          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    discount_amount     NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_group_code      VARCHAR(30) NOT NULL DEFAULT 'PPN_11',
    tax_amount          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    line_total          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    source_line_id      UUID
);
SELECT kernel.attach_tenant_rls_policy('invoicing.invoice_lines');

CREATE TABLE invoicing.payment_entries (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id           UUID NOT NULL REFERENCES kernel.branches(id),
    payment_no          VARCHAR(50) NOT NULL,
    payment_type        VARCHAR(20) NOT NULL CHECK (payment_type IN ('RECEIVE_AR', 'PAY_AP', 'INTERNAL_TRANSFER')),
    partner_id          UUID REFERENCES master.partners(id),
    payment_method      VARCHAR(40) NOT NULL, -- 'CASH', 'BANK_TRANSFER', 'GIRO', 'QRIS'
    reference_no        VARCHAR(80),
    payment_date        DATE NOT NULL,
    currency            CHAR(3) NOT NULL DEFAULT 'IDR',
    exchange_rate       NUMERIC(20, 6) NOT NULL DEFAULT 1,
    amount              NUMERIC(20, 4) NOT NULL CHECK (amount > 0),
    unallocated_amount  NUMERIC(20, 4) NOT NULL CHECK (unallocated_amount >= 0),
    status              VARCHAR(20) NOT NULL DEFAULT 'DRAFT'
                        CHECK (status IN ('DRAFT', 'POSTED', 'CANCELLED')),
    gl_posted           BOOLEAN NOT NULL DEFAULT FALSE,
    custom_data         JSONB NOT NULL DEFAULT '{}',
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, payment_no)
);
SELECT kernel.attach_tenant_rls_policy('invoicing.payment_entries');

CREATE TABLE invoicing.payment_allocations (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    payment_id          UUID NOT NULL REFERENCES invoicing.payment_entries(id) ON DELETE CASCADE,
    invoice_id          UUID NOT NULL REFERENCES invoicing.invoices(id),
    allocated_amount    NUMERIC(20, 4) NOT NULL CHECK (allocated_amount > 0),
    realized_forex_diff NUMERIC(20, 4) NOT NULL DEFAULT 0,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
SELECT kernel.attach_tenant_rls_policy('invoicing.payment_allocations');
