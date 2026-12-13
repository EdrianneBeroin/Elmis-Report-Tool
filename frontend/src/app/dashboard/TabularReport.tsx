"use client";

import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
  describeApiError,
  fetchTabularReportData,
  type ReportFilters,
  type TabularData,
  type TabularRow,
  type TabularVariant,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";

type Column = { key: string; label: string; numeric?: boolean; date?: boolean; percent?: boolean };

const RECEIVE_HEAD: Column[] = [
  { key: "requestingWarehouse", label: "Requesting Facility" },
  { key: "requisitionNo", label: "Requisition No" },
  { key: "requisitionDate", label: "Requisition Date", date: true },
  { key: "requisitionType", label: "Requisition Type" },
  { key: "productCode", label: "Product Code" },
  { key: "productDesc", label: "Product Description" },
];

const RECEIVE_TAIL: Column[] = [
  { key: "issuingWarehouse", label: "Issuing Warehouse" },
  { key: "issueNo", label: "Issue No" },
  { key: "issueDate", label: "Issue Date", date: true },
  { key: "receiptNo", label: "Receipt No" },
  { key: "receiptDate", label: "Receipt Date", date: true },
  { key: "status", label: "Status" },
  { key: "inTransitDays", label: "In-transit Days", numeric: true },
];

const VARIANTS: Record<
  TabularVariant,
  { title: string; fileName: string; loadingNote: string; columns: Column[] }
> = {
  "in-transit": {
    title: "In-Transit Commodity Detail Report",
    fileName: "in-transit-commodity-detail",
    loadingNote: "this report reads every issue still awaiting receipt",
    columns: [
      { key: "docNo", label: "Issue No" },
      { key: "issuingWarehouseName", label: "Issuing Warehouse" },
      { key: "receivingWarehouseName", label: "Receiving Warehouse" },
      { key: "productCode", label: "Product Code" },
      { key: "productDesc", label: "Product Description" },
      { key: "uom", label: "UOM" },
      { key: "batchNo", label: "Batch No" },
      { key: "expiryDate", label: "Expiry Date", date: true },
      { key: "quantity", label: "Quantity", numeric: true },
      { key: "programmeName", label: "Programme" },
    ],
  },
  "requisition-summary": {
    title: "Requisition Summary Report",
    fileName: "requisition-summary",
    loadingNote: "this report reads every requisition in the date range",
    columns: [
      { key: "transactionNo", label: "Transaction No" },
      { key: "transactionDate", label: "Transaction Date", date: true },
      { key: "requisitionType", label: "Requisition Type" },
      { key: "facilityName", label: "Requesting Facility" },
      { key: "issuingWarehouseName", label: "Issuing Warehouse" },
      { key: "receivingWarehouseName", label: "Receiving Warehouse" },
      { key: "priority", label: "Priority" },
      { key: "docStatus", label: "Doc Status" },
      { key: "healthFacilityType", label: "Health Facility Type" },
      { key: "programmeCode", label: "Programme Code" },
      { key: "programmeName", label: "Programme Name" },
    ],
  },
  "pending-receive": {
    title: "Commodity Receive Status",
    fileName: "commodity-receive-status",
    loadingNote: "this report reads every requisition, issue and receipt",
    columns: [
      ...RECEIVE_HEAD,
      { key: "programmeName", label: "Programme" },
      { key: "requestedQty", label: "Requested Qty", numeric: true },
      { key: "receivedQty", label: "Received Qty", numeric: true },
      ...RECEIVE_TAIL,
    ],
  },
  "dispose-detail": {
    title: "Commodity Dispose Detail",
    fileName: "commodity-dispose-detail",
    loadingNote: "this report reads every disposal posted in the date range",
    columns: [
      { key: "disposalNo", label: "Disposal No." },
      { key: "disposeDate", label: "Dispose Date", date: true },
      { key: "facilityName", label: "Facility" },
      { key: "warehouseName", label: "Quarantine Warehouse" },
      { key: "productCode", label: "Product Code" },
      { key: "productDesc", label: "Product Description" },
      { key: "uom", label: "UOM" },
      { key: "batchNo", label: "Batch No" },
      { key: "expiryDate", label: "Expiry Date", date: true },
      { key: "qty", label: "Qty", numeric: true },
      { key: "disposeReason", label: "Disposed Reason" },
      { key: "programmeCode", label: "Programme Code" },
      { key: "programmeName", label: "Programme Name" },
    ],
  },
  "batch-wise-statement": {
    title: "Batch Wise Statement",
    fileName: "batch-wise-statement",
    loadingNote: "this report works out opening balances from every earlier transaction",
    columns: [
      { key: "transactionDate", label: "Transaction Date", date: true },
      { key: "transactionType", label: "Transaction Type" },
      { key: "transactionNo", label: "Transaction No" },
      { key: "productCode", label: "Product Code" },
      { key: "productDesc", label: "Product Description" },
      { key: "warehouseName", label: "Warehouse Name" },
      { key: "uom", label: "UOM" },
      { key: "batchNo", label: "Batch No" },
      { key: "expiryDate", label: "Expiry Date", date: true },
      { key: "sourceDoc", label: "Source Doc" },
      { key: "sourceReferenceDoc", label: "Source Reference Doc" },
      { key: "receivedQty", label: "Received Qty", numeric: true },
      { key: "issuedQty", label: "Issued Qty", numeric: true },
      { key: "balanceQty", label: "Balance Qty", numeric: true },
      { key: "remark", label: "Remark" },
    ],
  },
  "receive-status": {
    title: "Commodity Receive Status Detailed",
    fileName: "commodity-receive-status-detailed",
    loadingNote: "this report reads every requisition, issue and receipt",
    columns: [
      ...RECEIVE_HEAD,
      { key: "requestedQty", label: "Requested Qty", numeric: true },
      { key: "receivedQty", label: "Received Qty", numeric: true },
      { key: "balanceQty", label: "Balance Qty", numeric: true },
      { key: "orderFillRate", label: "Order Fill Rate", numeric: true, percent: true },
      ...RECEIVE_TAIL,
    ],
  },
};

function quantity(value: number | null): string {
  if (value === null) return "";
  return value.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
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

function cell(row: TabularRow, col: Column): string {
  const value = row[col.key] ?? null;
  if (col.percent) return typeof value === "number" ? `${quantity(value)}%` : "";
  if (col.numeric) return typeof value === "number" ? quantity(value) : "";
  if (col.date) return shortDate(value as string | null) || "N/A";
  return String(value ?? "");
}

export function TabularReport({
  variant,
  run,
  page,
  onPageChange,
}: {
  variant: TabularVariant;
  run: { templateId: number | null; filters: ReportFilters } | null;
  page: number;
  onPageChange: (page: number) => void;
}) {
  const config = VARIANTS[variant];
  const requestKey = JSON.stringify({ variant, run, page });
  const [loaded, setLoaded] = useState<
    { key: string; data: TabularData | null; error: string | null } | null
  >(null);

  useEffect(() => {
    if (!run) return;
    let cancelled = false;
    fetchTabularReportData(variant, run.templateId, run.filters, page)
      .then((data) => {
        if (!cancelled) setLoaded({ key: requestKey, data, error: null });
      })
      .catch((err) => {
        if (!cancelled) setLoaded({ key: requestKey, data: null, error: describeApiError(err) });
      });
    return () => {
      cancelled = true;
    };
  }, [variant, run, page, requestKey]);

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
      const allRows: TabularRow[] = [];
      let exportPeriod = period;
      let nextPage = 1;
      let totalPages = 1;
      do {
        const chunk = await fetchTabularReportData(variant, run.templateId, run.filters, nextPage, 2000);
        allRows.push(...chunk.items);
        exportPeriod = chunk.period ?? exportPeriod;
        totalPages = chunk.pagination?.totalPages ?? 1;
        nextPage += 1;
      } while (nextPage <= totalPages);

      const numbered = allRows.map((row, i) => ({ row, sn: i + 1 }));
      await downloadReportPdf<{ row: TabularRow; sn: number }>({
        title: config.title,
        subtitle: exportPeriod
          ? `From : ${slashDate(exportPeriod.from_date)}     To : ${slashDate(exportPeriod.to_date)}`
          : undefined,
        extractedLine: `Report Extracted Date : ${extractedNow()}`,
        mode,
        fileName: config.fileName,
        fontSize: config.columns.length > 12 ? 5 : 5.5,
        columns: [
          { label: "SN", value: (r) => String(r.sn) },
          ...config.columns.map((col) => ({
            label: col.label,
            value: (r: { row: TabularRow; sn: number }) => cell(r.row, col),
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
      const allRows: TabularRow[] = [];
      let nextPage = 1;
      let totalPages = 1;
      do {
        const chunk = await fetchTabularReportData(variant, run.templateId, run.filters, nextPage, 2000);
        allRows.push(...chunk.items);
        totalPages = chunk.pagination?.totalPages ?? 1;
        nextPage += 1;
      } while (nextPage <= totalPages);

      downloadReportCsv<TabularRow>({
        format,
        fileName: config.fileName,
        rows: allRows,
        columns: config.columns.map((col) => ({ label: col.label, value: (r) => cell(r, col) })),
      });
    } finally {
      setExporting(false);
    }
  }

  const [dismissedEmptyKey, setDismissedEmptyKey] = useState<string | null>(null);
  const emptyKey = settled && error === null && run !== null && rows.length === 0 ? requestKey : null;

  const buttonStyle = {
    borderColor: "var(--series-1)",
    color: "var(--series-1)",
    backgroundColor: "var(--hue-teal-soft)",
  };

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
            style={buttonStyle}
          >
            {exporting ? "Preparing…" : "Download PDF"}
          </button>
          <button
            type="button"
            onClick={() => exportCsv()}
            disabled={exporting}
            className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={buttonStyle}
          >
            Download CSV
          </button>
          <button
            type="button"
            onClick={() => exportCsv("xlsx")}
            disabled={exporting}
            className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={buttonStyle}
          >
            Download Excel
          </button>
          <button
            type="button"
            onClick={() => exportPdf("print")}
            disabled={exporting}
            className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={buttonStyle}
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
              {config.columns.map((col) => (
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
                <td colSpan={config.columns.length + 1} className="p-0">
                  <div
                    className="sticky left-0 px-3 py-6"
                    style={{ color: "var(--text-muted)", maxWidth: "100vw" }}
                  >
                    {loading
                      ? `Loading… ${config.loadingNote} and can take a little while.`
                      : error
                        ? error
                        : run === null
                          ? "Choose a scope above, then press Generate."
                          : "No data for this scope."}
                  </div>
                </td>
              </tr>
            )}
            {rows.map((row, i) => (
              <tr className="striped" key={`${firstRowNumber + i}`}>
                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                  {firstRowNumber + i}
                </td>
                {config.columns.map((col) => (
                  <td
                    key={col.key}
                    className={`px-3 py-2 whitespace-nowrap ${col.numeric ? "text-right" : "text-left"}`}
                    style={{ color: "var(--text-primary)" }}
                  >
                    {cell(row, col)}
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
