-- ============================================================================
-- Seed Helper: 1-Click Indonesian Trading, Distribution & Retail Preset
-- Provisions RBAC Roles, UoMs, Taxes, Fiscal Periods, PSAK Trading COA,
-- and Idempotent SAP Account Determination Matrix Rules.
-- ============================================================================

CREATE OR REPLACE FUNCTION kernel.seed_indonesia_trading_preset(
    p_tenant_id UUID,
    p_company_id UUID
) RETURNS VOID AS $$
DECLARE
    v_acc_ar            UUID;
    v_acc_ap            UUID;
    v_acc_inv           UUID;
    v_acc_in_transit    UUID;
    v_acc_grir          UUID;
    v_acc_freight       UUID;
    v_acc_cogs          UUID;
    v_acc_purch_exp     UUID;
    v_acc_rev           UUID;
    v_acc_disc          UUID;
    v_acc_cash          UUID;
    v_acc_ppn_in        UUID;
    v_acc_ppn_out       UUID;
    v_acc_stock_adj     UUID;
    v_acc_fx            UUID;
    v_fy_id             UUID;
    v_month             INT;
    v_p_start           DATE;
    v_p_end             DATE;
BEGIN
    PERFORM kernel.set_rls_context(p_tenant_id, p_company_id, NULL, NULL);
    PERFORM kernel.seed_default_rbac_roles(p_tenant_id);

    -- 1. Standard Distribution & Retail UoMs
    INSERT INTO master.uoms (tenant_id, code, name, precision) VALUES
        (p_tenant_id, 'PCS', 'Pieces / Eceran', 0),
        (p_tenant_id, 'PAK', 'Pack / Renceng', 0),
        (p_tenant_id, 'LSN', 'Lusin (12 Pcs)', 0),
        (p_tenant_id, 'CTN', 'Karton / Dus', 0),
        (p_tenant_id, 'KG',  'Kilogram', 3),
        (p_tenant_id, 'LTR', 'Liter', 3)
    ON CONFLICT (tenant_id, code) DO NOTHING;

    -- 2. Indonesian Tax Groups
    INSERT INTO master.tax_groups (tenant_id, code, name, rate_pct, is_withholding) VALUES
        (p_tenant_id, 'PPN_11',   'PPN 11%', 11.0000, FALSE),
        (p_tenant_id, 'NON_PPN',  'Bebas / Non-PPN', 0.0000, FALSE),
        (p_tenant_id, 'PPH23_2',  'PPh Pasal 23 Jasa (2%)', 2.0000, TRUE)
    ON CONFLICT (tenant_id, code) DO NOTHING;

    -- 3. Default Price Lists (Retail B2C Tax-Inclusive & Wholesale B2B Tax-Exclusive)
    INSERT INTO master.price_lists (tenant_id, code, name, currency, is_tax_inclusive) VALUES
        (p_tenant_id, 'RETAIL_STD',    'Harga Eceran Toko (Termasuk PPN)', 'IDR', TRUE),
        (p_tenant_id, 'WHOLESALE_B2B', 'Harga Grosir Distribusi (Belum PPN)', 'IDR', FALSE)
    ON CONFLICT (tenant_id, code) DO NOTHING;

    -- 4. Default Fiscal Year & 12 Monthly OPEN Accounting Periods (FY2026)
    INSERT INTO accounting.fiscal_years (tenant_id, company_id, year_code, start_date, end_date, is_closed)
    VALUES (p_tenant_id, p_company_id, 'FY2026', '2026-01-01', '2026-12-31', FALSE)
    ON CONFLICT (company_id, year_code) DO NOTHING;

    SELECT id INTO v_fy_id FROM accounting.fiscal_years WHERE company_id = p_company_id AND year_code = 'FY2026';

    FOR v_month IN 1..12 LOOP
        v_p_start := make_date(2026, v_month, 1);
        v_p_end := (v_p_start + INTERVAL '1 month' - INTERVAL '1 day')::DATE;
        INSERT INTO accounting.accounting_periods (
            tenant_id, company_id, fiscal_year_id, period_code, start_date, end_date, period_status
        )
        VALUES (
            p_tenant_id, p_company_id, v_fy_id,
            '2026-' || LPAD(v_month::TEXT, 2, '0'),
            v_p_start, v_p_end, 'OPEN'
        )
        ON CONFLICT (company_id, period_code) DO NOTHING;
    END LOOP;

    -- 5. PSAK Trading & Distribution Chart of Accounts
    INSERT INTO accounting.chart_of_accounts (tenant_id, company_id, code, name, root_type, account_role, is_group)
    VALUES
        (p_tenant_id, p_company_id, '110100', 'Kas & Setara Kas / Kasir Toko', 'ASSET', 'CASH_BANK', FALSE),
        (p_tenant_id, p_company_id, '110200', 'Piutang Usaha Pelanggan (AR)', 'ASSET', 'RECEIVABLE', FALSE),
        (p_tenant_id, p_company_id, '110300', 'Persediaan Barang Dagang', 'ASSET', 'INVENTORY_ASSET', FALSE),
        (p_tenant_id, p_company_id, '110350', 'Persediaan Dalam Perjalanan (In-Transit)', 'ASSET', 'STOCK_IN_TRANSIT', FALSE),
        (p_tenant_id, p_company_id, '110400', 'PPN Masukan (Input VAT)', 'ASSET', 'INPUT_TAX', FALSE),
        (p_tenant_id, p_company_id, '210100', 'Utang Usaha Vendor (AP)', 'LIABILITY', 'PAYABLE', FALSE),
        (p_tenant_id, p_company_id, '210150', 'Utang Penerimaan Barang Belum Tertagih (GR/IR Clearing)', 'LIABILITY', 'GRIR_CLEARING', FALSE),
        (p_tenant_id, p_company_id, '210160', 'Akun Kliring Biaya Kirim & Bea Masuk (Landed Cost)', 'LIABILITY', 'FREIGHT_CLEARING', FALSE),
        (p_tenant_id, p_company_id, '210200', 'PPN Keluaran (Output VAT)', 'LIABILITY', 'OUTPUT_TAX', FALSE),
        (p_tenant_id, p_company_id, '310100', 'Laba Ditahan', 'EQUITY', 'RETAINED_EARNINGS', FALSE),
        (p_tenant_id, p_company_id, '410100', 'Pendapatan Penjualan Dagang', 'REVENUE', 'SALES_REVENUE', FALSE),
        (p_tenant_id, p_company_id, '410200', 'Potongan & Diskon Penjualan', 'REVENUE', 'SALES_DISCOUNT', FALSE),
        (p_tenant_id, p_company_id, '510100', 'Harga Pokok Penjualan (HPP / COGS)', 'EXPENSE', 'COGS', FALSE),
        (p_tenant_id, p_company_id, '510200', 'Beban Pembelian & Jasa Non-Persediaan', 'EXPENSE', 'PURCHASE_EXPENSE', FALSE),
        (p_tenant_id, p_company_id, '520100', 'Beban Selisih Stok Opname', 'EXPENSE', 'STOCK_ADJUSTMENT', FALSE),
        (p_tenant_id, p_company_id, '710100', 'Laba/Rugi Selisih Kurs Terealisasi (Realized FX)', 'EXPENSE', 'GENERAL', FALSE)
    ON CONFLICT (company_id, code) DO NOTHING;

    SELECT id INTO v_acc_cash       FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110100';
    SELECT id INTO v_acc_ar         FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110200';
    SELECT id INTO v_acc_inv        FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110300';
    SELECT id INTO v_acc_in_transit FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110350';
    SELECT id INTO v_acc_ppn_in     FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110400';
    SELECT id INTO v_acc_ap         FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '210100';
    SELECT id INTO v_acc_grir       FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '210150';
    SELECT id INTO v_acc_freight    FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '210160';
    SELECT id INTO v_acc_ppn_out    FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '210200';
    SELECT id INTO v_acc_rev        FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '410100';
    SELECT id INTO v_acc_disc       FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '410200';
    SELECT id INTO v_acc_cogs       FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '510100';
    SELECT id INTO v_acc_purch_exp  FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '510200';
    SELECT id INTO v_acc_stock_adj  FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '520100';
    SELECT id INTO v_acc_fx         FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '710100';

    -- 6. SAP-Style Account Determination Matrix Default Rules (100% Idempotent!)
    INSERT INTO accounting.account_determination_rules (tenant_id, company_id, event_key, target_account_id)
    VALUES
        (p_tenant_id, p_company_id, 'CASH_DEFAULT',      v_acc_cash),
        (p_tenant_id, p_company_id, 'AR_CONTROL',        v_acc_ar),
        (p_tenant_id, p_company_id, 'INVENTORY_ASSET',   v_acc_inv),
        (p_tenant_id, p_company_id, 'STOCK_IN_TRANSIT',  v_acc_in_transit),
        (p_tenant_id, p_company_id, 'INPUT_TAX',         v_acc_ppn_in),
        (p_tenant_id, p_company_id, 'AP_CONTROL',        v_acc_ap),
        (p_tenant_id, p_company_id, 'GRIR_CLEARING',     v_acc_grir),
        (p_tenant_id, p_company_id, 'FREIGHT_CLEARING',  v_acc_freight),
        (p_tenant_id, p_company_id, 'OUTPUT_TAX',        v_acc_ppn_out),
        (p_tenant_id, p_company_id, 'SALES_REVENUE',     v_acc_rev),
        (p_tenant_id, p_company_id, 'SALES_DISCOUNT',    v_acc_disc),
        (p_tenant_id, p_company_id, 'COGS',              v_acc_cogs),
        (p_tenant_id, p_company_id, 'PURCHASE_EXPENSE',  v_acc_purch_exp),
        (p_tenant_id, p_company_id, 'STOCK_ADJUSTMENT',  v_acc_stock_adj),
        (p_tenant_id, p_company_id, 'FX_GAIN_LOSS',      v_acc_fx)
    ON CONFLICT DO NOTHING;
END;
$$ LANGUAGE plpgsql;
