/**
 * Shared PDF export for the tabular reports.
 *
 * The ERP prints a facility block at the top of every page — not just the first — with the
 * seal and title only on page one, and a "Page N of M" footer throughout. Reproducing that
 * is why the header is drawn from autoTable's didDrawPage hook: it fires for every page a
 * table touches, continuations included.
 */

export type PdfColumn<T> = {
  label: string;
  value: (row: T) => string;
  numeric?: boolean;
};

export type PdfGroup<T> = {
  /** Repeated at the top of each page this group spans. */
  headerFields: Array<{ label: string; value: string }>;
  rows: T[];
};

async function loadSeal(maxSize: number): Promise<string | null> {
  try {
    const response = await fetch("/images/doh-seal.png");
    const blob = await response.blob();
    const bitmap = await createImageBitmap(blob);
    const scale = Math.min(1, maxSize / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    canvas.getContext("2d")?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    return canvas.toDataURL("image/png");
  } catch {
    // Decorative only — a missing seal must not block the download.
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
}: {
  title: string;
  fileName: string;
  groups: Array<PdfGroup<T>>;
  columns: Array<PdfColumn<T>>;
  orientation?: "portrait" | "landscape";
  fontSize?: number;
  /** "print" opens the generated PDF in the browser viewer with the print dialog armed. */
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
    doc.text(`Report Extraction Date: ${extractedOn}`, 10, 12);

    let y = HEADER_TOP;
    if (withTitle) {
      if (seal) {
        doc.addImage(seal, "PNG", pageWidth / 2 - 10, 16, 20, 20);
      }
      doc.setFontSize(12);
      doc.setFont("helvetica", "bold");
      doc.text(title, pageWidth / 2, 44, { align: "center" });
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

  // Header heights are fixed, so the table top is known before layout rather than read
  // back from a hook that only runs once the position has already been chosen.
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

  // Page numbering has to wait until every page exists.
  const pageCount = doc.getNumberOfPages();
  for (let i = 1; i <= pageCount; i++) {
    doc.setPage(i);
    doc.setFontSize(7);
    doc.setFont("helvetica", "normal");
    doc.text(`Page ${i} of ${pageCount}`, pageWidth - 10, pageHeight - 8, { align: "right" });
  }

  if (mode === "print") {
    // Printing the generated PDF gives the same pagination and repeated headers as the
    // download, which printing the HTML page never could.
    doc.autoPrint();
    const url = doc.output("bloburl") as unknown as string;
    const opened = window.open(url, "_blank");
    if (!opened) {
      // Pop-up blocked — fall back to saving so the work is not lost.
      doc.save(`${fileName}_${new Date().toISOString().slice(0, 10)}.pdf`);
    }
    return;
  }

  doc.save(`${fileName}_${new Date().toISOString().slice(0, 10)}.pdf`);
}
