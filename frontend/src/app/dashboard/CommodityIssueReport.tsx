import { Fragment, useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchCommodityIssueReportData,
    type CommodityIssueData,
    type CommodityIssueLine,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";
import { downloadCommodityIssuePdf, slashDate } from "./commodityIssuePdf";


const PDF_MAX_ROWS = 5000;


const COLUMNS: Array<{ key: keyof CommodityIssueLine; label: string; kind?: "money" | "qty" | "date" }> = [
    { key: "issueNo", label: "Issue No." },
    { key: "unit", label: "Unit" },
    { key: "issuedDate", label: "Issued Date", kind: "date" },
    { key: "unitCost", label: "Unit Cost", kind: "money" },
    { key: "qty", label: "Issued Quantity", kind: "qty" },
    { key: "totalAmount", label: "Total Amount", kind: "money" },
    { key: "batchNo", label: "Batch Number" },
    { key: "expiryDate", label: "Expiry Date", kind: "date" },
    { key: "vvmStage", label: "VVM Stage" },
    { key: "hfType", label: "HF Type" },
    { key: "hfName", label: "HF Name" },
    { key: "warehouseName", label: "Issuing Warehouse" },
];

function cell(line: CommodityIssueLine, col: (typeof COLUMNS)[number]): string {
    const v = line[col.key];
    if (v === null || v === undefined) return "";
    if (col.kind === "date") return slashDate(String(v));
    if (col.kind === "money" && typeof v === "number")
        return v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    if (col.kind === "qty" && typeof v === "number") return v.toLocaleString(undefined, { maximumFractionDigits: 2 });
    return String(v);
}

export function CommodityIssueReport({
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
        { key: string; data: CommodityIssueData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchCommodityIssueReportData(run.templateId, run.filters, page)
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
                "pick a shorter period or fewer warehouses."
            );
            return;
        }
        setPrinting(true);
        try {
            const all = await fetchCommodityIssueReportData(run.templateId, run.filters, 1, PDF_MAX_ROWS);
            if (mode === "csv" || mode === "xlsx") {
                downloadReportCsv<CommodityIssueLine>({
                    format: mode,
                    fileName: "commodity-issue-detail",
                    rows: all.items,
                    columns: COLUMNS.map((c) => ({ label: c.label, value: (r: CommodityIssueLine) => cell(r, c) })),
                });
                return;
            }
            await downloadCommodityIssuePdf({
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

    // Group header rows (product group, then "[code] description") wherever they change, like the print.
    //let lastGroup: string | null | undefined;
    //let lastProduct: string | null | undefined;

    const groupKeyOf = (line: (typeof rows)[number]) => `${line.warehouseName}|${line.productGroup}`;
    const productKeyOf = (line: (typeof rows)[number]) => `${line.warehouseName}|${line.productCode}|${line.productDesc}`;
    const headers = rows.map((line, i) => {
            const prev = i > 0 ? rows[i - 1] : null;
            const showGroup = prev === null || groupKeyOf(prev) !== groupKeyOf(line);
            const showProduct = showGroup || prev === null || productKeyOf(prev) !== productKeyOf(line);
            return { showGroup, showProduct };
        });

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
                                S.N.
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
                                                    : "No commodity issues for this scope and period."}
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.map((line, i) => {
                            const { showGroup, showProduct } = headers[i];
                            return (
                                <Fragment key={`${line.issueNo}-${i}`}>
                                    {showGroup && (
                                        <tr>
                                            <td
                                                colSpan={COLUMNS.length + 1}
                                                className="px-3 py-1.5 font-semibold"
                                                style={{ color: "var(--text-primary)", backgroundColor: "var(--hue-violet-soft)" }}
                                            >
                                                {line.productGroup ?? "—"}
                                            </td>
                                        </tr>
                                    )}
                                    {showProduct && (
                                        <tr>
                                            <td colSpan={COLUMNS.length + 1} className="px-3 py-1.5" style={{ color: "var(--text-primary)" }}>
                                                [{line.productCode}] {line.productDesc}
                                            </td>
                                        </tr>
                                    )}
                                    <tr className="striped">
                                        <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                            {firstRowNumber + i}
                                        </td>
                                        {COLUMNS.map((col) => (
                                            <td
                                                key={col.key}
                                                className="px-3 py-2 whitespace-nowrap"
                                                style={{
                                                    color: col.key === "issueNo" ? "var(--text-primary)" : "var(--text-secondary)",
                                                    textAlign: col.kind === "money" || col.kind === "qty" ? "right" : "left",
                                                }}
                                            >
                                                {cell(line, col)}
                                            </td>
                                        ))}
                                    </tr>
                                </Fragment>
                            );
                        })}
                    </tbody>
                </table>

                <ReportPager pagination={pagination} loading={loading} onPageChange={onPageChange} />
            </div>
        </>
    );
}
