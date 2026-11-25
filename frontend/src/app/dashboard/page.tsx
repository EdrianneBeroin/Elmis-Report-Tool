"use client";

import { Fragment, useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import {
  fetchA10ReportData,
  fetchCurrentStockStatusReportData,
  type ReportPeriod,
  type ReportFilters,
  type ReportPagination,
  describeApiError,
  fetchReportTemplates,
  fetchSession,
  logout,
  saveReportTemplate,
  type ReportTemplate,
  type User,
} from "@/lib/api";
import { ReportFilterPanel } from "./ReportFilterPanel";
import { PropertyTransferReport } from "./PropertyTransferReport";
import { ReportPager } from "./ReportPager";
import { NoRecordsDialog } from "./NoRecordsDialog";
import { NearExpiryReport } from "./NearExpiryReport";
import { DispenseReport } from "./DispenseReport";
import { TabularReport } from "./TabularReport";
import { StockDetailReport } from "./StockDetailReport";
import { WarehouseDetailsReport } from "./WarehouseDetailsReport";
import { UserStatusReport } from "./UserStatusReport";
import { OrgHierarchyReport } from "./OrgHierarchyReport";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv } from "./reportCsv";
import { FundingSourceReport } from "./FundingSourceReport";
import { ProgrammeReport } from "./ProgrammeReport";
import { ManufacturerReport } from "./ManufacturerReport";
import { PurchaseReturnReport } from "./PurchaseReturnReport";
import { VendorReport } from "./VendorReport";

type ReportBase = {
  id: string;
  title: string;
  type: string;
  facility: string;
  period: string;
  submittedBy: string;
  submittedOn: string;
};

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

function mmddyyyyToIso(date: string): string {
  const [mm, dd, yyyy] = date.split("/");
  return `${yyyy}-${mm}-${dd}`;
}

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

type A10Template = {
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

type A10Report = ReportBase & {
  kind: "a10";
  annexLabel: string;
  reportKey: string;
  templates: A10Template[];
};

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

type StockStatusReport = ReportBase & {
  kind: "stock-status";
  reportKey: string;
};

type PtrReportEntry = {
  kind: "ptr";
  id: string;
  title: string;
  type: string;
  facility: string;
  period: string;
  submittedBy: string;
  submittedOn: string;
  annexLabel: string;
};

type RunScope = {
  templateId: number | null;
  filters: ReportFilters;
  dateFrom: string | null;
  dateTo: string | null;
};

type StockDetailReportEntry = {
  kind: "stock-detail";
  id: string;
  title: string;
  type: string;
  facility: string;
  period: string;
  submittedBy: string;
  submittedOn: string;
  reportKey: string;
};

type WarehouseDetailsReportEntry = {
    kind: "warehouse-detail-report";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};

type UserStatusReportEntry = {
    kind: "user-status-report";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};

type OrgHierarchyReportEntry = {
    kind: "org-hierarchy-report";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type FundingSourceInfoEntry = {
    kind: "funding-source-info";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type ProgrammeInfoEntry = {
    kind: "programme-info-report";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type ManufacturerReportEntry = {
    kind: "manufacturer-report";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type PurchaseReturnReportEntry = {
    kind: "purchase-return-report";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type VendorReportEntry = {
    kind: "vendor-info-report";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};

type NearExpiryReportEntry = {
  kind: "near-expiry";
  id: string;
  title: string;
  type: string;
  facility: string;
  period: string;
  submittedBy: string;
  submittedOn: string;
  reportKey: string;
};

type DispenseReportEntry = {
  kind: "dispense";
  id: string;
  title: string;
  type: string;
  facility: string;
  period: string;
  submittedBy: string;
  submittedOn: string;
  reportKey: string;
};

type ReceiveReportEntry = {
  kind: "pending-receive" | "receive-status" | "dispose-detail" | "batch-wise-statement" | "in-transit" | "requisition-summary";
  id: string;
  title: string;
  type: string;
  facility: string;
  period: string;
  submittedBy: string;
  submittedOn: string;
  reportKey: "pending-receive" | "receive-status" | "dispose-detail" | "batch-wise-statement" | "in-transit" | "requisition-summary";
};

function isReceiveKind(kind: string | undefined): kind is ReceiveReportEntry["kind"] {
  return (
    kind === "pending-receive" ||
    kind === "receive-status" ||
    kind === "dispose-detail" ||
    kind === "batch-wise-statement" ||
    kind === "in-transit" ||
    kind === "requisition-summary"
  );
}

type PoolReport =
  | A10Report
  | StockStatusReport
  | PtrReportEntry
  | NearExpiryReportEntry
  | StockDetailReportEntry
  | DispenseReportEntry
  | ReceiveReportEntry
    | WarehouseDetailsReportEntry
    | UserStatusReportEntry
    | OrgHierarchyReportEntry
    | FundingSourceInfoEntry
    | ProgrammeInfoEntry
    | ManufacturerReportEntry
    | PurchaseReturnReportEntry
    | VendorReportEntry;

// report key for conditioned filter
const forPeriod_list = ["stock-status", "warehouse-detail-report", "user-status-report", "org-hierarchy-report", "purchase-return-report", "batch-wise-statement"];
const forProduct_list = ["user-status-report", "warehouse-detail-report", "org-hierarchy-report", "purchase-return-report"];
const forLocation_list = ["user-status-report", "warehouse-detail-report", "org-hierarchy-report", "purchase-return-report"];
const forDateRange_list = ["stock-detail", "dispense", "purchase-return-report"];
const forFiscalYear_list = ["dispense"];
// covers a whole fiscal year, so only the fiscal year picker is shown
const forFiscalYearOnly_list = ["batch-wise-statement"];

const forNoFilter_list = ["funding-source-info", "programme-info-report", "manufacturer-report", "vendor-info-report"];

// ===============

const STOCK_STATUS_HEADER: Array<{ label: string; key: keyof StockStatusLineItem }> = [
  { label: "Region", key: "provinceEng" },
  { label: "Province", key: "districtEng" },
  { label: "City/Municipality", key: "llgEng" },
  { label: "Health Facility", key: "sdpEng" },
  { label: "Warehouse Name", key: "warehouseName" },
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

function downloadStockStatusPdf(items: StockStatusLineItem[], mode: "save" | "print" = "save") {
  return downloadReportPdf<StockStatusLineItem>({
    title: "Current Stock Status Report",
    fileName: "current-stock-status",
    mode,
    columns: STOCK_STATUS_COLUMNS.map((c) => ({
      label: c.label,
      value: (r: StockStatusLineItem) =>
        c.numeric ? (r[c.key] as number).toLocaleString() : String(r[c.key] ?? ""),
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
function downloadStockStatusCsv(items: StockStatusLineItem[]) {
  downloadReportCsv<StockStatusLineItem>({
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
        value: (r: StockStatusLineItem) =>
          c.numeric ? (r[c.key] as number).toLocaleString() : String(r[c.key] ?? ""),
      })),
    ],
  });
}



const STOCK_STATUS_COLUMNS: Array<{ label: string; key: keyof StockStatusLineItem; numeric?: boolean }> = [
  { label: "Product Code", key: "productCode" },
  { label: "Product Description", key: "productDesc" },
  { label: "Programme", key: "programmeName" },
  { label: "Qty", key: "balanceQty", numeric: true },
  { label: "UOM", key: "uom" },
];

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
function downloadA10Csv(items: A10LineItem[]) {
  downloadReportCsv<A10DisplayRow>({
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

const REPORTS: PoolReport[] = [
  {
    kind: "a10",
    id: "RPT-A10-001",
    title: "Annex 10 – Monthly Inventory Report",
    type: "Monthly Inventory (Annex 10)",
    facility: "DOH Central Warehouse",
    period: "Current Month",
    submittedBy: "System",
    submittedOn: "2026-08-01",
    annexLabel: "Annex 10",
    reportKey: "a10-monthly-inventory",
    templates: [
      {
        name: "--None--",
        region: "",
        province: "",
        cityMunicipality: "",
        fourthFieldLabel: "Warehouse",
        fourthFieldValue: "",
        warehouseName: "",

        dateFrom: "",
        dateTo: "",
        lineItems: [],
      },
    ],
  },
  {
    kind: "stock-status",
    id: "RPT-GEN-001",
    title: "Current Stock Status Report",
    type: "Stock Status",
    facility: "DOH Central Warehouse",
    period: "Current Month",
    submittedBy: "System",
    submittedOn: "2026-08-01",

    reportKey: "current-stock-status",
  },
  {
    kind: "near-expiry",
    id: "RPT-NE-001",
    title: "Near Expiry Report",
    type: "Near Expiry",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-08-01",
    reportKey: "near-expiry",
  },
  {
    kind: "stock-detail",
    id: "RPT-SD-001",
    title: "Stock Detail Report",
    type: "Stock Detail",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-08-01",
    reportKey: "stock-detail",
  },
  {
    kind: "dispense",
    id: "RPT-DSP-001",
    title: "Commodity Dispense Report",
    type: "Commodity Dispense",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-08-01",
    reportKey: "dispense",
  },
  {
    kind: "in-transit",
    id: "RPT-ITC-001",
    title: "In-Transit Commodity Detail Report",
    type: "In-Transit Commodity Detail",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-11-13",
    reportKey: "in-transit",
  },
  {
    kind: "requisition-summary",
    id: "RPT-REQ-001",
    title: "Requisition Summary Report",
    type: "Requisition Summary",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-11-13",
    reportKey: "requisition-summary",
  },
  {
    kind: "pending-receive",
    id: "RPT-RCV-001",
    title: "Commodity Receive Status",
    type: "Commodity Receive Status",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-11-12",
    reportKey: "pending-receive",
  },
  {
    kind: "receive-status",
    id: "RPT-RCV-002",
    title: "Commodity Receive Status Detailed",
    type: "Commodity Receive Status Detailed",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-11-12",
    reportKey: "receive-status",
  },
  {
    kind: "dispose-detail",
    id: "RPT-DPS-001",
    title: "Commodity Dispose Detail",
    type: "Commodity Dispose Detail",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-11-20",
    reportKey: "dispose-detail",
  },
  {
    kind: "batch-wise-statement",
    id: "RPT-BWS-001",
    title: "Batch Wise Statement",
    type: "Batch Wise Statement",
    facility: "DOH Central Warehouse",
    period: "Current",
    submittedBy: "System",
    submittedOn: "2026-11-20",
    reportKey: "batch-wise-statement",
  },
  {
    kind: "ptr",
    id: "RPT-PTR-001",
    title: "Property Transfer Report",
    type: "Property Transfer (Annex 21)",
    facility: "DOH Central Warehouse",
    period: "Per document",
    submittedBy: "System",
    submittedOn: "2026-08-01",
    annexLabel: "Annex 21",
  },
  {
      kind: "warehouse-detail-report",
      id: "RPT-WDR-001",
      title: "Warehouse Detail Report",
      type: "Warehouse Detail",
      facility: "DOH Central Warehouse",
      period: "Current",
      submittedBy: "System",
      submittedOn: "2026-11-17",
      reportKey: "warehouse-detail-report",
   },
   {
       kind: "user-status-report",
       id: "RPT-USR-001",
       title: "User Status Report",
       type: "User Status",
       facility: "DOH Central Warehouse",
       period: "Current",
       submittedBy: "System",
       submittedOn: "2026-11-18",
       reportKey: "user-status-report",
    },
    {
        kind: "org-hierarchy-report",
        id: "RPT-ORG-001",
        title: "Organization Hierarchy Detail",
        type: "Organization",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-18",
        reportKey: "org-hierarchy-report",
    },
    {
        kind: "funding-source-info",
        id: "RPT-FSI-001",
        title: "Funding Source Information",
        type: "Information",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-18",
        reportKey: "funding-source-info",
    },
    {
        kind: "programme-info-report",
        id: "RPT-PIR-001",
        title: "Programme Information Report",
        type: "Information",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-18",
        reportKey: "programme-info-report",
    },
    {
        kind: "manufacturer-report",
        id: "RPT-MIR-001",
        title: "Manufacturer Information Report",
        type: "Information",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-18",
        reportKey: "manufacturer-report",
    },
    {
        kind: "purchase-return-report",
        id: "RPT-PRR-001",
        title: "Purchase Return Report",
        type: "Purchase Return",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-19",
        reportKey: "purchase-return-report",
    },
    {
        kind: "vendor-info-report",
        id: "RPT-VIR-001",
        title: "Supplier Information Report",
        type: "Information",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-20",
        reportKey: "vendor-info-report",
    },
];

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
  report: A10Report,
  template: A10Template,
  subtotals: number[],
  mode: "save" | "print" = "save"
) {
  const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
  const autoTable = autoTableModule.default;
  const doc = new jsPDF({ orientation: "landscape", unit: "mm", format: "a4" });
  const pageWidth = doc.internal.pageSize.getWidth();

  try {
    const sealDataUrl = await loadImageAsSmallDataUrl("/images/doh-seal.png", 200);
    doc.addImage(sealDataUrl, "PNG", pageWidth / 2 - 10, 8, 20, 20);
  } catch {

  }

  doc.setFontSize(9);
  doc.text(report.annexLabel, pageWidth - 10, 10, { align: "right" });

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
  report,
  template,
  subtotals,
}: {
  report: A10Report;
  template: A10Template;
  subtotals: number[];
}) {
  return (
    <div className="hidden print:block bg-white text-black">
      <style>{`@media print { @page { size: landscape; margin: 10mm; } }`}</style>

      <div className="flex justify-end">
        <span className="border border-black px-2 py-0.5 text-[9px] italic">{report.annexLabel}</span>
      </div>

      <div className="flex flex-col items-center gap-1 mt-1">

        {/* eslint-disable-next-line @next/next/no-img-element -- next/image's lazy loading doesn't fire reliably under print media */}
        <img src="/images/doh-seal.png" alt="Department of Health seal" width={64} height={64} />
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

function ErrorNote({ message }: { message: string }) {
  return (
    <div
      className="print:hidden text-xs rounded-lg px-3.5 py-2.5 my-2"
      style={{
        backgroundColor: "color-mix(in oklab, var(--status-critical) 10%, transparent)",
        color: "var(--status-critical)",
      }}
      role="alert"
    >
      {message}
    </div>
  );
}


const REPORT_HUE: Record<string, { base: string; soft: string }> = {
  a10: { base: "var(--hue-violet)", soft: "var(--hue-violet-soft)" },
  "stock-status": { base: "var(--hue-teal)", soft: "var(--hue-teal-soft)" },
  "near-expiry": { base: "var(--hue-amber)", soft: "var(--hue-amber-soft)" },
  "stock-detail": { base: "var(--hue-sky)", soft: "var(--hue-sky-soft)" },
  dispense: { base: "var(--hue-violet)", soft: "var(--hue-violet-soft)" },
  "pending-receive": { base: "var(--hue-teal)", soft: "var(--hue-teal-soft)" },
  "receive-status": { base: "var(--hue-sky)", soft: "var(--hue-sky-soft)" },
  "dispose-detail": { base: "var(--hue-rose)", soft: "var(--hue-rose-soft)" },
  "batch-wise-statement": { base: "var(--hue-violet)", soft: "var(--hue-violet-soft)" },
  "in-transit": { base: "var(--hue-amber)", soft: "var(--hue-amber-soft)" },
  "requisition-summary": { base: "var(--hue-rose)", soft: "var(--hue-rose-soft)" },
  ptr: { base: "var(--hue-rose)", soft: "var(--hue-rose-soft)" },
    "warehouse-detail-report": { base: "var(--hue-sky)", soft: "var(--hue-sky-soft)" },
    "org-hierarchy-report": { base: "var(--hue-teal)", soft: "var(--hue-teal-soft)" },
};

function hueFor(kind: string): { base: string; soft: string } {
  return REPORT_HUE[kind] ?? { base: "var(--series-1)", soft: "var(--hue-violet-soft)" };
}

export default function Dashboard() {
  const router = useRouter();
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);
  const [sessionError, setSessionError] = useState<string | null>(null);
  const [sessionAttempt, setSessionAttempt] = useState(0);
  const [search, setSearch] = useState("");
  const [selectedId, setSelectedId] = useState<string>(REPORTS[0].id);
  const [reportFilters, setReportFilters] = useState<ReportFilters>({});

  const [a10Page, setA10Page] = useState(1);
  const [stockStatusPage, setStockStatusPage] = useState(1);
  const [nearExpiryPage, setNearExpiryPage] = useState(1);
  const [stockDetailPage, setStockDetailPage] = useState(1);
  const [dispensePage, setDispensePage] = useState(1);
  const [receivePage, setReceivePage] = useState(1);



  const [a10Run, setA10Run] = useState<RunScope | null>(null);
  const [stockStatusRun, setStockStatusRun] = useState<RunScope | null>(null);
  const [nearExpiryRun, setNearExpiryRun] = useState<RunScope | null>(null);

  const [warehouseDetailsRun, setWarehouseDetailsRun] = useState<RunScope | null>(null);
  const [warehouseDetailsPage, setWarehouseDetailsPage] = useState(1);
  const [userStatusRun, setUserStatusRun] = useState<RunScope | null>(null);
  const [userStatusPage, setUserStatusPage] = useState(1);
  const [orgHierarchyRun, setOrgHierarchyRun] = useState<RunScope | null>(null);
  const [orgHierarchyPage, setOrgHierarchyPage] = useState(1);
  const [purchaseReturnRun, setpurchaseReturnRun] = useState<RunScope | null>(null);
  const [purchaseReturnPage, setpurchaseReturnPage] = useState(1);

  const [fundingSourceRun, setFundingSourceRun] = useState<number | null>(null);
  const [programmeRun, setProgrammeRun] = useState<number | null>(null);
  const [manufacturerInfoRun, setmanufacturerInfoRun] = useState<number | null>(null);
  const [vendorInfoRun, setvendorInfoRun] = useState<number | null>(null);

  const [stockDetailRun, setStockDetailRun] = useState<RunScope | null>(null);
  const [dispenseRun, setDispenseRun] = useState<RunScope | null>(null);
  const [receiveRun, setReceiveRun] = useState<RunScope | null>(null);
  const [scopeError, setScopeError] = useState<string | null>(null);
  const [a10TemplateName, setA10TemplateName] = useState<string>("--None--");
  const [a10TemplateResetKey, setA10TemplateResetKey] = useState<string>(REPORTS[0].id);
  const [remoteA10Templates, setRemoteA10Templates] = useState<ReportTemplate[]>([
    { id: -1, name: "--None--", filters: {} },
  ]);
  const [stockDetailTemplateName, setStockDetailTemplateName] = useState<string>("--None--");
  const [remoteStockDetailTemplates, setRemoteStockDetailTemplates] = useState<ReportTemplate[]>([
    { id: -1, name: "--None--", filters: {} },
  ]);
  const [dispenseTemplateName, setDispenseTemplateName] = useState<string>("--None--");
  const [remoteDispenseTemplates, setRemoteDispenseTemplates] = useState<ReportTemplate[]>([
    { id: -1, name: "--None--", filters: {} },
  ]);
  const [receiveTemplateName, setReceiveTemplateName] = useState<string>("--None--");
  const [remoteReceiveTemplates, setRemoteReceiveTemplates] = useState<ReportTemplate[]>([
    { id: -1, name: "--None--", filters: {} },
  ]);
  const [nearExpiryTemplateName, setNearExpiryTemplateName] = useState<string>("--None--");
  const [remoteNearExpiryTemplates, setRemoteNearExpiryTemplates] = useState<ReportTemplate[]>([
    { id: -1, name: "--None--", filters: {} },
  ]);
  const [stockStatusTemplateName, setStockStatusTemplateName] = useState<string>("--None--");
  const [stockStatusResetKey, setStockStatusResetKey] = useState<string>(REPORTS[0].id);
  const [remoteStockStatusTemplates, setRemoteStockStatusTemplates] = useState<ReportTemplate[]>([
    { id: -1, name: "--None--", filters: {} },
  ]);

  const [newTemplateName, setNewTemplateName] = useState("");
  const [savingTemplate, setSavingTemplate] = useState(false);
  const [saveTemplateError, setSaveTemplateError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    fetchSession().then((result) => {
      if (cancelled) return;


      if (result.status === "unauthenticated") {
        router.replace("/login");
        return;
      }
      if (result.status === "unreachable") {
        setSessionError(result.message);
        setLoading(false);
        return;
      }
      setUser(result.user);
      setSessionError(null);
      setLoading(false);
    });
    return () => {
      cancelled = true;
    };
  }, [router, sessionAttempt]);

  function retrySession() {
    setLoading(true);
    setSessionError(null);
    setSessionAttempt((n) => n + 1);
  }

  async function handleLogout() {


    try {
      await logout();
    } catch {

    }
    router.push("/login");
  }

  const filteredReports = useMemo(() => {
    const query = search.trim().toLowerCase();
    return REPORTS.filter((report) => {
      return (
        !query ||
        report.title.toLowerCase().includes(query) ||
        report.facility.toLowerCase().includes(query) ||
        report.id.toLowerCase().includes(query)
      );
    });
  }, [search]);

  const selectedReport = useMemo(
    () => REPORTS.find((report) => report.id === selectedId) ?? null,
    [selectedId]
  );

  async function handleSaveTemplate() {
    if (
      !selectedReport ||
      (selectedReport.kind !== "a10" &&
        selectedReport.kind !== "stock-status" &&
        selectedReport.kind !== "near-expiry" &&
        selectedReport.kind !== "stock-detail" &&
        selectedReport.kind !== "dispense" &&
        selectedReport.kind !== "pending-receive" &&
        selectedReport.kind !== "receive-status" &&
        selectedReport.kind !== "dispose-detail" &&
        selectedReport.kind !== "batch-wise-statement" &&
        selectedReport.kind !== "in-transit" &&
        selectedReport.kind !== "requisition-summary")
    ) {
      return;
    }
    const name = newTemplateName.trim();
    if (!name) {
      setSaveTemplateError("Enter a name for this template.");
      return;
    }
    setSavingTemplate(true);
    setSaveTemplateError(null);
    try {
      const saved = await saveReportTemplate(selectedReport.reportKey, name, reportFilters);
      setNewTemplateName("");
      if (selectedReport.kind === "a10") {
        setRemoteA10Templates((prev) => [...prev, saved]);
        setA10TemplateName(saved.name);
      } else if (selectedReport.kind === "stock-status") {
        setRemoteStockStatusTemplates((prev) => [...prev, saved]);
        setStockStatusTemplateName(saved.name);
      } else if (selectedReport.kind === "stock-detail") {
        setRemoteStockDetailTemplates((prev) => [...prev, saved]);
        setStockDetailTemplateName(saved.name);
      } else if (selectedReport.kind === "dispense") {
        setRemoteDispenseTemplates((prev) => [...prev, saved]);
        setDispenseTemplateName(saved.name);
      } else if (isReceiveKind(selectedReport.kind)) {
        setRemoteReceiveTemplates((prev) => [...prev, saved]);
        setReceiveTemplateName(saved.name);
      } else {
        setRemoteNearExpiryTemplates((prev) => [...prev, saved]);
        setNearExpiryTemplateName(saved.name);
      }
    } catch (err) {
      setSaveTemplateError(describeApiError(err));
    } finally {
      setSavingTemplate(false);
    }
  }

  if (selectedId !== a10TemplateResetKey) {
    setA10TemplateResetKey(selectedId);
    setA10TemplateName("--None--");
    setReportFilters({});
    setA10Page(1);
    setNearExpiryPage(1);
    setA10Run(null);
    setStockStatusRun(null);
    setNearExpiryRun(null);
    setStockDetailRun(null);
    setDispenseRun(null);
    setDispensePage(1);
    setReceiveRun(null);
    setReceivePage(1);
    setReceiveTemplateName("--None--");
    setScopeError(null);
    setStockDetailTemplateName("--None--");
    setDispenseTemplateName("--None--");
    setNearExpiryTemplateName("--None--");

    setWarehouseDetailsRun(null);
    setWarehouseDetailsPage(1);
    setUserStatusRun(null)
    setUserStatusPage(1);
    setpurchaseReturnRun(null)
    setpurchaseReturnPage(1);
  }

  if (selectedId !== stockStatusResetKey) {
    setStockStatusResetKey(selectedId);
    setStockStatusTemplateName("--None--");
    setReportFilters({});
    setStockStatusPage(1);
  }

  useEffect(() => {
    if (selectedReport?.kind !== "a10") return;
    let cancelled = false;
    fetchReportTemplates(selectedReport.reportKey).then((templates) => {
      if (!cancelled) setRemoteA10Templates(templates);
    });
    return () => {
      cancelled = true;
    };
  }, [selectedReport]);

  const activeA10Template = useMemo(
    () =>
      selectedReport?.kind === "a10"
        ? selectedReport.templates.find((t) => t.name === a10TemplateName) ?? selectedReport.templates[0]
        : null,
    [selectedReport, a10TemplateName]
  );

  const remoteA10TemplateId = useMemo(
    () => remoteA10Templates.find((t) => t.name === a10TemplateName)?.id ?? null,
    [remoteA10Templates, a10TemplateName]
  );

  const [liveA10Items, setLiveA10Items] = useState<A10LineItem[] | null>(null);
  const [liveA10Period, setLiveA10Period] = useState<ReportPeriod | null>(null);
  const [liveA10Pagination, setLiveA10Pagination] = useState<ReportPagination | null>(null);
  const [liveA10Loading, setLiveA10Loading] = useState(false);
  const [liveA10Error, setLiveA10Error] = useState<string | null>(null);

  useEffect(() => {
    if (!a10Run) return;
    let cancelled = false;
    setLiveA10Loading(true);
    fetchA10ReportData(
      a10Run.templateId,
      a10Run.dateFrom,
      a10Run.dateTo,
      a10Run.filters,
      a10Page
    )
      .then((result) => {
        if (cancelled) return;
        setLiveA10Items((result?.items ?? null) as A10LineItem[] | null);
        setLiveA10Period(result?.period ?? null);
        setLiveA10Pagination(result?.pagination ?? null);
        setLiveA10Error(null);
        setLiveA10Loading(false);
      })
      .catch((err) => {
        if (cancelled) return;
        setLiveA10Items(null);
        setLiveA10Period(null);
        setLiveA10Pagination(null);
        setLiveA10Error(describeApiError(err));
        setLiveA10Loading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [a10Run, a10Page]);

  const a10Template = useMemo(() => {
    if (!activeA10Template) return null;
    if (!liveA10Period) return activeA10Template;
    return {
      ...activeA10Template,
      dateFrom: isoToMmddyyyy(liveA10Period.from_date),
      dateTo: isoToMmddyyyy(liveA10Period.to_date),
    };
  }, [activeA10Template, liveA10Period]);

  const effectiveA10LineItems = (activeA10Template ? liveA10Items : null) ?? activeA10Template?.lineItems ?? [];

  const a10Subtotals = useMemo(
    () => a10GroupSubtotals(effectiveA10LineItems),
    [effectiveA10LineItems]
  );

  useEffect(() => {
    if (selectedReport?.kind !== "stock-status") return;
    let cancelled = false;
    fetchReportTemplates(selectedReport.reportKey).then((templates) => {
      if (!cancelled) setRemoteStockStatusTemplates(templates);
    });
    return () => {
      cancelled = true;
    };
  }, [selectedReport]);

  useEffect(() => {
    if (selectedReport?.kind !== "near-expiry") return;
    let cancelled = false;
    fetchReportTemplates(selectedReport.reportKey).then((templates) => {
      if (!cancelled) setRemoteNearExpiryTemplates(templates);
    });
    return () => {
      cancelled = true;
    };
  }, [selectedReport]);

  useEffect(() => {
    if (selectedReport?.kind !== "stock-detail") return;
    let cancelled = false;
    fetchReportTemplates(selectedReport.reportKey).then((templates) => {
      if (!cancelled) setRemoteStockDetailTemplates(templates);
    });
    return () => {
      cancelled = true;
    };
  }, [selectedReport]);

  useEffect(() => {
    if (selectedReport?.kind !== "dispense") return;
    let cancelled = false;
    fetchReportTemplates(selectedReport.reportKey).then((templates) => {
      if (!cancelled) setRemoteDispenseTemplates(templates);
    });
    return () => {
      cancelled = true;
    };
  }, [selectedReport]);

  //useEffect(() => {
  //  if (!isReceiveKind(selectedReport?.kind)) return;
  //  let cancelled = false;
  //  fetchReportTemplates(selectedReport!.reportKey).then((templates) => {
  //    if (!cancelled) setRemoteReceiveTemplates(templates);
  //  });
  //  return () => {
  //    cancelled = true;
  //  };
  //}, [selectedReport]);
  useEffect(() => {
      if (
          !selectedReport ||
          !isReceiveKind(selectedReport.kind) ||
          !("reportKey" in selectedReport)
      ) {
          return;
      }

      let cancelled = false;

      fetchReportTemplates(selectedReport.reportKey).then((templates) => {
          if (!cancelled) setRemoteReceiveTemplates(templates);
      });

      return () => {
          cancelled = true;
      };
  }, [selectedReport]);

  const remoteReceiveTemplateId = useMemo(
    () => remoteReceiveTemplates.find((t) => t.name === receiveTemplateName)?.id ?? null,
    [remoteReceiveTemplates, receiveTemplateName]
  );

  const remoteDispenseTemplateId = useMemo(
    () => remoteDispenseTemplates.find((t) => t.name === dispenseTemplateName)?.id ?? null,
    [remoteDispenseTemplates, dispenseTemplateName]
  );

  const remoteStockDetailTemplateId = useMemo(
    () => remoteStockDetailTemplates.find((t) => t.name === stockDetailTemplateName)?.id ?? null,
    [remoteStockDetailTemplates, stockDetailTemplateName]
  );

  const remoteNearExpiryTemplateId = useMemo(
    () => remoteNearExpiryTemplates.find((t) => t.name === nearExpiryTemplateName)?.id ?? null,
    [remoteNearExpiryTemplates, nearExpiryTemplateName]
  );

  const remoteStockStatusTemplateId = useMemo(
    () => remoteStockStatusTemplates.find((t) => t.name === stockStatusTemplateName)?.id ?? null,
    [remoteStockStatusTemplates, stockStatusTemplateName]
  );

  const activeTemplateId = useMemo(() => {
    switch (selectedReport?.kind) {
      case "a10":
        return remoteA10TemplateId;
      case "stock-status":
        return remoteStockStatusTemplateId;
      case "near-expiry":
          return remoteNearExpiryTemplateId;
      case "warehouse-detail-report":
            return null;
      case "user-status-report":
            return null;
      case "org-hierarchy-report":
            return null;
      case "funding-source-info":
            return null;
      case "programme-info-report":
            return null;
      case "manufacturer-report":
            return null;
      case "purchase-return-report":
            return null;
      case "vendor-info-report":
             return null;
      case "stock-detail":
        return remoteStockDetailTemplateId;
      case "dispense":
        return remoteDispenseTemplateId;
      case "pending-receive":
      case "receive-status":
      case "dispose-detail":
      case "batch-wise-statement":
      case "in-transit":
      case "requisition-summary":
        return remoteReceiveTemplateId;
      default:
        return undefined;
    }
  }, [
    selectedReport,
    remoteA10TemplateId,
    remoteStockStatusTemplateId,
    remoteNearExpiryTemplateId,
    remoteStockDetailTemplateId,
    remoteDispenseTemplateId,
    remoteReceiveTemplateId,
  ]);

  const [liveStockStatusItems, setLiveStockStatusItems] = useState<StockStatusLineItem[] | null>(null);
  const [liveStockStatusPagination, setLiveStockStatusPagination] = useState<ReportPagination | null>(null);
  const [liveStockStatusLoading, setLiveStockStatusLoading] = useState(false);
  const [liveStockStatusError, setLiveStockStatusError] = useState<string | null>(null);

  useEffect(() => {
    if (!stockStatusRun) return;

    let cancelled = false;
    setLiveStockStatusLoading(true);
    fetchCurrentStockStatusReportData(stockStatusRun.templateId, stockStatusRun.filters, stockStatusPage)
      .then((result) => {
        if (cancelled) return;
        setLiveStockStatusItems((result?.items ?? null) as StockStatusLineItem[] | null);
        setLiveStockStatusPagination(result?.pagination ?? null);
        setLiveStockStatusError(null);
        setLiveStockStatusLoading(false);
      })
      .catch((err) => {
        if (cancelled) return;
        setLiveStockStatusItems(null);
        setLiveStockStatusPagination(null);
        setLiveStockStatusError(describeApiError(err));
        setLiveStockStatusLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [stockStatusRun, stockStatusPage]);

  const effectiveStockStatusItems = liveStockStatusItems ?? [];




  const [dismissedEmptyKey, setDismissedEmptyKey] = useState<string | null>(null);

  const a10EmptyKey =
    a10Run !== null && !liveA10Loading && liveA10Error === null && liveA10Items?.length === 0
      ? `a10:${JSON.stringify(a10Run)}:${a10Page}`
      : null;

  const stockStatusEmptyKey =
    stockStatusRun !== null &&
    !liveStockStatusLoading &&
    liveStockStatusError === null &&
    liveStockStatusItems?.length === 0
      ? `stock:${JSON.stringify(stockStatusRun)}:${stockStatusPage}`
      : null;

  const emptyRunKey =
    selectedReport?.kind === "a10"
      ? a10EmptyKey
      : selectedReport?.kind === "stock-status"
        ? stockStatusEmptyKey
        : null;

  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center" style={{ backgroundColor: "var(--surface-app)" }}>
        <p style={{ color: "var(--text-muted)" }}>Loading…</p>
      </div>
    );
  }

  if (sessionError && !user) {
    return (
      <div
        className="min-h-screen flex items-center justify-center p-6"
        style={{ backgroundColor: "var(--surface-app)" }}
      >
        <div className="flex flex-col items-center gap-4 max-w-md text-center">
          <h1 className="text-lg font-semibold" style={{ color: "var(--text-on-app)" }}>
            Cannot reach the ELMIS server
          </h1>
          <p className="text-sm" style={{ color: "var(--text-secondary)" }}>
            {sessionError} You are still signed in — this page will work again once the
            server responds.
          </p>
          <div className="flex items-center gap-3">
            <button
              type="button"
              onClick={retrySession}
              className="rounded-xl px-4 py-2 text-sm font-semibold text-white shadow-sm hover:opacity-90"
              style={{ backgroundColor: "var(--series-1)" }}
            >
              Retry
            </button>
            <button
              type="button"
              onClick={handleLogout}
              className="rounded-xl border px-4 py-2 text-sm font-medium"
              style={{ borderColor: "var(--border-hairline)", color: "var(--text-secondary)" }}
            >
              Sign in again
            </button>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen flex flex-col">
      <NoRecordsDialog
        open={emptyRunKey !== null && emptyRunKey !== dismissedEmptyKey}
        onClose={() => setDismissedEmptyKey(emptyRunKey)}
      />
      <header
        className="print:hidden flex items-center justify-between px-6 py-4 shadow-sm"
        style={{ backgroundImage: "var(--surface-header)", color: "var(--text-on-header)" }}
      >
        <div className="leading-tight">
          <h1 className="text-base font-bold" style={{ color: "var(--text-on-header)" }}>
            ELMIS Report Pool
          </h1>
          <p className="text-xs" style={{ color: "var(--text-on-header-muted)" }}>
            Supply Chain Management Service
          </p>
        </div>
        <div className="flex items-center gap-4">
          <div className="text-right leading-tight">
            <p className="text-sm font-semibold" style={{ color: "var(--text-on-header)" }}>
              {user?.name}
            </p>
            <p className="text-xs" style={{ color: "var(--text-on-header-muted)" }}>
              {user?.role ?? user?.email}
            </p>
          </div>
          <button
            onClick={handleLogout}
            className="rounded-xl border px-4 py-2 text-xs font-semibold hover:bg-white/10 transition-all"
            style={{ borderColor: "var(--border-on-header)", color: "var(--text-on-header)" }}
          >
            Log out
          </button>
        </div>
      </header>

      <main className="flex-1 flex flex-col lg:flex-row gap-4 p-6 min-h-0">
        <aside
          className="print:hidden w-full lg:w-80 shrink-0 rounded-2xl border flex flex-col min-h-0"
          style={{ backgroundColor: "var(--surface-1)", borderColor: "var(--border-hairline)" }}
        >
          <div className="p-4 flex flex-col gap-3 border-b" style={{ borderColor: "var(--border-hairline)" }}>
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search reports or facility…"
              className="w-full rounded-lg border px-3 py-2 text-xs focus:outline-none focus:ring-2"
              style={{
                borderColor: "var(--border-hairline)",
                backgroundColor: "var(--surface-page)",
                color: "var(--text-primary)",
                ["--tw-ring-color" as string]: "color-mix(in oklab, var(--series-1) 35%, transparent)",
              }}
            />
          </div>

          <div className="flex-1 overflow-y-auto divide-y" style={{ borderColor: "var(--border-hairline)" }}>
            {filteredReports.length === 0 && (
              <p className="p-4 text-xs" style={{ color: "var(--text-muted)" }}>
                No reports match your filters.
              </p>
            )}
            {filteredReports.map((report) => {
              const isSelected = report.id === selectedId;
              const hue = hueFor(report.kind);
              return (
                <button
                  key={report.id}
                  onClick={() => setSelectedId(report.id)}
                  className="w-full text-left p-4 flex flex-col gap-1.5 transition-colors"
                  style={{
                    backgroundColor: isSelected ? hue.soft : "transparent",
                    borderLeft: isSelected ? "3px solid " + hue.base : "3px solid transparent",
                  }}
                >
                  <div className="flex items-center gap-2">
                    <span
                      aria-hidden
                      className="h-2.5 w-2.5 rounded-full shrink-0"
                      style={{ backgroundColor: hue.base }}
                    />
                    <p className="text-sm font-semibold" style={{ color: "var(--text-primary)" }}>
                      {report.title}
                    </p>
                  </div>
                  <p className="text-xs" style={{ color: "var(--text-secondary)" }}>
                    {report.facility}
                  </p>
                  <span className="text-[11px] mt-0.5" style={{ color: "var(--text-muted)" }}>
                    {report.period}
                  </span>
                </button>
              );
            })}
          </div>
        </aside>

        <section
          className="flex-1 rounded-2xl border p-6 flex flex-col gap-6 min-h-0 overflow-y-auto"
          style={{ backgroundColor: "var(--surface-1)", borderColor: "var(--border-hairline)" }}
        >
          {!selectedReport ? (
            <div className="flex-1 flex items-center justify-center">
              <p className="text-sm" style={{ color: "var(--text-muted)" }}>
                Select a report from the pool to view its details.
              </p>
            </div>
          ) : (
            <div className="contents">
              <div className="flex items-start justify-between gap-4 flex-wrap">
                <div>
                  <p
                    className="inline-block text-[11px] font-semibold rounded-full px-2.5 py-1"
                    style={{
                      backgroundColor: hueFor(selectedReport.kind).soft,
                      color: hueFor(selectedReport.kind).base,
                    }}
                  >
                    {selectedReport.id} · {selectedReport.type}
                  </p>
                  <h2 className="text-xl font-bold mt-0.5" style={{ color: "var(--text-primary)" }}>
                    {selectedReport.title}
                  </h2>
                </div>
                <div className="print:hidden flex items-center gap-2 flex-wrap justify-end">
                  {selectedReport.kind === "a10" && (
                    <>
                      <select
                        value={a10TemplateName}
                        onChange={(e) => {
                          setA10TemplateName(e.target.value);
                          setA10Page(1);
                        }}
                        className="rounded-lg border px-2.5 py-1.5 text-xs"
                        style={{
                          borderColor: "var(--border-hairline)",
                          backgroundColor: "var(--surface-page)",
                          color: "var(--text-primary)",
                        }}
                      >
                        {remoteA10Templates.map((t) => (
                          <option key={t.id} value={t.name}>
                            {t.name}
                          </option>
                        ))}
                      </select>
                      <span
                        className="text-[11px] font-semibold rounded-md border px-2.5 py-1"
                        style={{ borderColor: "var(--text-primary)", color: "var(--text-primary)" }}
                      >
                        {selectedReport.annexLabel}
                      </span>
                      {liveA10Loading && (
                        <span className="text-[11px]" style={{ color: "var(--text-muted)" }}>
                          Loading live data…
                        </span>
                      )}
                    </>
                  )}
                  {selectedReport.kind === "stock-detail" && (
                    <select
                      value={stockDetailTemplateName}
                      onChange={(e) => setStockDetailTemplateName(e.target.value)}
                      className="rounded-lg border px-2.5 py-1.5 text-xs max-w-[280px]"
                      style={{
                        borderColor: "var(--border-hairline)",
                        backgroundColor: "var(--surface-page)",
                        color: "var(--text-primary)",
                      }}
                    >
                      {remoteStockDetailTemplates.map((t) => (
                        <option key={t.id} value={t.name}>
                          {t.name}
                        </option>
                      ))}
                    </select>
                  )}
                  {selectedReport.kind === "dispense" && (
                    <select
                      value={dispenseTemplateName}
                      onChange={(e) => setDispenseTemplateName(e.target.value)}
                      className="rounded-lg border px-2.5 py-1.5 text-xs max-w-[280px]"
                      style={{
                        borderColor: "var(--border-hairline)",
                        backgroundColor: "var(--surface-page)",
                        color: "var(--text-primary)",
                      }}
                    >
                      {remoteDispenseTemplates.map((t) => (
                        <option key={t.id} value={t.name}>
                          {t.name}
                        </option>
                      ))}
                    </select>
                  )}
                  {isReceiveKind(selectedReport.kind) && (
                    <select
                      value={receiveTemplateName}
                      onChange={(e) => setReceiveTemplateName(e.target.value)}
                      className="rounded-lg border px-2.5 py-1.5 text-xs max-w-[280px]"
                      style={{
                        borderColor: "var(--border-hairline)",
                        backgroundColor: "var(--surface-page)",
                        color: "var(--text-primary)",
                      }}
                    >
                      {remoteReceiveTemplates.map((t) => (
                        <option key={t.id} value={t.name}>
                          {t.name}
                        </option>
                      ))}
                    </select>
                  )}
                  {selectedReport.kind === "near-expiry" && (
                    <select
                      value={nearExpiryTemplateName}
                      onChange={(e) => setNearExpiryTemplateName(e.target.value)}
                      className="rounded-lg border px-2.5 py-1.5 text-xs max-w-[280px]"
                      style={{
                        borderColor: "var(--border-hairline)",
                        backgroundColor: "var(--surface-page)",
                        color: "var(--text-primary)",
                      }}
                    >
                      {remoteNearExpiryTemplates.map((t) => (
                        <option key={t.id} value={t.name}>
                          {t.name}
                        </option>
                      ))}
                    </select>
                  )}
                  {selectedReport.kind === "stock-status" && (
                    <>
                      <select
                        value={stockStatusTemplateName}
                        onChange={(e) => {
                          setStockStatusTemplateName(e.target.value);
                          setStockStatusPage(1);
                        }}
                        className="rounded-lg border px-2.5 py-1.5 text-xs"
                        style={{
                          borderColor: "var(--border-hairline)",
                          backgroundColor: "var(--surface-page)",
                          color: "var(--text-primary)",
                        }}
                      >
                        {remoteStockStatusTemplates.map((t) => (
                          <option key={t.id} value={t.name}>
                            {t.name}
                          </option>
                        ))}
                      </select>
                      {liveStockStatusLoading && (
                        <span className="text-[11px]" style={{ color: "var(--text-muted)" }}>
                          Loading live data…
                        </span>
                      )}
                    </>
                  )}
                  {(selectedReport.kind === "a10" ||
                    selectedReport.kind === "stock-status" ||
                    selectedReport.kind === "near-expiry" ||
                    selectedReport.kind === "stock-detail" ||
                    selectedReport.kind === "dispense" ||
                    isReceiveKind(selectedReport.kind)) && (
                    <div className="flex items-center gap-1">
                      <input
                        type="text"
                        value={newTemplateName}
                        onChange={(e) => setNewTemplateName(e.target.value)}
                        placeholder="New template name"
                        className="rounded-lg border px-2 py-1.5 text-xs w-36"
                        style={{
                          borderColor: "var(--border-hairline)",
                          backgroundColor: "var(--surface-page)",
                          color: "var(--text-primary)",
                        }}
                      />
                      <button
                        onClick={handleSaveTemplate}
                        disabled={savingTemplate}
                        title="Save the current filters as a template"
                        className="rounded-lg border px-2.5 py-1.5 text-xs font-semibold hover:opacity-90 transition-all"
                        style={{
                          borderColor: "var(--series-1)",
                          color: "var(--series-1)",
                          backgroundColor: "var(--hue-teal-soft)",
                        }}
                      >
                        {savingTemplate ? "Saving…" : "Save as template"}
                      </button>
                    </div>
                  )}
                  {saveTemplateError && (
                    <span className="text-[11px]" style={{ color: "var(--status-critical)" }}>
                      {saveTemplateError}
                    </span>
                  )}
                  {(selectedReport.kind === "a10" ||
                    selectedReport.kind === "stock-status" ||
                    selectedReport.kind === "near-expiry" ||
                                          selectedReport.kind === "stock-detail" ||
                                          selectedReport.kind === "dispense" || isReceiveKind(selectedReport.kind) || selectedReport.kind === "warehouse-detail-report" || selectedReport.kind === "user-status-report" || selectedReport.kind === "org-hierarchy-report" || selectedReport.kind === "funding-source-info" || selectedReport.kind === "programme-info-report" || selectedReport.kind === "manufacturer-report" || selectedReport.kind === "purchase-return-report" || selectedReport.kind === "vendor-info-report"
                  ) && (
                    <button
                      onClick={() => {






                        const hasScope =
                          // the fiscal year counts as the filter, as in v3
                          forFiscalYearOnly_list.includes(selectedReport.kind) ||
                          (activeTemplateId ?? 0) > 0 ||
                          (user?.warehouse_id ?? null) !== null ||
                          reportFilters.periodId != null ||
                          (reportFilters.warehouseIds?.length ?? 0) > 0 ||
                          (reportFilters.productIds?.length ?? 0) > 0 ||
                            (reportFilters.provinceIds?.length ?? 0) > 0 ||
                            (reportFilters.districtIds?.length ?? 0) > 0 ||
                            (reportFilters.llgIds?.length ?? 0) > 0 ||
                            (reportFilters.sdpIds?.length ?? 0) > 0;
                        if (!hasScope) {
                          setScopeError("Please select at least one filter.");
                          return;
                        }
                        setScopeError(null);

                        if (selectedReport.kind === "a10") {
                          setA10Page(1);
                          setA10Run({
                            templateId: remoteA10TemplateId,
                            filters: reportFilters,
                            dateFrom: activeA10Template?.dateFrom
                              ? mmddyyyyToIso(activeA10Template.dateFrom)
                              : null,
                            dateTo: activeA10Template?.dateTo
                              ? mmddyyyyToIso(activeA10Template.dateTo)
                              : null,
                          });
                        } else if (selectedReport.kind === "stock-status") {
                          setStockStatusPage(1);
                          setStockStatusRun({
                            templateId: remoteStockStatusTemplateId,
                            filters: reportFilters,
                            dateFrom: null,
                            dateTo: null,
                          });
                        } else if (selectedReport.kind === "stock-detail") {
                          setStockDetailPage(1);
                          setStockDetailRun({
                            templateId: remoteStockDetailTemplateId,
                            filters: reportFilters,
                            dateFrom: null,
                            dateTo: null,
                          });
                        } else if (selectedReport.kind === "dispense") {
                          setDispensePage(1);
                          setDispenseRun({
                            templateId: remoteDispenseTemplateId,
                            filters: reportFilters,
                            dateFrom: null,
                            dateTo: null,
                          });
                        } else if (isReceiveKind(selectedReport.kind)) {
                          setReceivePage(1);
                          setReceiveRun({
                            templateId: remoteReceiveTemplateId,
                            filters: reportFilters,
                            dateFrom: null,
                            dateTo: null,
                          });
                        } else if (selectedReport.kind === "warehouse-detail-report") {
                            setWarehouseDetailsPage(1);
                            setWarehouseDetailsRun({
                                templateId: null,
                                filters: reportFilters,
                                dateFrom: null,
                                dateTo: null,
                            });
                        } else if (selectedReport.kind === "user-status-report") {
                            setUserStatusPage(1);
                            setUserStatusRun({
                                templateId: null,
                                filters: reportFilters,
                                dateFrom: null,
                                dateTo: null,
                            });
                        } else if (selectedReport.kind === "org-hierarchy-report") {
                            setOrgHierarchyPage(1);
                            setOrgHierarchyRun({
                                templateId: null,
                                filters: reportFilters,
                                dateFrom: null,
                                dateTo: null,
                            });
                        } else if (selectedReport.kind === "purchase-return-report") {
                            setpurchaseReturnPage(1);
                            setpurchaseReturnRun({
                                templateId: null,
                                filters: reportFilters,
                                dateFrom: null,
                                dateTo: null,
                            });
                        } else if (selectedReport.kind === "funding-source-info") {
                            setFundingSourceRun(Date.now());
                        } else if (selectedReport.kind === "programme-info-report") {
                            setProgrammeRun(Date.now());
                        } else if (selectedReport.kind === "manufacturer-report") {
                            setmanufacturerInfoRun(Date.now());
                        } else if (selectedReport.kind === "vendor-info-report") {
                            setvendorInfoRun(Date.now());
                        }

                          else {
                          setNearExpiryPage(1);
                          setNearExpiryRun({
                            templateId: remoteNearExpiryTemplateId,
                            filters: reportFilters,
                            dateFrom: null,
                            dateTo: null,
                          });
                        }
                      }}
                      className="rounded-xl px-4 py-2 text-xs font-semibold text-white shadow-sm hover:opacity-90 transition-all"
                      style={{ backgroundColor: "var(--series-1)" }}
                    >
                      Generate
                    </button>
                  )}
                  {scopeError && (
                    <span className="text-[11px]" style={{ color: "var(--status-critical)" }}>
                      {scopeError}
                    </span>
                  )}
                  {selectedReport.kind === "a10" && (
                    <button
                      onClick={() =>
                        downloadA10Pdf(
                          selectedReport,
                          { ...a10Template!, lineItems: effectiveA10LineItems },
                          a10Subtotals
                        )
                      }
                      className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                      style={{
                        borderColor: "var(--series-1)",
                        color: "var(--series-1)",
                        backgroundColor: "var(--hue-teal-soft)",
                      }}
                    >
                      Download PDF
                    </button>
                  )}
                  {selectedReport.kind === "stock-status" && effectiveStockStatusItems.length > 0 && (
                    <button
                      onClick={() => downloadStockStatusPdf(effectiveStockStatusItems)}
                      className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                      style={{
                        borderColor: "var(--series-1)",
                        color: "var(--series-1)",
                        backgroundColor: "var(--hue-teal-soft)",
                      }}
                    >
                      Download PDF
                    </button>
                  )}
                  {((selectedReport.kind === "a10" && effectiveA10LineItems.length > 0) ||
                    (selectedReport.kind === "stock-status" && effectiveStockStatusItems.length > 0)) && (
                    <button
                      onClick={() =>
                        selectedReport.kind === "a10"
                          ? downloadA10Csv(effectiveA10LineItems)
                          : downloadStockStatusCsv(effectiveStockStatusItems)
                      }
                      className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                      style={{
                        borderColor: "var(--series-1)",
                        color: "var(--series-1)",
                        backgroundColor: "var(--hue-teal-soft)",
                      }}
                    >
                      Download CSV
                    </button>
                  )}
                  {selectedReport.kind === "stock-status" &&
                    liveStockStatusPagination !== null &&
                    liveStockStatusPagination.totalPages > 1 && (
                      <span className="text-[11px]" style={{ color: "var(--status-critical)" }}>
                        Export covers page {liveStockStatusPagination.page.toLocaleString()} of{" "}
                        {liveStockStatusPagination.totalPages.toLocaleString()} only
                      </span>
                    )}
                  {selectedReport.kind === "a10" &&
                    liveA10Pagination !== null &&
                    liveA10Pagination.totalPages > 1 && (

                      <span className="text-[11px]" style={{ color: "var(--status-critical)" }}>
                        Export covers page {liveA10Pagination.page.toLocaleString()} of{" "}
                        {liveA10Pagination.totalPages.toLocaleString()} only
                      </span>
                    )}

                  {((selectedReport.kind === "a10" && effectiveA10LineItems.length > 0) ||
                    (selectedReport.kind === "stock-status" && effectiveStockStatusItems.length > 0)) && (
                    <button
                      onClick={() =>
                        selectedReport.kind === "a10"
                          ? downloadA10Pdf(
                              selectedReport,
                              { ...a10Template!, lineItems: effectiveA10LineItems },
                              a10Subtotals,
                              "print"
                            )
                          : downloadStockStatusPdf(effectiveStockStatusItems, "print")
                      }
                      className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                      style={{
                        borderColor: "var(--series-1)",
                        color: "var(--series-1)",
                        backgroundColor: "var(--hue-teal-soft)",
                      }}
                    >
                      Print
                    </button>
                  )}
                </div>
              </div>

              
                 {/*{activeTemplateId !== undefined && (*/}
                 {activeTemplateId !== undefined && !forNoFilter_list.includes(selectedReport.kind) && (
                  <ReportFilterPanel    
                                    
                    //showPeriod={selectedReport.kind !== "stock-status" && selectedReport.kind !== "warehouse-detail-report"}
                    //showProduct={selectedReport.kind !== "warehouse-detail-report"}
                    //showLocations={selectedReport.kind === "warehouse-detail-report" || selectedReport.kind === "user-status-report"}
                    //showDateRange={
                    //    selectedReport.kind === "stock-detail" ||
                    //    selectedReport.kind === "dispense" ||
                    //    isReceiveKind(selectedReport.kind)
                    //}
                    //showFiscalYear={selectedReport.kind === "dispense" || isReceiveKind(selectedReport.kind)}

                    showPeriod={!forPeriod_list.includes(selectedReport.kind)}
                    showProduct={!forProduct_list.includes(selectedReport.kind)}
                    showLocations={forLocation_list.includes(selectedReport.kind)}
                    showDateRange={
                      forDateRange_list.includes(selectedReport.kind) ||
                      (isReceiveKind(selectedReport.kind) && !forFiscalYearOnly_list.includes(selectedReport.kind))
                    }
                    showFiscalYear={forFiscalYear_list.includes(selectedReport.kind) || isReceiveKind(selectedReport.kind)}
                    
                    filters={reportFilters}
                    onChange={(next) => {
                      setReportFilters(next);
                      setA10Page(1);
                      setStockStatusPage(1);
                      setNearExpiryPage(1);
                    }}
                  />
                )}

              <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
                {(selectedReport.kind === "a10"
                  ? [
                      { label: "Region", value: a10Template!.region },
                      { label: "Province", value: a10Template!.province },
                      { label: "City/Municipality", value: a10Template!.cityMunicipality },
                      { label: a10Template!.fourthFieldLabel, value: a10Template!.fourthFieldValue },
                      { label: "Warehouse Name", value: a10Template!.warehouseName },
                      { label: "Period Covered", value: a10Template!.dateFrom ? `${a10Template!.dateFrom} – ${a10Template!.dateTo}` : "—" },
                      { label: "Submitted By", value: selectedReport.submittedBy },
                      { label: "Submitted On", value: selectedReport.submittedOn },
                    ]
                  : [
                      { label: "Facility", value: selectedReport.facility },
                      { label: "Reporting Period", value: selectedReport.period },
                      { label: "Submitted By", value: selectedReport.submittedBy },
                      { label: "Submitted On", value: selectedReport.submittedOn },
                    ]
                ).map((field) => (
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

              {selectedReport.kind === "a10" ? (
                <div className="print:hidden overflow-x-auto rounded-xl border" style={{ borderColor: "var(--border-hairline)" }}>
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
                      {effectiveA10LineItems.map((item, i) => {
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
                          {a10Subtotals[i] > 0 && (
                            <tr style={{ backgroundColor: "var(--surface-page)" }}>
                              <td colSpan={A10_QUANTITY_COL_INDEX}></td>
                              <td className="px-3 py-2 text-right font-bold whitespace-nowrap" style={{ color: "var(--text-primary)" }}>
                                {a10Subtotals[i].toLocaleString()}
                              </td>
                              <td colSpan={A10_COLUMNS.length - A10_QUANTITY_COL_INDEX - 1}></td>
                            </tr>
                          )}
                        </Fragment>
                        );
                      })}
                    </tbody>
                  </table>
                  {liveA10Error && <ErrorNote message={liveA10Error} />}
                  <ReportPager
                    pagination={liveA10Pagination}
                    loading={liveA10Loading}
                    onPageChange={setA10Page}
                  />
                </div>
              ) : selectedReport.kind === "stock-status" ? (
                <div className="overflow-x-auto rounded-xl border" style={{ borderColor: "var(--border-hairline)" }}>
                  {effectiveStockStatusItems.length === 0 ? (
                    <p className="px-3 py-6 text-center text-xs" style={{ color: "var(--text-muted)" }}>
                      {liveStockStatusLoading
                        ? "Loading…"
                        : stockStatusRun === null
                          ? "Choose a scope above, then press Generate."
                          : "No stock status data for this scope."}
                    </p>
                  ) : (
                    groupStockStatusByWarehouse(effectiveStockStatusItems).map((group) => (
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
                                {STOCK_STATUS_COLUMNS.map((col) => {
                                  const value = item[col.key];
                                  return (
                                    <td
                                      key={col.key}
                                      className={`px-3 py-2 whitespace-nowrap ${col.numeric ? "text-right" : ""}`}
                                      style={{ color: "var(--text-secondary)" }}
                                    >
                                      {col.numeric ? (value as number).toLocaleString() : String(value ?? "")}
                                    </td>
                                  );
                                })}
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    ))
                  )}
                  {liveStockStatusError && <ErrorNote message={liveStockStatusError} />}
                  <ReportPager
                    pagination={liveStockStatusPagination}
                    loading={liveStockStatusLoading}
                    onPageChange={setStockStatusPage}
                  />
                </div>
              ) : selectedReport.kind === "stock-detail" ? (
                <StockDetailReport
                  run={stockDetailRun}
                  page={stockDetailPage}
                  onPageChange={setStockDetailPage}
                />
              ) : selectedReport.kind === "dispense" ? (
                <DispenseReport
                  run={dispenseRun}
                  page={dispensePage}
                  onPageChange={setDispensePage}
                />
              ) : isReceiveKind(selectedReport.kind) ? (
                <TabularReport
                  variant={selectedReport.kind}
                  run={receiveRun}
                  page={receivePage}
                  onPageChange={setReceivePage}
                />
              ) : selectedReport.kind === "near-expiry" ? (
                <NearExpiryReport
                  run={nearExpiryRun}
                  page={nearExpiryPage}
                  onPageChange={setNearExpiryPage}
                  />
              ) : selectedReport.kind === "warehouse-detail-report" ? (
                
                 <WarehouseDetailsReport
                     run={warehouseDetailsRun}
                     page={warehouseDetailsPage}
                     onPageChange={setWarehouseDetailsPage}
                  />
              ) : selectedReport.kind === "user-status-report" ? (

                  <UserStatusReport
                      run={userStatusRun}
                      page={userStatusPage}
                      onPageChange={setUserStatusPage}
                  />
              ) : selectedReport.kind === "org-hierarchy-report" ? (

                    <OrgHierarchyReport
                      run={orgHierarchyRun}
                      page={orgHierarchyPage}
                      onPageChange={setOrgHierarchyPage}
                  />
              ) : selectedReport.kind === "funding-source-info" ? (

                    <FundingSourceReport
                      run={fundingSourceRun}
                      
                    />
              ) : selectedReport.kind === "programme-info-report" ? (

                      <ProgrammeReport
                          run={programmeRun}
                  
                  />
              ) : selectedReport.kind === "manufacturer-report" ? (

                     <ManufacturerReport
                         run={manufacturerInfoRun}
                
                 />
              ) : selectedReport.kind === "vendor-info-report" ? (

                  <VendorReport
                      run={vendorInfoRun}
                 
                    />
              ) : selectedReport.kind === "purchase-return-report" ? (
              
                      <PurchaseReturnReport
                        run={purchaseReturnRun}
                        page={purchaseReturnPage}
                        onPageChange={setpurchaseReturnPage}
                   />
              ) : (

                <PropertyTransferReport />
              )}
            </div>
          )}

          {selectedReport?.kind === "a10" && a10Template && (
            <A10PrintSheet
              report={selectedReport}
              template={{ ...a10Template, lineItems: effectiveA10LineItems }}
              subtotals={a10Subtotals}
            />
          )}
        </section>
      </main>
    </div>
  );
}
