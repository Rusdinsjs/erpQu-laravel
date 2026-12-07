import { useCallback, useEffect, useState } from 'react';
import { CheckCircle, Eye, FileText, PackageCheck, Plus, Ship } from 'lucide-react';
import { DynamicCustomFields } from '../../components/DynamicCustomFields';
import { PaginationBar } from '../../components/PaginationBar';
import { StatusBadge } from '../../components/StatusBadge';
import { addDaysIso, apiRequest, formatError, formatMoney, formatQty, todayIso } from '../../lib/api';
import type {
  ApiScope,
  BootstrapPayload,
  ItemRow,
  PaginatedResponse,
  PaginationMeta,
  PartnerRow,
  PurchaseOrderLineDetail,
  PurchaseOrderRow,
  StockDocumentRow,
  WarehouseRow,
} from '../../types/erp';

interface Props {
  scope: ApiScope;
  bootstrap: BootstrapPayload | null;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

interface PoLineInput {
  item_id: string;
  uom_id: string;
  qty: string;
  unit_price: string;
  disc_pct: string;
}

export function ProcurementPage({ scope, bootstrap, onNotify }: Props) {
  const activeSet = new Set(bootstrap?.effective_modules_and_bridges ?? []);
  const hasProcureInvBridge = activeSet.has('bridge.procure_inventory');
  const hasProcureBillingBridge = activeSet.has('bridge.procure_invoicing');

  const [subTab, setSubTab] = useState<'po' | 'landed-cost'>('po');
  const [orders, setOrders] = useState<PurchaseOrderRow[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);

  const [vendors, setVendors] = useState<PartnerRow[]>([]);
  const [items, setItems] = useState<ItemRow[]>([]);
  const [warehouses, setWarehouses] = useState<WarehouseRow[]>([]);
  const [selectedWarehouseId, setSelectedWarehouseId] = useState('');
  const [postedReceipts, setPostedReceipts] = useState<StockDocumentRow[]>([]);

  // Create PO
  const [showCreate, setShowCreate] = useState(false);
  const [vendorId, setVendorId] = useState('');
  const [orderDate, setOrderDate] = useState(todayIso());
  const [expectedDate, setExpectedDate] = useState(addDaysIso(7));
  const [lines, setLines] = useState<PoLineInput[]>([
    { item_id: '', uom_id: '', qty: '1', unit_price: '0', disc_pct: '0' },
  ]);
  const [customData, setCustomData] = useState<Record<string, unknown>>({});

  // Landed Cost
  const [lcvDate, setLcvDate] = useState(todayIso());
  const [lcvMethod, setLcvMethod] = useState<'BY_VALUE' | 'BY_QTY'>('BY_VALUE');
  const [lcvCost, setLcvCost] = useState('');
  const [lcvReceiptIds, setLcvReceiptIds] = useState<string[]>([]);

  const [busyId, setBusyId] = useState<string | null>(null);
  const [detailPo, setDetailPo] = useState<{
    purchase_order: PurchaseOrderRow;
    lines: PurchaseOrderLineDetail[];
  } | null>(null);

  const loadOrders = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(page), per_page: '15' });
      if (search.trim()) qs.set('search', search.trim());
      if (statusFilter) qs.set('status', statusFilter);
      const res = await apiRequest<PaginatedResponse<PurchaseOrderRow>>(
        `/procurement/purchase-orders?${qs}`,
        {},
        scope,
      );
      setOrders(res.data);
      setMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, page, search, statusFilter, onNotify]);

  const loadLookups = useCallback(async () => {
    try {
      const [vendRes, itemRes] = await Promise.all([
        apiRequest<PaginatedResponse<PartnerRow>>('/master/partners?role=vendor&per_page=100', {}, scope),
        apiRequest<PaginatedResponse<ItemRow>>('/master/items?per_page=200', {}, scope),
      ]);
      setVendors(vendRes.data);
      setItems(itemRes.data);
      if (!vendorId && vendRes.data[0]) setVendorId(vendRes.data[0].id);

      if (activeSet.has('inventory')) {
        const [whRes, grRes] = await Promise.all([
          apiRequest<{ data: WarehouseRow[] }>('/inventory/warehouses', {}, scope),
          apiRequest<PaginatedResponse<StockDocumentRow>>(
            '/inventory/documents?doc_type=GOODS_RECEIPT&status=POSTED&per_page=50',
            {},
            scope,
          ),
        ]);
        setWarehouses(whRes.data);
        setPostedReceipts(grRes.data);
        if (!selectedWarehouseId && whRes.data[0]) setSelectedWarehouseId(whRes.data[0].id);
      }
    } catch {
      // Optional lookups under restricted RBAC
    }
  }, [scope, vendorId, selectedWarehouseId, bootstrap]);

  useEffect(() => {
    void loadOrders();
  }, [loadOrders]);

  useEffect(() => {
    void loadLookups();
  }, [loadLookups]);

  function onSelectItem(idx: number, nextItemId: string) {
    const found = items.find((it) => it.id === nextItemId);
    setLines((prev) =>
      prev.map((l, j) =>
        j === idx
          ? {
              ...l,
              item_id: nextItemId,
              uom_id: found?.base_uom_id ?? l.uom_id,
              unit_price: found ? String(Number(found.standard_cost)) : l.unit_price,
            }
          : l,
      ),
    );
  }

  async function handleCreatePo(e: React.FormEvent) {
    e.preventDefault();
    setBusyId('create');
    try {
      const res = await apiRequest<{ data: { po_no: string; grand_total: string } }>(
        '/procurement/purchase-orders',
        {
          method: 'POST',
          body: JSON.stringify({
            vendor_id: vendorId,
            order_date: orderDate,
            expected_date: expectedDate || null,
            custom_data: customData,
            lines: lines.map((l) => ({
              item_id: l.item_id,
              uom_id: l.uom_id,
              qty: Number(l.qty),
              unit_price: Number(l.unit_price),
              disc_pct: Number(l.disc_pct) || 0,
            })),
          }),
        },
        scope,
      );
      onNotify(`Purchase Order ${res.data.po_no} dibuat (${formatMoney(res.data.grand_total)}).`, 'success');
      setShowCreate(false);
      setCustomData({});
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleApprove(po: PurchaseOrderRow) {
    setBusyId(po.id);
    try {
      await apiRequest(`/procurement/purchase-orders/${po.id}/approve`, { method: 'POST' }, scope);
      onNotify(`PO ${po.po_no} berhasil di-APPROVE.`, 'success');
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleCreateReceipt(po: PurchaseOrderRow) {
    if (!selectedWarehouseId) {
      onNotify('Pilih Gudang tujuan GR terlebih dahulu.', 'error');
      return;
    }
    setBusyId(`gr-${po.id}`);
    try {
      const res = await apiRequest<{ data: { doc_no: string } }>(
        `/bridges/procure-inventory/purchase-orders/${po.id}/create-receipt`,
        {
          method: 'POST',
          body: JSON.stringify({ warehouse_id: selectedWarehouseId, posting_date: todayIso() }),
        },
        scope,
      );
      onNotify(`Goods Receipt ${res.data.doc_no} dibuat dari PO ${po.po_no}. Buka menu Inventory untuk Post.`, 'success');
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleCreateBill(po: PurchaseOrderRow) {
    setBusyId(`bill-${po.id}`);
    try {
      const res = await apiRequest<{ data: { invoice_no: string } }>(
        `/bridges/procure-invoicing/purchase-orders/${po.id}/create-bill`,
        {
          method: 'POST',
          body: JSON.stringify({ invoice_date: todayIso(), due_date: addDaysIso(30) }),
        },
        scope,
      );
      onNotify(`Vendor Bill ${res.data.invoice_no} dibuat dari PO ${po.po_no}. Buka Invoicing untuk Post (3-Way Match).`, 'success');
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handlePostLandedCost(e: React.FormEvent) {
    e.preventDefault();
    if (lcvReceiptIds.length === 0) {
      onNotify('Pilih minimal 1 dokumen Goods Receipt berstatus POSTED.', 'error');
      return;
    }
    setBusyId('lcv');
    try {
      const res = await apiRequest<{ data: { voucher_no: string; gl_posted: boolean } }>(
        '/procurement/landed-costs',
        {
          method: 'POST',
          body: JSON.stringify({
            posting_date: lcvDate,
            allocation_method: lcvMethod,
            total_additional_cost: Number(lcvCost),
            target_receipt_ids: lcvReceiptIds,
          }),
        },
        scope,
      );
      onNotify(
        `Landed Cost ${res.data.voucher_no} berhasil di-POST secara atomik oleh Rust (GL Posted: ${res.data.gl_posted ? 'YA' : 'TIDAK'}).`,
        'success',
      );
      setLcvCost('');
      setLcvReceiptIds([]);
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function inspectPo(id: string) {
    try {
      const res = await apiRequest<{
        data: { purchase_order: PurchaseOrderRow; lines: PurchaseOrderLineDetail[] };
      }>(`/procurement/purchase-orders/${id}`, {}, scope);
      setDetailPo(res.data);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="inline-flex rounded-lg border border-slate-200 bg-white p-1">
          <button
            type="button"
            onClick={() => setSubTab('po')}
            className={`rounded-md px-3 py-1.5 text-xs font-semibold cursor-pointer ${
              subTab === 'po' ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-100'
            }`}
          >
            Purchase Orders (P2P)
          </button>
          <button
            type="button"
            onClick={() => setSubTab('landed-cost')}
            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold cursor-pointer ${
              subTab === 'landed-cost' ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-100'
            }`}
          >
            <Ship className="h-3.5 w-3.5" /> Landed Cost Voucher (Rust Append-Only)
          </button>
        </div>

        <div className="flex items-center gap-2">
          {subTab === 'po' && warehouses.length > 0 && (
            <label className="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs">
              <span className="font-semibold text-slate-600">Gudang GR:</span>
              <select
                value={selectedWarehouseId}
                onChange={(e) => setSelectedWarehouseId(e.target.value)}
                className="bg-transparent font-mono text-slate-900 focus:outline-none"
              >
                {warehouses.map((w) => (
                  <option key={w.id} value={w.id}>
                    {w.code} — {w.name}
                  </option>
                ))}
              </select>
            </label>
          )}
          {subTab === 'po' && (
            <button
              type="button"
              onClick={() => setShowCreate((s) => !s)}
              className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
            >
              <Plus className="h-4 w-4" /> Buat Purchase Order
            </button>
          )}
        </div>
      </div>

      {subTab === 'po' && (
        <div className="space-y-4">
          {showCreate && (
            <form
              onSubmit={handleCreatePo}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-4 shadow-xs"
            >
              <h4 className="text-sm font-bold text-slate-900">Purchase Order Baru</h4>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Vendor *</label>
                  <select
                    required
                    value={vendorId}
                    onChange={(e) => setVendorId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    <option value="">-- Pilih Vendor --</option>
                    {vendors.map((v) => (
                      <option key={v.id} value={v.id}>
                        {v.code} — {v.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Tanggal PO *</label>
                  <input
                    type="date"
                    required
                    value={orderDate}
                    onChange={(e) => setOrderDate(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Estimasi Tiba</label>
                  <input
                    type="date"
                    value={expectedDate}
                    onChange={(e) => setExpectedDate(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
              </div>

              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-bold uppercase text-slate-500">Baris Pembelian</span>
                  <button
                    type="button"
                    onClick={() =>
                      setLines((prev) => [
                        ...prev,
                        { item_id: '', uom_id: '', qty: '1', unit_price: '0', disc_pct: '0' },
                      ])
                    }
                    className="text-xs font-semibold text-indigo-600 hover:underline cursor-pointer"
                  >
                    + Tambah Baris
                  </button>
                </div>
                {lines.map((line, idx) => {
                  const selectedItem = items.find((i) => i.id === line.item_id);
                  const uomOpts = selectedItem?.uom_conversions ?? [];
                  return (
                    <div
                      key={idx}
                      className="grid grid-cols-1 lg:grid-cols-12 gap-2 items-center rounded-lg bg-slate-50 p-2.5 border border-slate-200"
                    >
                      <select
                        required
                        value={line.item_id}
                        onChange={(e) => onSelectItem(idx, e.target.value)}
                        className="lg:col-span-4 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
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
                          setLines((prev) =>
                            prev.map((row, j) => (j === idx ? { ...row, uom_id: e.target.value } : row)),
                          )
                        }
                        className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      >
                        <option value="">UoM</option>
                        {uomOpts.map((u) => (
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
                          setLines((prev) => prev.map((row, j) => (j === idx ? { ...row, qty: e.target.value } : row)))
                        }
                        placeholder="Qty"
                        className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      />
                      <input
                        type="number"
                        required
                        min={0}
                        step="any"
                        value={line.unit_price}
                        onChange={(e) =>
                          setLines((prev) =>
                            prev.map((row, j) => (j === idx ? { ...row, unit_price: e.target.value } : row)),
                          )
                        }
                        placeholder="Harga Beli"
                        className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      />
                      <input
                        type="number"
                        min={0}
                        max={100}
                        step="any"
                        value={line.disc_pct}
                        onChange={(e) =>
                          setLines((prev) =>
                            prev.map((row, j) => (j === idx ? { ...row, disc_pct: e.target.value } : row)),
                          )
                        }
                        placeholder="Disc%"
                        className="lg:col-span-1 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                      />
                      {lines.length > 1 && (
                        <button
                          type="button"
                          onClick={() => setLines((prev) => prev.filter((_, j) => j !== idx))}
                          className="lg:col-span-1 text-xs text-rose-600 hover:underline cursor-pointer"
                        >
                          Hapus
                        </button>
                      )}
                    </div>
                  );
                })}
              </div>

              <DynamicCustomFields
                targetDoctype="procurement.po"
                definitions={bootstrap?.custom_fields ?? []}
                values={customData}
                onChange={setCustomData}
              />

              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowCreate(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={busyId === 'create'}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                >
                  {busyId === 'create' ? 'Menyimpan...' : 'Simpan PO'}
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
            searchPlaceholder="Cari nomor PO / vendor..."
            meta={meta}
            onPageChange={setPage}
            extraControls={
              <select
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setPage(1);
                }}
                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium"
              >
                <option value="">Semua Status</option>
                <option value="PENDING_APPROVAL">PENDING_APPROVAL</option>
                <option value="APPROVED">APPROVED</option>
              </select>
            }
          />

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">No. PO & Tanggal</th>
                  <th className="p-3.5">Vendor</th>
                  <th className="p-3.5">Status</th>
                  <th className="p-3.5">Receipt / Billing</th>
                  <th className="p-3.5 text-right">Grand Total</th>
                  <th className="p-3.5 text-right">Aksi P2P & Auto-Bridge</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {orders.map((po) => (
                  <tr key={po.id} className="hover:bg-slate-50/70">
                    <td className="p-3.5">
                      <div className="font-mono font-semibold">{po.po_no}</div>
                      <div className="text-xs text-slate-400">{po.order_date}</div>
                    </td>
                    <td className="p-3.5 font-medium">{po.vendor_name}</td>
                    <td className="p-3.5">
                      <StatusBadge status={po.status} />
                    </td>
                    <td className="p-3.5 space-x-1">
                      <StatusBadge status={po.receipt_status} />
                      <StatusBadge status={po.billing_status} />
                    </td>
                    <td className="p-3.5 text-right font-mono font-semibold">
                      {formatMoney(po.grand_total, po.currency)}
                    </td>
                    <td className="p-3.5">
                      <div className="flex flex-wrap justify-end gap-1.5">
                        <button
                          type="button"
                          onClick={() => void inspectPo(po.id)}
                          className="inline-flex items-center gap-1 rounded border border-slate-300 px-2 py-1 text-xs hover:bg-slate-100 cursor-pointer"
                        >
                          <Eye className="h-3.5 w-3.5" /> Detail
                        </button>
                        {(po.status === 'DRAFT' || po.status === 'PENDING_APPROVAL') && (
                          <button
                            type="button"
                            disabled={busyId === po.id}
                            onClick={() => void handleApprove(po)}
                            className="inline-flex items-center gap-1 rounded bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                          >
                            <CheckCircle className="h-3.5 w-3.5" /> Approve
                          </button>
                        )}
                        {po.status === 'APPROVED' && hasProcureInvBridge && po.receipt_status !== 'RECEIVED' && (
                          <button
                            type="button"
                            disabled={busyId === `gr-${po.id}`}
                            onClick={() => void handleCreateReceipt(po)}
                            className="inline-flex items-center gap-1 rounded bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 cursor-pointer"
                          >
                            <PackageCheck className="h-3.5 w-3.5" /> Buat GR
                          </button>
                        )}
                        {po.status === 'APPROVED' && hasProcureBillingBridge && po.billing_status !== 'BILLED' && (
                          <button
                            type="button"
                            disabled={busyId === `bill-${po.id}`}
                            onClick={() => void handleCreateBill(po)}
                            className="inline-flex items-center gap-1 rounded bg-sky-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-sky-700 disabled:opacity-50 cursor-pointer"
                          >
                            <FileText className="h-3.5 w-3.5" /> Buat Bill
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
                {orders.length === 0 && (
                  <tr>
                    <td colSpan={6} className="p-6 text-center text-slate-400">
                      Belum ada Purchase Order tercatat.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>

          {detailPo && (
            <div className="rounded-xl border border-slate-300 bg-white p-4 space-y-3">
              <div className="flex items-center justify-between">
                <h4 className="text-sm font-bold text-slate-900">
                  Rincian Baris {detailPo.purchase_order.po_no}
                </h4>
                <button
                  type="button"
                  onClick={() => setDetailPo(null)}
                  className="text-xs text-slate-500 hover:text-slate-900 cursor-pointer"
                >
                  Tutup ✕
                </button>
              </div>
              <table className="w-full text-xs">
                <thead className="bg-slate-50 text-left uppercase text-slate-500">
                  <tr>
                    <th className="p-2">#</th>
                    <th className="p-2">SKU / Item</th>
                    <th className="p-2 text-right">Qty PO</th>
                    <th className="p-2 text-right">Diterima (Base)</th>
                    <th className="p-2 text-right">Ditagih (Qty)</th>
                    <th className="p-2 text-right">Harga Beli</th>
                    <th className="p-2 text-right">Disc%</th>
                    <th className="p-2 text-right">Subtotal</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {detailPo.lines.map((l) => (
                    <tr key={l.id}>
                      <td className="p-2">{l.line_no}</td>
                      <td className="p-2">
                        <span className="font-mono font-semibold">{l.sku}</span> — {l.item_name}
                      </td>
                      <td className="p-2 text-right font-mono">
                        {formatQty(l.qty)} {l.uom_code}
                      </td>
                      <td className="p-2 text-right font-mono">
                        {formatQty(l.qty_received_base)} / {formatQty(l.base_qty)}
                      </td>
                      <td className="p-2 text-right font-mono">{formatQty(l.qty_billed)}</td>
                      <td className="p-2 text-right font-mono">{formatMoney(l.unit_price)}</td>
                      <td className="p-2 text-right font-mono">{l.disc_pct}%</td>
                      <td className="p-2 text-right font-mono font-semibold">{formatMoney(l.line_total)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {subTab === 'landed-cost' && (
        <form
          onSubmit={handlePostLandedCost}
          className="rounded-xl border border-slate-200 bg-white p-6 space-y-4 max-w-2xl"
        >
          <div>
            <h4 className="text-sm font-bold text-slate-900">
              Alokasi Biaya Tambahan (Ongkir / Bea Masuk / Asuransi)
            </h4>
            <p className="text-xs text-slate-500 mt-0.5">
              Dieksekusi atomik oleh Rust Engine sebagai 100% Append-Only SLE Adjustment + Auto COGS Repost + Jurnal GL.
            </p>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Tanggal Posting *</label>
              <input
                type="date"
                required
                value={lcvDate}
                onChange={(e) => setLcvDate(e.target.value)}
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Metode Alokasi</label>
              <select
                value={lcvMethod}
                onChange={(e) => setLcvMethod(e.target.value as 'BY_VALUE' | 'BY_QTY')}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
              >
                <option value="BY_VALUE">BY_VALUE (Proporsional Nilai)</option>
                <option value="BY_QTY">BY_QTY (Proporsional Kuantitas)</option>
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Total Biaya Tambahan (IDR) *</label>
              <input
                type="number"
                required
                min={1}
                step="any"
                value={lcvCost}
                onChange={(e) => setLcvCost(e.target.value)}
                placeholder="1500000"
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
              />
            </div>
          </div>

          <div className="space-y-2">
            <label className="block text-xs font-semibold text-slate-700">
              Pilih Goods Receipt (POSTED) Tujuan Alokasi:
            </label>
            <div className="max-h-56 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
              {postedReceipts.map((gr) => {
                const checked = lcvReceiptIds.includes(gr.id);
                return (
                  <label
                    key={gr.id}
                    className="flex items-center justify-between px-3 py-2 text-xs hover:bg-slate-50 cursor-pointer"
                  >
                    <span className="flex items-center gap-2">
                      <input
                        type="checkbox"
                        checked={checked}
                        onChange={(e) =>
                          setLcvReceiptIds((prev) =>
                            e.target.checked ? [...prev, gr.id] : prev.filter((id) => id !== gr.id),
                          )
                        }
                      />
                      <span className="font-mono font-semibold">{gr.doc_no}</span>
                      <span className="text-slate-400">({gr.posting_date})</span>
                    </span>
                    <StatusBadge status={gr.status} />
                  </label>
                );
              })}
              {postedReceipts.length === 0 && (
                <div className="p-4 text-center text-xs text-slate-400">
                  Belum ada Goods Receipt berstatus POSTED.
                </div>
              )}
            </div>
          </div>

          <button
            type="submit"
            disabled={busyId === 'lcv'}
            className="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
          >
            {busyId === 'lcv' ? 'Memposting via Rust...' : 'Buat & Post Landed Cost Voucher'}
          </button>
        </form>
      )}
    </div>
  );
}
