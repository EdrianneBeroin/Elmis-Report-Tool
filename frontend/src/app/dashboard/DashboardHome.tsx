"use client";

import { useEffect, useMemo, useState } from "react";
import {
  describeApiError,
  fetchExpiredDrugListReportData,
  fetchNearExpiryReportData,
  fetchTabularReportData,
  type User,
} from "@/lib/api";
import { useRecentReportIds } from "./ReportList";

type TileKey = "expired" | "expiring" | "pending" | "transit";

type TileValue = { count: number; detail: string };

type TileResult = { round: number; value?: TileValue; error?: string };

type CachedOverview = { savedAt: number; values: Record<TileKey, TileValue> };

const NEAR_EXPIRY_SCAN = 5000;
const CACHE_TTL_MS = 10 * 60 * 1000;

function fmt(n: number): string {
  return n.toLocaleString(undefined, { maximumFractionDigits: 0 });
}

const TILES: Array<{ key: TileKey; kind: string; label: string; load: () => Promise<TileValue> }> = [
  {
    key: "expired",
    kind: "expired-drug-list",
    label: "Expired stock on hand",
    load: async () => {
      const data = await fetchExpiredDrugListReportData(null, {}, 1, 1);
      const count = data.pagination?.total ?? data.items.length;
      return { count, detail: `${count === 1 ? "batch" : "batches"} · ${fmt(data.totalQty)} units past expiry` };
    },
  },
  {
    key: "expiring",
    kind: "near-expiry",
    label: "Expiring within 3 months",
    load: async () => {
      const data = await fetchNearExpiryReportData(null, {}, 1, NEAR_EXPIRY_SCAN);
      const soon = data.items.filter((r) => (r.expiringIn1Months ?? 0) + (r.expiringIn3Months ?? 0) > 0);
      const qty = soon.reduce((sum, r) => sum + (r.expiringIn1Months ?? 0) + (r.expiringIn3Months ?? 0), 0);
      const partial = (data.pagination?.total ?? 0) > data.items.length;
      return {
        count: soon.length,
        detail:
          `${soon.length === 1 ? "batch" : "batches"} · ${fmt(qty)} units` +
          (partial ? ` · first ${fmt(NEAR_EXPIRY_SCAN)} batches checked` : ""),
      };
    },
  },
  {
    key: "pending",
    kind: "pending-receive",
    label: "Pending receipts",
    load: async () => {
      const data = await fetchTabularReportData("pending-receive", null, {}, 1, 1);
      const count = data.pagination?.total ?? data.items.length;
      return { count, detail: `${count === 1 ? "line" : "lines"} awaiting receipt` };
    },
  },
  {
    key: "transit",
    kind: "in-transit",
    label: "In transit",
    load: async () => {
      const data = await fetchTabularReportData("in-transit", null, {}, 1, 1);
      const count = data.pagination?.total ?? data.items.length;
      return { count, detail: `${count === 1 ? "line" : "lines"} issued, not yet received` };
    },
  },
];

function cacheKey(userId: number): string {
  return `elmis.overview.${userId}`;
}

function readCache(userId: number, keys: TileKey[]): CachedOverview | null {
  if (typeof window === "undefined") return null;
  try {
    const parsed = JSON.parse(window.sessionStorage.getItem(cacheKey(userId)) ?? "null") as CachedOverview | null;
    if (!parsed || typeof parsed.savedAt !== "number" || Date.now() - parsed.savedAt > CACHE_TTL_MS) return null;
    if (!keys.every((key) => typeof parsed.values?.[key]?.count === "number")) return null;
    return parsed;
  } catch {
    return null;
  }
}

function writeCache(userId: number, value: CachedOverview) {
  try {
    window.sessionStorage.setItem(cacheKey(userId), JSON.stringify(value));
  } catch {
    return;
  }
}

function clockTime(ms: number): string {
  return new Date(ms).toLocaleTimeString(undefined, { hour: "numeric", minute: "2-digit" });
}

export function DashboardHome({
  user,
  reports,
  hueFor,
  onOpenKind,
  onSelect,
}: {
  user: User;
  reports: Array<{ id: string; kind: string; title: string }>;
  hueFor: (kind: string) => { base: string; soft: string };
  onOpenKind: (kind: string) => void;
  onSelect: (id: string) => void;
}) {
  const hasWarehouse = user.warehouse_id != null && user.warehouse_id !== "";
  const tiles = useMemo(() => TILES.filter((t) => reports.some((r) => r.kind === t.kind)), [reports]);
  const [cached] = useState(() => readCache(user.id, tiles.map((t) => t.key)));
  const [round, setRound] = useState(cached ? 0 : 1);
  const [results, setResults] = useState<Partial<Record<TileKey, TileResult>>>(() =>
    cached
      ? Object.fromEntries(tiles.map((t) => [t.key, { round: 0, value: cached.values[t.key] }]))
      : {}
  );
  const [updatedAt, setUpdatedAt] = useState<number | null>(cached?.savedAt ?? null);
  const recentIds = useRecentReportIds();
  const recent = recentIds
    .map((id) => reports.find((r) => r.id === id))
    .filter((r): r is { id: string; kind: string; title: string } => r !== undefined);

  useEffect(() => {
    if (round === 0 || !hasWarehouse || tiles.length === 0) return;
    let cancelled = false;
    const collected: Partial<Record<TileKey, TileValue>> = {};
    let remaining = tiles.length;
    for (const tile of tiles) {
      tile
        .load()
        .then((value) => {
          if (cancelled) return;
          collected[tile.key] = value;
          setResults((prev) => ({ ...prev, [tile.key]: { round, value } }));
        })
        .catch((err) => {
          if (cancelled) return;
          setResults((prev) => ({ ...prev, [tile.key]: { round, error: describeApiError(err) } }));
        })
        .finally(() => {
          if (cancelled) return;
          remaining -= 1;
          if (remaining > 0) return;
          const now = Date.now();
          setUpdatedAt(now);
          if (tiles.every((t) => collected[t.key])) {
            writeCache(user.id, { savedAt: now, values: collected as Record<TileKey, TileValue> });
          }
        });
    }
    return () => {
      cancelled = true;
    };
  }, [round, hasWarehouse, user.id, tiles]);

  const refreshing = round !== 0 && tiles.some((t) => results[t.key]?.round !== round);
  const today = new Date().toLocaleDateString(undefined, {
    weekday: "long",
    month: "long",
    day: "numeric",
    year: "numeric",
  });

  return (
    <div className="flex flex-col gap-6">
      <div className="flex items-end justify-between gap-3 flex-wrap">
        <div>
          <p className="text-[11px] font-semibold uppercase tracking-wide" style={{ color: "var(--text-muted)" }}>
            Overview
          </p>
          <h2 className="text-xl font-bold mt-0.5" style={{ color: "var(--text-primary)" }}>
            Welcome, {user.name}
          </h2>
          <p className="text-xs mt-0.5" style={{ color: "var(--text-secondary)" }}>
            {today}
          </p>
        </div>
        {hasWarehouse && tiles.length > 0 && (
          <div className="flex items-center gap-3 text-[11px]" style={{ color: "var(--text-muted)" }}>
            {refreshing ? <span>Updating…</span> : updatedAt !== null && <span>Updated {clockTime(updatedAt)}</span>}
            <button
              type="button"
              onClick={() => setRound((r) => r + 1)}
              disabled={refreshing}
              className="rounded-lg border px-2.5 py-1.5 text-xs font-semibold hover:opacity-90 transition-all disabled:opacity-50"
              style={{ borderColor: "var(--series-1)", color: "var(--series-1)", backgroundColor: "var(--hue-teal-soft)" }}
            >
              Refresh
            </button>
          </div>
        )}
      </div>

      {tiles.length === 0 ? null : hasWarehouse ? (
        <div className="flex flex-col gap-2">
          <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
            {tiles.map((tile) => {
              const result = results[tile.key];
              const loading = round !== 0 && result?.round !== round;
              const value = result?.value;
              const hue = hueFor(tile.kind);
              return (
                <button
                  key={tile.key}
                  type="button"
                  onClick={() => onOpenKind(tile.kind)}
                  className="text-left rounded-2xl border p-4 flex flex-col gap-1 hover:shadow-md transition-all"
                  style={{ borderColor: "var(--border-hairline)", backgroundColor: "var(--surface-page)" }}
                >
                  <span className="flex items-center gap-2 text-xs font-medium" style={{ color: "var(--text-secondary)" }}>
                    <span aria-hidden className="h-2 w-2 rounded-full shrink-0" style={{ backgroundColor: hue.base }} />
                    {tile.label}
                  </span>
                  <span
                    className="text-3xl font-bold tabular-nums transition-opacity"
                    style={{ color: "var(--text-primary)", opacity: loading && value ? 0.45 : 1 }}
                  >
                    {value ? fmt(value.count) : loading ? "…" : "—"}
                  </span>
                  <span className="text-xs min-h-[2rem]" style={{ color: "var(--text-muted)" }}>
                    {value ? value.detail : loading ? "Loading…" : result?.error ?? ""}
                  </span>
                  <span className="mt-1 text-[11px] font-semibold" style={{ color: "var(--series-1)" }}>
                    Open report →
                  </span>
                </button>
              );
            })}
          </div>
          <p className="text-[11px]" style={{ color: "var(--text-muted)" }}>
            Each figure uses the same scope as its report with no filters selected. Select a card to open the full report.
          </p>
        </div>
      ) : (
        <div
          className="rounded-2xl border p-4 text-sm"
          style={{ borderColor: "var(--border-hairline)", backgroundColor: "var(--surface-page)", color: "var(--text-secondary)" }}
        >
          Headline figures appear for accounts with a default warehouse. Open a report from the list and choose a
          warehouse, location or product to see your figures.
        </div>
      )}

      <div className="flex flex-col gap-2">
        <h3 className="text-[11px] font-semibold uppercase tracking-wide" style={{ color: "var(--text-secondary)" }}>
          Recently opened
        </h3>
        {recent.length === 0 ? (
          <p className="text-xs" style={{ color: "var(--text-muted)" }}>
            Reports you open will show up here.
          </p>
        ) : (
          <div className="flex flex-wrap gap-2">
            {recent.map((report) => (
              <button
                key={report.id}
                type="button"
                onClick={() => onSelect(report.id)}
                className="flex items-center gap-2 rounded-xl border px-3 py-2 text-sm font-medium hover:shadow-sm transition-all"
                style={{ borderColor: "var(--border-hairline)", backgroundColor: "var(--surface-page)", color: "var(--text-primary)" }}
              >
                <span aria-hidden className="h-2 w-2 rounded-full shrink-0" style={{ backgroundColor: hueFor(report.kind).base }} />
                {report.title}
              </button>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
