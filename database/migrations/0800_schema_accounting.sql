-- ============================================================================
-- Migration 0800: Schema `accounting` (SAP-Grade Enterprise FI/CO & Partitioned General Ledger)
-- Activated when tenant purchases `accounting` module; seamlessly bridges Inventory & Invoicing!
-- ============================================================================

-- 1. Fiscal Years & 3-State Accounting Periods (OPEN -> CLOSED -> PERMANENTLY_CLOSED)
CREATE TABLE accounting.fiscal_years (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    year_code       VARCHAR(20) NOT NULL, -- 'FY2026'
    start_date      DATE NOT NULL,
    end_date        DATE NOT NULL CHECK (end_date > start_date),
    is_closed       BOOLEAN NOT NULL DEFAULT FALSE,
    UNIQUE (company_id, year_code)
);
SELECT kernel.attach_tenant_rls_policy('accounting.fiscal_years');

CREATE TABLE accounting.accounting_periods (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    fiscal_year_id  UUID NOT NULL REFERENCES accounting.fiscal_years(id) ON DELETE CASCADE,
    period_code     VARCHAR(20) NOT NULL, -- '2026-12'
    start_date      DATE NOT NULL,
    end_date        DATE NOT NULL CHECK (end_date >= start_date),
    period_status   VARCHAR(25) NOT NULL DEFAULT 'OPEN'
                    CHECK (period_status IN ('OPEN', 'CLOSED', 'PERMANENTLY_CLOSED')),
    UNIQUE (company_id, period_code)
);
SELECT kernel.attach_tenant_rls_policy('accounting.accounting_periods');

-- 2. Controlling (CO): Cost Centers & Profit Centers
CREATE TABLE accounting.cost_centers (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id       UUID REFERENCES kernel.branches(id),
    parent_id       UUID REFERENCES accounting.cost_centers(id),
    code            VARCHAR(30) NOT NULL,
    name            VARCHAR(120) NOT NULL,
    is_profit_center BOOLEAN NOT NULL DEFAULT FALSE,
    is_group        BOOLEAN NOT NULL DEFAULT FALSE,
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (company_id, code)
);
SELECT kernel.attach_tenant_rls_policy('accounting.cost_centers');

-- 3. Financial Accounting (FI): Hierarchical Chart of Accounts (PSAK / IFRS Ready)
CREATE TABLE accounting.chart_of_accounts (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    parent_id       UUID REFERENCES accounting.chart_of_accounts(id),
    code            VARCHAR(30) NOT NULL,
    name            VARCHAR(160) NOT NULL,
    root_type       VARCHAR(20) NOT NULL
                    CHECK (root_type IN ('ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE')),
    account_role    VARCHAR(35)
                    CHECK (account_role IN (
                        'RECEIVABLE',
                        'PAYABLE',
                        'INVENTORY_ASSET',
                        'GRIR_CLEARING',
                        'COGS',
                        'SALES_REVENUE',
                        'SALES_DISCOUNT',
                        'CASH_BANK',
                        'INPUT_TAX',
                        'OUTPUT_TAX',
                        'STOCK_ADJUSTMENT',
                        'RETAINED_EARNINGS',
                        'GENERAL'
                    )),
    currency        CHAR(3), -- NULL = uses company base_currency
    is_group        BOOLEAN NOT NULL DEFAULT FALSE,
    is_frozen       BOOLEAN NOT NULL DEFAULT FALSE,
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (company_id, code)
);
SELECT kernel.attach_tenant_rls_policy('accounting.chart_of_accounts');

-- 4. SAP-Style Account Determination Matrix (Zero Hardcoded Account Codes in Application!)
-- Evaluated by Rust GL Engine using specificity scoring (Branch + Warehouse + ItemCategory + PartnerGroup)
CREATE TABLE accounting.account_determination_rules (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    event_key           VARCHAR(50) NOT NULL, -- e.g. 'INVENTORY_ASSET','GRIR_CLEARING','COGS','SALES_REVENUE','AR_CONTROL','AP_CONTROL'
    branch_id           UUID REFERENCES kernel.branches(id),
    warehouse_id        UUID,
    item_category_id    UUID REFERENCES master.item_categories(id),
    partner_group       VARCHAR(50),
    payment_method      VARCHAR(40),
    target_account_id   UUID NOT NULL REFERENCES accounting.chart_of_accounts(id),
    default_cost_center UUID REFERENCES accounting.cost_centers(id),
    is_active           BOOLEAN NOT NULL DEFAULT TRUE
);
CREATE INDEX idx_acc_det_lookup
    ON accounting.account_determination_rules (tenant_id, company_id, event_key)
    WHERE is_active = TRUE;
SELECT kernel.attach_tenant_rls_policy('accounting.account_determination_rules');

-- 5. Manual Journal Vouchers (Memorial / Adjustment / Accrual Journals)
CREATE TABLE accounting.journal_vouchers (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id       UUID REFERENCES kernel.branches(id),
    voucher_no      VARCHAR(50) NOT NULL,
    posting_date    DATE NOT NULL,
    voucher_type    VARCHAR(30) NOT NULL DEFAULT 'GENERAL_JOURNAL',
    status          VARCHAR(20) NOT NULL DEFAULT 'DRAFT'
                    CHECK (status IN ('DRAFT', 'SUBMITTED', 'POSTED', 'CANCELLED')),
    remarks         TEXT,
    total_debit     NUMERIC(22, 4) NOT NULL DEFAULT 0,
    total_credit    NUMERIC(22, 4) NOT NULL DEFAULT 0,
    created_by      UUID,
    posted_by       UUID,
    posted_at       TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, voucher_no)
);
SELECT kernel.attach_tenant_rls_policy('accounting.journal_vouchers');

CREATE TABLE accounting.journal_voucher_lines (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    journal_id      UUID NOT NULL REFERENCES accounting.journal_vouchers(id) ON DELETE CASCADE,
    line_no         SMALLINT NOT NULL,
    account_id      UUID NOT NULL REFERENCES accounting.chart_of_accounts(id),
    cost_center_id  UUID REFERENCES accounting.cost_centers(id),
    party_type      VARCHAR(20),
    party_id        UUID,
    debit           NUMERIC(22, 4) NOT NULL DEFAULT 0 CHECK (debit >= 0),
    credit          NUMERIC(22, 4) NOT NULL DEFAULT 0 CHECK (credit >= 0),
    description     VARCHAR(250)
);
SELECT kernel.attach_tenant_rls_policy('accounting.journal_voucher_lines');

-- 6. Immutable Partitioned General Ledger (Written exclusively by `erpqu-gl-engine` Rust via Batch UNNEST)
CREATE TABLE accounting.gl_entries (
    id                      UUID NOT NULL DEFAULT kernel.uuid_v7(),
    tenant_id               UUID NOT NULL,
    company_id              UUID NOT NULL,
    branch_id               UUID,
    cost_center_id          UUID,
    posting_date            DATE NOT NULL,
    account_id              UUID NOT NULL,
    party_type              VARCHAR(20),
    party_id                UUID,
    currency                CHAR(3) NOT NULL DEFAULT 'IDR',
    exchange_rate           NUMERIC(20, 6) NOT NULL DEFAULT 1,
    debit_tx_currency       NUMERIC(22, 4) NOT NULL DEFAULT 0 CHECK (debit_tx_currency >= 0),
    credit_tx_currency      NUMERIC(22, 4) NOT NULL DEFAULT 0 CHECK (credit_tx_currency >= 0),
    debit                   NUMERIC(22, 4) NOT NULL DEFAULT 0 CHECK (debit >= 0),
    credit                  NUMERIC(22, 4) NOT NULL DEFAULT 0 CHECK (credit >= 0),
    voucher_doctype         VARCHAR(60) NOT NULL,
    voucher_id              UUID NOT NULL,
    voucher_no              VARCHAR(50) NOT NULL,
    is_reversal             BOOLEAN NOT NULL DEFAULT FALSE,
    reversal_of_gl_id       UUID,
    created_by              UUID,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (id, posting_date)
) PARTITION BY RANGE (posting_date);

CREATE INDEX idx_gl_account_date
    ON accounting.gl_entries (tenant_id, company_id, account_id, posting_date);
CREATE INDEX idx_gl_vouche
    ON accounting.gl_entries (tenant_id, voucher_doctype, voucher_id);
CREATE INDEX idx_gl_party
    ON accounting.gl_entries (tenant_id, company_id, party_type, party_id)
    WHERE party_id IS NOT NULL;

SELECT kernel.attach_tenant_rls_policy('accounting.gl_entries');
SELECT kernel.ensure_monthly_partitions('accounting', 'gl_entries', '2026-01-01'::DATE, 24);
