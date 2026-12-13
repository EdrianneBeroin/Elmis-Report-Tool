"use client";

import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import { describeApiError, fetchVendorReportData, type VendorData, type VendorLine } from "@/lib/api";
import { downloadVendorPdf } from "./vendorPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";


const COLUMNS: Array<{ key: keyof VendorLine; label: string }> = [
    { key: "code", label: "Supplier Code" },
    { key: "name", label: "Supplier Name" },
    { key: "type", label: "Supplier Type" },
    { key: "group", label: "Supplier Group" },
    { key: "currency", label: "Currency" },
    { key: "contactName", label: "Contact Name" },
    { key: "mobile", label: "Mobile" },
    { key: "email", label: "E-mail" },
    { key: "address", label: "Default Address" },
    { key: "taxRegistrationNo", label: "Tax Registration No" },
    { key: "createdDate", label: "Created Date" },
    { key: "releasedDate", label: "Released Date" },
    { key: "docStatus", label: "Doc Status" },
    { key: "createdUser", label: "Created User" },
    { key: "status", label: "Status" },
];

const STATUS_COLOR: Record<string, string> = {
    Active: "var(--status-good, #16a34a)",
    Inactive: "var(--status-critical, #dc2626)",
};

function shortDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.split("-");
    return `${m}/${d}/${y}`;
}


export function VendorReport({ run }: { run: number | null }) {
    const [loaded, setLoaded] = useState<{ run: number; data: VendorData | null; error: string | null } | null>(
        null
    );

    useEffect(() => {
        if (run === null) return;
        let cancelled = false;
        fetchVendorReportData()
            .then((data) => {
                if (!cancelled) setLoaded({ run, data, error: null });
            })
            .catch((err) => {
                if (!cancelled) setLoaded({ run, data: null, error: describeApiError(err) });
            });
        return () => {
            cancelled = true;
        };
    }, [run]);

    const settled = run !== null && loaded?.run === run;
    const loading = run !== null && !settled;
    const rows = settled ? (loaded?.data?.items ?? []) : [];
    const error = settled ? (loaded?.error ?? null) : null;

    const [printing, setPrinting] = useState(false);
    async function exportPdf(mode: "save" | "print" = "save") {
        setPrinting(true);
        try {
            await downloadVendorPdf({ rows, mode });
        } finally {
            setPrinting(false);
        }
    }

   
    function exportCsv(format: ExportFormat = "csv") {
        downloadReportCsv<VendorLine>({
            format,
            fileName: "supplier",
            rows,
            columns: COLUMNS.map((c) => ({
                label: c.label,
                value: (r: VendorLine) =>
                    c.key === "createdDate" || c.key === "releasedDate" ? shortDate(r[c.key]) : String(r[c.key] ?? ""),
            })),
        });
    }

    const [dismissedRun, setDismissedRun] = useState<number | null>(null);
    const emptyRun = settled && error === null && rows.length === 0 ? run : null;

    const buttonStyle = {
        borderColor: "var(--series-1)",
        color: "var(--series-1)",
        backgroundColor: "var(--hue-teal-soft)",
    };

    return (
        <>
            <NoRecordsDialog open={emptyRun !== null && emptyRun !== dismissedRun} onClose={() => setDismissedRun(emptyRun)} />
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
                {settled && loaded?.data?.extractedOn && (
                    <div className="px-3 pt-2.5 text-[11px]" style={{ color: "var(--text-muted)" }}>
                        Report Extracted Date: {shortDate(loaded.data.extractedOn)}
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
                                <td colSpan={COLUMNS.length + 1} className="px-3 py-6" style={{ color: "var(--text-muted)" }}>
                                    {loading ? "Loading…" : error ? error : run === null ? "Press Generate." : "No suppliers."}
                                </td>
                            </tr>
                        )}
                        {rows.map((line, i) => (
                            <tr className="striped" key={`${line.id}-${i}`}>
                                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                    {i + 1}
                                </td>
                                {COLUMNS.map((col) => (
                                    <td
                                        key={col.key}
                                        className="px-3 py-2 whitespace-nowrap"
                                        style={{
                                            color:
                                                col.key === "status"
                                                    ? (STATUS_COLOR[line.status ?? ""] ?? "var(--text-secondary)")
                                                    : col.key === "code"
                                                        ? "var(--text-primary)"
                                                        : "var(--text-secondary)",
                                            fontWeight: col.key === "status" ? 600 : 400,
                                        }}
                                    >
                                        {col.key === "createdDate" || col.key === "releasedDate"
                                            ? shortDate(line[col.key])
                                            : (line[col.key] ?? "")}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}
