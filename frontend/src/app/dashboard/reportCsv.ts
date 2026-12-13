// Shared CSV export for the report views. Each report builds a list of columns
// ({ label, value }) from the same column definitions it uses on screen and in the PDF, so the
// CSV carries exactly the rows and values the user sees. Values are the already-formatted display
// strings, matching the Download PDF.

import { buildXlsx } from "./reportXlsx";

export type ExportFormat = "csv" | "xlsx";

export type CsvColumn<T> = {
  label: string;
  value: (row: T) => string;
};

// Escape one value for CSV (RFC 4180) and defuse spreadsheet formula injection. A cell that opens
// with = or @, or with + / - followed by a non-number, is prefixed with a single quote so Excel and
// Google Sheets treat it as text rather than a formula. Plain negative numbers like -5 are left alone.
function csvCell(raw: string): string {
  let value = raw ?? "";

  const first = value.charAt(0);
  const looksLikeFormula =
    first === "=" ||
    first === "@" ||
    ((first === "+" || first === "-") && !/^[+-]?\d/.test(value));
  if (looksLikeFormula) {
    value = "'" + value;
  }

  if (/[",\r\n]/.test(value)) {
    return '"' + value.replace(/"/g, '""') + '"';
  }
  return value;
}

export function downloadReportCsv<T>({
  fileName,
  columns,
  rows,
  includeSerial = true,
  format = "csv",
}: {
  fileName: string;
  columns: Array<CsvColumn<T>>;
  rows: T[];
  // Adds a leading "SN" column numbered 1..n, matching the SN column shown in the tables.
  includeSerial?: boolean;
  format?: ExportFormat;
}): void {
  const header = [...(includeSerial ? ["SN"] : []), ...columns.map((c) => c.label)];
  const body = rows.map((row, i) => [
    ...(includeSerial ? [String(i + 1)] : []),
    ...columns.map((c) => c.value(row) ?? ""),
  ]);
  const stamp = new Date().toISOString().slice(0, 10);

  if (format === "xlsx") {
    const workbook = buildXlsx(fileName, header, body);
    saveBlob(
      new Blob([workbook], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" }),
      `${fileName}_${stamp}.xlsx`
    );
    return;
  }

  const lines = [header, ...body].map((cells) => cells.map(csvCell).join(","));

  // A UTF-8 BOM so Excel opens accented text and the peso sign correctly. CRLF line endings per RFC 4180.
  const csv = "﻿" + lines.join("\r\n");
  saveBlob(new Blob([csv], { type: "text/csv;charset=utf-8" }), `${fileName}_${stamp}.csv`);
}

function saveBlob(blob: Blob, name: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = name;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
