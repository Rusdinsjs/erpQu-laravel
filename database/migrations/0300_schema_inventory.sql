-- ============================================================================
-- Migration 0300: Schema `inventory` (Warehouses, Bins, Partitioned Stock Ledger, FIFO & Repost Queue)
-- ============================================================================

-- 1. Warehouses & Storage Locations / Bins
CREATE TABLE inventory.warehouses (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id       UUID NOT NULL REFERENCES kernel.branches(id),
    code            VARCHAR(30) NOT NULL,
    name            VARCHAR(120) NOT NULL,
    warehouse_type  VARCHAR(30) NOT NULL DEFAULT 'MAIN_DC'
                    CHECK (warehouse_type IN ('STORE_FLOOR', 'MAIN_DC', 'IN_TRANSIT', 'BAD_STOCK_QUARANTINE')),
    allow_negative  BOOLEAN NOT NULL DEFAULT FALSE,
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (company_id, code)
);
SELECT kernel.attach_tenant_rls_policy('inventory.warehouses');

CREATE TABLE inventory.storage_locations (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    warehouse_id    UUID NOT NULL REFERENCES inventory.warehouses(id) ON DELETE CASCADE,
    code            VARCHAR(40) NOT NULL,
    name            VARCHAR(100) NOT NULL,
    is_pickable     BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (warehouse_id, code)
);
SELECT kernel.attach_tenant_rls_policy('inventory.storage_locations');

-- 2. Operational Stock Documents (Goods Receipt, Delivery Order, Transfer, Opname Adjustment)
CREATE TABLE inventory.stock_documents (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    branch_id           UUID NOT NULL REFERENCES kernel.branches(id),
    doc_no              VARCHAR(50) NOT NULL,
    doc_type            VARCHAR(30) NOT NULL
                        CHECK (doc_type IN (
                            'GOODS_RECEIPT',
                            'PURCHASE_RETURN',
                            'DELIVERY_ORDER',
                            'SALES_RETURN',
                            'TRANSFER_OUT',
                            'TRANSFER_IN',
                            'STOCK_OPNAME_ADJ',
                            'OPENING_STOCK'
                        )),
    status              VARCHAR(20) NOT NULL DEFAULT 'DRAFT'
                        CHECK (status IN ('DRAFT', 'SUBMITTED', 'POSTED', 'CANCELLED')),
    posting_date        DATE NOT NULL,
    posting_time        TIME NOT NULL DEFAULT CURRENT_TIME,
    source_warehouse_id UUID REFERENCES inventory.warehouses(id),
    target_warehouse_id UUID REFERENCES inventory.warehouses(id),
    partner_id          UUID REFERENCES master.partners(id),
    source_doctype      VARCHAR(60), -- Decoupled polymorphic link populated by Bridge
    source_id           UUID,
    gl_posted           BOOLEAN NOT NULL DEFAULT FALSE,
    notes               TEXT,
    custom_data         JSONB NOT NULL DEFAULT '{}',
    created_by          UUID,
    posted_by           UUID,
    posted_at           TIMESTAMPTZ,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, doc_no)
);
CREATE INDEX idx_stock_docs_source ON inventory.stock_documents (tenant_id, source_doctype, source_id);
SELECT kernel.attach_tenant_rls_policy('inventory.stock_documents');

CREATE TABLE inventory.stock_document_lines (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    document_id         UUID NOT NULL REFERENCES inventory.stock_documents(id) ON DELETE CASCADE,
    line_no             SMALLINT NOT NULL,
    item_id             UUID NOT NULL REFERENCES master.items(id),
    uom_id              UUID NOT NULL REFERENCES master.uoms(id),
    conversion_factor   NUMERIC(20, 6) NOT NULL DEFAULT 1 CHECK (conversion_factor > 0),
    qty                 NUMERIC(20, 6) NOT NULL CHECK (qty > 0),
    base_qty            NUMERIC(20, 6) NOT NULL CHECK (base_qty > 0),
    unit_cost           NUMERIC(20, 6) NOT NULL DEFAULT 0, -- Input rate for Receipt / Opening
    location_id         UUID REFERENCES inventory.storage_locations(id),
    batch_no            VARCHAR(64) NOT NULL DEFAULT '',
    expiry_date         DATE,
    serial_numbers      JSONB NOT NULL DEFAULT '[]',
    source_line_id      UUID
);
SELECT kernel.attach_tenant_rls_policy('inventory.stock_document_lines');

-- 3. Fast Materialized Stock Balance Snapshot (Written exclusively by Rust Stock Engine)
CREATE TABLE inventory.stock_balances (
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    warehouse_id        UUID NOT NULL REFERENCES inventory.warehouses(id),
    item_id             UUID NOT NULL REFERENCES master.items(id),
    batch_no            VARCHAR(64) NOT NULL DEFAULT '',
    expiry_date         DATE,
    qty_on_hand         NUMERIC(20, 6) NOT NULL DEFAULT 0,
    qty_reserved        NUMERIC(20, 6) NOT NULL DEFAULT 0,
    moving_avg_cost     NUMERIC(20, 6) NOT NULL DEFAULT 0,
    stock_value         NUMERIC(22, 4) NOT NULL DEFAULT 0,
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (tenant_id, warehouse_id, item_id, batch_no)
);
SELECT kernel.attach_tenant_rls_policy('inventory.stock_balances');

-- 4. ATP Stock Reservations (Populated via `bridge.sales_inventory`)
CREATE TABLE inventory.stock_reservations (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    warehouse_id        UUID NOT NULL REFERENCES inventory.warehouses(id),
    item_id             UUID NOT NULL REFERENCES master.items(id),
    batch_no            VARCHAR(64) NOT NULL DEFAULT '',
    source_doctype      VARCHAR(60) NOT NULL, -- 'sales.order'
    source_id           UUID NOT NULL,
    reserved_base_qty   NUMERIC(20, 6) NOT NULL CHECK (reserved_base_qty > 0),
    fulfilled_base_qty  NUMERIC(20, 6) NOT NULL DEFAULT 0,
    status              VARCHAR(20) NOT NULL DEFAULT 'ACTIVE'
                        CHECK (status IN ('ACTIVE', 'FULFILLED', 'RELEASED')),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX idx_stock_res_source ON inventory.stock_reservations (tenant_id, source_doctype, source_id);
SELECT kernel.attach_tenant_rls_policy('inventory.stock_reservations');

-- 5. Physical FIFO Cost Layers (Used when company.costing_method = 'FIFO')
CREATE TABLE inventory.fifo_layers (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    warehouse_id        UUID NOT NULL REFERENCES inventory.warehouses(id),
    item_id             UUID NOT NULL REFERENCES master.items(id),
    batch_no            VARCHAR(64) NOT NULL DEFAULT '',
    receipt_doc_id      UUID NOT NULL,
    layer_datetime      TIMESTAMPTZ NOT NULL,
    initial_base_qty    NUMERIC(20, 6) NOT NULL CHECK (initial_base_qty > 0),
    remaining_base_qty  NUMERIC(20, 6) NOT NULL CHECK (remaining_base_qty >= 0),
    unit_cost_base      NUMERIC(20, 6) NOT NULL CHECK (unit_cost_base >= 0)
);
CREATE INDEX idx_fifo_open_layers
    ON inventory.fifo_layers (tenant_id, warehouse_id, item_id, layer_datetime)
    WHERE remaining_base_qty > 0;
SELECT kernel.attach_tenant_rls_policy('inventory.fifo_layers');

-- 6. Immutable Partitioned Stock Ledger (Monthly Range Partitioning)
CREATE TABLE inventory.stock_ledger_entries (
    id                  UUID NOT NULL DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL,
    company_id          UUID NOT NULL,
    warehouse_id        UUID NOT NULL,
    location_id         UUID,
    item_id             UUID NOT NULL,
    batch_no            VARCHAR(64) NOT NULL DEFAULT '',
    posting_date        DATE NOT NULL,
    posting_datetime    TIMESTAMPTZ NOT NULL,
    voucher_doctype     VARCHAR(60) NOT NULL,
    voucher_id          UUID NOT NULL,
    voucher_no          VARCHAR(50) NOT NULL,
    tx_uom_id           UUID NOT NULL,
    tx_qty              NUMERIC(20, 6) NOT NULL,
    base_qty_change     NUMERIC(20, 6) NOT NULL,
    qty_after_tx        NUMERIC(20, 6) NOT NULL,
    incoming_rate_base  NUMERIC(20, 6) NOT NULL DEFAULT 0,
    valuation_rate_base NUMERIC(20, 6) NOT NULL,
    stock_value_diff    NUMERIC(22, 4) NOT NULL,
    is_reversal         BOOLEAN NOT NULL DEFAULT FALSE,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (id, posting_date)
) PARTITION BY RANGE (posting_date);

CREATE INDEX idx_sle_item_chronological
    ON inventory.stock_ledger_entries (tenant_id, warehouse_id, item_id, posting_datetime);
CREATE INDEX idx_sle_vouche
    ON inventory.stock_ledger_entries (tenant_id, voucher_doctype, voucher_id);

SELECT kernel.attach_tenant_rls_policy('inventory.stock_ledger_entries');
SELECT kernel.ensure_monthly_partitions('inventory', 'stock_ledger_entries', '2026-01-01'::DATE, 24);

-- 7. Backdated Transaction & Landed-Cost Valuation Repost Queue (Processed by Rust Worker)
CREATE TABLE inventory.valuation_repost_queue (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id          UUID NOT NULL REFERENCES kernel.companies(id),
    warehouse_id        UUID NOT NULL REFERENCES inventory.warehouses(id),
    item_id             UUID NOT NULL REFERENCES master.items(id),
    repost_from_dt      TIMESTAMPTZ NOT NULL,
    trigger_doctype     VARCHAR(60) NOT NULL,
    trigger_voucher_id  UUID NOT NULL,
    status              VARCHAR(20) NOT NULL DEFAULT 'QUEUED'
                        CHECK (status IN ('QUEUED', 'PROCESSING', 'DONE', 'FAILED')),
    error_message       TEXT,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    processed_at        TIMESTAMPTZ
);
CREATE INDEX idx_repost_queue_pending
    ON inventory.valuation_repost_queue (status, repost_from_dt)
    WHERE status = 'QUEUED';
SELECT kernel.attach_tenant_rls_policy('inventory.valuation_repost_queue');
