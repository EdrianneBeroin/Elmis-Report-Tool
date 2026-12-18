import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchStockAdjustmentDetailReportData,
    type StockAdjustmentDetailData,
    type StockAdjustmentDetailLine,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";
import { LoadingOverlay, Spinner } from "./LoadingOverlay";
import { downloadStockAdjustmentDetailPdf, money, qty, slashDate } from "./stockAdjustmentDetailPdf";

const PDF_MAX_ROWS = 5000;

const HEADS = ["Adjustment No", "Adjustment Date", "Posted Date", "Warehouse", "Office", "Product Code", "Product Description",
    "Product Group", "UOM", "Batch No", "Expiry Date", "VVM Stage", "Type", "Reason", "Line Qty", "Batch Qty", "Unit Price",
    "Manufacturer", "Programme Code", "Programme Name", "Source Document No", "Stock Book Page", "Remark"];
const RIGHT = [14, 15, 16, 21];

function toCells(r: StockAdjustmentDetailLine): string[] {
    return [r.adjustmentNo ?? "", slashDate(r.adjustmentDate), slashDate(r.postedDate), r.warehouse ?? "", r.office ?? "",
    r.productCode ?? "", r.productDesc ?? "", r.productGroup ?? "", r.uom ?? "", r.batchNo ?? "", slashDate(r.expiryDate),
    r.vvmStage ?? "", r.adjustmentType ?? "", r.adjustmentReason ?? "", qty(r.lineQty), qty(r.batchQty), money(r.unitPrice),
    r.manufacturer ?? "", r.programmeCode ?? "", r.programmeName ?? "", r.sourceDocumentNo ?? "", r.stockBookPageNo ?? "",
    r.remark ?? ""];
}

export function StockAdjustmentDetailReport({
    run,
    page,
    onPageChange,
}: {
    run: { filters: ReportFilters } | null;
    page: number;
    onPageChange: (page: number) => void;
}) {
    const requestKey = JSON.stringify({ run, page });
    const [loaded, setLoaded] = useState<
        { key: string; data: StockAdjustmentDetailData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchStockAdjustmentDetailReportData(run.filters, page)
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
    const data = run ? (loaded?.data ?? null) : null;
    const pagination = data?.pagination ?? null;
    const rows: string[][] = data ? data.items.map(toCells) : [];
    const firstRowNumber = pagination ? (pagination.page - 1) * pagination.perPage + 1 : 1;
    const error = settled ? (loaded?.error ?? null) : null;

    const [printing, setPrinting] = useState(false);
    const [pdfMessage, setPdfMessage] = useState<string | null>(null);
    async function exportPdf(mode: "save" | "print" | ExportFormat = "save") {
        if (!run) return;
        setPdfMessage(null);
        if (pagination && pagination.total > PDF_MAX_ROWS) {
            setPdfMessage(
                `This scope has ${pagination.total.toLocaleString()} rows. An export holds up to ${PDF_MAX_ROWS.toLocaleString()}: pick fewer warehouses or a shorter period.`
            );
            return;
        }
        setPrinting(true);
        try {
            const all = await fetchStockAdjustmentDetailReportData(run.filters, 1, PDF_MAX_ROWS);
            if (mode === "csv" || mode === "xlsx") {
                downloadReportCsv<string[]>({
                    format: mode,
                    fileName: "stock-adjustment-detail",
                    rows: all.items.map(toCells),
                    columns: HEADS.map((label, i) => ({ label, value: (cells: string[]) => cells[i] })),
                });
                return;
            }
            await downloadStockAdjustmentDetailPdf({ rows: all.items, extractedOn: all.extractedOn, period: all.period, totals: all.totals, mode });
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
            <div className="print:hidden flex items-center justify-end gap-2 pb-2">
                {pdfMessage && (
                    <span className="mr-auto text-xs" style={{ color: "var(--text-muted)" }}>
                        {pdfMessage}
                    </span>
                )}
                {rows.length > 0 && (
                    <>
                        <button
                            type="button"
                            onClick={() => exportPdf()}
                            disabled={printing}
                            className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                            style={buttonStyle}
                        >
                            {printing ? (
                                <span className="inline-flex items-center gap-1.5">
                                    <Spinner />
                                    Preparing…
                                </span>
                            ) : (
                                "Download PDF"
                            )}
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
                    </>
                )}
            </div>
            <div className={loading ? "relative min-h-[160px]" : "relative"}>
                <div className="overflow-x-auto rounded-xl border" style={{ borderColor: "var(--border-hairline)" }}>
                    {data?.extractedOn && (
                        <div className="px-3 pt-2.5 text-[11px]" style={{ color: "var(--text-muted)" }}>
                            Report Extracted Date: {slashDate(data.extractedOn)}
                            {data.period && ` · Posted ${slashDate(data.period.fromDate)} to ${slashDate(data.period.toDate)}`}
                        </div>
                    )}
                    {data && pagination && pagination.total > 0 && (
                        <div className="flex flex-wrap gap-x-6 gap-y-1 px-3 py-2 text-xs" style={{ color: "var(--text-secondary)" }}>
                            <span>
                                Rows: <b style={{ color: "var(--text-primary)" }}>{qty(pagination.total)}</b>
                            </span>
                            <span>
                                Adjustments: <b style={{ color: "var(--text-primary)" }}>{qty(data.totals.adjustments)}</b>
                            </span>
                            <span>
                                Plus qty: <b style={{ color: "var(--text-primary)" }}>{qty(data.totals.plus)}</b>
                            </span>
                            <span>
                                Minus qty: <b style={{ color: "var(--text-primary)" }}>{qty(data.totals.minus)}</b>
                            </span>
                        </div>
                    )}

                    <table className="w-full text-xs rows-violet">
                        <thead>
                            <tr style={{ backgroundColor: "var(--hue-violet-soft)" }}>
                                <th className="text-left font-semibold px-3 py-2 whitespace-nowrap" style={{ color: "var(--hue-violet)" }}>
                                    S.N
                                </th>
                                {HEADS.map((h, i) => (
                                    <th
                                        key={h}
                                        className="font-semibold px-3 py-2 whitespace-nowrap"
                                        style={{ color: "var(--hue-violet)", textAlign: RIGHT.includes(i) ? "right" : "left" }}
                                    >
                                        {h}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y" style={{ borderColor: "var(--border-hairline)" }}>
                            {rows.length === 0 && (
                                <tr>
                                    <td colSpan={HEADS.length + 1} className="p-0">
                                        <div className="sticky left-0 px-3 py-6" style={{ color: "var(--text-muted)", maxWidth: "100vw" }}>
                                            {loading
                                                ? " "
                                                : error
                                                    ? error
                                                    : run === null
                                                        ? "Choose a period and scope above, then press Generate."
                                                        : "No stock adjustments posted for this scope and period."}
                                        </div>
                                    </td>
                                </tr>
                            )}
                            {rows.map((cells, i) => (
                                <tr key={`${firstRowNumber + i}`} className="striped">
                                    <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                        {firstRowNumber + i}
                                    </td>
                                    {cells.map((c, j) => (
                                        <td
                                            key={j}
                                            className="px-3 py-2 whitespace-nowrap"
                                            style={{
                                                color: j === 6 ? "var(--text-primary)" : "var(--text-secondary)",
                                                textAlign: RIGHT.includes(j) ? "right" : "left",
                                            }}
                                        >
                                            {c}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>

                    <ReportPager pagination={pagination} loading={loading} onPageChange={onPageChange} />
                </div>
                <LoadingOverlay show={loading} />
            </div>
        </>
    );
}
