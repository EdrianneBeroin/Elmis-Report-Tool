import { DOH_SEAL_SRC } from "@/lib/assets";


export type PdfColumn<T> = {
  label: string;
  value: (row: T) => string;
  numeric?: boolean;
};

export type PdfGroup<T> = {

  headerFields: Array<{ label: string; value: string }>;
  rows: T[];
};

async function loadSeal(maxSize: number): Promise<string | null> {
  try {
    const response = await fetch(DOH_SEAL_SRC);
    const blob = await response.blob();
    const bitmap = await createImageBitmap(blob);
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

export async function downloadReportPdf<T>({
  title,
  fileName,
  groups,
  columns,
  orientation = "landscape",
  fontSize = 6,
  mode = "save",
  subtitle,
  extractedLine,
}: {
  subtitle?: string;
  extractedLine?: string;
  title: string;
  fileName: string;
  groups: Array<PdfGroup<T>>;
  columns: Array<PdfColumn<T>>;
  orientation?: "portrait" | "landscape";
  fontSize?: number;

  mode?: "save" | "print";
}): Promise<void> {
  const [{ jsPDF }, autoTableModule] = await Promise.all([import("jspdf"), import("jspdf-autotable")]);
  const autoTable = autoTableModule.default;

  const doc = new jsPDF({ orientation, unit: "mm", format: "a4" });
  const pageWidth = doc.internal.pageSize.getWidth();
  const pageHeight = doc.internal.pageSize.getHeight();
  const extractedOn = new Date().toLocaleDateString();
  const seal = await loadSeal(200);

  const HEADER_TOP = 40;
  const TITLE_BLOCK_TOP = 62;
  const LINE = 3.8;

  function drawPageHeader(fields: Array<{ label: string; value: string }>, withTitle: boolean): void {
    doc.setFontSize(8);
    doc.setFont("helvetica", "normal");
    doc.text(extractedLine ?? `Report Extraction Date: ${extractedOn}`, 10, 12);

    let y = HEADER_TOP;
    if (withTitle) {
      if (seal) {
        doc.addImage(seal, "PNG", pageWidth / 2 - 10, 16, 20, 20);
      }
      doc.setFontSize(12);
      doc.setFont("helvetica", "bold");
      doc.text(title, pageWidth / 2, 44, { align: "center" });
      if (subtitle) {
        doc.setFontSize(8);
        doc.setFont("helvetica", "normal");
        doc.text(subtitle, pageWidth / 2, 50, { align: "center" });
      }
      y = TITLE_BLOCK_TOP;
    }

    doc.setFontSize(7);
    for (const f of fields) {
      doc.setFont("helvetica", "bold");
      doc.text(`${f.label}:`, 10, y);
      doc.setFont("helvetica", "normal");
      doc.text(f.value, 42, y);
      y += LINE;
    }
  }



  const headerLines = (groups[0]?.headerFields.length ?? 0) * LINE;
  const topWithTitle = TITLE_BLOCK_TOP + headerLines + 4;
  const topPlain = HEADER_TOP + headerLines + 4;

  const numericColumns: Record<number, { halign: "right" }> = {};
  columns.forEach((c, i) => {
    if (c.numeric) numericColumns[i] = { halign: "right" };
  });

  let isFirstPageOfDoc = true;

  groups.forEach((group, groupIndex) => {
    if (groupIndex > 0) {
      doc.addPage();
    }

    autoTable(doc, {
      head: [columns.map((c) => c.label)],
      body: group.rows.map((row) => columns.map((c) => c.value(row))),
      styles: { fontSize, cellPadding: 1, overflow: "linebreak" },
      headStyles: { fillColor: [240, 240, 240], textColor: 0, fontStyle: "bold", fontSize },
      columnStyles: numericColumns,
      margin: { top: topPlain, left: 10, right: 10, bottom: 16 },
      didDrawPage: () => {
        drawPageHeader(group.headerFields, isFirstPageOfDoc);
        isFirstPageOfDoc = false;
      },
      startY: groupIndex === 0 ? topWithTitle : topPlain,
    });
  });


  const pageCount = doc.getNumberOfPages();
  for (let i = 1; i <= pageCount; i++) {
    doc.setPage(i);
    doc.setFontSize(7);
    doc.setFont("helvetica", "normal");
    doc.text(`Page ${i} of ${pageCount}`, pageWidth - 10, pageHeight - 8, { align: "right" });
  }

  if (mode === "print") {


    doc.autoPrint();
    const url = doc.output("bloburl") as unknown as string;
    const opened = window.open(url, "_blank");
    if (!opened) {

      doc.save(`${fileName}_${new Date().toISOString().slice(0, 10)}.pdf`);
    }
    return;
  }

  doc.save(`${fileName}_${new Date().toISOString().slice(0, 10)}.pdf`);
}
