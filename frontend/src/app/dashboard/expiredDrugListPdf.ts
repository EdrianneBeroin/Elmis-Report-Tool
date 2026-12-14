import { DOH_SEAL_SRC } from "@/lib/assets";
import type { ExpiredDrugListLine } from "@/lib/api";


export function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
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

type Cell = string | { content: string; styles: { fontStyle: "bold" } };

const LABELS = ["S.N.", "Product Description", "Batch Number", "Expiry Date", "VVM Stage", "QC Status", "Quantity Expired", "UOM", "PO Number"];
const WIDTHS = [0.05, 0.25, 0.11, 0.08, 0.07, 0.08, 0.1, 0.1, 0.16];
const RIGHT = [0, 6];
const CENTER = [2, 3, 4, 5];

function warehouseBody(rows: ExpiredDrugListLine[]): Cell[][] {
    const b = (content: string): Cell => ({ content, styles: { fontStyle: "bold" } });
    const body: Cell[][] = [];
    let i = 0;
    let n = 0;
    while (i < rows.length) {
        const product = rows[i].productDesc;
        let total = 0;
        while (i < rows.length && rows[i].productDesc === product) {
            const r = rows[i++];
            total += r.qtyExpired;
            body.push([String(++n), r.productDesc ?? "", r.batchNo ?? "", slashDate(r.expiryDate), r.vvmStage ?? "",
            r.qcStatus ?? "", qty(r.qtyExpired), r.uom ?? "", r.poNumber ?? ""]);
        }
        body.push(["", b("Product Total:"), "", "", "", "", b(qty(total)), "", ""]);
    }
    return body;
}

export async function downloadExpiredDrugListPdf({
    rows,
    extractedOn,
    mode = "save",
}: {
    rows: ExpiredDrugListLine[];
    extractedOn: string | null;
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
    WIDTHS.forEach((w, i) => {
        columnStyles[i] = { cellWidth: w * tableWidth, halign: RIGHT.includes(i) ? "right" : CENTER.includes(i) ? "center" : "left" };
    });
    const styles = {
        fontSize: 6,
        cellPadding: { top: 0.9, bottom: 0.9, left: 0.8, right: 0.8 },
        textColor: 0,
        lineColor: 0,
        lineWidth: 0.2,
        overflow: "linebreak" as const,
        valign: "top" as const,
    };

    doc.setTextColor(0);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(6.5);
    doc.text("Report Extracted Date :", MARGIN, 10);
    doc.setFont("helvetica", "normal");
    doc.text(slashDate(extractedOn), MARGIN + 26, 10);
    if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 9, 8, 18, 18);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.5);
    doc.text("Expired Drug List", pageWidth / 2, 32, { align: "center" });

    let y = 36;
    let i = 0;
    while (i < rows.length) {
        const wh = rows[i].warehouse;
        const block: ExpiredDrugListLine[] = [];
        while (i < rows.length && rows[i].warehouse === wh) block.push(rows[i++]);
        const first = block[0];

        if (y > pageHeight - 40) {
            doc.addPage();
            y = 10;
        }
        const header: [string, string | null][] = [
            ["Region:", first.region],
            ["Province:", first.province],
            ["City/Municipality:", first.city],
            ["Health Facility:", first.healthFacility],
            ["Warehouse:", first.warehouse],
        ];
        autoTable(doc, {
            startY: y,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            theme: "plain",
            body: [[{
                content: header.map(([k, v]) => `${k} ${v ?? ""}`).join("\n"),
                styles: { fontStyle: "normal" as const },
            }]],
            styles: { ...styles, lineWidth: 0.2, lineColor: 0 },
            tableLineWidth: 0.2,
            tableLineColor: 0,
            didParseCell: (d) => {
                d.cell.styles.fontStyle = "normal";
            },
            willDrawCell: (d) => {
                const lines = header;
                const x = d.cell.x + 0.8;
                let ty = d.cell.y + 2.6;
                d.doc.setFontSize(6);
                for (const [k, v] of lines) {
                    d.doc.setFont("helvetica", "bold");
                    d.doc.text(k, x, ty);
                    const kw = d.doc.getTextWidth(k + " ");
                    d.doc.setFont("helvetica", "normal");
                    d.doc.text(v ?? "", x + kw, ty);
                    ty += 2.5;
                }
                d.cell.text = [];
            },
        });
        const afterHeader = (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY;

        autoTable(doc, {
            startY: afterHeader,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            columnStyles,
            theme: "grid",
            head: [LABELS.map((content, c) => ({
                content,
                styles: { halign: (RIGHT.includes(c) ? "right" : CENTER.includes(c) ? "center" : "left") as "right" | "center" | "left" },
            }))],
            body: warehouseBody(block),
            styles,
            headStyles: { fontStyle: "bold", fontSize: 6, fillColor: false, textColor: 0, valign: "top", overflow: "linebreak" },
            bodyStyles: { fillColor: false },
        });
        y = (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY + 6;
    }

    const pageCount = doc.getNumberOfPages();
    for (let p = 1; p <= pageCount; p++) {
        doc.setPage(p);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${p} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 5, { align: "right" });
    }

    const fileName = `expired-drug-list_${new Date().toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
