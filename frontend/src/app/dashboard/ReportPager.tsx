"use client";

import { type ReportPagination } from "@/lib/api";

export function ReportPager({
  pagination,
  loading,
  onPageChange,
}: {
  pagination: ReportPagination | null;
  loading: boolean;
  onPageChange: (page: number) => void;
}) {
  if (!pagination || pagination.totalPages <= 1) return null;

  const { page, perPage, total, totalPages } = pagination;
  const first = (page - 1) * perPage + 1;
  const last = Math.min(page * perPage, total);

  const button = (label: string, target: number, disabled: boolean) => (
    <button
      onClick={() => onPageChange(target)}
      disabled={disabled || loading}
      className="rounded-lg border px-2.5 py-1 text-xs disabled:opacity-40"
      style={{
        borderColor: "var(--border-hairline)",
        backgroundColor: "var(--surface-1)",
        color: "var(--text-primary)",
      }}
    >
      {label}
    </button>
  );

  return (
    <div
      className="print:hidden flex items-center justify-between gap-3 px-3 py-2 border-t"
      style={{ borderColor: "var(--border-hairline)" }}
    >
      <span className="text-[11px]" style={{ color: "var(--text-muted)" }}>
        {loading
          ? "Loading…"
          : `Showing ${first.toLocaleString()}–${last.toLocaleString()} of ${total.toLocaleString()} rows`}
      </span>
      <div className="flex items-center gap-1.5">
        {button("First", 1, page <= 1)}
        {button("Previous", page - 1, page <= 1)}
        <span className="text-[11px] px-1" style={{ color: "var(--text-secondary)" }}>
          Page {page.toLocaleString()} of {totalPages.toLocaleString()}
        </span>
        {button("Next", page + 1, page >= totalPages)}
        {button("Last", totalPages, page >= totalPages)}
      </div>
    </div>
  );
}
