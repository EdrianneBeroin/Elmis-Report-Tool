import type { FundingSourceLine } from "@/lib/api";

// PDF / Print for Funding Source Information, laid out like the old ERP print:
// extracted date and time at the top left, seal in the middle, bold title, then one boxed table
// with column lines but no lines between rows. Widths ("w" = share of the table width) measured off the old print.

const COLUMNS: Array<{ label: string; w: number; value: (r: FundingSourceLine) => string }> = [
    { label: "Funding Source Code", w: 0.093, value: (r) => r.code ?? "" },
    { label: "Funding Source Desc", w: 0.231, value: (r) => r.description ?? "" },
    { label: "Created Date", w: 0.128, value: (r) => slashDate(r.createdDate) },
    { label: "Released Date", w: 0.13, value: (r) => slashDate(r.releasedDate) },
    { label: "Doc Status", w: 0.1, value: (r) => r.docStatus ?? "" },
    { label: "Created User", w: 0.234, value: (r) => r.createdUser ?? "" },
    { label: "Status", w: 0.084, value: (r) => r.status ?? "" },
];

// "2023-01-09" -> "01/09/2023", like the old print.
function slashDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.split("-");
    return `${m}/${d}/${y}`;
}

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

export async function downloadFundingSourcePdf({
    rows,
    mode = "save",
}: {
    rows: FundingSourceLine[];
    mode?: "save" | "print";
}): Promise<void> {
    const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
    const autoTable = autoTableModule.default;

    const doc = new jsPDF({ orientation: "landscape", unit: "mm", format: "a4" });
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const seal = await loadSeal(200);

    // 1. Header: extracted date and time (the user's own clock, like the old print), seal, bold title.
    const now = new Date();
    const pad = (n: number) => String(n).padStart(2, "0");
    const date = `${pad(now.getMonth() + 1)}/${pad(now.getDate())}/${now.getFullYear()}`;
    const hour12 = now.getHours() % 12 || 12;
    const time = `${hour12}:${pad(now.getMinutes())} ${now.getHours() < 12 ? "am" : "pm"}`;

    const MARGIN = 17;
    doc.setFontSize(6.5);
    doc.setFont("helvetica", "normal");
    doc.text(`Report Extracted Date: ${date}`, MARGIN, 18);
    doc.text(`Report Extracted Time: ${time}`, MARGIN, 26);
    if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 10, 12, 20, 20);
    doc.setFontSize(8);
    doc.setFont("helvetica", "bold");
    doc.text("Funding Source Information Report", pageWidth / 2, 50, { align: "center" });

    // 2. The table: boxed, column lines, a line under the header, no lines between rows.
    const tableWidth = pageWidth - MARGIN * 2;
    const columnStyles: Record<number, { cellWidth: number }> = {};
    COLUMNS.forEach((c, i) => {
        columnStyles[i] = { cellWidth: c.w * tableWidth };
    });

    autoTable(doc, {
        startY: 54,
        margin: { left: MARGIN, right: MARGIN, bottom: 14 },
        tableWidth,
        columnStyles,
        theme: "plain",
        head: [COLUMNS.map((c) => c.label)],
        body: rows.map((r) => COLUMNS.map((c) => c.value(r))),
        styles: { fontSize: 5.5, cellPadding: { top: 1.6, bottom: 1.6, left: 0.6, right: 0.6 }, textColor: 0, overflow: "linebreak" },
        headStyles: { fontStyle: "bold", fontSize: 6, cellPadding: { top: 1, bottom: 3, left: 0.6, right: 0.6 } },
        didDrawCell: (data) => {
            const { x, y, width, height } = data.cell;
            doc.setDrawColor(0);
            doc.setLineWidth(0.25);
            // Column lines on every cell.
            doc.line(x, y, x, y + height);
            doc.line(x + width, y, x + width, y + height);
            // Box top and the line under the header.
            if (data.section === "head") {
                doc.line(x, y, x + width, y);
                doc.line(x, y + height, x + width, y + height);
            }
            // Box bottom under the last row.
            //if (data.section === "body" && data.row.index === rows.length - 1) {
            //    doc.line(x, y + height, x + width, y + height);
            //}
        },
        didDrawPage: (data) => {
            doc.setDrawColor(0);
            doc.setLineWidth(0.25);
            doc.line(MARGIN, data.cursor!.y, MARGIN + tableWidth, data.cursor!.y);
        },
    });

    // 3. Page numbers.
    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(7);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - 10, pageHeight - 6, { align: "right" });
    }

    const fileName = `funding-source_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
