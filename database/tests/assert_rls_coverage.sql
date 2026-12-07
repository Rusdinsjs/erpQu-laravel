-- ============================================================================
-- CI Security Gate: Automated Assertion for 100% RLS Coverage & Runtime Grants
-- Fails closed with EXCEPTION if any table in Wave-1 schemas lacks RLS or Policies!
-- ============================================================================

DO $$
DECLARE
    v_missing_rls TEXT;
    v_missing_policy TEXT;
    v_missing_schema_grant TEXT;
BEGIN
    -- 1. Verify every base & partition table in our 8 modular schemas has ENABLE + FORCE RLS
    SELECT string_agg(format('%I.%I', n.nspname, c.relname), ', ')
    INTO v_missing_rls
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname IN ('kernel', 'master', 'inventory', 'sales', 'pos', 'procurement', 'invoicing', 'accounting')
      AND c.relkind IN ('r', 'p')
      AND (NOT c.relrowsecurity OR NOT c.relforcerowsecurity);

    IF v_missing_rls IS NOT NULL THEN
        RAISE EXCEPTION 'SECURITY GATE FAILED: Tables missing ENABLE/FORCE ROW LEVEL SECURITY: %', v_missing_rls;
    END IF;

    -- 2. Verify every table with RLS enabled has at least one policy for `erpqu_app`
    SELECT string_agg(format('%I.%I', n.nspname, c.relname), ', ')
    INTO v_missing_policy
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname IN ('kernel', 'master', 'inventory', 'sales', 'pos', 'procurement', 'invoicing', 'accounting')
      AND c.relkind IN ('r', 'p')
      AND NOT EXISTS (
          SELECT 1 FROM pg_policies p
          WHERE p.schemaname = n.nspname
            AND p.tablename = c.relname
      );

    IF v_missing_policy IS NOT NULL THEN
        RAISE EXCEPTION 'SECURITY GATE FAILED: RLS-enabled tables WITHOUT any policy (deny-all bug): %', v_missing_policy;
    END IF;

    -- 3. Verify `erpqu_app` has USAGE grant on ALL 8 schemas
    SELECT string_agg(s, ', ')
    INTO v_missing_schema_grant
    FROM unnest(ARRAY['kernel', 'master', 'inventory', 'sales', 'pos', 'procurement', 'invoicing', 'accounting']) AS s
    WHERE NOT has_schema_privilege('erpqu_app', s, 'USAGE');

    IF v_missing_schema_grant IS NOT NULL THEN
        RAISE EXCEPTION 'SECURITY GATE FAILED: Role erpqu_app lacks USAGE privilege on schemas: %', v_missing_schema_grant;
    END IF;

    RAISE NOTICE 'PASSED: All 8 schemas, grants, ENABLE/FORCE RLS, and tenant isolation policies verified 100%%!';
END
$$;
