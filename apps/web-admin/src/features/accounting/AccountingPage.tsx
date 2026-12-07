import { useCallback, useEffect, useState } from 'react';
import { BookMarked, GitBranch, Landmark, Plus, Scale } from 'lucide-react';
import { PaginationBar } from '../../components/PaginationBar';
import { apiRequest, formatError, formatMoney, todayIso } from '../../lib/api';
import type {
  ApiScope,
  CoaAccountRow,
  DeterminationRuleRow,
  PaginatedResponse,
  PaginationMeta,
  TrialBalanceResponse,
} from '../../types/erp';

interface Props {
  scope: ApiScope;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

interface JournalLineInput {
  account_id: string;
  debit: string;
  credit: string;
  description: string;
}

export function AccountingPage({ scope, onNotify }: Props) {
  const [subTab, setSubTab] = useState<'tb' | 'coa' | 'rules' | 'journal'>('tb');

  // Trial Balance
  const [tbFrom, setTbFrom] = useState(`${new Date().getFullYear()}-01-01`);
  const [tbTo, setTbTo] = useState(todayIso());
  const [tb, setTb] = useState<TrialBalanceResponse | null>(null);

  // COA
  const [coa, setCoa] = useState<CoaAccountRow[]>([]);
  const [allPostingAccounts, setAllPostingAccounts] = useState<CoaAccountRow[]>([]);
  const [coaMeta, setCoaMeta] = useState<PaginationMeta | null>(null);
  const [coaSearch, setCoaSearch] = useState('');
  const [coaPage, setCoaPage] = useState(1);
  const [showCoaForm, setShowCoaForm] = useState(false);
  const [accCode, setAccCode] = useState('');
  const [accName, setAccName] = useState('');
  const [accRoot, setAccRoot] = useState<CoaAccountRow['root_type']>('EXPENSE');
  const [accRole, setAccRole] = useState('GENERAL');
  const [accIsGroup, setAccIsGroup] = useState(false);

  // Account Determination Matrix
  const [rules, setRules] = useState<DeterminationRuleRow[]>([]);
  const [showRuleForm, setShowRuleForm] = useState(false);
  const [ruleEventKey, setRuleEventKey] = useState('SALES_REVENUE');
  const [ruleAccountId, setRuleAccountId] = useState('');
  const [rulePaymentMethod, setRulePaymentMethod] = useState('');
  const [rulePartnerGroup, setRulePartnerGroup] = useState('');

  // Manual Journal Voucher
  const [jvDate, setJvDate] = useState(todayIso());
  const [jvRemarks, setJvRemarks] = useState('');
  const [jvLines, setJvLines] = useState<JournalLineInput[]>([
    { account_id: '', debit: '0', credit: '0', description: '' },
    { account_id: '', debit: '0', credit: '0', description: '' },
  ]);

  const [busy, setBusy] = useState(false);

  const loadTb = useCallback(async () => {
    try {
      const res = await apiRequest<TrialBalanceResponse>(
        `/accounting/reports/trial-balance?from_date=${tbFrom}&to_date=${tbTo}`,
        {},
        scope,
      );
      setTb(res);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, tbFrom, tbTo, onNotify]);

  const loadCoa = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(coaPage), per_page: '25' });
      if (coaSearch.trim()) qs.set('search', coaSearch.trim());
      const res = await apiRequest<PaginatedResponse<CoaAccountRow>>(`/accounting/coa?${qs}`, {}, scope);
      setCoa(res.data);
      setCoaMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, coaPage, coaSearch, onNotify]);

  const loadAllAccountsAndRules = useCallback(async () => {
    try {
      const [coaAll, rulesRes] = await Promise.all([
        apiRequest<PaginatedResponse<CoaAccountRow>>('/accounting/coa?per_page=300', {}, scope),
        apiRequest<{ data: DeterminationRuleRow[] }>('/accounting/determination-rules', {}, scope),
      ]);
      const posting = coaAll.data.filter((a) => !a.is_group && a.is_active);
      setAllPostingAccounts(posting);
      setRules(rulesRes.data);
      if (!ruleAccountId && posting[0]) setRuleAccountId(posting[0].id);
    } catch {
      // ignore if restricted
    }
  }, [scope, ruleAccountId]);

  useEffect(() => {
    void loadAllAccountsAndRules();
  }, [loadAllAccountsAndRules]);

  useEffect(() => {
    if (subTab === 'tb') void loadTb();
    else if (subTab === 'coa') void loadCoa();
  }, [subTab, loadTb, loadCoa]);

  async function handleCreateAccount(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      await apiRequest(
        '/accounting/coa',
        {
          method: 'POST',
          body: JSON.stringify({
            code: accCode.trim(),
            name: accName.trim(),
            root_type: accRoot,
            account_role: accRole.trim() || 'GENERAL',
            is_group: accIsGroup,
          }),
        },
        scope,
      );
      onNotify(`Akun COA ${accCode} — ${accName} berhasil dibuat.`, 'success');
      setShowCoaForm(false);
      setAccCode('');
      setAccName('');
      await Promise.all([loadCoa(), loadAllAccountsAndRules()]);
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusy(false);
    }
  }

  async function handleCreateRule(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      await apiRequest(
        '/accounting/determination-rules',
        {
          method: 'POST',
          body: JSON.stringify({
            event_key: ruleEventKey.trim().toUpperCase(),
            target_account_id: ruleAccountId,
            payment_method: rulePaymentMethod.trim() || null,
            partner_group: rulePartnerGroup.trim() || null,
          }),
        },
        scope,
      );
      onNotify(`Rule Account Determination '${ruleEventKey}' berhasil ditambahkan.`, 'success');
      setShowRuleForm(false);
      setRulePaymentMethod('');
      setRulePartnerGroup('');
      await loadAllAccountsAndRules();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusy(false);
    }
  }

  async function handlePostJournal(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      const res = await apiRequest<{ data: { voucher_no?: string; gl_entry_count?: number } }>(
        '/accounting/journals',
        {
          method: 'POST',
          body: JSON.stringify({
            posting_date: jvDate,
            remarks: jvRemarks.trim() || null,
            lines: jvLines.map((l) => ({
              account_id: l.account_id,
              debit: Number(l.debit) || 0,
              credit: Number(l.credit) || 0,
              description: l.description.trim() || null,
            })),
          }),
        },
        scope,
      );
      onNotify(
        `Jurnal Manual berhasil di-POST secara atomik oleh Rust GL Engine (${res.data.gl_entry_count ?? jvLines.length} baris GL).`,
        'success',
      );
      setJvRemarks('');
      setJvLines([
        { account_id: '', debit: '0', credit: '0', description: '' },
        { account_id: '', debit: '0', credit: '0', description: '' },
      ]);
      await loadTb();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusy(false);
    }
  }

  const totalJvDebit = jvLines.reduce((acc, l) => acc + (Number(l.debit) || 0), 0);
  const totalJvCredit = jvLines.reduce((acc, l) => acc + (Number(l.credit) || 0), 0);
  const jvBalanced = totalJvDebit > 0 && Math.abs(totalJvDebit - totalJvCredit) < 0.0001;

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="inline-flex flex-wrap rounded-lg border border-slate-200 bg-white p-1 gap-1">
          {[
            { id: 'tb', label: 'Trial Balance', icon: Scale },
            { id: 'coa', label: 'Chart of Accounts (PSAK)', icon: BookMarked },
            { id: 'rules', label: 'Account Determination Matrix', icon: GitBranch },
            { id: 'journal', label: 'Manual Journal Voucher', icon: Landmark },
          ].map(({ id, label, icon: Icon }) => (
            <button
              key={id}
              type="button"
              onClick={() => setSubTab(id as typeof subTab)}
              className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold cursor-pointer ${
                subTab === id ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-100'
              }`}
            >
              <Icon className="h-3.5 w-3.5" /> {label}
            </button>
          ))}
        </div>

        {subTab === 'coa' && (
          <button
            type="button"
            onClick={() => setShowCoaForm((s) => !s)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white cursor-pointer"
          >
            <Plus className="h-4 w-4" /> Tambah Akun COA
          </button>
        )}
        {subTab === 'rules' && (
          <button
            type="button"
            onClick={() => setShowRuleForm((s) => !s)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white cursor-pointer"
          >
            <Plus className="h-4 w-4" /> Tambah Mapping Rule
          </button>
        )}
      </div>

      {subTab === 'tb' && (
        <div className="space-y-4">
          <div className="rounded-xl bg-white border border-slate-200 p-4 flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap items-center gap-2 text-xs">
              <span className="font-semibold text-slate-600">Periode:</span>
              <input
                type="date"
                value={tbFrom}
                onChange={(e) => setTbFrom(e.target.value)}
                className="rounded border border-slate-300 px-2.5 py-1"
              />
              <span className="text-slate-400">s/d</span>
              <input
                type="date"
                value={tbTo}
                onChange={(e) => setTbTo(e.target.value)}
                className="rounded border border-slate-300 px-2.5 py-1"
              />
              <button
                type="button"
                onClick={() => void loadTb()}
                className="rounded bg-indigo-600 px-3 py-1 font-semibold text-white cursor-pointer"
              >
                Tampilkan
              </button>
            </div>
            {tb && (
              <div className="flex flex-wrap items-center gap-3 text-sm">
                <span>
                  Debit: <strong className="font-mono">{formatMoney(tb.total_debit)}</strong> • Kredit:{' '}
                  <strong className="font-mono">{formatMoney(tb.total_credit)}</strong>
                </span>
                <span
                  className={`rounded-full px-3 py-1 text-xs font-bold ${
                    tb.is_balanced ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'
                  }`}
                >
                  {tb.is_balanced ? '∑ DEBIT = ∑ KREDIT (SEIMBANG)' : 'TIDAK SEIMBANG'}
                </span>
              </div>
            )}
          </div>

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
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
                {(tb?.accounts ?? []).map((acc) => (
                  <tr key={acc.account_id}>
                    <td className="p-3.5 font-mono font-semibold">{acc.account_code}</td>
                    <td className="p-3.5">{acc.account_name}</td>
                    <td className="p-3.5 text-xs font-mono text-slate-500">{acc.root_type}</td>
                    <td className="p-3.5 text-right font-mono">{formatMoney(acc.total_debit)}</td>
                    <td className="p-3.5 text-right font-mono">{formatMoney(acc.total_credit)}</td>
                    <td className="p-3.5 text-right font-mono font-semibold">{formatMoney(acc.net_balance)}</td>
                  </tr>
                ))}
                {(tb?.accounts.length ?? 0) === 0 && (
                  <tr>
                    <td colSpan={6} className="p-6 text-center text-slate-400">
                      Belum ada mutasi GL pada periode ini.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'coa' && (
        <div className="space-y-4">
          {showCoaForm && (
            <form
              onSubmit={handleCreateAccount}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-3 max-w-3xl"
            >
              <h4 className="text-sm font-bold text-slate-900">Tambah Akun Chart of Accounts</h4>
              <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
                <input
                  required
                  value={accCode}
                  onChange={(e) => setAccCode(e.target.value)}
                  placeholder="Kode (mis. 6105)"
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                />
                <input
                  required
                  value={accName}
                  onChange={(e) => setAccName(e.target.value)}
                  placeholder="Nama Akun"
                  className="sm:col-span-2 rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                />
                <select
                  value={accRoot}
                  onChange={(e) => setAccRoot(e.target.value as CoaAccountRow['root_type'])}
                  className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                >
                  <option value="ASSET">ASSET</option>
                  <option value="LIABILITY">LIABILITY</option>
                  <option value="EQUITY">EQUITY</option>
                  <option value="REVENUE">REVENUE</option>
                  <option value="EXPENSE">EXPENSE</option>
                </select>
                <input
                  value={accRole}
                  onChange={(e) => setAccRole(e.target.value)}
                  placeholder="Role (GENERAL/CASH/INVENTORY...)"
                  className="sm:col-span-2 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                />
                <label className="flex items-center gap-2 text-xs text-slate-700">
                  <input
                    type="checkbox"
                    checked={accIsGroup}
                    onChange={(e) => setAccIsGroup(e.target.checked)}
                  />
                  Akun Grup (Non-Posting)
                </label>
              </div>
              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowCoaForm(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={busy}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white cursor-pointer"
                >
                  Simpan Akun
                </button>
              </div>
            </form>
          )}

          <PaginationBar
            search={coaSearch}
            onSearchChange={(val) => {
              setCoaSearch(val);
              setCoaPage(1);
            }}
            searchPlaceholder="Cari kode / nama akun COA..."
            meta={coaMeta}
            onPageChange={setCoaPage}
          />

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">Kode</th>
                  <th className="p-3.5">Nama Akun</th>
                  <th className="p-3.5">Root Type</th>
                  <th className="p-3.5">Role</th>
                  <th className="p-3.5">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {coa.map((a) => (
                  <tr key={a.id} className={a.is_group ? 'bg-slate-50/70 font-semibold' : ''}>
                    <td className="p-3.5 font-mono">{a.code}</td>
                    <td className="p-3.5">{a.name}</td>
                    <td className="p-3.5 font-mono text-xs">{a.root_type}</td>
                    <td className="p-3.5 font-mono text-xs text-slate-500">{a.account_role}</td>
                    <td className="p-3.5 text-xs">
                      {a.is_group ? 'GROUP' : a.is_frozen ? 'FROZEN' : 'POSTABLE'}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'rules' && (
        <div className="space-y-4">
          {showRuleForm && (
            <form
              onSubmit={handleCreateRule}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-3 max-w-3xl"
            >
              <h4 className="text-sm font-bold text-slate-900">Tambah Rule SAP Account Determination Matrix</h4>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Event Key *</label>
                  <input
                    required
                    value={ruleEventKey}
                    onChange={(e) => setRuleEventKey(e.target.value)}
                    placeholder="INVENTORY_ASSET / SALES_REVENUE / PAYMENT_SETTLEMENT"
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Target Akun GL *</label>
                  <select
                    required
                    value={ruleAccountId}
                    onChange={(e) => setRuleAccountId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    {allPostingAccounts.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.code} — {a.name}
                      </option>
                    ))}
                  </select>
                </div>
                <input
                  value={rulePaymentMethod}
                  onChange={(e) => setRulePaymentMethod(e.target.value)}
                  placeholder="Payment Method (opsional, mis. QRIS)"
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                />
                <input
                  value={rulePartnerGroup}
                  onChange={(e) => setRulePartnerGroup(e.target.value)}
                  placeholder="Partner Group (opsional)"
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                />
              </div>
              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowRuleForm(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={busy}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white cursor-pointer"
                >
                  Simpan Rule
                </button>
              </div>
            </form>
          )}

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">Event Key</th>
                  <th className="p-3.5">Target Akun GL</th>
                  <th className="p-3.5">Dimensi Spesifik</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rules.map((r) => (
                  <tr key={r.id}>
                    <td className="p-3.5 font-mono text-xs font-semibold">{r.event_key}</td>
                    <td className="p-3.5">
                      <span className="font-mono font-semibold">{r.account_code}</span> — {r.account_name}
                    </td>
                    <td className="p-3.5 font-mono text-xs text-slate-500">
                      {[
                        r.payment_method ? `Pay=${r.payment_method}` : null,
                        r.partner_group ? `Partner=${r.partner_group}` : null,
                        r.branch_id ? 'Branch-scoped' : null,
                        r.warehouse_id ? 'Warehouse-scoped' : null,
                      ]
                        .filter(Boolean)
                        .join(' • ') || 'Default Company-Wide'}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'journal' && (
        <form
          onSubmit={handlePostJournal}
          className="rounded-xl border border-slate-200 bg-white p-6 space-y-4"
        >
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h4 className="text-sm font-bold text-slate-900">Manual Journal Voucher (Rust GL Engine)</h4>
              <p className="text-xs text-slate-500">
                Menulis entri double-entry 100% immutable ke `accounting.gl_entries` dalam 1 transaksi atomik.
              </p>
            </div>
            <span
              className={`rounded-full px-3 py-1 text-xs font-bold ${
                jvBalanced ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'
              }`}
            >
              Debit: {formatMoney(totalJvDebit)} | Kredit: {formatMoney(totalJvCredit)}
            </span>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Tanggal Posting *</label>
              <input
                type="date"
                required
                value={jvDate}
                onChange={(e) => setJvDate(e.target.value)}
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
              />
            </div>
            <div className="sm:col-span-2">
              <label className="block text-xs font-medium text-slate-700 mb-1">Keterangan Jurnal</label>
              <input
                value={jvRemarks}
                onChange={(e) => setJvRemarks(e.target.value)}
                placeholder="Mis. Biaya listrik & operasional bulan berjalan"
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
              />
            </div>
          </div>

          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold uppercase text-slate-500">Baris Jurnal</span>
              <button
                type="button"
                onClick={() =>
                  setJvLines((prev) => [...prev, { account_id: '', debit: '0', credit: '0', description: '' }])
                }
                className="text-xs font-semibold text-indigo-600 hover:underline cursor-pointer"
              >
                + Tambah Baris
              </button>
            </div>
            {jvLines.map((l, idx) => (
              <div
                key={idx}
                className="grid grid-cols-1 lg:grid-cols-12 gap-2 items-center rounded-lg bg-slate-50 p-2.5 border border-slate-200"
              >
                <select
                  required
                  value={l.account_id}
                  onChange={(e) =>
                    setJvLines((prev) =>
                      prev.map((row, j) => (j === idx ? { ...row, account_id: e.target.value } : row)),
                    )
                  }
                  className="lg:col-span-4 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                >
                  <option value="">-- Pilih Akun GL --</option>
                  {allPostingAccounts.map((a) => (
                    <option key={a.id} value={a.id}>
                      {a.code} — {a.name}
                    </option>
                  ))}
                </select>
                <input
                  type="number"
                  min={0}
                  step="any"
                  value={l.debit}
                  onChange={(e) =>
                    setJvLines((prev) => prev.map((row, j) => (j === idx ? { ...row, debit: e.target.value } : row)))
                  }
                  placeholder="Debit"
                  className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs font-mono text-right"
                />
                <input
                  type="number"
                  min={0}
                  step="any"
                  value={l.credit}
                  onChange={(e) =>
                    setJvLines((prev) => prev.map((row, j) => (j === idx ? { ...row, credit: e.target.value } : row)))
                  }
                  placeholder="Kredit"
                  className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs font-mono text-right"
                />
                <input
                  value={l.description}
                  onChange={(e) =>
                    setJvLines((prev) =>
                      prev.map((row, j) => (j === idx ? { ...row, description: e.target.value } : row)),
                    )
                  }
                  placeholder="Memo baris"
                  className="lg:col-span-3 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                />
                {jvLines.length > 2 && (
                  <button
                    type="button"
                    onClick={() => setJvLines((prev) => prev.filter((_, j) => j !== idx))}
                    className="lg:col-span-1 text-xs text-rose-600 hover:underline cursor-pointer"
                  >
                    Hapus
                  </button>
                )}
              </div>
            ))}
          </div>

          <button
            type="submit"
            disabled={busy || !jvBalanced}
            className="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 cursor-pointer"
          >
            {busy ? 'Memposting GL...' : 'Post Manual Journal Voucher'}
          </button>
        </form>
      )}
    </div>
  );
}
