import type { UserStatusLine } from "@/lib/api";

// PDF / Print for the User Status Report, laid out like the old ERP "User Information Report":
// extraction date, seal, title, a summary table by activity, then one table grouped by activity.

const GROUPS: Array<{ key: string; heading: string }> = [
    { key: "Active", heading: "Active (Logged in within last 7 days)" },
    { key: "Semi-active", heading: "Semi-active (Logged in within last 8 to 15 days)" },
    { key: "Inactive", heading: "Inactive (Not logged within last 15 days)" },
];

const COLUMNS: Array<{ label: string; value: (r: UserStatusLine) => string }> = [
    { label: "Region", value: (r) => r.province ?? "" },
    { label: "Province", value: (r) => r.district ?? "" },
    { label: "City/ Municipality", value: (r) => r.llg ?? "" },
    { label: "Warehouse Name", value: (r) => r.warehouseName ?? "" },
    { label: "User Name", value: (r) => r.userName ?? "" },
    { label: "Email", value: (r) => r.email ?? "" },
    { label: "Title", value: (r) => r.title ?? "" },
    { label: "Employee Full Name", value: (r) => r.employeeFullName ?? "" },
    { label: "Employee Email", value: (r) => r.employeeEmail ?? "" },
    { label: "Employee Contact Number", value: (r) => r.employeeContactNo ?? "" },
    { label: "Gender", value: (r) => r.gender ?? "" },
    { label: "Joined Date", value: (r) => slashDate(r.joinedDate) },
    { label: "Designation", value: (r) => r.designation ?? "" },
    { label: "Status", value: (r) => r.userStatus ?? "" },
];

function slashDate(iso: string | null): string {
    return iso ? iso.replaceAll("-", "/") : "";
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

export async function downloadUserStatusPdf({
    rows,
    extractedOn,
    extractedOnBs,
    mode = "save",
}: {
    rows: UserStatusLine[];
    extractedOn: string | null;
    extractedOnBs: string | null;
    mode?: "save" | "print";
}): Promise<void> {
    const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
    const autoTable = autoTableModule.default;

    const doc = new jsPDF({ orientation: "landscape", unit: "mm", format: "a4" });
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const seal = await loadSeal(200);

    // 1. Header: extraction date, seal, title.
    doc.setFontSize(7);
    doc.setFont("helvetica", "bold");
    doc.text("Report Extracted Date :", 10, 12);
    doc.setFont("helvetica", "normal");
    doc.text(`${slashDate(extractedOn)}${extractedOnBs ? `  |  ${extractedOnBs}` : ""}`, 42, 12);
    if (seal) doc.addImage(seal, "PNG", pageWidth / 2 - 10, 8, 20, 20);
    doc.setFontSize(11);
    doc.setFont("helvetica", "bold");
    doc.text("User Information Report", pageWidth / 2, 36, { align: "center" });

    // 2. Summary table: users per activity state.
    const total = rows.length;
    const present = GROUPS.map((g) => ({ ...g, rows: rows.filter((r) => r.activity === g.key) })).filter(
        (g) => g.rows.length > 0
    );
    autoTable(doc, {
        startY: 42,
        margin: { left: 10 },
        tableWidth: 90,
        theme: "grid",
        head: [["State", "No.of users", "Percentage"]],
        body: [
            ...present.map((g) => [g.key, String(g.rows.length), `${((g.rows.length / total) * 100).toFixed(2)}%`]),
            [{ content: "Total No. of Users", styles: { fontStyle: "bold" } }, String(total), ""],
        ],
        styles: { fontSize: 7, cellPadding: 1, textColor: 0, lineColor: 0, lineWidth: 0.2 },
        headStyles: { fillColor: [255, 255, 255], textColor: 0, fontStyle: "bold" },
    });

    // 3. Main table: one heading row per activity state, Line Id restarting in each.
    const body: Array<Array<string | { content: string; colSpan: number; styles: object }>> = [];
    for (const g of present) {
        body.push([
            {
                content: g.heading,
                colSpan: COLUMNS.length + 1,
                styles: { fontStyle: "bold", fillColor: [210, 210, 210] },
            },
        ]);
        g.rows.forEach((r, i) => body.push([String(i + 1), ...COLUMNS.map((c) => c.value(r))]));
    }

    const afterSummary = (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY;
    autoTable(doc, {
        startY: afterSummary + 8,
        margin: { left: 10, right: 10, bottom: 14 },
        theme: "grid",
        head: [["Line Id", ...COLUMNS.map((c) => c.label)]],
        body,
        styles: { fontSize: 6, cellPadding: 1, textColor: 0, lineColor: 0, lineWidth: 0.2, overflow: "linebreak" },
        headStyles: { fillColor: [255, 255, 255], textColor: 0, fontStyle: "bold", halign: "center" },
    });

    // 4. Page numbers.
    const pageCount = doc.getNumberOfPages();
    for (let i = 1; i <= pageCount; i++) {
        doc.setPage(i);
        doc.setFontSize(7);
        doc.setFont("helvetica", "normal");
        doc.text(`Page ${i} of ${pageCount}`, pageWidth - 10, pageHeight - 6, { align: "right" });
    }

    const fileName = `user-status_${new Date().toISOString().slice(0, 10)}.pdf`;
    if (mode === "print") {
        doc.autoPrint();
        const opened = window.open(doc.output("bloburl") as unknown as string, "_blank");
        if (!opened) doc.save(fileName);
        return;
    }
    doc.save(fileName);
}
