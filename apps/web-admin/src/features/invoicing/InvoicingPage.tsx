import { useCallback, useEffect, useState } from 'react';
import { Banknote, CheckCircle2, Clock, FileSpreadsheet, Plus } from 'lucide-react';
import { DynamicCustomFields } from '../../components/DynamicCustomFields';
import { PaginationBar } from '../../components/PaginationBar';
import { StatusBadge } from '../../components/StatusBadge';
import { addDaysIso, apiRequest, formatError, formatMoney, todayIso } from '../../lib/api';
import type {
  AgingRow,
  ApiScope,
  BootstrapPayload,
  InvoiceRow,
  InvoicingReconciliation,
  PaginatedResponse,
  PaginationMeta,
  PartnerRow,
} from '../../types/erp';

interface Props {
  scope: ApiScope;
  bootstrap: BootstrapPayload | null;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

interface InvLineInput {
  description: string;
  qty: string;
  unit_price: string;
  discount_amount: string;
  tax_rate_pct: string;
}

export function InvoicingPage({ scope, bootstrap, onNotify }: Props) {
  const hasInvAcctBridge = (bootstrap?.effective_modules_and_bridges ?? []).includes('bridge.invoicing_accounting');

  const [subTab, setSubTab] = useState<'invoices' | 'payments' | 'aging'>('invoices');
  const [invoices, setInvoices] = useState<InvoiceRow[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [search, setSearch] = useState('');
  const [dirFilter, setDirFilter] = useState<'' | 'AR_SALES' | 'AP_PURCHASE'>('');
  const [page, setPage] = useState(1);

  const [partners, setPartners] = useState<PartnerRow[]>([]);
  const [reconciliation, setReconciliation] = useState<InvoicingReconciliation | null>(null);
  const [agingDir, setAgingDir] = useState<'AR_SALES' | 'AP_PURCHASE'>('AR_SALES');
  const [agingRows, setAgingRows] = useState<AgingRow[]>([]);

  // Create Invoice
  const [showInvForm, setShowInvForm] = useState(false);
  const [invDir, setInvDir] = useState<'AR_SALES' | 'AP_PURCHASE'>('AR_SALES');
  const [invKind, setInvKind] = useState<'INVOICE' | 'CREDIT_NOTE' | 'DEBIT_NOTE' | 'DOWN_PAYMENT'>('INVOICE');
  const [invPartnerId, setInvPartnerId] = useState('');
  const [invDate, setInvDate] = useState(todayIso());
  const [invDueDate, setInvDueDate] = useState(addDaysIso(30));
  const [invCurrency, setInvCurrency] = useState('IDR');
  const [invRate, setInvRate] = useState('1');
  const [invLines, setInvLines] = useState<InvLineInput[]>([
    { description: 'Jasa / Barang', qty: '1', unit_price: '100000', discount_amount: '0', tax_rate_pct: '11' },
  ]);
  const [invCustom, setInvCustom] = useState<Record<string, unknown>>({});

  // Create Payment
  const [payType, setPayType] = useState<'RECEIVE_AR' | 'PAY_AP'>('RECEIVE_AR');
  const [payPartnerId, setPayPartnerId] = useState('');
  const [payMethod, setPayMethod] = useState('BANK_TRANSFER');
  const [payDate, setPayDate] = useState(todayIso());
  const [payCurrency, setPayCurrency] = useState('IDR');
  const [payRate, setPayRate] = useState('1');
  const [payRef, setPayRef] = useState('');
  const [payAllocMap, setPayAllocMap] = useState<Record<string, string>>({});
  const [openInvoices, setOpenInvoices] = useState<InvoiceRow[]>([]);

  const [busyId, setBusyId] = useState<string | null>(null);

  const loadInvoices = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(page), per_page: '15' });
      if (search.trim()) qs.set('search', search.trim());
      if (dirFilter) qs.set('direction', dirFilter);
      const res = await apiRequest<PaginatedResponse<InvoiceRow>>(`/invoicing/invoices?${qs}`, {}, scope);
      setInvoices(res.data);
      setMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, page, search, dirFilter, onNotify]);

  const loadLookups = useCallback(async () => {
    try {
      const partRes = await apiRequest<PaginatedResponse<PartnerRow>>('/master/partners?per_page=150', {}, scope);
      setPartners(partRes.data);
      if (!invPartnerId && partRes.data[0]) setInvPartnerId(partRes.data[0].id);
      if (!payPartnerId && partRes.data[0]) setPayPartnerId(partRes.data[0].id);

      if (hasInvAcctBridge) {
        const rec = await apiRequest<InvoicingReconciliation>(
          '/bridges/invoicing-accounting/reconciliation',
          {},
          scope,
        );
        setReconciliation(rec);
      } else {
        setReconciliation(null);
      }
    } catch {
      // Optional lookups
    }
  }, [scope, hasInvAcctBridge, invPartnerId, payPartnerId]);

  const loadAging = useCallback(async () => {
    try {
      const res = await apiRequest<{ data: AgingRow[] }>(`/invoicing/aging?direction=${agingDir}`, {}, scope);
      setAgingRows(res.data);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, agingDir, onNotify]);

  const loadOpenInvoicesForPayment = useCallback(async () => {
    try {
      const dir = payType === 'RECEIVE_AR' ? 'AR_SALES' : 'AP_PURCHASE';
      const res = await apiRequest<PaginatedResponse<InvoiceRow>>(
        `/invoicing/invoices?direction=${dir}&per_page=100`,
        {},
        scope,
      );
      setOpenInvoices(
        res.data.filter(
          (inv) =>
            (inv.status === 'POSTED' || inv.status === 'PARTIALLY_PAID') &&
            Number(inv.outstanding_amount) > 0 &&
            (!payPartnerId || inv.partner_id === payPartnerId),
        ),
      );
    } catch {
      // ignore
    }
  }, [scope, payType, payPartnerId]);

  useEffect(() => {
    void loadLookups();
  }, [loadLookups]);

  useEffect(() => {
    if (subTab === 'invoices') void loadInvoices();
    else if (subTab === 'aging') void loadAging();
    else if (subTab === 'payments') void loadOpenInvoicesForPayment();
  }, [subTab, loadInvoices, loadAging, loadOpenInvoicesForPayment]);

  async function handleCreateInvoice(e: React.FormEvent) {
    e.preventDefault();
    setBusyId('create-inv');
    try {
      const res = await apiRequest<{ data: { invoice_no: string; grand_total: string } }>(
        '/invoicing/invoices',
        {
          method: 'POST',
          body: JSON.stringify({
            invoice_direction: invDir,
            invoice_kind: invKind,
            partner_id: invPartnerId,
            invoice_date: invDate,
            due_date: invDueDate,
            currency: invCurrency.trim().toUpperCase() || 'IDR',
            exchange_rate: Number(invRate) || 1,
            custom_data: invCustom,
            lines: invLines.map((l) => ({
              description: l.description.trim(),
              qty: Number(l.qty),
              unit_price: Number(l.unit_price),
              discount_amount: Number(l.discount_amount) || 0,
              tax_rate_pct: Number(l.tax_rate_pct) || 0,
            })),
          }),
        },
        scope,
      );
      onNotify(`Draft ${res.data.invoice_no} berhasil dibuat (${formatMoney(res.data.grand_total, invCurrency)}).`, 'success');
      setShowInvForm(false);
      setInvCustom({});
      await loadInvoices();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handlePostInvoice(inv: InvoiceRow) {
    setBusyId(`post-${inv.id}`);
    try {
      const res = await apiRequest<{ data: InvoiceRow }>(
        `/invoicing/invoices/${inv.id}/post`,
        { method: 'POST' },
        scope,
      );
      onNotify(
        `Invoice ${res.data.invoice_no} berhasil di-POST secara atomik via Rust (GL Posted: ${res.data.gl_posted ? 'YA' : 'TIDAK'}).`,
        'success',
      );
      await Promise.all([loadInvoices(), loadLookups()]);
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handlePostPayment(e: React.FormEvent) {
    e.preventDefault();
    const allocations = Object.entries(payAllocMap)
      .filter(([, amt]) => Number(amt) > 0)
      .map(([invoice_id, amt]) => ({ invoice_id, allocated_amount: Number(amt) }));

    const totalAmount = allocations.reduce((acc, a) => acc + a.allocated_amount, 0);
    if (totalAmount <= 0) {
      onNotify('Masukkan nominal alokasi pada minimal satu invoice terbuka.', 'error');
      return;
    }

    setBusyId('pay');
    try {
      const res = await apiRequest<{ data: { payment_no: string; amount: string } }>(
        '/invoicing/payments',
        {
          method: 'POST',
          body: JSON.stringify({
            payment_type: payType,
            partner_id: payPartnerId,
            payment_method: payMethod,
            payment_date: payDate,
            currency: payCurrency.trim().toUpperCase() || 'IDR',
            exchange_rate: Number(payRate) || 1,
            reference_no: payRef.trim() || null,
            amount: totalAmount,
            allocations,
          }),
        },
        scope,
      );
      onNotify(
        `Pembayaran ${res.data.payment_no} (${formatMoney(res.data.amount, payCurrency)}) berhasil di-POST via Rust!`,
        'success',
      );
      setPayAllocMap({});
      setPayRef('');
      await Promise.all([loadOpenInvoicesForPayment(), loadInvoices(), loadLookups()]);
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  return (
    <div className="space-y-5">
      {reconciliation && (
        <div
          className={`rounded-xl border p-4 flex flex-wrap items-center justify-between gap-3 ${
            reconciliation.is_reconciled
              ? 'bg-emerald-50 border-emerald-300'
              : 'bg-rose-50 border-rose-300'
          }`}
        >
          <div>
            <div className="text-xs font-bold uppercase text-emerald-800">
              Audit Rekonsiliasi Bridge `invoicing_accounting` (Sub-Ledger AR/AP vs Akun Kontrol GL)
            </div>
            <div className="text-xs sm:text-sm text-slate-900 mt-1 space-x-3">
              <span>
                AR Sub/GL: <strong className="font-mono">{formatMoney(reconciliation.ar_subledger)}</strong> /{' '}
                <strong className="font-mono">{formatMoney(reconciliation.ar_gl_control)}</strong> (Var:{' '}
                {formatMoney(reconciliation.ar_variance)})
              </span>
              <span>•</span>
              <span>
                AP Sub/GL: <strong className="font-mono">{formatMoney(reconciliation.ap_subledger)}</strong> /{' '}
                <strong className="font-mono">{formatMoney(reconciliation.ap_gl_control)}</strong> (Var:{' '}
                {formatMoney(reconciliation.ap_variance)})
              </span>
            </div>
          </div>
          <span
            className={`rounded-full px-3 py-1 text-xs font-bold text-white ${
              reconciliation.is_reconciled ? 'bg-emerald-600' : 'bg-rose-600'
            }`}
          >
            {reconciliation.is_reconciled ? 'AR & AP 100% RECONCILED' : 'VARIANCE DETECTED'}
          </span>
        </div>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="inline-flex rounded-lg border border-slate-200 bg-white p-1 gap-1">
          {[
            { id: 'invoices', label: 'AR/AP Invoices & Credit Notes', icon: FileSpreadsheet },
            { id: 'payments', label: 'Terima / Bayar Tagihan', icon: Banknote },
            { id: 'aging', label: 'Laporan Umur Piutang/Hutang (Aging)', icon: Clock },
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

        {subTab === 'invoices' && (
          <button
            type="button"
            onClick={() => setShowInvForm((s) => !s)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
          >
            <Plus className="h-4 w-4" /> Buat Invoice / Credit Note
          </button>
        )}
      </div>

      {subTab === 'invoices' && (
        <div className="space-y-4">
          {showInvForm && (
            <form
              onSubmit={handleCreateInvoice}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-4 shadow-xs"
            >
              <h4 className="text-sm font-bold text-slate-900">Draft AR/AP Invoice / Credit Note (Multi-Currency)</h4>
              <div className="grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Arah *</label>
                  <select
                    value={invDir}
                    onChange={(e) => setInvDir(e.target.value as 'AR_SALES' | 'AP_PURCHASE')}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    <option value="AR_SALES">AR_SALES (Piutang)</option>
                    <option value="AP_PURCHASE">AP_PURCHASE (Hutang)</option>
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Jenis</label>
                  <select
                    value={invKind}
                    onChange={(e) => setInvKind(e.target.value as typeof invKind)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    <option value="INVOICE">INVOICE</option>
                    <option value="CREDIT_NOTE">CREDIT_NOTE</option>
                    <option value="DEBIT_NOTE">DEBIT_NOTE</option>
                    <option value="DOWN_PAYMENT">DOWN_PAYMENT</option>
                  </select>
                </div>
                <div className="sm:col-span-2">
                  <label className="block text-xs font-medium text-slate-700 mb-1">Partner *</label>
                  <select
                    required
                    value={invPartnerId}
                    onChange={(e) => setInvPartnerId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    <option value="">-- Pilih Partner --</option>
                    {partners.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.code} — {p.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Mata Uang</label>
                  <input
                    value={invCurrency}
                    maxLength={3}
                    onChange={(e) => setInvCurrency(e.target.value.toUpperCase())}
                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm font-mono uppercase"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Kurs ke IDR</label>
                  <input
                    type="number"
                    min={0.0001}
                    step="any"
                    value={invRate}
                    onChange={(e) => setInvRate(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm font-mono"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Tgl Invoice *</label>
                  <input
                    type="date"
                    required
                    value={invDate}
                    onChange={(e) => setInvDate(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Jatuh Tempo *</label>
                  <input
                    type="date"
                    required
                    value={invDueDate}
                    onChange={(e) => setInvDueDate(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm"
                  />
                </div>
              </div>

              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-bold uppercase text-slate-500">Baris Tagihan</span>
                  <button
                    type="button"
                    onClick={() =>
                      setInvLines((prev) => [
                        ...prev,
                        { description: '', qty: '1', unit_price: '0', discount_amount: '0', tax_rate_pct: '11' },
                      ])
                    }
                    className="text-xs font-semibold text-indigo-600 hover:underline cursor-pointer"
                  >
                    + Tambah Baris
                  </button>
                </div>
                {invLines.map((l, idx) => (
                  <div
                    key={idx}
                    className="grid grid-cols-1 lg:grid-cols-12 gap-2 items-center rounded-lg bg-slate-50 p-2.5 border border-slate-200"
                  >
                    <input
                      required
                      value={l.description}
                      onChange={(e) =>
                        setInvLines((prev) =>
                          prev.map((row, j) => (j === idx ? { ...row, description: e.target.value } : row)),
                        )
                      }
                      placeholder="Deskripsi barang / jasa"
                      className="lg:col-span-5 rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                    />
                    <input
                      type="number"
                      required
                      min={0.001}
                      step="any"
                      value={l.qty}
                      onChange={(e) =>
                        setInvLines((prev) => prev.map((row, j) => (j === idx ? { ...row, qty: e.target.value } : row)))
                      }
                      placeholder="Qty"
                      className="lg:col-span-1 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                    />
                    <input
                      type="number"
                      required
                      min={0}
                      step="any"
                      value={l.unit_price}
                      onChange={(e) =>
                        setInvLines((prev) =>
                          prev.map((row, j) => (j === idx ? { ...row, unit_price: e.target.value } : row)),
                        )
                      }
                      placeholder="Harga Satuan"
                      className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                    />
                    <input
                      type="number"
                      min={0}
                      step="any"
                      value={l.discount_amount}
                      onChange={(e) =>
                        setInvLines((prev) =>
                          prev.map((row, j) => (j === idx ? { ...row, discount_amount: e.target.value } : row)),
                        )
                      }
                      placeholder="Diskon"
                      className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                    />
                    <input
                      type="number"
                      min={0}
                      max={100}
                      step="any"
                      value={l.tax_rate_pct}
                      onChange={(e) =>
                        setInvLines((prev) =>
                          prev.map((row, j) => (j === idx ? { ...row, tax_rate_pct: e.target.value } : row)),
                        )
                      }
                      placeholder="PPN%"
                      className="lg:col-span-1 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                    />
                    {invLines.length > 1 && (
                      <button
                        type="button"
                        onClick={() => setInvLines((prev) => prev.filter((_, j) => j !== idx))}
                        className="lg:col-span-1 text-xs text-rose-600 hover:underline cursor-pointer"
                      >
                        Hapus
                      </button>
                    )}
                  </div>
                ))}
              </div>

              <DynamicCustomFields
                targetDoctype="invoicing.invoice"
                definitions={bootstrap?.custom_fields ?? []}
                values={invCustom}
                onChange={setInvCustom}
              />

              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowInvForm(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={busyId === 'create-inv'}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white cursor-pointer"
                >
                  Simpan Draft
                </button>
              </div>
            </form>
          )}

          <PaginationBar
            search={search}
            onSearchChange={(val) => {
              setSearch(val);
              setPage(1);
            }}
            searchPlaceholder="Cari nomor invoice / partner..."
            meta={meta}
            onPageChange={setPage}
            extraControls={
              <select
                value={dirFilter}
                onChange={(e) => {
                  setDirFilter(e.target.value as '' | 'AR_SALES' | 'AP_PURCHASE');
                  setPage(1);
                }}
                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium"
              >
                <option value="">Semua AR & AP</option>
                <option value="AR_SALES">AR_SALES (Customer)</option>
                <option value="AP_PURCHASE">AP_PURCHASE (Vendor)</option>
              </select>
            }
          />

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">No. Dokumen</th>
                  <th className="p-3.5">Arah / Jenis</th>
                  <th className="p-3.5">Partner</th>
                  <th className="p-3.5">Jatuh Tempo</th>
                  <th className="p-3.5">Status</th>
                  <th className="p-3.5 text-right">Total</th>
                  <th className="p-3.5 text-right">Sisa Tagihan</th>
                  <th className="p-3.5 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {invoices.map((inv) => (
                  <tr key={inv.id} className="hover:bg-slate-50/70">
                    <td className="p-3.5">
                      <div className="font-mono font-semibold">{inv.invoice_no}</div>
                      <div className="text-[11px] text-slate-400">
                        {inv.invoice_date} • {inv.currency}
                        {Number(inv.exchange_rate) !== 1 ? ` (@${inv.exchange_rate})` : ''}
                      </div>
                    </td>
                    <td className="p-3.5 text-xs">
                      <div className="font-mono font-semibold">{inv.invoice_direction}</div>
                      <div className="text-slate-500">{inv.invoice_kind}</div>
                    </td>
                    <td className="p-3.5 font-medium">{inv.partner_name}</td>
                    <td className="p-3.5 font-mono text-xs">{inv.due_date}</td>
                    <td className="p-3.5 space-y-1">
                      <StatusBadge status={inv.status} />
                      <div className="text-[10px] font-mono text-slate-400">
                        {inv.gl_posted ? 'GL Posted ✓' : 'Lite Mode'}
                      </div>
                    </td>
                    <td className="p-3.5 text-right font-mono">{formatMoney(inv.grand_total, inv.currency)}</td>
                    <td className="p-3.5 text-right font-mono font-semibold text-indigo-700">
                      {formatMoney(inv.outstanding_amount, inv.currency)}
                    </td>
                    <td className="p-3.5 text-right">
                      {inv.status === 'DRAFT' && (
                        <button
                          type="button"
                          disabled={busyId === `post-${inv.id}`}
                          onClick={() => void handlePostInvoice(inv)}
                          className="inline-flex items-center gap-1 rounded bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 cursor-pointer"
                        >
                          <CheckCircle2 className="h-3.5 w-3.5" /> Post via Rust
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
                {invoices.length === 0 && (
                  <tr>
                    <td colSpan={8} className="p-6 text-center text-slate-400">
                      Belum ada invoice tercatat.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'payments' && (
        <form
          onSubmit={handlePostPayment}
          className="rounded-xl border border-slate-200 bg-white p-6 space-y-4"
        >
          <h4 className="text-sm font-bold text-slate-900">
            Alokasi Pembayaran AR/AP (Atomic Rust FX Gain/Loss + GL Executor)
          </h4>
          <div className="grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Tipe</label>
              <select
                value={payType}
                onChange={(e) => {
                  setPayType(e.target.value as 'RECEIVE_AR' | 'PAY_AP');
                  setPayAllocMap({});
                }}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
              >
                <option value="RECEIVE_AR">RECEIVE_AR (Terima Piutang)</option>
                <option value="PAY_AP">PAY_AP (Bayar Vendor)</option>
              </select>
            </div>
            <div className="sm:col-span-2">
              <label className="block text-xs font-medium text-slate-700 mb-1">Partner *</label>
              <select
                required
                value={payPartnerId}
                onChange={(e) => {
                  setPayPartnerId(e.target.value);
                  setPayAllocMap({});
                }}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
              >
                <option value="">-- Pilih Partner --</option>
                {partners.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.code} — {p.name}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Metode</label>
              <select
                value={payMethod}
                onChange={(e) => setPayMethod(e.target.value)}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
              >
                <option value="BANK_TRANSFER">BANK_TRANSFER</option>
                <option value="CASH">CASH</option>
                <option value="QRIS">QRIS</option>
                <option value="EDC_DEBIT">EDC_DEBIT</option>
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Tanggal Bayar</label>
              <input
                type="date"
                required
                value={payDate}
                onChange={(e) => setPayDate(e.target.value)}
                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Mata Uang / Kurs</label>
              <div className="flex gap-1">
                <input
                  value={payCurrency}
                  maxLength={3}
                  onChange={(e) => setPayCurrency(e.target.value.toUpperCase())}
                  className="w-16 rounded-lg border border-slate-300 px-2 py-1.5 text-sm font-mono"
                />
                <input
                  type="number"
                  step="any"
                  min={0.0001}
                  value={payRate}
                  onChange={(e) => setPayRate(e.target.value)}
                  className="flex-1 rounded-lg border border-slate-300 px-2 py-1.5 text-sm font-mono"
                />
              </div>
            </div>
          </div>

          <input
            value={payRef}
            onChange={(e) => setPayRef(e.target.value)}
            placeholder="Nomor Referensi Transfer / Bukti Kas (opsional)"
            className="w-full sm:w-96 rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
          />

          <div className="rounded-lg border border-slate-200 overflow-x-auto">
            <table className="w-full text-xs">
              <thead className="bg-slate-50 border-b border-slate-200 text-left uppercase text-slate-500">
                <tr>
                  <th className="p-3">No. Invoice</th>
                  <th className="p-3">Jatuh Tempo</th>
                  <th className="p-3 text-right">Sisa Tagihan</th>
                  <th className="p-3 text-right">Nominal Dialokasikan</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {openInvoices.map((inv) => (
                  <tr key={inv.id}>
                    <td className="p-3 font-mono font-semibold">{inv.invoice_no}</td>
                    <td className="p-3 font-mono">{inv.due_date}</td>
                    <td className="p-3 text-right font-mono font-semibold">
                      {formatMoney(inv.outstanding_amount, inv.currency)}
                    </td>
                    <td className="p-3 text-right">
                      <div className="inline-flex items-center gap-1.5">
                        <input
                          type="number"
                          min={0}
                          max={Number(inv.outstanding_amount)}
                          step="any"
                          value={payAllocMap[inv.id] ?? ''}
                          onChange={(e) => setPayAllocMap((prev) => ({ ...prev, [inv.id]: e.target.value }))}
                          placeholder="0"
                          className="w-36 rounded border border-slate-300 px-2 py-1 text-right font-mono"
                        />
                        <button
                          type="button"
                          onClick={() =>
                            setPayAllocMap((prev) => ({ ...prev, [inv.id]: String(Number(inv.outstanding_amount)) }))
                          }
                          className="rounded bg-slate-100 px-2 py-1 text-[11px] font-semibold hover:bg-slate-200 cursor-pointer"
                        >
                          Lunas
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
                {openInvoices.length === 0 && (
                  <tr>
                    <td colSpan={4} className="p-5 text-center text-slate-400">
                      Tidak ada invoice terbuka (POSTED / PARTIALLY_PAID) untuk partner ini.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>

          <button
            type="submit"
            disabled={busyId === 'pay'}
            className="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 cursor-pointer"
          >
            {busyId === 'pay' ? 'Memposting via Rust...' : 'Buat & Post Pembayaran'}
          </button>
        </form>
      )}

      {subTab === 'aging' && (
        <div className="space-y-4">
          <div className="flex items-center gap-2">
            <select
              value={agingDir}
              onChange={(e) => setAgingDir(e.target.value as 'AR_SALES' | 'AP_PURCHASE')}
              className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold"
            >
              <option value="AR_SALES">Aging Piutang Usaha (AR_SALES)</option>
              <option value="AP_PURCHASE">Aging Hutang Usaha (AP_PURCHASE)</option>
            </select>
          </div>
          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">Partner</th>
                  <th className="p-3.5 text-right">Belum Jatuh Tempo</th>
                  <th className="p-3.5 text-right">1 - 30 Hari</th>
                  <th className="p-3.5 text-right">31 - 60 Hari</th>
                  <th className="p-3.5 text-right">&gt; 60 Hari</th>
                  <th className="p-3.5 text-right">Total Sisa</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {agingRows.map((r) => (
                  <tr key={r.partner_id}>
                    <td className="p-3.5">
                      <div className="font-medium">{r.partner_name}</div>
                      <div className="text-xs font-mono text-slate-400">{r.partner_code}</div>
                    </td>
                    <td className="p-3.5 text-right font-mono">{formatMoney(r.current_not_due)}</td>
                    <td className="p-3.5 text-right font-mono text-amber-700">{formatMoney(r.days_1_30)}</td>
                    <td className="p-3.5 text-right font-mono text-orange-700">{formatMoney(r.days_31_60)}</td>
                    <td className="p-3.5 text-right font-mono text-rose-700">{formatMoney(r.days_over_60)}</td>
                    <td className="p-3.5 text-right font-mono font-bold">{formatMoney(r.total_outstanding)}</td>
                  </tr>
                ))}
                {agingRows.length === 0 && (
                  <tr>
                    <td colSpan={6} className="p-6 text-center text-slate-400">
                      Tidak ada saldo outstanding saat ini.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </div>
  );
}
