-- ============================================================================
-- Migration 0900: P0 Security, RBAC Hardening & Warehouse Timestamp Alignment
-- ============================================================================

-- 1. Prevent duplicate user-role-scope assignments and accelerate per-request RBAC lookup
CREATE UNIQUE INDEX IF NOT EXISTS uq_user_role_scopes_assignment
    ON kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id)
    NULLS NOT DISTINCT;

CREATE INDEX IF NOT EXISTS idx_user_role_scopes_user
    ON kernel.user_role_scopes (tenant_id, user_id);

-- 2. Add missing created_at column to inventory.warehouses for consistent audit metadata
ALTER TABLE inventory.warehouses
    ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ NOT NULL DEFAULT NOW();

-- 3. Idempotent Standard RBAC Role Seeder per Tenant
CREATE OR REPLACE FUNCTION kernel.seed_default_rbac_roles(
    p_tenant_id UUID
) RETURNS VOID AS $$
BEGIN
    PERFORM kernel.set_rls_context(p_tenant_id, NULL, NULL, NULL);

    INSERT INTO kernel.roles (tenant_id, code, name, permissions) VALUES
        (
            p_tenant_id,
            'TENANT_ADMIN',
            'Tenant Administrator (Full Access)',
            '["*"]'::jsonb
        ),
        (
            p_tenant_id,
            'DIRECTOR',
            'Company Director / Approver',
            '[
                "kernel.modules.manage",
                "master.*",
                "studio.*",
                "inventory.*",
                "sales.*",
                "procurement.*",
                "invoicing.*",
                "accounting.*",
                "pos.*"
            ]'::jsonb
        ),
        (
            p_tenant_id,
            'OPERATIONS_STAFF',
            'Operational Staff (Creator / Non-Approver)',
            '[
                "master.partners.read",
                "master.partners.write",
                "master.items.read",
                "master.items.write",
                "master.pricing.read",
                "studio.print.preview",
                "inventory.read",
                "inventory.documents.write",
                "sales.orders.read",
                "sales.orders.write",
                "procurement.po.read",
                "procurement.po.write",
                "invoicing.invoices.read",
                "invoicing.invoices.write"
            ]'::jsonb
        ),
        (
            p_tenant_id,
            'SALES_STAFF',
            'Sales & Distribution Staff',
            '[
                "master.partners.read",
                "master.partners.write",
                "master.items.read",
                "master.pricing.read",
                "studio.print.preview",
                "sales.orders.read",
                "sales.orders.write",
                "inventory.read"
            ]'::jsonb
        ),
        (
            p_tenant_id,
            'PROCUREMENT_STAFF',
            'Procurement Buyer Staff',
            '[
                "master.partners.read",
                "master.items.read",
                "master.pricing.read",
                "studio.print.preview",
                "procurement.po.read",
                "procurement.po.write"
            ]'::jsonb
        ),
        (
            p_tenant_id,
            'WAREHOUSE_STAFF',
            'Warehouse & Inventory Operator',
            '[
                "master.items.read",
                "studio.print.preview",
                "inventory.read",
                "inventory.documents.write",
                "inventory.documents.post"
            ]'::jsonb
        ),
        (
            p_tenant_id,
            'ACCOUNTANT',
            'Finance & Accounting Officer',
            '[
                "master.partners.read",
                "master.items.read",
                "studio.print.preview",
                "invoicing.*",
                "accounting.*",
                "inventory.read"
            ]'::jsonb
        ),
        (
            p_tenant_id,
            'CASHIER',
            'Retail POS Cashier',
            '[
                "master.items.read",
                "master.pricing.read",
                "studio.print.preview",
                "inventory.read",
                "pos.terminals.read",
                "pos.shifts.operate"
            ]'::jsonb
        )
    ON CONFLICT (tenant_id, code) DO UPDATE
        SET name = EXCLUDED.name,
            permissions = EXCLUDED.permissions;
END;
$$ LANGUAGE plpgsql;

GRANT EXECUTE ON FUNCTION kernel.seed_default_rbac_roles(UUID) TO erpqu_app;
