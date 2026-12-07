import { useCallback, useEffect, useState } from 'react';
import {
  Blocks,
  Boxes,
  CheckCircle2,
  FileSpreadsheet,
  Landmark,
  Link2,
  LogOut,
  RefreshCw,
  ShoppingBag,
  ShoppingCart,
  Store,
  Users,
} from 'lucide-react';
import { apiRequest, type BootstrapPayload, type ModuleManifest } from './api';

type ActiveTab =
  | 'app-store'
  | 'partners'
  | 'inventory'
  | 'sales'
  | 'procurement'
  | 'invoicing'
  | 'accounting';

const DEMO_TENANT_ID = '0193a200-0000-7000-8000-000000000100';

export default function App() {
  const [token, setToken] = useState<string | null>(() => localStorage.getItem('erpqu_jwt'));
  const [tenantIdInput, setTenantIdInput] = useState(DEMO_TENANT_ID);
  const [emailInput, setEmailInput] = useState('admin@erpqu.id');
  const [passwordInput, setPasswordInput] = useState('password');
  const [authError, setAuthError] = useState<string | null>(null);

  const [catalog, setCatalog] = useState<ModuleManifest[]>([]);
  const [bootstrap, setBootstrap] = useState<BootstrapPayload | null>(null);
  const [activeTab, setActiveTab] = useState<ActiveTab>('app-store');
  const [loading, setLoading] = useState(false);
  const [bannerMsg, setBannerMsg] = useState<string | null>(null);

  // Domain views state
  const [partners, setPartners] = useState<Array<Record<string, unknown>>>([]);
  const [balances, setBalances] = useState<Array<Record<string, unknown>>>([]);
  const [reconciliation, setReconciliation] = useState<Record<string, unknown> | null>(null);
  const [salesOrders, setSalesOrders] = useState<Array<Record<string, unknown>>>([]);
  const [purchaseOrders, setPurchaseOrders] = useState<Array<Record<string, unknown>>>([]);
  const [invoices, setInvoices] = useState<Array<Record<string, unknown>>>([]);
  const [trialBalance, setTrialBalance] = useState<{
    is_balanced: boolean;
    total_debit: string;
    total_credit: string;
    accounts: Array<Record<string, unknown>>;
  } | null>(null);

  const hasMod = useCallback(
    (code: string) => bootstrap?.effective_modules_and_bridges.includes(code) ?? false,
    [bootstrap],
  );

  const loadBootstrapAndCatalog = useCallback(async (jwt: string) => {
    setLoading(true);
    try {
      const [catRes, bootRes] = await Promise.all([
        apiRequest<{ manifests: ModuleManifest[] }>('/api/v1/kernel/catalog', jwt),
        apiRequest<BootstrapPayload>('/api/v1/kernel/bootstrap', jwt),
      ]);
      setCatalog(catRes.manifests);
      setBootstrap(bootRes);
    } catch (err) {
      setAuthError(err instanceof Error ? err.message : 'Session expired');
      localStorage.removeItem('erpqu_jwt');
      setToken(null);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (token) {
      void loadBootstrapAndCatalog(token);
    }
  }, [token, loadBootstrapAndCatalog]);

  const loadTabData = useCallback(async () => {
    if (!token || !bootstrap) return;
    try {
      if (activeTab === 'partners') {
        const res = await apiRequest<{ data: Array<Record<string, unknown>> }>('/api/v1/master/partners', token);
        setPartners(res.data);
      } else if (activeTab === 'inventory' && hasMod('inventory')) {
        const res = await apiRequest<{ data: Array<Record<string, unknown>> }>('/api/v1/inventory/balances', token);
        setBalances(res.data);
        if (hasMod('bridge.inventory_accounting')) {
          const rec = await apiRequest<Record<string, unknown>>('/api/v1/bridges/inventory-accounting/reconciliation', token);
          setReconciliation(rec);
        } else {
          setReconciliation(null);
        }
      } else if (activeTab === 'sales' && hasMod('sales')) {
        const res = await apiRequest<{ data: Array<Record<string, unknown>> }>('/api/v1/sales/orders', token);
        setSalesOrders(res.data);
      } else if (activeTab === 'procurement' && hasMod('procurement')) {
        const res = await apiRequest<{ data: Array<Record<string, unknown>> }>('/api/v1/procurement/purchase-orders', token);
        setPurchaseOrders(res.data);
      } else if (activeTab === 'invoicing' && hasMod('invoicing')) {
        const res = await apiRequest<{ data: Array<Record<string, unknown>> }>('/api/v1/invoicing/invoices', token);
        setInvoices(res.data);
      } else if (activeTab === 'accounting' && hasMod('accounting')) {
        const res = await apiRequest<{
          is_balanced: boolean;
          total_debit: string;
          total_credit: string;
          accounts: Array<Record<string, unknown>>;
        }>('/api/v1/accounting/reports/trial-balance', token);
        setTrialBalance(res);
      }
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : 'Failed loading module data');
    }
  }, [activeTab, bootstrap, hasMod, token]);

  useEffect(() => {
    void loadTabData();
  }, [loadTabData]);

  async function handleLogin(e: React.FormEvent) {
    e.preventDefault();
    setAuthError(null);
    try {
      const res = await apiRequest<{ access_token: string }>('/api/v1/auth/login', null, {
        method: 'POST',
        body: JSON.stringify({
          tenant_id: tenantIdInput.trim(),
          email: emailInput.trim(),
          password: passwordInput,
        }),
      });
      localStorage.setItem('erpqu_jwt', res.access_token);
      setToken(res.access_token);
    } catch (err) {
      setAuthError(err instanceof Error ? err.message : 'Login gagal');
    }
  }

  async function handleToggleModule(moduleCode: string, enable: boolean) {
    if (!token) return;
    setBannerMsg(null);
    try {
      const res = await apiRequest<{ effective_modules_and_bridges: string[] }>(
        '/api/v1/kernel/modules/toggle',
        token,
        {
          method: 'POST',
          body: JSON.stringify({ module_code: moduleCode, is_enabled: enable }),
        },
      );
      setBootstrap((prev) =>
        prev ? { ...prev, effective_modules_and_bridges: res.effective_modules_and_bridges } : prev,
      );
      setBannerMsg(
        `Modul '${moduleCode}' berhasil di-${enable ? 'aktifkan' : 'nonaktifkan'} — Auto-Bridge diperbarui otomatis!`,
      );
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : 'Gagal mengubah status modul');
    }
  }

  if (!token) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-900 p-4">
        <div className="w-full max-w-md rounded-2xl bg-white p-8 shadow-2xl">
          <div className="mb-6">
            <span className="inline-block rounded-full bg-indigo-100 px-3 py-1 text-xs font-semibold text-indigo-700">
              Dual-Engine ERP (Laravel 12 + Rust)
            </span>
            <h1 className="mt-2 text-2xl font-bold text-slate-900">ErpQu Enterprise</h1>
            <p className="text-sm text-slate-500">
              Composable ERP — Odoo Modularity × ERPNext Metadata × SAP FI/CO Governance
            </p>
          </div>

          {authError && (
            <div className="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700 border border-red-200">
              {authError}
            </div>
          )}

          <form onSubmit={handleLogin} className="space-y-4">
            <div>
              <label className="block text-xs font-semibold uppercase text-slate-600">Tenant UUID</label>
              <input
                value={tenantIdInput}
                onChange={(e) => setTenantIdInput(e.target.value)}
                className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono"
                required
              />
            </div>
            <div>
              <label className="block text-xs font-semibold uppercase text-slate-600">Email</label>
              <input
                type="email"
                value={emailInput}
                onChange={(e) => setEmailInput(e.target.value)}
                className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                required
              />
            </div>
            <div>
              <label className="block text-xs font-semibold uppercase text-slate-600">Password</label>
              <input
                type="password"
                value={passwordInput}
                onChange={(e) => setPasswordInput(e.target.value)}
                className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                required
              />
            </div>
            <button
              type="submit"
              className="w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 cursor-pointer"
            >
              Masuk ke Workspace RLS
            </button>
          </form>
        </div>
      </div>
    );
  }

  const sellableModules = catalog.filter((m) => m.type === 'module');
  const autoBridges = catalog.filter((m) => m.type === 'bridge');

  return (
    <div className="min-h-screen flex bg-slate-100">
      {/* Dynamic Composable Sidebar — ONLY renders purchased/enabled modules! */}
      <aside className="w-68 bg-slate-900 text-slate-200 flex flex-col justify-between p-4 shrink-0">
        <div>
          <div className="px-2 py-3 border-b border-slate-800">
            <div className="text-lg font-bold text-white">ErpQu Enterprise</div>
            <div className="text-xs text-slate-400 truncate">
              {bootstrap?.company?.legal_name ?? 'Loading...'}
            </div>
            <div className="mt-1 inline-flex items-center gap-1 rounded bg-emerald-950 px-2 py-0.5 text-[11px] text-emerald-400 border border-emerald-800">
              RLS Isolated • {bootstrap?.company?.costing_method}
            </div>
          </div>

          <nav className="mt-4 space-y-1 text-sm">
            <button
              onClick={() => setActiveTab('app-store')}
              className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                activeTab === 'app-store' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
              }`}
            >
              <Blocks className="w-4 h-4" /> Modul & Auto-Bridge Store
            </button>

            <button
              onClick={() => setActiveTab('partners')}
              className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                activeTab === 'partners' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
              }`}
            >
              <Users className="w-4 h-4" /> Unified Business Partners
            </button>

            <div className="pt-3 pb-1 px-3 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
              Modul Komersial Aktif
            </div>

            {hasMod('inventory') && (
              <button
                onClick={() => setActiveTab('inventory')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'inventory' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <Boxes className="w-4 h-4" /> Inventory & Multi-UoM ATP
              </button>
            )}

            {hasMod('sales') && (
              <button
                onClick={() => setActiveTab('sales')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'sales' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <ShoppingCart className="w-4 h-4" /> Sales & Grosir (O2C)
              </button>
            )}

            {hasMod('procurement') && (
              <button
                onClick={() => setActiveTab('procurement')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'procurement' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <ShoppingBag className="w-4 h-4" /> Procurement (P2P)
              </button>
            )}

            {hasMod('invoicing') && (
              <button
                onClick={() => setActiveTab('invoicing')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'invoicing' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <FileSpreadsheet className="w-4 h-4" /> Invoicing & AR/AP (Lite)
              </button>
            )}

            {hasMod('accounting') && (
              <button
                onClick={() => setActiveTab('accounting')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'accounting' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <Landmark className="w-4 h-4" /> Accounting FI/CO (SAP)
              </button>
            )}

            {hasMod('pos') && (
              <a
                href="http://localhost:5176"
                target="_blank"
                rel="noreferrer"
                className="w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left text-amber-300 hover:bg-slate-800"
              >
                <Store className="w-4 h-4" /> Buka Kasir POS Offline ↗
              </a>
            )}
          </nav>
        </div>

        <button
          onClick={() => {
            localStorage.removeItem('erpqu_jwt');
            setToken(null);
          }}
          className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-400 hover:bg-slate-800 hover:text-white cursor-pointer"
        >
          <LogOut className="w-4 h-4" /> Keluar Sesi
        </button>
      </aside>

      {/* Main Workspace */}
      <main className="flex-1 p-8 overflow-y-auto">
        <div className="flex items-center justify-between mb-6">
          <div>
            <h2 className="text-2xl font-bold text-slate-900">
              {activeTab === 'app-store' && 'App Store Modul Komersial & Auto-Bridge Engine'}
              {activeTab === 'partners' && 'Master Unified Business Partners (Ring 0)'}
              {activeTab === 'inventory' && 'Inventory Saldo Multi-UoM, ATP & Rekonsiliasi GL'}
              {activeTab === 'sales' && 'Sales & Distribusi Grosir (Order-to-Cash)'}
              {activeTab === 'procurement' && 'Procurement & 3-Way Matching (Procure-to-Pay)'}
              {activeTab === 'invoicing' && 'Invoicing Lite (AR/AP Mandiri Tanpa Wajib COA)'}
              {activeTab === 'accounting' && 'Enterprise Accounting FI/CO & Trial Balance (Rust GL)'}
            </h2>
            <p className="text-sm text-slate-500">
              Cabang Aktif: {bootstrap?.branches?.[0]?.name ?? '-'} ({bootstrap?.company?.code})
            </p>
          </div>
          <button
            onClick={() => token && void loadBootstrapAndCatalog(token).then(loadTabData)}
            disabled={loading}
            className="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-sm font-medium hover:bg-slate-50 cursor-pointer"
          >
            <RefreshCw className={`w-4 h-4 ${loading ? 'animate-spin' : ''}`} /> Segarkan
          </button>
        </div>

        {bannerMsg && (
          <div className="mb-6 rounded-xl bg-indigo-50 border border-indigo-200 px-4 py-3 text-sm text-indigo-900">
            {bannerMsg}
          </div>
        )}

        {activeTab === 'app-store' && (
          <div className="space-y-8">
            <section>
              <h3 className="text-sm font-bold uppercase tracking-wider text-slate-500 mb-3">
                1. Modul Komersial (Bisa Dibeli & Diaktifkan Satuan oleh Pelanggan)
              </h3>
              <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                {sellableModules.map((mod) => {
                  const enabled = hasMod(mod.id);
                  return (
                    <div
                      key={mod.id}
                      className={`rounded-xl border p-5 bg-white shadow-xs transition ${
                        enabled ? 'border-indigo-500 ring-1 ring-indigo-500' : 'border-slate-200'
                      }`}
                    >
                      <div className="flex items-start justify-between">
                        <div>
                          <span className="text-xs font-mono uppercase text-slate-400">
                            Ring {mod.ring} • {mod.id}
                          </span>
                          <h4 className="font-bold text-slate-900 mt-0.5">{mod.name}</h4>
                        </div>
                        <span
                          className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${
                            enabled ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'
                          }`}
                        >
                          {enabled ? 'AKTIF' : 'NONAKTIF'}
                        </span>
                      </div>
                      <p className="mt-2 text-xs text-slate-600 leading-relaxed">{mod.description}</p>
                      <button
                        onClick={() => void handleToggleModule(mod.id, !enabled)}
                        className={`mt-4 w-full rounded-lg px-3 py-2 text-xs font-semibold cursor-pointer ${
                          enabled
                            ? 'bg-slate-100 text-slate-700 hover:bg-red-50 hover:text-red-700'
                            : 'bg-indigo-600 text-white hover:bg-indigo-700'
                        }`}
                      >
                        {enabled ? 'Nonaktifkan Modul' : 'Aktifkan / Beli Modul'}
                      </button>
                    </div>
                  );
                })}
              </div>
            </section>

            <section>
              <h3 className="text-sm font-bold uppercase tracking-wider text-slate-500 mb-3">
                2. Status Auto-Bridge Modules (Otomatis Menyala Saat Kedua Modul Terpenuhi)
              </h3>
              <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                {autoBridges.map((br) => {
                  const active = hasMod(br.id);
                  return (
                    <div
                      key={br.id}
                      className={`flex items-start gap-3 rounded-xl border p-4 ${
                        active
                          ? 'bg-emerald-50/70 border-emerald-300'
                          : 'bg-slate-50 border-slate-200 opacity-65'
                      }`}
                    >
                      {active ? (
                        <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                      ) : (
                        <Link2 className="w-5 h-5 text-slate-400 shrink-0 mt-0.5" />
                      )}
                      <div>
                        <div className="flex items-center gap-2">
                          <span className="font-semibold text-sm text-slate-900">{br.name}</span>
                          <span className="text-[11px] font-mono text-slate-500">
                            [{br.requires.join(' + ')}]
                          </span>
                        </div>
                        <p className="text-xs text-slate-600 mt-0.5">{br.description}</p>
                      </div>
                    </div>
                  );
                })}
              </div>
            </section>
          </div>
        )}

        {activeTab === 'inventory' && (
          <div className="space-y-6">
            {reconciliation && (
              <div className="rounded-xl bg-emerald-50 border border-emerald-300 p-4 flex items-center justify-between">
                <div>
                  <div className="text-xs font-bold uppercase text-emerald-800">
                    Audit Rekonsiliasi Bridge `inventory_accounting` (Sub-Ledger vs Buku Besar GL)
                  </div>
                  <div className="text-sm text-emerald-950 mt-1">
                    Nilai Kartu Stok: <strong>Rp {String(reconciliation.subledger_stock_value)}</strong> •
                    Saldo Akun Persediaan GL: <strong>Rp {String(reconciliation.gl_inventory_asset_balance)}</strong> •
                    Selisih: <strong>Rp {String(reconciliation.variance)}</strong>
                  </div>
                </div>
                <span className="rounded-full bg-emerald-600 px-3 py-1 text-xs font-bold text-white">
                  {reconciliation.is_reconciled ? '100% RECONCILED' : 'VARIANCE DETECTED'}
                </span>
              </div>
            )}

            <div className="rounded-xl bg-white border border-slate-200 overflow-hidden">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                  <tr>
                    <th className="p-3.5">Gudang</th>
                    <th className="p-3.5">SKU / Nama Barang</th>
                    <th className="p-3.5 text-right">On Hand (Base)</th>
                    <th className="p-3.5 text-right">Reserved (SO)</th>
                    <th className="p-3.5 text-right">Available (ATP)</th>
                    <th className="p-3.5 text-right">HPP Rata-Rata</th>
                    <th className="p-3.5 text-right">Nilai Persediaan</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {balances.map((b, i) => (
                    <tr key={i}>
                      <td className="p-3.5 font-mono text-xs">{String(b.warehouse_code)}</td>
                      <td className="p-3.5">
                        <div className="font-medium">{String(b.item_name)}</div>
                        <div className="text-xs text-slate-400 font-mono">{String(b.sku)}</div>
                      </td>
                      <td className="p-3.5 text-right font-mono">
                        {Number(b.qty_on_hand).toLocaleString('id-ID')} {String(b.base_uom_code)}
                      </td>
                      <td className="p-3.5 text-right font-mono text-amber-700">
                        {Number(b.qty_reserved).toLocaleString('id-ID')}
                      </td>
                      <td className="p-3.5 text-right font-mono font-bold text-emerald-700">
                        {Number(b.qty_available_atp).toLocaleString('id-ID')}
                      </td>
                      <td className="p-3.5 text-right font-mono">
                        Rp {Number(b.moving_avg_cost).toLocaleString('id-ID')}
                      </td>
                      <td className="p-3.5 text-right font-mono font-semibold">
                        Rp {Number(b.stock_value).toLocaleString('id-ID')}
                      </td>
                    </tr>
                  ))}
                  {balances.length === 0 && (
                    <tr>
                      <td colSpan={7} className="p-6 text-center text-slate-400">
                        Belum ada saldo stok tercatat.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {activeTab === 'accounting' && trialBalance && (
          <div className="space-y-4">
            <div className="rounded-xl bg-white border border-slate-200 p-4 flex items-center justify-between">
              <div className="text-sm">
                Total Debit: <strong className="font-mono">Rp {Number(trialBalance.total_debit).toLocaleString('id-ID')}</strong> •
                Total Kredit: <strong className="font-mono">Rp {Number(trialBalance.total_credit).toLocaleString('id-ID')}</strong>
              </div>
              <span className="rounded-full bg-indigo-100 px-3 py-1 text-xs font-bold text-indigo-800">
                {trialBalance.is_balanced ? '∑ DEBIT = ∑ KREDIT (SEIMBANG)' : 'TIDAK SEIMBANG'}
              </span>
            </div>

            <div className="rounded-xl bg-white border border-slate-200 overflow-hidden">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                  <tr>
                    <th className="p-3.5">Kode Akun</th>
                    <th className="p-3.5">Nama Akun (COA PSAK)</th>
                    <th className="p-3.5">Tipe</th>
                    <th className="p-3.5 text-right">Mutasi Debit</th>
                    <th className="p-3.5 text-right">Mutasi Kredit</th>
                    <th className="p-3.5 text-right">Saldo Bersih</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {trialBalance.accounts.map((acc, idx) => (
                    <tr key={idx}>
                      <td className="p-3.5 font-mono font-semibold">{String(acc.account_code)}</td>
                      <td className="p-3.5">{String(acc.account_name)}</td>
                      <td className="p-3.5 text-xs font-mono text-slate-500">{String(acc.root_type)}</td>
                      <td className="p-3.5 text-right font-mono">
                        Rp {Number(acc.total_debit).toLocaleString('id-ID')}
                      </td>
                      <td className="p-3.5 text-right font-mono">
                        Rp {Number(acc.total_credit).toLocaleString('id-ID')}
                      </td>
                      <td className="p-3.5 text-right font-mono font-semibold">
                        Rp {Number(acc.net_balance).toLocaleString('id-ID')}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {activeTab === 'partners' && (
          <div className="rounded-xl bg-white border border-slate-200 overflow-hidden">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">Kode</th>
                  <th className="p-3.5">Nama Partner</th>
                  <th className="p-3.5">Peran</th>
                  <th className="p-3.5">Grup / Segmen</th>
                  <th className="p-3.5 text-right">Limit Kredit</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {partners.map((p, i) => (
                  <tr key={i}>
                    <td className="p-3.5 font-mono text-xs">{String(p.code)}</td>
                    <td className="p-3.5 font-medium">{String(p.name)}</td>
                    <td className="p-3.5 text-xs">
                      {p.is_customer ? 'Customer ' : ''}
                      {p.is_vendor ? 'Vendor' : ''}
                    </td>
                    <td className="p-3.5 font-mono text-xs">{String(p.partner_group)}</td>
                    <td className="p-3.5 text-right font-mono">
                      Rp {Number(p.credit_limit ?? 0).toLocaleString('id-ID')}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {(activeTab === 'sales' || activeTab === 'procurement' || activeTab === 'invoicing') && (
          <div className="rounded-xl bg-white border border-slate-200 p-6">
            <pre className="text-xs font-mono text-slate-700 overflow-x-auto">
              {JSON.stringify(
                activeTab === 'sales'
                  ? salesOrders
                  : activeTab === 'procurement'
                    ? purchaseOrders
                    : invoices,
                null,
                2,
              )}
            </pre>
          </div>
        )}
      </main>
    </div>
  );
}
