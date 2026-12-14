import { DOH_SEAL_SRC } from "@/lib/assets";
import type { QuarterlyStockOutDetailLine, QuarterlyStockOutSummaryLine } from "@/lib/api";

export function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
}

export function pct(part: number, whole: number): string {
    return whole > 0 ? `${((part / whole) * 100).toFixed(1)}%` : "";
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

type Cell = string | { content: string; styles: { fontStyle: "bold" } };

function summaryBody(rows: QuarterlyStockOutSummaryLine[]): Cell[][] {
    const body: Cell[][] = [];
    let i = 0;
    while (i < rows.length) {
        const code = rows[i].productCode;
        const group: QuarterlyStockOutSummaryLine[] = [];
        while (i < rows.length && rows[i].productCode === code) group.push(rows[i++]);
        for (const r of group) {
            body.push([r.productCode ?? "", r.productDesc ?? "", r.facilityType ?? "", qty(r.facilities), qty(r.reported),
            qty(r.stocked), qty(r.stockout), pct(r.stockout, r.reported)]);
        }
        const t = group.reduce((a, r) => ({ f: a.f + r.facilities, rep: a.rep + r.reported, s: a.s + r.stocked, o: a.o + r.stockout }), { f: 0, rep: 0, s: 0, o: 0 });
        const b = (content: string): Cell => ({ content, styles: { fontStyle: "bold" } });
        body.push([b(""), b(""), b("Product Total:"), b(qty(t.f)), b(qty(t.rep)), b(qty(t.s)), b(qty(t.o)), b(pct(t.o, t.rep))]);
    }
    const g = rows.reduce((a, r) => ({ f: a.f + r.facilities, rep: a.rep + r.reported, s: a.s + r.stocked, o: a.o + r.stockout }), { f: 0, rep: 0, s: 0, o: 0 });
    const b = (content: string): Cell => ({ content, styles: { fontStyle: "bold" } });
    body.push([b(""), b(""), b("Grand Total:"), b(qty(g.f)), b(qty(g.rep)), b(qty(g.s)), b(qty(g.o)), b(pct(g.o, g.rep))]);
    return body;
}

export async function downloadQuarterlyStockOutPdf({
    summary,
    detail,
    year,
    quarter,
    mode = "save",
}: {
    summary: QuarterlyStockOutSummaryLine[];
    detail: QuarterlyStockOutDetailLine[];
    year: string | null;
    quarter: number;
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

    if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 9, 6, 18, 18);
    doc.setTextColor(0);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.5);
    doc.text("QUARTERLY STOCK OUT REPORT", pageWidth / 2, 30, { align: "center" });
    doc.setFont("helvetica", "normal");
    doc.setFontSize(6.5);
    doc.text(`Year: ${year ?? ""}   Quarter: ${quarter}`, pageWidth / 2, 34.5, { align: "center" });
    doc.setFontSize(5.8);
    doc.text(
        "Facilities = health facilities carrying the product. Reported = facilities that submitted the quarterly count. " +
        "Stocked = reported with balance above 0. Stock-out = reported with balance 0. Stock-out % = Stock-out / Reported.",
        pageWidth / 2, 38.5, { align: "center", maxWidth: pageWidth - 16 }
    );

    const isSummary = summary.length > 0;
    const widths = isSummary ? [0.09, 0.33, 0.2, 0.07, 0.07, 0.07, 0.08, 0.09] : [0.09, 0.3, 0.17, 0.25, 0.1, 0.09];
    const right = isSummary ? [3, 4, 5, 6, 7] : [4];
    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    widths.forEach((w, i) => {
        columnStyles[i] = { cellWidth: w * tableWidth, halign: right.includes(i) ? "right" : "left" };
    });
    const labels = isSummary
        ? ["Product Code", "Product Description", "Health Facility Type", "Facilities", "Reported", "Stocked", "Stock-out", "Stock-out %"]
        : ["Product Code", "Product Description", "Health Facility Type", "Health Facility Name", "Stock Balance", "Status"];
    const body: Cell[][] = isSummary
        ? summaryBody(summary)
        : detail.map((r) => [r.productCode ?? "", r.productDesc ?? "", r.facilityType ?? "", r.facilityName ?? "", qty(r.stockBalance), r.status ?? ""]);

    autoTable(doc, {
        startY: 44,
        margin: { left: MARGIN, right: MARGIN, bottom: 12 },
        tableWidth,
        columnStyles,
        theme: "grid",
        head: [labels.map((content, i) => ({ content, styles: { halign: (right.includes(i) ? "right" : "left") as "right" | "left" } }))],
        body,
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

    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 5, { align: "right" });
    }

    const now = new Date();
    const fileName = `quarterly-stock-out_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
