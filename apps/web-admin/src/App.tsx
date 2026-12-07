import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  Blocks,
  Boxes,
  Building2,
  FileSpreadsheet,
  GitFork,
  Landmark,
  Layers,
  LogOut,
  RefreshCw,
  ShoppingBag,
  ShoppingCart,
  Sliders,
  Store,
  Users,
  X,
} from 'lucide-react';
import { AccountingPage } from './features/accounting/AccountingPage';
import { AppStorePage } from './features/app-store/AppStorePage';
import { InventoryPage } from './features/inventory/InventoryPage';
import { InvoicingPage } from './features/invoicing/InvoicingPage';
import { MasterPage } from './features/master/MasterPage';
import { ProcurementPage } from './features/procurement/ProcurementPage';
import { SalesPage } from './features/sales/SalesPage';
import { StudioPage } from './features/studio/StudioPage';
import {
  apiRequest,
  formatError,
  SESSION_SCOPE_KEY,
  SESSION_TOKEN_KEY,
} from './lib/api';
import type { ApiScope, BootstrapPayload, ModuleManifest } from './types/erp';

type NavTab =
  | 'app-store'
  | 'master'
  | 'inventory'
  | 'sales'
  | 'procurement'
  | 'invoicing'
  | 'accounting'
  | 'studio';

interface Notice {
  text: string;
  tone: 'info' | 'success' | 'error';
}

const POS_URL = import.meta.env.VITE_POS_URL ?? 'http://localhost:5176';

function loadSavedScope(): { companyId: string | null; branchId: string | null } {
  try {
    const raw = sessionStorage.getItem(SESSION_SCOPE_KEY);
    if (!raw) return { companyId: null, branchId: null };
    const parsed = JSON.parse(raw) as { companyId?: string | null; branchId?: string | null };
    return {
      companyId: typeof parsed.companyId === 'string' ? parsed.companyId : null,
      branchId: typeof parsed.branchId === 'string' ? parsed.branchId : null,
    };
  } catch {
    return { companyId: null, branchId: null };
  }
}

export function App() {
  const [token, setToken] = useState<string | null>(() => sessionStorage.getItem(SESSION_TOKEN_KEY));
  const [selectedCompanyId, setSelectedCompanyId] = useState<string | null>(() => loadSavedScope().companyId);
  const [selectedBranchId, setSelectedBranchId] = useState<string | null>(() => loadSavedScope().branchId);

  // Login form (never hardcodes real passwords in bundle)
  const [tenantId, setTenantId] = useState(
    import.meta.env.DEV ? (import.meta.env.VITE_DEMO_TENANT_ID ?? '0193a200-0000-7000-8000-000000000100') : '',
  );
  const [email, setEmail] = useState(import.meta.env.DEV ? 'admin@erpqu.id' : '');
  const [password, setPassword] = useState('');
  const [authError, setAuthError] = useState<string | null>(null);
  const [loggingIn, setLoggingIn] = useState(false);

  const [bootstrap, setBootstrap] = useState<BootstrapPayload | null>(null);
  const [manifests, setManifests] = useState<ModuleManifest[]>([]);
  const [activeTab, setActiveTab] = useState<NavTab>('app-store');
  const [loadingBootstrap, setLoadingBootstrap] = useState(false);
  const [refreshTick, setRefreshTick] = useState(0);
  const [notice, setNotice] = useState<Notice | null>(null);

  const scope = useMemo<ApiScope | null>(
    () => (token ? { token, companyId: selectedCompanyId, branchId: selectedBranchId } : null),
    [token, selectedCompanyId, selectedBranchId],
  );

  const notify = useCallback((text: string, tone: 'info' | 'success' | 'error' = 'info') => {
    setNotice({ text, tone });
  }, []);

  const loadBootstrapAndCatalog = useCallback(
    async (activeScope: ApiScope) => {
      setLoadingBootstrap(true);
      try {
        const [boot, cat] = await Promise.all([
          apiRequest<BootstrapPayload>('/kernel/bootstrap', {}, activeScope),
          apiRequest<{ manifests: ModuleManifest[] }>('/kernel/catalog'),
        ]);
        setBootstrap(boot);
        setManifests(cat.manifests);
      } catch (err) {
        notify(formatError(err), 'error');
      } finally {
        setLoadingBootstrap(false);
      }
    },
    [notify],
  );

  useEffect(() => {
    if (scope) {
      void loadBootstrapAndCatalog(scope);
    }
  }, [scope, loadBootstrapAndCatalog]);

  async function handleLogin(e: React.FormEvent) {
    e.preventDefault();
    setAuthError(null);
    setLoggingIn(true);
    try {
      const res = await apiRequest<{
        access_token: string;
        context: { company_id: string; branch_id: string };
      }>('/auth/login', {
        method: 'POST',
        body: JSON.stringify({ tenant_id: tenantId.trim(), email: email.trim(), password }),
      });
      sessionStorage.setItem(SESSION_TOKEN_KEY, res.access_token);
      sessionStorage.setItem(
        SESSION_SCOPE_KEY,
        JSON.stringify({ companyId: res.context.company_id, branchId: res.context.branch_id }),
      );
      setSelectedCompanyId(res.context.company_id);
      setSelectedBranchId(res.context.branch_id);
      setToken(res.access_token);
      setPassword('');
    } catch (err) {
      setAuthError(formatError(err));
    } finally {
      setLoggingIn(false);
    }
  }

  function handleLogout() {
    sessionStorage.removeItem(SESSION_TOKEN_KEY);
    sessionStorage.removeItem(SESSION_SCOPE_KEY);
    setToken(null);
    setBootstrap(null);
    setSelectedCompanyId(null);
    setSelectedBranchId(null);
    setNotice(null);
  }

  function handleSwitchCompany(nextCompanyId: string) {
    setSelectedCompanyId(nextCompanyId);
    setSelectedBranchId(null);
    sessionStorage.setItem(SESSION_SCOPE_KEY, JSON.stringify({ companyId: nextCompanyId, branchId: null }));
    setNotice({ text: 'Beralih perusahaan aktif — menyegarkan konteks RLS & lisensi modul...', tone: 'info' });
  }

  function handleSwitchBranch(nextBranchId: string) {
    setSelectedBranchId(nextBranchId);
    sessionStorage.setItem(
      SESSION_SCOPE_KEY,
      JSON.stringify({ companyId: selectedCompanyId ?? bootstrap?.company?.id ?? null, branchId: nextBranchId }),
    );
    setNotice({ text: 'Cabang aktif diperbarui.', tone: 'info' });
  }

  const effectiveSet = new Set(bootstrap?.effective_modules_and_bridges ?? []);
  const hasMod = (code: string) => effectiveSet.has(code);

  // If currently active commercial module gets disabled, safely navigate back to App Store
  useEffect(() => {
    if (!bootstrap) return;
    if (
      (activeTab === 'inventory' && !hasMod('inventory')) ||
      (activeTab === 'sales' && !hasMod('sales')) ||
      (activeTab === 'procurement' && !hasMod('procurement')) ||
      (activeTab === 'invoicing' && !hasMod('invoicing')) ||
      (activeTab === 'accounting' && !hasMod('accounting'))
    ) {
      setActiveTab('app-store');
    }
  }, [bootstrap, activeTab]);

  if (!token || !scope) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-950 p-6">
        <form
          onSubmit={handleLogin}
          className="w-full max-w-md rounded-2xl bg-white p-8 shadow-2xl space-y-5"
        >
          <div className="flex items-center gap-3">
            <div className="h-11 w-11 rounded-xl bg-indigo-600 text-white flex items-center justify-center font-bold text-xl">
              E
            </div>
            <div>
              <h1 className="text-xl font-bold text-slate-900">ErpQu Enterprise</h1>
              <p className="text-xs text-slate-500">Dual-Engine Modular ERP • Laravel 12 + Rust + PG17 RLS</p>
            </div>
          </div>

          {authError && (
            <div className="rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700 font-medium">
              {authError}
            </div>
          )}

          <div className="space-y-3">
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1">Tenant UUID</label>
              <input
                required
                value={tenantId}
                onChange={(e) => setTenantId(e.target.value)}
                placeholder="0193a200-0000-7000-8000-000000000100"
                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1">Email Akun</label>
              <input
                type="email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="nama@perusahaan.id"
                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1">Kata Sandi</label>
              <input
                type="password"
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="Masukkan kata sandi"
                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
              />
            </div>
          </div>

          <button
            type="submit"
            disabled={loggingIn}
            className="w-full rounded-lg bg-indigo-600 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
          >
            {loggingIn ? 'Memverifikasi RLS & RBAC...' : 'Masuk ke ErpQu Backoffice'}
          </button>
        </form>
      </div>
    );
  }

  const pageTitleMap: Record<NavTab, string> = {
    'app-store': 'App Store Modul Komersial & Auto-Bridge Engine',
    master: 'Ring 0 Master Data — Partners & Multi-UoM Catalog',
    inventory: 'Inventory Multi-UoM, ATP, Immutable SLE & Rekonsiliasi GL',
    sales: 'Sales & Distribusi Grosir (Order-to-Cash)',
    procurement: 'Procurement, 3-Way Match & Landed Cost (Procure-to-Pay)',
    invoicing: 'Invoicing AR/AP, Multi-Currency Payment & Aging',
    accounting: 'Enterprise Accounting FI/CO (SAP Matrix & Rust GL Engine)',
    studio: 'Clean-Core Studio, Twig Print Sandbox & Immutable Audit Trail',
  };

  const scopeKey = `${selectedCompanyId ?? bootstrap?.company?.id ?? 'co'}-${selectedBranchId ?? bootstrap?.active_branch_id ?? 'br'}-${refreshTick}`;

  return (
    <div className="min-h-screen flex bg-slate-100">
      {/* Dynamic Licensed Sidebar */}
      <aside className="w-72 shrink-0 bg-slate-950 text-slate-200 flex flex-col justify-between p-4">
        <div className="space-y-5">
          <div className="flex items-center gap-2.5 px-2">
            <Layers className="w-6 h-6 text-indigo-400 shrink-0" />
            <div className="min-w-0">
              <div className="font-bold text-white leading-tight">ErpQu Platform</div>
              <div className="text-[11px] text-slate-400 truncate">
                {bootstrap?.company?.legal_name ?? 'Memuat konteks...'}
              </div>
              {bootstrap?.roles && bootstrap.roles.length > 0 && (
                <div className="mt-1 flex flex-wrap gap-1">
                  {bootstrap.roles.map((r) => (
                    <span
                      key={r}
                      className="rounded bg-indigo-900/80 px-1.5 py-0.5 text-[10px] font-mono text-indigo-200"
                    >
                      {r}
                    </span>
                  ))}
                </div>
              )}
            </div>
          </div>

          <nav className="space-y-1 text-sm">
            <div className="px-3 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
              Ring 0 Platform Core
            </div>
            <button
              type="button"
              onClick={() => setActiveTab('app-store')}
              className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                activeTab === 'app-store' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
              }`}
            >
              <Blocks className="w-4 h-4" /> Modul & Auto-Bridge Store
            </button>
            <button
              type="button"
              onClick={() => setActiveTab('master')}
              className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                activeTab === 'master' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
              }`}
            >
              <Users className="w-4 h-4" /> Partners & Multi-UoM Items
            </button>
            <button
              type="button"
              onClick={() => setActiveTab('studio')}
              className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                activeTab === 'studio' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
              }`}
            >
              <Sliders className="w-4 h-4" /> Clean-Core Studio & Audit
            </button>

            <div className="pt-4 pb-1 px-3 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
              Modul Komersial Aktif
            </div>

            {hasMod('inventory') && (
              <button
                type="button"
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
                type="button"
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
                type="button"
                onClick={() => setActiveTab('procurement')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'procurement' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <ShoppingBag className="w-4 h-4" /> Procurement & Landed Cost
              </button>
            )}

            {hasMod('invoicing') && (
              <button
                type="button"
                onClick={() => setActiveTab('invoicing')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'invoicing' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <FileSpreadsheet className="w-4 h-4" /> Invoicing AR/AP & Aging
              </button>
            )}

            {hasMod('accounting') && (
              <button
                type="button"
                onClick={() => setActiveTab('accounting')}
                className={`w-full flex items-center gap-2.5 rounded-lg px-3 py-2 text-left cursor-pointer ${
                  activeTab === 'accounting' ? 'bg-indigo-600 text-white font-medium' : 'hover:bg-slate-800'
                }`}
              >
                <Landmark className="w-4 h-4" /> Accounting FI/CO (Rust GL)
              </button>
            )}

            {hasMod('pos') && (
              <a
                href={POS_URL}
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
          type="button"
          onClick={handleLogout}
          className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-400 hover:bg-slate-800 hover:text-white cursor-pointer"
        >
          <LogOut className="w-4 h-4" /> Keluar Sesi
        </button>
      </aside>

      {/* Main Workspace */}
      <main className="flex-1 p-6 lg:p-8 overflow-y-auto min-w-0">
        <header className="flex flex-wrap items-center justify-between gap-4 mb-6">
          <div>
            <h2 className="text-xl lg:text-2xl font-bold text-slate-900">{pageTitleMap[activeTab]}</h2>
            <p className="text-xs text-slate-500 mt-0.5">
              Costing: <strong className="font-mono">{bootstrap?.company?.costing_method ?? '-'}</strong> • Base
              Currency: <strong className="font-mono">{bootstrap?.company?.base_currency ?? 'IDR'}</strong>
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            {/* Multi-Company Switcher (X-Company-Id) */}
            {bootstrap && bootstrap.accessible_companies.length > 0 && (
              <label className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                <Building2 className="h-3.5 w-3.5 text-indigo-600" />
                <select
                  value={selectedCompanyId ?? bootstrap.company?.id ?? ''}
                  onChange={(e) => handleSwitchCompany(e.target.value)}
                  className="bg-transparent font-semibold text-slate-800 focus:outline-none"
                  aria-label="Pilih Perusahaan Aktif"
                >
                  {bootstrap.accessible_companies.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.legal_name}
                    </option>
                  ))}
                </select>
              </label>
            )}

            {/* Multi-Branch Switcher (X-Branch-Id) */}
            {bootstrap && bootstrap.branches.length > 0 && (
              <label className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                <GitFork className="h-3.5 w-3.5 text-emerald-600" />
                <select
                  value={selectedBranchId ?? bootstrap.active_branch_id ?? bootstrap.branches[0]?.id ?? ''}
                  onChange={(e) => handleSwitchBranch(e.target.value)}
                  className="bg-transparent font-semibold text-slate-800 focus:outline-none"
                  aria-label="Pilih Cabang Aktif"
                >
                  {bootstrap.branches.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.code} — {b.name}
                    </option>
                  ))}
                </select>
              </label>
            )}

            <button
              type="button"
              onClick={() => {
                void loadBootstrapAndCatalog(scope);
                setRefreshTick((t) => t + 1);
              }}
              disabled={loadingBootstrap}
              className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold hover:bg-slate-50 cursor-pointer"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${loadingBootstrap ? 'animate-spin' : ''}`} /> Segarkan
            </button>
          </div>
        </header>

        {notice && (
          <div
            className={`mb-5 flex items-start justify-between gap-3 rounded-xl border px-4 py-3 text-sm ${
              notice.tone === 'error'
                ? 'bg-rose-50 border-rose-200 text-rose-900'
                : notice.tone === 'success'
                  ? 'bg-emerald-50 border-emerald-200 text-emerald-900'
                  : 'bg-indigo-50 border-indigo-200 text-indigo-900'
            }`}
          >
            <span className="font-medium">{notice.text}</span>
            <button
              type="button"
              onClick={() => setNotice(null)}
              className="shrink-0 opacity-60 hover:opacity-100 cursor-pointer"
              aria-label="Tutup notifikasi"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
        )}

        <div key={scopeKey}>
          {activeTab === 'app-store' && (
            <AppStorePage
              scope={scope}
              manifests={manifests}
              bootstrap={bootstrap}
              onRefreshBootstrap={() => loadBootstrapAndCatalog(scope)}
              onNotify={notify}
            />
          )}
          {activeTab === 'master' && <MasterPage scope={scope} bootstrap={bootstrap} onNotify={notify} />}
          {activeTab === 'sales' && <SalesPage scope={scope} bootstrap={bootstrap} onNotify={notify} />}
          {activeTab === 'procurement' && <ProcurementPage scope={scope} bootstrap={bootstrap} onNotify={notify} />}
          {activeTab === 'inventory' && <InventoryPage scope={scope} bootstrap={bootstrap} onNotify={notify} />}
          {activeTab === 'invoicing' && <InvoicingPage scope={scope} bootstrap={bootstrap} onNotify={notify} />}
          {activeTab === 'accounting' && <AccountingPage scope={scope} onNotify={notify} />}
          {activeTab === 'studio' && (
            <StudioPage
              scope={scope}
              onRefreshBootstrap={() => loadBootstrapAndCatalog(scope)}
              onNotify={notify}
            />
          )}
        </div>
      </main>
    </div>
  );
}

export default App;
