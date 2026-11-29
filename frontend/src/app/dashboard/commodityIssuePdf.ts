import type { CommodityIssueLine } from "@/lib/api";

// PDF / Print for Commodity Issued Detail, laid out like the old ERP print (portrait A4):
// extracted date top left, seal in the middle, underlined bold title, the central warehouse, the period,
// then the location block and one boxed table per issuing warehouse.
// Inside the table: a bold product-group row, a product row "[code] description", then its issues.
// Widths ("w" = share of the table width) measured off the old print.

const COLUMNS: Array<{ label: string; w: number; align?: "right" | "center"; value: (r: CommodityIssueLine, sn: number) => string }> = [
    { label: "S.N.", w: 0.03, align: "right", value: (_r, sn) => String(sn) },
    { label: "Issue No.", w: 0.114, value: (r) => r.issueNo ?? "" },
    { label: "Unit", w: 0.068, align: "center", value: (r) => r.unit ?? "" },
    { label: "Issued Date", w: 0.105, align: "center", value: (r) => slashDate(r.issuedDate) },
    { label: "Unit Cost", w: 0.083, align: "right", value: (r) => money(r.unitCost) },
    { label: "Issued Quantity", w: 0.082, align: "right", value: (r) => qty(r.qty) },
    { label: "Total Amount", w: 0.086, align: "right", value: (r) => money(r.totalAmount) },
    { label: "Batch Number", w: 0.083, align: "center", value: (r) => r.batchNo ?? "" },
    { label: "Expiry Date", w: 0.06, align: "center", value: (r) => slashDate(r.expiryDate) },
    { label: "VVM Stage", w: 0.068, align: "center", value: (r) => r.vvmStage ?? "" },
    { label: "HF Type", w: 0.103, align: "center", value: (r) => r.hfType ?? "" },
    { label: "HF Name", w: 0.118, value: (r) => r.hfName ?? "" },
];

// "2026-03-23" -> "03/23/2026", like the old print.
export function slashDate(iso: string | null): string {
    if (!iso) return "";
    const [y, m, d] = iso.split("-");
    return `${m}/${d}/${y}`;
}

function money(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function qty(v: number | null): string {
    return v === null ? "" : v.toLocaleString("en-US", { maximumFractionDigits: 2 });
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

type GroupRow = { kind: "group"; text: string; bold: boolean; center?: boolean };
type LineRow = { kind: "line"; line: CommodityIssueLine; sn: number };

// Rows arrive sorted by warehouse, product group, product. Split into one section per issuing warehouse.
function sections(rows: CommodityIssueLine[]): Array<{ first: CommodityIssueLine; body: Array<GroupRow | LineRow> }> {
    const out: Array<{ first: CommodityIssueLine; body: Array<GroupRow | LineRow> }> = [];
    let current: (typeof out)[number] | null = null;
    let group: string | null = null;
    let product: string | null = null;
    let sn = 0;
    let productQty = 0;
    // Like the old print: "Total Quantity : N" under the last issue of each product.
    const closeProduct = () => {
        if (current && product !== null) {
            current.body.push({ kind: "group", text: `Total Quantity :   ${qty(productQty)}`, bold: true, center: true });
        }
        productQty = 0;
    };
    for (const r of rows) {
        if (!current || current.first.warehouseName !== r.warehouseName) {
            closeProduct();
            current = { first: r, body: [] };
            out.push(current);
            group = null;
            product = null;
            sn = 0;
        }
        const productKey = `${r.productCode}|${r.productDesc}`;
        if (r.productGroup !== group || productKey !== product) closeProduct();
        if (r.productGroup !== group) {
            group = r.productGroup;
            product = null;
            current.body.push({ kind: "group", text: group ?? "", bold: true });
        }
        if (productKey !== product) {
            product = productKey;
            current.body.push({ kind: "group", text: `[${r.productCode ?? ""}] ${r.productDesc ?? ""}`, bold: false });
        }
        sn += 1;
        productQty += r.qty ?? 0;
        current.body.push({ kind: "line", line: r, sn });
    }
    closeProduct();
    return out;
}

export async function downloadCommodityIssuePdf({
    rows,
    fromDate,
    toDate,
    mode = "save",
}: {
    rows: CommodityIssueLine[];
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

    const now = new Date();
    const pad = (n: number) => String(n).padStart(2, "0");
    const extracted = `${pad(now.getMonth() + 1)}/${pad(now.getDate())}/${now.getFullYear()}`;

    sections(rows).forEach((section, index) => {
        if (index > 0) doc.addPage();
        const f = section.first;

        // 1. Header, like the old print.
        doc.setTextColor(0);
        doc.setFontSize(6.5);
        doc.setFont("helvetica", "bold");
        doc.text("Report Extracted Date :", MARGIN, 14);
        doc.setFont("helvetica", "normal");
        doc.text(extracted, MARGIN + 30, 14);
        if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 8, 10, 16, 16);

        doc.setFontSize(9);
        doc.setFont("helvetica", "bold");
        const title = "Commodity Issued Detail";
        doc.text(title, pageWidth / 2, 36, { align: "center" });
        const tw = doc.getTextWidth(title);
        doc.setLineWidth(0.3);
        doc.line(pageWidth / 2 - tw / 2, 37, pageWidth / 2 + tw / 2, 37);
        doc.setFontSize(7);
        doc.text(f.centralWarehouseName ?? "", pageWidth / 2, 42, { align: "center" });
        doc.setFont("helvetica", "normal");
        doc.setFontSize(6.5);
        doc.text(`From :  ${slashDate(fromDate)}      To :  ${slashDate(toDate)}`, pageWidth / 2, 47, { align: "center" });

        const labels: Array<[string, string]> = [
            ["Province :", f.region ?? ""],
            ["District :", f.province ?? ""],
            ["LLG :", f.city ?? ""],
            ["Central Warehouse Name :", f.centralWarehouseName ?? ""],
            ["Issuing Warehouse Name :", f.warehouseName ?? ""],
        ];
        let y = 55;
        for (const [label, value] of labels) {
            doc.setFont("helvetica", "bold");
            doc.text(label, MARGIN, y);
            doc.setFont("helvetica", "normal");
            doc.text(value, MARGIN + doc.getTextWidth(label) + 1, y);
            y += 4.3;
        }

        // 2. The table: boxed, column lines, group rows boxed, no lines between issue rows.
        autoTable(doc, {
            startY: y,
            margin: { left: MARGIN, right: MARGIN, bottom: 14 },
            tableWidth,
            columnStyles,
            theme: "plain",
            head: [COLUMNS.map((c) => ({ content: c.label, styles: { halign: "center" as const } }))],
            body: section.body.map((b) =>
                b.kind === "group"
                    ? [{ content: b.text, colSpan: COLUMNS.length, styles: { fontStyle: b.bold ? ("bold" as const) : ("normal" as const), halign: b.center ? ("center" as const) : ("left" as const) } }]
                    : COLUMNS.map((c) => c.value(b.line, b.sn))
            ),
            styles: { fontSize: 5.5, cellPadding: { top: 1.2, bottom: 1.2, left: 0.8, right: 0.8 }, textColor: 0, overflow: "linebreak", valign: "top" },
            headStyles: { fontStyle: "bold", fontSize: 5.8, valign: "middle" },
            didDrawCell: (data) => {
                const { x, y: cy, width, height } = data.cell;
                doc.setDrawColor(0);
                doc.setLineWidth(0.25);
                doc.line(x, cy, x, cy + height);
                doc.line(x + width, cy, x + width, cy + height);
                const isGroupRow = data.section === "body" && data.cell.colSpan > 1;
                if (data.section === "head" || isGroupRow) {
                    doc.line(x, cy, x + width, cy);
                    doc.line(x, cy + height, x + width, cy + height);
                }
            },
            // Box bottom at the end of the table on every page.
            didDrawPage: (data) => {
                doc.setDrawColor(0);
                doc.setLineWidth(0.25);
                doc.line(MARGIN, data.cursor!.y, MARGIN + tableWidth, data.cursor!.y);
            },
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

    const fileName = `commodity-issued-detail_${now.toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
