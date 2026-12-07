import type { ApiScope } from '../types/erp';

export const API_BASE = '/api/v1';
export const SESSION_TOKEN_KEY = 'erpqu_web_admin_jwt';
export const SESSION_SCOPE_KEY = 'erpqu_web_admin_scope';

export class ApiError extends Error {
  readonly status: number;
  readonly errorCode: string;
  readonly details?: Record<string, unknown>;

  constructor(status: number, errorCode: string, message: string, details?: Record<string, unknown>) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.errorCode = errorCode;
    this.details = details;
  }
}

function buildHeaders(scope?: Partial<ApiScope>, extra?: HeadersInit): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  };
  if (extra && !(extra instanceof Headers) && !Array.isArray(extra)) {
    Object.assign(headers, extra);
  }
  if (scope?.token) {
    headers.Authorization = `Bearer ${scope.token}`;
  }
  if (scope?.companyId) {
    headers['X-Company-Id'] = scope.companyId;
  }
  if (scope?.branchId) {
    headers['X-Branch-Id'] = scope.branchId;
  }
  return headers;
}

export async function apiRequest<T>(
  path: string,
  options: RequestInit = {},
  scope?: Partial<ApiScope>,
): Promise<T> {
  const res = await fetch(`${API_BASE}${path}`, {
    ...options,
    headers: buildHeaders(scope, options.headers),
  });

  if (!res.ok) {
    let errorCode = `http_${res.status}`;
    let message = `Request failed (${res.status})`;
    let details: Record<string, unknown> | undefined;
    try {
      const body = (await res.json()) as Record<string, unknown>;
      if (typeof body.error === 'string') {
        errorCode = body.error;
      }
      if (typeof body.message === 'string') {
        message = body.message;
      } else if (body.errors && typeof body.errors === 'object') {
        const firstVal = Object.values(body.errors as Record<string, string[]>)[0];
        if (Array.isArray(firstVal) && firstVal[0]) {
          message = firstVal[0];
        }
      }
      if (body.details && typeof body.details === 'object') {
        details = body.details as Record<string, unknown>;
      }
    } catch {
      const raw = await res.text().catch(() => '');
      if (raw) message = raw;
    }
    throw new ApiError(res.status, errorCode, message, details);
  }

  return (await res.json()) as T;
}

export async function apiTextRequest(
  path: string,
  options: RequestInit = {},
  scope?: Partial<ApiScope>,
): Promise<string> {
  const res = await fetch(`${API_BASE}${path}`, {
    ...options,
    headers: {
      ...buildHeaders(scope, options.headers),
      Accept: 'text/html, application/json',
    },
  });

  if (!res.ok) {
    const raw = await res.text().catch(() => `HTTP ${res.status}`);
    try {
      const parsed = JSON.parse(raw) as Record<string, unknown>;
      throw new ApiError(
        res.status,
        typeof parsed.error === 'string' ? parsed.error : `http_${res.status}`,
        typeof parsed.message === 'string' ? parsed.message : raw,
      );
    } catch (e) {
      if (e instanceof ApiError) throw e;
      throw new ApiError(res.status, `http_${res.status}`, raw);
    }
  }

  return res.text();
}

export function formatError(err: unknown): string {
  if (err instanceof ApiError) {
    return `[${err.status} • ${err.errorCode}] ${err.message}`;
  }
  if (err instanceof Error) {
    return err.message;
  }
  return String(err);
}

export function formatMoney(val: string | number | null | undefined, currency = 'IDR'): string {
  const num = Number(val ?? 0);
  if (Number.isNaN(num)) return `${currency} 0`;
  const formatted = num.toLocaleString('id-ID', {
    minimumFractionDigits: currency === 'IDR' ? 0 : 2,
    maximumFractionDigits: 2,
  });
  return currency === 'IDR' ? `Rp ${formatted}` : `${currency} ${formatted}`;
}

export function formatQty(val: string | number | null | undefined): string {
  const num = Number(val ?? 0);
  if (Number.isNaN(num)) return '0';
  return num.toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

export function todayIso(): string {
  return new Date().toISOString().slice(0, 10);
}

export function addDaysIso(days: number): string {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return d.toISOString().slice(0, 10);
}
