-- ============================================================================
-- Migration 0100: Schema `kernel` (Ring 0 Foundation: Org Hierarchy, IAM, Module Entitlement, Workflow & Outbox)
-- ============================================================================

-- 1. Tenants (Top-level SaaS / Enterprise Holding Group)
CREATE TABLE kernel.tenants (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    slug            VARCHAR(64) UNIQUE NOT NULL,
    name            VARCHAR(150) NOT NULL,
    plan_tier       VARCHAR(32) NOT NULL DEFAULT 'MODULAR',
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE kernel.tenants ENABLE ROW LEVEL SECURITY;
ALTER TABLE kernel.tenants FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_self_policy ON kernel.tenants
    FOR ALL TO erpqu_app
    USING (id = kernel.current_tenant_id())
    WITH CHECK (id = kernel.current_tenant_id());

-- 2. Companies (SAP Company Code / Legal Entity PT/CV)
CREATE TABLE kernel.companies (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    code            VARCHAR(20) NOT NULL,
    legal_name      VARCHAR(200) NOT NULL,
    tax_id_npwp     VARCHAR(32),
    is_pkp          BOOLEAN NOT NULL DEFAULT FALSE,
    base_currency   CHAR(3) NOT NULL DEFAULT 'IDR',
    costing_method  VARCHAR(20) NOT NULL DEFAULT 'MOVING_AVG'
                    CHECK (costing_method IN ('MOVING_AVG', 'FIFO')),
    custom_data     JSONB NOT NULL DEFAULT '{}',
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (tenant_id, code)
);
SELECT kernel.attach_tenant_rls_policy('kernel.companies');

-- 3. Branches (SAP Plant / Retail Store / Distribution Depo)
CREATE TABLE kernel.branches (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    code            VARCHAR(20) NOT NULL,
    name            VARCHAR(150) NOT NULL,
    branch_type     VARCHAR(25) NOT NULL DEFAULT 'RETAIL_STORE'
                    CHECK (branch_type IN ('HQ', 'DISTRIBUTION_DEPO', 'RETAIL_STORE', 'WAREHOUSE_HUB')),
    address_json    JSONB NOT NULL DEFAULT '{}',
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (company_id, code)
);
SELECT kernel.attach_tenant_rls_policy('kernel.branches');

-- 4. Tenant Module Entitlements (Drives Commercial Licensing & Auto-Bridge Activation)
CREATE TABLE kernel.tenant_modules (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID REFERENCES kernel.companies(id),
    module_code     VARCHAR(50) NOT NULL,
    is_enabled      BOOLEAN NOT NULL DEFAULT TRUE,
    activated_at    TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at      TIMESTAMPTZ,
    UNIQUE NULLS NOT DISTINCT (tenant_id, company_id, module_code)
);
SELECT kernel.attach_tenant_rls_policy('kernel.tenant_modules');

-- 5. Users & Multi-Company RBAC
CREATE TABLE kernel.users (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    email           VARCHAR(180) NOT NULL,
    full_name       VARCHAR(150) NOT NULL,
    password_hash   TEXT NOT NULL,
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    last_login_at   TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (tenant_id, email)
);
SELECT kernel.attach_tenant_rls_policy('kernel.users');

CREATE TABLE kernel.roles (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    code            VARCHAR(50) NOT NULL,
    name            VARCHAR(100) NOT NULL,
    permissions     JSONB NOT NULL DEFAULT '[]',
    UNIQUE (tenant_id, code)
);
SELECT kernel.attach_tenant_rls_policy('kernel.roles');

CREATE TABLE kernel.user_role_scopes (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    user_id         UUID NOT NULL REFERENCES kernel.users(id) ON DELETE CASCADE,
    role_id         UUID NOT NULL REFERENCES kernel.roles(id) ON DELETE CASCADE,
    company_id      UUID REFERENCES kernel.companies(id), -- NULL = all companies in tenant
    branch_id       UUID REFERENCES kernel.branches(id)   -- NULL = all branches in company
);
SELECT kernel.attach_tenant_rls_policy('kernel.user_role_scopes');

-- 6. Running Number Series (ERPNext-style gap-controlled document numbering)
CREATE TABLE kernel.number_series (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    doctype         VARCHAR(64) NOT NULL,
    prefix_pattern  VARCHAR(50) NOT NULL, -- e.g. "SO/{BRANCH}/{YYYY}{MM}/"
    current_value   BIGINT NOT NULL DEFAULT 0,
    padding_digits  SMALLINT NOT NULL DEFAULT 5,
    UNIQUE (company_id, doctype, prefix_pattern)
);
SELECT kernel.attach_tenant_rls_policy('kernel.number_series');

-- 7. Dynamic Approval Matrices & Requests (Maker-Checker SoD enforced)
CREATE TABLE kernel.approval_matrices (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    doctype         VARCHAR(64) NOT NULL,
    step_order      SMALLINT NOT NULL,
    min_amount      NUMERIC(20, 4) NOT NULL DEFAULT 0,
    max_amount      NUMERIC(20, 4),
    approver_role   VARCHAR(50) NOT NULL,
    enforce_sod     BOOLEAN NOT NULL DEFAULT TRUE, -- Submitter cannot approve own document
    is_active       BOOLEAN NOT NULL DEFAULT TRUE
);
SELECT kernel.attach_tenant_rls_policy('kernel.approval_matrices');

CREATE TABLE kernel.approval_logs (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID NOT NULL REFERENCES kernel.companies(id),
    doctype         VARCHAR(64) NOT NULL,
    document_id     UUID NOT NULL,
    step_order      SMALLINT NOT NULL,
    action          VARCHAR(20) NOT NULL CHECK (action IN ('SUBMITTED', 'APPROVED', 'REJECTED')),
    actor_user_id   UUID NOT NULL REFERENCES kernel.users(id),
    notes           TEXT,
    acted_at        TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
SELECT kernel.attach_tenant_rls_policy('kernel.approval_logs');

-- 8. Metadata Custom Fields (Clean Core Customization Engine)
CREATE TABLE kernel.custom_field_definitions (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    target_doctype  VARCHAR(64) NOT NULL,
    field_key       VARCHAR(64) NOT NULL,
    field_label     VARCHAR(120) NOT NULL,
    field_type      VARCHAR(30) NOT NULL
                    CHECK (field_type IN ('TEXT', 'NUMBER', 'DECIMAL', 'DATE', 'DATETIME', 'BOOLEAN', 'SELECT')),
    is_required     BOOLEAN NOT NULL DEFAULT FALSE,
    default_value   TEXT,
    options_json    JSONB NOT NULL DEFAULT '{}',
    sort_order      SMALLINT NOT NULL DEFAULT 0,
    UNIQUE (tenant_id, target_doctype, field_key)
);
SELECT kernel.attach_tenant_rls_policy('kernel.custom_field_definitions');

-- 9. Append-Only Audit Trail & Transactional Outbox + Idempotency Keys
CREATE TABLE kernel.idempotency_keys (
    idempotency_key VARCHAR(120) NOT NULL,
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    command_name    VARCHAR(80) NOT NULL,
    response_json   JSONB NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (tenant_id, idempotency_key)
);
SELECT kernel.attach_tenant_rls_policy('kernel.idempotency_keys');

CREATE TABLE kernel.audit_logs (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID,
    actor_user_id   UUID,
    action          VARCHAR(50) NOT NULL,
    doctype         VARCHAR(64) NOT NULL,
    document_id     UUID NOT NULL,
    diff_json       JSONB NOT NULL DEFAULT '{}',
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX idx_audit_logs_doc ON kernel.audit_logs (tenant_id, doctype, document_id);
SELECT kernel.attach_tenant_rls_policy('kernel.audit_logs');

CREATE TABLE kernel.outbox_events (
    id              UUID PRIMARY KEY DEFAULT kernel.uuid_v7(),
    tenant_id       UUID NOT NULL REFERENCES kernel.tenants(id),
    company_id      UUID,
    event_type      VARCHAR(100) NOT NULL,
    aggregate_type  VARCHAR(64) NOT NULL,
    aggregate_id    UUID NOT NULL,
    idempotency_key VARCHAR(120) NOT NULL,
    payload         JSONB NOT NULL,
    status          VARCHAR(20) NOT NULL DEFAULT 'PENDING'
                    CHECK (status IN ('PENDING', 'PUBLISHED', 'DLQ')),
    retry_count     INT NOT NULL DEFAULT 0,
    last_error      TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    published_at    TIMESTAMPTZ,
    UNIQUE (tenant_id, idempotency_key)
);
CREATE INDEX idx_outbox_pending ON kernel.outbox_events (status, created_at) WHERE status = 'PENDING';
SELECT kernel.attach_tenant_rls_policy('kernel.outbox_events');
