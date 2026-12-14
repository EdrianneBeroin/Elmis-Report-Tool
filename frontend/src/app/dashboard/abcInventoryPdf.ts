import { DOH_SEAL_SRC } from "@/lib/assets";
import type { AbcInventoryLine } from "@/lib/api";

type Num = "stockBalance" | "qcPending" | "qcPassed" | "qcFailed" | "quarantine" | "disposed" | "damaged" | "reserved" | "available";
type Col = { label: string; w: number; align?: "right" | "center"; value: (r: AbcInventoryLine) => string; sum?: Num };

const COLUMNS: Col[] = [
    { label: "Product Code", w: 0.055, value: (r) => r.productCode ?? "" },
    { label: "Product Description", w: 0.16, value: (r) => r.productDesc ?? "" },
    { label: "Batch No", w: 0.075, value: (r) => r.batchNo ?? "" },
    { label: "Expiry Date", w: 0.06, align: "center", value: (r) => slashDate(r.expiryDate) },
    { label: "Programme Name", w: 0.13, value: (r) => r.programmeName ?? "" },
    { label: "Stock Balance", w: 0.06, align: "right", value: (r) => qty(r.stockBalance), sum: "stockBalance" },
    { label: "Default UOM", w: 0.055, align: "center", value: (r) => r.uom ?? "" },
    { label: "QC Pending Quantity", w: 0.055, align: "right", value: (r) => qty(r.qcPending), sum: "qcPending" },
    { label: "QC Passed Quantity", w: 0.055, align: "right", value: (r) => qty(r.qcPassed), sum: "qcPassed" },
    { label: "QC Failed Quantity", w: 0.05, align: "right", value: (r) => qty(r.qcFailed), sum: "qcFailed" },
    { label: "Quarantine Quantity", w: 0.055, align: "right", value: (r) => qty(r.quarantine), sum: "quarantine" },
    { label: "Dispose Quantity", w: 0.05, align: "right", value: (r) => qty(r.disposed), sum: "disposed" },
    { label: "Damaged Quantity", w: 0.05, align: "right", value: (r) => qty(r.damaged), sum: "damaged" },
    { label: "Reserved Quantity", w: 0.05, align: "right", value: (r) => qty(r.reserved), sum: "reserved" },
    { label: "Quantity Available for Allocation", w: 0.05, align: "right", value: (r) => qty(r.available), sum: "available" },
];
const TOTAL_LABEL_SPAN = 5;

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

type Section = { region: string; province: string; lgu: string; warehouse: string; rows: AbcInventoryLine[] };

function sections(rows: AbcInventoryLine[]): Section[] {
    const out: Section[] = [];
    for (const r of rows) {
        const key = [r.region ?? "", r.province ?? "", r.lgu ?? "", r.warehouseName ?? ""];
        const last = out[out.length - 1];
        if (!last || [last.region, last.province, last.lgu, last.warehouse].join("|") !== key.join("|")) {
            out.push({ region: key[0], province: key[1], lgu: key[2], warehouse: key[3], rows: [r] });
        } else {
            last.rows.push(r);
        }
    }
    return out;
}

type BodyCell = string | { content: string; colSpan?: number; styles?: { fontStyle?: "bold"; halign?: "right" } };

function bodyRows(rows: AbcInventoryLine[]): BodyCell[][] {
    const body: BodyCell[][] = [];
    let i = 0;
    while (i < rows.length) {
        const code = rows[i].productCode;
        const group: AbcInventoryLine[] = [];
        while (i < rows.length && rows[i].productCode === code) group.push(rows[i++]);
        for (const r of group) body.push(COLUMNS.map((c) => c.value(r)));
        const bold = { fontStyle: "bold" as const };
        body.push([
            { content: "Product Total:", colSpan: TOTAL_LABEL_SPAN, styles: { ...bold, halign: "right" as const } },
            ...COLUMNS.slice(TOTAL_LABEL_SPAN).map((c) => ({
                content: c.sum ? qty(group.reduce((s, r) => s + r[c.sum as Num], 0)) : "",
                styles: bold,
            })),
        ]);
    }
    return body;
}

export async function downloadAbcInventoryPdf({
    rows,
    mode = "save",
}: {
    rows: AbcInventoryLine[];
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
        doc.setFontSize(8);
        doc.text("ABC Inventory Report", pageWidth / 2, 31, { align: "center" });

        const lines: Array<[string, string]> = [
            ["Region:", section.region],
            ["Province:", section.province],
            ["City/Municipality:", section.lgu],
            ["Warehouse:", section.warehouse],
        ];
        const boxTop = 34;
        const lineHeight = 3.6;
        doc.setFontSize(6);
        lines.forEach(([label, value], n) => {
            const y = boxTop + 3.5 + n * lineHeight;
            doc.setFont("helvetica", "bold");
            doc.text(label, MARGIN + 1.5, y);
            doc.setFont("helvetica", "normal");
            doc.text(value, MARGIN + 1.5 + doc.getTextWidth(label) + 1, y);
        });
        const boxHeight = lines.length * lineHeight + 2;
        doc.setDrawColor(0);
        doc.setLineWidth(0.2);
        doc.rect(MARGIN, boxTop, tableWidth, boxHeight);

        autoTable(doc, {
            startY: boxTop + boxHeight,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            columnStyles,
            theme: "grid",
            head,
            body: bodyRows(section.rows),
            styles: {
                fontSize: 5,
                cellPadding: { top: 0.9, bottom: 0.9, left: 0.6, right: 0.6 },
                textColor: 0,
                lineColor: 0,
                lineWidth: 0.2,
                overflow: "linebreak",
                valign: "top",
            },
            headStyles: { fontStyle: "bold", fontSize: 5, fillColor: [255, 255, 255], textColor: 0, valign: "top", overflow: "linebreak" },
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
    const fileName = `abc-inventory_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
