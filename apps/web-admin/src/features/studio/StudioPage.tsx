import { useCallback, useEffect, useState } from 'react';
import { Code2, ExternalLink, FileCode2, History, Radio, Sliders } from 'lucide-react';
import { PaginationBar } from '../../components/PaginationBar';
import { apiRequest, apiTextRequest, formatError } from '../../lib/api';
import type {
  ApiScope,
  AuditLogRow,
  CustomFieldDefinition,
  PaginatedResponse,
  PaginationMeta,
} from '../../types/erp';

interface Props {
  scope: ApiScope;
  onRefreshBootstrap: () => Promise<void>;
  onNotify: (msg: string, tone?: 'info' | 'success' | 'error') => void;
}

const TARGET_DOCTYPES = [
  'sales.order',
  'procurement.po',
  'invoicing.invoice',
  'inventory.stock_document',
  'master.partner',
  'master.item',
];

const DEFAULT_TWIG = `<!doctype html>
<html>
<head><meta charset="utf-8"><style>
  body { font-family: sans-serif; padding: 20px; color: #0f172a; }
  table { width: 100%; border-collapse: collapse; margin-top: 12px; }
  th, td { border: 1px solid #cbd5e1; padding: 8px; text-align: left; }
</style></head>
<body>
  <h2>{{ company_name }} — {{ doc_title }}</h2>
  <p>Nomor: <strong>{{ doc_no }}</strong> | Tanggal: {{ date }}</p>
  <table>
    <thead><tr><th>Item</th><th>Qty</th><th>Total</th></tr></thead>
    <tbody>
      {% for line in lines %}
      <tr><td>{{ line.name }}</td><td>{{ line.qty }}</td><td>Rp {{ line.total|number_format(0, ',', '.') }}</td></tr>
      {% endfor %}
    </tbody>
  </table>
</body>
</html>`;

export function StudioPage({ scope, onRefreshBootstrap, onNotify }: Props) {
  const [subTab, setSubTab] = useState<'fields' | 'print' | 'audit'>('fields');

  // Custom fields
  const [fields, setFields] = useState<CustomFieldDefinition[]>([]);
  const [doctype, setDoctype] = useState('sales.order');
  const [fieldKey, setFieldKey] = useState('');
  const [fieldLabel, setFieldLabel] = useState('');
  const [fieldType, setFieldType] = useState<CustomFieldDefinition['field_type']>('TEXT');
  const [isRequired, setIsRequired] = useState(false);
  const [optionsCsv, setOptionsCsv] = useState('');

  // Twig Sandbox Print Designer
  const [twigDoctype, setTwigDoctype] = useState('sales.order');
  const [twigTemplate, setTwigTemplate] = useState(DEFAULT_TWIG);
  const [twigContextJson, setTwigContextJson] = useState(
    JSON.stringify(
      {
        company_name: 'PT ErpQu Distribusi Nusantara',
        doc_title: 'SALES ORDER',
        doc_no: 'SO/HQ/202601/00001',
        date: '2026-01-15',
        lines: [
          { name: 'Kopi Robusta 1Kg (Karton)', qty: 5, total: 1250000 },
          { name: 'Gula Aren Organik 500g', qty: 10, total: 350000 },
        ],
      },
      null,
      2,
    ),
  );
  const [previewHtml, setPreviewHtml] = useState('');

  // Audit Trail & Outbox
  const [audits, setAudits] = useState<AuditLogRow[]>([]);
  const [auditMeta, setAuditMeta] = useState<PaginationMeta | null>(null);
  const [auditPage, setAuditPage] = useState(1);
  const [auditAction, setAuditAction] = useState('');
  const [busy, setBusy] = useState(false);

  const loadCustomFields = useCallback(async () => {
    try {
      const res = await apiRequest<{ data: CustomFieldDefinition[] }>('/studio/custom-fields', {}, scope);
      setFields(res.data);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, onNotify]);

  const loadAudits = useCallback(async () => {
    try {
      const qs = new URLSearchParams({ page: String(auditPage), per_page: '20' });
      if (auditAction) qs.set('action', auditAction);
      const res = await apiRequest<PaginatedResponse<AuditLogRow>>(`/kernel/audit-logs?${qs}`, {}, scope);
      setAudits(res.data);
      setAuditMeta(res.meta);
    } catch (err) {
      onNotify(formatError(err), 'error');
    }
  }, [scope, auditPage, auditAction, onNotify]);

  useEffect(() => {
    if (subTab === 'fields') void loadCustomFields();
    else if (subTab === 'audit') void loadAudits();
  }, [subTab, loadCustomFields, loadAudits]);

  async function handleCreateField(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      const options =
        fieldType === 'SELECT'
          ? optionsCsv
              .split(',')
              .map((s) => s.trim())
              .filter(Boolean)
          : [];
      await apiRequest(
        '/studio/custom-fields',
        {
          method: 'POST',
          body: JSON.stringify({
            target_doctype: doctype,
            field_key: fieldKey.trim().toLowerCase(),
            field_label: fieldLabel.trim(),
            field_type: fieldType,
            is_required: isRequired,
            options_json: options,
          }),
        },
        scope,
      );
      onNotify(`Custom field '${fieldKey}' berhasil didaftarkan untuk ${doctype}.`, 'success');
      setFieldKey('');
      setFieldLabel('');
      setOptionsCsv('');
      await Promise.all([loadCustomFields(), onRefreshBootstrap()]);
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusy(false);
    }
  }

  async function handlePreviewTwig(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      const parsedCtx = JSON.parse(twigContextJson) as Record<string, unknown>;
      const html = await apiTextRequest(
        '/studio/print-preview',
        {
          method: 'POST',
          body: JSON.stringify({
            doctype: twigDoctype,
            context: parsedCtx,
            custom_template: twigTemplate,
          }),
        },
        scope,
      );
      setPreviewHtml(html);
      onNotify('Template Twig berhasil dirender aman di dalam Twig Sandbox.', 'success');
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusy(false);
    }
  }

  async function handleRelayOutbox() {
    setBusy(true);
    try {
      const res = await apiRequest<{ data: { published: number; failed: number; claimed: number } }>(
        '/kernel/outbox/relay',
        { method: 'POST', body: JSON.stringify({ batch_size: 50 }) },
        scope,
      );
      onNotify(
        `NATS Outbox Relay selesai: claimed=${res.data.claimed}, published=${res.data.published}, failed=${res.data.failed}.`,
        'success',
      );
    } catch (err) {
      onNotify(formatError(err), 'error');
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="inline-flex flex-wrap rounded-lg border border-slate-200 bg-white p-1 gap-1">
          {[
            { id: 'fields', label: 'Clean-Core Custom Fields', icon: Sliders },
            { id: 'print', label: 'Twig Sandbox Print Designer', icon: FileCode2 },
            { id: 'audit', label: 'Immutable Audit Trail & Outbox', icon: History },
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

        <a
          href="/api/v1/openapi.json"
          target="_blank"
          rel="noreferrer"
          className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
        >
          <Code2 className="h-3.5 w-3.5" /> OpenAPI 3.1 Spec <ExternalLink className="h-3 w-3" />
        </a>
      </div>

      {subTab === 'fields' && (
        <div className="grid grid-cols-1 lg:grid-cols-5 gap-5">
          <form
            onSubmit={handleCreateField}
            className="lg:col-span-2 rounded-xl border border-slate-200 bg-white p-5 space-y-3 h-fit"
          >
            <h4 className="text-sm font-bold text-slate-900">Tambah Custom Field JSONB</h4>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Target Doctype</label>
              <select
                value={doctype}
                onChange={(e) => setDoctype(e.target.value)}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm font-mono"
              >
                {TARGET_DOCTYPES.map((d) => (
                  <option key={d} value={d}>
                    {d}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Field Key (snake_case) *</label>
              <input
                required
                pattern="^[a-z][a-z0-9_]*$"
                value={fieldKey}
                onChange={(e) => setFieldKey(e.target.value)}
                placeholder="no_polisi_armada"
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Label Tampilan *</label>
              <input
                required
                value={fieldLabel}
                onChange={(e) => setFieldLabel(e.target.value)}
                placeholder="Nomor Polisi Armada"
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Tipe Data</label>
              <select
                value={fieldType}
                onChange={(e) => setFieldType(e.target.value as CustomFieldDefinition['field_type'])}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
              >
                <option value="TEXT">TEXT</option>
                <option value="NUMBER">NUMBER</option>
                <option value="DECIMAL">DECIMAL</option>
                <option value="DATE">DATE</option>
                <option value="DATETIME">DATETIME</option>
                <option value="BOOLEAN">BOOLEAN</option>
                <option value="SELECT">SELECT</option>
              </select>
            </div>
            {fieldType === 'SELECT' && (
              <div>
                <label className="block text-xs font-medium text-slate-700 mb-1">Opsi (pisahkan koma)</label>
                <input
                  value={optionsCsv}
                  onChange={(e) => setOptionsCsv(e.target.value)}
                  placeholder="INTERNAL, JNE, CARGO"
                  className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                />
              </div>
            )}
            <label className="flex items-center gap-2 text-xs text-slate-700">
              <input type="checkbox" checked={isRequired} onChange={(e) => setIsRequired(e.target.checked)} />
              Wajib diisi saat membuat dokumen
            </label>
            <button
              type="submit"
              disabled={busy}
              className="w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
            >
              Simpan Custom Field
            </button>
          </form>

          <div className="lg:col-span-3 rounded-xl border border-slate-200 bg-white overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 border-b border-slate-200 text-left text-xs uppercase text-slate-500">
                <tr>
                  <th className="p-3.5">Doctype</th>
                  <th className="p-3.5">Key & Label</th>
                  <th className="p-3.5">Tipe</th>
                  <th className="p-3.5">Wajib</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {fields.map((f) => (
                  <tr key={f.id}>
                    <td className="p-3.5 font-mono text-xs text-indigo-700">{f.target_doctype}</td>
                    <td className="p-3.5">
                      <div className="font-medium">{f.field_label}</div>
                      <div className="text-xs font-mono text-slate-400">{f.field_key}</div>
                    </td>
                    <td className="p-3.5 font-mono text-xs">{f.field_type}</td>
                    <td className="p-3.5 text-xs">{f.is_required ? 'YA' : 'Opsional'}</td>
                  </tr>
                ))}
                {fields.length === 0 && (
                  <tr>
                    <td colSpan={4} className="p-6 text-center text-slate-400">
                      Belum ada custom field kustom.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {subTab === 'print' && (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-5">
          <form onSubmit={handlePreviewTwig} className="rounded-xl border border-slate-200 bg-white p-5 space-y-3">
            <div className="flex items-center justify-between">
              <h4 className="text-sm font-bold text-slate-900">Twig Sandbox Template Editor</h4>
              <span className="rounded bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">
                ZERO BLADE / SSTI PROTECTED
              </span>
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Doctype</label>
              <input
                value={twigDoctype}
                onChange={(e) => setTwigDoctype(e.target.value)}
                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-mono"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Template Twig</label>
              <textarea
                rows={11}
                value={twigTemplate}
                onChange={(e) => setTwigTemplate(e.target.value)}
                className="w-full rounded-lg border border-slate-300 p-2.5 text-xs font-mono"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-slate-700 mb-1">Context Data (JSON)</label>
              <textarea
                rows={6}
                value={twigContextJson}
                onChange={(e) => setTwigContextJson(e.target.value)}
                className="w-full rounded-lg border border-slate-300 p-2.5 text-xs font-mono"
              />
            </div>
            <button
              type="submit"
              disabled={busy}
              className="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
            >
              {busy ? 'Merender...' : 'Render Preview di Twig Sandbox'}
            </button>
          </form>

          <div className="rounded-xl border border-slate-200 bg-white p-5 flex flex-col">
            <h4 className="text-sm font-bold text-slate-900 mb-2">
              Sandboxed HTML Preview (`&lt;iframe sandbox=&quot;&quot;&gt;`)
            </h4>
            {previewHtml ? (
              <iframe
                title="Twig Print Preview"
                srcDoc={previewHtml}
                sandbox=""
                className="w-full flex-1 min-h-[420px] rounded-lg border border-slate-200 bg-white"
              />
            ) : (
              <div className="flex-1 min-h-[420px] rounded-lg border border-dashed border-slate-300 flex items-center justify-center text-xs text-slate-400">
                Klik &quot;Render Preview di Twig Sandbox&quot; untuk melihat hasil cetak aman.
              </div>
            )}
          </div>
        </div>
      )}

      {subTab === 'audit' && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-2">
              <select
                value={auditAction}
                onChange={(e) => {
                  setAuditAction(e.target.value);
                  setAuditPage(1);
                }}
                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium"
              >
                <option value="">Semua Aksi Audit</option>
                <option value="LOGIN">LOGIN</option>
                <option value="CREATED">CREATED</option>
                <option value="APPROVED">APPROVED</option>
                <option value="POSTED">POSTED</option>
                <option value="REVERSED">REVERSED</option>
                <option value="MODULE_ENABLED">MODULE_ENABLED</option>
                <option value="MODULE_DISABLED">MODULE_DISABLED</option>
              </select>
            </div>
            <button
              type="button"
              disabled={busy}
              onClick={() => void handleRelayOutbox()}
              className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-800 hover:bg-indigo-100 cursor-pointer"
            >
              <Radio className="h-3.5 w-3.5" /> Flush Outbox → NATS JetStream
            </button>
          </div>

          <PaginationBar meta={auditMeta} onPageChange={setAuditPage} />

          <div className="rounded-xl bg-white border border-slate-200 overflow-x-auto">
            <table className="w-full text-xs">
              <thead className="bg-slate-50 border-b border-slate-200 text-left uppercase text-slate-500">
                <tr>
                  <th className="p-3">Waktu</th>
                  <th className="p-3">Aksi</th>
                  <th className="p-3">Doctype / Document</th>
                  <th className="p-3">Aktor</th>
                  <th className="p-3">Detail Payload (Append-Only)</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {audits.map((a) => (
                  <tr key={a.id}>
                    <td className="p-3 font-mono whitespace-nowrap">{a.created_at}</td>
                    <td className="p-3 font-mono font-bold text-indigo-700">{a.action}</td>
                    <td className="p-3 font-mono">
                      <div>{a.doctype}</div>
                      <div className="text-[10px] text-slate-400">{a.document_id}</div>
                    </td>
                    <td className="p-3">
                      <div className="font-medium">{a.actor_name ?? 'System'}</div>
                      <div className="text-[10px] text-slate-400">{a.actor_email ?? '—'}</div>
                    </td>
                    <td className="p-3 font-mono text-[11px] text-slate-600 max-w-md truncate">
                      {typeof a.diff_json === 'string' ? a.diff_json : JSON.stringify(a.diff_json)}
                    </td>
                  </tr>
                ))}
                {audits.length === 0 && (
                  <tr>
                    <td colSpan={5} className="p-6 text-center text-slate-400">
                      Belum ada catatan audit.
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
