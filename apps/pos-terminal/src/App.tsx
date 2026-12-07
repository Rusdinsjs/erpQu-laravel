import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  AlertTriangle,
  Barcode,
  CheckCircle2,
  CloudUpload,
  Database,
  LogOut,
  Minus,
  Plus,
  Printer,
  RefreshCw,
  RotateCcw,
  Trash2,
  Wallet,
  Wifi,
  WifiOff,
} from 'lucide-react';
import {
  calculatePosLine,
  formatDecimal4,
  formatIdr,
  toMinorUnits,
} from './lib/money';
import {
  enqueueReceipt,
  getCatalogByBarcode,
  listCatalogEntries,
  listQueuedReceipts,
  putCatalogEntries,
  reconcileSyncedReceipts,
  type CatalogBarcodeEntry,
  type QueuedReceipt,
} from './lib/posDb';

interface CartItem {
  item_id: string;
  sku: string;
  item_name: string;
  uom_id: string;
  uom_code: string;
  conversion_factor: number;
  qty: number;
  unit_price_minor: number;
  discount_minor: number;
  tax_group_code: string;
  tax_rate_pct: number;
}

type TenderMethod = 'CASH' | 'QRIS' | 'EDC_DEBIT' | 'EDC_CREDIT';

interface TenderEntry {
  id: string;
  method: TenderMethod;
  amount_minor: number;
}

interface ShiftSummaryResponse {
  shift: {
    id: string;
    opening_cash: string;
    status: string;
    opened_at: string;
  };
  stats: {
    receipt_count: number;
    refund_count: number;
    net_sales: string;
    total_tax: string;
    gross_revenue: string;
    shortage_recon_count: number;
  };
}

interface SyncBatchResponse {
  accepted_count: number;
  rejected_count: number;
  results: Array<{
    client_offline_uuid: string;
    status: 'ACCEPTED' | 'DUPLICATE_IGNORED' | 'REJECTED';
    stock_sync_status: string;
    gl_posted: boolean;
    error?: string | null;
  }>;
}

interface SettleShiftResult {
  shift_id: string;
  status: string;
  expected_closing_cash: string;
  actual_closing_cash: string;
  cash_variance: string;
  tender_totals: Record<string, string>;
}

const SESSION_JWT_KEY = 'erpqu_pos_jwt';
const SESSION_SHIFT_KEY = 'erpqu_pos_shift';
const SESSION_WH_KEY = 'erpqu_pos_wh';
const SESSION_COMPANY_NAME_KEY = 'erpqu_pos_company_name';

export default function App() {
  const [token, setToken] = useState<string | null>(() => sessionStorage.getItem(SESSION_JWT_KEY));
  const [shiftId, setShiftId] = useState<string | null>(() => sessionStorage.getItem(SESSION_SHIFT_KEY));
  const [warehouseId, setWarehouseId] = useState<string | null>(() => sessionStorage.getItem(SESSION_WH_KEY));
  const [companyName, setCompanyName] = useState<string>(
    () => sessionStorage.getItem(SESSION_COMPANY_NAME_KEY) || 'ErpQu Retail Store',
  );

  // Login form (no hardcoded secrets in production builds)
  const [tenantIdInput, setTenantIdInput] = useState(
    import.meta.env.DEV ? (import.meta.env.VITE_DEMO_TENANT_ID ?? '0193a200-0000-7000-8000-000000000100') : '',
  );
  const [emailInput, setEmailInput] = useState(import.meta.env.DEV ? 'admin@erpqu.id' : '');
  const [passwordInput, setPasswordInput] = useState('');
  const [openingCashInput, setOpeningCashInput] = useState('500000');
  const [authBusy, setAuthBusy] = useState(false);

  // Offline / Network & IndexedDB state
  const [browserOnline, setBrowserOnline] = useState(() => navigator.onLine);
  const [manualOffline, setManualOffline] = useState(false);
  const isOffline = !browserOnline || manualOffline;

  const [catalog, setCatalog] = useState<CatalogBarcodeEntry[]>([]);
  const [offlineQueue, setOfflineQueue] = useState<QueuedReceipt[]>([]);
  const [syncing, setSyncing] = useState(false);
  const syncLockRef = useRef(false);

  // Cart & Multi-Tender state
  const [barcodeInput, setBarcodeInput] = useState('');
  const [cart, setCart] = useState<CartItem[]>([]);
  const [isRefundMode, setIsRefundMode] = useState(false);
  const [tenders, setTenders] = useState<TenderEntry[]>([]);
  const [activeTenderMethod, setActiveTenderMethod] = useState<TenderMethod>('CASH');
  const [tenderAmountInput, setTenderAmountInput] = useState('');

  // Shift Settlement Modal state
  const [showSettleModal, setShowSettleModal] = useState(false);
  const [shiftSummary, setShiftSummary] = useState<ShiftSummaryResponse | null>(null);
  const [actualClosingCashInput, setActualClosingCashInput] = useState('');
  const [settleNotes, setSettleNotes] = useState('');
  const [settledReceipt, setSettledReceipt] = useState<SettleShiftResult | null>(null);

  const [statusMsg, setStatusMsg] = useState<{ kind: 'info' | 'ok' | 'err'; text: string } | null>(null);

  const api = useCallback(async <T,>(path: string, jwt: string | null, init: RequestInit = {}): Promise<T> => {
    const res = await fetch(path, {
      ...init,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(jwt ? { Authorization: `Bearer ${jwt}` } : {}),
      },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(data?.message || data?.error || `HTTP ${res.status}`);
    }
    return data as T;
  }, []);

  // Load IndexedDB catalog & outbox on mount
  useEffect(() => {
    void Promise.all([listCatalogEntries(), listQueuedReceipts()]).then(([cat, q]) => {
      setCatalog(cat);
      setOfflineQueue(q);
    });
  }, []);

  // Track real browser connectivity
  useEffect(() => {
    const onOnline = () => setBrowserOnline(true);
    const onOffline = () => setBrowserOnline(false);
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    return () => {
      window.removeEventListener('online', onOnline);
      window.removeEventListener('offline', onOffline);
    };
  }, []);

  const syncCatalogToIndexedDb = useCallback(
    async (jwt: string) => {
      try {
        const res = await api<{
          data: Array<{
            id: string;
            sku: string;
            name: string;
            base_selling_price: string;
            tax_group_code: string;
            tax_rate_pct: string;
            uom_conversions: Array<{
              uom_id: string;
              uom_code: string;
              conversion_factor: string;
              barcode: string | null;
            }>;
          }>;
        }>('/api/v1/master/items?per_page=500', jwt);

        const entries: CatalogBarcodeEntry[] = [];
        for (const item of res.data) {
          const basePriceMinor = toMinorUnits(item.base_selling_price);
          const taxRatePct = Number(item.tax_rate_pct || 0);
          for (const conv of item.uom_conversions || []) {
            const factor = Number(conv.conversion_factor || 1);
            const code = (conv.barcode || `${item.sku}-${conv.uom_code}`).trim();
            entries.push({
              barcode: code,
              item_id: item.id,
              sku: item.sku,
              item_name: item.name,
              uom_id: conv.uom_id,
              uom_code: conv.uom_code,
              conversion_factor: factor,
              unit_price_minor: Math.round(basePriceMinor * factor),
              tax_group_code: item.tax_group_code,
              tax_rate_pct: taxRatePct,
            });
          }
        }
        await putCatalogEntries(entries);
        const all = await listCatalogEntries();
        setCatalog(all);
        return all.length;
      } catch {
        return 0;
      }
    },
    [api],
  );

  const syncQueuedReceipts = useCallback(async () => {
    if (!token || isOffline || syncLockRef.current) return;
    const pendingSnapshot = await listQueuedReceipts();
    if (pendingSnapshot.length === 0) return;

    syncLockRef.current = true;
    setSyncing(true);
    try {
      // Strip local UI fields before sending to Rust POS Gateway
      const payloadReceipts = pendingSnapshot.map((r) => ({
        shift_id: r.shift_id,
        client_offline_uuid: r.client_offline_uuid,
        receipt_no: r.receipt_no,
        customer_id: r.customer_id,
        sold_at: r.sold_at,
        subtotal: r.subtotal,
        discount_total: r.discount_total,
        tax_total: r.tax_total,
        grand_total: r.grand_total,
        payments_json: r.payments_json,
        is_refund: r.is_refund,
        lines: r.lines,
      }));

      const res = await api<SyncBatchResponse>('/api/v1/pos/sync-offline-batch', token, {
        method: 'POST',
        body: JSON.stringify({
          warehouse_id: warehouseId,
          receipts: payloadReceipts,
        }),
      });

      // RACE-SAFE RECONCILIATION: ONLY delete UUIDs explicitly confirmed by the server!
      const confirmedUuids: string[] = [];
      const rejectedMap: Record<string, string> = {};
      for (const item of res.results || []) {
        if (item.status === 'ACCEPTED' || item.status === 'DUPLICATE_IGNORED') {
          confirmedUuids.push(item.client_offline_uuid);
        } else {
          rejectedMap[item.client_offline_uuid] = item.error || 'Rejected by POS Gateway';
        }
      }

      const remaining = await reconcileSyncedReceipts(confirmedUuids, rejectedMap);
      setOfflineQueue(remaining);

      if (res.rejected_count > 0) {
        setStatusMsg({
          kind: 'err',
          text: `Sync parsial: ${res.accepted_count} diterima, ${res.rejected_count} ditolak (tetap aman di antrean IndexedDB).`,
        });
      } else {
        setStatusMsg({
          kind: 'ok',
          text: `Sinkronisasi selesai: ${confirmedUuids.length} struk tersimpan & COGS GL diposting atomik.`,
        });
      }
    } catch (err) {
      setStatusMsg({
        kind: 'info',
        text: `Gateway tidak terjangkau (${err instanceof Error ? err.message : 'offline'}) — ${pendingSnapshot.length} struk aman di IndexedDB.`,
      });
    } finally {
      syncLockRef.current = false;
      setSyncing(false);
    }
  }, [api, isOffline, token, warehouseId]);

  // Auto-sync when connectivity returns
  useEffect(() => {
    if (!isOffline && token && offlineQueue.some((r) => r.sync_state === 'PENDING')) {
      void syncQueuedReceipts();
    }
  }, [isOffline, token, offlineQueue, syncQueuedReceipts]);

  async function handleCashierLoginAndOpenShift(e: React.FormEvent) {
    e.preventDefault();
    setStatusMsg(null);
    setAuthBusy(true);
    try {
      const login = await api<{ access_token: string }>('/api/v1/auth/login', null, {
        method: 'POST',
        body: JSON.stringify({
          tenant_id: tenantIdInput.trim(),
          email: emailInput.trim(),
          password: passwordInput,
        }),
      });
      const jwt = login.access_token;
      sessionStorage.setItem(SESSION_JWT_KEY, jwt);
      setToken(jwt);

      const boot = await api<{ company?: { legal_name: string } }>('/api/v1/kernel/bootstrap', jwt).catch(() => ({
        company: undefined,
      }));
      if (boot.company?.legal_name) {
        sessionStorage.setItem(SESSION_COMPANY_NAME_KEY, boot.company.legal_name);
        setCompanyName(boot.company.legal_name);
      }

      const whRes = await api<{ data: Array<{ id: string }> }>('/api/v1/inventory/warehouses', jwt).catch(() => ({
        data: [],
      }));
      const wh = whRes.data[0]?.id ?? null;
      if (wh) {
        sessionStorage.setItem(SESSION_WH_KEY, wh);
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

      // Resume existing OPEN shift if one is already active on this terminal!
      const openShifts = await api<{ data: Array<{ id: string }> }>(
        `/api/v1/pos/shifts?status=OPEN&terminal_id=${encodeURIComponent(termId)}`,
        jwt,
      );

      let activeShiftId = openShifts.data[0]?.id;
      if (!activeShiftId) {
        const opened = await api<{ data: { id: string } }>('/api/v1/pos/shifts/open', jwt, {
          method: 'POST',
          body: JSON.stringify({
            terminal_id: termId,
            opening_cash: Number(openingCashInput || '0'),
          }),
        });
        activeShiftId = opened.data.id;
      }

      sessionStorage.setItem(SESSION_SHIFT_KEY, activeShiftId);
      setShiftId(activeShiftId);
      setSettledReceipt(null);

      const syncedSkus = await syncCatalogToIndexedDb(jwt);
      setStatusMsg({
        kind: 'ok',
        text: `Shift kasir aktif (${activeShiftId.slice(0, 8)}) — ${syncedSkus} barcode Multi-UoM tersinkron ke IndexedDB untuk mode offline!`,
      });
    } catch (err) {
      setStatusMsg({ kind: 'err', text: err instanceof Error ? err.message : 'Gagal login / buka shift kasir' });
    } finally {
      setAuthBusy(false);
    }
  }

  async function handleScanBarcode(codeToScan?: string) {
    const code = (codeToScan ?? barcodeInput).trim();
    if (!code || !token) return;
    setBarcodeInput('');
    setStatusMsg(null);

    try {
      // 1. Check IndexedDB first (instant offline-first lookup!)
      let entry = await getCatalogByBarcode(code);

      // 2. Fallback to live API when online and store into IndexedDB
      if (!entry && !isOffline) {
        const res = await api<{
          data: {
            item_id: string;
            sku: string;
            item_name: string;
            uom_id: string;
            uom_code: string;
            conversion_factor: string;
            base_selling_price: string;
            tax_group_code: string;
            tax_rate_pct?: string;
            barcode: string;
          };
        }>(`/api/v1/master/items/barcode/${encodeURIComponent(code)}`, token);

        const factor = Number(res.data.conversion_factor || 1);
        entry = {
          barcode: res.data.barcode || code,
          item_id: res.data.item_id,
          sku: res.data.sku,
          item_name: res.data.item_name,
          uom_id: res.data.uom_id,
          uom_code: res.data.uom_code,
          conversion_factor: factor,
          unit_price_minor: Math.round(toMinorUnits(res.data.base_selling_price) * factor),
          tax_group_code: res.data.tax_group_code || 'PPN_11',
          tax_rate_pct: Number(res.data.tax_rate_pct ?? 11),
        };
        await putCatalogEntries([entry]);
        setCatalog(await listCatalogEntries());
      }

      if (!entry) {
        setStatusMsg({
          kind: 'err',
          text: `Barcode '${code}' tidak ditemukan (pastikan katalog sudah tersinkron ke IndexedDB).`,
        });
        return;
      }

      addCatalogItemToCart(entry);
    } catch (err) {
      setStatusMsg({ kind: 'err', text: err instanceof Error ? err.message : 'Barcode tidak ditemukan' });
    }
  }

  function addCatalogItemToCart(entry: CatalogBarcodeEntry) {
    setCart((prev) => {
      const idx = prev.findIndex((c) => c.item_id === entry.item_id && c.uom_id === entry.uom_id);
      if (idx >= 0) {
        const copy = [...prev];
        copy[idx] = { ...copy[idx], qty: copy[idx].qty + 1 };
        return copy;
      }
      return [
        ...prev,
        {
          item_id: entry.item_id,
          sku: entry.sku,
          item_name: entry.item_name,
          uom_id: entry.uom_id,
          uom_code: entry.uom_code,
          conversion_factor: entry.conversion_factor,
          qty: 1,
          unit_price_minor: entry.unit_price_minor,
          discount_minor: 0,
          tax_group_code: entry.tax_group_code,
          tax_rate_pct: entry.tax_rate_pct,
        },
      ];
    });
  }

  // Exact fixed-point cart summary using per-item dynamic tax_rate_pct!
  const totals = useMemo(() => {
    let grossMinor = 0;
    let discountMinor = 0;
    let dppMinor = 0;
    let taxMinor = 0;
    let grandMinor = 0;

    const lineCalcs = cart.map((c) => {
      const calc = calculatePosLine(c.qty, c.unit_price_minor, c.discount_minor, c.tax_rate_pct);
      grossMinor += calc.grossMinor;
      discountMinor += calc.discountMinor;
      dppMinor += calc.dppMinor;
      taxMinor += calc.taxMinor;
      grandMinor += calc.lineTotalMinor;
      return calc;
    });

    return { grossMinor, discountMinor, dppMinor, taxMinor, grandMinor, lineCalcs };
  }, [cart]);

  const totalTenderedMinor = useMemo(
    () => tenders.reduce((acc, t) => acc + t.amount_minor, 0),
    [tenders],
  );
  const remainingDueMinor = Math.max(totals.grandMinor - totalTenderedMinor, 0);
  const changeDueMinor = Math.max(totalTenderedMinor - totals.grandMinor, 0);

  function addTenderSplit() {
    const rawVal = tenderAmountInput.trim() === '' ? remainingDueMinor : toMinorUnits(tenderAmountInput);
    if (rawVal <= 0) return;
    setTenders((prev) => [
      ...prev,
      { id: crypto.randomUUID(), method: activeTenderMethod, amount_minor: rawVal },
    ]);
    setTenderAmountInput('');
  }

  async function handleCheckout() {
    if (!shiftId || cart.length === 0) return;

    // Build final net tender allocation (supporting split payment & exact cash change deduction!)
    let effectiveTenders: Array<{ method: TenderMethod; amount_minor: number }> = tenders.map((t) => ({
      method: t.method,
      amount_minor: t.amount_minor,
    }));

    if (effectiveTenders.length === 0) {
      effectiveTenders = [{ method: activeTenderMethod, amount_minor: totals.grandMinor }];
    } else if (totalTenderedMinor < totals.grandMinor) {
      setStatusMsg({
        kind: 'err',
        text: `Pembayaran kurang ${formatIdr(remainingDueMinor)}. Tambahkan tender lagi atau kosongkan daftar split untuk bayar penuh.`,
      });
      return;
    }

    // Deduct cash change from CASH tender so stored tender sum == grand_total
    let changeToDeduct = Math.max(
      effectiveTenders.reduce((s, t) => s + t.amount_minor, 0) - totals.grandMinor,
      0,
    );
    const normalizedPayments: Array<{ method: string; amount: string }> = [];
    for (const t of effectiveTenders) {
      let netAmt = t.amount_minor;
      if (changeToDeduct > 0 && t.method === 'CASH') {
        const deduct = Math.min(netAmt, changeToDeduct);
        netAmt -= deduct;
        changeToDeduct -= deduct;
      }
      if (netAmt > 0) {
        normalizedPayments.push({ method: t.method, amount: formatDecimal4(netAmt) });
      }
    }

    const receipt: QueuedReceipt = {
      shift_id: shiftId,
      client_offline_uuid: crypto.randomUUID(),
      receipt_no: `${isRefundMode ? 'REF' : 'POS'}/${Date.now().toString().slice(-6)}`,
      customer_id: null,
      sold_at: new Date().toISOString(),
      subtotal: formatDecimal4(totals.dppMinor + totals.discountMinor),
      discount_total: formatDecimal4(totals.discountMinor),
      tax_total: formatDecimal4(totals.taxMinor),
      grand_total: formatDecimal4(totals.grandMinor),
      payments_json: normalizedPayments,
      is_refund: isRefundMode,
      lines: cart.map((c, idx) => {
        const lc = totals.lineCalcs[idx];
        return {
          line_no: idx + 1,
          item_id: c.item_id,
          uom_id: c.uom_id,
          conversion_factor: String(c.conversion_factor),
          qty: String(c.qty),
          unit_price: formatDecimal4(c.unit_price_minor),
          discount_amount: formatDecimal4(lc.discountMinor),
          tax_amount: formatDecimal4(lc.taxMinor),
          line_total: formatDecimal4(lc.lineTotalMinor),
        };
      }),
      sync_state: 'PENDING',
    };

    await enqueueReceipt(receipt);
    const updatedQueue = await listQueuedReceipts();
    setOfflineQueue(updatedQueue);
    setCart([]);
    setTenders([]);
    setTenderAmountInput('');
    setIsRefundMode(false);

    if (isOffline) {
      setStatusMsg({
        kind: 'info',
        text: `${receipt.receipt_no} tersimpan aman di IndexedDB (${updatedQueue.length} struk menunggu online).`,
      });
      return;
    }

    await syncQueuedReceipts();
  }

  async function openSettleShiftModal() {
    if (!token || !shiftId) return;
    if (offlineQueue.some((r) => r.sync_state === 'PENDING')) {
      await syncQueuedReceipts();
    }
    try {
      const res = await api<{ data: ShiftSummaryResponse }>(`/api/v1/pos/shifts/${shiftId}/summary`, token);
      setShiftSummary(res.data);
      setActualClosingCashInput(String(Math.round(Number(res.data.shift.opening_cash || 0))));
      setShowSettleModal(true);
    } catch (err) {
      setStatusMsg({ kind: 'err', text: err instanceof Error ? err.message : 'Gagal memuat ringkasan shift' });
    }
  }

  async function handleConfirmSettleShift(e: React.FormEvent) {
    e.preventDefault();
    if (!token || !shiftId) return;
    try {
      const res = await api<{ data: SettleShiftResult }>(`/api/v1/pos/shifts/${shiftId}/settle`, token, {
        method: 'POST',
        body: JSON.stringify({
          actual_closing_cash: Number(actualClosingCashInput || '0'),
          notes: settleNotes.trim() || null,
        }),
      });
      setSettledReceipt(res.data);
      setShowSettleModal(false);
      sessionStorage.removeItem(SESSION_SHIFT_KEY);
      setShiftId(null);
      setStatusMsg({
        kind: 'ok',
        text: `Shift berhasil di-SETTLE! Expected Cash: Rp ${Number(res.data.expected_closing_cash).toLocaleString('id-ID')}, Variance: Rp ${Number(res.data.cash_variance).toLocaleString('id-ID')}.`,
      });
    } catch (err) {
      setStatusMsg({ kind: 'err', text: err instanceof Error ? err.message : 'Gagal settle shift' });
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
          company: { legal_name: companyName },
          branch: { name: 'POS Store Terminal' },
          doc: {
            receipt_no: isRefundMode ? 'PREVIEW-REFUND' : 'PREVIEW-STRUK',
            grand_total: totals.grandMinor / 100,
          },
          lines: cart.map((c, idx) => ({
            item_name: c.item_name,
            qty: c.qty,
            uom_code: c.uom_code,
            unit_price: c.unit_price_minor / 100,
            line_total: totals.lineCalcs[idx].lineTotalMinor / 100,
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

  function handleLogout() {
    sessionStorage.removeItem(SESSION_JWT_KEY);
    sessionStorage.removeItem(SESSION_SHIFT_KEY);
    sessionStorage.removeItem(SESSION_WH_KEY);
    setToken(null);
    setShiftId(null);
    setCart([]);
    setTenders([]);
  }

  if (!token || !shiftId) {
    return (
      <div className="min-h-screen flex items-center justify-center p-6">
        <div className="max-w-md w-full rounded-2xl bg-slate-900 border border-slate-800 p-8 shadow-2xl">
          <div className="text-center mb-6">
            <span className="inline-block rounded-full bg-emerald-500/15 border border-emerald-500/40 px-3 py-1 text-xs font-semibold text-emerald-300">
              PWA Offline-First • IndexedDB + Rust POS Gateway
            </span>
            <h1 className="text-2xl font-bold text-white mt-3">ErpQu Retail POS</h1>
            <p className="text-xs text-slate-400 mt-1">
              Multi-UoM Barcode • Dynamic Tax • Multi-Tender Split • Perpetual COGS GL
            </p>
          </div>

          {settledReceipt && (
            <div className="mb-4 rounded-xl bg-emerald-950/60 border border-emerald-700 p-4 text-xs text-emerald-200 space-y-1">
              <div className="font-bold flex items-center gap-1.5 text-emerald-300">
                <CheckCircle2 className="w-4 h-4" /> Shift Terakhir Berhasil Disettle
              </div>
              <div>Expected Drawer Cash: Rp {Number(settledReceipt.expected_closing_cash).toLocaleString('id-ID')}</div>
              <div>Actual Drawer Cash: Rp {Number(settledReceipt.actual_closing_cash).toLocaleString('id-ID')}</div>
              <div>Cash Variance: Rp {Number(settledReceipt.cash_variance).toLocaleString('id-ID')}</div>
              {Object.keys(settledReceipt.tender_totals || {}).length > 0 && (
                <div className="pt-1 border-t border-emerald-800/70">
                  Breakdown Tender:{' '}
                  {Object.entries(settledReceipt.tender_totals)
                    .map(([k, v]) => `${k}: Rp ${Number(v).toLocaleString('id-ID')}`)
                    .join(' • ')}
                </div>
              )}
            </div>
          )}

          {statusMsg && (
            <div
              className={`mb-4 rounded-lg px-3 py-2 text-xs border ${
                statusMsg.kind === 'err'
                  ? 'bg-rose-950/60 border-rose-700 text-rose-200'
                  : 'bg-indigo-950/60 border-indigo-700 text-indigo-200'
              }`}
            >
              {statusMsg.text}
            </div>
          )}

          <form onSubmit={(e) => void handleCashierLoginAndOpenShift(e)} className="space-y-3">
            <div>
              <label className="text-xs text-slate-400">Tenant UUID</label>
              <input
                value={tenantIdInput}
                onChange={(e) => setTenantIdInput(e.target.value)}
                required
                placeholder="0193a200-..."
                className="mt-1 w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-xs font-mono text-white"
              />
            </div>
            <div>
              <label className="text-xs text-slate-400">Email Kasir / Admin</label>
              <input
                type="email"
                value={emailInput}
                onChange={(e) => setEmailInput(e.target.value)}
                required
                className="mt-1 w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm text-white"
              />
            </div>
            <div>
              <label className="text-xs text-slate-400">Password</label>
              <input
                type="password"
                value={passwordInput}
                onChange={(e) => setPasswordInput(e.target.value)}
                required
                placeholder="Masukkan password akun kasir"
                className="mt-1 w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm text-white"
              />
            </div>
            <div>
              <label className="text-xs text-slate-400">Modal Kas Awal Shift (Rp)</label>
              <input
                type="number"
                min={0}
                value={openingCashInput}
                onChange={(e) => setOpeningCashInput(e.target.value)}
                required
                className="mt-1 w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm font-mono text-white"
              />
            </div>
            <button
              type="submit"
              disabled={authBusy}
              className="mt-2 w-full rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white hover:bg-emerald-500 disabled:opacity-50 cursor-pointer"
            >
              {authBusy ? 'Membuka Shift...' : 'Masuk & Buka / Lanjutkan Shift Kasir'}
            </button>
          </form>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen flex flex-col">
      <header className="bg-slate-900 border-b border-slate-800 px-5 py-3 flex flex-wrap items-center justify-between gap-3">
        <div>
          <span className="font-bold text-base text-white">ErpQu POS Terminal</span>
          <span className="ml-2 text-xs text-slate-400">{companyName}</span>
          <span className="ml-3 rounded bg-slate-800 px-2 py-0.5 text-xs font-mono text-emerald-300">
            Shift {shiftId.slice(0, 8)}
          </span>
          <span className="ml-2 inline-flex items-center gap-1 text-xs text-slate-400">
            <Database className="w-3.5 h-3.5" /> {catalog.length} barcode lokal
          </span>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <button
            onClick={() =>
              void syncCatalogToIndexedDb(token).then((n) =>
                setStatusMsg({ kind: 'ok', text: `Katalog IndexedDB diperbarui (${n} barcode Multi-UoM).` }),
              )
            }
            disabled={isOffline}
            className="inline-flex items-center gap-1.5 rounded-lg bg-slate-800 border border-slate-700 px-2.5 py-1.5 text-xs text-slate-200 hover:bg-slate-700 disabled:opacity-40 cursor-pointer"
          >
            <RefreshCw className="w-3.5 h-3.5" /> Sync Katalog
          </button>

          {offlineQueue.length > 0 && (
            <button
              onClick={() => void syncQueuedReceipts()}
              disabled={isOffline || syncing}
              className="inline-flex items-center gap-1.5 rounded-lg bg-amber-500/20 border border-amber-500 px-3 py-1.5 text-xs font-semibold text-amber-300 disabled:opacity-50 cursor-pointer"
            >
              <CloudUpload className="w-4 h-4" />
              {syncing ? 'Menyinkronkan...' : `Sync ${offlineQueue.length} Struk`}
            </button>
          )}

          <button
            onClick={() => setManualOffline((v) => !v)}
            className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold cursor-pointer ${
              isOffline ? 'bg-rose-600 text-white' : 'bg-emerald-600 text-white'
            }`}
          >
            {isOffline ? <WifiOff className="w-4 h-4" /> : <Wifi className="w-4 h-4" />}
            {!browserOnline ? 'OFFLINE (No Network)' : manualOffline ? 'SIMULASI OFFLINE' : 'ONLINE SYNC'}
          </button>

          <button
            onClick={() => void openSettleShiftModal()}
            disabled={isOffline}
            className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-500 disabled:opacity-40 cursor-pointer"
          >
            <Wallet className="w-4 h-4" /> Tutup & Settle Shift
          </button>

          <button
            onClick={handleLogout}
            className="inline-flex items-center gap-1 rounded-lg bg-slate-800 px-2.5 py-1.5 text-xs text-slate-300 hover:bg-slate-700 cursor-pointer"
            title="Keluar Kasir"
          >
            <LogOut className="w-4 h-4" />
          </button>
        </div>
      </header>

      {statusMsg && (
        <div
          className={`px-5 py-2.5 text-xs border-b ${
            statusMsg.kind === 'err'
              ? 'bg-rose-950 border-rose-800 text-rose-200'
              : statusMsg.kind === 'ok'
                ? 'bg-emerald-950 border-emerald-800 text-emerald-200'
                : 'bg-indigo-950 border-indigo-800 text-indigo-200'
          }`}
        >
          {statusMsg.text}
        </div>
      )}

      <div className="flex-1 grid grid-cols-1 lg:grid-cols-3 gap-5 p-5">
        {/* Left: Barcode Scanner, Catalog Shortcuts, Cart & Rejected Queue Monitor */}
        <div className="lg:col-span-2 flex flex-col gap-4">
          <div className="rounded-xl bg-slate-900 border border-slate-800 p-4">
            <div className="flex flex-wrap gap-2 items-center">
              <form
                onSubmit={(e) => {
                  e.preventDefault();
                  void handleScanBarcode();
                }}
                className="flex gap-2 flex-1 min-w-[260px]"
              >
                <div className="relative flex-1">
                  <Barcode className="w-5 h-5 text-slate-400 absolute left-3 top-2.5" />
                  <input
                    value={barcodeInput}
                    onChange={(e) => setBarcodeInput(e.target.value)}
                    placeholder="Scan Barcode Eceran (PCS) / Karton (CTN) — 100% Offline-Ready..."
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

              <button
                type="button"
                onClick={() => setIsRefundMode((v) => !v)}
                className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-bold border cursor-pointer ${
                  isRefundMode
                    ? 'bg-rose-600/20 border-rose-500 text-rose-300'
                    : 'bg-slate-950 border-slate-700 text-slate-400 hover:text-white'
                }`}
              >
                <RotateCcw className="w-4 h-4" />
                {isRefundMode ? 'MODE REFUND AKTIF' : 'Mode Penjualan'}
              </button>
            </div>

            {catalog.length > 0 && (
              <div className="mt-3 flex flex-wrap gap-1.5 text-xs">
                <span className="text-slate-400 self-center mr-1">Katalog Lokal:</span>
                {catalog.slice(0, 8).map((entry) => (
                  <button
                    key={entry.barcode}
                    onClick={() => addCatalogItemToCart(entry)}
                    className="rounded bg-slate-800 px-2.5 py-1 hover:bg-slate-700 text-slate-200 cursor-pointer"
                  >
                    + {entry.item_name} ({entry.uom_code}
                    {entry.conversion_factor > 1 ? ` ×${entry.conversion_factor}` : ''})
                  </button>
                ))}
              </div>
            )}
          </div>

          <div className="flex-1 rounded-xl bg-slate-900 border border-slate-800 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-800/60 text-left text-xs uppercase text-slate-400">
                <tr>
                  <th className="p-3">Item & Pajak</th>
                  <th className="p-3">Satuan</th>
                  <th className="p-3 text-center">Qty</th>
                  <th className="p-3 text-right">Harga</th>
                  <th className="p-3 text-right">Diskon (Rp)</th>
                  <th className="p-3 text-right">Subtotal</th>
                  <th className="p-3"></th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-800">
                {cart.map((item, idx) => {
                  const lc = totals.lineCalcs[idx];
                  return (
                    <tr key={`${item.item_id}-${item.uom_id}`}>
                      <td className="p-3">
                        <div className="font-medium text-white">{item.item_name}</div>
                        <div className="text-[11px] font-mono text-slate-400">
                          {item.sku} • {item.tax_group_code} ({item.tax_rate_pct}%)
                        </div>
                      </td>
                      <td className="p-3 font-mono text-xs">
                        {item.uom_code} (×{item.conversion_factor})
                      </td>
                      <td className="p-3">
                        <div className="flex items-center justify-center gap-1">
                          <button
                            onClick={() =>
                              setCart((prev) =>
                                prev.map((c, i) => (i === idx ? { ...c, qty: Math.max(1, c.qty - 1) } : c)),
                              )
                            }
                            className="p-1 rounded bg-slate-800 hover:bg-slate-700 cursor-pointer"
                          >
                            <Minus className="w-3 h-3" />
                          </button>
                          <input
                            type="number"
                            min={1}
                            value={item.qty}
                            onChange={(e) => {
                              const next = Math.max(1, Number(e.target.value) || 1);
                              setCart((prev) => prev.map((c, i) => (i === idx ? { ...c, qty: next } : c)));
                            }}
                            className="w-12 rounded bg-slate-950 border border-slate-700 text-center font-mono text-xs py-1"
                          />
                          <button
                            onClick={() =>
                              setCart((prev) => prev.map((c, i) => (i === idx ? { ...c, qty: c.qty + 1 } : c)))
                            }
                            className="p-1 rounded bg-slate-800 hover:bg-slate-700 cursor-pointer"
                          >
                            <Plus className="w-3 h-3" />
                          </button>
                        </div>
                      </td>
                      <td className="p-3 text-right font-mono">{formatIdr(item.unit_price_minor)}</td>
                      <td className="p-3 text-right">
                        <input
                          type="number"
                          min={0}
                          value={Math.round(item.discount_minor / 100)}
                          onChange={(e) => {
                            const discMinor = toMinorUnits(Math.max(0, Number(e.target.value) || 0));
                            setCart((prev) =>
                              prev.map((c, i) => (i === idx ? { ...c, discount_minor: discMinor } : c)),
                            );
                          }}
                          className="w-24 rounded bg-slate-950 border border-slate-700 px-2 py-1 text-right font-mono text-xs"
                        />
                      </td>
                      <td className="p-3 text-right font-mono font-bold text-emerald-400">
                        {isRefundMode ? '-' : ''}
                        {formatIdr(lc.lineTotalMinor)}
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
                  );
                })}
                {cart.length === 0 && (
                  <tr>
                    <td colSpan={7} className="p-10 text-center text-slate-500">
                      Keranjang kosong — scan barcode atau pilih dari Katalog Lokal IndexedDB di atas.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>

          {/* Offline Outbox Inspector (shows pending & any server-rejected receipts safely!) */}
          {offlineQueue.length > 0 && (
            <div className="rounded-xl bg-slate-900 border border-amber-800/60 p-4 text-xs">
              <div className="font-bold text-amber-300 flex items-center gap-1.5 mb-2">
                <AlertTriangle className="w-4 h-4" /> Antrean IndexedDB ({offlineQueue.length} struk)
              </div>
              <div className="space-y-1 max-h-36 overflow-y-auto">
                {offlineQueue.map((r) => (
                  <div
                    key={r.client_offline_uuid}
                    className="flex items-center justify-between rounded bg-slate-950 px-2.5 py-1.5 border border-slate-800"
                  >
                    <span className="font-mono">
                      {r.receipt_no} {r.is_refund ? '(REFUND)' : ''} • Rp{' '}
                      {Number(r.grand_total).toLocaleString('id-ID')}
                    </span>
                    <span className={r.sync_state === 'REJECTED' ? 'text-rose-400' : 'text-amber-300'}>
                      {r.sync_state}
                      {r.last_error ? `: ${r.last_error}` : ''}
                    </span>
                  </div>
                ))}
              </div>
            </div>
          )}
        </div>

        {/* Right: Multi-Tender Split Payment Panel */}
        <div className="rounded-xl bg-slate-900 border border-slate-800 p-5 flex flex-col justify-between">
          <div className="space-y-4">
            <div className="flex items-center justify-between">
              <h2 className="font-bold text-base text-white">Pembayaran Multi-Tender</h2>
              {isRefundMode && (
                <span className="rounded bg-rose-600/20 border border-rose-500 px-2 py-0.5 text-[11px] font-bold text-rose-300">
                  REFUND
                </span>
              )}
            </div>

            <div className="grid grid-cols-2 gap-2">
              {(['CASH', 'QRIS', 'EDC_DEBIT', 'EDC_CREDIT'] as const).map((m) => (
                <button
                  key={m}
                  onClick={() => setActiveTenderMethod(m)}
                  className={`rounded-lg py-2 text-xs font-bold border cursor-pointer ${
                    activeTenderMethod === m
                      ? 'bg-indigo-600 border-indigo-400 text-white'
                      : 'bg-slate-950 border-slate-800 text-slate-400'
                  }`}
                >
                  {m}
                </button>
              ))}
            </div>

            <div className="flex gap-2">
              <input
                type="number"
                min={0}
                value={tenderAmountInput}
                onChange={(e) => setTenderAmountInput(e.target.value)}
                placeholder={`Nominal ${activeTenderMethod} (Rp ${Math.round(remainingDueMinor / 100)})`}
                className="flex-1 rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-xs font-mono text-white"
              />
              <button
                type="button"
                onClick={addTenderSplit}
                disabled={totals.grandMinor <= 0}
                className="rounded-lg bg-slate-800 border border-slate-700 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-700 disabled:opacity-40 cursor-pointer"
              >
                + Split
              </button>
            </div>

            {tenders.length > 0 && (
              <div className="space-y-1.5 rounded-lg bg-slate-950 border border-slate-800 p-2.5 text-xs">
                {tenders.map((t) => (
                  <div key={t.id} className="flex items-center justify-between">
                    <span className="font-mono text-indigo-300">{t.method}</span>
                    <div className="flex items-center gap-2">
                      <span className="font-mono">{formatIdr(t.amount_minor)}</span>
                      <button
                        onClick={() => setTenders((prev) => prev.filter((x) => x.id !== t.id))}
                        className="text-slate-500 hover:text-rose-400 cursor-pointer"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            )}

            <div className="border-t border-slate-800 pt-4 space-y-1.5 text-sm">
              <div className="flex justify-between text-slate-400">
                <span>DPP (Dinamis per Tax Group)</span>
                <span className="font-mono">{formatIdr(totals.dppMinor)}</span>
              </div>
              <div className="flex justify-between text-slate-400">
                <span>Diskon Baris</span>
                <span className="font-mono text-amber-300">-{formatIdr(totals.discountMinor)}</span>
              </div>
              <div className="flex justify-between text-slate-400">
                <span>PPN Inklusif</span>
                <span className="font-mono">{formatIdr(totals.taxMinor)}</span>
              </div>
              <div className="flex justify-between text-xl font-bold text-white pt-2 border-t border-slate-800">
                <span>{isRefundMode ? 'TOTAL REFUND' : 'TOTAL BAYAR'}</span>
                <span className={`font-mono ${isRefundMode ? 'text-rose-400' : 'text-emerald-400'}`}>
                  {formatIdr(totals.grandMinor)}
                </span>
              </div>
              {tenders.length > 0 && remainingDueMinor > 0 && (
                <div className="flex justify-between text-xs text-rose-300">
                  <span>Sisa Belum Dibayar</span>
                  <span className="font-mono">{formatIdr(remainingDueMinor)}</span>
                </div>
              )}
              {changeDueMinor > 0 && (
                <div className="flex justify-between text-sm text-amber-300">
                  <span>Kembalian Tunai</span>
                  <span className="font-mono">{formatIdr(changeDueMinor)}</span>
                </div>
              )}
            </div>
          </div>

          <div className="space-y-2 mt-6">
            <button
              onClick={() => void previewThermalReceipt()}
              disabled={cart.length === 0 || isOffline}
              className="w-full flex items-center justify-center gap-2 rounded-xl border border-slate-700 py-2.5 text-xs font-semibold text-slate-300 hover:bg-slate-800 disabled:opacity-40 cursor-pointer"
            >
              <Printer className="w-4 h-4" /> Preview Struk Thermal (Twig Sandbox)
            </button>
            <button
              onClick={() => void handleCheckout()}
              disabled={cart.length === 0}
              className={`w-full rounded-xl py-3.5 text-base font-bold text-white disabled:opacity-40 cursor-pointer ${
                isRefundMode ? 'bg-rose-600 hover:bg-rose-500' : 'bg-emerald-600 hover:bg-emerald-500'
              }`}
            >
              {isRefundMode ? 'SIMPAN REFUND STRUK' : 'BAYAR & SIMPAN STRUK'}
            </button>
          </div>
        </div>
      </div>

      {/* Close & Settle Shift Modal */}
      {showSettleModal && shiftSummary && (
        <div className="fixed inset-0 bg-black/70 flex items-center justify-center p-4 z-50">
          <div className="max-w-md w-full rounded-2xl bg-slate-900 border border-slate-700 p-6 space-y-4">
            <h3 className="text-lg font-bold text-white">Tutup & Settle Shift Kasir</h3>
            <div className="rounded-lg bg-slate-950 border border-slate-800 p-3 text-xs space-y-1 text-slate-300">
              <div>Modal Kas Awal: Rp {Number(shiftSummary.shift.opening_cash).toLocaleString('id-ID')}</div>
              <div>
                Jumlah Struk: {shiftSummary.stats.receipt_count} (Refund: {shiftSummary.stats.refund_count})
              </div>
              <div>Omzet Bersih Shift: Rp {Number(shiftSummary.stats.gross_revenue).toLocaleString('id-ID')}</div>
              <div className="text-slate-400 pt-1">
                *Expected cash drawer dihitung hanya dari Modal + Tender Tunai (QRIS/EDC dipisah ke jurnal bank masing-masing).
              </div>
            </div>

            <form onSubmit={(e) => void handleConfirmSettleShift(e)} className="space-y-3">
              <div>
                <label className="text-xs text-slate-400">Uang Tunai Fisik di Laci Kasir (Rp)</label>
                <input
                  type="number"
                  min={0}
                  required
                  value={actualClosingCashInput}
                  onChange={(e) => setActualClosingCashInput(e.target.value)}
                  className="mt-1 w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 font-mono text-white"
                />
              </div>
              <div>
                <label className="text-xs text-slate-400">Catatan Penutupan Shift</label>
                <input
                  value={settleNotes}
                  onChange={(e) => setSettleNotes(e.target.value)}
                  placeholder="Opsional (mis. selisih uang receh)"
                  className="mt-1 w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm text-white"
                />
              </div>
              <div className="flex gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowSettleModal(false)}
                  className="flex-1 rounded-lg border border-slate-700 py-2.5 text-xs font-semibold text-slate-300 hover:bg-slate-800 cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  className="flex-1 rounded-lg bg-emerald-600 py-2.5 text-xs font-bold text-white hover:bg-emerald-500 cursor-pointer"
                >
                  Konfirmasi Settle Shift
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
