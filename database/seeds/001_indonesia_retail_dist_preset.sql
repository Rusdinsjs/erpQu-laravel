-- ============================================================================
-- Seed Helper: 1-Click Indonesian Trading, Distribution & Retail Preset
-- Provisions UoMs, Taxes, PSAK Trading COA, and SAP Account Determination Matrix
-- ============================================================================

CREATE OR REPLACE FUNCTION kernel.seed_indonesia_trading_preset(
    p_tenant_id UUID,
    p_company_id UUID
) RETURNS VOID AS $$
DECLARE
    v_acc_ar            UUID;
    v_acc_ap            UUID;
    v_acc_inv           UUID;
    v_acc_grir          UUID;
    v_acc_cogs          UUID;
    v_acc_rev           UUID;
    v_acc_disc          UUID;
    v_acc_cash          UUID;
    v_acc_ppn_in        UUID;
    v_acc_ppn_out       UUID;
    v_acc_stock_adj     UUID;
BEGIN
    PERFORM kernel.set_rls_context(p_tenant_id, p_company_id, NULL, NULL);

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

    -- 4. PSAK Trading & Distribution Chart of Accounts
    INSERT INTO accounting.chart_of_accounts (tenant_id, company_id, code, name, root_type, account_role, is_group)
    VALUES
        (p_tenant_id, p_company_id, '110100', 'Kas & Setara Kas / Kasir Toko', 'ASSET', 'CASH_BANK', FALSE),
        (p_tenant_id, p_company_id, '110200', 'Piutang Usaha Pelanggan (AR)', 'ASSET', 'RECEIVABLE', FALSE),
        (p_tenant_id, p_company_id, '110300', 'Persediaan Barang Dagang', 'ASSET', 'INVENTORY_ASSET', FALSE),
        (p_tenant_id, p_company_id, '110400', 'PPN Masukan (Input VAT)', 'ASSET', 'INPUT_TAX', FALSE),
        (p_tenant_id, p_company_id, '210100', 'Utang Usaha Vendor (AP)', 'LIABILITY', 'PAYABLE', FALSE),
        (p_tenant_id, p_company_id, '210150', 'Utang Penerimaan Barang Belum Tertagih (GR/IR Clearing)', 'LIABILITY', 'GRIR_CLEARING', FALSE),
        (p_tenant_id, p_company_id, '210200', 'PPN Keluaran (Output VAT)', 'LIABILITY', 'OUTPUT_TAX', FALSE),
        (p_tenant_id, p_company_id, '310100', 'Laba Ditahan', 'EQUITY', 'RETAINED_EARNINGS', FALSE),
        (p_tenant_id, p_company_id, '410100', 'Pendapatan Penjualan Dagang', 'REVENUE', 'SALES_REVENUE', FALSE),
        (p_tenant_id, p_company_id, '410200', 'Potongan & Diskon Penjualan', 'REVENUE', 'SALES_DISCOUNT', FALSE),
        (p_tenant_id, p_company_id, '510100', 'Harga Pokok Penjualan (HPP / COGS)', 'EXPENSE', 'COGS', FALSE),
        (p_tenant_id, p_company_id, '520100', 'Beban Selisih Stok Opname', 'EXPENSE', 'STOCK_ADJUSTMENT', FALSE)
    ON CONFLICT (company_id, code) DO NOTHING;

    SELECT id INTO v_acc_cash      FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110100';
    SELECT id INTO v_acc_ar        FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110200';
    SELECT id INTO v_acc_inv       FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110300';
    SELECT id INTO v_acc_ppn_in    FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '110400';
    SELECT id INTO v_acc_ap        FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '210100';
    SELECT id INTO v_acc_grir      FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '210150';
    SELECT id INTO v_acc_ppn_out   FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '210200';
    SELECT id INTO v_acc_rev       FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '410100';
    SELECT id INTO v_acc_disc      FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '410200';
    SELECT id INTO v_acc_cogs      FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '510100';
    SELECT id INTO v_acc_stock_adj FROM accounting.chart_of_accounts WHERE company_id = p_company_id AND code = '520100';

    -- 5. SAP-Style Account Determination Matrix Default Rules (Fallback Company-Wide Rules)
    INSERT INTO accounting.account_determination_rules (tenant_id, company_id, event_key, target_account_id)
    VALUES
        (p_tenant_id, p_company_id, 'CASH_DEFAULT',      v_acc_cash),
        (p_tenant_id, p_company_id, 'AR_CONTROL',        v_acc_ar),
        (p_tenant_id, p_company_id, 'INVENTORY_ASSET',   v_acc_inv),
        (p_tenant_id, p_company_id, 'INPUT_TAX',         v_acc_ppn_in),
        (p_tenant_id, p_company_id, 'AP_CONTROL',        v_acc_ap),
        (p_tenant_id, p_company_id, 'GRIR_CLEARING',     v_acc_grir),
        (p_tenant_id, p_company_id, 'OUTPUT_TAX',        v_acc_ppn_out),
        (p_tenant_id, p_company_id, 'SALES_REVENUE',     v_acc_rev),
        (p_tenant_id, p_company_id, 'SALES_DISCOUNT',    v_acc_disc),
        (p_tenant_id, p_company_id, 'COGS',              v_acc_cogs),
        (p_tenant_id, p_company_id, 'STOCK_ADJUSTMENT',  v_acc_stock_adj);
END;
$$ LANGUAGE plpgsql;
