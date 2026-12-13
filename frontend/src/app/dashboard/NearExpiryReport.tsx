"use client";

import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
  describeApiError,
  fetchNearExpiryReportData,
  type NearExpiryData,
  type NearExpiryLine,
  type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";

const BUCKETS: Array<{ key: keyof NearExpiryLine; label: string }> = [
  { key: "expiringIn1Months", label: "1 Month" },
  { key: "expiringIn3Months", label: "3 Months" },
  { key: "expiringIn6Months", label: "6 Months" },
  { key: "expiringIn9Months", label: "9 Months" },
  { key: "expiringIn12Months", label: "12 Months" },
  { key: "expiringIn24Months", label: "24 Months" },
  { key: "expiringIn36Months", label: "36 Months" },
  { key: "expiringIn36PlusMonths", label: "36+ Months" },
];

function money(value: number): string {
  return value.toLocaleString(undefined, {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
}

function shortDate(iso: string | null): string {
  if (!iso) return "";
  const [y, m, d] = iso.split("-");
  return `${m}/${d}/${y}`;
}

// Columns shared by the Download PDF and the Download CSV, so both carry the same values.
const EXPORT_COLUMNS: Array<{ label: string; value: (r: NearExpiryLine) => string; numeric?: boolean }> = [
  { label: "Warehouse Name", value: (r) => String(r.warehouseName ?? "") },
  { label: "Product Description", value: (r) => String(r.productDesc ?? "") },
  { label: "BatchNo", value: (r) => String(r.batchNo ?? "") },
  { label: "Expiry Date", value: (r) => shortDate(r.expiryDate) },
  { label: "VVM Stage", value: (r) => String(r.vvmStage ?? "") },
  { label: "Qty", value: (r) => r.stockBalance.toLocaleString(), numeric: true },
  { label: "Unit Cost", value: (r) => money(r.unitCost), numeric: true },
  { label: "Total Cost", value: (r) => money(r.totalValue), numeric: true },
  ...BUCKETS.map((b) => ({
    label: b.label,
    value: (r: NearExpiryLine) => (r[b.key] as number).toLocaleString(),
    numeric: true,
  })),
];

export function NearExpiryReport({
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
    { key: string; data: NearExpiryData | null; error: string | null } | null
  >(null);

  useEffect(() => {
    if (!run) return;
    let cancelled = false;
    fetchNearExpiryReportData(run.templateId, run.filters, page)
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
  const extractedOn = settled ? (loaded?.data?.extractedOn ?? null) : null;
  const rows = settled ? (loaded?.data?.items ?? []) : [];
  const firstRowNumber = pagination ? (pagination.page - 1) * pagination.perPage + 1 : 1;
  const error = settled ? (loaded?.error ?? null) : null;

  function exportPdf(mode: "save" | "print" = "save") {

    const first = rows[0];
    return downloadReportPdf<NearExpiryLine>({
      title: "Near Expiry Report",
      mode,
      fileName: "near-expiry",
      columns: EXPORT_COLUMNS,
      groups: [
        {
          headerFields: [
            { label: "Province", value: String(first?.province ?? "") },
            { label: "District", value: String(first?.district ?? "") },
            { label: "Warehouse Name", value: String(first?.warehouseName ?? "") },
          ],
          rows,
        },
      ],
    });
  }

  // CSV mirrors the Download PDF for this report: the rows currently on screen.
  function exportCsv(format: ExportFormat = "csv") {
    downloadReportCsv<NearExpiryLine>({
      format,
      fileName: "near-expiry",
      rows,
      columns: EXPORT_COLUMNS.map(({ label, value }) => ({ label, value })),
    });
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
            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={{
              borderColor: "var(--series-1)",
              color: "var(--series-1)",
              backgroundColor: "var(--hue-teal-soft)",
            }}
          >
            Download PDF
          </button>
          <button
            type="button"
            onClick={() => exportCsv()}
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
      {extractedOn && (
        <div className="px-3 pt-2.5 text-[11px]" style={{ color: "var(--text-muted)" }}>
          Report Extracted Date: {shortDate(extractedOn)}
        </div>
      )}

      <table className="w-full text-xs rows-amber">
        <thead>
          <tr style={{ backgroundColor: "var(--hue-amber-soft)" }}>
            {["SN", "WarehouseName", "Product Description", "BatchNo", "Expiry Date", "VVM Stage", "Qty", "Unit Cost", "Total Cost"].map(
              (col) => (
                <th
                  key={col}
                  rowSpan={2}
                  className="text-left font-semibold px-3 py-2 whitespace-nowrap align-bottom"
                  style={{ color: "var(--hue-amber)" }}
                >
                  {col}
                </th>
              )
            )}
            <th
              colSpan={BUCKETS.length}
              className="text-center font-semibold px-3 py-2 whitespace-nowrap border-l"
              style={{ color: "var(--text-secondary)", borderColor: "var(--border-hairline)" }}
            >
              Quantity Expiring in
            </th>
          </tr>
          <tr style={{ backgroundColor: "var(--hue-amber-soft)" }}>
            {BUCKETS.map((b, i) => (
              <th
                key={b.key}
                className={`text-right font-semibold px-3 py-2 whitespace-nowrap${i === 0 ? " border-l" : ""}`}
                style={{ color: "var(--hue-amber)", borderColor: "var(--border-hairline)" }}
              >
                {b.label}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y" style={{ borderColor: "var(--border-hairline)" }}>
          {rows.length === 0 && (
            <tr>
              <td colSpan={9 + BUCKETS.length} className="p-0">
                <div
                  className="sticky left-0 px-3 py-6"
                  style={{ color: "var(--text-muted)", maxWidth: "100vw" }}
                >
                  {loading
                  ? "Loading…"
                  : error
                    ? error
                    : run === null
                      ? "Choose a scope above, then press Generate."
                      : "No near expiry data for this scope."}
                </div>
              </td>
            </tr>
          )}
          {rows.map((line, i) => (
            <tr className="striped" key={`${line.productId}-${line.warehouseId}-${line.batchNo}-${i}`}>
              <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                {firstRowNumber + i}
              </td>
              <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-primary)" }}>
                {line.warehouseName}
              </td>
              <td className="px-3 py-2 min-w-[220px]" style={{ color: "var(--text-primary)" }}>
                {line.productDesc}
              </td>
              <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>
                {line.batchNo}
              </td>
              <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>
                {shortDate(line.expiryDate)}
              </td>
              <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>
                {line.vvmStage}
              </td>
              <td className="px-3 py-2 text-right font-medium" style={{ color: "var(--text-primary)" }}>
                {line.stockBalance.toLocaleString()}
              </td>
              <td className="px-3 py-2 text-right whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>
                {money(line.unitCost)}
              </td>
              <td className="px-3 py-2 text-right whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>
                {money(line.totalValue)}
              </td>
              {BUCKETS.map((b, bi) => {
                const value = line[b.key] as number;
                return (
                  <td
                    key={b.key}
                    className={`px-3 py-2 text-right${bi === 0 ? " border-l" : ""}`}
                    style={{
                      borderColor: "var(--border-hairline)",
                      color: value > 0 ? "var(--text-primary)" : "var(--text-muted)",
                      fontWeight: value > 0 ? 600 : 400,
                    }}
                  >
                    {value.toLocaleString()}
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>

        <ReportPager pagination={pagination} loading={loading} onPageChange={onPageChange} />
      </div>
    </>
  );
}
