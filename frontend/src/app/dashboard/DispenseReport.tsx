"use client";

import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
  describeApiError,
  fetchDispenseReportData,
  type DispenseData,
  type DispenseLine,
  type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";

const COLUMNS: Array<{ key: keyof DispenseLine; label: string; numeric?: boolean; date?: boolean }> = [
  { key: "businessUnitName", label: "Facility Name" },
  { key: "description", label: "Description" },
  { key: "dispenseNo", label: "Dispense No" },
  { key: "dispenseDate", label: "Dispense Date", date: true },
  { key: "productDesc", label: "Product Description" },
  { key: "batchNo", label: "Batch No" },
  { key: "expiryDate", label: "Expiry Date", date: true },
  { key: "vvmStage", label: "VVM Stage" },
  { key: "dispenseQty", label: "Dispense Quantity", numeric: true },
  { key: "uom", label: "UOM" },
];

function quantity(value: number | string | null): string {
  if (typeof value !== "number") return String(value ?? "");
  return value.toLocaleString(undefined, {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
  });
}

function shortDate(iso: string | null): string {
  if (!iso) return "";
  const [y, m, d] = iso.split("-");
  return `${m}/${d}/${y}`;
}

function slashDate(iso: string): string {
  return iso.replaceAll("-", "/");
}

function extractedNow(): string {
  const now = new Date();
  const pad = (n: number) => String(n).padStart(2, "0");
  return (
    `${now.getFullYear()}/${pad(now.getMonth() + 1)}/${pad(now.getDate())} ` +
    `${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`
  );
}

function cell(line: DispenseLine, col: (typeof COLUMNS)[number]): string {
  const value = line[col.key];
  if (col.numeric) return quantity(value as number | string | null);
  if (col.date) return shortDate(value as string | null) || "N/A";
  return String(value ?? "");
}

export function DispenseReport({
  run,
  page,
  onPageChange,
}: {
  run: { templateId: number | null; filters: ReportFilters } | null;
  page: number;
  onPageChange: (page: number) => void;
}) {
  const requestKey = JSON.stringify({ run, page });
  const [loaded, setLoaded] = useState<
    { key: string; data: DispenseData | null; error: string | null } | null
  >(null);

  useEffect(() => {
    if (!run) return;
    let cancelled = false;
    fetchDispenseReportData(run.templateId, run.filters, page)
      .then((data) => {
        if (cancelled) return;
        setLoaded({ key: requestKey, data, error: null });
      })
      .catch((err) => {
        if (cancelled) return;
        setLoaded({ key: requestKey, data: null, error: describeApiError(err) });
      });
    return () => {
      cancelled = true;
    };
  }, [run, page, requestKey]);

  const settled = loaded?.key === requestKey;
  const loading = run !== null && !settled;
  const pagination = settled ? (loaded?.data?.pagination ?? null) : null;
  const period = settled ? (loaded?.data?.period ?? null) : null;
  const rows = settled ? (loaded?.data?.items ?? []) : [];
  const firstRowNumber = pagination ? (pagination.page - 1) * pagination.perPage + 1 : 1;
  const error = settled ? (loaded?.error ?? null) : null;

  const [exporting, setExporting] = useState(false);

  async function exportPdf(mode: "save" | "print" = "save") {
    if (!run || exporting) return;
    setExporting(true);
    try {
      const allRows: DispenseLine[] = [];
      let exportPeriod = period;
      let nextPage = 1;
      let totalPages = 1;
      do {
        const chunk = await fetchDispenseReportData(run.templateId, run.filters, nextPage, 2000);
        allRows.push(...chunk.items);
        exportPeriod = chunk.period ?? exportPeriod;
        totalPages = chunk.pagination?.totalPages ?? 1;
        nextPage += 1;
      } while (nextPage <= totalPages);

      const numbered = allRows.map((line, i) => ({ line, sn: i + 1 }));
      await downloadReportPdf<{ line: DispenseLine; sn: number }>({
        title: "Commodity Dispense Report",
        subtitle: exportPeriod
          ? `From : ${slashDate(exportPeriod.from_date)}     To : ${slashDate(exportPeriod.to_date)}`
          : undefined,
        extractedLine: `Report Extracted Date : ${extractedNow()}`,
        mode,
        fileName: "commodity-dispense",
        fontSize: 5.5,
        columns: [
          { label: "SN", value: (r) => String(r.sn) },
          ...COLUMNS.map((col) => ({
            label: col.label,
            value: (r: { line: DispenseLine; sn: number }) => cell(r.line, col),
            numeric: col.numeric,
          })),
        ],
        groups: [{ headerFields: [], rows: numbered }],
      });
    } finally {
      setExporting(false);
    }
  }

  // CSV carries the same rows as the PDF: every page in scope, not just the page on screen.
  async function exportCsv(format: ExportFormat = "csv") {
    if (!run || exporting) return;
    setExporting(true);
    try {
      const allRows: DispenseLine[] = [];
      let nextPage = 1;
      let totalPages = 1;
      do {
        const chunk = await fetchDispenseReportData(run.templateId, run.filters, nextPage, 2000);
        allRows.push(...chunk.items);
        totalPages = chunk.pagination?.totalPages ?? 1;
        nextPage += 1;
      } while (nextPage <= totalPages);

      downloadReportCsv<DispenseLine>({
        format,
        fileName: "commodity-dispense",
        rows: allRows,
        columns: COLUMNS.map((col) => ({ label: col.label, value: (l) => cell(l, col) })),
      });
    } finally {
      setExporting(false);
    }
  }

  const [dismissedEmptyKey, setDismissedEmptyKey] = useState<string | null>(null);
  const emptyKey = settled && error === null && run !== null && rows.length === 0 ? requestKey : null;

  return (
    <>
      <NoRecordsDialog
        open={emptyKey !== null && emptyKey !== dismissedEmptyKey}
        onClose={() => setDismissedEmptyKey(emptyKey)}
      />
      {rows.length > 0 && (
        <div className="print:hidden flex justify-end pb-2">
          <button
            type="button"
            onClick={() => exportPdf()}
            disabled={exporting}
            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={{
              borderColor: "var(--series-1)",
              color: "var(--series-1)",
              backgroundColor: "var(--hue-teal-soft)",
            }}
          >
            {exporting ? "Preparing…" : "Download PDF"}
          </button>
          <button
            type="button"
            onClick={() => exportCsv()}
            disabled={exporting}
            className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={{
              borderColor: "var(--series-1)",
              color: "var(--series-1)",
              backgroundColor: "var(--hue-teal-soft)",
            }}
          >
            Download CSV
          </button>
          <button
            type="button"
            onClick={() => exportCsv("xlsx")}
            disabled={exporting}
            className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={{
              borderColor: "var(--series-1)",
              color: "var(--series-1)",
              backgroundColor: "var(--hue-teal-soft)",
            }}
          >
            Download Excel
          </button>
          <button
            type="button"
            onClick={() => exportPdf("print")}
            disabled={exporting}
            className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={{
              borderColor: "var(--series-1)",
              color: "var(--series-1)",
              backgroundColor: "var(--hue-teal-soft)",
            }}
          >
            Print
          </button>
        </div>
      )}
      <div className="overflow-x-auto rounded-xl border" style={{ borderColor: "var(--border-hairline)" }}>
        {period && (
          <div className="px-3 pt-2.5 text-[11px]" style={{ color: "var(--text-muted)" }}>
            From: {shortDate(period.from_date)} To: {shortDate(period.to_date)}
          </div>
        )}
        <table className="w-full text-xs rows-violet">
          <thead>
            <tr style={{ backgroundColor: "var(--hue-violet-soft)" }}>
              <th
                className="px-3 py-2 text-right font-semibold whitespace-nowrap"
                style={{ color: "var(--text-secondary)" }}
              >
                SN
              </th>
              {COLUMNS.map((col) => (
                <th
                  key={col.key}
                  className={`px-3 py-2 font-semibold whitespace-nowrap ${col.numeric ? "text-right" : "text-left"}`}
                  style={{ color: "var(--hue-violet)" }}
                >
                  {col.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y" style={{ borderColor: "var(--border-hairline)" }}>
            {rows.length === 0 && (
              <tr>
                <td colSpan={COLUMNS.length + 1} className="p-0">
                  <div
                    className="sticky left-0 px-3 py-6"
                    style={{ color: "var(--text-muted)", maxWidth: "100vw" }}
                  >
                    {loading
                      ? "Loading… this report reads every dispense transaction and can take a little while."
                      : error
                        ? error
                        : run === null
                          ? "Choose a scope above, then press Generate."
                          : "No dispense data for this scope."}
                  </div>
                </td>
              </tr>
            )}
            {rows.map((line, i) => (
              <tr className="striped" key={`${line.dispenseNo}-${line.productCode}-${line.batchNo}-${i}`}>
                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                  {firstRowNumber + i}
                </td>
                {COLUMNS.map((col) => (
                  <td
                    key={col.key}
                    className={`px-3 py-2 whitespace-nowrap ${col.numeric ? "text-right" : "text-left"}`}
                    style={{ color: "var(--text-primary)" }}
                  >
                    {cell(line, col)}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
        <ReportPager pagination={pagination} loading={loading} onPageChange={onPageChange} />
      </div>
    </>
  );
}
