import { useCallback, useEffect, useState } from 'react';
import { CheckCircle, Eye, FileText, Plus, Truck } from 'lucide-react';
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
  SalesOrderLineDetail,
  SalesOrderRow,
  WarehouseRow,
} from '../../types/erp';

interface Props {
  scope: ApiScope;
  bootstrap: BootstrapPayload | null;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

interface SoLineInput {
  item_id: string;
  uom_id: string;
  qty: string;
  unit_price: string;
  disc_1_pct: string;
  disc_2_pct: string;
  is_free_good: boolean;
}

export function SalesPage({ scope, bootstrap, onNotify }: Props) {
  const activeSet = new Set(bootstrap?.effective_modules_and_bridges ?? []);
  const hasSalesInvBridge = activeSet.has('bridge.sales_inventory');
  const hasSalesBillingBridge = activeSet.has('bridge.sales_invoicing');

  const [orders, setOrders] = useState<SalesOrderRow[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);

  const [customers, setCustomers] = useState<PartnerRow[]>([]);
  const [items, setItems] = useState<ItemRow[]>([]);
  const [warehouses, setWarehouses] = useState<WarehouseRow[]>([]);
  const [selectedWarehouseId, setSelectedWarehouseId] = useState('');

  const [showCreate, setShowCreate] = useState(false);
  const [customerId, setCustomerId] = useState('');
  const [orderDate, setOrderDate] = useState(todayIso());
  const [lines, setLines] = useState<SoLineInput[]>([
    { item_id: '', uom_id: '', qty: '1', unit_price: '', disc_1_pct: '0', disc_2_pct: '0', is_free_good: false },
  ]);
  const [customData, setCustomData] = useState<Record<string, unknown>>({});
  const [busyId, setBusyId] = useState<string | null>(null);
  const [detailOrder, setDetailOrder] = useState<{
    order: SalesOrderRow;
    lines: SalesOrderLineDetail[];
  } | null>(null);

  const loadOrders = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(page), per_page: '15' });
      if (search.trim()) qs.set('search', search.trim());
      if (statusFilter) qs.set('status', statusFilter);
      const res = await apiRequest<PaginatedResponse<SalesOrderRow>>(`/sales/orders?${qs}`, {}, scope);
      setOrders(res.data);
      setMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, page, search, statusFilter, onNotify]);

  const loadLookups = useCallback(async () => {
    try {
      const [custRes, itemRes] = await Promise.all([
        apiRequest<PaginatedResponse<PartnerRow>>('/master/partners?role=customer&per_page=100', {}, scope),
        apiRequest<PaginatedResponse<ItemRow>>('/master/items?per_page=200', {}, scope),
      ]);
      setCustomers(custRes.data);
      setItems(itemRes.data);
      if (!customerId && custRes.data[0]) setCustomerId(custRes.data[0].id);

      if (activeSet.has('inventory')) {
        const whRes = await apiRequest<{ data: WarehouseRow[] }>('/inventory/warehouses', {}, scope);
        setWarehouses(whRes.data);
        if (!selectedWarehouseId && whRes.data[0]) setSelectedWarehouseId(whRes.data[0].id);
      }
    } catch {
      // Optional lookups may fail under restricted RBAC roles
    }
  }, [scope, customerId, selectedWarehouseId, bootstrap]);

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
              unit_price: found ? String(Number(found.base_selling_price)) : l.unit_price,
            }
          : l,
      ),
    );
  }

  async function handleCreateOrder(e: React.FormEvent) {
    e.preventDefault();
    setBusyId('create');
    try {
      const payloadLines = lines.map((l) => ({
        item_id: l.item_id,
        uom_id: l.uom_id,
        qty: Number(l.qty),
        is_free_good: l.is_free_good,
        unit_price: l.unit_price !== '' ? Number(l.unit_price) : undefined,
        disc_1_pct: Number(l.disc_1_pct) || 0,
        disc_2_pct: Number(l.disc_2_pct) || 0,
      }));

      const res = await apiRequest<{ data: { order_no: string; grand_total: string } }>(
        '/sales/orders',
        {
          method: 'POST',
          body: JSON.stringify({
            customer_id: customerId,
            order_date: orderDate,
            custom_data: customData,
            lines: payloadLines,
          }),
        },
        scope,
      );
      onNotify(
        `Sales Order ${res.data.order_no} berhasil dibuat (${formatMoney(res.data.grand_total)}).`,
        'success',
      );
      setShowCreate(false);
      setCustomData({});
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleApprove(order: SalesOrderRow) {
    setBusyId(order.id);
    try {
      await apiRequest(
        `/sales/orders/${order.id}/approve`,
        {
          method: 'POST',
          body: JSON.stringify({ warehouse_id: selectedWarehouseId || undefined }),
        },
        scope,
      );
      onNotify(`SO ${order.order_no} berhasil di-APPROVE (SoD, Credit Limit & ATP terverifikasi).`, 'success');
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleCreateDelivery(order: SalesOrderRow) {
    if (!selectedWarehouseId) {
      onNotify('Pilih Gudang sumber terlebih dahulu di toolbar atas.', 'error');
      return;
    }
    setBusyId(`do-${order.id}`);
    try {
      const res = await apiRequest<{ data: { doc_no: string } }>(
        `/bridges/sales-inventory/orders/${order.id}/create-delivery`,
        {
          method: 'POST',
          body: JSON.stringify({
            warehouse_id: selectedWarehouseId,
            posting_date: todayIso(),
          }),
        },
        scope,
      );
      onNotify(`Delivery Order ${res.data.doc_no} dibuat dari SO ${order.order_no}. Buka menu Inventory untuk Post.`, 'success');
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function handleCreateInvoice(order: SalesOrderRow) {
    setBusyId(`inv-${order.id}`);
    try {
      const res = await apiRequest<{ data: { invoice_no: string } }>(
        `/bridges/sales-invoicing/orders/${order.id}/create-invoice`,
        {
          method: 'POST',
          body: JSON.stringify({
            invoice_date: todayIso(),
            due_date: addDaysIso(30),
          }),
        },
        scope,
      );
      onNotify(`AR Invoice ${res.data.invoice_no} dibuat dari SO ${order.order_no}. Buka menu Invoicing untuk Post.`, 'success');
      await loadOrders();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyId(null);
    }
  }

  async function inspectOrder(orderId: string) {
    try {
      const res = await apiRequest<{ data: { order: SalesOrderRow; lines: SalesOrderLineDetail[] } }>(
        `/sales/orders/${orderId}`,
        {},
        scope,
      );
      setDetailOrder(res.data);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-2 text-xs">
          {warehouses.length > 0 && (
            <label className="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-1.5">
              <span className="font-semibold text-slate-600">Gudang ATP / DO:</span>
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
        </div>

        <button
          type="button"
          onClick={() => setShowCreate((s) => !s)}
          className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
        >
          <Plus className="h-4 w-4" /> Buat Sales Order
        </button>
      </div>

      {showCreate && (
        <form
          onSubmit={handleCreateOrder}
          className="rounded-xl border border-indigo-200 bg-white p-5 space-y-4 shadow-xs"
        >
          <h4 className="text-sm font-bold text-slate-900">Sales Order Baru (Cascading Discount + Free Good)</h4>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Customer *</label>
              <select
                required
                value={customerId}
                onChange={(e) => setCustomerId(e.target.value)}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
              >
                <option value="">-- Pilih Customer --</option>
                {customers.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Tanggal Order *</label>
              <input
                type="date"
                required
                value={orderDate}
                onChange={(e) => setOrderDate(e.target.value)}
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
              />
            </div>
          </div>

          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold uppercase text-slate-500">Baris Barang</span>
              <button
                type="button"
                onClick={() =>
                  setLines((prev) => [
                    ...prev,
                    { item_id: '', uom_id: '', qty: '1', unit_price: '', disc_1_pct: '0', disc_2_pct: '0', is_free_good: false },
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
                    className="lg:col-span-1 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                  />
                  <input
                    type="number"
                    min={0}
                    step="any"
                    value={line.unit_price}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((row, j) => (j === idx ? { ...row, unit_price: e.target.value } : row)),
                      )
                    }
                    placeholder="Harga (auto)"
                    className="lg:col-span-2 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                  />
                  <input
                    type="number"
                    min={0}
                    max={100}
                    step="any"
                    value={line.disc_1_pct}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((row, j) => (j === idx ? { ...row, disc_1_pct: e.target.value } : row)),
                      )
                    }
                    placeholder="Disc1%"
                    title="Diskon Bertingkat 1 (%)"
                    className="lg:col-span-1 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                  />
                  <input
                    type="number"
                    min={0}
                    max={100}
                    step="any"
                    value={line.disc_2_pct}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((row, j) => (j === idx ? { ...row, disc_2_pct: e.target.value } : row)),
                      )
                    }
                    placeholder="Disc2%"
                    title="Diskon Bertingkat 2 (%)"
                    className="lg:col-span-1 rounded border border-slate-300 bg-white px-2 py-1.5 text-xs"
                  />
                  <label className="lg:col-span-1 flex items-center gap-1 text-[11px] font-medium">
                    <input
                      type="checkbox"
                      checked={line.is_free_good}
                      onChange={(e) =>
                        setLines((prev) =>
                          prev.map((row, j) => (j === idx ? { ...row, is_free_good: e.target.checked } : row)),
                        )
                      }
                    />
                    Bonus
                  </label>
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
            targetDoctype="sales.order"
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
              {busyId === 'create' ? 'Menyimpan...' : 'Simpan Sales Order'}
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
        searchPlaceholder="Cari nomor SO / customer..."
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
            <option value="CANCELLED">CANCELLED</option>
          </select>
        }
      />

      <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
            <tr>
              <th className="p-3.5">No. SO & Tanggal</th>
              <th className="p-3.5">Customer</th>
              <th className="p-3.5">Status</th>
              <th className="p-3.5">Fulfillment / Billing</th>
              <th className="p-3.5 text-right">Grand Total</th>
              <th className="p-3.5 text-right">Aksi Workflow & Auto-Bridge</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {orders.map((o) => (
              <tr key={o.id} className="hover:bg-slate-50/70">
                <td className="p-3.5">
                  <div className="font-mono font-semibold text-slate-900">{o.order_no}</div>
                  <div className="text-xs text-slate-400">{o.order_date}</div>
                </td>
                <td className="p-3.5 font-medium">{o.customer_name}</td>
                <td className="p-3.5">
                  <StatusBadge status={o.status} />
                </td>
                <td className="p-3.5 space-x-1">
                  <StatusBadge status={o.fulfillment_status} />
                  <StatusBadge status={o.billing_status} />
                </td>
                <td className="p-3.5 text-right font-mono font-semibold">
                  {formatMoney(o.grand_total, o.currency)}
                </td>
                <td className="p-3.5">
                  <div className="flex flex-wrap justify-end gap-1.5">
                    <button
                      type="button"
                      onClick={() => void inspectOrder(o.id)}
                      className="inline-flex items-center gap-1 rounded border border-slate-300 px-2 py-1 text-xs hover:bg-slate-100 cursor-pointer"
                    >
                      <Eye className="h-3.5 w-3.5" /> Detail
                    </button>
                    {(o.status === 'DRAFT' || o.status === 'PENDING_APPROVAL') && (
                      <button
                        type="button"
                        disabled={busyId === o.id}
                        onClick={() => void handleApprove(o)}
                        className="inline-flex items-center gap-1 rounded bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                      >
                        <CheckCircle className="h-3.5 w-3.5" /> Approve
                      </button>
                    )}
                    {o.status === 'APPROVED' && hasSalesInvBridge && o.fulfillment_status !== 'DELIVERED' && (
                      <button
                        type="button"
                        disabled={busyId === `do-${o.id}`}
                        onClick={() => void handleCreateDelivery(o)}
                        className="inline-flex items-center gap-1 rounded bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 cursor-pointer"
                      >
                        <Truck className="h-3.5 w-3.5" /> Buat DO
                      </button>
                    )}
                    {o.status === 'APPROVED' && hasSalesBillingBridge && o.billing_status !== 'BILLED' && (
                      <button
                        type="button"
                        disabled={busyId === `inv-${o.id}`}
                        onClick={() => void handleCreateInvoice(o)}
                        className="inline-flex items-center gap-1 rounded bg-sky-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-sky-700 disabled:opacity-50 cursor-pointer"
                      >
                        <FileText className="h-3.5 w-3.5" /> Buat Invoice
                      </button>
                    )}
                  </div>
                </td>
              </tr>
            ))}
            {orders.length === 0 && (
              <tr>
                <td colSpan={6} className="p-6 text-center text-slate-400">
                  Belum ada Sales Order tercatat.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>

      {detailOrder && (
        <div className="rounded-xl border border-slate-300 bg-white p-4 space-y-3">
          <div className="flex items-center justify-between">
            <h4 className="text-sm font-bold text-slate-900">
              Rincian Baris {detailOrder.order.order_no}
            </h4>
            <button
              type="button"
              onClick={() => setDetailOrder(null)}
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
                <th className="p-2 text-right">Qty</th>
                <th className="p-2 text-right">Terkirim (Base)</th>
                <th className="p-2 text-right">Harga</th>
                <th className="p-2 text-right">Disc 1 / 2</th>
                <th className="p-2 text-right">Subtotal</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {detailOrder.lines.map((l) => (
                <tr key={l.id}>
                  <td className="p-2">{l.line_no}</td>
                  <td className="p-2">
                    <span className="font-mono font-semibold">{l.sku}</span> — {l.item_name}
                    {l.is_free_good && (
                      <span className="ml-1.5 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-800">
                        FREE GOOD
                      </span>
                    )}
                  </td>
                  <td className="p-2 text-right font-mono">
                    {formatQty(l.qty)} {l.uom_code}
                  </td>
                  <td className="p-2 text-right font-mono">
                    {formatQty(l.qty_delivered_base)} / {formatQty(l.base_qty)}
                  </td>
                  <td className="p-2 text-right font-mono">{formatMoney(l.unit_price)}</td>
                  <td className="p-2 text-right font-mono">
                    {l.disc_1_pct}% / {l.disc_2_pct}%
                  </td>
                  <td className="p-2 text-right font-mono font-semibold">{formatMoney(l.line_total)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
