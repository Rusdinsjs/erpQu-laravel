import { useEffect, useState } from 'react';
import { Barcode, CloudUpload, Printer, Trash2, Wifi, WifiOff } from 'lucide-react';

interface CartItem {
  item_id: string;
  sku: string;
  item_name: string;
  uom_id: string;
  uom_code: string;
  conversion_factor: number;
  qty: number;
  unit_price: number;
}

interface QueuedReceipt {
  shift_id: string;
  client_offline_uuid: string;
  receipt_no: string;
  customer_id: null;
  sold_at: string;
  subtotal: number;
  discount_total: number;
  tax_total: number;
  grand_total: number;
  payments_json: Array<{ method: string; amount: number }>;
  lines: Array<{
    line_no: number;
    item_id: string;
    uom_id: string;
    conversion_factor: number;
    qty: number;
    unit_price: number;
    discount_amount: number;
    tax_amount: number;
    line_total: number;
  }>;
}

const DEMO_TENANT_ID = '0193a200-0000-7000-8000-000000000100';

export default function App() {
  const [token, setToken] = useState<string | null>(() => localStorage.getItem('erpqu_pos_jwt'));
  const [shiftId, setShiftId] = useState<string | null>(() => localStorage.getItem('erpqu_pos_shift'));
  const [warehouseId, setWarehouseId] = useState<string | null>(() => localStorage.getItem('erpqu_pos_wh'));

  const [offlineMode, setOfflineMode] = useState(false);
  const [barcodeInput, setBarcodeInput] = useState('');
  const [cart, setCart] = useState<CartItem[]>([]);
  const [paymentMethod, setPaymentMethod] = useState<'CASH' | 'QRIS' | 'EDC_DEBIT'>('CASH');
  const [cashTendered, setCashTendered] = useState('');
  const [statusMsg, setStatusMsg] = useState<string | null>(null);

  const [offlineQueue, setOfflineQueue] = useState<QueuedReceipt[]>(() => {
    try {
      return JSON.parse(localStorage.getItem('erpqu_pos_outbox') || '[]') as QueuedReceipt[];
    } catch {
      return [];
    }
  });

  useEffect(() => {
    localStorage.setItem('erpqu_pos_outbox', JSON.stringify(offlineQueue));
  }, [offlineQueue]);

  async function api<T>(path: string, jwt: string | null, init: RequestInit = {}): Promise<T> {
    const res = await fetch(path, {
      ...init,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(jwt ? { Authorization: `Bearer ${jwt}` } : {}),
      },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data?.message || data?.error || `HTTP ${res.status}`);
    return data as T;
  }

  async function quickStartDemoCashier() {
    setStatusMsg(null);
    try {
      const login = await api<{ access_token: string }>('/api/v1/auth/login', null, {
        method: 'POST',
        body: JSON.stringify({
          tenant_id: DEMO_TENANT_ID,
          email: 'admin@erpqu.id',
          password: 'password',
        }),
      });
      const jwt = login.access_token;
      localStorage.setItem('erpqu_pos_jwt', jwt);
      setToken(jwt);

      // Find warehouse & ensure POS Terminal + Open Shift exist
      const whRes = await api<{ data: Array<{ id: string }> }>('/api/v1/inventory/warehouses', jwt).catch(() => ({
        data: [],
      }));
      const wh = whRes.data[0]?.id ?? null;
      if (wh) {
        localStorage.setItem('erpqu_pos_wh', wh);
        setWarehouseId(wh);
      }

      const terms = await api<{ data: Array<{ id: string }> }>('/api/v1/pos/terminals', jwt);
      let termId = terms.data[0]?.id;
      if (!termId) {
        const created = await api<{ data: { id: string } }>('/api/v1/pos/terminals', jwt, {
          method: 'POST',
          body: JSON.stringify({
            code: 'KASIR-01',
            name: 'Kasir Utama Depan',
            default_warehouse_id: wh,
          }),
        });
        termId = created.data.id;
      }

      const shift = await api<{ data: { id: string } }>('/api/v1/pos/shifts/open', jwt, {
        method: 'POST',
        body: JSON.stringify({ terminal_id: termId, opening_cash: 500000 }),
      });
      localStorage.setItem('erpqu_pos_shift', shift.data.id);
      setShiftId(shift.data.id);
      setStatusMsg('Shift Kasir Aktif! Coba scan barcode: 8998866200011 (PCS) atau 8998866200040 (CTN=40).');
    } catch (err) {
      setStatusMsg(err instanceof Error ? err.message : 'Gagal membuka shift kasir');
    }
  }

  async function handleScanBarcode(codeToScan?: string) {
    const code = (codeToScan ?? barcodeInput).trim();
    if (!code || !token) return;
    setBarcodeInput('');
    setStatusMsg(null);

    try {
      // Cache barcode catalog locally for offline fallback!
      let item: {
        item_id: string;
        sku: string;
        item_name: string;
        uom_id: string;
        uom_code: string;
        conversion_factor: string;
        base_selling_price: string;
      } | null = null;

      if (!offlineMode) {
        const res = await api<{ data: NonNullable<typeof item> }>(
          `/api/v1/master/items/barcode/${encodeURIComponent(code)}`,
          token,
        );
        item = res.data;
        localStorage.setItem(`barcode_cache_${code}`, JSON.stringify(item));
      } else {
        const cached = localStorage.getItem(`barcode_cache_${code}`);
        if (cached) item = JSON.parse(cached);
      }

      if (!item) {
        setStatusMsg(`Barcode '${code}' tidak ditemukan (atau belum ter-cache untuk mode offline).`);
        return;
      }

      const factor = Number(item.conversion_factor);
      const unitPrice = Number(item.base_selling_price) * factor;

      setCart((prev) => {
        const idx = prev.findIndex((c) => c.item_id === item!.item_id && c.uom_id === item!.uom_id);
        if (idx >= 0) {
          const copy = [...prev];
          copy[idx] = { ...copy[idx], qty: copy[idx].qty + 1 };
          return copy;
        }
        return [
          ...prev,
          {
            item_id: item!.item_id,
            sku: item!.sku,
            item_name: item!.item_name,
            uom_id: item!.uom_id,
            uom_code: item!.uom_code,
            conversion_factor: factor,
            qty: 1,
            unit_price: unitPrice,
          },
        ];
      });
    } catch (err) {
      setStatusMsg(err instanceof Error ? err.message : 'Barcode tidak ditemukan');
    }
  }

  const grandTotal = cart.reduce((acc, c) => acc + c.qty * c.unit_price, 0);
  const dpp = Math.round(grandTotal / 1.11);
  const ppn = grandTotal - dpp;
  const tendered = paymentMethod === 'CASH' ? Number(cashTendered || grandTotal) : grandTotal;
  const changeDue = Math.max(tendered - grandTotal, 0);

  async function handleCheckout() {
    if (!shiftId || cart.length === 0) return;

    const receipt: QueuedReceipt = {
      shift_id: shiftId,
      client_offline_uuid: crypto.randomUUID(),
      receipt_no: `POS/${Date.now().toString().slice(-6)}`,
      customer_id: null,
      sold_at: new Date().toISOString(),
      subtotal: dpp,
      discount_total: 0,
      tax_total: ppn,
      grand_total: grandTotal,
      payments_json: [{ method: paymentMethod, amount: grandTotal }],
      lines: cart.map((c, idx) => {
        const lineGross = c.qty * c.unit_price;
        const lineDpp = Math.round(lineGross / 1.11);
        return {
          line_no: idx + 1,
          item_id: c.item_id,
          uom_id: c.uom_id,
          conversion_factor: c.conversion_factor,
          qty: c.qty,
          unit_price: c.unit_price,
          discount_amount: 0,
          tax_amount: lineGross - lineDpp,
          line_total: lineGross,
        };
      }),
    };

    const nextQueue = [...offlineQueue, receipt];
    setOfflineQueue(nextQueue);
    setCart([]);
    setCashTendered('');

    if (offlineMode) {
      setStatusMsg(
        `Transaksi ${receipt.receipt_no} disimpan di Antrean Offline (${nextQueue.length} struk menunggu sinkronisasi)!`,
      );
      return;
    }

    await syncQueuedReceipts(nextQueue);
  }

  async function syncQueuedReceipts(queueToSync = offlineQueue) {
    if (!token || queueToSync.length === 0) return;
    try {
      const res = await api<{ accepted_count: number }>('/api/v1/pos/sync-offline-batch', token, {
        method: 'POST',
        body: JSON.stringify({
          warehouse_id: warehouseId,
          receipts: queueToSync,
        }),
      });
      setOfflineQueue([]);
      setStatusMsg(`Sinkronisasi ke Rust POS Gateway berhasil (${res.accepted_count} struk idempotent tersimpan & stok terpotong)!`);
    } catch (err) {
      setStatusMsg(
        `Internet/Gateway belum terjangkau (${err instanceof Error ? err.message : 'offline'}) — ${queueToSync.length} struk aman di antrean lokal!`,
      );
    }
  }

  async function previewThermalReceipt() {
    if (!token || cart.length === 0) return;
    const res = await fetch('/api/v1/studio/print-preview', {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${token}`,
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        doctype: 'pos.receipt',
        context: {
          company: { legal_name: 'PT Nusantara Distribusi & Retail' },
          branch: { name: 'Toko Utama Jakarta' },
          doc: { receipt_no: 'PREVIEW-STRUK', grand_total: grandTotal },
          lines: cart.map((c) => ({
            item_name: c.item_name,
            qty: c.qty,
            uom_code: c.uom_code,
            unit_price: c.unit_price,
            line_total: c.qty * c.unit_price,
          })),
        },
      }),
    });
    const html = await res.text();
    const win = window.open('', '_blank', 'width=380,height=600');
    if (win) {
      win.document.write(html);
      win.document.close();
    }
  }

  if (!token || !shiftId) {
    return (
      <div className="min-h-screen flex items-center justify-center p-6">
        <div className="max-w-md w-full rounded-2xl bg-slate-900 border border-slate-800 p-8 text-center">
          <h1 className="text-2xl font-bold text-white">ErpQu Retail POS</h1>
          <p className="text-sm text-slate-400 mt-2">
            Kasir Offline-First Multi-UoM • Sinkronisasi Idempotent ke Rust POS Gateway
          </p>
          {statusMsg && <div className="mt-4 text-xs text-red-400">{statusMsg}</div>}
          <button
            onClick={() => void quickStartDemoCashier()}
            className="mt-6 w-full rounded-xl bg-emerald-600 px-4 py-3 font-bold text-white hover:bg-emerald-500 cursor-pointer"
          >
            Buka Sesi Shift Kasir Demo (Modal Rp 500.000)
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen flex flex-col">
      <header className="bg-slate-900 border-b border-slate-800 px-6 py-3 flex items-center justify-between">
        <div>
          <span className="font-bold text-lg text-white">ErpQu POS Terminal</span>
          <span className="ml-3 text-xs font-mono text-slate-400">Shift: {shiftId.slice(0, 8)}</span>
        </div>

        <div className="flex items-center gap-3">
          {offlineQueue.length > 0 && (
            <button
              onClick={() => void syncQueuedReceipts()}
              className="inline-flex items-center gap-1.5 rounded-lg bg-amber-500/20 border border-amber-500 px-3 py-1.5 text-xs font-semibold text-amber-300 cursor-pointer"
            >
              <CloudUpload className="w-4 h-4" /> Sync {offlineQueue.length} Struk Tertunda
            </button>
          )}

          <button
            onClick={() => setOfflineMode((v) => !v)}
            className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold cursor-pointer ${
              offlineMode ? 'bg-rose-600 text-white' : 'bg-emerald-600 text-white'
            }`}
          >
            {offlineMode ? <WifiOff className="w-4 h-4" /> : <Wifi className="w-4 h-4" />}
            {offlineMode ? 'MODE OFFLINE (Simulasi Putus Internet)' : 'ONLINE SYNC'}
          </button>
        </div>
      </header>

      {statusMsg && (
        <div className="bg-indigo-950 border-b border-indigo-800 px-6 py-2.5 text-xs text-indigo-200">
          {statusMsg}
        </div>
      )}

      <div className="flex-1 grid grid-cols-1 lg:grid-cols-3 gap-6 p-6">
        {/* Left: Barcode Scanner & Cart */}
        <div className="lg:col-span-2 flex flex-col gap-4">
          <div className="rounded-xl bg-slate-900 border border-slate-800 p-4">
            <form
              onSubmit={(e) => {
                e.preventDefault();
                void handleScanBarcode();
              }}
              className="flex gap-2"
            >
              <div className="relative flex-1">
                <Barcode className="w-5 h-5 text-slate-400 absolute left-3 top-2.5" />
                <input
                  value={barcodeInput}
                  onChange={(e) => setBarcodeInput(e.target.value)}
                  placeholder="Scan Barcode Eceran (PCS) atau Karton (CTN)..."
                  className="w-full rounded-lg bg-slate-950 border border-slate-700 pl-10 pr-4 py-2 text-sm text-white"
                  autoFocus
                />
              </div>
              <button
                type="submit"
                className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 cursor-pointer"
              >
                Tambah
              </button>
            </form>

            <div className="mt-3 flex flex-wrap gap-2 text-xs">
              <span className="text-slate-400 self-center">Tombol Cepat Demo:</span>
              <button
                onClick={() => void handleScanBarcode('8998866200011')}
                className="rounded bg-slate-800 px-2.5 py-1 hover:bg-slate-700 cursor-pointer"
              >
                + Indomie (1 PCS)
              </button>
              <button
                onClick={() => void handleScanBarcode('8998866200040')}
                className="rounded bg-slate-800 px-2.5 py-1 hover:bg-slate-700 cursor-pointer"
              >
                + Indomie (1 CTN = 40 PCS)
              </button>
              <button
                onClick={() => void handleScanBarcode('8998009010011')}
                className="rounded bg-slate-800 px-2.5 py-1 hover:bg-slate-700 cursor-pointer"
              >
                + Teh Kotak (1 PCS)
              </button>
              <button
                onClick={() => void handleScanBarcode('8998009010024')}
                className="rounded bg-slate-800 px-2.5 py-1 hover:bg-slate-700 cursor-pointer"
              >
                + Teh Kotak (1 CTN = 24 PCS)
              </button>
            </div>
          </div>

          <div className="flex-1 rounded-xl bg-slate-900 border border-slate-800 overflow-hidden">
            <table className="w-full text-sm">
              <thead className="bg-slate-800/60 text-left text-xs uppercase text-slate-400">
                <tr>
                  <th className="p-3">Item</th>
                  <th className="p-3">Satuan</th>
                  <th className="p-3 text-right">Qty</th>
                  <th className="p-3 text-right">Harga</th>
                  <th className="p-3 text-right">Subtotal</th>
                  <th className="p-3"></th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-800">
                {cart.map((item, idx) => (
                  <tr key={`${item.item_id}-${item.uom_id}`}>
                    <td className="p-3">
                      <div className="font-medium text-white">{item.item_name}</div>
                      <div className="text-xs font-mono text-slate-500">{item.sku}</div>
                    </td>
                    <td className="p-3 font-mono text-xs">
                      {item.uom_code} (×{item.conversion_factor})
                    </td>
                    <td className="p-3 text-right font-mono">{item.qty}</td>
                    <td className="p-3 text-right font-mono">
                      Rp {item.unit_price.toLocaleString('id-ID')}
                    </td>
                    <td className="p-3 text-right font-mono font-bold text-emerald-400">
                      Rp {(item.qty * item.unit_price).toLocaleString('id-ID')}
                    </td>
                    <td className="p-3 text-right">
                      <button
                        onClick={() => setCart((prev) => prev.filter((_, i) => i !== idx))}
                        className="text-slate-500 hover:text-rose-400 cursor-pointer"
                      >
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </td>
                  </tr>
                ))}
                {cart.length === 0 && (
                  <tr>
                    <td colSpan={6} className="p-10 text-center text-slate-500">
                      Keranjang kosong — scan barcode atau klik tombol cepat di atas.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>

        {/* Right: Multi-Tender Payment Summary */}
        <div className="rounded-xl bg-slate-900 border border-slate-800 p-6 flex flex-col justify-between">
          <div className="space-y-4">
            <h2 className="font-bold text-lg text-white">Pembayaran Multi-Tender</h2>

            <div className="grid grid-cols-3 gap-2">
              {(['CASH', 'QRIS', 'EDC_DEBIT'] as const).map((m) => (
                <button
                  key={m}
                  onClick={() => setPaymentMethod(m)}
                  className={`rounded-lg py-2 text-xs font-bold border cursor-pointer ${
                    paymentMethod === m
                      ? 'bg-indigo-600 border-indigo-400 text-white'
                      : 'bg-slate-950 border-slate-800 text-slate-400'
                  }`}
                >
                  {m}
                </button>
              ))}
            </div>

            {paymentMethod === 'CASH' && (
              <div>
                <label className="text-xs text-slate-400">Uang Tunai Diterima (Rp)</label>
                <input
                  type="number"
                  value={cashTendered}
                  onChange={(e) => setCashTendered(e.target.value)}
                  placeholder={String(grandTotal)}
                  className="mt-1 w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 font-mono text-white"
                />
              </div>
            )}

            <div className="border-t border-slate-800 pt-4 space-y-2 text-sm">
              <div className="flex justify-between text-slate-400">
                <span>DPP (Sebelum PPN)</span>
                <span className="font-mono">Rp {dpp.toLocaleString('id-ID')}</span>
              </div>
              <div className="flex justify-between text-slate-400">
                <span>PPN Inklusif (11%)</span>
                <span className="font-mono">Rp {ppn.toLocaleString('id-ID')}</span>
              </div>
              <div className="flex justify-between text-xl font-bold text-white pt-2 border-t border-slate-800">
                <span>TOTAL</span>
                <span className="font-mono text-emerald-400">
                  Rp {grandTotal.toLocaleString('id-ID')}
                </span>
              </div>
              {paymentMethod === 'CASH' && grandTotal > 0 && (
                <div className="flex justify-between text-sm text-amber-300">
                  <span>Kembalian</span>
                  <span className="font-mono">Rp {changeDue.toLocaleString('id-ID')}</span>
                </div>
              )}
            </div>
          </div>

          <div className="space-y-2 mt-6">
            <button
              onClick={() => void previewThermalReceipt()}
              disabled={cart.length === 0}
              className="w-full flex items-center justify-center gap-2 rounded-xl border border-slate-700 py-2.5 text-xs font-semibold text-slate-300 hover:bg-slate-800 disabled:opacity-40 cursor-pointer"
            >
              <Printer className="w-4 h-4" /> Preview Struk Thermal (HTML Engine)
            </button>
            <button
              onClick={() => void handleCheckout()}
              disabled={cart.length === 0}
              className="w-full rounded-xl bg-emerald-600 py-3.5 text-base font-bold text-white hover:bg-emerald-500 disabled:opacity-40 cursor-pointer"
            >
              BAYAR & CETAK STRUK
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
