-- ============================================================================
-- Migration 0600: Schema `procurement` (P2P Purchasing & Landed Cost Allocation)
-- Standalone-capable: Integrates with `inventory` & `invoicing` via Bridges
-- ============================================================================

CREATE TABLE procurement.requisitions (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id           UUID NOT NULL REFERENCES kernel.branches(id),
    pr_no               VARCHAR(50) NOT NULL,
    requester_user_id   UUID NOT NULL REFERENCES kernel.users(id),
    required_date       DATE NOT NULL,
    status              VARCHAR(25) NOT NULL DEFAULT 'DRAFT'
                        CHECK (status IN ('DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'ORDERED', 'CANCELLED')),
    notes               TEXT,
    custom_data         JSONB NOT NULL DEFAULT '{}',
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, pr_no)
);
SELECT kernel.attach_tenant_rls_policy('procurement.requisitions');

CREATE TABLE procurement.purchase_orders (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id           UUID NOT NULL REFERENCES kernel.branches(id),
    po_no               VARCHAR(50) NOT NULL,
    requisition_id      UUID REFERENCES procurement.requisitions(id),
    vendor_id           UUID NOT NULL REFERENCES master.partners(id),
    order_date          DATE NOT NULL,
    expected_date       DATE,
    status              VARCHAR(25) NOT NULL DEFAULT 'DRAFT'
                        CHECK (status IN ('DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'COMPLETED', 'CANCELLED')),
    receipt_status      VARCHAR(25) NOT NULL DEFAULT 'UNRECEIVED'
                        CHECK (receipt_status IN ('UNRECEIVED', 'PARTIAL_RECEIVED', 'RECEIVED')),
    billing_status      VARCHAR(25) NOT NULL DEFAULT 'UNBILLED'
                        CHECK (billing_status IN ('UNBILLED', 'PARTIAL_BILLED', 'BILLED')),
    currency            CHAR(3) NOT NULL DEFAULT 'IDR',
    exchange_rate       NUMERIC(20, 6) NOT NULL DEFAULT 1,
    subtotal            NUMERIC(20, 4) NOT NULL DEFAULT 0,
    discount_total      NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_total           NUMERIC(20, 4) NOT NULL DEFAULT 0,
    grand_total         NUMERIC(20, 4) NOT NULL DEFAULT 0,
    custom_data         JSONB NOT NULL DEFAULT '{}',
    created_by          UUID,
    approved_by         UUID, -- Verified for Maker-Checker SoD (approved_by != created_by)
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, po_no)
);
SELECT kernel.attach_tenant_rls_policy('procurement.purchase_orders');

CREATE TABLE procurement.purchase_order_lines (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    purchase_order_id   UUID NOT NULL REFERENCES procurement.purchase_orders(id) ON DELETE CASCADE,
    line_no             SMALLINT NOT NULL,
    item_id             UUID NOT NULL REFERENCES master.items(id),
    uom_id              UUID NOT NULL REFERENCES master.uoms(id),
    conversion_factor   NUMERIC(20, 6) NOT NULL DEFAULT 1 CHECK (conversion_factor > 0),
    qty                 NUMERIC(20, 4) NOT NULL CHECK (qty > 0),
    base_qty            NUMERIC(20, 6) NOT NULL CHECK (base_qty > 0),
    qty_received_base   NUMERIC(20, 6) NOT NULL DEFAULT 0,
    qty_billed          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    unit_price          NUMERIC(20, 4) NOT NULL CHECK (unit_price >= 0),
    disc_pct            NUMERIC(6, 3) NOT NULL DEFAULT 0,
    tax_group_code      VARCHAR(30) NOT NULL DEFAULT 'PPN_11',
    tax_amount          NUMERIC(20, 4) NOT NULL DEFAULT 0,
    line_total          NUMERIC(20, 4) NOT NULL
);
SELECT kernel.attach_tenant_rls_policy('procurement.purchase_order_lines');

-- Landed Cost Voucher (Freight, Customs, Insurance allocated to Goods Receipts -> Triggers Rust Repost!)
CREATE TABLE procurement.landed_cost_vouchers (
    id                      UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id               UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id              UUID NOT NULL REFERENCES kernel.companies(id),
    voucher_no              VARCHAR(50) NOT NULL,
    posting_date            DATE NOT NULL,
    allocation_method       VARCHAR(20) NOT NULL DEFAULT 'BY_VALUE'
                            CHECK (allocation_method IN ('BY_VALUE', 'BY_QTY', 'BY_WEIGHT')),
    total_additional_cost   NUMERIC(20, 4) NOT NULL CHECK (total_additional_cost > 0),
    target_receipt_ids      JSONB NOT NULL DEFAULT '[]', -- List of inventory.stock_documents IDs
    status                  VARCHAR(20) NOT NULL DEFAULT 'DRAFT'
                            CHECK (status IN ('DRAFT', 'POSTED', 'CANCELLED')),
    created_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, voucher_no)
);
SELECT kernel.attach_tenant_rls_policy('procurement.landed_cost_vouchers');
