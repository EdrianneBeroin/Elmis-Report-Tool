
import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchPurchaseReturnReportData,
    type PurchaseReturnData,
    type PurchaseReturnLine,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";


const COLUMNS: Array<{ key: keyof PurchaseReturnLine; label: string; numeric?: boolean; date?: boolean }> = [
    { key: "returnNo", label: "Return No" },
    { key: "returnDate", label: "Return Date", date: true },
    { key: "vendorName", label: "Vendor" },
    { key: "programme", label: "Programme" },
    { key: "warehouseName", label: "Warehouse" },
    { key: "productCode", label: "Product Code" },
    { key: "productDesc", label: "Product" },
    { key: "uom", label: "UOM" },
    { key: "batchNo", label: "Batch No" },
    { key: "qty", label: "Qty", numeric: true },
    { key: "unitPrice", label: "Unit Price", numeric: true },
    { key: "totalCost", label: "Total Cost", numeric: true },
    { key: "returnReason", label: "Return Reason" },
    { key: "description", label: "Description" },
    { key: "referenceNo", label: "Reference No" },
    { key: "tranStatus", label: "Status" },
    { key: "office", label: "Office" },
];

function cell(line: PurchaseReturnLine, col: (typeof COLUMNS)[number]): string {
    const v = line[col.key];
    if (v === null || v === undefined) return "";
    if (col.date) return shortDate(String(v));
    if (col.numeric && typeof v === "number")
        return v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return String(v);
}

function shortDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.split("-");
    return `${m}/${d}/${y}`;
}

export function PurchaseReturnReport({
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
        { key: string; data: PurchaseReturnData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchPurchaseReturnReportData(run.filters, page)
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

  
    const [printing, setPrinting] = useState(false);
    async function exportPdf(mode: "save" | "print" = "save") {
        if (!run) return;
        setPrinting(true);
        try {
            const all = await fetchPurchaseReturnReportData(run.filters, 1, 5000);
            const period = all.period ? `${shortDate(all.period.fromDate)} to ${shortDate(all.period.toDate)}` : "";
            await downloadReportPdf<PurchaseReturnLine>({
                title: "Purchase Return Order Details",
                subtitle: period ? `Period: ${period}` : undefined,
                fileName: "purchase-return",
                groups: [{ headerFields: [], rows: all.items }],
                columns: COLUMNS.map((c) => ({ label: c.label, numeric: c.numeric, value: (r) => cell(r, c) })),
                orientation: "landscape",
                fontSize: 5.5,
                mode,
            });
        } finally {
            setPrinting(false);
        }
    }


    async function exportCsv(format: ExportFormat = "csv") {
        if (!run) return;
        setPrinting(true);
        try {
            const all = await fetchPurchaseReturnReportData(run.filters, 1, 5000);
            downloadReportCsv<PurchaseReturnLine>({
                format,
                fileName: "purchase-return",
                rows: all.items,
                columns: COLUMNS.map((c) => ({ label: c.label, value: (r: PurchaseReturnLine) => cell(r, c) })),
            });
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
                <div className="print:hidden flex justify-end pb-2">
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
                        onClick={() => exportCsv()}
                        disabled={printing}
                        className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Download CSV
                    </button>
                    <button
                        type="button"
                        onClick={() => exportCsv("xlsx")}
                        disabled={printing}
                        className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Download Excel
                    </button>
                    <button
                        type="button"
                        onClick={() => exportPdf("print")}
                        disabled={printing}
                        className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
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

                <table className="w-full text-xs rows-violet">
                    <thead>
                        <tr style={{ backgroundColor: "var(--hue-violet-soft)" }}>
                            <th className="text-left font-semibold px-3 py-2 whitespace-nowrap" style={{ color: "var(--hue-violet)" }}>
                                SN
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
                                                    : "No purchase returns for this scope and period."}
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.map((line, i) => (
                            <tr className="striped" key={`${line.returnNo}-${i}`}>
                                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                    {firstRowNumber + i}
                                </td>
                                {COLUMNS.map((col) => (
                                    <td
                                        key={col.key}
                                        className="px-3 py-2 whitespace-nowrap"
                                        style={{
                                            color: col.key === "returnNo" ? "var(--text-primary)" : "var(--text-secondary)",
                                            textAlign: col.numeric ? "right" : "left",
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
