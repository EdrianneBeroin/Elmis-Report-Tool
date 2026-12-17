import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchNearExpirySupplierReportData,
    NEAR_EXPIRY_BUCKETS,
    type NearExpirySupplierData,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { LoadingOverlay, Spinner } from "./LoadingOverlay";
import { downloadNearExpirySupplierPdf, money, qty, slashDate } from "./nearExpirySupplierPdf";

const PDF_MAX_ROWS = 5000;

const BUCKET_HEADS = NEAR_EXPIRY_BUCKETS.map((b) => `${b} mo`);
const HEADS = ["Warehouse", "Product Code", "Product Description", "Batch No", "Expiry Date", "Programme", ...BUCKET_HEADS,
    "Stock Balance", "UOM", "Unit Cost", "Total Value", "PO Number", "Manufacturer", "Supplier"];
const RIGHT = [6, 7, 8, 9, 10, 11, 12, 13, 15, 16];

export function NearExpirySupplierReport({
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
        { key: string; data: NearExpirySupplierData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchNearExpirySupplierReportData(run.templateId, run.filters, page)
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
    const rows: string[][] = data
        ? data.items.map((r) => [r.warehouse ?? "", r.productCode ?? "", r.productDesc ?? "", r.batchNo ?? "", slashDate(r.expiryDate),
        r.programmeCode ?? "", ...NEAR_EXPIRY_BUCKETS.map((b) => (r.bucket === b ? qty(r.stockBalance) : "")),
        qty(r.stockBalance), r.uom ?? "", money(r.unitCost), money(r.totalValue), r.poNumber ?? "",
        r.manufacturerName ?? "", r.supplierName ?? ""])
        : [];
    const firstRowNumber = pagination ? (pagination.page - 1) * pagination.perPage + 1 : 1;
    const error = settled ? (loaded?.error ?? null) : null;

    const [printing, setPrinting] = useState(false);
    const [pdfMessage, setPdfMessage] = useState<string | null>(null);
    async function exportPdf(mode: "save" | "print" = "save") {
        if (!run) return;
        setPdfMessage(null);
        if (pagination && pagination.total > PDF_MAX_ROWS) {
            setPdfMessage(
                `This scope has ${pagination.total.toLocaleString()} rows. The PDF holds up to ${PDF_MAX_ROWS.toLocaleString()}: pick fewer warehouses or products.`
            );
            return;
        }
        setPrinting(true);
        try {
            const all = await fetchNearExpirySupplierReportData(run.templateId, run.filters, 1, PDF_MAX_ROWS);
            await downloadNearExpirySupplierPdf({ rows: all.items, extractedOn: all.extractedOn, mode });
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
                            Report Extracted Date: {slashDate(data.extractedOn)} · Expiring from today up to 36 months
                        </div>
                    )}
                    {data?.totals && pagination && pagination.total > 0 && (
                        <div className="flex flex-wrap gap-x-6 gap-y-1 px-3 py-2 text-xs" style={{ color: "var(--text-secondary)" }}>
                            <span>
                                Lines: <b style={{ color: "var(--text-primary)" }}>{qty(pagination.total)}</b>
                            </span>
                            {NEAR_EXPIRY_BUCKETS.map((b) => (
                                <span key={b}>
                                    {b} mo: <b style={{ color: "var(--text-primary)" }}>{qty(data.totals?.buckets[String(b)] ?? 0)}</b>
                                </span>
                            ))}
                            <span>
                                Total qty: <b style={{ color: "var(--text-primary)" }}>{qty(data.totals.qty)}</b>
                            </span>
                            <span>
                                Total value: <b style={{ color: "var(--text-primary)" }}>{money(data.totals.value)}</b>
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
                                                        ? "Choose a scope or a saved template above, then press Generate."
                                                        : "No stock expiring within 36 months for this scope."}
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
                                                color: j === 2 ? "var(--text-primary)" : "var(--text-secondary)",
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
