-- ============================================================================
-- Migration 0200: Schema `master` (Unified Partner, Multi-UoM Catalog, Wholesale Pricing & Tax)
-- ============================================================================

-- 1. Unified Business Partner (Customer, Vendor, Principal, Intercompany Branch)
CREATE TABLE master.partners (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    code                VARCHAR(40) NOT NULL,
    name                VARCHAR(200) NOT NULL,
    is_customer         BOOLEAN NOT NULL DEFAULT FALSE,
    is_vendor           BOOLEAN NOT NULL DEFAULT FALSE,
    partner_group       VARCHAR(50) NOT NULL DEFAULT 'GENERAL', -- e.g. 'GT_WARUNG', 'MT_MINIMARKET', 'PRINCIPAL'
    tax_id_npwp         VARCHAR(32),
    phone               VARCHAR(32),
    email               VARCHAR(150),
    payment_term_days   INT NOT NULL DEFAULT 0,
    credit_limit        NUMERIC(20, 4) NOT NULL DEFAULT 0,
    default_price_list  UUID,
    custom_data         JSONB NOT NULL DEFAULT '{}',
    is_active           BOOLEAN NOT NULL DEFAULT TRUE,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (tenant_id, code)
);
CREATE INDEX idx_partners_group ON master.partners (tenant_id, partner_group);
SELECT kernel.attach_tenant_rls_policy('master.partners');

CREATE TABLE master.partner_addresses (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    partner_id          UUID NOT NULL REFERENCES master.partners(id) ON DELETE CASCADE,
    address_type        VARCHAR(20) NOT NULL DEFAULT 'BILLING_AND_SHIPPING',
    recipient_name      VARCHAR(150),
    street_address      TEXT NOT NULL,
    city                VARCHAR(100),
    province            VARCHAR(100),
    postal_code         VARCHAR(15),
    latitude            NUMERIC(10, 7),
    longitude           NUMERIC(10, 7),
    is_primary          BOOLEAN NOT NULL DEFAULT FALSE
);
SELECT kernel.attach_tenant_rls_policy('master.partner_addresses');

-- 2. Units of Measure (UoM) & Tax Groups
CREATE TABLE master.uoms (
    id          UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id   UUID NOT NULL REFERENCES kernel.tenants(id),
    code        VARCHAR(20) NOT NULL, -- 'PCS', 'PAK', 'LSN', 'CTN', 'KG', 'LTR'
    name        VARCHAR(60) NOT NULL,
    precision   SMALLINT NOT NULL DEFAULT 0 CHECK (precision BETWEEN 0 AND 6),
    UNIQUE (tenant_id, code)
);
SELECT kernel.attach_tenant_rls_policy('master.uoms');

CREATE TABLE master.tax_groups (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    code            VARCHAR(30) NOT NULL, -- 'PPN_11', 'PPN_12', 'NON_PPN', 'PPH23_2'
    name            VARCHAR(100) NOT NULL,
    rate_pct        NUMERIC(7, 4) NOT NULL DEFAULT 0,
    is_withholding  BOOLEAN NOT NULL DEFAULT FALSE,
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (tenant_id, code)
);
SELECT kernel.attach_tenant_rls_policy('master.tax_groups');

-- 3. Item Categories & Master Item Catalog
CREATE TABLE master.item_categories (
    id          UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id   UUID NOT NULL REFERENCES kernel.tenants(id),
    parent_id   UUID REFERENCES master.item_categories(id),
    code        VARCHAR(40) NOT NULL,
    name        VARCHAR(120) NOT NULL,
    UNIQUE (tenant_id, code)
);
SELECT kernel.attach_tenant_rls_policy('master.item_categories');

CREATE TABLE master.items (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    sku                 VARCHAR(64) NOT NULL,
    name                VARCHAR(250) NOT NULL,
    category_id         UUID NOT NULL REFERENCES master.item_categories(id),
    item_type           VARCHAR(20) NOT NULL DEFAULT 'STOCK'
                        CHECK (item_type IN ('STOCK', 'SERVICE', 'NON_STOCK_EXPENSE', 'BUNDLE')),
    base_uom_id         UUID NOT NULL REFERENCES master.uoms(id),
    track_batch         BOOLEAN NOT NULL DEFAULT FALSE,
    track_serial        BOOLEAN NOT NULL DEFAULT FALSE,
    has_expiry          BOOLEAN NOT NULL DEFAULT FALSE,
    standard_cost       NUMERIC(20, 6) NOT NULL DEFAULT 0,
    base_selling_price  NUMERIC(20, 4) NOT NULL DEFAULT 0,
    tax_group_code      VARCHAR(30) NOT NULL DEFAULT 'PPN_11',
    min_reorder_qty     NUMERIC(20, 4) NOT NULL DEFAULT 0,
    custom_data         JSONB NOT NULL DEFAULT '{}',
    is_active           BOOLEAN NOT NULL DEFAULT TRUE,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (tenant_id, sku)
);
CREATE INDEX idx_items_category ON master.items (tenant_id, category_id);
CREATE INDEX idx_items_custom_gin ON master.items USING GIN (custom_data);
SELECT kernel.attach_tenant_rls_policy('master.items');

-- 4. Multi-UoM Conversion & Per-UoM Barcode Mapping (Crucial for Retail & Wholesale Distribution)
CREATE TABLE master.item_uom_conversions (
    id                  UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id           UUID NOT NULL REFERENCES kernel.tenants(id),
    item_id             UUID NOT NULL REFERENCES master.items(id) ON DELETE CASCADE,
    uom_id              UUID NOT NULL REFERENCES master.uoms(id),
    conversion_factor   NUMERIC(20, 6) NOT NULL CHECK (conversion_factor > 0),
    barcode             VARCHAR(64),
    is_default_purchase BOOLEAN NOT NULL DEFAULT FALSE,
    is_default_sales    BOOLEAN NOT NULL DEFAULT FALSE,
    UNIQUE (item_id, uom_id)
);
CREATE UNIQUE INDEX idx_unique_tenant_barcode
    ON master.item_uom_conversions (tenant_id, barcode)
    WHERE barcode IS NOT NULL AND barcode <> '';
SELECT kernel.attach_tenant_rls_policy('master.item_uom_conversions');

-- 5. Tiered Price Lists & Wholesale Discount Strata (e.g. Karton price + Disc 5% + 2%)
CREATE TABLE master.price_lists (
    id               UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id        UUID NOT NULL REFERENCES kernel.tenants(id),
    code             VARCHAR(40) NOT NULL,
    name             VARCHAR(120) NOT NULL,
    currency         CHAR(3) NOT NULL DEFAULT 'IDR',
    is_tax_inclusive BOOLEAN NOT NULL DEFAULT TRUE,
    is_active        BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (tenant_id, code)
);
SELECT kernel.attach_tenant_rls_policy('master.price_lists');

CREATE TABLE master.price_rules (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    price_list_id   UUID NOT NULL REFERENCES master.price_lists(id) ON DELETE CASCADE,
    item_id         UUID NOT NULL REFERENCES master.items(id) ON DELETE CASCADE,
    uom_id          UUID NOT NULL REFERENCES master.uoms(id),
    branch_id       UUID REFERENCES kernel.branches(id),
    partner_group   VARCHAR(50),
    min_qty         NUMERIC(20, 4) NOT NULL DEFAULT 1,
    unit_price      NUMERIC(20, 4) NOT NULL CHECK (unit_price >= 0),
    disc_1_pct      NUMERIC(6, 3) NOT NULL DEFAULT 0 CHECK (disc_1_pct BETWEEN 0 AND 100),
    disc_2_pct      NUMERIC(6, 3) NOT NULL DEFAULT 0 CHECK (disc_2_pct BETWEEN 0 AND 100),
    disc_amount     NUMERIC(20, 4) NOT NULL DEFAULT 0 CHECK (disc_amount >= 0),
    valid_from      DATE,
    valid_until     DATE
);
CREATE INDEX idx_price_rules_lookup ON master.price_rules (tenant_id, price_list_id, item_id, uom_id);
SELECT kernel.attach_tenant_rls_policy('master.price_rules');
