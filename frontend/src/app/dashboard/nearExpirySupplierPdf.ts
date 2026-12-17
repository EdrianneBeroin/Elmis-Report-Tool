import { NEAR_EXPIRY_BUCKETS, type NearExpirySupplierLine } from "@/lib/api";


export function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
}

export function money(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

export function slashDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.slice(0, 10).split("-");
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

type Cell = string | { content: string; styles: { fontStyle: "bold" } };

const LABELS = ["S.N.", "Product Code", "Product Description", "Batch No", "Expiry Date", "Programme",
    ...NEAR_EXPIRY_BUCKETS.map((b) => `${b} Months`), "Stock Balance", "UOM", "Unit Cost", "Total Value", "PO Number",
    "Manufacturer", "Supplier"];
const WIDTHS = [0.025, 0.045, 0.115, 0.055, 0.045, 0.045, 0.04, 0.04, 0.04, 0.04, 0.04, 0.04, 0.04, 0.045, 0.035, 0.045,
    0.055, 0.065, 0.07, 0.075];
const RIGHT = [0, 6, 7, 8, 9, 10, 11, 12, 13, 15, 16];
const CENTER = [3, 4, 5];

type Sum = { buckets: number[]; bal: number; value: number };
const emptySum = (): Sum => ({ buckets: NEAR_EXPIRY_BUCKETS.map(() => 0), bal: 0, value: 0 });
function add(s: Sum, r: NearExpirySupplierLine) {
    const i = NEAR_EXPIRY_BUCKETS.indexOf(r.bucket as (typeof NEAR_EXPIRY_BUCKETS)[number]);
    if (i >= 0) s.buckets[i] += r.stockBalance;
    s.bal += r.stockBalance;
    s.value += r.totalValue;
}
function sumRow(label: string, s: Sum): Cell[] {
    const b = (content: string): Cell => ({ content, styles: { fontStyle: "bold" } });
    return ["", "", b(label), "", "", "", ...s.buckets.map((v) => (v ? b(qty(v)) : "")), b(qty(s.bal)), "", "", b(money(s.value)), "", "", ""];
}

function warehouseBody(rows: NearExpirySupplierLine[], grand: Sum): Cell[][] {
    const body: Cell[][] = [];
    let i = 0;
    let n = 0;
    while (i < rows.length) {
        const product = rows[i].productDesc;
        const t = emptySum();
        while (i < rows.length && rows[i].productDesc === product) {
            const r = rows[i++];
            add(t, r);
            add(grand, r);
            body.push([String(++n), r.productCode ?? "", r.productDesc ?? "", r.batchNo ?? "", slashDate(r.expiryDate),
            r.programmeCode ?? "", ...NEAR_EXPIRY_BUCKETS.map((b) => (r.bucket === b ? qty(r.stockBalance) : "")),
            qty(r.stockBalance), r.uom ?? "", money(r.unitCost), money(r.totalValue), r.poNumber ?? "",
            r.manufacturerName ?? "", r.supplierName ?? ""]);
        }
        body.push(sumRow("Product Total:", t));
    }
    return body;
}

export async function downloadNearExpirySupplierPdf({
    rows,
    extractedOn,
    mode = "save",
}: {
    rows: NearExpirySupplierLine[];
    extractedOn: string | null;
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
    const finalY = () => (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY;

    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    WIDTHS.forEach((w, i) => {
        columnStyles[i] = { cellWidth: w * tableWidth, halign: RIGHT.includes(i) ? "right" : CENTER.includes(i) ? "center" : "left" };
    });
    const styles = {
        fontSize: 5.5,
        cellPadding: { top: 0.8, bottom: 0.8, left: 0.7, right: 0.7 },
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
    if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 8, 6, 16, 16);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.5);
    doc.text("Near Expiry Report With Supplier", pageWidth / 2, 27, { align: "center" });
    doc.setFont("helvetica", "normal");
    doc.setFontSize(6);
    doc.text("Quantity in the column of the period in which the batch expires (e.g. 3 Months = expires in more than 1 and up to 3 months from today).",
        pageWidth / 2, 31, { align: "center" });

    const grand = emptySum();
    let y = 35;
    let i = 0;
    while (i < rows.length) {
        const wh = rows[i].warehouse;
        const block: NearExpirySupplierLine[] = [];
        while (i < rows.length && rows[i].warehouse === wh) block.push(rows[i++]);
        const first = block[0];
        if (y > pageHeight - 35) {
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
            body: [[header.map(([k, v]) => `${k} ${v ?? ""}`).join("\n")]],
            styles: { ...styles, fontSize: 6 },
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
        autoTable(doc, {
            startY: finalY(),
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            columnStyles,
            theme: "grid",
            head: [LABELS.map((content, c) => ({
                content,
                styles: { halign: (RIGHT.includes(c) ? "right" : CENTER.includes(c) ? "center" : "left") as "right" | "center" | "left" },
            }))],
            body: warehouseBody(block, grand),
            styles,
            headStyles: { fontStyle: "bold", fontSize: 5.5, fillColor: false, textColor: 0, valign: "top", overflow: "linebreak" },
            bodyStyles: { fillColor: false },
        });
        y = finalY() + 5;
    }

    if (rows.length > 0) {
        autoTable(doc, {
            startY: y,
            margin: { left: MARGIN, right: MARGIN, bottom: 12 },
            tableWidth,
            columnStyles,
            theme: "grid",
            body: [sumRow("Grand Total:", grand)],
            styles,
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

    const fileName = `near-expiry-with-supplier_${new Date().toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
