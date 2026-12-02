import type { InboundSummaryLine } from "@/lib/api";

// PDF / Print for the Inbound Summary Report, laid out like the old ERP print (template 20119, landscape A4):
// seal in the middle, the issuing office name, the bold title and the period, then one fully gridded table
// per receiving office, with the "DIMENSION (in cm)" heading spanning Height x Width x Length.
// Widths ("w" = share of the table width): numbers kept narrow so the text columns get the room.

type Col = { label: string; w: number; align?: "right" | "center"; value: (r: InboundSummaryLine) => string };

const COLUMNS: Col[] = [
    { label: "END-USER", w: 0.085, value: (r) => r.createdUser ?? "" },
    { label: "Procurement / Donation Control Number (PO/Contract, RIS, PTR, BL)", w: 0.09, value: (r) => r.referenceDocNo ?? "" },
    { label: "SOURCE / SUPPLIER", w: 0.1, value: (r) => r.supplierName ?? "" },
    { label: "DATE DELIVERED", w: 0.045, align: "center", value: (r) => slashDate(r.receiveDate) },
    { label: "SKU", w: 0.033, value: (r) => r.productCode ?? "" },
    { label: "Item Description", w: 0.16, value: (r) => r.productDesc ?? "" },
    { label: "Exp Date", w: 0.045, align: "center", value: (r) => slashDate(r.expiryDate) },
    { label: "Quantity", w: 0.05, align: "right", value: (r) => qty(r.quantity) },
    { label: "UNIT OF MEASURE", w: 0.04, value: (r) => r.uom ?? "" },
    { label: "Unit Cost", w: 0.045, align: "right", value: (r) => money(r.unitCost) },
    { label: "Total Cost", w: 0.07, align: "right", value: (r) => money(r.totalCost) },
    { label: "Quantity per carton", w: 0.052, align: "right", value: (r) => money(r.packQty) },
    { label: "Height", w: 0.03, align: "right", value: (r) => money(r.height) },
    { label: "Width", w: 0.03, align: "right", value: (r) => money(r.width) },
    { label: "Length", w: 0.03, align: "right", value: (r) => money(r.length) },
    { label: "Wt in kg", w: 0.03, align: "right", value: (r) => money(r.grossWeight) },
    { label: "Total No. of CTNS", w: 0.035, align: "right", value: (r) => money(r.cartons) },
    { label: "CBM (cm3)", w: 0.03, align: "right", value: (r) => money(r.cbm) },
];
// Column indexes of Height, Width, Length (they sit under one "DIMENSION (in cm)" heading).
const DIM_FIRST = 12;

// 16499.781 -> "16,499.78", like the old print.
export function money(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

// 29100 -> "29,100"; 1.5 -> "1.5".
function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
}

// "2026-03-23" -> "03/23/2026", like the old print.
export function slashDate(iso: string | null): string {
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

// Rows arrive sorted by issuing office, then posted date. One section per office.
function sections(rows: InboundSummaryLine[]): Array<{ office: string; rows: InboundSummaryLine[] }> {
    const out: Array<{ office: string; rows: InboundSummaryLine[] }> = [];
    for (const r of rows) {
        const office = r.office ?? "";
        const last = out[out.length - 1];
        if (!last || last.office !== office) out.push({ office, rows: [r] });
        else last.rows.push(r);
    }
    return out;
}

export async function downloadInboundSummaryPdf({
    rows,
    fromDate,
    toDate,
    mode = "save",
}: {
    rows: InboundSummaryLine[];
    fromDate: string | null;
    toDate: string | null;
    mode?: "save" | "print";
}): Promise<void> {
    const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
    const autoTable = autoTableModule.default;

    const doc = new jsPDF({ orientation: "landscape", unit: "mm", format: "a4" });
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const seal = await loadSeal(200);

    const MARGIN = 8;
    const tableWidth = pageWidth - MARGIN * 2;
    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    COLUMNS.forEach((c, i) => {
        columnStyles[i] = { cellWidth: c.w * tableWidth, halign: c.align ?? "left" };
    });

    // Two heading rows: every column spans both, except DIMENSION over Height / Width / Length.
    type HeadCell = { content: string; colSpan?: number; rowSpan?: number; styles: { halign: "right" | "center" | "left" } };
    const headTop: HeadCell[] = COLUMNS.flatMap((c, i): HeadCell[] => {
        if (i === DIM_FIRST) return [{ content: "DIMENSION (in cm)\nHeight x Width x Length", colSpan: 3, styles: { halign: "center" } }];
        if (i > DIM_FIRST && i < DIM_FIRST + 3) return [];
        return [{ content: c.label, rowSpan: 2, styles: { halign: c.align ?? "left" } }];
    });
    const headBottom: HeadCell[] = COLUMNS.slice(DIM_FIRST, DIM_FIRST + 3).map((c) => ({ content: c.label, styles: { halign: "center" } }));

    sections(rows).forEach((section, index) => {
        if (index > 0) doc.addPage();

        // 1. Header, like the old print.
        if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 9, 6, 18, 18);
        doc.setTextColor(0);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(7.5);
        doc.text(section.office, pageWidth / 2, 30, { align: "center" });
        doc.setFontSize(8.5);
        doc.text("Inbound Summary Report", pageWidth / 2, 35, { align: "center" });
        doc.setFont("helvetica", "normal");
        doc.setFontSize(6.5);
        doc.text(`From: ${slashDate(fromDate)} To: ${slashDate(toDate)}`, pageWidth / 2, 39.5, { align: "center" });

        // 2. The table: fully gridded, like the old print.
        autoTable(doc, {
            startY: 43,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            columnStyles,
            theme: "grid",
            head: [headTop, headBottom],
            body: section.rows.map((r) => COLUMNS.map((c) => c.value(r))),
            styles: {
                fontSize: 5,
                cellPadding: { top: 0.9, bottom: 0.9, left: 0.6, right: 0.6 },
                textColor: 0,
                lineColor: 0,
                lineWidth: 0.2,
                overflow: "linebreak", // show the full text; long names wrap
                valign: "top",
            },
            headStyles: { fontStyle: "bold", fontSize: 5, fillColor: [255, 255, 255], textColor: 0, valign: "top", overflow: "linebreak" },
        });
    });

    // 3. Page numbers.
    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 5, { align: "right" });
    }

    const now = new Date();
    const fileName = `inbound-summary_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
