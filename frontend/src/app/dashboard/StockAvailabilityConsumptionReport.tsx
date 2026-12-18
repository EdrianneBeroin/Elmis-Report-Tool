import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchStockAvailabilityFiscalYears,
    fetchStockAvailabilityReportData,
    type FiscalYearOption,
    type ReportFilters,
    type StockAvailabilityData,
    type StockAvailabilityLine,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";
import { LoadingOverlay, Spinner } from "./LoadingOverlay";
import { downloadStockAvailabilityPdf, mos, qty, slashDate } from "./stockAvailabilityConsumptionPdf";

const PAGE_ROWS = 5000;
const EXPORT_MAX_ROWS = 50000;

const HEADS = ["Warehouse", "Office", "Product Code", "Product Description", "UOM", "Product Group", "Opening Balance",
    "Received", "Issued", "Requested", "Disposed", "Consumption", "AMC", "Stock On Hand", "MOS", "QC Pending", "QC Passed",
    "QC Failed", "Reserved", "Available for Allocation", "Access Mode", "Reported", "Data Entry No"];
const RIGHT = [6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19];

function toCells(r: StockAvailabilityLine): string[] {
    return [r.warehouse ?? "", r.office ?? "", r.productCode ?? "", r.productDesc ?? "", r.uom ?? "", r.productGroup ?? "",
        qty(r.openingBalance), qty(r.receivedQty), qty(r.issuedQty), qty(r.requestedQty), qty(r.disposedQty),
        qty(r.consumption), qty(r.amc), qty(r.stockOnHand), mos(r.mos), qty(r.qcPendingQty), qty(r.qcPassedQty),
        qty(r.qcFailedQty), qty(r.reservedQty), qty(r.availableQty), r.accessMode ?? "", r.reported ? "Yes" : "No",
        r.dataEntryNo ?? ""];
}

function currentQuarter(): number {
    return Math.ceil((new Date().getMonth() + 1) / 3);
}

export function StockAvailabilityConsumptionReport({
    run,
    page,
    onPageChange,
}: {
    run: { filters: ReportFilters } | null;
    page: number;
    onPageChange: (page: number) => void;
}) {
    const [years, setYears] = useState<FiscalYearOption[]>([]);
    const [periodId, setPeriodId] = useState<number | null>(null);
    const [quarter, setQuarter] = useState(currentQuarter());
    const [yearsLoaded, setYearsLoaded] = useState(false);

    useEffect(() => {
        let cancelled = false;
        fetchStockAvailabilityFiscalYears().then((list) => {
            if (cancelled) return;
            setYears(list);
            setYearsLoaded(true);
            setPeriodId((current) => current ?? (list.find((y) => y.isCurrent) ?? list[0])?.periodId ?? null);
        });
        return () => {
            cancelled = true;
        };
    }, []);

    const requestKey = JSON.stringify({ run, page, periodId, quarter });
    const [loaded, setLoaded] = useState<
        { key: string; data: StockAvailabilityData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run || !yearsLoaded) return;
        let cancelled = false;
        fetchStockAvailabilityReportData(run.filters, periodId, quarter, page)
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
    }, [run, page, periodId, quarter, yearsLoaded, requestKey]);

    const settled = loaded?.key === requestKey;
    const loading = run !== null && !settled;
    const data = run ? (loaded?.data ?? null) : null;
    const pagination = data?.pagination ?? null;
    const rows: string[][] = data ? data.items.map(toCells) : [];
    const firstRowNumber = pagination ? (pagination.page - 1) * pagination.perPage + 1 : 1;
    const error = settled ? (loaded?.error ?? null) : null;
    const yearLabel = years.find((y) => y.periodId === periodId)?.label ?? data?.fiscalYear ?? "";

    const [printing, setPrinting] = useState(false);
    const [pdfMessage, setPdfMessage] = useState<string | null>(null);
    async function exportPdf(mode: "save" | "print" | ExportFormat = "save") {
        if (!run) return;
        setPdfMessage(null);
        if (pagination && pagination.total > EXPORT_MAX_ROWS) {
            setPdfMessage(
                `This scope has ${pagination.total.toLocaleString()} rows. An export holds up to ${EXPORT_MAX_ROWS.toLocaleString()}: pick fewer warehouses or products.`
            );
            return;
        }
        setPrinting(true);
        try {
            const all = await fetchStockAvailabilityReportData(run.filters, periodId, quarter, 1, PAGE_ROWS);
            const pages = all.pagination?.totalPages ?? 1;
            for (let p = 2; p <= pages; p++) {
                setPdfMessage(`Loading rows ${((p - 1) * PAGE_ROWS + 1).toLocaleString()} of ${(all.pagination?.total ?? 0).toLocaleString()}…`);
                const next = await fetchStockAvailabilityReportData(run.filters, periodId, quarter, p, PAGE_ROWS);
                all.items.push(...next.items);
            }
            setPdfMessage(null);
            if (mode === "csv" || mode === "xlsx") {
                downloadReportCsv<string[]>({
                    format: mode,
                    fileName: `stock-availability-consumption_${yearLabel.replace("/", "-")}Q${quarter}`,
                    rows: all.items.map(toCells),
                    columns: HEADS.map((label, i) => ({ label, value: (cells: string[]) => cells[i] })),
                });
                return;
            }
            await downloadStockAvailabilityPdf({ rows: all.items, extractedOn: all.extractedOn, fiscalYear: yearLabel, quarter, mode });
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
                {pdfMessage && (
                    <span className="mr-auto text-xs" style={{ color: "var(--text-muted)" }}>
                        {pdfMessage}
                    </span>
                )}
                <label className="flex items-center gap-1.5 text-xs" style={{ color: "var(--text-secondary)" }}>
                    Fiscal Year
                    <select
                        className={selectClass}
                        style={{ borderColor: "var(--border-hairline)" }}
                        value={periodId ?? ""}
                        onChange={(e) => {
                            setPeriodId(e.target.value ? Number(e.target.value) : null);
                            onPageChange(1);
                        }}
                    >
                        {years.length === 0 && <option value="">Current</option>}
                        {years.map((y) => (
                            <option key={y.periodId} value={y.periodId}>
                                {y.label}
                            </option>
                        ))}
                    </select>
                </label>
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
                            <option key={q} value={q}>
                                Q{q}
                            </option>
                        ))}
                    </select>
                </label>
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
                            {` · FY ${yearLabel} · Quarter ${data.quarter}`}
                            {pagination && ` · ${qty(pagination.total)} rows`}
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
                                                ? " "
                                                : error
                                                    ? error
                                                    : run === null
                                                        ? "Choose a scope above, then press Generate."
                                                        : "No products assigned to the warehouses in this scope."}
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
                                                color: j === 3 ? "var(--text-primary)" : "var(--text-secondary)",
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
