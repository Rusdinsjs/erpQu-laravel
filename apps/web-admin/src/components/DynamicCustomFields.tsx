import type { CustomFieldDefinition } from '../types/erp';

interface Props {
  targetDoctype: string;
  definitions: CustomFieldDefinition[];
  values: Record<string, unknown>;
  onChange: (next: Record<string, unknown>) => void;
}

function parseOptions(raw: string[] | string | null): string[] {
  if (Array.isArray(raw)) return raw.map(String);
  if (typeof raw === 'string') {
    try {
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed.map(String) : [];
    } catch {
      return [];
    }
  }
  return [];
}

export function DynamicCustomFields({ targetDoctype, definitions, values, onChange }: Props) {
  const fields = definitions.filter((f) => f.target_doctype === targetDoctype);
  if (fields.length === 0) return null;

  const setField = (key: string, val: unknown) => {
    onChange({ ...values, [key]: val });
  };

  return (
    <div className="rounded-lg border border-indigo-200 bg-indigo-50/40 p-3 space-y-2.5">
      <div className="text-xs font-bold uppercase tracking-wider text-indigo-700">
        Studio Custom Fields ({targetDoctype})
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
        {fields.map((f) => {
          const current = values[f.field_key] ?? f.default_value ?? '';
          const options = parseOptions(f.options_json);

          if (f.field_type === 'BOOLEAN') {
            return (
              <label key={f.id} className="flex items-center gap-2 text-xs font-medium text-slate-700 pt-2">
                <input
                  type="checkbox"
                  checked={Boolean(current)}
                  onChange={(e) => setField(f.field_key, e.target.checked)}
                />
                {f.field_label} {f.is_required ? <span className="text-red-500">*</span> : null}
              </label>
            );
          }

          if (f.field_type === 'SELECT') {
            return (
              <div key={f.id}>
                <label className="block text-xs font-medium text-slate-700 mb-1">
                  {f.field_label} {f.is_required ? <span className="text-red-500">*</span> : null}
                </label>
                <select
                  required={f.is_required}
                  value={String(current)}
                  onChange={(e) => setField(f.field_key, e.target.value)}
                  className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                >
                  <option value="">-- Pilih --</option>
                  {options.map((opt) => (
                    <option key={opt} value={opt}>
                      {opt}
                    </option>
                  ))}
                </select>
              </div>
            );
          }

          const inputType =
            f.field_type === 'DATE'
              ? 'date'
              : f.field_type === 'DATETIME'
                ? 'datetime-local'
                : f.field_type === 'NUMBER' || f.field_type === 'DECIMAL'
                  ? 'number'
                  : 'text';

          return (
            <div key={f.id}>
              <label className="block text-xs font-medium text-slate-700 mb-1">
                {f.field_label} {f.is_required ? <span className="text-red-500">*</span> : null}
              </label>
              <input
                type={inputType}
                step={f.field_type === 'DECIMAL' ? 'any' : undefined}
                required={f.is_required}
                value={String(current)}
                onChange={(e) => setField(f.field_key, e.target.value)}
                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
              />
            </div>
          );
        })}
      </div>
    </div>
  );
}
