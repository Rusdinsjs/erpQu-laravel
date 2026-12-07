export interface ModuleManifest {
  id: string;
  name: string;
  type: 'module' | 'bridge';
  ring?: number;
  sellable: boolean;
  auto_install?: boolean;
  requires: string[];
  description: string;
}

export interface BootstrapPayload {
  tenant_id: string;
  company: {
    id: string;
    code: string;
    legal_name: string;
    base_currency: string;
    costing_method: string;
    is_pkp: boolean;
  };
  active_branch_id: string | null;
  branches: Array<{ id: string; code: string; name: string; branch_type: string }>;
  effective_modules_and_bridges: string[];
}

export async function apiRequest<T>(
  path: string,
  token: string | null,
  options: RequestInit = {},
): Promise<T> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    ...((options.headers as Record<string, string>) ?? {}),
  };
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  const res = await fetch(path, { ...options, headers });
  const body = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(body?.message || body?.error || `HTTP ${res.status}`);
  }
  return body as T;
}
