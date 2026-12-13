
import { useEffect, useState } from "react";
import { NoRecordsDialog } from "./NoRecordsDialog";
import {
    describeApiError,
    fetchOrgHierarchyReportData,
    type OrgHierarchyData,
    type OrgHierarchyLine,
    type ReportFilters,
} from "@/lib/api";
import { ReportPager } from "./ReportPager";
import { downloadOrgHierarchyPdf } from "./orgHierarchyPdf";
import { downloadReportCsv, type ExportFormat } from "./reportCsv";


const COLUMNS: Array<{ key: keyof OrgHierarchyLine; label: string }> = [
    { key: "unitCode", label: "Unit Code" },
    { key: "unitName", label: "Unit Name" },
    { key: "prefix", label: "Prefix" },
    { key: "hfType", label: "HF Type" },
    { key: "regionName", label: "Region" },
    { key: "provinceName", label: "Province" },
    { key: "municipalCode", label: "Municipal Code" },
    { key: "municipalName", label: "City/Municipality" },
    { key: "officeInCharge", label: "Office In-charge" },
    { key: "phone", label: "Phone" },
    { key: "email", label: "Email" },
    { key: "ownershipType", label: "Ownership" },
    { key: "budgetSource", label: "Budget Source" },
    { key: "ecologicalZone", label: "Ecological Zone" },
    { key: "environment", label: "Environment" },
    { key: "reportingInterval", label: "Reporting Interval" },
    { key: "accessMode", label: "Access Mode" },
    { key: "status", label: "Status" },
];

function shortDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.split("-");
    return `${m}/${d}/${y}`;
}

export function OrgHierarchyReport({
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
        { key: string; data: OrgHierarchyData | null; error: string | null } | null
    >(null);

    useEffect(() => {
        if (!run) return;
        let cancelled = false;
        fetchOrgHierarchyReportData(run.filters, page)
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
            const all = await fetchOrgHierarchyReportData(run.filters, 1, 5000);
            await downloadOrgHierarchyPdf({
                rows: all.items,
                extractedOn: all.extractedOn,
                extractedOnBs: all.extractedOnBs,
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
            const all = await fetchOrgHierarchyReportData(run.filters, 1, 5000);
            downloadReportCsv<OrgHierarchyLine>({
                format,
                fileName: "org-hierarchy",
                rows: all.items,
                columns: COLUMNS.map((c) => ({ label: c.label, value: (r: OrgHierarchyLine) => String(r[c.key] ?? "") })),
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
                                                    : "No offices for this scope."}
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.map((line, i) => (
                            <tr className="striped" key={`${line.orgId}-${i}`}>
                                <td className="px-3 py-2 text-right" style={{ color: "var(--text-secondary)" }}>
                                    {firstRowNumber + i}
                                </td>
                                {COLUMNS.map((col) => (
                                    <td
                                        key={col.key}
                                        className="px-3 py-2 whitespace-nowrap"
                                        style={{
                                            color: col.key === "unitName" ? "var(--text-primary)" : "var(--text-secondary)",
                                        }}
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
