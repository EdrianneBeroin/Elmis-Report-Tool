import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchInboundSummaryReportData,
    type InboundSummaryData,
    type InboundSummaryLine,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";
import { downloadInboundSummaryPdf, money, slashDate } from "./inboundSummaryPdf";


const PDF_MAX_ROWS = 5000;


const COLUMNS: Array<{ key: keyof InboundSummaryLine; label: string; kind?: "date" | "money" | "qty" }> = [
    { key: "createdUser", label: "End-User" },
    { key: "referenceDocNo", label: "Procurement / Donation Control No." },
    { key: "supplierName", label: "Source / Supplier" },
    { key: "receiveDate", label: "Date Delivered", kind: "date" },
    { key: "productCode", label: "SKU" },
    { key: "productDesc", label: "Item Description" },
    { key: "expiryDate", label: "Exp Date", kind: "date" },
    { key: "quantity", label: "Quantity", kind: "qty" },
    { key: "uom", label: "Unit of Measure" },
    { key: "unitCost", label: "Unit Cost", kind: "money" },
    { key: "totalCost", label: "Total Cost", kind: "money" },
    { key: "packQty", label: "Qty per Carton", kind: "money" },
    { key: "height", label: "Height (cm)", kind: "money" },
    { key: "width", label: "Width (cm)", kind: "money" },
    { key: "length", label: "Length (cm)", kind: "money" },
    { key: "grossWeight", label: "Wt in kg", kind: "money" },
    { key: "cartons", label: "Total No. of CTNS", kind: "money" },
    { key: "cbm", label: "CBM", kind: "money" },
    { key: "receiveNo", label: "Commodity Received No." },
    { key: "batchNo", label: "Batch No" },
    { key: "programmeName", label: "Programme" },
    { key: "qcStatus", label: "QC Status" },
];

function cell(line: InboundSummaryLine, col: (typeof COLUMNS)[number]): string {
    const v = line[col.key];
    if (v === null || v === undefined) return "";
    if (col.kind === "date") return slashDate(String(v));
    if (col.kind === "money") return money(v as number);
    if (col.kind === "qty") return (v as number).toLocaleString("en-US", { maximumFractionDigits: 2 });
    return String(v);
}

export function InboundSummaryReport({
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
        { key: string; data: InboundSummaryData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchInboundSummaryReportData(run.templateId, run.filters, page)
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
    const data = settled ? (loaded?.data ?? null) : null;
    const pagination = data?.pagination ?? null;
    const rows = data?.items ?? [];
    const firstRowNumber = pagination ? (pagination.page - 1) * pagination.perPage + 1 : 1;
    const error = settled ? (loaded?.error ?? null) : null;

    
    const [printing, setPrinting] = useState(false);
    const [pdfMessage, setPdfMessage] = useState<string | null>(null);
    async function exportPdf(mode: "save" | "print" | ExportFormat = "save") {
        if (!run) return;
        setPdfMessage(null);
        if (pagination && pagination.total > PDF_MAX_ROWS) {
            setPdfMessage(
                `This scope has ${pagination.total.toLocaleString()} rows. An export holds up to ${PDF_MAX_ROWS.toLocaleString()}: ` +
                "pick a shorter period or fewer offices."
            );
            return;
        }
        setPrinting(true);
        try {
            const all = await fetchInboundSummaryReportData(run.templateId, run.filters, 1, PDF_MAX_ROWS);
            if (mode === "csv" || mode === "xlsx") {
                downloadReportCsv<InboundSummaryLine>({
                    format: mode,
                    fileName: "inbound-summary",
                    rows: all.items,
                    columns: COLUMNS.map((c) => ({ label: c.label, value: (r: InboundSummaryLine) => cell(r, c) })),
                });
                return;
            }
            await downloadInboundSummaryPdf({
                rows: all.items,
                fromDate: all.period?.fromDate ?? null,
                toDate: all.period?.toDate ?? null,
                mode,
            });
        } catch (err) {
            setPdfMessage(describeApiError(err));
        } finally {
            setPrinting(false);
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
                <div className="print:hidden flex items-center justify-end gap-2 pb-2">
                    {pdfMessage && (
                        <span className="text-xs" style={{ color: "var(--text-muted)" }}>
                            {pdfMessage}
                        </span>
                    )}
                    <button
                        type="button"
                        onClick={() => exportPdf()}
                        disabled={printing}
                        className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        {printing ? "Preparing…" : "Download PDF"}
                    </button>
                    <button
                        type="button"
                        onClick={() => exportPdf("csv")}
                        disabled={printing}
                        className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Download CSV
                    </button>
                    <button
                        type="button"
                        onClick={() => exportPdf("xlsx")}
                        disabled={printing}
                        className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Download Excel
                    </button>
                    <button
                        type="button"
                        onClick={() => exportPdf("print")}
                        disabled={printing}
                        className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Print
                    </button>
                </div>
            )}
            <div className="overflow-x-auto rounded-xl border" style={{ borderColor: "var(--border-hairline)" }}>
                {data?.extractedOn && (
                    <div className="px-3 pt-2.5 text-[11px]" style={{ color: "var(--text-muted)" }}>
                        Report Extracted Date: {slashDate(data.extractedOn)}
                        {data.period && ` · From ${slashDate(data.period.fromDate)} to ${slashDate(data.period.toDate)}`}
                    </div>
                )}

                <table className="w-full text-xs rows-violet">
                    <thead>
                        <tr style={{ backgroundColor: "var(--hue-violet-soft)" }}>
                            <th className="text-left font-semibold px-3 py-2 whitespace-nowrap" style={{ color: "var(--hue-violet)" }}>
                                S.N
                            </th>
                            {COLUMNS.map((col) => (
                                <th
                                    key={col.key}
                                    className="text-left font-semibold px-3 py-2 whitespace-nowrap"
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
                                    <div className="sticky left-0 px-3 py-6" style={{ color: "var(--text-muted)", maxWidth: "100vw" }}>
                                        {loading
                                            ? "Loading…"
                                            : error
                                                ? error
                                                : run === null
                                                    ? "Choose a scope above, then press Generate."
                                                    : "No receipts for this scope and period."}
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.map((line, i) => (
                            <tr key={`${line.receiveNo}-${i}`} className="striped">
                                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                    {firstRowNumber + i}
                                </td>
                                {COLUMNS.map((col) => (
                                    <td
                                        key={col.key}
                                        className="px-3 py-2 whitespace-nowrap"
                                        style={{
                                            color: col.key === "receiveNo" ? "var(--text-primary)" : "var(--text-secondary)",
                                            textAlign: col.kind === "money" || col.kind === "qty" ? "right" : "left",
                                        }}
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
