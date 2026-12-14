import { DOH_SEAL_SRC } from "@/lib/assets";
import type { StockCardLine } from "@/lib/api";

type Col = { label: string; w: number; align?: "right" | "center"; value: (r: StockCardLine) => string };

const COLUMNS: Col[] = [
    { label: "Transaction Type", w: 0.13, value: (r) => r.transactionType ?? "" },
    { label: "Transaction No", w: 0.15, value: (r) => r.transactionNo ?? "" },
    { label: "Transaction Date", w: 0.08, align: "center", value: (r) => slashDate(r.transactionDate) },
    { label: "Batch No", w: 0.1, value: (r) => r.batchNo ?? "" },
    { label: "Lot No", w: 0.06, value: (r) => r.lotNo ?? "" },
    { label: "Quantity Received", w: 0.09, align: "right", value: (r) => qty(r.receivedQty) },
    { label: "Quantity Issued", w: 0.09, align: "right", value: (r) => qty(r.issuedQty) },
    { label: "AdjustmentQty", w: 0.08, align: "right", value: (r) => qty(r.adjustmentQty) },
    { label: "Contract No", w: 0.22, value: (r) => r.contractNo ?? "" },
];

export function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
}

export function slashDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.split("-");
    return `${m}/${d}/${y}`;
}

async function loadSeal(maxSize: number): Promise<string | null> {
    try {
        const response = await fetch(DOH_SEAL_SRC);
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

type Section = { warehouse: string; product: string; rows: StockCardLine[] };

function sections(rows: StockCardLine[]): Section[] {
    const out: Section[] = [];
    for (const r of rows) {
        const warehouse = r.warehouseName ?? "";
        const product = [r.productCode, r.productDesc].filter(Boolean).join(" - ");
        const last = out[out.length - 1];
        if (!last || last.warehouse !== warehouse || last.product !== product) out.push({ warehouse, product, rows: [r] });
        else last.rows.push(r);
    }
    return out;
}

export async function downloadStockCardPdf({
    rows,
    fromDate,
    toDate,
    mode = "save",
}: {
    rows: StockCardLine[];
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

    const MARGIN = 8;
    const tableWidth = pageWidth - MARGIN * 2;
    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    COLUMNS.forEach((c, i) => {
        columnStyles[i] = { cellWidth: c.w * tableWidth, halign: c.align ?? "left" };
    });
    const head = [COLUMNS.map((c) => ({ content: c.label, styles: { halign: (c.align ?? "left") as "right" | "center" | "left" } }))];

    sections(rows).forEach((section, index) => {
        if (index > 0) doc.addPage();

        if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 9, 6, 18, 18);
        doc.setTextColor(0);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(8.5);
        doc.text("Stock Card", pageWidth / 2, 30, { align: "center" });
        doc.setFont("helvetica", "normal");
        doc.setFontSize(6.5);
        doc.text(`From: ${slashDate(fromDate)} To: ${slashDate(toDate)}`, pageWidth / 2, 34.5, { align: "center" });

        doc.setFontSize(7);
        const lines: Array<[string, string]> = [
            ["Warehouse:", section.warehouse],
            ["Product:", section.product],
        ];
        let y = 40;
        for (const [label, value] of lines) {
            doc.setFont("helvetica", "bold");
            doc.text(label, MARGIN, y);
            doc.setFont("helvetica", "normal");
            const wrapped = doc.splitTextToSize(value, tableWidth - doc.getTextWidth(label) - 2) as string[];
            doc.text(wrapped, MARGIN + doc.getTextWidth(label) + 1.5, y);
            y += 3.5 * wrapped.length;
        }

        autoTable(doc, {
            startY: y,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            columnStyles,
            theme: "grid",
            head,
            body: section.rows.map((r) => COLUMNS.map((c) => c.value(r))),
            styles: {
                fontSize: 6,
                cellPadding: { top: 0.9, bottom: 0.9, left: 0.8, right: 0.8 },
                textColor: 0,
                lineColor: 0,
                lineWidth: 0.2,
                overflow: "linebreak",
                valign: "top",
            },
            headStyles: { fontStyle: "bold", fontSize: 6, fillColor: [255, 255, 255], textColor: 0, valign: "top", overflow: "linebreak" },
        });
    });

    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 5, { align: "right" });
    }

    const now = new Date();
    const fileName = `stock-card_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
