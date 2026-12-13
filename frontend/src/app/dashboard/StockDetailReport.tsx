"use client";

import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
  describeApiError,
  fetchStockDetailReportData,
  type ReportFilters,
  type StockDetailData,
  type StockDetailLine,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";


const COLUMNS: Array<{ key: keyof StockDetailLine; label: string; numeric?: boolean; date?: boolean }> = [
  { key: "transactionDate", label: "Transaction Date", date: true },
  { key: "transactionType", label: "Transaction Type" },
  { key: "transactionNo", label: "Transaction No" },
  { key: "productCode", label: "Product Code" },
  { key: "productDesc", label: "Product Description" },
  { key: "warehouseName", label: "Warehouse Name" },
  { key: "binCode", label: "Bin Code" },
  { key: "batchNo", label: "Batch No" },
  { key: "expiryDate", label: "Expiry Date", date: true },
  { key: "uom", label: "UOM" },
  { key: "receivedQty", label: "Qty Received", numeric: true },
  { key: "issuedQty", label: "Qty Issued", numeric: true },
  { key: "balanceQty", label: "Balance Qty", numeric: true },
  { key: "unitCost", label: "Unit Cost", numeric: true },
  { key: "stockValue", label: "Stock Value", numeric: true },
  { key: "batchQcStatus", label: "QC Status" },
  { key: "againstName", label: "Against Name" },
  { key: "programmeName", label: "Programme Name" },
  { key: "ptrNo", label: "PTR No" },
  { key: "risNo", label: "RIS No" },
  { key: "blNo", label: "BL No" },
  { key: "contractNo", label: "Contract No" },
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

export function StockDetailReport({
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
    { key: string; data: StockDetailData | null; error: string | null } | null
  >(null);

  useEffect(() => {
    if (!run) return;
    let cancelled = false;
    fetchStockDetailReportData(run.templateId, run.filters, page)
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

  function exportPdf(mode: "save" | "print" = "save") {
    const first = rows[0];
    return downloadReportPdf<StockDetailLine>({
      title: "Stock Detail Report",
      mode,
      fileName: "stock-detail",
      fontSize: 5.5,
      columns: COLUMNS.map((col) => ({
        label: col.label,
        value: (r: StockDetailLine) => {
          const v = r[col.key];
          if (col.numeric) return money(v as number);
          if (col.date) return shortDate(v as string | null);
          return String(v ?? "");
        },
        numeric: col.numeric,
      })),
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
    downloadReportCsv<StockDetailLine>({
      format,
      fileName: "stock-detail",
      rows,
      columns: COLUMNS.map((col) => ({
        label: col.label,
        value: (r: StockDetailLine) => {
          const v = r[col.key];
          if (col.numeric) return money(v as number);
          if (col.date) return shortDate(v as string | null);
          return String(v ?? "");
        },
      })),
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
        {period && (
          <div className="px-3 pt-2.5 text-[11px]" style={{ color: "var(--text-muted)" }}>
            From: {shortDate(period.from_date)} To: {shortDate(period.to_date)}
          </div>
        )}
        <table className="w-full text-xs rows-sky">
          <thead>
            <tr style={{ backgroundColor: "var(--hue-sky-soft)" }}>
              <th
                className="px-3 py-2 text-right font-semibold whitespace-nowrap"
                style={{ color: "var(--text-secondary)" }}
              >
                #
              </th>
              {COLUMNS.map((col) => (
                <th
                  key={col.key}
                  className={`px-3 py-2 font-semibold whitespace-nowrap ${col.numeric ? "text-right" : "text-left"}`}
                  style={{ color: "var(--hue-sky)" }}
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
                    ? "Loading… this report walks every stock transaction and can take a few minutes."
                    : error
                      ? error
                      : run === null
                        ? "Choose a scope above, then press Generate."
                        : "No stock detail data for this scope."}
                  </div>
                </td>
              </tr>
            )}
            {rows.map((line, i) => (
              <tr className="striped" key={`${line.transactionNo}-${line.productCode}-${line.batchNo}-${i}`}>
                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                  {firstRowNumber + i}
                </td>
                {COLUMNS.map((col) => {
                  const value = line[col.key];
                  return (
                    <td
                      key={col.key}
                      className={`px-3 py-2 whitespace-nowrap ${col.numeric ? "text-right" : "text-left"}`}
                      style={{ color: "var(--text-primary)" }}
                    >
                      {col.numeric
                        ? money(value as number)
                        : col.date
                          ? shortDate(value as string | null)
                          : String(value ?? "")}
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
