import type { OrgHierarchyLine } from "@/lib/api";

// PDF / Print for Organization Hierarchy Detail, laid out like the old ERP "Organizational Hierarchy" print:
// big seal, underlined title, one full-width table with lines above and below the header and at the end.

// Same columns, labels, order and widths as the old print. "w" = share of the table width, measured off the old print.
// "Province Code" / "District Code" show the id, exactly like the old print did.
// "Region" / "Region Id" are legacy columns the old print still had.
export const ORG_HIERARCHY_PDF_COLUMNS: Array<{ label: string; w: number; center?: boolean; value: (r: OrgHierarchyLine) => string }> = [
    { label: "Province Code", w: 0.03, center: true, value: (r) => r.regionId ?? "" },
    { label: "Province Name", w: 0.055, value: (r) => r.regionName ?? "" },
    { label: "District Code", w: 0.027, center: true, value: (r) => r.provinceId ?? "" },
    { label: "District Name", w: 0.07, value: (r) => r.provinceName ?? "" },
    { label: "Municipal Code", w: 0.036, value: (r) => r.municipalCode ?? "" },
    { label: "Municipal Name", w: 0.08, value: (r) => r.municipalName ?? "" },
    { label: "Budget Source for Rollout", w: 0.063, center: true, value: (r) => r.budgetSource ?? "" },
    { label: "HF Type", w: 0.059, value: (r) => r.hfType ?? "" },
    { label: "Unit Code", w: 0.054, value: (r) => r.unitCode ?? "" },
    { label: "Unit Name", w: 0.094, value: (r) => r.unitName ?? "" },
    { label: "Prefix", w: 0.026, value: (r) => r.prefix ?? "" },
    { label: "Office Incharge", w: 0.07, value: (r) => r.officeInCharge ?? "" },
    { label: "Phone", w: 0.03, value: (r) => r.phone ?? "" },
    { label: "Ecological Zone", w: 0.046, value: (r) => r.ecologicalZone ?? "" },
    { label: "Environment", w: 0.051, value: (r) => r.environment ?? "" },
    { label: "Region", w: 0.045, value: (r) => r.oldRegion ?? "" },
    { label: "Region Id", w: 0.025, value: (r) => r.oldRegionId ?? "" },
    { label: "Ownership Type", w: 0.071, value: (r) => r.ownershipType ?? "" },
    { label: "Reporting Interval", w: 0.039, value: (r) => r.reportingInterval ?? "" },
    { label: "Access Mode", w: 0.029, value: (r) => r.accessMode ?? "" },
];

async function loadSeal(maxSize: number): Promise<string | null> {
    try {
        const response = await fetch("/images/doh-seal.png");
        const bitmap = await createImageBitmap(await response.blob());
        const scale = Math.min(1, maxSize / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement("canvas");
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext("2d")?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        return canvas.toDataURL("image/png");
    } catch {
        return null;
    }
}

export async function downloadOrgHierarchyPdf({
    rows,
    mode = "save",
}: {
    rows: OrgHierarchyLine[];
    // Kept so the screen can pass them; the old print shows no extraction date, so neither does this one.
    extractedOn?: string | null;
    extractedOnBs?: string | null;
    mode?: "save" | "print";
}): Promise<void> {
    const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
    const autoTable = autoTableModule.default;

    const doc = new jsPDF({ orientation: "landscape", unit: "mm", format: "a4" });
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const seal = await loadSeal(200);

    // 1. Header like the old print: big seal at the top, underlined title well below it (no extraction date line).
    if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 13, 6, 26, 26);
    const title = "Organizational Hierarchy";
    doc.setFontSize(9);
    doc.setFont("helvetica", "bold");
    doc.text(title, pageWidth / 2, 49, { align: "center" });
    const titleWidth = doc.getTextWidth(title);
    doc.setLineWidth(0.3);
    doc.line(pageWidth / 2 - titleWidth / 2, 49.8, pageWidth / 2 + titleWidth / 2, 49.8);

    // 2. The table: no grid, just lines above and below the header row, like the old print.
    const MARGIN = 4;
    const tableWidth = pageWidth - MARGIN * 2;
    const columnStyles: Record<number, { cellWidth: number; halign?: "center" }> = {};
    ORG_HIERARCHY_PDF_COLUMNS.forEach((c, i) => {
        columnStyles[i] = { cellWidth: c.w * tableWidth, ...(c.center ? { halign: "center" as const } : {}) };
    });

    autoTable(doc, {
        startY: 51,
        margin: { left: MARGIN, right: MARGIN, bottom: 14 },
        tableWidth,
        columnStyles,
        theme: "plain",
        head: [ORG_HIERARCHY_PDF_COLUMNS.map((c) => c.label)],
        body: rows.map((r) => ORG_HIERARCHY_PDF_COLUMNS.map((c) => c.value(r))),
        styles: { fontSize: 5, cellPadding: { top: 1, bottom: 1, left: 0.6, right: 0.6 }, textColor: 0, overflow: "linebreak", valign: "top" },
        headStyles: { fontStyle: "bold", fontSize: 4.8, halign: "left", fillColor: false as unknown as [number, number, number] },
        didDrawCell: (data) => {
            if (data.section === "head") {
                doc.setLineWidth(0.3);
                doc.line(data.cell.x, data.cell.y, data.cell.x + data.cell.width, data.cell.y);
                doc.line(data.cell.x, data.cell.y + data.cell.height, data.cell.x + data.cell.width, data.cell.y + data.cell.height);
            }
        },
        didDrawPage: (data) => {
            doc.setLineWidth(0.3);
            doc.line(MARGIN, data.cursor!.y + 1, pageWidth - MARGIN, data.cursor!.y + 1);
        },
    });

    // Closing line under the last row.
    //const finalY = (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY;
    //doc.setLineWidth(0.3);
    //doc.line(MARGIN, finalY + 1, pageWidth - MARGIN, finalY + 1);

    // 3. Page numbers.
    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(7);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - 10, pageHeight - 6, { align: "right" });
    }

    const fileName = `org-hierarchy_${new Date().toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
