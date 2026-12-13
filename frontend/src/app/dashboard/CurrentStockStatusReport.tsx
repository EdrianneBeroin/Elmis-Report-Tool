"use client";

import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
  describeApiError,
  fetchCurrentStockStatusReportData,
  type ReportFilters,
  type ReportPagination,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";

type StockStatusLineItem = {
  productId: string;
  productCode: string;
  productDesc: string;
  isVaccine: boolean;
  batchNo: string;
  lotNo: string;
  warehouseId: string;
  warehouseCode: string;
  warehouseName: string;
  productGroupId: string;
  productGroup: string;
  uom: string;
  balanceQty: number;
  programmeCode: string;
  programmeName: string;
  sdpId: string;
  sdp: string;
  sdpEng: string;
  llgId: string;
  llg: string;
  llgEng: string;
  districtId: string;
  district: string;
  districtEng: string;
  provinceId: string;
  province: string;
  provinceEng: string;
  healthFacility: string;
  presentationDose: string;
  vaccine: string;
  quantityInDoses: number;
  expiryDate: string;
  warehouseTypeId: string;
  warehouseType: string;
  sourceReferenceDoc: string;
  sourceDoc: string;
  qcPendingQuantity: number;
  qcPassedQuantity: number;
  qcFailedQuantity: number;
  reservedQuantity: number;
  availableForAllocationQuantity: number;
  damagedQuantity: number;
  quarantineQuantity: number;
  qcStatus: string;
};

const STOCK_STATUS_HEADER: Array<{ label: string; key: keyof StockStatusLineItem }> = [
  { label: "Region", key: "provinceEng" },
  { label: "Province", key: "districtEng" },
  { label: "City/Municipality", key: "llgEng" },
  { label: "Health Facility", key: "sdpEng" },
  { label: "Warehouse Name", key: "warehouseName" },
];

const STOCK_STATUS_COLUMNS: Array<{ label: string; key: keyof StockStatusLineItem; numeric?: boolean }> = [
  { label: "Product Code", key: "productCode" },
  { label: "Product Description", key: "productDesc" },
  { label: "Programme", key: "programmeName" },
  { label: "Qty", key: "balanceQty", numeric: true },
  { label: "UOM", key: "uom" },
];

function StockStatusGroupHeader({ item }: { item: StockStatusLineItem }) {
  return (
    <div className="px-3 pt-3 pb-2 text-[11px] leading-relaxed">
      {STOCK_STATUS_HEADER.map((f) => (
        <div key={f.label}>
          <span className="font-bold" style={{ color: "var(--text-primary)" }}>
            {f.label}:
          </span>{" "}
          <span style={{ color: "var(--text-secondary)" }}>{String(item[f.key] ?? "")}</span>
        </div>
      ))}
    </div>
  );
}

function groupStockStatusByWarehouse(
  items: StockStatusLineItem[]
): Array<{ key: string; header: StockStatusLineItem; rows: StockStatusLineItem[] }> {
  const groups: Array<{ key: string; header: StockStatusLineItem; rows: StockStatusLineItem[] }> = [];
  for (const item of items) {
    const key = `${item.warehouseCode}|${item.warehouseName}`;
    const last = groups[groups.length - 1];
    if (last && last.key === key) {
      last.rows.push(item);
    } else {
      groups.push({ key, header: item, rows: [item] });
    }
  }
  return groups;
}

function cellValue(r: StockStatusLineItem, c: (typeof STOCK_STATUS_COLUMNS)[number]): string {
  return c.numeric ? (r[c.key] as number).toLocaleString() : String(r[c.key] ?? "");
}

function downloadStockStatusPdf(items: StockStatusLineItem[], mode: "save" | "print" = "save") {
  return downloadReportPdf<StockStatusLineItem>({
    title: "Current Stock Status Report",
    fileName: "current-stock-status",
    mode,
    columns: STOCK_STATUS_COLUMNS.map((c) => ({
      label: c.label,
      value: (r: StockStatusLineItem) => cellValue(r, c),
      numeric: c.numeric,
    })),
    groups: groupStockStatusByWarehouse(items).map((g) => ({
      headerFields: STOCK_STATUS_HEADER.map((f) => ({
        label: f.label,
        value: String(g.header[f.key] ?? ""),
      })),
      rows: g.rows,
    })),
  });
}

// A CSV has no group headers, so the warehouse's Region/Province/City/Facility/Warehouse go on every
// row as leading columns, followed by the product columns. Same rows as the PDF (the page on screen).
function downloadStockStatusCsv(items: StockStatusLineItem[], format: ExportFormat = "csv") {
  downloadReportCsv<StockStatusLineItem>({
    format,
    fileName: "current-stock-status",
    rows: items,
    includeSerial: false,
    columns: [
      ...STOCK_STATUS_HEADER.map((f) => ({
        label: f.label,
        value: (r: StockStatusLineItem) => String(r[f.key] ?? ""),
      })),
      ...STOCK_STATUS_COLUMNS.map((c) => ({
        label: c.label,
        value: (r: StockStatusLineItem) => cellValue(r, c),
      })),
    ],
  });
}

const EXPORT_BUTTON_STYLE = {
  borderColor: "var(--series-1)",
  color: "var(--series-1)",
  backgroundColor: "var(--hue-teal-soft)",
};

export function CurrentStockStatusReport({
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
    | {
        key: string;
        items: StockStatusLineItem[];
        pagination: ReportPagination | null;
        error: string | null;
      }
    | null
  >(null);

  useEffect(() => {
    if (!run) return;
    let cancelled = false;
    fetchCurrentStockStatusReportData(run.templateId, run.filters, page)
      .then((result) => {
        if (cancelled) return;
        setLoaded({
          key: requestKey,
          items: (result?.items ?? []) as StockStatusLineItem[],
          pagination: result?.pagination ?? null,
          error: null,
        });
      })
      .catch((err) => {
        if (cancelled) return;
        setLoaded({ key: requestKey, items: [], pagination: null, error: describeApiError(err) });
      });
    return () => {
      cancelled = true;
    };
  }, [run, page, requestKey]);

  const settled = loaded?.key === requestKey;
  const loading = run !== null && !settled;
  const rows = settled ? (loaded?.items ?? []) : [];
  const pagination = settled ? (loaded?.pagination ?? null) : null;
  const error = settled ? (loaded?.error ?? null) : null;

  const [dismissedEmptyKey, setDismissedEmptyKey] = useState<string | null>(null);
  const emptyKey = settled && error === null && run !== null && rows.length === 0 ? requestKey : null;

  return (
    <>
      <NoRecordsDialog
        open={emptyKey !== null && emptyKey !== dismissedEmptyKey}
        onClose={() => setDismissedEmptyKey(emptyKey)}
      />
      {rows.length > 0 && (
        <div className="print:hidden flex items-center justify-end gap-2 pb-2 flex-wrap">
          {pagination !== null && pagination.totalPages > 1 && (
            <span className="text-[11px]" style={{ color: "var(--status-critical)" }}>
              Export covers page {pagination.page.toLocaleString()} of {pagination.totalPages.toLocaleString()} only
            </span>
          )}
          <button
            type="button"
            onClick={() => downloadStockStatusPdf(rows)}
            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={EXPORT_BUTTON_STYLE}
          >
            Download PDF
          </button>
          <button
            type="button"
            onClick={() => downloadStockStatusCsv(rows)}
            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={EXPORT_BUTTON_STYLE}
          >
            Download CSV
          </button>
          <button
            type="button"
            onClick={() => downloadStockStatusCsv(rows, "xlsx")}
            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={EXPORT_BUTTON_STYLE}
          >
            Download Excel
          </button>
          <button
            type="button"
            onClick={() => downloadStockStatusPdf(rows, "print")}
            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={EXPORT_BUTTON_STYLE}
          >
            Print
          </button>
        </div>
      )}
      <div className="overflow-x-auto rounded-xl border" style={{ borderColor: "var(--border-hairline)" }}>
        {rows.length === 0 ? (
          <p className="px-3 py-6 text-center text-xs" style={{ color: error ? "var(--status-critical)" : "var(--text-muted)" }}>
            {loading
              ? "Loading…"
              : error
                ? error
                : run === null
                  ? "Choose a scope above, then press Generate."
                  : "No stock status data for this scope."}
          </p>
        ) : (
          groupStockStatusByWarehouse(rows).map((group) => (
            <div key={group.key}>
              <table className="w-full text-xs rows-teal">
                <thead>
                  <tr>
                    <td colSpan={STOCK_STATUS_COLUMNS.length} className="p-0">
                      <StockStatusGroupHeader item={group.header} />
                    </td>
                  </tr>
                  <tr style={{ backgroundColor: "var(--hue-teal-soft)" }}>
                    {STOCK_STATUS_COLUMNS.map((col) => (
                      <th
                        key={col.key}
                        className="text-left font-semibold px-3 py-2 whitespace-nowrap"
                        style={{ color: "var(--hue-teal)" }}
                      >
                        {col.label}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y" style={{ borderColor: "var(--border-hairline)" }}>
                  {group.rows.map((item, i) => (
                    <tr className="striped" key={`${item.productCode}-${item.batchNo}-${i}`}>
                      {STOCK_STATUS_COLUMNS.map((col) => (
                        <td
                          key={col.key}
                          className={`px-3 py-2 whitespace-nowrap ${col.numeric ? "text-right" : ""}`}
                          style={{ color: "var(--text-secondary)" }}
                        >
                          {cellValue(item, col)}
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))
        )}
        <ReportPager pagination={pagination} loading={loading} onPageChange={onPageChange} />
      </div>
    </>
  );
}
