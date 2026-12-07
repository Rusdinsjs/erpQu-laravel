-- ============================================================================
-- Migration 0001: Extensions, UUIDv7, 8 Modular Schemas, Least-Privilege Grants & RLS Helpers
-- ============================================================================

CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- 1. Create all 8 Wave-1 Modular Schemas
CREATE SCHEMA IF NOT EXISTS kernel;
CREATE SCHEMA IF NOT EXISTS master;
CREATE SCHEMA IF NOT EXISTS inventory;
CREATE SCHEMA IF NOT EXISTS sales;
CREATE SCHEMA IF NOT EXISTS pos;
CREATE SCHEMA IF NOT EXISTS procurement;
CREATE SCHEMA IF NOT EXISTS invoicing;
CREATE SCHEMA IF NOT EXISTS accounting;

-- 2. Ensure runtime role `erpqu_app` exists (least-privilege, NOBYPASSRLS)
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erpqu_app') THEN
        CREATE ROLE erpqu_app WITH
            LOGIN
            NOSUPERUSER
            NOCREATEDB
            NOCREATEROLE
            NOINHERIT
            NOREPLICATION
            NOBYPASSRLS;
    END IF;
END
$$;

-- 3. Grant USAGE & DML Default Privileges across ALL 8 schemas (Fixes legacy missing-schema bug)
DO $$
DECLARE
    s TEXT;
BEGIN
    FOREACH s IN ARRAY ARRAY['kernel', 'master', 'inventory', 'sales', 'pos', 'procurement', 'invoicing', 'accounting']
    LOOP
        EXECUTE format('GRANT USAGE ON SCHEMA %I TO erpqu_app;', s);
        EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA %I TO erpqu_app;', s);
        EXECUTE format('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA %I TO erpqu_app;', s);
        EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA %I GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO erpqu_app;', s);
        EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA %I GRANT USAGE, SELECT ON SEQUENCES TO erpqu_app;', s);
    END LOOP;
END
$$;

-- 4. Pure SQL/PLpgSQL RFC-9562 UUIDv7 Generator (Time-ordered for high-throughput B-Tree Ledgers)
CREATE OR REPLACE FUNCTION kernel.uuid_v7() RETURNS UUID AS $$
DECLARE
    v_time TIMESTAMPTZ := clock_timestamp();
    v_unix_t_ms BIGINT;
    v_rand_bytes BYTEA;
    v_hex TEXT;
BEGIN
    v_unix_t_ms := FLOOR(EXTRACT(EPOCH FROM v_time) * 1000)::BIGINT;
    v_rand_bytes := gen_random_bytes(10);
    v_hex := LPAD(TO_HEX(v_unix_t_ms), 12, '0') || ENCODE(v_rand_bytes, 'hex');
    -- Set version nibble to 7 and variant nibble to RFC 4122 (8/9/a/b)
    v_hex := OVERLAY(v_hex PLACING '7' FROM 13 FOR 1);
    v_hex := OVERLAY(v_hex PLACING TO_HEX(8 + (GET_BYTE(v_rand_bytes, 2) & 3)) FROM 17 FOR 1);
    RETURN v_hex::UUID;
END;
$$ LANGUAGE plpgsql VOLATILE;

-- 5. Unified RLS Context Setter & Accessors (Used identically by Laravel & Rust)
CREATE OR REPLACE FUNCTION kernel.set_rls_context(
    p_tenant_id UUID,
    p_company_id UUID DEFAULT NULL,
    p_branch_id UUID DEFAULT NULL,
    p_actor_id UUID DEFAULT NULL
) RETURNS VOID AS $$
BEGIN
    PERFORM set_config('app.tenant_id', COALESCE(p_tenant_id::TEXT, ''), true);
    PERFORM set_config('app.company_id', COALESCE(p_company_id::TEXT, ''), true);
    PERFORM set_config('app.branch_id', COALESCE(p_branch_id::TEXT, ''), true);
    PERFORM set_config('app.actor_id', COALESCE(p_actor_id::TEXT, ''), true);
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION kernel.current_tenant_id() RETURNS UUID AS $$
    SELECT NULLIF(current_setting('app.tenant_id', true), '')::UUID;
$$ LANGUAGE sql STABLE;

CREATE OR REPLACE FUNCTION kernel.current_company_id() RETURNS UUID AS $$
    SELECT NULLIF(current_setting('app.company_id', true), '')::UUID;
$$ LANGUAGE sql STABLE;

GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA kernel TO erpqu_app;

-- 6. Fail-Closed RLS Policy Helper (Guarantees ENABLE + FORCE + Policy on tenant-scoped tables)
CREATE OR REPLACE FUNCTION kernel.attach_tenant_rls_policy(p_table REGCLASS) RETURNS VOID AS $$
BEGIN
    EXECUTE format('ALTER TABLE %s ENABLE ROW LEVEL SECURITY;', p_table);
    EXECUTE format('ALTER TABLE %s FORCE ROW LEVEL SECURITY;', p_table);
    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation_policy ON %s;', p_table);
    EXECUTE format(
        'CREATE POLICY tenant_isolation_policy ON %s FOR ALL TO erpqu_app '
        'USING (tenant_id = kernel.current_tenant_id()) '
        'WITH CHECK (tenant_id = kernel.current_tenant_id());',
        p_table
    );
END;
$$ LANGUAGE plpgsql;

-- 7. Monthly Partition Provisioner for High-Volume Immutable Ledgers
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
BEGIN
    FOR i IN 0..(p_month_count - 1) LOOP
        v_from := (DATE_TRUNC('month', p_start_month) + (i || ' months')::INTERVAL)::DATE;
        v_to := (v_from + INTERVAL '1 month')::DATE;
        v_part_name := format('%s_p%s', p_table, TO_CHAR(v_from, 'YYYY_MM'));

        EXECUTE format(
            'CREATE TABLE IF NOT EXISTS %I.%I PARTITION OF %I.%I FOR VALUES FROM (%L) TO (%L);',
            p_schema, v_part_name, p_schema, p_table, v_from, v_to
        );
        EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE %I.%I TO erpqu_app;', p_schema, v_part_name);
        PERFORM kernel.attach_tenant_rls_policy(format('%I.%I', p_schema, v_part_name)::REGCLASS);
    END LOOP;
END;
$$ LANGUAGE plpgsql;
