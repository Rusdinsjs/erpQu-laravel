import { useCallback, useEffect, useState } from 'react';
import { ArrowRightLeft, BookOpen, Boxes, CheckCircle2, Plus, RotateCcw, Warehouse } from 'lucide-react';
import { DynamicCustomFields } from '../../components/DynamicCustomFields';
import { PaginationBar } from '../../components/PaginationBar';
import { StatusBadge } from '../../components/StatusBadge';
import { apiRequest, formatError, formatMoney, formatQty, todayIso } from '../../lib/api';
import type {
  ApiScope,
  BootstrapPayload,
  InventoryReconciliation,
  ItemRow,
  PaginatedResponse,
  PaginationMeta,
  StockBalanceRow,
  StockDocumentRow,
  StockLedgerRow,
  WarehouseRow,
} from '../../types/erp';

interface Props {
  scope: ApiScope;
  bootstrap: BootstrapPayload | null;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

interface StockLineInput {
  item_id: string;
  uom_id: string;
  qty: string;
  unit_cost: string;
  batch_no: string;
  qty_direction: 'IN' | 'OUT';
}

const DOC_TYPES = [
  'GOODS_RECEIPT',
  'DELIVERY_ORDER',
  'STOCK_OPNAME_ADJ',
  'OPENING_STOCK',
  'TRANSFER_OUT',
  'TRANSFER_IN',
  'SALES_RETURN',
  'PURCHASE_RETURN',
] as const;

export function InventoryPage({ scope, bootstrap, onNotify }: Props) {
  const hasInvAcctBridge = (bootstrap?.effective_modules_and_bridges ?? []).includes('bridge.inventory_accounting');
  const [subTab, setSubTab] = useState<'balances' | 'documents' | 'ledger' | 'warehouses'>('balances');

  const [warehouses, setWarehouses] = useState<WarehouseRow[]>([]);
  const [items, setItems] = useState<ItemRow[]>([]);
  const [reconciliation, setReconciliation] = useState<InventoryReconciliation | null>(null);

  // Balances
  const [balances, setBalances] = useState<StockBalanceRow[]>([]);
  const [balMeta, setBalMeta] = useState<PaginationMeta | null>(null);
  const [balSearch, setBalSearch] = useState('');
  const [balWarehouseId, setBalWarehouseId] = useState('');
  const [balPage, setBalPage] = useState(1);

  // Documents
  const [documents, setDocuments] = useState<StockDocumentRow[]>([]);
  const [docMeta, setDocMeta] = useState<PaginationMeta | null>(null);
  const [docSearch, setDocSearch] = useState('');
  const [docTypeFilter, setDocTypeFilter] = useState('');
  const [docPage, setDocPage] = useState(1);
  const [showDocForm, setShowDocForm] = useState(false);
  const [docType, setDocType] = useState<string>('GOODS_RECEIPT');
  const [postingDate, setPostingDate] = useState(todayIso());
  const [srcWhId, setSrcWhId] = useState('');
  const [tgtWhId, setTgtWhId] = useState('');
  const [notes, setNotes] = useState('');
  const [docLines, setDocLines] = useState<StockLineInput[]>([
    { item_id: '', uom_id: '', qty: '1', unit_cost: '0', batch_no: '', qty_direction: 'IN' },
  ]);
  const [docCustom, setDocCustom] = useState<Record<string, unknown>>({});

  // Ledger
  const [ledger, setLedger] = useState<StockLedgerRow[]>([]);
  const [ledgerMeta, setLedgerMeta] = useState<PaginationMeta | null>(null);
  const [ledgerPage, setLedgerPage] = useState(1);

  // New Warehouse
  const [showWhForm, setShowWhForm] = useState(false);
  const [whCode, setWhCode] = useState('');
  const [whName, setWhName] = useState('');
  const [whType, setWhType] = useState('MAIN_DC');
  const [whAllowNeg, setWhAllowNeg] = useState(false);

  const [busyId, setBusyId] = useState<string | null>(null);

  const loadLookups = useCallback(async () => {
    try {
      const [whRes, itemRes] = await Promise.all([
        apiRequest<{ data: WarehouseRow[] }>('/inventory/warehouses', {}, scope),
        apiRequest<PaginatedResponse<ItemRow>>('/master/items?per_page=200', {}, scope),
      ]);
      setWarehouses(whRes.data);
      setItems(itemRes.data);
      if (!tgtWhId && whRes.data[0]) setTgtWhId(whRes.data[0].id);
      if (!srcWhId && whRes.data[0]) setSrcWhId(whRes.data[0].id);
      if (hasInvAcctBridge) {
        const rec = await apiRequest<InventoryReconciliation>(
          '/bridges/inventory-accounting/reconciliation',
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
  }, [scope, hasInvAcctBridge, tgtWhId, srcWhId]);

  const loadBalances = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(balPage), per_page: '20' });
      if (balSearch.trim()) qs.set('search', balSearch.trim());
      if (balWarehouseId) qs.set('warehouse_id', balWarehouseId);
      const res = await apiRequest<PaginatedResponse<StockBalanceRow>>(`/inventory/balances?${qs}`, {}, scope);
      setBalances(res.data);
      setBalMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, balPage, balSearch, balWarehouseId, onNotify]);

  const loadDocuments = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(docPage), per_page: '15' });
      if (docSearch.trim()) qs.set('search', docSearch.trim());
      if (docTypeFilter) qs.set('doc_type', docTypeFilter);
      const res = await apiRequest<PaginatedResponse<StockDocumentRow>>(`/inventory/documents?${qs}`, {}, scope);
      setDocuments(res.data);
      setDocMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, docPage, docSearch, docTypeFilter, onNotify]);

  const loadLedger = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(ledgerPage), per_page: '25' });
      const res = await apiRequest<PaginatedResponse<StockLedgerRow>>(`/inventory/ledger?${qs}`, {}, scope);
      setLedger(res.data);
      setLedgerMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, ledgerPage, onNotify]);

  useEffect(() => {
    void loadLookups();
  }, [loadLookups]);

  useEffect(() => {
    if (subTab === 'balances') void loadBalances();
    else if (subTab === 'documents') void loadDocuments();
    else if (subTab === 'ledger') void loadLedger();
  }, [subTab, loadBalances, loadDocuments, loadLedger]);

  function onSelectItem(idx: number, nextItemId: string) {
    const found = items.find((i) => i.id === nextItemId);
    setDocLines((prev) =>
      prev.map((row, j) =>
        j === idx
          ? {
              ...row,
              item_id: nextItemId,
              uom_id: found?.base_uom_id ?? row.uom_id,
              unit_cost: found ? String(Number(found.standard_cost)) : row.unit_cost,
            }
          : row,
      ),
    );
  }

  async function handleCreateDoc(e: React.FormEvent) {
    e.preventDefault();
    setBusyId('create-doc');
    try {
      const needsSource = ['DELIVERY_ORDER', 'PURCHASE_RETURN', 'TRANSFER_OUT'].includes(docType);
      const needsTarget = ['GOODS_RECEIPT', 'OPENING_STOCK', 'TRANSFER_IN', 'SALES_RETURN', 'STOCK_OPNAME_ADJ'].includes(
        docType,
      );

      const res = await apiRequest<{ data: { doc_no: string } }>(
        '/inventory/documents',
        {
          method: 'POST',
          body: JSON.stringify({
            doc_type: docType,
            posting_date: postingDate,
            source_warehouse_id: needsSource ? srcWhId || null : null,
            target_warehouse_id: needsTarget ? tgtWhId || null : null,
            notes: notes.trim() || null,
            custom_data: docCustom,
            lines: docLines.map((l) => ({
              item_id: l.item_id,
              uom_id: l.uom_id,
              qty: Number(l.qty),
              unit_cost: Number(l.unit_cost) || 0,
              batch_no: l.batch_no.trim() || undefined,
              qty_direction: docType === 'STOCK_OPNAME_ADJ' ? l.qty_direction : undefined,
            })),
          }),
        },
        scope,
      );
      onNotify(`Dokumen Stok ${res.data.doc_no} dibuat (SUBMITTED). Klik Post untuk eksekusi Rust Ledger.`, 'success');
      setShowDocForm(false);
      setNotes('');
      setDocCustom({});
      await loadDocuments();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handlePostDoc(doc: StockDocumentRow) {
    setBusyId(`post-${doc.id}`);
    try {
      const res = await apiRequest<{ data: { gl_posted?: boolean } }>(
        `/inventory/documents/${doc.id}/post`,
        { method: 'POST' },
        scope,
      );
      onNotify(
        `Dokumen ${doc.doc_no} berhasil di-POST secara atomik via Rust (GL Posted: ${res.data.gl_posted ? 'YA' : 'TIDAK'}).`,
        'success',
      );
      await Promise.all([loadDocuments(), loadBalances(), loadLookups()]);
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleReverseDoc(doc: StockDocumentRow) {
    setBusyId(`rev-${doc.id}`);
    try {
      await apiRequest(
        `/inventory/documents/${doc.id}/reverse`,
        {
          method: 'POST',
          body: JSON.stringify({ reversal_date: todayIso() }),
        },
        scope,
      );
      onNotify(`Dokumen ${doc.doc_no} berhasil di-REVERSE (append-only counter SLE + GL reversal + FIFO restore).`, 'success');
      await Promise.all([loadDocuments(), loadBalances(), loadLookups()]);
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleCreateWarehouse(e: React.FormEvent) {
    e.preventDefault();
    setBusyId('create-wh');
    try {
      await apiRequest(
        '/inventory/warehouses',
        {
          method: 'POST',
          body: JSON.stringify({
            code: whCode.trim(),
            name: whName.trim(),
            warehouse_type: whType,
            allow_negative: whAllowNeg,
          }),
        },
        scope,
      );
      onNotify(`Gudang ${whCode} berhasil ditambahkan.`, 'success');
      setShowWhForm(false);
      setWhCode('');
      setWhName('');
      await loadLookups();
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
              Audit Rekonsiliasi Bridge `inventory_accounting` (Sub-Ledger Stok vs Buku Besar GL)
            </div>
            <div className="text-sm text-slate-900 mt-1">
              Nilai Kartu Stok: <strong className="font-mono">{formatMoney(reconciliation.subledger_stock_value)}</strong> •
              Saldo Akun Persediaan GL: <strong className="font-mono">{formatMoney(reconciliation.gl_inventory_asset_balance)}</strong> •
              Selisih: <strong className="font-mono">{formatMoney(reconciliation.variance)}</strong>
            </div>
          </div>
          <span
            className={`rounded-full px-3 py-1 text-xs font-bold text-white ${
              reconciliation.is_reconciled ? 'bg-emerald-600' : 'bg-rose-600'
            }`}
          >
            {reconciliation.is_reconciled ? '100% RECONCILED' : 'VARIANCE DETECTED'}
          </span>
        </div>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="inline-flex flex-wrap rounded-lg border border-slate-200 bg-white p-1 gap-1">
          {[
            { id: 'balances', label: 'Saldo ATP', icon: Boxes },
            { id: 'documents', label: 'Dokumen Stok', icon: ArrowRightLeft },
            { id: 'ledger', label: 'Kartu Stok (Immutable SLE)', icon: BookOpen },
            { id: 'warehouses', label: 'Gudang', icon: Warehouse },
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

        {subTab === 'documents' && (
          <button
            type="button"
            onClick={() => setShowDocForm((s) => !s)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
          >
            <Plus className="h-4 w-4" /> Buat Dokumen Stok
          </button>
        )}
        {subTab === 'warehouses' && (
          <button
            type="button"
            onClick={() => setShowWhForm((s) => !s)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
          >
            <Plus className="h-4 w-4" /> Tambah Gudang
          </button>
        )}
      </div>

      {subTab === 'balances' && (
        <div className="space-y-4">
          <PaginationBar
            search={balSearch}
            onSearchChange={(val) => {
              setBalSearch(val);
              setBalPage(1);
            }}
            searchPlaceholder="Cari SKU / barang / gudang..."
            meta={balMeta}
            onPageChange={setBalPage}
            extraControls={
              <select
                value={balWarehouseId}
                onChange={(e) => {
                  setBalWarehouseId(e.target.value);
                  setBalPage(1);
                }}
                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium"
              >
                <option value="">Semua Gudang</option>
                {warehouses.map((w) => (
                  <option key={w.id} value={w.id}>
                    {w.code} — {w.name}
                  </option>
                ))}
              </select>
            }
          />
          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">Gudang</th>
                  <th className="p-3.5">SKU / Nama Barang</th>
                  <th className="p-3.5 text-right">On Hand</th>
                  <th className="p-3.5 text-right">Reserved (SO)</th>
                  <th className="p-3.5 text-right">Available (ATP)</th>
                  <th className="p-3.5 text-right">HPP Rata-Rata</th>
                  <th className="p-3.5 text-right">Nilai Persediaan</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {balances.map((b, i) => (
                  <tr key={`${b.warehouse_id}-${b.item_id}-${b.batch_no}-${i}`}>
                    <td className="p-3.5 font-mono text-xs">{b.warehouse_code}</td>
                    <td className="p-3.5">
                      <div className="font-medium">{b.item_name}</div>
                      <div className="text-xs text-slate-400 font-mono">
                        {b.sku}
                        {b.batch_no ? ` • Batch: ${b.batch_no}` : ''}
                      </div>
                    </td>
                    <td className="p-3.5 text-right font-mono">
                      {formatQty(b.qty_on_hand)} {b.base_uom_code}
                    </td>
                    <td className="p-3.5 text-right font-mono text-amber-700">
                      {formatQty(b.qty_reserved)}
                    </td>
                    <td className="p-3.5 text-right font-mono font-bold text-emerald-700">
                      {formatQty(b.qty_available_atp)}
                    </td>
                    <td className="p-3.5 text-right font-mono">{formatMoney(b.moving_avg_cost)}</td>
                    <td className="p-3.5 text-right font-mono font-semibold">{formatMoney(b.stock_value)}</td>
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

      {subTab === 'documents' && (
        <div className="space-y-4">
          {showDocForm && (
            <form
              onSubmit={handleCreateDoc}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-4 shadow-xs"
            >
              <h4 className="text-sm font-bold text-slate-900">Dokumen Mutasi / Opname Stok</h4>
              <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Tipe Dokumen *</label>
                  <select
                    value={docType}
                    onChange={(e) => setDocType(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    {DOC_TYPES.map((t) => (
                      <option key={t} value={t}>
                        {t}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Tanggal Posting *</label>
                  <input
                    type="date"
                    required
                    value={postingDate}
                    onChange={(e) => setPostingDate(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Gudang Sumber (OUT)</label>
                  <select
                    value={srcWhId}
                    onChange={(e) => setSrcWhId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    <option value="">-- Tidak Ada --</option>
                    {warehouses.map((w) => (
                      <option key={w.id} value={w.id}>
                        {w.code} — {w.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Gudang Tujuan (IN/Adj)</label>
                  <select
                    value={tgtWhId}
                    onChange={(e) => setTgtWhId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    <option value="">-- Tidak Ada --</option>
                    {warehouses.map((w) => (
                      <option key={w.id} value={w.id}>
                        {w.code} — {w.name}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-bold uppercase text-slate-500">Baris Item</span>
                  <button
                    type="button"
                    onClick={() =>
                      setDocLines((prev) => [
                        ...prev,
                        { item_id: '', uom_id: '', qty: '1', unit_cost: '0', batch_no: '', qty_direction: 'IN' },
                      ])
                    }
                    className="text-xs font-semibold text-indigo-600 hover:underline cursor-pointer"
                  >
                    + Tambah Baris
                  </button>
                </div>
                {docLines.map((line, idx) => {
                  const found = items.find((i) => i.id === line.item_id);
                  return (
                    <div
                      key={idx}
                      className="grid grid-cols-1 lg:grid-cols-12 gap-2 items-center rounded-lg bg-slate-50 p-2.5 border border-slate-200"
                    >
                      <select
                        required
                        value={line.item_id}
                        onChange={(e) => onSelectItem(idx, e.target.value)}
                        className="lg:col-span-3 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      >
                        <option value="">-- Pilih Item --</option>
                        {items.map((it) => (
                          <option key={it.id} value={it.id}>
                            {it.sku} — {it.name}
                          </option>
                        ))}
                      </select>
                      <select
                        required
                        value={line.uom_id}
                        onChange={(e) =>
                          setDocLines((prev) =>
                            prev.map((row, j) => (j === idx ? { ...row, uom_id: e.target.value } : row)),
                          )
                        }
                        className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      >
                        <option value="">UoM</option>
                        {(found?.uom_conversions ?? []).map((u) => (
                          <option key={u.uom_id} value={u.uom_id}>
                            {u.uom_code} (×{u.conversion_factor})
                          </option>
                        ))}
                      </select>
                      <input
                        type="number"
                        required
                        min={0.001}
                        step="any"
                        value={line.qty}
                        onChange={(e) =>
                          setDocLines((prev) =>
                            prev.map((row, j) => (j === idx ? { ...row, qty: e.target.value } : row)),
                          )
                        }
                        placeholder="Qty"
                        className="lg:col-span-1 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      />
                      <input
                        type="number"
                        min={0}
                        step="any"
                        value={line.unit_cost}
                        onChange={(e) =>
                          setDocLines((prev) =>
                            prev.map((row, j) => (j === idx ? { ...row, unit_cost: e.target.value } : row)),
                          )
                        }
                        placeholder="Unit Cost"
                        className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      />
                      <input
                        value={line.batch_no}
                        onChange={(e) =>
                          setDocLines((prev) =>
                            prev.map((row, j) => (j === idx ? { ...row, batch_no: e.target.value } : row)),
                          )
                        }
                        placeholder="Batch (opsional)"
                        className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs font-mono"
                      />
                      {docType === 'STOCK_OPNAME_ADJ' && (
                        <select
                          value={line.qty_direction}
                          onChange={(e) =>
                            setDocLines((prev) =>
                              prev.map((row, j) =>
                                j === idx ? { ...row, qty_direction: e.target.value as 'IN' | 'OUT' } : row,
                              ),
                            )
                          }
                          className="lg:col-span-1 rounded border border-amber-400 bg-amber-50 px-2 py-1.5 text-xs font-semibold"
                        >
                          <option value="IN">IN (+)</option>
                          <option value="OUT">OUT (-)</option>
                        </select>
                      )}
                      {docLines.length > 1 && (
                        <button
                          type="button"
                          onClick={() => setDocLines((prev) => prev.filter((_, j) => j !== idx))}
                          className="lg:col-span-1 text-xs text-rose-600 hover:underline cursor-pointer"
                        >
                          Hapus
                        </button>
                      )}
                    </div>
                  );
                })}
              </div>

              <input
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
                placeholder="Catatan dokumen stok (opsional)..."
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
              />

              <DynamicCustomFields
                targetDoctype="inventory.stock_document"
                definitions={bootstrap?.custom_fields ?? []}
                values={docCustom}
                onChange={setDocCustom}
              />

              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowDocForm(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={busyId === 'create-doc'}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                >
                  {busyId === 'create-doc' ? 'Menyimpan...' : 'Simpan Dokumen Stok'}
                </button>
              </div>
            </form>
          )}

          <PaginationBar
            search={docSearch}
            onSearchChange={(val) => {
              setDocSearch(val);
              setDocPage(1);
            }}
            searchPlaceholder="Cari nomor dokumen (GR/DO/STK)..."
            meta={docMeta}
            onPageChange={setDocPage}
            extraControls={
              <select
                value={docTypeFilter}
                onChange={(e) => {
                  setDocTypeFilter(e.target.value);
                  setDocPage(1);
                }}
                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium"
              >
                <option value="">Semua Tipe</option>
                {DOC_TYPES.map((t) => (
                  <option key={t} value={t}>
                    {t}
                  </option>
                ))}
              </select>
            }
          />

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">No. Dokumen</th>
                  <th className="p-3.5">Tipe</th>
                  <th className="p-3.5">Tanggal</th>
                  <th className="p-3.5">Status</th>
                  <th className="p-3.5">GL Perpetual</th>
                  <th className="p-3.5 text-right">Aksi Rust Executor</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {documents.map((d) => (
                  <tr key={d.id} className="hover:bg-slate-50/70">
                    <td className="p-3.5">
                      <div className="font-mono font-semibold">{d.doc_no}</div>
                      {d.source_doctype && (
                        <div className="text-[11px] font-mono text-slate-400">Ref: {d.source_doctype}</div>
                      )}
                    </td>
                    <td className="p-3.5 font-mono text-xs">{d.doc_type}</td>
                    <td className="p-3.5 font-mono text-xs">{d.posting_date}</td>
                    <td className="p-3.5">
                      <StatusBadge status={d.status} />
                    </td>
                    <td className="p-3.5 text-xs">
                      {d.gl_posted ? (
                        <span className="font-semibold text-emerald-700">GL Posted ✓</span>
                      ) : (
                        <span className="text-slate-400">—</span>
                      )}
                    </td>
                    <td className="p-3.5">
                      <div className="flex justify-end gap-1.5">
                        {(d.status === 'DRAFT' || d.status === 'SUBMITTED') && (
                          <button
                            type="button"
                            disabled={busyId === `post-${d.id}`}
                            onClick={() => void handlePostDoc(d)}
                            className="inline-flex items-center gap-1 rounded bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 cursor-pointer"
                          >
                            <CheckCircle2 className="h-3.5 w-3.5" /> Post via Rust
                          </button>
                        )}
                        {d.status === 'POSTED' && (
                          <button
                            type="button"
                            disabled={busyId === `rev-${d.id}`}
                            onClick={() => void handleReverseDoc(d)}
                            className="inline-flex items-center gap-1 rounded border border-rose-300 bg-rose-50 px-2.5 py-1 text-xs font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-50 cursor-pointer"
                          >
                            <RotateCcw className="h-3.5 w-3.5" /> Reverse
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
                {documents.length === 0 && (
                  <tr>
                    <td colSpan={6} className="p-6 text-center text-slate-400">
                      Belum ada dokumen stok.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'ledger' && (
        <div className="space-y-4">
          <PaginationBar meta={ledgerMeta} onPageChange={setLedgerPage} />
          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-xs">
              <thead className="bg-slate-50 border-b border-slate-200 text-left uppercase text-slate-500">
                <tr>
                  <th className="p-3">Tanggal</th>
                  <th className="p-3">Voucher</th>
                  <th className="p-3 text-right">Perubahan Base Qty</th>
                  <th className="p-3 text-right">Saldo Setelah Tx</th>
                  <th className="p-3 text-right">Rate Valuasi</th>
                  <th className="p-3 text-right">Delta Nilai Stok</th>
                  <th className="p-3">Flag Immutable</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {ledger.map((sle) => (
                  <tr key={sle.id}>
                    <td className="p-3 font-mono">{sle.posting_date}</td>
                    <td className="p-3">
                      <div className="font-mono font-semibold">{sle.voucher_no}</div>
                      <div className="text-[11px] text-slate-400">{sle.voucher_doctype}</div>
                    </td>
                    <td
                      className={`p-3 text-right font-mono font-semibold ${
                        Number(sle.base_qty_change) < 0 ? 'text-rose-700' : 'text-emerald-700'
                      }`}
                    >
                      {formatQty(sle.base_qty_change)}
                    </td>
                    <td className="p-3 text-right font-mono">{formatQty(sle.qty_after_tx)}</td>
                    <td className="p-3 text-right font-mono">{formatMoney(sle.valuation_rate_base)}</td>
                    <td className="p-3 text-right font-mono font-semibold">{formatMoney(sle.stock_value_diff)}</td>
                    <td className="p-3 space-x-1">
                      {sle.is_reversal && <StatusBadge status="REVERSED" />}
                      {sle.is_adjustment && (
                        <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800">
                          ADJUSTMENT
                        </span>
                      )}
                      {!sle.is_reversal && !sle.is_adjustment && (
                        <span className="text-slate-400">NORMAL</span>
                      )}
                    </td>
                  </tr>
                ))}
                {ledger.length === 0 && (
                  <tr>
                    <td colSpan={7} className="p-6 text-center text-slate-400">
                      Belum ada entri Stock Ledger.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'warehouses' && (
        <div className="space-y-4">
          {showWhForm && (
            <form
              onSubmit={handleCreateWarehouse}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-3 max-w-2xl"
            >
              <h4 className="text-sm font-bold text-slate-900">Tambah Gudang Baru</h4>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <input
                  required
                  value={whCode}
                  onChange={(e) => setWhCode(e.target.value)}
                  placeholder="Kode (mis. WH-SBY)"
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                />
                <input
                  required
                  value={whName}
                  onChange={(e) => setWhName(e.target.value)}
                  placeholder="Nama Gudang"
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                />
                <select
                  value={whType}
                  onChange={(e) => setWhType(e.target.value)}
                  className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                >
                  <option value="MAIN_DC">MAIN_DC</option>
                  <option value="STORE_FLOOR">STORE_FLOOR</option>
                  <option value="IN_TRANSIT">IN_TRANSIT</option>
                  <option value="BAD_STOCK_QUARANTINE">BAD_STOCK_QUARANTINE</option>
                </select>
              </div>
              <label className="flex items-center gap-2 text-xs text-slate-700">
                <input
                  type="checkbox"
                  checked={whAllowNeg}
                  onChange={(e) => setWhAllowNeg(e.target.checked)}
                />
                Izinkan Stok Negatif (khusus kasir ritel offline)
              </label>
              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowWhForm(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={busyId === 'create-wh'}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white cursor-pointer"
                >
                  Simpan Gudang
                </button>
              </div>
            </form>
          )}
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            {warehouses.map((w) => (
              <div key={w.id} className="rounded-xl border border-slate-200 bg-white p-4">
                <div className="flex items-center justify-between">
                  <span className="font-mono text-xs font-bold text-indigo-700">{w.code}</span>
                  <span className="rounded bg-slate-100 px-2 py-0.5 text-[10px] font-mono text-slate-600">
                    {w.warehouse_type}
                  </span>
                </div>
                <div className="font-semibold text-slate-900 mt-1">{w.name}</div>
                <div className="text-xs text-slate-500 mt-1">
                  Allow Negative: <strong>{w.allow_negative ? 'YA' : 'TIDAK'}</strong>
                </div>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
