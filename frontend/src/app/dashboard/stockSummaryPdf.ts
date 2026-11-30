import type { StockSummaryLine } from "@/lib/api";

// PDF / Print for Stock Summary Report, laid out like the old ERP print (portrait A4):
// seal in the middle, bold title, the period, then the location block
// (Region, Province, City/Municipality, Health Facility, Warehouse)
// and one table per warehouse: outer border, column lines, a line under the header.
// Widths ("w" = share of the table width) measured off the old print.

const COLUMNS: Array<{ label: string; w: number; align?: "right" | "center"; value: (r: StockSummaryLine) => string }> = [
    { label: "Product Code", w: 0.066, value: (r) => r.productCode ?? "" },
    { label: "Product Description", w: 0.322, value: (r) => r.productDescription ?? "" },
    { label: "UOM", w: 0.075, align: "center", value: (r) => r.uom ?? "" },
    { label: "Opening Balance", w: 0.09, align: "right", value: (r) => qty(r.openingBalance) },
    { label: "Received Qty", w: 0.091, align: "right", value: (r) => qty(r.receivedQty) },
    { label: "Issued Qty", w: 0.091, align: "right", value: (r) => qty(r.issuedQty) },
    { label: "Losses/ Adjustments", w: 0.091, align: "right", value: (r) => qty(r.lossesAdjustments) },
    { label: "Disposed Qty", w: 0.091, align: "right", value: (r) => qty(r.disposedQty) },
    { label: "Balance Qty", w: 0.083, align: "right", value: (r) => qty(r.balanceQty) },
];

// 1234.5 -> "1,234.5"; negative -> "(10,528)", like the old print.
export function qty(v: number | null): string {
    if (v === null || v === undefined) return "";
    const s = Math.abs(v).toLocaleString("en-US", { maximumFractionDigits: 2 });
    return v < 0 ? `(${s})` : s;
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

// Rows arrive sorted by warehouse, then product code. One section per warehouse.
function sections(rows: StockSummaryLine[]): Array<{ first: StockSummaryLine; rows: StockSummaryLine[] }> {
    const out: Array<{ first: StockSummaryLine; rows: StockSummaryLine[] }> = [];
    for (const r of rows) {
        const last = out[out.length - 1];
        if (!last || last.first.warehouseId !== r.warehouseId) out.push({ first: r, rows: [r] });
        else last.rows.push(r);
    }
    return out;
}

export async function downloadStockSummaryPdf({
    rows,
    fromDate,
    toDate,
    mode = "save",
}: {
    rows: StockSummaryLine[];
    fromDate: string | null;
    toDate: string | null;
    mode?: "save" | "print";
}): Promise<void> {
    const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
    const autoTable = autoTableModule.default;

    const doc = new jsPDF({ orientation: "portrait", unit: "mm", format: "a4" });
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const seal = await loadSeal(200);

    const MARGIN = 12;
    const tableWidth = pageWidth - MARGIN * 2;
    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    COLUMNS.forEach((c, i) => {
        columnStyles[i] = { cellWidth: c.w * tableWidth, halign: c.align ?? "left" };
    });

    sections(rows).forEach((section, index) => {
        if (index > 0) doc.addPage();
        const f = section.first;

        // 1. Header, like the old print.
        doc.setTextColor(0);
        if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 10, 10, 20, 20);
        doc.setFontSize(10);
        doc.setFont("helvetica", "bold");
        doc.text("Stock Summary Report", pageWidth / 2, 38, { align: "center" });
        doc.setFont("helvetica", "normal");
        doc.setFontSize(8);
        doc.text(`From: ${slashDate(fromDate)} To: ${slashDate(toDate)}`, pageWidth / 2, 43, { align: "center" });

        const labels: Array<[string, string]> = [
            ["Region :", f.region ?? ""],
            ["Province :", f.province ?? ""],
            ["City/Municipality :", f.city ?? ""],
            ["Health Facility :", f.healthFacility ?? ""],
            ["Warehouse :", f.warehouseName ?? ""],
        ];
        doc.setFontSize(7.5);
        let y = 50;
        for (const [label, value] of labels) {
            doc.setFont("helvetica", "bold");
            doc.text(label, MARGIN, y);
            const labelWidth = doc.getTextWidth(label); // measured in bold, so the value never overlaps
            doc.setFont("helvetica", "normal");
            doc.text(value, MARGIN + labelWidth + 1, y);
            y += 4;
        }

        // 2. The table: outer border, column lines, a line under the header (no lines between rows).
        autoTable(doc, {
            startY: y + 4,
            margin: { left: MARGIN, right: MARGIN, bottom: 16 },
            tableWidth,
            columnStyles,
            theme: "plain",
            tableLineColor: 0,
            tableLineWidth: 0.5,
            head: [COLUMNS.map((c) => ({ content: c.label, styles: { halign: c.align === "right" ? ("right" as const) : ("left" as const) } }))],
            body: section.rows.map((r) => COLUMNS.map((c) => c.value(r))),
            styles: {
                fontSize: 6.5,
                cellPadding: { top: 1.6, bottom: 1.6, left: 1, right: 1 },
                textColor: 0,
                overflow: "linebreak",
                valign: "top",
            },
            headStyles: { fontStyle: "bold", fillColor: false, textColor: 0 },
            bodyStyles: { fillColor: false },
            didDrawCell: (d) => {
                doc.setDrawColor(0);
                doc.setLineWidth(0.4);
                const { x, y: cy, width, height } = d.cell;
                if (d.column.index < COLUMNS.length - 1) doc.line(x + width, cy, x + width, cy + height);
                if (d.section === "head") doc.line(x, cy + height, x + width, cy + height);
            },
        });
    });

    // 3. Page numbers.
    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(7);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 8, { align: "right" });
    }

    const fileName = `stock-summary_${new Date().toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
