import { DOH_SEAL_SRC } from "@/lib/assets";
import type { StockAvailabilityLine } from "@/lib/api";

export function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
}

export function mos(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

export function slashDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.slice(0, 10).split("-");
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

type Cell = string | { content: string; colSpan?: number; styles: Record<string, unknown> };

const LABELS = ["S.N.", "Product Description", "UOM", "Consumption", "AMC", "Stock On Hand", "MOS"];
const WIDTHS = [0.06, 0.34, 0.1, 0.13, 0.12, 0.15, 0.1];
const RIGHT = [0, 3, 4, 5, 6];
const CENTER = [2];

function warehouseBody(rows: StockAvailabilityLine[]): Cell[][] {
    const body: Cell[][] = [];
    let i = 0;
    let n = 0;
    while (i < rows.length) {
        const group = rows[i].productGroup;
        body.push([{ content: group ?? "", colSpan: LABELS.length, styles: { fontStyle: "bold", halign: "left", fillColor: [217, 217, 217] } }]);
        while (i < rows.length && rows[i].productGroup === group) {
            const r = rows[i++];
            body.push([String(++n), r.productDesc ?? "", r.uom ?? "", qty(r.consumption), qty(r.amc), mos(r.stockOnHand), mos(r.mos ?? 0)]);
        }
    }
    return body;
}

export async function downloadStockAvailabilityPdf({
    rows,
    extractedOn,
    fiscalYear,
    quarter,
    mode = "save",
}: {
    rows: StockAvailabilityLine[];
    extractedOn: string | null;
    fiscalYear: string;
    quarter: number;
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

    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    WIDTHS.forEach((w, i) => {
        columnStyles[i] = { cellWidth: w * tableWidth, halign: RIGHT.includes(i) ? "right" : CENTER.includes(i) ? "center" : "left" };
    });
    const styles = {
        fontSize: 7,
        cellPadding: { top: 1, bottom: 1, left: 1, right: 1 },
        textColor: 0,
        lineColor: 0,
        lineWidth: 0.2,
        overflow: "linebreak" as const,
        valign: "top" as const,
    };

    let i = 0;
    let first = true;
    while (i < rows.length) {
        const wh = rows[i].warehouseCode;
        const q = rows[i].quarter;
        const block: StockAvailabilityLine[] = [];
        while (i < rows.length && rows[i].warehouseCode === wh && rows[i].quarter === q) block.push(rows[i++]);
        const f = block[0];

        if (!first) doc.addPage();
        first = false;
        doc.setTextColor(0);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(7);
        doc.text(`Report Extracted Date: ${slashDate(extractedOn)}`, MARGIN, 12);
        if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 10, 8, 20, 20);
        doc.setFontSize(9);
        doc.text("Stock Availability & Consumption Report", pageWidth / 2, 34, { align: "center" });

        const header: [string, string | null][] = [
            ["FY :", fiscalYear],
            ["Quarter :", String(f.quarter || quarter)],
            ["Region :", f.region],
            ["Province :", f.province],
            ["City/Municipality:", f.city],
            ["Central Warehouse Name:", f.office],
            ["Warehouse Name:", `${f.warehouseCode ?? ""} [${f.warehouse ?? ""}]`],
        ];
        let y = 40;
        doc.setFontSize(7);
        for (const [k, v] of header) {
            doc.setFont("helvetica", "bold");
            doc.text(k, MARGIN, y);
            const kw = doc.getTextWidth(k + " ");
            doc.setFont("helvetica", "normal");
            doc.text(v ?? "", MARGIN + kw, y);
            y += 3.8;
        }

        autoTable(doc, {
            startY: y,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            columnStyles,
            theme: "grid",
            head: [LABELS.map((content, c) => ({
                content,
                styles: { halign: (RIGHT.includes(c) && c > 0 ? "right" : CENTER.includes(c) ? "center" : "left") as "right" | "center" | "left" },
            }))],
            body: warehouseBody(block),
            styles,
            headStyles: { fontStyle: "bold", fontSize: 7, fillColor: false, textColor: 0, valign: "middle", overflow: "linebreak" },
            bodyStyles: { fillColor: false },
        });
    }

    const pageCount = doc.getNumberOfPages();
    for (let p = 1; p <= pageCount; p++) {
        doc.setPage(p);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${p} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 5, { align: "right" });
    }

    const fileName = `stock-availability-consumption_${fiscalYear.replace("/", "-")}Q${quarter}_${new Date().toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
