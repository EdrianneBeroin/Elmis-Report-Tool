import type { CommodityIssueSummaryLine } from "@/lib/api";

// PDF / Print for Commodity Issue Summary, laid out like the old ERP print (landscape A4):
// extracted date top left, seal in the middle, underlined bold title, the period,
// then the location block (Region, Province, City/Municipality, Central Warehouse Name)
// and one fully gridded table per central warehouse (the office of the issuing warehouse).
// Widths ("w" = share of the table width) measured off the old print.

const COLUMNS: Array<{ label: string; w: number; align?: "right" | "center"; value: (r: CommodityIssueSummaryLine, sn: number) => string }> = [
    { label: "S.N.", w: 0.025, align: "right", value: (_r, sn) => String(sn) },
    { label: "Issue Type", w: 0.083, value: (r) => r.issueType ?? "" },
    { label: "Commodity Issue No", w: 0.06, value: (r) => r.issueNo ?? "" },
    { label: "Commodity Issued Date", w: 0.058, value: (r) => slashDate(r.issuedDate) },
    { label: "PTR No", w: 0.066, value: (r) => r.ptrNo ?? "" },
    { label: "RIS No", w: 0.066, value: (r) => r.risNo ?? "" },
    { label: "Issuing From", w: 0.146, value: (r) => r.issuingFrom ?? "" },
    { label: "Recieved By", w: 0.136, value: (r) => r.receivedBy ?? "" },
    { label: "Description", w: 0.103, value: (r) => r.description ?? "" },
    { label: "Name", w: 0.074, value: (r) => r.name ?? "" },
    { label: "Contact Number", w: 0.04, value: (r) => r.contactNumber ?? "" },
    { label: "Total Weight [kg]", w: 0.04, align: "right", value: (r) => weight(r.totalWeight) },
    { label: "Transporter", w: 0.067, value: (r) => r.transporter ?? "" },
    { label: "Status", w: 0.036, value: (r) => r.status ?? "" },
];

// 0 -> "0.00", like the old print.
export function weight(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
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

// Rows arrive sorted by central warehouse, then date. One section per central warehouse.
function sections(rows: CommodityIssueSummaryLine[]): Array<{ first: CommodityIssueSummaryLine; rows: CommodityIssueSummaryLine[] }> {
    const out: Array<{ first: CommodityIssueSummaryLine; rows: CommodityIssueSummaryLine[] }> = [];
    for (const r of rows) {
        const last = out[out.length - 1];
        if (!last || last.first.centralWarehouseName !== r.centralWarehouseName) out.push({ first: r, rows: [r] });
        else last.rows.push(r);
    }
    return out;
}

export async function downloadCommodityIssueSummaryPdf({
    rows,
    fromDate,
    toDate,
    mode = "save",
}: {
    rows: CommodityIssueSummaryLine[];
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

    const MARGIN = 12;
    const tableWidth = pageWidth - MARGIN * 2;
    const columnStyles: Record<number, { cellWidth: number; halign?: "right" | "center" | "left" }> = {};
    COLUMNS.forEach((c, i) => {
        columnStyles[i] = { cellWidth: c.w * tableWidth, halign: c.align ?? "left" };
    });

    const now = new Date();
    const pad = (n: number) => String(n).padStart(2, "0");
    const extracted = `${pad(now.getMonth() + 1)}/${pad(now.getDate())}/${now.getFullYear()}`;

    sections(rows).forEach((section, index) => {
        if (index > 0) doc.addPage();
        const f = section.first;

        // 1. Header, like the old print.
        doc.setTextColor(0);
        doc.setFontSize(7);
        doc.setFont("helvetica", "bold");
        doc.text("Report Extracted Date :", MARGIN, 12);
        doc.setFont("helvetica", "normal");
        doc.text(extracted, MARGIN + 31, 12);
        if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 8, 8, 16, 16);

        doc.setFontSize(10);
        doc.setFont("helvetica", "bold");
        const title = "Commodity Issue Summary";
        doc.text(title, pageWidth / 2, 32, { align: "center" });
        const tw = doc.getTextWidth(title);
        doc.setLineWidth(0.3);
        doc.line(pageWidth / 2 - tw / 2, 33, pageWidth / 2 + tw / 2, 33);
        doc.setFontSize(7.5);
        doc.text(f.centralWarehouseName ?? "", pageWidth / 2, 38, { align: "center" });
        doc.setFont("helvetica", "normal");
        doc.setFontSize(7);
        doc.text(`From :  ${slashDate(fromDate)}      To :  ${slashDate(toDate)}`, pageWidth / 2, 43, { align: "center" });

        const labels: Array<[string, string]> = [
            ["Region :", f.region ?? ""],
            ["Province :", f.province ?? ""],
            ["City/Municipality :", f.city ?? ""],
            ["Central Warehouse Name :", f.centralWarehouseName ?? ""],
        ];
        let y = 51;
        for (const [label, value] of labels) {
            doc.setFont("helvetica", "bold");
            doc.text(label, MARGIN, y);
            doc.setFont("helvetica", "normal");
            doc.text(value, MARGIN + doc.getTextWidth(label) + 1, y);
            y += 4.5;
        }

        // 2. The table: fully gridded, like the old print.
        autoTable(doc, {
            startY: y,
            margin: { left: MARGIN, right: MARGIN, bottom: 14 },
            tableWidth,
            columnStyles,
            theme: "grid",
            head: [COLUMNS.map((c) => ({ content: c.label, styles: { halign: "center" as const } }))],
            body: section.rows.map((r, i) => COLUMNS.map((c) => c.value(r, i + 1))),
            styles: {
                fontSize: 5.5,
                cellPadding: { top: 1.1, bottom: 1.1, left: 0.8, right: 0.8 },
                textColor: 0,
                lineColor: 0,
                lineWidth: 0.2,
                overflow: "linebreak",
                valign: "middle",
            },
            headStyles: { fontStyle: "bold", fontSize: 5.8, fillColor: [255, 255, 255], textColor: 0 },
        });
    });

    // 3. Page numbers.
    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - MARGIN, pageHeight - 6, { align: "right" });
    }

    const fileName = `commodity-issue-summary_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
