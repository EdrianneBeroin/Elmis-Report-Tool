import type { ReportFilters } from "@/lib/api";

export type SharedReportLink = {
  kind: string;
  filters: ReportFilters;
  run: boolean;
};

type ListKey = "warehouseIds" | "productIds" | "receivingWarehouseIds";
type NumberListKey = "provinceIds" | "districtIds" | "llgIds" | "sdpIds";
type NumberKey = "periodId" | "monthId";
type DateKey = "fromDate" | "toDate";

const ID_LISTS: Array<[string, ListKey]> = [
  ["wh", "warehouseIds"],
  ["prod", "productIds"],
  ["rwh", "receivingWarehouseIds"],
];
const NUMBER_LISTS: Array<[string, NumberListKey]> = [
  ["prov", "provinceIds"],
  ["dist", "districtIds"],
  ["llg", "llgIds"],
  ["sdp", "sdpIds"],
];
const NUMBERS: Array<[string, NumberKey]> = [
  ["period", "periodId"],
  ["month", "monthId"],
];
const DATES: Array<[string, DateKey]> = [
  ["from", "fromDate"],
  ["to", "toDate"],
];

const ID_PATTERN = /^\d{1,19}$/;
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const KIND_PATTERN = /^[a-z0-9-]{1,64}$/;
const MAX_IDS = 500;

function idList(raw: string | null): string[] {
  if (!raw) return [];
  return raw
    .split(",")
    .map((v) => v.trim())
    .filter((v) => ID_PATTERN.test(v))
    .slice(0, MAX_IDS);
}

export function reportLinkPath(kind: string, filters: ReportFilters, run: boolean): string {
  const params = new URLSearchParams();
  params.set("report", kind);
  for (const [param, key] of ID_LISTS) {
    const ids = filters[key] ?? [];
    if (ids.length > 0) params.set(param, ids.join(","));
  }
  for (const [param, key] of NUMBER_LISTS) {
    const ids = filters[key] ?? [];
    if (ids.length > 0) params.set(param, ids.join(","));
  }
  for (const [param, key] of NUMBERS) {
    const value = filters[key];
    if (value != null) params.set(param, String(value));
  }
  for (const [param, key] of DATES) {
    const value = filters[key];
    if (value) params.set(param, value);
  }
  if (run) params.set("run", "1");
  return `/dashboard?${params.toString()}`;
}

export function readReportLink(search: string): SharedReportLink | null {
  const params = new URLSearchParams(search);
  const kind = params.get("report");
  if (!kind || !KIND_PATTERN.test(kind)) return null;

  const filters: ReportFilters = {};
  for (const [param, key] of ID_LISTS) {
    const ids = idList(params.get(param));
    if (ids.length > 0) filters[key] = ids;
  }
  for (const [param, key] of NUMBER_LISTS) {
    const ids = idList(params.get(param)).map(Number).filter(Number.isSafeInteger);
    if (ids.length > 0) filters[key] = ids;
  }
  for (const [param, key] of NUMBERS) {
    const raw = params.get(param);
    if (raw && ID_PATTERN.test(raw) && Number.isSafeInteger(Number(raw))) filters[key] = Number(raw);
  }
  for (const [param, key] of DATES) {
    const raw = params.get(param);
    if (raw && DATE_PATTERN.test(raw)) filters[key] = raw;
  }

  return { kind, filters, run: params.get("run") === "1" };
}

export function safeNextPath(search: string): string | null {
  const next = new URLSearchParams(search).get("next");
  if (!next || !next.startsWith("/dashboard") || next.startsWith("//")) return null;
  return next;
}

export async function copyText(text: string): Promise<boolean> {
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return true;
    }
  } catch {
    return copyWithTextarea(text);
  }
  return copyWithTextarea(text);
}

function copyWithTextarea(text: string): boolean {
  const area = document.createElement("textarea");
  area.value = text;
  area.setAttribute("readonly", "");
  area.style.position = "fixed";
  area.style.opacity = "0";
  document.body.appendChild(area);
  area.select();
  let copied = false;
  try {
    copied = document.execCommand("copy");
  } catch {
    copied = false;
  }
  area.remove();
  return copied;
}
