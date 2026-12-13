"use client";
import { DOH_SEAL_SRC } from "@/lib/assets";

import { useEffect, useMemo, useState } from "react";
import {
  describeApiError,
  fetchPtrDocuments,
  fetchPtrReport,
  type PtrDocument,
  type PtrLine,
  type PtrReport,
  type PtrSignatory,
} from "@/lib/api";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";

// Columns shared by the Download PDF and the Download CSV, so both carry the same values.
const PTR_COLUMNS: Array<{ label: string; value: (l: PtrLine) => string; numeric?: boolean }> = [
  { label: "No.", value: (l) => String(l.lineNo) },
  { label: "Source Document No.", value: (l) => String(l.sourceDocumentNo ?? "") },
  { label: "Programme", value: (l) => String(l.programme ?? "") },
  { label: "Product Code", value: (l) => String(l.productCode ?? "") },
  { label: "Product Description", value: (l) => String(l.productDesc ?? "") },
  { label: "Batch No", value: (l) => String(l.batchNo ?? "") },
  { label: "Expiry Date", value: (l) => String(l.expiryDate ?? "") },
  { label: "Qty", value: (l) => l.qty.toLocaleString(), numeric: true },
  { label: "UOM", value: (l) => String(l.uom ?? "") },
  { label: "Unit Price", value: (l) => l.unitPrice.toLocaleString(undefined, { minimumFractionDigits: 2 }), numeric: true },
  { label: "Amount", value: (l) => l.amount.toLocaleString(undefined, { minimumFractionDigits: 2 }), numeric: true },
];

// The CSV holds just the line items (it already has its own "No." column, so no extra SN).
function exportPtrCsv(report: PtrReport, format: ExportFormat = "csv") {
  downloadReportCsv<PtrLine>({
    format,
    fileName: `property-transfer_${report.header.ptrNo ?? "ptr"}`,
    rows: report.lines,
    columns: PTR_COLUMNS.map(({ label, value }) => ({ label, value })),
    includeSerial: false,
  });
}

function exportPtrPdf(report: PtrReport, total: number, mode: "save" | "print" = "save") {
  const { header, lines } = report;
  return downloadReportPdf<PtrLine>({
    title: "Property Transfer Report",
    fileName: "property-transfer",
    mode,
    fontSize: 6,
    columns: PTR_COLUMNS,
    groups: [
      {
        headerFields: [
          { label: "PTR No.", value: String(header.ptrNo ?? "") },
          { label: "Commodity Issue No.", value: String(header.commodityIssueNo ?? "") },
          { label: "Date Prepared", value: String(header.datePrepared ?? "") },
          { label: "From", value: String(header.from ?? "") },
          { label: "To", value: String(header.to ?? "") },
          { label: "Total Amount", value: total.toLocaleString(undefined, { minimumFractionDigits: 2 }) },
        ],
        rows: lines,
      },
    ],
  });
}

export function PropertyTransferReport() {
  const [documents, setDocuments] = useState<PtrDocument[]>([]);
  const [search, setSearch] = useState("");
  const [selected, setSelected] = useState<PtrDocument | null>(null);

  const [loaded, setLoaded] = useState<
    { docId: string; data: PtrReport | null; error: string | null } | null
  >(null);
  const [loadingDocs, setLoadingDocs] = useState(false);
  const [docsError, setDocsError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    const timer = setTimeout(() => {
      setLoadingDocs(true);
      fetchPtrDocuments(search)
        .then((rows) => {
          if (cancelled) return;
          setDocuments(rows);
          setDocsError(null);
          setLoadingDocs(false);
        })
        .catch((err) => {
          if (cancelled) return;
          setDocuments([]);
          setDocsError(describeApiError(err));
          setLoadingDocs(false);
        });
    }, 250);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [search]);

  useEffect(() => {
    if (!selected) return;
    const docId = selected.docId;
    let cancelled = false;
    fetchPtrReport(docId)
      .then((data) => {
        if (cancelled) return;
        setLoaded({ docId, data, error: null });
      })
      .catch((err) => {
        if (cancelled) return;
        setLoaded({ docId, data: null, error: describeApiError(err) });
      });
    return () => {
      cancelled = true;
    };
  }, [selected]);

  const settled = selected !== null && loaded?.docId === selected.docId;
  const loadingReport = selected !== null && !settled;
  const report = settled ? (loaded?.data ?? null) : null;
  const failed = settled && loaded?.data == null;

  const total = useMemo(
    () => (report?.lines ?? []).reduce((sum, l) => sum + l.amount, 0),
    [report]
  );

  return (
    <div className="flex flex-col gap-4">
      <div className="print:hidden flex flex-wrap items-end gap-3">
        <label className="flex flex-col gap-1">
          <span className="text-[10px]" style={{ color: "var(--text-muted)" }}>
            Commodity Issue
          </span>
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search by document no…"
            className="rounded-lg border px-2.5 py-1.5 text-xs min-w-[240px]"
            style={{
              borderColor: "var(--border-hairline)",
              backgroundColor: "var(--surface-page)",
              color: "var(--text-primary)",
            }}
          />
        </label>
        <select
          value={selected?.docId ?? ""}
          onChange={(e) =>
            setSelected(documents.find((d) => d.docId === e.target.value) ?? null)
          }
          className="rounded-lg border px-2.5 py-1.5 text-xs min-w-[260px]"
          style={{
            borderColor: "var(--border-hairline)",
            backgroundColor: "var(--surface-page)",
            color: "var(--text-primary)",
          }}
        >
          <option value="">
            {loadingDocs ? "Loading…" : `Select a document (${documents.length})`}
          </option>
          {documents.map((d) => (
            <option key={d.docId} value={d.docId}>
              {d.docNo}
              {d.docDate ? ` · ${d.docDate}` : ""}
            </option>
          ))}
        </select>
        {report && (
          <button
            onClick={() => window.print()}
            title="Prints the Annex 21 form sheet"
            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={{
              borderColor: "var(--series-1)",
              color: "var(--series-1)",
              backgroundColor: "var(--hue-teal-soft)",
            }}
          >
            Print Form
          </button>
        )}
        {loadingReport && (
          <span className="text-[11px] pb-2" style={{ color: "var(--text-muted)" }}>
            Loading report…
          </span>
        )}
      </div>

      {!selected && !loadingReport && (
        <p className="text-sm" style={{ color: "var(--text-muted)" }}>
          Select a commodity issue to view its Property Transfer Report.
        </p>
      )}

      {docsError && (
        <p className="text-sm" style={{ color: "var(--status-critical)" }}>
          {docsError}
        </p>
      )}

      {failed && (
        <p className="text-sm" style={{ color: "var(--status-critical)" }}>
          {loaded?.error ?? "Could not load the Property Transfer Report for this document."}
        </p>
      )}

      {report && (
        <div className="print:hidden flex justify-end">
          <button
            type="button"
            onClick={() => exportPtrPdf(report, total)}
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
            onClick={() => exportPtrCsv(report)}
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
            onClick={() => exportPtrCsv(report, "xlsx")}
            className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
            style={{
              borderColor: "var(--series-1)",
              color: "var(--series-1)",
              backgroundColor: "var(--hue-teal-soft)",
            }}
          >
            Download Excel
          </button>
        </div>
      )}
      {report && <PtrSheet report={report} total={total} />}
    </div>
  );
}

function longDate(iso: string | null): string {
  if (!iso) return "";
  const [y, m, d] = iso.split("-").map(Number);
  return new Date(y, m - 1, d).toLocaleDateString("en-US", {
    year: "numeric",
    month: "long",
    day: "numeric",
  });
}

function amount(value: number): string {
  return value.toLocaleString(undefined, {
    minimumFractionDigits: 6,
    maximumFractionDigits: 6,
  });
}

function PtrSheet({ report, total }: { report: PtrReport; total: number }) {
  const { header, lines, signatories } = report;

  return (
    <div
      className="rounded-xl border p-6 text-[11px] overflow-x-auto"
      style={{
        borderColor: "var(--border-hairline)",
        backgroundColor: "#ffffff",
        color: "#111111",
      }}
    >
      <div className="min-w-[900px]">
        <div className="flex items-start justify-between gap-4">
          <div className="leading-snug">
            <div>Commodity Issue No: {header.commodityIssueNo}</div>
            <div>PTR No.: {header.ptrNo}</div>
          </div>
          <div className="border px-6 py-1 italic text-[10px]" style={{ borderColor: "#111111" }}>
            Annex 21
          </div>
        </div>

        <div className="flex flex-col items-center mt-2">

          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={DOH_SEAL_SRC} alt="Department of Health seal" width={56} height={56} />
          <h3 className="font-bold mt-3 tracking-wide">PROPERTY TRANSFER REPORT</h3>
        </div>

        <div className="flex items-start justify-between gap-6 mt-3 leading-snug">
          <div>
            <div>
              <span className="font-bold">From :</span> {header.from}
            </div>
            <div>
              <span className="font-bold">To:</span> {header.to}
            </div>
            <div>
              <span className="font-bold">Transfer Type:</span> {header.transferType}
            </div>
          </div>
          <div>
            <span className="font-bold">Date Prepared:</span> {longDate(header.datePrepared)}
          </div>
        </div>

        <table className="w-full mt-3 border-collapse" style={{ fontSize: "9px" }}>
          <thead>
            <tr>
              <th className="border px-1 py-1 font-bold" style={{ borderColor: "#111111" }} colSpan={12}>
                Issuing Facility&apos;s Action
              </th>
              <th className="border px-1 py-1 font-bold" style={{ borderColor: "#111111" }} colSpan={2}>
                Receiving Facility&apos;s Action
              </th>
            </tr>
            <tr>
              {[
                "No",
                "PO No/Contract No/ Source Document No",
                "Program / End-User",
                "Complete Item Description",
                "Batch No",
                "Date Acquired",
                "Expiry Date",
                "Rack Code",
                "Qty",
                "UOM",
                "Unit Price",
                "Amount",
                "Qty Received",
                "Remarks and/or Reason for rejection (if applicable)",
              ].map((col) => (
                <th
                  key={col}
                  className="border px-1 py-1 font-normal align-middle"
                  style={{ borderColor: "#111111" }}
                >
                  {col}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {lines.map((line: PtrLine) => (
              <tr key={line.lineNo}>
                <td className="border px-1 py-1 text-center" style={{ borderColor: "#111111" }}>
                  {line.lineNo}
                </td>
                <td className="border px-1 py-1" style={{ borderColor: "#111111" }}>
                  {line.sourceDocumentNo}
                </td>
                <td className="border px-1 py-1" style={{ borderColor: "#111111" }}>
                  {line.programme}
                </td>
                <td className="border px-1 py-1 min-w-[150px]" style={{ borderColor: "#111111" }}>
                  {line.productCode ? `[${line.productCode}] ` : ""}
                  {line.productDesc}
                </td>
                <td className="border px-1 py-1" style={{ borderColor: "#111111" }}>
                  {line.batchNo}
                </td>
                <td className="border px-1 py-1 whitespace-nowrap" style={{ borderColor: "#111111" }}>
                  {longDate(line.dateAcquired)}
                </td>
                <td className="border px-1 py-1 whitespace-nowrap" style={{ borderColor: "#111111" }}>
                  {longDate(line.expiryDate)}
                </td>
                <td className="border px-1 py-1" style={{ borderColor: "#111111" }}>
                  {line.rackCode}
                </td>
                <td className="border px-1 py-1 text-right" style={{ borderColor: "#111111" }}>
                  {line.qty.toLocaleString()}
                </td>
                <td className="border px-1 py-1" style={{ borderColor: "#111111" }}>
                  {line.uom}
                </td>
                <td className="border px-1 py-1 text-right" style={{ borderColor: "#111111" }}>
                  {amount(line.unitPrice)}
                </td>
                <td className="border px-1 py-1 text-right" style={{ borderColor: "#111111" }}>
                  {amount(line.amount)}
                </td>
                <td className="border px-1 py-1 text-right" style={{ borderColor: "#111111" }}>
                  {line.qtyReceived ? line.qtyReceived.toLocaleString() : ""}
                </td>
                <td className="border px-1 py-1" style={{ borderColor: "#111111" }} />
              </tr>
            ))}
            <tr>
              <td className="border px-1 py-1 text-right font-bold" style={{ borderColor: "#111111" }} colSpan={11}>
                TOTAL
              </td>
              <td className="border px-1 py-1 text-right font-bold" style={{ borderColor: "#111111" }}>
                {amount(total)}
              </td>
              <td className="border px-1 py-1" style={{ borderColor: "#111111" }} />
              <td className="border px-1 py-1" style={{ borderColor: "#111111" }} />
            </tr>
          </tbody>
        </table>

        <div className="border border-t-0 px-1 py-1" style={{ borderColor: "#111111", fontSize: "9px" }}>
          <div className="font-bold">Reason for Transfer:</div>
          <div className="mt-1">{header.reasonForTransfer}</div>
        </div>

        <p className="text-center italic font-bold mt-3" style={{ fontSize: "9px" }}>
          GOODS ARE CHECKED, DELIVERED AND ACCEPTED IN GOOD CONDITION EXCEPT ITEMS SPECIFIED IN
          THE ABOVE REMARKS (if any)
        </p>


        <div className="grid grid-cols-2 md:grid-cols-4 gap-6 mt-8 break-before-page">
          <SignatureBlock title="APPROVED BY:" signatory={signatories.approved} />
          <SignatureBlock title="RELEASED/ISSUED BY:" signatory={signatories.releasedIssued} />
          <SignatureBlock title="DELIVERED BY:" signatory={signatories.delivered} />
          <SignatureBlock title="RECEIVED/ACKNOWLEDGED BY:" signatory={signatories.received} />
        </div>

        <div className="mt-8" style={{ fontSize: "8px" }}>
          <div className="font-bold">Note:</div>
          <ul className="list-disc pl-5 mt-1 space-y-0.5">
            <li>
              GOVERNMENT PROPERTY NOT FOR SALE PLEASE RECORD IN YOUR BOOK OF ACCOUNTS AS PER
              CHAPTER 5 SECTION 21 OF GOVERNMENT ACCOUNTING MANUAL, VOLUME 1 AND PARAGRAPH 7 OF
              THE PHILIPPINE PUBLIC SECTOR ACCOUNTING STANDARDS.
            </li>
            <li>
              FOR ANY INQUIRY, PLEASE CONTACT SUPPLY CHAIN MANAGEMENT OFFICE AT (02)8657-7800
              LOCAL 2225
            </li>
          </ul>
        </div>
      </div>
    </div>
  );
}

function SignatureBlock({ title, signatory }: { title: string; signatory: PtrSignatory }) {
  const rule = (
    <span className="inline-block border-b w-full align-bottom" style={{ borderColor: "#111111", minHeight: "1em" }} />
  );

  return (
    <div style={{ fontSize: "9px" }}>
      <div className="font-bold italic mb-2">{title}</div>
      <div className="flex gap-1 mb-1.5">
        <span>Name:</span>
        {signatory.name ? <span className="underline">{signatory.name}</span> : rule}
      </div>
      <div className="flex gap-1 mb-1.5">
        <span>Position:</span>
        {signatory.designation ? <span className="underline">{signatory.designation}</span> : rule}
      </div>
      <div className="flex gap-1 mb-1.5">
        <span>Signature:</span>
        {rule}
      </div>
      <div className="flex gap-1">
        <span>Date:</span>
        {rule}
      </div>
    </div>
  );
}
