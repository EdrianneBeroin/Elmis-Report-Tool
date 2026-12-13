import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchQuarterlyStockOutReportData,
    type QuarterlyStockOutData,
    type QuarterlyStockOutDetailLine,
    type QuarterlyStockOutSummaryLine,
    type QuarterlyStockOutView,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";
import { LoadingOverlay, Spinner } from "./LoadingOverlay";
import { downloadQuarterlyStockOutPdf, pct, qty, slashDate } from "./quarterlyStockOutPdf";

const PDF_MAX_ROWS = 5000;

const SUMMARY_HEADS = ["Product Code", "Product Description", "Health Facility Type", "Facilities", "Reported", "Stocked", "Stock-out", "Stock-out %"];
const DETAIL_HEADS = ["Product Code", "Product Description", "Health Facility Type", "Health Facility Name", "Stock Balance", "Status"];
const SUMMARY_RIGHT = [3, 4, 5, 6, 7];
const DETAIL_RIGHT = [4];

function summaryCells(r: QuarterlyStockOutSummaryLine): string[] {
    return [r.productCode ?? "", r.productDesc ?? "", r.facilityType ?? "", qty(r.facilities), qty(r.reported),
        qty(r.stocked), qty(r.stockout), pct(r.stockout, r.reported)];
}

function detailCells(r: QuarterlyStockOutDetailLine): string[] {
    return [r.productCode ?? "", r.productDesc ?? "", r.facilityType ?? "", r.facilityName ?? "",
        qty(r.stockBalance), r.status ?? ""];
}

function currentQuarter(): number {
    return Math.ceil((new Date().getMonth() + 1) / 3);
}

export function QuarterlyStockOutReport({
    run,
    page,
    onPageChange,
}: {
    run: { templateId: number | null; filters: ReportFilters } | null;
    page: number;
    onPageChange: (page: number) => void;
}) {
    const [quarter, setQuarter] = useState(currentQuarter());
    const [view, setView] = useState<QuarterlyStockOutView>("summary");
    const requestKey = JSON.stringify({ run, page, quarter, view });
    const [loaded, setLoaded] = useState<
        { key: string; data: QuarterlyStockOutData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchQuarterlyStockOutReportData(run.templateId, run.filters, quarter, view, page)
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
    }, [run, page, quarter, view, requestKey]);

    const settled = loaded?.key === requestKey;
    const loading = run !== null && !settled;
    const data = run ? (loaded?.data ?? null) : null;
    const pagination = data?.pagination ?? null;
    const isSummary = view === "summary";
    const rows: string[][] = data
        ? isSummary
            ? data.summary.map(summaryCells)
            : data.detail.map(detailCells)
        : [];
    const heads = isSummary ? SUMMARY_HEADS : DETAIL_HEADS;
    const right = isSummary ? SUMMARY_RIGHT : DETAIL_RIGHT;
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
                (isSummary ? "pick fewer offices or products." : "switch to Summary, or pick fewer offices.")
            );
            return;
        }
        setPrinting(true);
        try {
            const all = await fetchQuarterlyStockOutReportData(run.templateId, run.filters, quarter, view, 1, PDF_MAX_ROWS, "code");
            if (mode === "csv" || mode === "xlsx") {
                downloadReportCsv<string[]>({
                    format: mode,
                    fileName: `quarterly-stock-out_${all.year ?? ""}Q${all.quarter}_${view}`,
                    rows: isSummary ? all.summary.map(summaryCells) : all.detail.map(detailCells),
                    columns: heads.map((label, i) => ({ label, value: (cells: string[]) => cells[i] })),
                });
                return;
            }
            await downloadQuarterlyStockOutPdf({ summary: all.summary, detail: all.detail, year: all.year, quarter: all.quarter, mode });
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
    const selectClass = "rounded-lg border px-2 py-1 text-xs";

    return (
        <>
            <NoRecordsDialog
                open={emptyKey !== null && emptyKey !== dismissedEmptyKey}
                onClose={() => setDismissedEmptyKey(emptyKey)}
            />
            <div className="print:hidden flex items-center justify-end gap-2 pb-2">
                <label className="flex items-center gap-1.5 text-xs" style={{ color: "var(--text-secondary)" }}>
                    Quarter
                    <select
                        className={selectClass}
                        style={{ borderColor: "var(--border-hairline)" }}
                        value={quarter}
                        onChange={(e) => {
                            setQuarter(Number(e.target.value));
                            onPageChange(1);
                        }}
                    >
                        {[1, 2, 3, 4].map((q) => (
                            <option key={q} value={q}>{`Q${q}`}</option>
                        ))}
                    </select>
                </label>
                <label className="mr-auto flex items-center gap-1.5 text-xs" style={{ color: "var(--text-secondary)" }}>
                    View
                    <select
                        className={selectClass}
                        style={{ borderColor: "var(--border-hairline)" }}
                        value={view}
                        onChange={(e) => {
                            setView(e.target.value as QuarterlyStockOutView);
                            onPageChange(1);
                        }}
                    >
                        <option value="summary">Summary per product</option>
                        <option value="detail">Facility detail</option>
                    </select>
                </label>
                {pdfMessage && (
                    <span className="text-xs" style={{ color: "var(--text-muted)" }}>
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
                            {data.year && ` · Year ${data.year} · Quarter ${data.quarter}`}
                        </div>
                    )}
                    {data?.totals && data.totals.rows > 0 && (
                        <div className="flex flex-wrap gap-x-6 gap-y-1 px-3 py-2 text-xs" style={{ color: "var(--text-secondary)" }}>
                            {[
                                ["Product × facility lines", qty(data.totals.rows)],
                                ["Reported", qty(data.totals.reported)],
                                ["Stocked", qty(data.totals.stocked)],
                                ["Stock-out", qty(data.totals.stockout)],
                                ["Stock-out %", pct(data.totals.stockout, data.totals.reported)],
                                ["Total stock balance", qty(data.totals.balance)],
                            ].map(([label, value]) => (
                                <span key={label}>
                                    {label}:{" "}
                                    <b style={{ color: "var(--text-primary)" }}>{value}</b>
                                </span>
                            ))}
                            <span style={{ color: "var(--text-muted)" }}>Stocked lines are listed first.</span>
                        </div>
                    )}

                    <table className="w-full text-xs rows-violet">
                        <thead>
                            <tr style={{ backgroundColor: "var(--hue-violet-soft)" }}>
                                <th className="text-left font-semibold px-3 py-2 whitespace-nowrap" style={{ color: "var(--hue-violet)" }}>
                                    S.N
                                </th>
                                {heads.map((h, i) => (
                                    <th
                                        key={h}
                                        className="font-semibold px-3 py-2 whitespace-nowrap"
                                        style={{ color: "var(--hue-violet)", textAlign: right.includes(i) ? "right" : "left" }}
                                    >
                                        {h}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y" style={{ borderColor: "var(--border-hairline)" }}>
                            {rows.length === 0 && (
                                <tr>
                                    <td colSpan={heads.length + 1} className="p-0">
                                        <div className="sticky left-0 px-3 py-6" style={{ color: "var(--text-muted)", maxWidth: "100vw" }}>
                                            {loading
                                                ? "\u00a0"
                                                : error
                                                    ? error
                                                    : run === null
                                                        ? "Choose a scope above, then press Generate."
                                                        : "No reporting facilities for this scope and quarter. Central warehouses are not part of this report."}
                                        </div>
                                    </td>
                                </tr>
                            )}
                            {rows.map((cells, i) => (
                                <tr key={`${cells[0]}-${cells[2]}-${cells[3]}-${i}`} className="striped">
                                    <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                        {firstRowNumber + i}
                                    </td>
                                    {cells.map((c, j) => (
                                        <td
                                            key={j}
                                            className="px-3 py-2 whitespace-nowrap"
                                            style={{
                                                color: j === 0 ? "var(--text-primary)" : "var(--text-secondary)",
                                                textAlign: right.includes(j) ? "right" : "left",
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
