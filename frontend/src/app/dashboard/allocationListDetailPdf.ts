import { DOH_SEAL_SRC } from "@/lib/assets";
import type { AllocationListDetailLine, AllocationListDetailTotals } from "@/lib/api";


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

const LABELS = ["S.N.", "Allocation List No", "Posted Date", "Receiving Warehouse", "Product Code", "Product Description", "UOM",
    "Programme", "Allocated Qty", "Issue No", "Issued Qty", "Receipt No", "Received Qty", "Movement Status"];
const WIDTHS = [0.035, 0.1, 0.055, 0.11, 0.05, 0.12, 0.04, 0.055, 0.06, 0.095, 0.06, 0.1, 0.06, 0.06];
const RIGHT = [0, 8, 10, 12];
const CENTER = [2, 6];

function warehouseBody(rows: AllocationListDetailLine[], start: number): { body: Cell[][]; n: number } {
    const b = (content: string): Cell => ({ content, styles: { fontStyle: "bold" } });
    const body: Cell[][] = [];
    let i = 0;
    let n = start;
    while (i < rows.length) {
        const doc = rows[i].allocationNo;
        let alloc = 0;
        let issued = 0;
        let received = 0;
        while (i < rows.length && rows[i].allocationNo === doc) {
            const r = rows[i++];
            alloc += r.allocatedQty;
            issued += r.issuedQty ?? 0;
            received += r.receivedQty ?? 0;
            body.push([String(++n), r.allocationNo ?? "", slashDate(r.postedDate), r.receivingWarehouse ?? "", r.productCode ?? "",
                r.productDesc ?? "", r.uom ?? "", r.programmeCode ?? "", qty(r.allocatedQty), r.issueNo ?? "", qty(r.issuedQty),
                r.receiptNo ?? "", qty(r.receivedQty), r.movementStatus ?? ""]);
        }
        body.push(["", b(`Total ${doc ?? ""}`), "", "", "", "", "", "", b(qty(alloc)), "", b(qty(issued)), "", b(qty(received)), ""]);
    }
    return { body, n };
}

export async function downloadAllocationListDetailPdf({
    rows,
    extractedOn,
    period,
    totals,
    mode = "save",
}: {
    rows: AllocationListDetailLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    totals: AllocationListDetailTotals;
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
    if (period) {
        doc.setFont("helvetica", "bold");
        doc.text("Posted Date :", MARGIN, 14);
        doc.setFont("helvetica", "normal");
        doc.text(`${slashDate(period.fromDate)} to ${slashDate(period.toDate)}`, MARGIN + 26, 14);
    }
    if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 9, 6, 18, 18);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.5);
    doc.text("Allocation List Detail Report", pageWidth / 2, 29, { align: "center" });

    let y = 33;
    let i = 0;
    let n = 0;
    while (i < rows.length) {
        const wh = rows[i].issuingWarehouse;
        const block: AllocationListDetailLine[] = [];
        while (i < rows.length && rows[i].issuingWarehouse === wh) block.push(rows[i++]);
        const first = block[0];

        if (y > pageHeight - 35) {
            doc.addPage();
            y = 10;
        }
        const header: [string, string | null][] = [
            ["Region:", first.region],
            ["Province:", first.province],
            ["City/Municipality:", first.city],
            ["Office:", first.office],
            ["Issuing Warehouse:", first.issuingWarehouse],
        ];
        autoTable(doc, {
            startY: y,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            theme: "plain",
            body: [[{ content: header.map(([k, v]) => `${k} ${v ?? ""}`).join("\n") }]],
            styles: { ...styles, lineWidth: 0.2, lineColor: 0 },
            tableLineWidth: 0.2,
            tableLineColor: 0,
            willDrawCell: (d) => {
                const x = d.cell.x + 0.8;
                let ty = d.cell.y + 2.6;
                d.doc.setFontSize(6);
                for (const [k, v] of header) {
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

        const part = warehouseBody(block, n);
        n = part.n;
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
            body: part.body,
            styles,
            headStyles: { fontStyle: "bold", fontSize: 6, fillColor: false, textColor: 0, valign: "top", overflow: "linebreak" },
            bodyStyles: { fillColor: false },
        });
        y = (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY + 6;
    }

    if (rows.length > 0) {
        if (y > pageHeight - 20) {
            doc.addPage();
            y = 10;
        }
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "bold");
        doc.text(
            `Grand Total   Allocated: ${qty(totals.allocated)}   Issued: ${qty(totals.issued)}   Received: ${qty(totals.received)}`,
            MARGIN,
            y
        );
    }

    const pageCount = doc.getNumberOfPages();
    for (let p = 1; p <= pageCount; p++) {
        doc.setPage(p);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${p} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 5, { align: "right" });
    }

    const fileName = `allocation-list-detail_${new Date().toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
