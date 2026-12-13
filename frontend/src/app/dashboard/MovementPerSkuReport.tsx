import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchMovementPerSkuReportData,
    type MovementPerSkuData,
    type MovementPerSkuLine,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";
import { downloadMovementPerSkuPdf, money, qty, slashDate } from "./movementPerSkuPdf";

const PDF_MAX_ROWS = 5000;

const COLUMNS: Array<{ key: keyof MovementPerSkuLine; label: string; kind?: "date" | "qty" | "money" }> = [
  { key: "warehouseName", label: "Warehouse" },
  { key: "productCode", label: "SKU Code" },
  { key: "productDesc", label: "Item Description" },
  { key: "uom", label: "Unit of Measure" },
  { key: "batchNo", label: "Batch/Lot No" },
  { key: "expiryDate", label: "Expiration Date", kind: "date" },
  { key: "bin", label: "Bin" },
  { key: "sourceDocNo", label: "Ref Doc" },
  { key: "endUser", label: "End User(s)" },
  { key: "transactionDate", label: "Date", kind: "date" },
  { key: "receivedQty", label: "Quantity Received", kind: "qty" },
  { key: "issuedQty", label: "Quantity Issued", kind: "qty" },
  { key: "adjustmentQty", label: "Adjustment Qty", kind: "qty" },
  { key: "disposeQty", label: "Dispose Qty", kind: "qty" },
  { key: "balanceQty", label: "Balance Qty", kind: "qty" },
  { key: "unitCost", label: "Unit Cost", kind: "money" },
  { key: "stockValue", label: "Stock Value", kind: "money" },
  { key: "transactionNo", label: "Transaction No" },
  { key: "againstName", label: "Against Name" },
];

function cell(line: MovementPerSkuLine, col: (typeof COLUMNS)[number]): string {
  const v = line[col.key];
  if (v === null || v === undefined) return "";
  if (col.kind === "date") return slashDate(String(v));
  if (col.kind === "qty") return qty(v as number);
  if (col.kind === "money") return money(v as number);
  return String(v);
}

export function MovementPerSkuReport({
    run,
    page,
    onPageChange,
}: {
    run: { templateId: number | null; filters: ReportFilters } | null;
    page: number;
    onPageChange: (page: number) => void;
}) {
    const [includeZero, setIncludeZero] = useState(false);
    const requestKey = JSON.stringify({ run, page, includeZero });
    const [loaded, setLoaded] = useState<
        { key: string; data: MovementPerSkuData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchMovementPerSkuReportData(run.templateId, run.filters, page, undefined, includeZero)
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
    }, [run, page, includeZero, requestKey]);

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
            const all = await fetchMovementPerSkuReportData(run.templateId, run.filters, 1, PDF_MAX_ROWS, includeZero);
            if (mode === "csv" || mode === "xlsx") {
                downloadReportCsv<MovementPerSkuLine>({
                    format: mode,
                    fileName: "movement-per-sku",
                    rows: all.items,
                    columns: COLUMNS.map((c) => ({ label: c.label, value: (r: MovementPerSkuLine) => cell(r, c) })),
                });
                return;
            }
            await downloadMovementPerSkuPdf({ rows: all.items, mode });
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
            {run !== null && (
                <div className="print:hidden flex items-center justify-end gap-2 pb-2">
                    <label className="mr-auto flex items-center gap-1.5 text-xs" style={{ color: "var(--text-secondary)" }}>
                        <input
                            type="checkbox"
                            checked={includeZero}
                            onChange={(e) => {
                                setIncludeZero(e.target.checked);
                                onPageChange(1);
                            }}
                        />
                        Show batches with zero balance and no movement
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
                    </>
                    )}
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
                                                    : "No stock movements for this scope and period."}
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.map((line, i) => (
                            <tr key={`${line.transactionNo}-${line.batchNo}-${line.sourceDocNo}-${i}`} className="striped">
                                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                    {firstRowNumber + i}
                                </td>
                                {COLUMNS.map((col) => (
                                    <td
                                        key={col.key}
                                        className="px-3 py-2 whitespace-nowrap"
                                        style={{
                                            color: col.key === "transactionNo" ? "var(--text-primary)" : "var(--text-secondary)",
                                            textAlign: col.kind === "qty" || col.kind === "money" ? "right" : "left",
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
