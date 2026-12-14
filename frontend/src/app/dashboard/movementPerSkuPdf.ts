import { DOH_SEAL_SRC } from "@/lib/assets";
import type { MovementPerSkuLine } from "@/lib/api";

type Col = { label: string; w: number; align?: "right" | "center"; value: (r: MovementPerSkuLine) => string };

const COLUMNS: Col[] = [
    { label: "Date", w: 0.08, align: "center", value: (r) => slashDate(r.transactionDate) },
    { label: "Quantity Received", w: 0.09, align: "right", value: (r) => qty(r.receivedQty) },
    { label: "Quantity Issued", w: 0.09, align: "right", value: (r) => qty(r.issuedQty) },
    { label: "Adjustment Qty", w: 0.08, align: "right", value: (r) => qty(r.adjustmentQty) },
    { label: "Dispose Qty", w: 0.07, align: "right", value: (r) => qty(r.disposeQty) },
    { label: "Balance Qty", w: 0.09, align: "right", value: (r) => qty(r.balanceQty) },
    { label: "Stock Value", w: 0.11, align: "right", value: (r) => money(r.stockValue) },
    { label: "Transaction No", w: 0.17, value: (r) => r.transactionNo ?? "" },
    { label: "Against Name", w: 0.22, value: (r) => r.againstName ?? "" },
];

export function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
}

export function money(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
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

export type SkuSection = { key: string; rows: MovementPerSkuLine[] };

export function sectionKey(r: MovementPerSkuLine): string {
    return [r.warehouseName, r.productCode, r.batchNo, r.sourceDocNo, r.bin, r.qcStatus].join("|");
}

export function skuSections(rows: MovementPerSkuLine[]): SkuSection[] {
    const out: SkuSection[] = [];
    for (const r of rows) {
        const key = sectionKey(r);
        const last = out[out.length - 1];
        if (!last || last.key !== key) out.push({ key, rows: [r] });
        else last.rows.push(r);
    }
    return out;
}

export function sectionHeader(rows: MovementPerSkuLine[]) {
    const first = rows[0];
    const lastWithCost = [...rows].reverse().find((r) => r.unitCost !== 0);
    return {
        warehouse: first.warehouseName ?? "",
        sku: first.productCode ?? "",
        description: first.productDesc ?? "",
        uom: first.uom ?? "",
        unitCost: lastWithCost ? lastWithCost.unitCost : 0,
        batch: first.batchNo ?? "",
        expiry: rows.find((r) => r.expiryDate)?.expiryDate ?? null,
        endUser: rows.find((r) => r.endUser)?.endUser ?? "",
        bin: first.bin ?? "",
        sourceDoc: first.sourceDocNo ?? "",
        qc: first.qcStatus && first.qcStatus !== "QC Passed" ? first.qcStatus : "",
    };
}

export async function downloadMovementPerSkuPdf({
    rows,
    mode = "save",
}: {
    rows: MovementPerSkuLine[];
    mode?: "save" | "print";
}): Promise<void> {
    const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
    const autoTable = autoTableModule.default;

    const doc = new jsPDF({ orientation: "portrait", unit: "mm", format: "a4" });
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const seal = await loadSeal(200);

    const MARGIN = 10;
    const tableWidth = pageWidth - MARGIN * 2;
    const rightX = MARGIN + tableWidth * 0.55;
    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    COLUMNS.forEach((c, i) => {
        columnStyles[i] = { cellWidth: c.w * tableWidth, halign: c.align ?? "left" };
    });
    const head = [COLUMNS.map((c) => ({ content: c.label, styles: { halign: "center" as const } }))];

    function field(label: string, value: string, x: number, y: number, width: number): number {
        doc.setFont("helvetica", "bold");
        doc.text(label, x, y);
        const lw = doc.getTextWidth(label) + 1.5;
        doc.setFont("helvetica", "normal");
        const wrapped = doc.splitTextToSize(value, width - lw) as string[];
        doc.text(wrapped, x + lw, y);
        return y + 4 * Math.max(1, wrapped.length);
    }

    skuSections(rows).forEach((section, index) => {
        if (index > 0) doc.addPage();
        const h = sectionHeader(section.rows);

        doc.setTextColor(0);
        doc.setDrawColor(0);
        doc.setLineWidth(0.3);
        doc.rect(pageWidth - MARGIN - 28, 8, 28, 5.5);
        doc.setFont("helvetica", "italic");
        doc.setFontSize(7);
        doc.text("Annex 6B", pageWidth - MARGIN - 14, 11.8, { align: "center" });

        if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 9, 6, 18, 18);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(8.5);
        doc.text("MOVEMENT PER SKU", pageWidth / 2, 30, { align: "center" });
        doc.setFontSize(7.5);
        doc.text(h.warehouse, pageWidth / 2, 37, { align: "center" });

        doc.setFontSize(6.5);
        const leftWidth = rightX - MARGIN - 4;
        const rightWidth = pageWidth - MARGIN - rightX;
        let yl = 45;
        yl = field("Stock Keeping Unit (SKU) Code:", h.sku, MARGIN, yl, leftWidth);
        yl = field("Item Description:", h.description, MARGIN, yl, leftWidth);
        yl = field("Unit of Measure:", h.uom, MARGIN, yl, leftWidth);
        yl = field("Bin / Ref Doc:", [h.bin, h.sourceDoc, h.qc].filter(Boolean).join(" / "), MARGIN, yl, leftWidth);
        let yr = 45;
        yr = field("Unit Cost:", money(h.unitCost), rightX, yr, rightWidth);
        yr = field("Batch/ Lot No :", h.batch, rightX, yr, rightWidth);
        yr = field("Expiration Date :", slashDate(h.expiry), rightX, yr, rightWidth);
        yr = field("End User(s):", h.endUser, rightX, yr, rightWidth);

        autoTable(doc, {
            startY: Math.max(yl, yr) + 2,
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
            headStyles: { fontStyle: "bold", fontSize: 6, fillColor: [255, 255, 255], textColor: 0, valign: "middle", overflow: "linebreak" },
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
    const fileName = `movement-per-sku_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
