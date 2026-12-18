"use client";

import { useMemo, useState, useSyncExternalStore } from "react";

export type ReportListItem = {
  id: string;
  kind: string;
  title: string;
  type: string;
  facility: string;
};

// Sidebar sections, in display order. A report whose kind is not listed here goes under "Other",
// so adding a report to REPORTS without updating this list never hides it.
const REPORT_GROUPS: Array<{ name: string; kinds: string[] }> = [
  {
    name: "Stock & Inventory",
    kinds: ["a10", "stock-status", "near-expiry", "stock-detail", "batch-wise-statement", "stock-adjustment-detail", "stock-availability-consumption"],
  },
  {
    name: "Receiving",
    kinds: ["pending-receive", "receive-status", "in-transit"],
  },
  {
    name: "Issuing & Transfers",
      kinds: ["dispense", "requisition-summary", "ptr", "allocation-list-detail"],
  },
  {
    name: "Returns & Disposal",
    kinds: ["dispose-detail", "purchase-return-report"],
  },
  {
    name: "Reference Information",
    kinds: [
      "warehouse-detail-report",
      "user-status-report",
      "org-hierarchy-report",
      "funding-source-info",
      "programme-info-report",
      "manufacturer-report",
      "vendor-info-report",
    ],
  },
];
const OTHER_GROUP = "Other";
const PINNED_GROUP = "Pinned";
const RECENT_GROUP = "Recent";

const PINNED_KEY = "elmis.reportList.pinned";
const COLLAPSED_KEY = "elmis.reportList.collapsed";
const RECENT_KEY = "elmis.reportList.recent";
const RECENT_LIMIT = 5;

// Browser storage can be missing or blocked (private window, cleared site data); the list still works without it.
function readStoredList(key: string): string[] {
  if (typeof window === "undefined") return [];
  try {
    const parsed: unknown = JSON.parse(window.localStorage.getItem(key) ?? "[]");
    return Array.isArray(parsed) ? parsed.filter((v): v is string => typeof v === "string") : [];
  } catch {
    return [];
  }
}

function writeStoredList(key: string, values: string[]) {
  try {
    window.localStorage.setItem(key, JSON.stringify(values));
  } catch {
    // ignore: pins and collapsed sections just won't be remembered
  }
}

function groupNameFor(kind: string): string {
  return REPORT_GROUPS.find((g) => g.kinds.includes(kind))?.name ?? OTHER_GROUP;
}

let recentSnapshot: string | null = null;
const recentListeners = new Set<() => void>();

function readRecentSnapshot(): string {
  if (recentSnapshot === null) recentSnapshot = JSON.stringify(readStoredList(RECENT_KEY));
  return recentSnapshot;
}

function subscribeRecent(listener: () => void): () => void {
  recentListeners.add(listener);
  return () => recentListeners.delete(listener);
}

function emptyRecent(): string {
  return "[]";
}

export function rememberRecentReport(id: string) {
  const current: string[] = JSON.parse(readRecentSnapshot());
  const next = [id, ...current.filter((r) => r !== id)].slice(0, RECENT_LIMIT);
  recentSnapshot = JSON.stringify(next);
  writeStoredList(RECENT_KEY, next);
  recentListeners.forEach((listener) => listener());
}

export function useRecentReportIds(): string[] {
  const snapshot = useSyncExternalStore(subscribeRecent, readRecentSnapshot, emptyRecent);
  return useMemo(() => JSON.parse(snapshot) as string[], [snapshot]);
}

export function ReportList({
  reports,
  selectedId,
  onSelect,
  homeSelected,
  onHome,
  hueFor,
}: {
  reports: ReportListItem[];
  selectedId: string;
  onSelect: (id: string) => void;
  homeSelected: boolean;
  onHome: () => void;
  hueFor: (kind: string) => { base: string; soft: string };
}) {
  const [search, setSearch] = useState("");
  const recent = useRecentReportIds();
  // The dashboard shows its loading screen until the session check finishes, so this list only
  // mounts in the browser and can read storage up front.
  const [pinned, setPinned] = useState<string[]>(() => readStoredList(PINNED_KEY));
  const [collapsed, setCollapsed] = useState<string[]>(() => readStoredList(COLLAPSED_KEY));

  function togglePinned(id: string) {
    setPinned((prev) => {
      const next = prev.includes(id) ? prev.filter((p) => p !== id) : [...prev, id];
      writeStoredList(PINNED_KEY, next);
      return next;
    });
  }

  function toggleCollapsed(group: string) {
    setCollapsed((prev) => {
      const next = prev.includes(group) ? prev.filter((g) => g !== group) : [...prev, group];
      writeStoredList(COLLAPSED_KEY, next);
      return next;
    });
  }

  const query = search.trim().toLowerCase();

  const sections = useMemo(() => {
    const matches = reports.filter((report) => {
      if (!query) return true;
      return [report.title, report.type, report.facility, report.id, groupNameFor(report.kind)].some((text) =>
        text.toLowerCase().includes(query)
      );
    });

    const result: Array<{ name: string; items: ReportListItem[] }> = [];
    // Pinned keeps the order the user pinned them in.
    const pinnedItems = pinned
      .map((id) => matches.find((r) => r.id === id))
      .filter((r): r is ReportListItem => r !== undefined);
    if (pinnedItems.length > 0) result.push({ name: PINNED_GROUP, items: pinnedItems });

    const recentItems = recent
      .filter((id) => !pinned.includes(id))
      .map((id) => matches.find((r) => r.id === id))
      .filter((r): r is ReportListItem => r !== undefined);
    if (recentItems.length > 0) result.push({ name: RECENT_GROUP, items: recentItems });

    for (const name of [...REPORT_GROUPS.map((g) => g.name), OTHER_GROUP]) {
      const items = matches.filter((r) => groupNameFor(r.kind) === name);
      if (items.length > 0) result.push({ name, items });
    }
    return result;
  }, [reports, query, pinned, recent]);

  const matchCount = useMemo(() => {
    const ids = new Set<string>();
    for (const s of sections) for (const r of s.items) ids.add(r.id);
    return ids.size;
  }, [sections]);

  return (
    <>
      <div className="p-4 flex flex-col gap-2 border-b" style={{ borderColor: "var(--border-hairline)" }}>
        <button
          type="button"
          onClick={onHome}
          aria-current={homeSelected ? "page" : undefined}
          className={"w-full rounded-lg px-3 py-2 text-left text-sm transition-colors " + (homeSelected ? "font-semibold" : "font-medium")}
          style={{
            backgroundColor: homeSelected ? "var(--hue-teal-soft)" : "transparent",
            color: homeSelected ? "var(--series-1)" : "var(--text-primary)",
          }}
        >
          Overview
        </button>
        <div className="relative">
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Escape") setSearch("");
            }}
            placeholder="Search reports…"
            aria-label="Search reports"
            className="w-full rounded-lg border px-3 py-2 pr-8 text-xs focus:outline-none focus:ring-2"
            style={{
              borderColor: "var(--border-hairline)",
              backgroundColor: "var(--surface-page)",
              color: "var(--text-primary)",
              ["--tw-ring-color" as string]: "color-mix(in oklab, var(--series-1) 35%, transparent)",
            }}
          />
          {search && (
            <button
              type="button"
              onClick={() => setSearch("")}
              aria-label="Clear search"
              className="absolute right-2 top-1/2 -translate-y-1/2 text-xs px-1"
              style={{ color: "var(--text-muted)" }}
            >
              ✕
            </button>
          )}
        </div>
        <p className="text-[11px]" style={{ color: "var(--text-muted)" }}>
          {query ? `${matchCount} of ${reports.length}` : reports.length} {reports.length === 1 ? "report" : "reports"} · ☆ to pin a report to the top
        </p>
      </div>

      <div className="flex-1 overflow-y-auto py-1">
        {sections.length === 0 && (
          <p className="p-4 text-xs" style={{ color: "var(--text-muted)" }}>
            No reports match your search.
          </p>
        )}
        {sections.map((section) => {
          // While searching, every section with a match is shown open.
          const isCollapsed = !query && collapsed.includes(section.name);
          return (
            <div key={section.name}>
              <button
                type="button"
                onClick={() => toggleCollapsed(section.name)}
                aria-expanded={!isCollapsed}
                className="w-full flex items-center gap-2 px-4 pt-3 pb-1.5 text-left"
              >
                <span
                  aria-hidden
                  className="text-[10px] transition-transform"
                  style={{
                    color: "var(--text-muted)",
                    transform: isCollapsed ? "rotate(-90deg)" : "none",
                  }}
                >
                  ▼
                </span>
                <span
                  className="text-[11px] font-semibold uppercase tracking-wide flex-1"
                  style={{ color: "var(--text-secondary)" }}
                >
                  {section.name}
                </span>
                <span className="text-[11px]" style={{ color: "var(--text-muted)" }}>
                  {section.items.length}
                </span>
              </button>

              {!isCollapsed &&
                section.items.map((report) => {
                  const isSelected = report.id === selectedId;
                  const isPinned = pinned.includes(report.id);
                  const hue = hueFor(report.kind);
                  return (
                    <div
                      key={section.name + report.id}
                      className="group flex items-center transition-colors"
                      style={{
                        backgroundColor: isSelected ? hue.soft : "transparent",
                        borderLeft: isSelected ? "3px solid " + hue.base : "3px solid transparent",
                      }}
                    >
                      <button
                        type="button"
                        onClick={() => onSelect(report.id)}
                        aria-current={isSelected ? "true" : undefined}
                        title={report.title}
                        className="flex-1 min-w-0 flex items-center gap-2 pl-4 pr-1 py-2 text-left"
                      >
                        <span
                          aria-hidden
                          className="h-2 w-2 rounded-full shrink-0"
                          style={{ backgroundColor: hue.base }}
                        />
                        <span
                          className={"text-sm truncate " + (isSelected ? "font-semibold" : "font-medium")}
                          style={{ color: "var(--text-primary)" }}
                        >
                          {report.title}
                        </span>
                      </button>
                      <button
                        type="button"
                        onClick={() => togglePinned(report.id)}
                        aria-label={isPinned ? `Unpin ${report.title}` : `Pin ${report.title}`}
                        aria-pressed={isPinned}
                        title={isPinned ? "Unpin" : "Pin to top"}
                        className={
                          "shrink-0 px-3 py-2 text-sm leading-none transition-opacity " +
                          (isPinned ? "opacity-100" : "opacity-30 group-hover:opacity-100 focus-visible:opacity-100")
                        }
                        style={{ color: isPinned ? "var(--series-1)" : "var(--text-muted)" }}
                      >
                        {isPinned ? "★" : "☆"}
                      </button>
                    </div>
                  );
                })}
            </div>
          );
        })}
      </div>
    </>
  );
}
