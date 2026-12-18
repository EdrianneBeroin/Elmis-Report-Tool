"use client";

import { useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import {
  type ReportFilters,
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
import { ReportList, rememberRecentReport } from "./ReportList";
import { DashboardHome } from "./DashboardHome";
import { copyText, readReportLink, reportLinkPath } from "./reportLink";
import { Annex10Report, type A10Template } from "./Annex10Report";
import { CurrentStockStatusReport } from "./CurrentStockStatusReport";
import { NearExpiryReport } from "./NearExpiryReport";
import { DispenseReport } from "./DispenseReport";
import { TabularReport } from "./TabularReport";
import { StockDetailReport } from "./StockDetailReport";
import { WarehouseDetailsReport } from "./WarehouseDetailsReport";
import { UserStatusReport } from "./UserStatusReport";
import { OrgHierarchyReport } from "./OrgHierarchyReport";
import { FundingSourceReport } from "./FundingSourceReport";
import { ProgrammeReport } from "./ProgrammeReport";
import { ManufacturerReport } from "./ManufacturerReport";
import { PurchaseReturnReport } from "./PurchaseReturnReport";
import { VendorReport } from "./VendorReport";
import { CommodityIssueReport } from "./CommodityIssueReport";
import { CommodityReceiveSummaryReport } from "./CommodityReceiveSummaryReport";
import { CommodityIssueSummaryReport } from "./CommodityIssueSummaryReport";
import { StockSummaryReport } from "./StockSummaryReport";
import { OutboundSummaryReport } from "./OutboundSummaryReport";
import { InboundSummaryReport } from "./InboundSummaryReport";
import { AbcInventoryReport } from "./AbcInventoryReport";
import { StockCardReport } from "./StockCardReport";
import { MovementPerSkuReport } from "./MovementPerSkuReport";
import { QuarterlyStockOutReport } from "./QuarterlyStockOutReport";
import { ExpiredDrugListReport } from "./ExpiredDrugListReport";
import { NearExpirySupplierReport } from "./NearExpirySupplierReport";
import { AllocationListDetailReport } from "./AllocationListDetailReport";
import { StockAdjustmentDetailReport } from "./StockAdjustmentDetailReport";
import { StockAvailabilityConsumptionReport } from "./StockAvailabilityConsumptionReport";


type ReportBase = {
  id: string;
  title: string;
  type: string;
  facility: string;
  period: string;
  submittedBy: string;
  submittedOn: string;
};

function mmddyyyyToIso(date: string): string {
  const [mm, dd, yyyy] = date.split("/");
  return `${yyyy}-${mm}-${dd}`;
}

type A10Report = ReportBase & {
  kind: "a10";
  annexLabel: string;
  reportKey: string;
  templates: A10Template[];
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
type CommodityIssueDetailEntry = {
    kind: "commodity-issue-detail";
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
type CommodityReceiveSummaryEntry = {
    kind: "commodity-receive-summary";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type CommodityIssueSummaryEntry = {
    kind: "commodity-issue-summary";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type StockSummaryEntry = {
    kind: "stock-summary";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type OutboundSummaryEntry  = {
    kind: "outbound-summary";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type InboundSummaryEntry = {
    kind: "inbound-summary";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type AbcInventoryEntry = {
    kind: "abc-inventory";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type StockCardEntry = {
    kind: "stock-card";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type MovementPerSkuEntry = {
    kind: "movement-per-sku";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type QuarterlyStockOutEntry = {
    kind: "quarterly-stock-out";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type ExpiredDrugListEntry = {
    kind: "expired-drug-list";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type NearExpirySupplierEntry = {
    kind: "near-expiry-supplier";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type AllocationListDetailEntry = {
    kind: "allocation-list-detail";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type StockAdjustmentDetailEntry = {
 kind: "stock-adjustment-detail";
    id: string;
    title: string;
    type: string;
    facility: string;
    period: string;
    submittedBy: string;
    submittedOn: string;
    reportKey: string;
};
type StockAvailabilityConsumptionEntry = {
    kind: "stock-availability-consumption";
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
    | VendorReportEntry
    | CommodityIssueDetailEntry
    | CommodityReceiveSummaryEntry
    | CommodityIssueSummaryEntry
    | StockSummaryEntry
    | OutboundSummaryEntry
    | InboundSummaryEntry
    | AbcInventoryEntry
    | StockCardEntry
    | MovementPerSkuEntry
    | QuarterlyStockOutEntry
    | ExpiredDrugListEntry
    | NearExpirySupplierEntry
    | AllocationListDetailEntry
    | StockAdjustmentDetailEntry
    | StockAvailabilityConsumptionEntry;

// report key for conditioned filter
const forPeriod_list = ["stock-status", "warehouse-detail-report", "user-status-report", "org-hierarchy-report", "purchase-return-report", "batch-wise-statement", "commodity-issue-detail", "commodity-receive-summary", "commodity-issue-summary", "stock-summary", "outbound-summary", "inbound-summary", "abc-inventory", "stock-card", "movement-per-sku", "quarterly-stock-out", "expired-drug-list", "allocation-list-detail", "stock-adjustment-detail", "stock-availability-consumption"];
const forProduct_list = ["user-status-report", "warehouse-detail-report", "org-hierarchy-report", "purchase-return-report", "commodity-receive-summary", "commodity-issue-summary", "abc-inventory", "stock-card", "quarterly-stock-out", "expired-drug-list", "near-expiry-supplier", "allocation-list-detail"];
const forLocation_list = ["user-status-report", "warehouse-detail-report", "org-hierarchy-report", "purchase-return-report", "commodity-issue-detail", "commodity-receive-summary", "commodity-issue-summary", "stock-summary", "outbound-summary", "inbound-summary", "abc-inventory", "stock-card", "movement-per-sku", "expired-drug-list", "allocation-list-detail", "stock-adjustment-detail", "stock-availability-consumption"];
const forDateRange_list = ["stock-detail", "dispense", "purchase-return-report", "commodity-receive-summary", "commodity-issue-summary", "commodity-issue-detail", "outbound-summary", "stock-summary", "inbound-summary", "stock-card", "movement-per-sku", "quarterly-stock-out", "allocation-list-detail", "stock-adjustment-detail"];
const forFiscalYear_list = ["dispense"];
// covers a whole fiscal year, so only the fiscal year picker is shown
const forFiscalYearOnly_list = ["batch-wise-statement"];

const forNoFilter_list = ["funding-source-info", "programme-info-report", "manufacturer-report", "vendor-info-report"];

// ===============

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
    {
        kind: "commodity-issue-detail",
        id: "RPT-CID-001",
        title: "Commodity Issue Detail Report",
        type: "Commodity Issue",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-20",
        reportKey: "commodity-issue-detail",
    },
    {
        kind: "commodity-receive-summary",
        id: "RPT-CRS-001",
        title: "Commodity Receive Summary Report",
        type: "Commodity Receive Summary",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-30",
        reportKey: "commodity-receive-summary",
    },
    {
        kind: "commodity-issue-summary",
        id: "RPT-CIS-001",
        title: "Commodity Issue Summary Report",
        type: "Commodity Issue Summary",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-30",
        reportKey: "commodity-issue-summary",
    },
    {
        kind: "stock-summary",
        id: "RPT-SSR-001",
        title: "Stock Summary Report",
        type: "Stock Summary",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-11-30",
        reportKey: "stock-summary",
    },
    {
        kind: "outbound-summary",
        id: "RPT-OBS-001",
        title: "Outbound Summary Report",
        type: "Outbound Summary",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-01",
        reportKey: "outbound-summary",
    },
    {
        kind: "inbound-summary",
        id: "RPT-IBS-001",
        title: "Inbound Summary Report",
        type: "Inbound Summary",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-01",
        reportKey: "inbound-summary",
    },
    {
        kind: "abc-inventory",
        id: "RPT-ABC-001",
        title: "ABC Inventory Report",
        type: "Pipeline Inventory",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-04",
        reportKey: "abc-inventory",
    },
    {
        kind: "stock-card",
        id: "RPT-SCR-001",
        title: "Stock Card Report",
        type: "Stock Card",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-06",
        reportKey: "stock-card",
    },
    {
        kind: "movement-per-sku",
        id: "RPT-MPS-001",
        title: "Movement per SKU Report",
        type: "Movement per SKU",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-06",
        reportKey: "movement-per-sku",
    },
    {
        kind: "quarterly-stock-out",
        id: "RPT-QSO-001",
        title: "Quarterly Stock Out Report",
        type: "Quarterly Stock Out",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-08",
        reportKey: "quarterly-stock-out",
    },
    {
        kind: "expired-drug-list",
        id: "RPT-EDL-001",
        title: "Expired Drug List Report",
        type: "Expired Drug List",
        facility: "DOH Central Warehouse",
        period: "As of today",
        submittedBy: "System",
        submittedOn: "2026-12-09",
        reportKey: "expired-drug-list",
    },
    {
        kind: "near-expiry-supplier",
        id: "RPT-NES-001",
        title: "Near Expiry Report With Supplier Report",
        type: "Near Expiry Report With Supplier",
        facility: "DOH Central Warehouse",
        period: "Next 36 months",
        submittedBy: "System",
        submittedOn: "2026-12-09",
        reportKey: "near-expiry-supplier",
    },
    {
        kind: "allocation-list-detail",
        id: "RPT-ALD-001",
        title: "Allocation List Detail Report",
        type: "Allocation List Detail",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-18",
        reportKey: "allocation-list-detail",
    },
    {
        kind: "stock-adjustment-detail",
        id: "RPT-SAD-001",
        title: "Stock Adjustment Detail Report",
        type: "Stock Adjustment Detail",
        facility: "DOH Central Warehouse",
        period: "Current",
        submittedBy: "System",
        submittedOn: "2026-12-18",
        reportKey: "stock-adjustment-detail",
    },
    {
        kind: "stock-availability-consumption",
        id: "RPT-SAC-001",
        title: "Stock Availability and Consumption Report",
        type: "Stock Availability and Consumption",
        facility: "DOH Central Warehouse",
        period: "Quarter",
        submittedBy: "System",
        submittedOn: "2026-12-18",
        reportKey: "stock-availability-consumption",
    },
];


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

const HOME_ID = "home";

type PendingOpen = { id: string; filters: ReportFilters; run: boolean };

function pendingFromLink(): PendingOpen | null {
  if (typeof window === "undefined") return null;
  const link = readReportLink(window.location.search);
  const report = link ? REPORTS.find((r) => r.kind === link.kind) : undefined;
  return link && report ? { id: report.id, filters: link.filters, run: link.run } : null;
}

export default function Dashboard() {
  const router = useRouter();
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);
  const [sessionError, setSessionError] = useState<string | null>(null);
  const [sessionAttempt, setSessionAttempt] = useState(0);
  const [selectedId, setSelectedId] = useState<string>(HOME_ID);
  const [pendingOpen, setPendingOpen] = useState<PendingOpen | null>(pendingFromLink);
  const [linkMessage, setLinkMessage] = useState<string | null>(null);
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
  const [commodityIssueDetailRun, setcommodityIssueDetailRun] = useState<RunScope | null>(null);
  const [commodityIssueDetailPage, setcommodityIssueDetailPage] = useState(1);
  const [commodityReceiveSummaryRun, setcommodityReceiveSummaryRun] = useState<RunScope | null>(null);
  const [commodityReceiveSummaryPage, setcommodityReceiveSummaryPage] = useState(1);
  const [commodityIssueSummaryRun, setcommodityIssueSummaryRun] = useState<RunScope | null>(null);
  const [commodityIssueSummaryPage, setcommodityIssueSummaryPage] = useState(1);
  const [stockSummaryRun, setstockSummaryRun] = useState<RunScope | null>(null);
  const [stockSummaryPage, setstockSummaryPage] = useState(1);
  const [outboundSummaryRun, setOutboundSummaryRun] = useState<RunScope | null>(null);
  const [outboundSummaryPage, setOutboundSummaryPage] = useState(1);
  const [inboundSummaryRun, setInboundSummaryRun] = useState<RunScope | null>(null);
  const [inboundSummaryPage, setInboundSummaryPage] = useState(1);
  const [abcInventoryRun, setAbcInventoryRun] = useState<RunScope | null>(null);
  const [abcInventoryPage, setAbcInventoryPage] = useState(1);
  const [stockCardRun, setStockCardRun] = useState<RunScope | null>(null);
  const [stockCardPage, setStockCardPage] = useState(1);
  const [movementPerSkuRun, setMovementPerSkuRun] = useState<RunScope | null>(null);
  const [movementPerSkuPage, setMovementPerSkuPage] = useState(1);
  const [quarterlyStockOutRun, setQuarterlyStockOutRun] = useState<RunScope | null>(null);
  const [quarterlyStockOutPage, setQuarterlyStockOutPage] = useState(1);
  const [allocationListDetailRun, setAllocationListDetailRun] = useState<RunScope | null>(null);
  const [allocationListDetailPage, setAllocationListDetailPage] = useState(1);
  const [stockAdjustmentDetailRun, setStockAdjustmentDetailRun] = useState<RunScope | null>(null);
  const [stockAdjustmentDetailPage, setStockAdjustmentDetailPage] = useState(1);
  const [stockAvailabilityRun, setStockAvailabilityRun] = useState<RunScope | null>(null);
  const [stockAvailabilityPage, setStockAvailabilityPage] = useState(1);
  const [expiredDrugListRun, setExpiredDrugListRun] = useState<RunScope | null>(null);
  const [expiredDrugListPage, setExpiredDrugListPage] = useState(1);
  const [expiredDrugListTemplateName, setExpiredDrugListTemplateName] = useState<string>("--None--");
  const [remoteExpiredDrugListTemplates, setRemoteExpiredDrugListTemplates] = useState<ReportTemplate[]>([
      { id: -1, name: "--None--", filters: {} },
  ]);
  const [nearExpirySupplierRun, setNearExpirySupplierRun] = useState<RunScope | null>(null);
  const [nearExpirySupplierPage, setNearExpirySupplierPage] = useState(1);
  const [nearExpirySupplierTemplateName, setNearExpirySupplierTemplateName] = useState<string>("--None--");
  const [remoteNearExpirySupplierTemplates, setRemoteNearExpirySupplierTemplates] = useState<ReportTemplate[]>([
      { id: -1, name: "--None--", filters: {} },
  ]);

  const [fundingSourceRun, setFundingSourceRun] = useState<number | null>(null);
  const [programmeRun, setProgrammeRun] = useState<number | null>(null);
  const [manufacturerInfoRun, setmanufacturerInfoRun] = useState<number | null>(null);
  const [vendorInfoRun, setvendorInfoRun] = useState<number | null>(null);

  const [stockDetailRun, setStockDetailRun] = useState<RunScope | null>(null);
  const [dispenseRun, setDispenseRun] = useState<RunScope | null>(null);
  const [receiveRun, setReceiveRun] = useState<RunScope | null>(null);
  const [scopeError, setScopeError] = useState<string | null>(null);
  const [a10TemplateName, setA10TemplateName] = useState<string>("--None--");
  const [a10TemplateResetKey, setA10TemplateResetKey] = useState<string>(HOME_ID);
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
  const [stockStatusResetKey, setStockStatusResetKey] = useState<string>(HOME_ID);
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
        const { pathname, search } = window.location;
        router.replace(search ? `/login?next=${encodeURIComponent(pathname + search)}` : "/login");
        return;
      }
      if (result.status === "unreachable") {
        setSessionError(result.message);
        setLoading(false);
        return;
      }
      const linked = pendingFromLink();
      const allowed = result.user.allowed_reports;
      const linkedKind = linked ? REPORTS.find((r) => r.id === linked.id)?.kind : undefined;
      if (linked && allowed && (!linkedKind || !allowed.includes(linkedKind))) setPendingOpen(null);
      else if (linked) rememberRecentReport(linked.id);
      if (window.location.search) window.history.replaceState(null, "", window.location.pathname);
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

  const visibleReports = useMemo(() => {
    const allowed = user?.allowed_reports;
    return allowed ? REPORTS.filter((report) => allowed.includes(report.kind)) : REPORTS;
  }, [user]);

  const selectedReport = useMemo(
    () => visibleReports.find((report) => report.id === selectedId) ?? null,
    [selectedId, visibleReports]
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
        selectedReport.kind !== "requisition-summary" &&
        selectedReport.kind !== "expired-drug-list" &&
        selectedReport.kind !== "near-expiry-supplier")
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
      } else if (selectedReport.kind === "expired-drug-list") {
          setRemoteExpiredDrugListTemplates((prev) => [...prev, saved]);
          setExpiredDrugListTemplateName(saved.name);
      } else if (selectedReport.kind === "near-expiry-supplier") {
          setRemoteNearExpirySupplierTemplates((prev) => [...prev, saved]);
          setNearExpirySupplierTemplateName(saved.name);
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
    setcommodityIssueDetailRun(null)
    setcommodityIssueDetailPage(1);
    setcommodityReceiveSummaryRun(null)
    setcommodityReceiveSummaryPage(1);
    setcommodityIssueSummaryRun(null)
    setcommodityIssueSummaryPage(1);
    setstockSummaryRun(null);
    setstockSummaryPage(1);
    setOutboundSummaryRun(null)
    setOutboundSummaryPage(1);
    setInboundSummaryRun(null)
    setInboundSummaryPage(1);
    setAbcInventoryRun(null)
    setAbcInventoryPage(1);
    setStockCardRun(null)
    setStockCardPage(1);
    setMovementPerSkuRun(null)
    setMovementPerSkuPage(1);
    setQuarterlyStockOutRun(null)
    setQuarterlyStockOutPage(1);
    setExpiredDrugListRun(null);
    setExpiredDrugListPage(1);
    setAllocationListDetailRun(null);
    setAllocationListDetailPage(1);
    setStockAdjustmentDetailRun(null);
    setStockAdjustmentDetailPage(1);
    setStockAvailabilityRun(null);
    setStockAvailabilityPage(1);
    setExpiredDrugListTemplateName("--None--");
    setNearExpirySupplierRun(null);
    setNearExpirySupplierPage(1);
    setNearExpirySupplierTemplateName("--None--");
    setLinkMessage(null);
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

   useEffect(() => {
       if (selectedReport?.kind !== "expired-drug-list") return;
       let cancelled = false;
       fetchReportTemplates(selectedReport.reportKey).then((templates) => {
           if (!cancelled) setRemoteExpiredDrugListTemplates(templates);
       });
       return () => {
           cancelled = true;
       };
   }, [selectedReport]);

   useEffect(() => {
       if (selectedReport?.kind !== "near-expiry-supplier") return;
       let cancelled = false;
       fetchReportTemplates(selectedReport.reportKey).then((templates) => {
           if (!cancelled) setRemoteNearExpirySupplierTemplates(templates);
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

  const remoteExpiredDrugListTemplateId = useMemo(
      () => remoteExpiredDrugListTemplates.find((t) => t.name === expiredDrugListTemplateName)?.id ?? null,
      [remoteExpiredDrugListTemplates, expiredDrugListTemplateName]
  );

  const remoteNearExpirySupplierTemplateId = useMemo(
      () => remoteNearExpirySupplierTemplates.find((t) => t.name === nearExpirySupplierTemplateName)?.id ?? null,
      [remoteNearExpirySupplierTemplates, nearExpirySupplierTemplateName]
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
      case "commodity-issue-detail":
            return null;
      case "commodity-receive-summary":
            return null;
      case "commodity-issue-summary":
            return null;
      case "stock-summary":
            return null;
      case "outbound-summary":
            return null;
      case "inbound-summary":
            return null;
      case "abc-inventory":
            return null;
      case "stock-card":
            return null;
      case "movement-per-sku":
            return null;
      case "quarterly-stock-out":
            return null;
      case "allocation-list-detail":
            return null;
      case "stock-adjustment-detail":
            return null;
      case "stock-availability-consumption":
            return null;
      case "expired-drug-list":
            return remoteExpiredDrugListTemplateId;
      case "near-expiry-supplier":
            return remoteNearExpirySupplierTemplateId;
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
    remoteExpiredDrugListTemplateId,
    remoteNearExpirySupplierTemplateId,
  ]);

  function generate(filters: ReportFilters) {
    if (!selectedReport) return;
    const hasScope =
      // the fiscal year counts as the filter, as in v2
      forFiscalYearOnly_list.includes(selectedReport.kind) ||
      (activeTemplateId ?? 0) > 0 ||
      (user?.warehouse_id ?? null) !== null ||
      filters.periodId != null ||
      (filters.warehouseIds?.length ?? 0) > 0 ||
      (filters.productIds?.length ?? 0) > 0 ||
        (filters.provinceIds?.length ?? 0) > 0 ||
        (filters.districtIds?.length ?? 0) > 0 ||
        (filters.llgIds?.length ?? 0) > 0 ||
        (filters.sdpIds?.length ?? 0) > 0;
    if (!hasScope) {
      setScopeError("Please select at least one filter.");
      return;
    }
    setScopeError(null);

    if (selectedReport.kind === "a10") {
      setA10Page(1);
      setA10Run({
        templateId: remoteA10TemplateId,
        filters,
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
        filters,
        dateFrom: null,
        dateTo: null,
      });
    } else if (selectedReport.kind === "stock-detail") {
      setStockDetailPage(1);
      setStockDetailRun({
        templateId: remoteStockDetailTemplateId,
        filters,
        dateFrom: null,
        dateTo: null,
      });
    } else if (selectedReport.kind === "dispense") {
      setDispensePage(1);
      setDispenseRun({
        templateId: remoteDispenseTemplateId,
        filters,
        dateFrom: null,
        dateTo: null,
      });
    } else if (isReceiveKind(selectedReport.kind)) {
      setReceivePage(1);
      setReceiveRun({
        templateId: remoteReceiveTemplateId,
        filters,
        dateFrom: null,
        dateTo: null,
      });
    } else if (selectedReport.kind === "warehouse-detail-report") {
        setWarehouseDetailsPage(1);
        setWarehouseDetailsRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "user-status-report") {
        setUserStatusPage(1);
        setUserStatusRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "org-hierarchy-report") {
        setOrgHierarchyPage(1);
        setOrgHierarchyRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "purchase-return-report") {
        setpurchaseReturnPage(1);
        setpurchaseReturnRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "commodity-issue-detail") {
        setcommodityIssueDetailPage(1);
        setcommodityIssueDetailRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "commodity-receive-summary") {
        setcommodityReceiveSummaryPage(1);
        setcommodityReceiveSummaryRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "commodity-issue-summary") {
        setcommodityIssueSummaryPage(1);
        setcommodityIssueSummaryRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "stock-summary") {
        setstockSummaryPage(1);
        setstockSummaryRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "outbound-summary") {
        setOutboundSummaryPage(1);
        setOutboundSummaryRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "inbound-summary") {
        setInboundSummaryPage(1);
        setInboundSummaryRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "abc-inventory") {
        setAbcInventoryPage(1);
        setAbcInventoryRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "stock-card") {
        setStockCardPage(1);
        setStockCardRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "movement-per-sku") {
        setMovementPerSkuPage(1);
        setMovementPerSkuRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "quarterly-stock-out") {
        setQuarterlyStockOutPage(1);
        setQuarterlyStockOutRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "expired-drug-list") {
        setExpiredDrugListPage(1);
        setExpiredDrugListRun({
            templateId: remoteExpiredDrugListTemplateId,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "near-expiry-supplier") {
        setNearExpirySupplierPage(1);
        setNearExpirySupplierRun({
            templateId: remoteNearExpirySupplierTemplateId,
            filters: reportFilters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "allocation-list-detail") {
        setAllocationListDetailPage(1);
        setAllocationListDetailRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "stock-adjustment-detail") {
        setStockAdjustmentDetailPage(1);
        setStockAdjustmentDetailRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "stock-availability-consumption") {
        setStockAvailabilityPage(1);
        setStockAvailabilityRun({
            templateId: null,
            filters,
            dateFrom: null,
            dateTo: null,
        });
    } else if (selectedReport.kind === "funding-source-info") {
        setFundingSourceRun((n) => (n ?? 0) + 1);
    } else if (selectedReport.kind === "programme-info-report") {
        setProgrammeRun((n) => (n ?? 0) + 1);
    } else if (selectedReport.kind === "manufacturer-report") {
        setmanufacturerInfoRun((n) => (n ?? 0) + 1);
    } else if (selectedReport.kind === "vendor-info-report") {
        setvendorInfoRun((n) => (n ?? 0) + 1);
    }

      else {
      setNearExpiryPage(1);
      setNearExpiryRun({
        templateId: remoteNearExpiryTemplateId,
        filters,
        dateFrom: null,
        dateTo: null,
      });
    }
  }

  function selectReport(id: string) {
    rememberRecentReport(id);
    setSelectedId(id);
  }

  function openReportKind(kind: string) {
    const report = visibleReports.find((r) => r.kind === kind);
    if (!report) return;
    rememberRecentReport(report.id);
    setPendingOpen({ id: report.id, filters: {}, run: true });
  }

  async function handleCopyLink() {
    if (!selectedReport) return;
    const url = window.location.origin + reportLinkPath(selectedReport.kind, reportFilters, selectedReport.kind !== "ptr");
    const copied = await copyText(url);
    const templateNote =
      (activeTemplateId ?? 0) > 0 ? " Saved templates are not included, only the filters picked below." : "";
    setLinkMessage(copied ? `Link copied.${templateNote}` : `Copy this link: ${url}`);
    if (copied) setTimeout(() => setLinkMessage((m) => (m?.startsWith("Link copied") ? null : m)), 6000);
  }

  if (pendingOpen && user) {
    if (selectedId !== pendingOpen.id) {
      setSelectedId(pendingOpen.id);
    } else if (a10TemplateResetKey === selectedId) {
      setPendingOpen(null);
      setReportFilters(pendingOpen.filters);
      if (pendingOpen.run) generate(pendingOpen.filters);
    }
  }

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
          <ReportList
            reports={visibleReports}
            selectedId={selectedId}
            onSelect={selectReport}
            homeSelected={selectedId === HOME_ID}
            onHome={() => setSelectedId(HOME_ID)}
            hueFor={hueFor}
          />
        </aside>

        <section
          className="flex-1 rounded-2xl border p-6 flex flex-col gap-6 min-h-0 overflow-y-auto"
          style={{ backgroundColor: "var(--surface-1)", borderColor: "var(--border-hairline)" }}
        >
          {!selectedReport ? (
            user && (
              <DashboardHome
                user={user}
                reports={visibleReports}
                hueFor={hueFor}
                onOpenKind={openReportKind}
                onSelect={selectReport}
              />
            )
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
                  <button
                    type="button"
                    onClick={handleCopyLink}
                    title="Copy a link that opens this report with the filters picked below"
                    className="rounded-lg border px-2.5 py-1.5 text-xs font-semibold hover:opacity-90 transition-all"
                    style={{
                      borderColor: "var(--border-hairline)",
                      backgroundColor: "var(--surface-page)",
                      color: "var(--text-secondary)",
                    }}
                  >
                    Copy link
                  </button>
                  {linkMessage && (
                    <span className="text-[11px] max-w-[320px] break-all select-all" style={{ color: "var(--text-muted)" }}>
                      {linkMessage}
                    </span>
                  )}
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
                  {selectedReport.kind === "expired-drug-list" && (
                    <select
                      value={expiredDrugListTemplateName}
                      onChange={(e) => setExpiredDrugListTemplateName(e.target.value)}
                      className="rounded-lg border px-2.5 py-1.5 text-xs max-w-[280px]"
                      style={{
                        borderColor: "var(--border-hairline)",
                        backgroundColor: "var(--surface-page)",
                        color: "var(--text-primary)",
                      }}
                    >
                      {remoteExpiredDrugListTemplates.map((t) => (
                        <option key={t.id} value={t.name}>
                          {t.name}
                        </option>
                      ))}
                    </select>
                  )}
                  {selectedReport.kind === "near-expiry-supplier" && (
                    <select
                      value={nearExpirySupplierTemplateName}
                      onChange={(e) => setNearExpirySupplierTemplateName(e.target.value)}
                      className="rounded-lg border px-2.5 py-1.5 text-xs max-w-[280px]"
                      style={{
                        borderColor: "var(--border-hairline)",
                        backgroundColor: "var(--surface-page)",
                        color: "var(--text-primary)",
                      }}
                    >
                      {remoteNearExpirySupplierTemplates.map((t) => (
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
                    </>
                  )}
                  {(selectedReport.kind === "a10" ||
                    selectedReport.kind === "stock-status" ||
                    selectedReport.kind === "near-expiry" ||
                    selectedReport.kind === "stock-detail" ||
                    selectedReport.kind === "dispense" ||
                    selectedReport.kind === "expired-drug-list" ||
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
                                          selectedReport.kind === "dispense" || isReceiveKind(selectedReport.kind) || selectedReport.kind === "warehouse-detail-report" || selectedReport.kind === "user-status-report" || selectedReport.kind === "org-hierarchy-report" || selectedReport.kind === "funding-source-info" || selectedReport.kind === "programme-info-report" || selectedReport.kind === "manufacturer-report" || selectedReport.kind === "purchase-return-report" || selectedReport.kind === "vendor-info-report" || selectedReport.kind === "commodity-issue-detail" || selectedReport.kind === "commodity-receive-summary" || selectedReport.kind === "commodity-issue-summary" || selectedReport.kind === "stock-summary" || selectedReport.kind === "outbound-summary" || selectedReport.kind === "inbound-summary" || selectedReport.kind === "abc-inventory" || selectedReport.kind === "stock-card" || selectedReport.kind === "movement-per-sku" || selectedReport.kind === "quarterly-stock-out" ||
                                          selectedReport.kind === "expired-drug-list" ||
                                          selectedReport.kind === "near-expiry-supplier" ||
                                          selectedReport.kind === "allocation-list-detail" ||
                                          selectedReport.kind === "stock-adjustment-detail" ||
                                          selectedReport.kind === "stock-availability-consumption"
                  ) && (
                    <button
                      onClick={() => generate(reportFilters)}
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
                    showReason={selectedReport.kind === "stock-adjustment-detail"}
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

              {/* Annex 10 shows its own header fields (region, period covered, ...) inside Annex10Report. */}
              {selectedReport.kind !== "a10" && (
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
                  {[
                    { label: "Facility", value: selectedReport.facility },
                    { label: "Reporting Period", value: selectedReport.period },
                    { label: "Submitted By", value: selectedReport.submittedBy },
                    { label: "Submitted On", value: selectedReport.submittedOn },
                  ].map((field) => (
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
              )}

              {selectedReport.kind === "a10" ? (
                <Annex10Report
                  run={a10Run}
                  page={a10Page}
                  onPageChange={setA10Page}
                  template={activeA10Template ?? selectedReport.templates[0]}
                  annexLabel={selectedReport.annexLabel}
                  submittedBy={selectedReport.submittedBy}
                  submittedOn={selectedReport.submittedOn}
                />
              ) : selectedReport.kind === "stock-status" ? (
                <CurrentStockStatusReport
                  run={stockStatusRun}
                  page={stockStatusPage}
                  onPageChange={setStockStatusPage}
                />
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
              ) : selectedReport.kind === "commodity-issue-detail" ? (
                
                        <CommodityIssueReport
                          run={commodityIssueDetailRun}
                          page={commodityIssueDetailPage}
                          onPageChange={setcommodityIssueDetailPage}
                     />
              ) : selectedReport.kind === "commodity-receive-summary" ? (
              
                      <CommodityReceiveSummaryReport
                        run={commodityReceiveSummaryRun}
                        page={commodityReceiveSummaryPage}
                        onPageChange={setcommodityReceiveSummaryPage}
                     />
              ) : selectedReport.kind === "commodity-issue-summary" ? (
              
                     <CommodityIssueSummaryReport
                       run={commodityIssueSummaryRun}
                       page={commodityIssueSummaryPage}
                       onPageChange={setcommodityIssueSummaryPage}
                    />
              ) : selectedReport.kind === "stock-summary" ? (
              
                     <StockSummaryReport
                       run={stockSummaryRun}
                       page={stockSummaryPage}
                       onPageChange={setstockSummaryPage}
                    />
              ) : selectedReport.kind === "outbound-summary" ? (
                     <OutboundSummaryReport
                       run={outboundSummaryRun}
                       page={outboundSummaryPage}
                       onPageChange={setOutboundSummaryPage}
                    />
              ) : selectedReport.kind === "inbound-summary" ? (
                     <InboundSummaryReport
                       run={inboundSummaryRun}
                       page={inboundSummaryPage}
                       onPageChange={setInboundSummaryPage}
                    />
              ) : selectedReport.kind === "abc-inventory" ? (
                     <AbcInventoryReport
                       run={abcInventoryRun}
                       page={abcInventoryPage}
                       onPageChange={setAbcInventoryPage}
                    />
              ) : selectedReport.kind === "stock-card" ? (
                     <StockCardReport
                       run={stockCardRun}
                       page={stockCardPage}
                       onPageChange={setStockCardPage}
                    />
              ) : selectedReport.kind === "movement-per-sku" ? (
                     <MovementPerSkuReport
                       run={movementPerSkuRun}
                       page={movementPerSkuPage}
                       onPageChange={setMovementPerSkuPage}
                    />
              ) : selectedReport.kind === "quarterly-stock-out" ? (
                     <QuarterlyStockOutReport
                       run={quarterlyStockOutRun}
                       page={quarterlyStockOutPage}
                       onPageChange={setQuarterlyStockOutPage}
                    />
              ) : selectedReport.kind === "expired-drug-list" ? (
                     <ExpiredDrugListReport
                       run={expiredDrugListRun}
                       page={expiredDrugListPage}
                       onPageChange={setExpiredDrugListPage}
                    />
              ) : selectedReport.kind === "near-expiry-supplier" ? (
                     <NearExpirySupplierReport
                       run={nearExpirySupplierRun}
                       page={nearExpirySupplierPage}
                       onPageChange={setNearExpirySupplierPage}
                    />
              ) : selectedReport.kind === "allocation-list-detail" ? (
                     <AllocationListDetailReport
                       run={allocationListDetailRun}
                       page={allocationListDetailPage}
                       onPageChange={setAllocationListDetailPage}
                    />
              ) : selectedReport.kind === "stock-adjustment-detail" ? (
                    <StockAdjustmentDetailReport
                      run={stockAdjustmentDetailRun}
                      page={stockAdjustmentDetailPage}
                      onPageChange={setStockAdjustmentDetailPage}
                   />
              ) : selectedReport.kind === "stock-availability-consumption" ? (
                     <StockAvailabilityConsumptionReport
                       run={stockAvailabilityRun}
                       page={stockAvailabilityPage}
                       onPageChange={setStockAvailabilityPage}
                    />
              ) : (

                <PropertyTransferReport />
              )}
            </div>
          )}

        </section>
      </main>
    </div>
  );
}
