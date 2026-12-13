
import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchWarehouseDetailsReportData,
    type ReportFilters,
    type WarehouseDetailsData,
    type WarehouseDetailsLine,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadReportPdf } from "./reportPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";


const COLUMNS: Array<{ key: keyof WarehouseDetailsLine; label: string }> = [
    { key: "warehouseCode", label: "Warehouse Code" },
    { key: "warehouseName", label: "Warehouse Name" },
    { key: "businessUnit", label: "Business Unit" },
    { key: "healthFacilityType", label: "Health Facility Type" },
    { key: "province", label: "Region" },
    { key: "district", label: "Province" },
    { key: "llg", label: "City/Municipality" },
    { key: "sdp", label: "Health Facility" },
    { key: "address", label: "Address" },
    { key: "contactNo", label: "Contact No" },
    { key: "accessMode", label: "Access Mode" },
    { key: "quarantineWarehouse", label: "Quarantine Warehouse" },
    { key: "status", label: "Status" },
];

function shortDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.split("-");
    return `${m}/${d}/${y}`;
}

export function WarehouseDetailsReport({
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
        { key: string; data: WarehouseDetailsData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchWarehouseDetailsReportData(run.templateId, run.filters, page)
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

    function exportPdf(mode: "save" | "print" = "save") {
        return downloadReportPdf<WarehouseDetailsLine>({
            title: "Warehouse Details Report",
            mode,
            fileName: "warehouse-details",
            columns: COLUMNS.map((c) => ({
                label: c.label,
                value: (r: WarehouseDetailsLine) => String(r[c.key] ?? ""),
            })),
            groups: [{ headerFields: [], rows }],
        });
    }

   
    function exportCsv(format: ExportFormat = "csv") {
        downloadReportCsv<WarehouseDetailsLine>({
            format,
            fileName: "warehouse-details",
            rows,
            columns: COLUMNS.map((c) => ({ label: c.label, value: (r: WarehouseDetailsLine) => String(r[c.key] ?? "") })),
        });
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
                        className="rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Download PDF
                    </button>
                    <button
                        type="button"
                        onClick={() => exportCsv()}
                        className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Download CSV
                    </button>
                    <button
                        type="button"
                        onClick={() => exportCsv("xlsx")}
                        className="ml-2 rounded-xl px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-90 transition-all border"
                        style={buttonStyle}
                    >
                        Download Excel
                    </button>
                    <button
                        type="button"
                        onClick={() => exportPdf("print")}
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

                <table className="w-full text-xs rows-sky">
                    <thead>
                        <tr style={{ backgroundColor: "var(--hue-sky-soft)" }}>
                            <th className="text-left font-semibold px-3 py-2 whitespace-nowrap" style={{ color: "var(--hue-sky)" }}>
                                SN
                            </th>
                            {COLUMNS.map((col) => (
                                <th
                                    key={col.key}
                                    className="text-left font-semibold px-3 py-2 whitespace-nowrap"
                                    style={{ color: "var(--hue-sky)" }}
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
                                                    : "No warehouses for this scope."}
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.map((line, i) => (
                            <tr className="striped" key={`${line.warehouseId}-${i}`}>
                                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                    {firstRowNumber + i}
                                </td>
                                {COLUMNS.map((col) => (
                                    <td
                                        key={col.key}
                                        className="px-3 py-2 whitespace-nowrap"
                                        style={{ color: col.key === "warehouseName" ? "var(--text-primary)" : "var(--text-secondary)" }}
                                    >
                                        {line[col.key] ?? ""}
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
