import { useCallback, useEffect, useState } from 'react';
import { Package, Plus, Users } from 'lucide-react';
import { DynamicCustomFields } from '../../components/DynamicCustomFields';
import { PaginationBar } from '../../components/PaginationBar';
import { apiRequest, formatError, formatMoney } from '../../lib/api';
import type {
  ApiScope,
  BootstrapPayload,
  ItemRow,
  PaginatedResponse,
  PaginationMeta,
  PartnerRow,
} from '../../types/erp';

interface Props {
  scope: ApiScope;
  bootstrap: BootstrapPayload | null;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

interface UomConvInput {
  uom_id: string;
  conversion_factor: string;
  barcode: string;
}

export function MasterPage({ scope, bootstrap, onNotify }: Props) {
  const [subTab, setSubTab] = useState<'partners' | 'items'>('partners');

  // Partners state
  const [partners, setPartners] = useState<PartnerRow[]>([]);
  const [partnerMeta, setPartnerMeta] = useState<PaginationMeta | null>(null);
  const [partnerSearch, setPartnerSearch] = useState('');
  const [partnerRole, setPartnerRole] = useState<'' | 'customer' | 'vendor'>('');
  const [partnerPage, setPartnerPage] = useState(1);
  const [showPartnerForm, setShowPartnerForm] = useState(false);
  const [pCode, setPCode] = useState('');
  const [pName, setPName] = useState('');
  const [pIsCust, setPIsCust] = useState(true);
  const [pIsVend, setPIsVend] = useState(false);
  const [pGroup, setPGroup] = useState('GENERAL');
  const [pNpwp, setPNpwp] = useState('');
  const [pTermDays, setPTermDays] = useState('30');
  const [pCreditLimit, setPCreditLimit] = useState('50000000');
  const [pCustom, setPCustom] = useState<Record<string, unknown>>({});

  // Items state
  const [items, setItems] = useState<ItemRow[]>([]);
  const [itemMeta, setItemMeta] = useState<PaginationMeta | null>(null);
  const [itemSearch, setItemSearch] = useState('');
  const [itemPage, setItemPage] = useState(1);
  const [showItemForm, setShowItemForm] = useState(false);
  const [iSku, setISku] = useState('');
  const [iName, setIName] = useState('');
  const [iType, setIType] = useState('STOCK');
  const [iCategoryId, setICategoryId] = useState('');
  const [iBaseUomId, setIBaseUomId] = useState('');
  const [iBaseBarcode, setIBaseBarcode] = useState('');
  const [iStdCost, setIStdCost] = useState('0');
  const [iSellPrice, setISellPrice] = useState('0');
  const [iTaxCode, setITaxCode] = useState('PPN_11');
  const [iConvs, setIConvs] = useState<UomConvInput[]>([]);
  const [iCustom, setICustom] = useState<Record<string, unknown>>({});

  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    if (!iCategoryId && bootstrap?.item_categories?.[0]) {
      setICategoryId(bootstrap.item_categories[0].id);
    }
    if (!iBaseUomId && bootstrap?.uoms?.[0]) {
      setIBaseUomId(bootstrap.uoms[0].id);
    }
  }, [bootstrap, iCategoryId, iBaseUomId]);

  const loadPartners = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(partnerPage), per_page: '20' });
      if (partnerSearch.trim()) qs.set('search', partnerSearch.trim());
      if (partnerRole) qs.set('role', partnerRole);
      const res = await apiRequest<PaginatedResponse<PartnerRow>>(`/master/partners?${qs}`, {}, scope);
      setPartners(res.data);
      setPartnerMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, partnerPage, partnerSearch, partnerRole, onNotify]);

  const loadItems = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(itemPage), per_page: '20' });
      if (itemSearch.trim()) qs.set('search', itemSearch.trim());
      const res = await apiRequest<PaginatedResponse<ItemRow>>(`/master/items?${qs}`, {}, scope);
      setItems(res.data);
      setItemMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, itemPage, itemSearch, onNotify]);

  useEffect(() => {
    if (subTab === 'partners') void loadPartners();
    else void loadItems();
  }, [subTab, loadPartners, loadItems]);

  async function handleCreatePartner(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    try {
      await apiRequest(
        '/master/partners',
        {
          method: 'POST',
          body: JSON.stringify({
            code: pCode.trim(),
            name: pName.trim(),
            is_customer: pIsCust,
            is_vendor: pIsVend,
            partner_group: pGroup.trim() || 'GENERAL',
            tax_id_npwp: pNpwp.trim() || null,
            payment_term_days: Number(pTermDays) || 0,
            credit_limit: Number(pCreditLimit) || 0,
            custom_data: pCustom,
          }),
        },
        scope,
      );
      onNotify(`Partner ${pCode} berhasil dibuat.`, 'success');
      setShowPartnerForm(false);
      setPCode('');
      setPName('');
      setPNpwp('');
      setPCustom({});
      await loadPartners();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setSubmitting(false);
    }
  }

  async function handleCreateItem(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    try {
      const validConvs = iConvs
        .filter((c) => c.uom_id && Number(c.conversion_factor) > 0)
        .map((c) => ({
          uom_id: c.uom_id,
          conversion_factor: Number(c.conversion_factor),
          barcode: c.barcode.trim() || null,
        }));

      await apiRequest(
        '/master/items',
        {
          method: 'POST',
          body: JSON.stringify({
            sku: iSku.trim(),
            name: iName.trim(),
            item_type: iType,
            category_id: iCategoryId,
            base_uom_id: iBaseUomId,
            base_barcode: iBaseBarcode.trim() || null,
            standard_cost: Number(iStdCost) || 0,
            base_selling_price: Number(iSellPrice) || 0,
            tax_group_code: iTaxCode,
            uom_conversions: validConvs,
            custom_data: iCustom,
          }),
        },
        scope,
      );
      onNotify(`Item SKU ${iSku} beserta konversi UoM berhasil disimpan.`, 'success');
      setShowItemForm(false);
      setISku('');
      setIName('');
      setIBaseBarcode('');
      setIConvs([]);
      setICustom({});
      await loadItems();
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="inline-flex rounded-lg border border-slate-200 bg-white p-1">
          <button
            type="button"
            onClick={() => setSubTab('partners')}
            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold cursor-pointer ${
              subTab === 'partners' ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-100'
            }`}
          >
            <Users className="h-3.5 w-3.5" /> Unified Business Partners
          </button>
          <button
            type="button"
            onClick={() => setSubTab('items')}
            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold cursor-pointer ${
              subTab === 'items' ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-100'
            }`}
          >
            <Package className="h-3.5 w-3.5" /> Multi-UoM Items & Barcode Catalog
          </button>
        </div>

        <button
          type="button"
          onClick={() =>
            subTab === 'partners'
              ? setShowPartnerForm((s) => !s)
              : setShowItemForm((s) => !s)
          }
          className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
        >
          <Plus className="h-4 w-4" />
          {subTab === 'partners' ? 'Tambah Partner' : 'Tambah Item SKU'}
        </button>
      </div>

      {subTab === 'partners' && (
        <div className="space-y-4">
          {showPartnerForm && (
            <form
              onSubmit={handleCreatePartner}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-4 shadow-xs"
            >
              <h4 className="text-sm font-bold text-slate-900">Buat Unified Business Partner</h4>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Kode *</label>
                  <input
                    required
                    value={pCode}
                    onChange={(e) => setPCode(e.target.value)}
                    placeholder="CUST-009"
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="block text-xs font-medium text-slate-700 mb-1">Nama Partner *</label>
                  <input
                    required
                    value={pName}
                    onChange={(e) => setPName(e.target.value)}
                    placeholder="PT Mitra Distribusi Nusantara"
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Grup / Segmen</label>
                  <input
                    value={pGroup}
                    onChange={(e) => setPGroup(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">NPWP</label>
                  <input
                    value={pNpwp}
                    onChange={(e) => setPNpwp(e.target.value)}
                    placeholder="01.234.567.8-901.000"
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                  />
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className="block text-xs font-medium text-slate-700 mb-1">TOP (Hari)</label>
                    <input
                      type="number"
                      min={0}
                      value={pTermDays}
                      onChange={(e) => setPTermDays(e.target.value)}
                      className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-medium text-slate-700 mb-1">Limit Kredit</label>
                    <input
                      type="number"
                      min={0}
                      value={pCreditLimit}
                      onChange={(e) => setPCreditLimit(e.target.value)}
                      className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm"
                    />
                  </div>
                </div>
              </div>

              <div className="flex items-center gap-6 text-xs font-medium text-slate-700">
                <label className="flex items-center gap-2">
                  <input type="checkbox" checked={pIsCust} onChange={(e) => setPIsCust(e.target.checked)} />
                  Customer (AR/Sales)
                </label>
                <label className="flex items-center gap-2">
                  <input type="checkbox" checked={pIsVend} onChange={(e) => setPIsVend(e.target.checked)} />
                  Vendor (AP/Procurement)
                </label>
              </div>

              <DynamicCustomFields
                targetDoctype="master.partner"
                definitions={bootstrap?.custom_fields ?? []}
                values={pCustom}
                onChange={setPCustom}
              />

              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowPartnerForm(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={submitting}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                >
                  {submitting ? 'Menyimpan...' : 'Simpan Partner'}
                </button>
              </div>
            </form>
          )}

          <PaginationBar
            search={partnerSearch}
            onSearchChange={(val) => {
              setPartnerSearch(val);
              setPartnerPage(1);
            }}
            searchPlaceholder="Cari kode / nama partner..."
            meta={partnerMeta}
            onPageChange={setPartnerPage}
            extraControls={
              <select
                value={partnerRole}
                onChange={(e) => {
                  setPartnerRole(e.target.value as '' | 'customer' | 'vendor');
                  setPartnerPage(1);
                }}
                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium"
              >
                <option value="">Semua Peran</option>
                <option value="customer">Customer Saja</option>
                <option value="vendor">Vendor Saja</option>
              </select>
            }
          />

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">Kode</th>
                  <th className="p-3.5">Nama Partner</th>
                  <th className="p-3.5">Peran</th>
                  <th className="p-3.5">Grup</th>
                  <th className="p-3.5 text-right">TOP</th>
                  <th className="p-3.5 text-right">Limit Kredit</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {partners.map((p) => (
                  <tr key={p.id} className="hover:bg-slate-50/70">
                    <td className="p-3.5 font-mono text-xs font-semibold">{p.code}</td>
                    <td className="p-3.5">
                      <div className="font-medium text-slate-900">{p.name}</div>
                      {p.tax_id_npwp && (
                        <div className="text-[11px] font-mono text-slate-400">NPWP: {p.tax_id_npwp}</div>
                      )}
                    </td>
                    <td className="p-3.5 text-xs space-x-1">
                      {p.is_customer && (
                        <span className="rounded-full bg-indigo-100 text-indigo-800 px-2 py-0.5 font-semibold">
                          Customer
                        </span>
                      )}
                      {p.is_vendor && (
                        <span className="rounded-full bg-amber-100 text-amber-800 px-2 py-0.5 font-semibold">
                          Vendor
                        </span>
                      )}
                    </td>
                    <td className="p-3.5 font-mono text-xs text-slate-600">{p.partner_group}</td>
                    <td className="p-3.5 text-right font-mono text-xs">{p.payment_term_days} hr</td>
                    <td className="p-3.5 text-right font-mono">{formatMoney(p.credit_limit)}</td>
                  </tr>
                ))}
                {partners.length === 0 && (
                  <tr>
                    <td colSpan={6} className="p-6 text-center text-slate-400">
                      Belum ada partner sesuai filter.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'items' && (
        <div className="space-y-4">
          {showItemForm && (
            <form
              onSubmit={handleCreateItem}
              className="rounded-xl border border-indigo-200 bg-white p-5 space-y-4 shadow-xs"
            >
              <h4 className="text-sm font-bold text-slate-900">Buat Item Master & Multi-UoM Barcodes</h4>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">SKU *</label>
                  <input
                    required
                    value={iSku}
                    onChange={(e) => setISku(e.target.value)}
                    placeholder="SKU-MINYAK-1L"
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="block text-xs font-medium text-slate-700 mb-1">Nama Item *</label>
                  <input
                    required
                    value={iName}
                    onChange={(e) => setIName(e.target.value)}
                    placeholder="Minyak Goreng Premium 1 Liter"
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Kategori *</label>
                  <select
                    required
                    value={iCategoryId}
                    onChange={(e) => setICategoryId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    {(bootstrap?.item_categories ?? []).map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Tipe Item</label>
                  <select
                    value={iType}
                    onChange={(e) => setIType(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    <option value="STOCK">STOCK</option>
                    <option value="SERVICE">SERVICE</option>
                    <option value="NON_STOCK_EXPENSE">NON_STOCK_EXPENSE</option>
                    <option value="BUNDLE">BUNDLE</option>
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Base UoM *</label>
                  <select
                    required
                    value={iBaseUomId}
                    onChange={(e) => setIBaseUomId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    {(bootstrap?.uoms ?? []).map((u) => (
                      <option key={u.id} value={u.id}>
                        {u.code} — {u.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Barcode Base UoM</label>
                  <input
                    value={iBaseBarcode}
                    onChange={(e) => setIBaseBarcode(e.target.value)}
                    placeholder="8991002003001"
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Standard Cost</label>
                  <input
                    type="number"
                    min={0}
                    value={iStdCost}
                    onChange={(e) => setIStdCost(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Harga Jual Dasar</label>
                  <input
                    type="number"
                    min={0}
                    value={iSellPrice}
                    onChange={(e) => setISellPrice(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700 mb-1">Grup Pajak</label>
                  <select
                    value={iTaxCode}
                    onChange={(e) => setITaxCode(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                  >
                    {(bootstrap?.tax_groups ?? []).map((t) => (
                      <option key={t.id} value={t.code}>
                        {t.code} ({t.rate_pct}%)
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div className="space-y-2 border-t border-slate-100 pt-3">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-bold uppercase text-slate-500">
                    Konversi Multi-UoM Tambahan (Karton / Pack)
                  </span>
                  <button
                    type="button"
                    onClick={() =>
                      setIConvs((prev) => [
                        ...prev,
                        { uom_id: bootstrap?.uoms?.[0]?.id ?? '', conversion_factor: '12', barcode: '' },
                      ])
                    }
                    className="text-xs font-semibold text-indigo-600 hover:underline cursor-pointer"
                  >
                    + Tambah Konversi UoM
                  </button>
                </div>
                {iConvs.map((c, idx) => (
                  <div key={idx} className="grid grid-cols-1 sm:grid-cols-4 gap-2 items-center">
                    <select
                      value={c.uom_id}
                      onChange={(e) =>
                        setIConvs((prev) =>
                          prev.map((row, j) => (j === idx ? { ...row, uom_id: e.target.value } : row)),
                        )
                      }
                      className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                    >
                      {(bootstrap?.uoms ?? []).map((u) => (
                        <option key={u.id} value={u.id}>
                          {u.code} ({u.name})
                        </option>
                      ))}
                    </select>
                    <input
                      type="number"
                      min={0.0001}
                      step="any"
                      value={c.conversion_factor}
                      onChange={(e) =>
                        setIConvs((prev) =>
                          prev.map((row, j) =>
                            j === idx ? { ...row, conversion_factor: e.target.value } : row,
                          ),
                        )
                      }
                      placeholder="Faktor (mis. 12)"
                      className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                    />
                    <input
                      value={c.barcode}
                      onChange={(e) =>
                        setIConvs((prev) =>
                          prev.map((row, j) => (j === idx ? { ...row, barcode: e.target.value } : row)),
                        )
                      }
                      placeholder="Barcode satuan ini"
                      className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-mono"
                    />
                    <button
                      type="button"
                      onClick={() => setIConvs((prev) => prev.filter((_, j) => j !== idx))}
                      className="text-xs text-rose-600 hover:underline text-left cursor-pointer"
                    >
                      Hapus
                    </button>
                  </div>
                ))}
              </div>

              <DynamicCustomFields
                targetDoctype="master.item"
                definitions={bootstrap?.custom_fields ?? []}
                values={iCustom}
                onChange={setICustom}
              />

              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setShowItemForm(false)}
                  className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={submitting}
                  className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                >
                  {submitting ? 'Menyimpan...' : 'Simpan Item'}
                </button>
              </div>
            </form>
          )}

          <PaginationBar
            search={itemSearch}
            onSearchChange={(val) => {
              setItemSearch(val);
              setItemPage(1);
            }}
            searchPlaceholder="Cari SKU / nama barang..."
            meta={itemMeta}
            onPageChange={setItemPage}
          />

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">SKU / Nama</th>
                  <th className="p-3.5">Kategori / Tipe</th>
                  <th className="p-3.5">Konversi Multi-UoM & Barcode</th>
                  <th className="p-3.5 text-right">Pajak</th>
                  <th className="p-3.5 text-right">Harga Jual</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {items.map((item) => (
                  <tr key={item.id} className="hover:bg-slate-50/70">
                    <td className="p-3.5">
                      <div className="font-medium text-slate-900">{item.name}</div>
                      <div className="text-xs font-mono text-slate-400">{item.sku}</div>
                    </td>
                    <td className="p-3.5 text-xs">
                      <div>{item.category_name}</div>
                      <div className="font-mono text-slate-400">{item.item_type}</div>
                    </td>
                    <td className="p-3.5">
                      <div className="flex flex-wrap gap-1.5">
                        {item.uom_conversions.map((c) => (
                          <span
                            key={`${item.id}-${c.uom_id}`}
                            className="inline-flex items-center gap-1 rounded bg-slate-100 px-2 py-0.5 text-[11px] font-mono text-slate-700"
                          >
                            1 {c.uom_code} = {c.conversion_factor} {item.base_uom_code}
                            {c.barcode ? ` • [${c.barcode}]` : ''}
                          </span>
                        ))}
                      </div>
                    </td>
                    <td className="p-3.5 text-right font-mono text-xs">
                      {item.tax_group_code} ({item.tax_rate_pct}%)
                    </td>
                    <td className="p-3.5 text-right font-mono font-semibold">
                      {formatMoney(item.base_selling_price)}
                    </td>
                  </tr>
                ))}
                {items.length === 0 && (
                  <tr>
                    <td colSpan={5} className="p-6 text-center text-slate-400">
                      Belum ada item tercatat.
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
