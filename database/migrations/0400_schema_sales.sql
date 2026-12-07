-- ============================================================================
-- Migration 0400: Schema `sales` (B2B Trading & Wholesale Distribution O2C)
-- Zero hard FK to `inventory` or `invoicing`/`accounting` — fully standalone capable!
-- ============================================================================

CREATE TABLE sales.quotations (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id           UUID NOT NULL REFERENCES kernel.branches(id),
    quotation_no        VARCHAR(50) NOT NULL,
    customer_id         UUID NOT NULL REFERENCES master.partners(id),
    salesperson_user_id UUID REFERENCES kernel.users(id),
    quotation_date      DATE NOT NULL,
    valid_until         DATE,
    status              VARCHAR(20) NOT NULL DEFAULT 'DRAFT'
                        CHECK (status IN ('DRAFT', 'SENT', 'ACCEPTED', 'EXPIRED', 'CANCELLED')),
    currency            CHAR(3) NOT NULL DEFAULT 'IDR',
    grand_total         NUMERIC(20, 4) NOT NULL DEFAULT 0,
    custom_data         JSONB NOT NULL DEFAULT '{}',
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, quotation_no)
);
SELECT kernel.attach_tenant_rls_policy('sales.quotations');

CREATE TABLE sales.orders (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id           UUID NOT NULL REFERENCES kernel.branches(id),
    order_no            VARCHAR(50) NOT NULL,
    quotation_id        UUID REFERENCES sales.quotations(id),
    customer_id         UUID NOT NULL REFERENCES master.partners(id),
    salesperson_user_id UUID REFERENCES kernel.users(id),
    order_date          DATE NOT NULL,
    requested_ship_date DATE,
    status              VARCHAR(25) NOT NULL DEFAULT 'DRAFT'
                        CHECK (status IN ('DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'COMPLETED', 'CANCELLED')),
    fulfillment_status  VARCHAR(25) NOT NULL DEFAULT 'UNFULFILLED'
                        CHECK (fulfillment_status IN ('UNFULFILLED', 'RESERVED', 'PARTIAL_SHIPPED', 'SHIPPED')),
    billing_status      VARCHAR(25) NOT NULL DEFAULT 'UNBILLED'
                        CHECK (billing_status IN ('UNBILLED', 'PARTIAL_BILLED', 'BILLED')),
    currency            CHAR(3) NOT NULL DEFAULT 'IDR',
    is_tax_inclusive    BOOLEAN NOT NULL DEFAULT FALSE,
    subtotal            NUMERIC(20, 4) NOT NULL DEFAULT 0,
    discount_total      NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_total           NUMERIC(20, 4) NOT NULL DEFAULT 0,
    grand_total         NUMERIC(20, 4) NOT NULL DEFAULT 0,
    shipping_address    JSONB NOT NULL DEFAULT '{}',
    custom_data         JSONB NOT NULL DEFAULT '{}',
    created_by          UUID,
    approved_by         UUID,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, order_no)
);
CREATE INDEX idx_sales_orders_customer ON sales.orders (tenant_id, customer_id, order_date);
SELECT kernel.attach_tenant_rls_policy('sales.orders');

CREATE TABLE sales.order_lines (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    order_id            UUID NOT NULL REFERENCES sales.orders(id) ON DELETE CASCADE,
    line_no             SMALLINT NOT NULL,
    item_id             UUID NOT NULL REFERENCES master.items(id),
    uom_id              UUID NOT NULL REFERENCES master.uoms(id),
    conversion_factor   NUMERIC(20, 6) NOT NULL DEFAULT 1 CHECK (conversion_factor > 0),
    qty                 NUMERIC(20, 4) NOT NULL CHECK (qty > 0),
    base_qty            NUMERIC(20, 6) NOT NULL CHECK (base_qty > 0),
    qty_delivered_base  NUMERIC(20, 6) NOT NULL DEFAULT 0,
    qty_invoiced        NUMERIC(20, 4) NOT NULL DEFAULT 0,
    is_free_good        BOOLEAN NOT NULL DEFAULT FALSE, -- Wholesale bonus item (Buy 10 CTN Get 1 PAK Free)
    unit_price          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    disc_1_pct          NUMERIC(6, 3) NOT NULL DEFAULT 0,
    disc_2_pct          NUMERIC(6, 3) NOT NULL DEFAULT 0,
    disc_amount         NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_group_code      VARCHAR(30) NOT NULL DEFAULT 'PPN_11',
    tax_amount          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    line_total          NUMERIC(20, 4) NOT NULL DEFAULT 0
);
SELECT kernel.attach_tenant_rls_policy('sales.order_lines');
