"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import {
  fetchAdjustmentReasonOptions,
  fetchLocationOptions,
  type LocationLevel,
  fetchFiscalYears,
  fetchOrganizationOptions,
  fetchPeriodOptions,
  fetchProductOptions,
  fetchWarehouseOptions,
  type FiscalYearOption,
  type OrganizationOption,
  type PeriodOption,
  type ProductOption,
  type ReportFilters,
  type WarehouseOption,
} from "@/lib/api";

export function ReportFilterPanel({
  showPeriod,
  showDateRange = false,
  showFiscalYear = false,
    showProduct = true,
    showLocations = false,
    showReason = false,
  filters,
  onChange,
}: {
  showPeriod: boolean;
  showDateRange?: boolean;
  showFiscalYear?: boolean;
        showProduct?: boolean;
        showLocations?: boolean;
        showReason?: boolean;
  filters: ReportFilters;
  onChange: (next: ReportFilters) => void;
}) {
  const [periods, setPeriods] = useState<PeriodOption[]>([]);
  const [fiscalYears, setFiscalYears] = useState<FiscalYearOption[]>([]);
  const filtersRef = useRef(filters);
  const onChangeRef = useRef(onChange);
  useEffect(() => {
    filtersRef.current = filters;
    onChangeRef.current = onChange;
  });

  useEffect(() => {
    if (!showFiscalYear) return;
    let cancelled = false;
    fetchFiscalYears().then((years) => {
      if (cancelled) return;
      setFiscalYears(years);
      const current = filtersRef.current;
      const defaultYear = years.find((y) => y.isCurrent);
      if (defaultYear && !current.fromDate && !current.toDate) {
        onChangeRef.current({ ...current, fromDate: defaultYear.fromDate, toDate: defaultYear.toDate });
      }
    });
    return () => {
      cancelled = true;
    };
  }, [showFiscalYear]);

  const selectedFiscalYear =
    fiscalYears.find((y) => y.fromDate === filters.fromDate && y.toDate === filters.toDate)?.periodId ?? "";

  useEffect(() => {
    if (!showPeriod) return;
    let cancelled = false;
    fetchPeriodOptions().then((options) => {
      if (cancelled) return;
      setPeriods(options);
    });
    return () => {
      cancelled = true;
    };
  }, [showPeriod]);

  const periodValue =
    filters.periodId != null && filters.monthId != null
      ? `${filters.periodId}:${filters.monthId}`
            : "";


    // One picker for one level of the hierarchy. `parentIds` narrows the list to the level above.
    const locationPicker = (
        label: string,
        level: LocationLevel,
        value: number[] | undefined,
        parentIds: number[] | undefined,
        onPick: (ids: number[]) => void
    ) => (
        <LookupMultiSelect
            key={level}
            label={label}
            placeholder={`Search ${label.toLowerCase()}…`}
            selected={(value ?? []).map(String)}
            onSelectedChange={(ids) => onPick(ids.map(Number))}
            search={async (q) => {
                const rows = await fetchLocationOptions(level, parentIds ?? [], q);
                return rows.map((r) => ({ key: String(r.id), label: r.name, hint: r.code }));
            }}
        />
    );

  return (
    <div
      className="print:hidden flex flex-wrap items-start gap-3 rounded-xl border px-3 py-2.5"
      style={{ borderColor: "var(--border-hairline)", backgroundColor: "var(--surface-page)" }}
    >
      <span className="text-[11px] font-semibold pt-1.5" style={{ color: "var(--text-muted)" }}>
        Filters
      </span>

      {showPeriod && (
        <label className="flex flex-col gap-1">
          <span className="text-[10px]" style={{ color: "var(--text-muted)" }}>
            Reporting period
          </span>
          <select
            value={periodValue}
            onChange={(e) => {
              if (!e.target.value) {
                onChange({ ...filters, periodId: null, monthId: null });
                return;
              }
              const [periodId, monthId] = e.target.value.split(":").map(Number);
              onChange({ ...filters, periodId, monthId });
            }}
            className="rounded-lg border px-2.5 py-1.5 text-xs min-w-[170px]"
            style={{
              borderColor: "var(--border-hairline)",
              backgroundColor: "var(--surface-1)",
              color: "var(--text-primary)",
            }}
          >
            <option value="">--None--</option>
            {periods.map((p) => (
              <option key={`${p.periodId}:${p.monthId}`} value={`${p.periodId}:${p.monthId}`}>
                {p.label}
              </option>
            ))}
          </select>
        </label>
      )}

      {showFiscalYear && (
        <label className="flex flex-col gap-1">
          <span className="text-[10px]" style={{ color: "var(--text-muted)" }}>
            Fiscal year
          </span>
          <select
            value={selectedFiscalYear}
            onChange={(e) => {
              const year = fiscalYears.find((y) => String(y.periodId) === e.target.value);
              if (year) onChange({ ...filters, fromDate: year.fromDate, toDate: year.toDate });
            }}
            className="rounded-lg border px-2.5 py-1.5 text-xs"
            style={{
              borderColor: "var(--border-hairline)",
              backgroundColor: "var(--surface-1)",
              color: "var(--text-primary)",
            }}
          >
            <option value="">Custom</option>
            {fiscalYears.map((y) => (
              <option key={y.periodId} value={y.periodId}>
                {y.label}
              </option>
            ))}
          </select>
        </label>
      )}

      {showDateRange && (
        <>
          <label className="flex flex-col gap-1">
            <span className="text-[10px]" style={{ color: "var(--text-muted)" }}>
              From
            </span>
            <input
              type="date"
              value={filters.fromDate ?? ""}
              onChange={(e) => onChange({ ...filters, fromDate: e.target.value || null })}
              className="rounded-lg border px-2.5 py-1.5 text-xs"
              style={{
                borderColor: "var(--border-hairline)",
                backgroundColor: "var(--surface-1)",
                color: "var(--text-primary)",
              }}
            />
          </label>
          <label className="flex flex-col gap-1">
            <span className="text-[10px]" style={{ color: "var(--text-muted)" }}>
              To
            </span>
            <input
              type="date"
              value={filters.toDate ?? ""}
              onChange={(e) => onChange({ ...filters, toDate: e.target.value || null })}
              className="rounded-lg border px-2.5 py-1.5 text-xs"
              style={{
                borderColor: "var(--border-hairline)",
                backgroundColor: "var(--surface-1)",
                color: "var(--text-primary)",
              }}
            />
          </label>
        </>
      )}

      <LookupMultiSelect
        label="Warehouse"
        placeholder="Search warehouses…"
        selected={filters.warehouseIds ?? []}
        onSelectedChange={(ids) => onChange({ ...filters, warehouseIds: ids })}
        search={async (q) => {
          const rows = await fetchWarehouseOptions(q);
          return rows.map((r: WarehouseOption) => ({ key: r.id, label: r.name, hint: r.code }));
        }}
      />

       {showProduct && (
          <LookupMultiSelect
            label="Product"
            placeholder="Search products…"
            selected={filters.productIds ?? []}
            onSelectedChange={(ids) => onChange({ ...filters, productIds: ids })}
            search={async (q) => {
              const rows = await fetchProductOptions(q);
              return rows.map((r: ProductOption) => ({ key: r.id, label: r.name, hint: r.code }));
            }}
          />
        )}
         {showReason && (
              <LookupMultiSelect
                  label="Adjustment Reason"
                  placeholder="Search reasons…"
                  selected={filters.adjustmentReasonIds ?? []}
                  onSelectedChange={(ids) => onChange({ ...filters, adjustmentReasonIds: ids })}
                  search={async (q) => {
                      const rows = await fetchAdjustmentReasonOptions(q);
                      return rows.map((r) => ({ key: r.id, label: r.name, hint: r.type }));
                  }}
              />
          )}
          {!showLocations && (
              <LookupMultiSelect
                  label="Region / Province"
                  placeholder="Search regions…"
                  selected={(filters.provinceIds ?? []).map(String)}
                  onSelectedChange={(ids) =>
                      onChange({ ...filters, provinceIds: ids.map((id) => Number(id)) })
                  }
                  search={async (q) => {
                      const rows = await fetchOrganizationOptions(q);
                      return rows.map((r: OrganizationOption) => ({
                          key: String(r.id),
                          label: r.name,
                          hint: r.parent ?? r.code,
                      }));
                  }}
              />
          )}
        </div>
    );
}
      

type LookupItem = { key: string; label: string; hint: string };

function LookupMultiSelect({
  label,
  placeholder,
  selected,
  onSelectedChange,
  search,
}: {
  label: string;
  placeholder: string;
  selected: string[];
  onSelectedChange: (ids: string[]) => void;
  search: (q: string) => Promise<LookupItem[]>;
}) {
  const [query, setQuery] = useState("");
  const [results, setResults] = useState<LookupItem[]>([]);
  const [open, setOpen] = useState(false);
  const [loading, setLoading] = useState(false);

  const [labels, setLabels] = useState<Record<string, string>>({});
  const containerRef = useRef<HTMLDivElement | null>(null);

  const searchRef = useRef(search);

  useEffect(() => {
    searchRef.current = search;
  });

  useEffect(() => {
    if (!open) return;
    let cancelled = false;

    const timer = setTimeout(() => {
      setLoading(true);
      searchRef.current(query).then((rows) => {
        if (cancelled) return;
        setResults(rows);
        setLoading(false);
      });
    }, 250);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [query, open]);

  useEffect(() => {
    if (!open) return;
    function onDocumentClick(event: MouseEvent) {
      if (!containerRef.current?.contains(event.target as Node)) setOpen(false);
    }
    document.addEventListener("mousedown", onDocumentClick);
    return () => document.removeEventListener("mousedown", onDocumentClick);
  }, [open]);

  const summary = useMemo(() => {
    if (selected.length === 0) return "Any";
    if (selected.length === 1) return labels[selected[0]] ?? "1 selected";
    return `${selected.length} selected`;
  }, [selected, labels]);

  function toggle(item: LookupItem) {
    setLabels((prev) => ({ ...prev, [item.key]: item.label }));
    onSelectedChange(
      selected.includes(item.key)
        ? selected.filter((k) => k !== item.key)
        : [...selected, item.key]
    );
  }

  return (
    <div className="flex flex-col gap-1 relative" ref={containerRef}>
      <span className="text-[10px]" style={{ color: "var(--text-muted)" }}>
        {label}
      </span>
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        className="rounded-lg border px-2.5 py-1.5 text-xs text-left min-w-[170px] max-w-[220px] truncate"
        style={{
          borderColor: "var(--border-hairline)",
          backgroundColor: "var(--surface-1)",
          color: selected.length ? "var(--text-primary)" : "var(--text-muted)",
        }}
      >
        {summary}
      </button>

      {open && (
        <div
          className="absolute top-full left-0 mt-1 z-20 w-[280px] rounded-xl border shadow-lg p-2"
          style={{ borderColor: "var(--border-hairline)", backgroundColor: "var(--surface-1)" }}
        >
          <input
            autoFocus
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={placeholder}
            className="w-full rounded-lg border px-2 py-1.5 text-xs mb-1.5"
            style={{
              borderColor: "var(--border-hairline)",
              backgroundColor: "var(--surface-page)",
              color: "var(--text-primary)",
            }}
          />
          {selected.length > 0 && (
            <button
              type="button"
              onClick={() => onSelectedChange([])}
              className="text-[11px] mb-1.5 underline"
              style={{ color: "var(--text-muted)" }}
            >
              Clear {selected.length}
            </button>
          )}
          <div className="max-h-[220px] overflow-y-auto flex flex-col">
            {loading && (
              <span className="text-[11px] px-1 py-2" style={{ color: "var(--text-muted)" }}>
                Searching…
              </span>
            )}
            {!loading && results.length === 0 && (
              <span className="text-[11px] px-1 py-2" style={{ color: "var(--text-muted)" }}>
                No matches.
              </span>
            )}
            {!loading &&
               //results.map((item) => (
              results.filter((r, i, all) => all.findIndex((x) => x.key === r.key) === i).map((item) => (
                <label
                  key={item.key}
                  className="flex items-start gap-2 px-1 py-1 cursor-pointer text-xs rounded-md hover:opacity-80"
                  style={{ color: "var(--text-primary)" }}
                >
                  <input
                    type="checkbox"
                    className="mt-0.5"
                    checked={selected.includes(item.key)}
                    onChange={() => toggle(item)}
                  />
                  <span className="flex flex-col leading-tight">
                    <span>{item.label}</span>
                    <span className="text-[10px]" style={{ color: "var(--text-muted)" }}>
                      {item.hint}
                    </span>
                  </span>
                </label>
              ))}
          </div>
        </div>
      )}
    </div>
  );
}
