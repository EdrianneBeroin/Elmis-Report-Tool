"use client";
import { DOH_SEAL_SRC } from "@/lib/assets";

import { Fragment, useEffect, useMemo, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
  describeApiError,
  fetchA10ReportData,
  type ReportFilters,
  type ReportPagination,
  type ReportPeriod,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";

type A10LineItem = {
  productId: string;
  productCode: string;
  productDesc: string;
  isVaccine: boolean;
  dosePerPatient: number;
  doseDuration: number;
  doseDurationType: string;
  productGroupId: string;
  productGroup: string;
  packingLevelCode: string;
  defaultUOM: string;
  isReportingUOM: boolean;
  packingUnit: string;
  packingQty: number;
  length: number;
  lengthUom: string;
  width: number;
  widthUom: string;
  height: number;
  heightUom: string;
  volume: number;
  volumeUom: string;
  netWeight: number;
  netWeightUom: string;
  grossWeight: number;
  grossWeightUom: string;
  capacity: number;
  capacityUom: string;
  warehouseId: string;
  warehouseCode: string;
  warehouseName: string;
  balQty: number;
  batchNo: string;
  unitCost: number;
  binCode: string;
  binName: string;
  manufactureDate: string;
  expiryDate: string;
  shelfLife: number;
  qcStatus: string;
  programmeCode: string;
  programmeName: string;
  sourceDocno: string;
  sourceDocDate: string;
  sourceDocRefDocNo1: string;
  sourceOfSupplierConsignor: string;
  sourceDocRefDocNo2: string;
  sourceDocRefDocNo3: string;
  sourceDocRefDocNo4: string;
  sourceDocRefNo: string;
  provinceId: string;
  provinceEng: string;
  provinceCode: string;
  districtId: string;
  districtCode: string;
  districtEng: string;
  llgId: string;
  llgCode: string;
  llgEng: string;
  sdpId: string;
  sdpCode: string;
  sdpEng: string;
  healthFacilityType: string;
  warehouseTypeId: string;
  warehouseType: string;
  monthId: number;
  yearId: number;
  periodId: number;
  grnDate: string;
  stockAgingInMonths: number;
  remainingMonthsBeforeExpire: number;
  postDate: string;
  receivedQty: number;
  issuedQty: number;
  qty: number;
  stockValue: number;
  seqId: number;
  createdDate: string;
  type: string;
  grossWeightUomId: string;
  qcPendingQuantity: number;
  qcPassedQuantity: number;
  qcFailedQuantity: number;
  reservedQuantity: number;
  availableForAllocationQuantity: number;
  damagedQuantity: number;
  quarantineQuantity: number;
};

type A10DisplayRow = {
  endUser: string;
  controlNumber: string;
  source: string;
  dateDelivered: string;
  skuCode: string;
  itemDescription: string;
  batchNo: string;
  expirationDate: string;
  quarantineQty: number;
  quantity: number;
  unitOfMeasure: string;
  unitCost: number;
  reportingPackingUnit: string;
  qtyPerPackingUnit: number;
  dimensions: { height: number; width: number; length: number };
  weightKg: number;
  totalPackagingUnits: number;
  cbm: number;
  stockAgingMonths: number;
  remainingShelfLife: string;
  remarks: string;
  warehouseName: string;
};

function isoToMmddyyyy(date: string): string {
  const [yyyy, mm, dd] = date.split("-");
  return `${mm}/${dd}/${yyyy}`;
}

function toDisplayRow(item: A10LineItem): A10DisplayRow {
  const quantity = item.qty || item.balQty;
  return {
    endUser: item.programmeName,
    controlNumber: item.sourceDocno,
    source: item.sourceOfSupplierConsignor,
    dateDelivered: item.sourceDocDate,
    skuCode: item.productCode,
    itemDescription: item.productDesc,
    batchNo: item.batchNo,
    expirationDate: item.expiryDate,
    quarantineQty: item.quarantineQuantity,
    quantity,
    unitOfMeasure: item.defaultUOM || item.packingUnit,
    unitCost: item.unitCost,
    reportingPackingUnit: item.packingUnit,
    qtyPerPackingUnit: item.packingQty,
    dimensions: { height: item.height, width: item.width, length: item.length },
    weightKg: item.netWeight || item.grossWeight,
    totalPackagingUnits: item.packingUnit ? quantity : 0,
    cbm: item.volume,
    stockAgingMonths: item.stockAgingInMonths,

    remainingShelfLife: !item.expiryDate || item.expiryDate === "N/A" ? "N/A" : String(item.remainingMonthsBeforeExpire),
    remarks: "",
    warehouseName: item.warehouseName,
  };
}

export type A10Template = {
  name: string;
  region: string;
  province: string;
  cityMunicipality: string;
  fourthFieldLabel: string;
  fourthFieldValue: string;
  warehouseName: string;
  dateFrom: string;
  dateTo: string;
  lineItems: A10LineItem[];
};

const A10_COLUMNS = [
  "End User",
  "Procurement/Donation Control No. (PO/Contract, RIS, PTR, BL)",
  "Source (Supplier/Consignor)",
  "Date Delivered",
  "SKU Code",
  "Item Description",
  "Batch No",
  "Expiration Date",
  "Quarantine Qty",
  "Quantity",
  "Unit of Measure",
  "Unit Cost (PhP)",
  "Total Amount (PhP)",
  "Reporting Packing Unit",
  "Qty per Packing Unit",
  "Height (cm)",
  "Width (cm)",
  "Length (cm)",
  "Weight (kg)",
  "Total Packaging Units",
  "CBM",
  "Stock Aging (mo)",
  "Remaining Shelf Life",
  "Remarks",
];

const A10_QUANTITY_COL_INDEX = A10_COLUMNS.indexOf("Quantity");

// One formatter per A10_COLUMNS entry, in the same order and formatting as the table on screen.
const A10_CSV_VALUES: Array<(d: A10DisplayRow) => string> = [
  (d) => String(d.endUser ?? ""),
  (d) => String(d.controlNumber ?? ""),
  (d) => String(d.source ?? ""),
  (d) => String(d.dateDelivered ?? ""),
  (d) => String(d.skuCode ?? ""),
  (d) => String(d.itemDescription ?? ""),
  (d) => String(d.batchNo ?? ""),
  (d) => String(d.expirationDate ?? ""),
  (d) => d.quarantineQty.toLocaleString(),
  (d) => d.quantity.toLocaleString(),
  (d) => String(d.unitOfMeasure ?? ""),
  (d) => d.unitCost.toLocaleString(undefined, { minimumFractionDigits: 2 }),
  (d) => (d.unitCost * d.quantity).toLocaleString(undefined, { minimumFractionDigits: 2 }),
  (d) => String(d.reportingPackingUnit ?? ""),
  (d) => (d.qtyPerPackingUnit ? String(d.qtyPerPackingUnit) : ""),
  (d) => d.dimensions.height.toFixed(2),
  (d) => d.dimensions.width.toFixed(2),
  (d) => d.dimensions.length.toFixed(2),
  (d) => d.weightKg.toFixed(4),
  (d) => (d.totalPackagingUnits ? String(d.totalPackagingUnits) : ""),
  (d) => d.cbm.toFixed(4),
  (d) => String(d.stockAgingMonths ?? ""),
  (d) => String(d.remainingShelfLife ?? ""),
  (d) => String(d.remarks ?? ""),
];

// Same rows as the PDF (the page on screen), one CSV row per line item, without the subtotal rows.
function downloadA10Csv(items: A10LineItem[], format: ExportFormat = "csv") {
  downloadReportCsv<A10DisplayRow>({
    format,
    fileName: "annex10-monthly-inventory",
    rows: items.map(toDisplayRow),
    includeSerial: false,
    columns: A10_COLUMNS.map((label, i) => ({ label, value: A10_CSV_VALUES[i] })),
  });
}

function a10GroupSubtotals(items: A10LineItem[]): number[] {
  const subtotals = new Array(items.length).fill(0);
  let i = 0;
  while (i < items.length) {
    let j = i;
    let sum = 0;
    while (j < items.length && items[j].productCode === items[i].productCode) {
      sum += items[j].qty || items[j].balQty;
      j++;
    }
    subtotals[j - 1] = sum;
    i = j;
  }
  return subtotals;
}

async function loadImageAsSmallDataUrl(url: string, maxSize: number): Promise<string> {
  const response = await fetch(url);
  const blob = await response.blob();
  const bitmap = await createImageBitmap(blob);
  const scale = Math.min(1, maxSize / Math.max(bitmap.width, bitmap.height));
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(bitmap.width * scale);
  canvas.height = Math.round(bitmap.height * scale);
  const ctx = canvas.getContext("2d");
  if (!ctx) throw new Error("Canvas 2D context unavailable");
  ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  return canvas.toDataURL("image/png");
}

async function downloadA10Pdf(
  annexLabel: string,
  template: A10Template,
  subtotals: number[],
  mode: "save" | "print" = "save"
) {
  const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
  const autoTable = autoTableModule.default;
  const doc = new jsPDF({ orientation: "landscape", unit: "mm", format: "a4" });
  const pageWidth = doc.internal.pageSize.getWidth();

  try {
    const sealDataUrl = await loadImageAsSmallDataUrl(DOH_SEAL_SRC, 200);
    doc.addImage(sealDataUrl, "PNG", pageWidth / 2 - 10, 8, 20, 20);
  } catch {

  }

  doc.setFontSize(9);
  doc.text(annexLabel, pageWidth - 10, 10, { align: "right" });

  doc.setFontSize(12);
  doc.setFont("helvetica", "bold");
  doc.text("Monthly Inventory", pageWidth / 2, 32, { align: "center" });
  doc.setFont("helvetica", "normal");
  doc.setFontSize(8);
  doc.text(`From: ${template.dateFrom} To: ${template.dateTo}`, pageWidth / 2, 37, { align: "center" });

  doc.setFontSize(8);
  let y = 45;
  const fields: Array<[string, string]> = [
    ["Region", template.region],
    ["Province", template.province],
    ["City/Municipality", template.cityMunicipality],
    [template.fourthFieldLabel, template.fourthFieldValue],
    ["Warehouse Name", template.warehouseName],
  ];
  for (const [label, value] of fields) {
    doc.setFont("helvetica", "bold");
    doc.text(`${label}:`, 10, y);
    doc.setFont("helvetica", "normal");
    doc.text(value, 10 + doc.getTextWidth(`${label}: `), y);
    y += 4;
  }

  const bodyRows: (string | number)[][] = [];
  const boldRowIndexes: number[] = [];
  template.lineItems.forEach((item, i) => {
    const d = toDisplayRow(item);
    bodyRows.push([
      d.endUser,
      d.controlNumber,
      d.source,
      d.dateDelivered,
      d.skuCode,
      d.itemDescription,
      d.batchNo,
      d.expirationDate,
      d.quarantineQty.toLocaleString(),
      d.quantity.toLocaleString(),
      d.unitOfMeasure,
      d.unitCost.toFixed(2),
      (d.unitCost * d.quantity).toFixed(2),
      d.reportingPackingUnit,
      d.qtyPerPackingUnit || "",
      d.dimensions.height.toFixed(2),
      d.dimensions.width.toFixed(2),
      d.dimensions.length.toFixed(2),
      d.weightKg.toFixed(4),
      d.totalPackagingUnits || "",
      d.cbm.toFixed(4),
      d.stockAgingMonths,
      d.remainingShelfLife,
      d.remarks,
    ]);
    if (subtotals[i] > 0) {
      const subtotalRow = new Array(A10_COLUMNS.length).fill("");
      subtotalRow[A10_QUANTITY_COL_INDEX] = subtotals[i].toLocaleString();
      bodyRows.push(subtotalRow);
      boldRowIndexes.push(bodyRows.length - 1);
    }
  });

  autoTable(doc, {
    startY: y + 3,
    head: [A10_COLUMNS],
    body: bodyRows,
    styles: { fontSize: 4.5, cellPadding: 0.6, overflow: "linebreak" },
    headStyles: { fillColor: [240, 240, 240], textColor: 0, fontStyle: "bold", fontSize: 4.5 },
    didParseCell: (data) => {
      if (data.section === "body" && boldRowIndexes.includes(data.row.index)) {
        data.cell.styles.fontStyle = "bold";
      }
    },
  });

  const fileSuffix = `${template.dateFrom.replace(/\//g, "-")}_to_${template.dateTo.replace(/\//g, "-")}`;
  if (mode === "print") {
    doc.autoPrint();
    const url = doc.output("bloburl") as unknown as string;
    if (window.open(url, "_blank")) {
      return;
    }
  }

  doc.save(`A10-Monthly-Inventory_${fileSuffix}.pdf`);
}

function A10PrintSheet({
  annexLabel,
  template,
  subtotals,
}: {
  annexLabel: string;
  template: A10Template;
  subtotals: number[];
}) {
  return (
    <div className="hidden print:block bg-white text-black">
      <style>{`@media print { @page { size: landscape; margin: 10mm; } }`}</style>

      <div className="flex justify-end">
        <span className="border border-black px-2 py-0.5 text-[9px] italic">{annexLabel}</span>
      </div>

      <div className="flex flex-col items-center gap-1 mt-1">

        {/* eslint-disable-next-line @next/next/no-img-element -- next/image's lazy loading doesn't fire reliably under print media */}
        <img src={DOH_SEAL_SRC} alt="Department of Health seal" width={64} height={64} />
        <p className="text-sm font-bold">Monthly Inventory</p>
        <p className="text-[10px]">
          From: {template.dateFrom} To: {template.dateTo}
        </p>
      </div>

      <div className="mt-3 text-[10px] leading-relaxed">
        <p>
          <strong>Region:</strong> {template.region}
        </p>
        <p>
          <strong>Province:</strong> {template.province}
        </p>
        <p>
          <strong>City/Municipality:</strong> {template.cityMunicipality}
        </p>
        <p>
          <strong>{template.fourthFieldLabel}:</strong> {template.fourthFieldValue}
        </p>
        <p>
          <strong>Warehouse Name:</strong> {template.warehouseName}
        </p>
      </div>

      <table className="mt-3 w-full border-collapse text-[7px]">
        <thead>
          <tr>
            {A10_COLUMNS.map((col) => (
              <th key={col} className="border border-black px-1 py-0.5 text-left font-semibold">
                {col}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {template.lineItems.map((item, i) => {
            const d = toDisplayRow(item);
            return (
            <Fragment key={`${d.controlNumber}-${d.skuCode}-${i}`}>
              <tr>
                <td className="border border-black px-1 py-0.5">{d.endUser}</td>
                <td className="border border-black px-1 py-0.5">{d.controlNumber}</td>
                <td className="border border-black px-1 py-0.5">{d.source}</td>
                <td className="border border-black px-1 py-0.5">{d.dateDelivered}</td>
                <td className="border border-black px-1 py-0.5">{d.skuCode}</td>
                <td className="border border-black px-1 py-0.5">{d.itemDescription}</td>
                <td className="border border-black px-1 py-0.5">{d.batchNo}</td>
                <td className="border border-black px-1 py-0.5">{d.expirationDate}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.quarantineQty.toLocaleString()}</td>
                <td className="border border-black px-1 py-0.5 text-right font-semibold">{d.quantity.toLocaleString()}</td>
                <td className="border border-black px-1 py-0.5">{d.unitOfMeasure}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.unitCost.toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                <td className="border border-black px-1 py-0.5 text-right">{(d.unitCost * d.quantity).toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                <td className="border border-black px-1 py-0.5">{d.reportingPackingUnit}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.qtyPerPackingUnit || ""}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.dimensions.height.toFixed(2)}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.dimensions.width.toFixed(2)}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.dimensions.length.toFixed(2)}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.weightKg.toFixed(4)}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.totalPackagingUnits || ""}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.cbm.toFixed(4)}</td>
                <td className="border border-black px-1 py-0.5 text-right">{d.stockAgingMonths}</td>
                <td className="border border-black px-1 py-0.5">{d.remainingShelfLife}</td>
                <td className="border border-black px-1 py-0.5">{d.remarks}</td>
              </tr>
              {subtotals[i] > 0 && (
                <tr>
                  <td className="border border-black px-1 py-0.5" colSpan={A10_QUANTITY_COL_INDEX}></td>
                  <td className="border border-black px-1 py-0.5 text-right font-bold">{subtotals[i].toLocaleString()}</td>
                  <td className="border border-black px-1 py-0.5" colSpan={A10_COLUMNS.length - A10_QUANTITY_COL_INDEX - 1}></td>
                </tr>
              )}
            </Fragment>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

const EXPORT_BUTTON_STYLE = {
  borderColor: "var(--series-1)",
  color: "var(--series-1)",
  backgroundColor: "var(--hue-teal-soft)",
};

export function Annex10Report({
  run,
  page,
  onPageChange,
  template,
  annexLabel,
  submittedBy,
  submittedOn,
}: {
  run: { templateId: number | null; filters: ReportFilters; dateFrom: string | null; dateTo: string | null } | null;
  page: number;
  onPageChange: (page: number) => void;
  // The template picked above the report; its period is replaced by the one the server reports back.
  template: A10Template;
  annexLabel: string;
  submittedBy: string;
  submittedOn: string;
}) {
  const requestKey = JSON.stringify({ run, page });
  const [loaded, setLoaded] = useState<
    | {
        key: string;
        items: A10LineItem[] | null;
        period: ReportPeriod | null;
        pagination: ReportPagination | null;
        error: string | null;
      }
    | null
  >(null);

  useEffect(() => {
    if (!run) return;
    let cancelled = false;
    fetchA10ReportData(run.templateId, run.dateFrom, run.dateTo, run.filters, page)
      .then((result) => {
        if (cancelled) return;
        setLoaded({
          key: requestKey,
          items: (result?.items ?? null) as A10LineItem[] | null,
          period: result?.period ?? null,
          pagination: result?.pagination ?? null,
          error: null,
        });
      })
      .catch((err) => {
        if (cancelled) return;
        setLoaded({ key: requestKey, items: null, period: null, pagination: null, error: describeApiError(err) });
      });
    return () => {
      cancelled = true;
    };
  }, [run, page, requestKey]);

  const settled = loaded?.key === requestKey;
  const loading = run !== null && !settled;
  const rows = useMemo(
    () => (settled ? (loaded?.items ?? template.lineItems) : template.lineItems),
    [settled, loaded, template]
  );
  const pagination = settled ? (loaded?.pagination ?? null) : null;
  const error = settled ? (loaded?.error ?? null) : null;
  const subtotals = useMemo(() => a10GroupSubtotals(rows), [rows]);

  // Keep showing the last period the server returned while the next page loads.
  const period = loaded?.period ?? null;
  const sheet: A10Template = useMemo(
    () => ({
      ...template,
      ...(period ? { dateFrom: isoToMmddyyyy(period.from_date), dateTo: isoToMmddyyyy(period.to_date) } : {}),
      lineItems: rows,
    }),
    [template, period, rows]
  );

  const [dismissedEmptyKey, setDismissedEmptyKey] = useState<string | null>(null);
  const emptyKey =
    settled && error === null && run !== null && loaded?.items?.length === 0 ? requestKey : null;

  const fields = [
    { label: "Region", value: sheet.region },
    { label: "Province", value: sheet.province },
    { label: "City/Municipality", value: sheet.cityMunicipality },
    { label: sheet.fourthFieldLabel, value: sheet.fourthFieldValue },
    { label: "Warehouse Name", value: sheet.warehouseName },
    { label: "Period Covered", value: sheet.dateFrom ? `${sheet.dateFrom} – ${sheet.dateTo}` : "—" },
    { label: "Submitted By", value: submittedBy },
    { label: "Submitted On", value: submittedOn },
  ];

  return (
    <>
      <NoRecordsDialog
        open={emptyKey !== null && emptyKey !== dismissedEmptyKey}
        onClose={() => setDismissedEmptyKey(emptyKey)}
      />

      <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
        {fields.map((field) => (
          <div key={field.label} className="flex flex-col gap-0.5">
            <span className="text-[11px]" style={{ color: "var(--text-muted)" }}>
              {field.label}
            </span>
            <span className="text-sm font-medium" style={{ color: "var(--text-primary)" }}>
              {field.value}
            </span>
          </div>
        ))}
      </div>

      <div className="print:hidden">
        {rows.length > 0 && (
          <div className="flex items-center justify-end gap-2 pb-2 flex-wrap">
            {pagination !== null && pagination.totalPages > 1 && (
              <span className="text-[11px]" style={{ color: "var(--status-critical)" }}>
                Export covers page {pagination.page.toLocaleString()} of {pagination.totalPages.toLocaleString()} only
              </span>
            )}
            <button
              type="button"
              onClick={() => downloadA10Pdf(annexLabel, sheet, subtotals)}
              className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
              style={EXPORT_BUTTON_STYLE}
            >
              Download PDF
            </button>
            <button
              type="button"
              onClick={() => downloadA10Csv(rows)}
              className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
              style={EXPORT_BUTTON_STYLE}
            >
              Download CSV
            </button>
            <button
              type="button"
              onClick={() => downloadA10Csv(rows, "xlsx")}
              className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
              style={EXPORT_BUTTON_STYLE}
            >
              Download Excel
            </button>
            <button
              type="button"
              onClick={() => downloadA10Pdf(annexLabel, sheet, subtotals, "print")}
              className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
              style={EXPORT_BUTTON_STYLE}
            >
              Print
            </button>
          </div>
        )}

        <div className="overflow-x-auto rounded-xl border" style={{ borderColor: "var(--border-hairline)" }}>
          <table className="w-full text-xs rows-violet">
            <thead>
              <tr style={{ backgroundColor: "var(--hue-violet-soft)" }}>
                {A10_COLUMNS.map((col) => (
                  <th
                    key={col}
                    className="text-left font-semibold px-3 py-2 whitespace-nowrap"
                    style={{ color: "var(--hue-violet)" }}
                  >
                    {col}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y" style={{ borderColor: "var(--border-hairline)" }}>
              {rows.length === 0 && (
                <tr>
                  <td colSpan={A10_COLUMNS.length} className="p-0">
                    <div
                      className="sticky left-0 px-3 py-6"
                      style={{ color: error ? "var(--status-critical)" : "var(--text-muted)", maxWidth: "100vw" }}
                    >
                      {loading
                        ? "Loading…"
                        : error
                          ? error
                          : run === null
                            ? "Choose a scope above, then press Generate."
                            : "No inventory data for this scope."}
                    </div>
                  </td>
                </tr>
              )}
              {rows.map((item, i) => {
                const d = toDisplayRow(item);
                return (
                  <Fragment key={`${d.controlNumber}-${d.skuCode}-${i}`}>
                    <tr className="striped">
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-primary)" }}>{d.endUser}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.controlNumber}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.source}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.dateDelivered}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.skuCode}</td>
                      <td className="px-3 py-2 min-w-[220px]" style={{ color: "var(--text-primary)" }}>{d.itemDescription}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.batchNo}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.expirationDate}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.quarantineQty.toLocaleString()}</td>
                      <td className="px-3 py-2 text-right font-medium" style={{ color: "var(--text-primary)" }}>{d.quantity.toLocaleString()}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.unitOfMeasure}</td>
                      <td className="px-3 py-2 text-right whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.unitCost.toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                      <td className="px-3 py-2 text-right whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{(d.unitCost * d.quantity).toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.reportingPackingUnit}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.qtyPerPackingUnit || ""}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.dimensions.height.toFixed(2)}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.dimensions.width.toFixed(2)}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.dimensions.length.toFixed(2)}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.weightKg.toFixed(4)}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.totalPackagingUnits || ""}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.cbm.toFixed(4)}</td>
                      <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>{d.stockAgingMonths}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.remainingShelfLife}</td>
                      <td className="px-3 py-2 whitespace-nowrap" style={{ color: "var(--text-secondary)" }}>{d.remarks}</td>
                    </tr>
                    {subtotals[i] > 0 && (
                      <tr style={{ backgroundColor: "var(--surface-page)" }}>
                        <td colSpan={A10_QUANTITY_COL_INDEX}></td>
                        <td className="px-3 py-2 text-right font-bold whitespace-nowrap" style={{ color: "var(--text-primary)" }}>
                          {subtotals[i].toLocaleString()}
                        </td>
                        <td colSpan={A10_COLUMNS.length - A10_QUANTITY_COL_INDEX - 1}></td>
                      </tr>
                    )}
                  </Fragment>
                );
              })}
            </tbody>
          </table>
          <ReportPager pagination={pagination} loading={loading} onPageChange={onPageChange} />
        </div>
      </div>

      <A10PrintSheet annexLabel={annexLabel} template={sheet} subtotals={subtotals} />
    </>
  );
}
