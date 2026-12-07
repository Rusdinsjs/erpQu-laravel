import { ChevronLeft, ChevronRight, Search } from 'lucide-react';
import type { PaginationMeta } from '../types/erp';

interface Props {
  search?: string;
  onSearchChange?: (val: string) => void;
  searchPlaceholder?: string;
  meta: PaginationMeta | null;
  onPageChange: (nextPage: number) => void;
  extraControls?: React.ReactNode;
}

export function PaginationBar({
  search,
  onSearchChange,
  searchPlaceholder = 'Cari dokumen / nama...',
  meta,
  onPageChange,
  extraControls,
}: Props) {
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
      <div className="flex flex-wrap items-center gap-2.5">
        {onSearchChange && (
          <div className="relative">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 h-4 w-4 text-slate-400" />
            <input
              type="text"
              value={search ?? ''}
              onChange={(e) => onSearchChange(e.target.value)}
              placeholder={searchPlaceholder}
              className="w-60 rounded-lg border border-slate-300 py-1.5 pl-8 pr-3 text-sm focus:border-indigo-500 focus:outline-none"
            />
          </div>
        )}
        {extraControls}
      </div>

      {meta && (
        <div className="flex items-center gap-2 text-xs text-slate-600">
          <span>
            Total <strong>{meta.total}</strong> • Hal <strong>{meta.page}</strong> / {meta.last_page}
          </span>
          <div className="flex items-center gap-1">
            <button
              type="button"
              disabled={meta.page <= 1}
              onClick={() => onPageChange(meta.page - 1)}
              className="rounded-lg border border-slate-300 p-1.5 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
              aria-label="Halaman sebelumnya"
            >
              <ChevronLeft className="h-3.5 w-3.5" />
            </button>
            <button
              type="button"
              disabled={meta.page >= meta.last_page}
              onClick={() => onPageChange(meta.page + 1)}
              className="rounded-lg border border-slate-300 p-1.5 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
              aria-label="Halaman berikutnya"
            >
              <ChevronRight className="h-3.5 w-3.5" />
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
