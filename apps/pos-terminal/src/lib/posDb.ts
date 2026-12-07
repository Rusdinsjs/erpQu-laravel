/**
 * Offline-First IndexedDB Persistence Engine for ErpQu Retail POS.
 *
 * Replaces 5MB synchronous localStorage with asynchronous IndexedDB:
 * - `catalog_barcodes`: Multi-UoM SKU/barcode/price/tax catalog for 100% offline scanning.
 * - `offline_receipts`: Race-safe persistent outbox keyed by `client_offline_uuid`.
 *   Only receipts explicitly confirmed (`ACCEPTED` / `DUPLICATE_IGNORED`) by the server are removed!
 */

const DB_NAME = 'erpqu_pos_idb_v1';
const DB_VERSION = 1;
const STORE_CATALOG = 'catalog_barcodes';
const STORE_OUTBOX = 'offline_receipts';

export interface CatalogBarcodeEntry {
  barcode: string;
  item_id: string;
  sku: string;
  item_name: string;
  uom_id: string;
  uom_code: string;
  conversion_factor: number;
  unit_price_minor: number;
  tax_group_code: string;
  tax_rate_pct: number;
}

export interface QueuedReceiptLine {
  line_no: number;
  item_id: string;
  uom_id: string;
  conversion_factor: string;
  qty: string;
  unit_price: string;
  discount_amount: string;
  tax_amount: string;
  line_total: string;
}

export interface QueuedReceipt {
  shift_id: string;
  client_offline_uuid: string;
  receipt_no: string;
  customer_id: null;
  sold_at: string;
  subtotal: string;
  discount_total: string;
  tax_total: string;
  grand_total: string;
  payments_json: Array<{ method: string; amount: string }>;
  is_refund: boolean;
  lines: QueuedReceiptLine[];
  sync_state: 'PENDING' | 'REJECTED';
  last_error?: string;
}

function openDb(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, DB_VERSION);
    req.onupgradeneeded = () => {
      const db = req.result;
      if (!db.objectStoreNames.contains(STORE_CATALOG)) {
        db.createObjectStore(STORE_CATALOG, { keyPath: 'barcode' });
      }
      if (!db.objectStoreNames.contains(STORE_OUTBOX)) {
        db.createObjectStore(STORE_OUTBOX, { keyPath: 'client_offline_uuid' });
      }
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error ?? new Error('Failed to open IndexedDB'));
  });
}

export async function putCatalogEntries(entries: CatalogBarcodeEntry[]): Promise<void> {
  if (entries.length === 0) return;
  const db = await openDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_CATALOG, 'readwrite');
    const store = tx.objectStore(STORE_CATALOG);
    for (const entry of entries) {
      store.put(entry);
    }
    tx.oncomplete = () => {
      db.close();
      resolve();
    };
    tx.onerror = () => {
      db.close();
      reject(tx.error ?? new Error('Failed saving catalog entries'));
    };
  });
}

export async function getCatalogByBarcode(barcode: string): Promise<CatalogBarcodeEntry | null> {
  const db = await openDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_CATALOG, 'readonly');
    const req = tx.objectStore(STORE_CATALOG).get(barcode.trim());
    req.onsuccess = () => {
      db.close();
      resolve((req.result as CatalogBarcodeEntry | undefined) ?? null);
    };
    req.onerror = () => {
      db.close();
      reject(req.error ?? new Error('Failed reading barcode from IndexedDB'));
    };
  });
}

export async function listCatalogEntries(): Promise<CatalogBarcodeEntry[]> {
  const db = await openDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_CATALOG, 'readonly');
    const req = tx.objectStore(STORE_CATALOG).getAll();
    req.onsuccess = () => {
      db.close();
      resolve((req.result as CatalogBarcodeEntry[]) ?? []);
    };
    req.onerror = () => {
      db.close();
      reject(req.error ?? new Error('Failed listing catalog'));
    };
  });
}

export async function enqueueReceipt(receipt: QueuedReceipt): Promise<void> {
  const db = await openDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_OUTBOX, 'readwrite');
    tx.objectStore(STORE_OUTBOX).put(receipt);
    tx.oncomplete = () => {
      db.close();
      resolve();
    };
    tx.onerror = () => {
      db.close();
      reject(tx.error ?? new Error('Failed enqueueing receipt'));
    };
  });
}

export async function listQueuedReceipts(): Promise<QueuedReceipt[]> {
  const db = await openDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_OUTBOX, 'readonly');
    const req = tx.objectStore(STORE_OUTBOX).getAll();
    req.onsuccess = () => {
      db.close();
      const rows = (req.result as QueuedReceipt[]) ?? [];
      rows.sort((a, b) => a.sold_at.localeCompare(b.sold_at));
      resolve(rows);
    };
    req.onerror = () => {
      db.close();
      reject(req.error ?? new Error('Failed listing offline receipts'));
    };
  });
}

/**
 * Race-Safe Outbox Reconciliation:
 * Deletes ONLY `confirmedUuids` (`ACCEPTED` or `DUPLICATE_IGNORED`) and marks `rejectedMap`
 * with their server error message — NEVER wipes newly queued receipts added mid-sync!
 */
export async function reconcileSyncedReceipts(
  confirmedUuids: string[],
  rejectedMap: Record<string, string>,
): Promise<QueuedReceipt[]> {
  const db = await openDb();
  await new Promise<void>((resolve, reject) => {
    const tx = db.transaction(STORE_OUTBOX, 'readwrite');
    const store = tx.objectStore(STORE_OUTBOX);

    for (const uuid of confirmedUuids) {
      store.delete(uuid);
    }

    for (const [uuid, errMsg] of Object.entries(rejectedMap)) {
      const getReq = store.get(uuid);
      getReq.onsuccess = () => {
        const existing = getReq.result as QueuedReceipt | undefined;
        if (existing) {
          store.put({
            ...existing,
            sync_state: 'REJECTED',
            last_error: errMsg,
          });
        }
      };
    }

    tx.oncomplete = () => {
      db.close();
      resolve();
    };
    tx.onerror = () => {
      db.close();
      reject(tx.error ?? new Error('Failed reconciling offline receipts'));
    };
  });

  return listQueuedReceipts();
}
