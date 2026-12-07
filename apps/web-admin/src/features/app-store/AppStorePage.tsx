import { useState } from 'react';
import { CheckCircle2, Link2 } from 'lucide-react';
import { apiRequest, formatError } from '../../lib/api';
import type { ApiScope, BootstrapPayload, ModuleManifest } from '../../types/erp';

interface Props {
  scope: ApiScope;
  manifests: ModuleManifest[];
  bootstrap: BootstrapPayload | null;
  onRefreshBootstrap: () => Promise<void>;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

export function AppStorePage({
  scope,
  manifests,
  bootstrap,
  onRefreshBootstrap,
  onNotify,
}: Props) {
  const [busyModule, setBusyModule] = useState<string | null>(null);
  const [backfillFrom, setBackfillFrom] = useState('');
  const [backfillTo, setBackfillTo] = useState('');

  const activeSet = new Set(bootstrap?.effective_modules_and_bridges ?? []);
  const sellableModules = manifests.filter((m) => m.sellable);
  const autoBridges = manifests.filter((m) => m.kind === 'bridge');

  async function toggleModule(moduleCode: string, enable: boolean) {
    setBusyModule(moduleCode);
    try {
      const payload: Record<string, unknown> = {
        module_code: moduleCode,
        is_enabled: enable,
      };
      if (moduleCode === 'accounting' && enable && backfillFrom && backfillTo) {
        payload.backfill_invoicing_from = backfillFrom;
        payload.backfill_invoicing_to = backfillTo;
      }

      const res = await apiRequest<{
        effective_modules_and_bridges: string[];
        backfill_result: { invoices_backfilled?: number } | null;
      }>(
        '/kernel/modules/toggle',
        { method: 'POST', body: JSON.stringify(payload) },
        scope,
      );

      await onRefreshBootstrap();
      const extra = res.backfill_result
        ? ` • Rust GL Backfill selesai (${res.backfill_result.invoices_backfilled ?? 0} invoice).`
        : '';
      onNotify(
        `Modul '${moduleCode}' berhasil ${enable ? 'diaktifkan' : 'dinonaktifkan'}.${extra}`,
        'success',
      );
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusyModule(null);
    }
  }

  return (
    <div className="space-y-8">
      <section className="space-y-3">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h3 className="text-sm font-bold uppercase tracking-wider text-slate-500">
              1. Modul Komersial (Modular Licensing)
            </h3>
            <p className="text-xs text-slate-500 mt-0.5">
              Aktifkan satuan per perusahaan. Auto-Bridge menyala otomatis saat modul pasangannya aktif.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs">
            <span className="font-semibold text-slate-600">Opsional GL Backfill (Saat Aktifkan Accounting):</span>
            <input
              type="date"
              value={backfillFrom}
              onChange={(e) => setBackfillFrom(e.target.value)}
              className="rounded border border-slate-300 px-2 py-1"
              title="Backfill dari tanggal"
            />
            <span className="text-slate-400">s/d</span>
            <input
              type="date"
              value={backfillTo}
              onChange={(e) => setBackfillTo(e.target.value)}
              className="rounded border border-slate-300 px-2 py-1"
              title="Backfill sampai tanggal"
            />
          </div>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
          {sellableModules.map((mod) => {
            const enabled = activeSet.has(mod.id);
            const busy = busyModule === mod.id;
            return (
              <div
                key={mod.id}
                className={`rounded-xl border p-5 bg-white shadow-xs transition flex flex-col justify-between ${
                  enabled ? 'border-indigo-500 ring-1 ring-indigo-500' : 'border-slate-200'
                }`}
              >
                <div>
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <span className="text-xs font-mono uppercase text-slate-400">
                        Ring {mod.ring} • {mod.id}
                      </span>
                      <h4 className="font-bold text-slate-900 mt-0.5">{mod.name}</h4>
                    </div>
                    <span
                      className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${
                        enabled ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'
                      }`}
                    >
                      {enabled ? 'AKTIF' : 'NONAKTIF'}
                    </span>
                  </div>
                  <p className="mt-2 text-xs text-slate-600 leading-relaxed">{mod.description}</p>
                </div>

                <button
                  type="button"
                  disabled={busy}
                  onClick={() => void toggleModule(mod.id, !enabled)}
                  className={`mt-4 w-full rounded-lg px-3 py-2 text-xs font-semibold cursor-pointer disabled:opacity-50 ${
                    enabled
                      ? 'bg-slate-100 text-slate-700 hover:bg-red-50 hover:text-red-700'
                      : 'bg-indigo-600 text-white hover:bg-indigo-700'
                  }`}
                >
                  {busy
                    ? 'Memproses...'
                    : enabled
                      ? 'Nonaktifkan Modul'
                      : 'Aktifkan / Beli Modul'}
                </button>
              </div>
            );
          })}
        </div>
      </section>

      <section>
        <h3 className="text-sm font-bold uppercase tracking-wider text-slate-500 mb-3">
          2. Status Auto-Bridge Modules (Zero Cross-Module Coupling)
        </h3>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
          {autoBridges.map((br) => {
            const active = activeSet.has(br.id);
            return (
              <div
                key={br.id}
                className={`flex items-start gap-3 rounded-xl border p-4 ${
                  active
                    ? 'bg-emerald-50/70 border-emerald-300'
                    : 'bg-slate-50 border-slate-200 opacity-65'
                }`}
              >
                {active ? (
                  <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                ) : (
                  <Link2 className="w-5 h-5 text-slate-400 shrink-0 mt-0.5" />
                )}
                <div>
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-sm text-slate-900">{br.name}</span>
                    <span className="text-[11px] font-mono text-slate-500">
                      [{br.requires.join(' + ')}]
                    </span>
                  </div>
                  <p className="text-xs text-slate-600 mt-0.5">{br.description}</p>
                </div>
              </div>
            );
          })}
        </div>
      </section>
    </div>
  );
}
