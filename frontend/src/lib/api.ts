const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

const SHORT_TIMEOUT_MS = 15_000;
const REPORT_TIMEOUT_MS = 900_000;

export class ApiError extends Error {}

export class ApiNetworkError extends ApiError {
  constructor(message = "Cannot reach the ELMIS server.") {
    super(message);
  }
}

export class ApiTimeoutError extends ApiNetworkError {
  constructor(message = "The server did not respond in time.") {
    super(message);
  }
}

export class ApiAuthError extends ApiError {
  constructor(message = "Your session has expired.") {
    super(message);
  }
}

export class ApiServerError extends ApiError {
  status: number;

  constructor(status: number, message: string) {
    super(message);
    this.status = status;
  }
}

export class ApiValidationError extends ApiError {
  errors: Record<string, string[]>;

  constructor(message: string, errors: Record<string, string[]>) {
    super(message);
    this.errors = errors;
  }
}

export function describeApiError(error: unknown): string {
  if (error instanceof ApiTimeoutError) {
    return "The server took too long to respond. It may be busy — please retry. For large reports, try a narrower scope.";
  }
  if (error instanceof ApiNetworkError) {
    return "Cannot reach the ELMIS server. Check your connection, then retry.";
  }
  if (error instanceof ApiAuthError) {
    return "Your session has expired. Please sign in again.";
  }
  if (error instanceof ApiServerError) {
    if (error.status === 403) return error.message;
    return error.status === 503
      ? "The reporting database is unavailable right now. Please retry shortly."
      : `The server returned an error (${error.status}). Please retry.`;
  }
  if (error instanceof ApiValidationError) {
    return error.message;
  }
  return "Something went wrong. Please retry.";
}

function readCookie(name: string): string | null {
  const match = document.cookie
    .split("; ")
    .find((row) => row.startsWith(`${name}=`));
  return match ? decodeURIComponent(match.split("=").slice(1).join("=")) : null;
}

async function timedFetch(url: string, init: RequestInit, timeoutMs: number): Promise<Response> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);

  try {
    return await fetch(url, { ...init, signal: controller.signal });
  } catch (err) {


    if (err instanceof DOMException && err.name === "AbortError") {
      throw new ApiTimeoutError();
    }
    throw new ApiNetworkError();
  } finally {
    clearTimeout(timer);
  }
}

async function ensureCsrfCookie(timeoutMs: number): Promise<void> {
  await timedFetch(`${API_URL}/sanctum/csrf-cookie`, { credentials: "include" }, timeoutMs);
}

async function errorMessageFrom(response: Response, fallback: string): Promise<string> {
  try {
    const body = await response.json();
    return typeof body?.message === "string" && body.message.trim() !== "" ? body.message : fallback;
  } catch {
    return fallback;
  }
}

async function apiFetch(
  path: string,
  options: RequestInit = {},
  timeoutMs: number = SHORT_TIMEOUT_MS
): Promise<Response> {
  await ensureCsrfCookie(timeoutMs);

  const xsrfToken = readCookie("XSRF-TOKEN");

  const response = await timedFetch(
    `${API_URL}${path}`,
    {
      ...options,
      credentials: "include",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        ...(xsrfToken ? { "X-XSRF-TOKEN": xsrfToken } : {}),
        ...options.headers,
      },
    },
    timeoutMs
  );

  if (response.status === 422) {
    const body = await response.json();
    throw new ApiValidationError(body.message ?? "Validation failed.", body.errors ?? {});
  }



  if (response.status === 401 || response.status === 419) {
    throw new ApiAuthError();
  }

  if (!response.ok) {
    throw new ApiServerError(
      response.status,
      await errorMessageFrom(response, `Request failed with status ${response.status}`)
    );
  }

  return response;
}

export type User = {
  id: number;
  name: string;
  email: string;
  org_id: number | null;


  warehouse_id?: string | null;
  role_id?: number;
  role?: string;
  allowed_reports?: string[] | null;
};

export async function login(email: string, password: string): Promise<User> {
  const response = await apiFetch("/api/login", {
    method: "POST",
    body: JSON.stringify({ email, password }),
  });

  const data = await response.json();
  return data.user as User;
}

export async function logout(): Promise<void> {
  await apiFetch("/api/logout", { method: "POST" });
}


export type SessionResult =
  | { status: "authenticated"; user: User }
  | { status: "unauthenticated" }
  | { status: "unreachable"; message: string };

export async function fetchSession(): Promise<SessionResult> {
  try {
    const response = await apiFetch("/api/user");
    const data = await response.json();
    return { status: "authenticated", user: data.user as User };
  } catch (err) {
    if (err instanceof ApiAuthError) {
      return { status: "unauthenticated" };
    }
    return { status: "unreachable", message: describeApiError(err) };
  }
}

export type ReportTemplate = {
  id: number;
  name: string;
  filters: Record<string, unknown>;
};

const NO_TEMPLATES: ReportTemplate[] = [{ id: -1, name: "--None--", filters: {} }];


export async function fetchReportTemplates(reportKey: string): Promise<ReportTemplate[]> {
  try {
    const response = await apiFetch(`/api/reports/${encodeURIComponent(reportKey)}/templates`);
    const data = await response.json();
    return data.templates as ReportTemplate[];
  } catch {
    return NO_TEMPLATES;
  }
}

export async function saveReportTemplate(
  reportKey: string,
  name: string,
  filters: ReportFilters
): Promise<ReportTemplate> {
  const response = await apiFetch(`/api/reports/${encodeURIComponent(reportKey)}/templates`, {
    method: "POST",
    body: JSON.stringify({ name, filters }),
  });
  const data = await response.json();
  return data.template as ReportTemplate;
}

export type ReportPeriod = { from_date: string; to_date: string };

export type ReportPagination = {
  page: number;
  perPage: number;
  total: number;
  totalPages: number;
};

export type ReportData = {
  items: unknown[];
  period: ReportPeriod | null;

  pagination: ReportPagination | null;
};

export type ReportFilters = {
  periodId?: number | null;
  monthId?: number | null;
  warehouseIds?: string[];
  productIds?: string[];
  provinceIds?: number[];
  districtIds?: number[];
  llgIds?: number[];
  sdpIds?: number[];
  fromDate?: string | null;
  toDate?: string | null;
  receivingWarehouseIds?: string[];
  adjustmentReasonIds?: string[];
};

export type PeriodOption = {
  periodId: number;
  monthId: number;
  label: string;
  fromDate: string;
  toDate: string;
};

export type WarehouseOption = { id: string; code: string; name: string };

export type ProductOption = { id: string; code: string; name: string };

export type OrganizationOption = { id: number; code: string; name: string; parent: string | null };

function applyFilters(params: URLSearchParams, filters?: ReportFilters): void {
  if (!filters) return;
  if (filters.periodId != null) params.set("period_id", String(filters.periodId));
  if (filters.monthId != null) params.set("month_id", String(filters.monthId));
  for (const id of filters.warehouseIds ?? []) params.append("warehouse_ids[]", id);
  for (const id of filters.productIds ?? []) params.append("product_ids[]", id);
  for (const id of filters.provinceIds ?? []) params.append("province_ids[]", String(id));

    for (const id of filters.districtIds ?? []) params.append("district_ids[]", String(id));
    for (const id of filters.llgIds ?? []) params.append("llg_ids[]", String(id));
    for (const id of filters.sdpIds ?? []) params.append("sdp_ids[]", String(id));
    for (const id of filters.adjustmentReasonIds ?? []) params.append("adjustment_reason_ids[]", id);

  if (filters.fromDate) params.set("from_date", filters.fromDate);
  if (filters.toDate) params.set("to_date", filters.toDate);
}

export type PtrDocument = { docId: string; docNo: string; docDate: string | null; status: string };

export type PtrSignatory = { name: string | null; designation: string | null; office: string | null };

export type PtrLine = {
  lineNo: number;
  sourceDocumentNo: string | null;
  sourceRefDocNo: string | null;
  programme: string | null;
  productCode: string | null;
  productDesc: string | null;
  batchNo: string | null;
  dateAcquired: string | null;
  expiryDate: string | null;
  rackCode: string | null;
  qty: number;
  uom: string | null;
  unitPrice: number;
  amount: number;
  qtyReceived: number;
};

export type PtrReport = {
  header: {
    commodityIssueNo: string | null;
    ptrNo: string | null;
    datePrepared: string | null;
    from: string | null;
    to: string | null;
    toCode: string | null;
    transferType: string;
    status: string | null;
    postOrgName: string | null;
    reasonForTransfer: string | null;
    description: string | null;
    baseDocNo: string | null;
  };
  lines: PtrLine[];
  signatories: {
    approved: PtrSignatory;
    releasedIssued: PtrSignatory;
    delivered: PtrSignatory;
    received: PtrSignatory;
  };
};

export async function fetchPtrDocuments(search: string): Promise<PtrDocument[]> {
  const params = new URLSearchParams();
  if (search) params.set("q", search);

  const response = await apiFetch(`/api/reports/property-transfer/documents?${params.toString()}`);
  const data = await response.json();
  return data.documents as PtrDocument[];
}

export async function fetchPtrReport(docId: string): Promise<PtrReport> {
  const response = await apiFetch(
    `/api/reports/property-transfer/${encodeURIComponent(docId)}`,
    {},
    REPORT_TIMEOUT_MS
  );
  return (await response.json()) as PtrReport;
}

export type NearExpiryLine = {
  productId: string | null;
  productCode: string | null;
  productDesc: string | null;
  batchNo: string | null;
  expiryDate: string | null;
  vvmStage: string | null;
  warehouseId: string | null;
  warehouseName: string | null;
  defaultUOM: string | null;
  productGroup: string | null;
  programmeCode: string | null;
  programmeName: string | null;
  province: string | null;
  district: string | null;
  llg: string | null;
  sdp: string | null;
  healthFacilityType: string | null;
  warehouseType: string | null;
  qcStatus: string | null;
  stockBalance: number;
  unitCost: number;
  totalValue: number;
  expiringIn1Months: number;
  expiringIn3Months: number;
  expiringIn6Months: number;
  expiringIn9Months: number;
  expiringIn12Months: number;
  expiringIn24Months: number;
  expiringIn36Months: number;
  expiringIn36PlusMonths: number;
};

export type NearExpiryData = {
  items: NearExpiryLine[];
  extractedOn: string | null;
  pagination: ReportPagination | null;
};

export async function fetchNearExpiryReportData(
  templateId: number | null,
  filters?: ReportFilters,
  page = 1,
  perPage?: number
): Promise<NearExpiryData> {
  const params = new URLSearchParams();
  params.set("page", String(page));
  if (perPage) params.set("per_page", String(perPage));
  if (templateId !== null && templateId > 0) {
    params.set("template_id", String(templateId));
  } else {
    applyFilters(params, filters);
  }

  const response = await apiFetch(
    `/api/reports/near-expiry/data?${params.toString()}`,
    {},
    REPORT_TIMEOUT_MS
  );
  const data = await response.json();
  const p = data.pagination;

  return {
    items: data.items as NearExpiryLine[],
    extractedOn: (data.extracted_on ?? null) as string | null,
    pagination: p
      ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
      : null,
  };
}

export async function fetchPeriodOptions(): Promise<PeriodOption[]> {
  try {
    const response = await apiFetch("/api/reports/filters/periods");
    const data = await response.json();
    return data.periods as PeriodOption[];
  } catch {
    return [];
  }
}

export async function fetchWarehouseOptions(search: string): Promise<WarehouseOption[]> {
  const params = new URLSearchParams();
  if (search) params.set("q", search);

  try {
    const response = await apiFetch(`/api/reports/filters/warehouses?${params.toString()}`);
    const data = await response.json();
    return data.warehouses as WarehouseOption[];
  } catch {
    return [];
  }
}

export async function fetchProductOptions(search: string): Promise<ProductOption[]> {
  const params = new URLSearchParams();
  if (search) params.set("q", search);

  try {
    const response = await apiFetch(`/api/reports/filters/products?${params.toString()}`);
    const data = await response.json();
    return data.products as ProductOption[];
  } catch {
    return [];
  }
}

export async function fetchOrganizationOptions(search: string): Promise<OrganizationOption[]> {
  const params = new URLSearchParams();
  if (search) params.set("q", search);

  try {
    const response = await apiFetch(`/api/reports/filters/organizations?${params.toString()}`);
    const data = await response.json();
    return data.organizations as OrganizationOption[];
  } catch {
    return [];
  }
}

export type LocationLevel = "region" | "province" | "city" | "office";

export type LocationOption = { id: number; code: string; name: string };

export async function fetchLocationOptions(
    level: LocationLevel,
    parentIds: number[],
    search: string
): Promise<LocationOption[]> {
    const params = new URLSearchParams();
    params.set("level", level);
    for (const id of parentIds) params.append("parent_ids[]", String(id));
    if (search) params.set("q", search);

    try {
        const response = await apiFetch(`/api/reports/filters/locations?${params.toString()}`);
        const data = await response.json();
        return data.locations as LocationOption[];
    } catch {
        return [];
    }
}

export async function fetchA10ReportData(
  templateId: number | null,
  fromDate: string | null,
  toDate: string | null,
  filters?: ReportFilters,
  page = 1
): Promise<ReportData> {
  const params = new URLSearchParams();
  params.set("page", String(page));
  if (templateId !== null && templateId > 0) {
    params.set("template_id", String(templateId));
  } else {
    applyFilters(params, filters);
  }
  if (fromDate) params.set("from_date", fromDate);
  if (toDate) params.set("to_date", toDate);

  const response = await apiFetch(
    `/api/reports/a10-monthly-inventory/data?${params.toString()}`,
    {},
    REPORT_TIMEOUT_MS
  );
  const data = await response.json();
  const p = data.pagination;

  return {
    items: data.items as unknown[],
    period: (data.period ?? null) as ReportPeriod | null,
    pagination: p
      ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
      : null,
  };
}

export async function fetchCurrentStockStatusReportData(
  templateId: number | null,
  filters?: ReportFilters,
  page = 1
): Promise<ReportData> {
  const params = new URLSearchParams();
  params.set("page", String(page));
  if (templateId !== null && templateId > 0) {
    params.set("template_id", String(templateId));
  } else {
    applyFilters(params, filters);
  }

  const response = await apiFetch(
    `/api/reports/current-stock-status/data?${params.toString()}`,
    {},
    REPORT_TIMEOUT_MS
  );
  const data = await response.json();
  const p = data.pagination;

  return {
    items: data.items as unknown[],
    period: (data.period ?? null) as ReportPeriod | null,
    pagination: p
      ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
      : null,
  };
}

export type StockDetailLine = {
  transactionType: string | null;
  transactionNo: string | null;
  transactionDate: string | null;
  docDate: string | null;
  productCode: string | null;
  productDesc: string | null;
  productGroup: string | null;
  warehouseCode: string | null;
  warehouseName: string | null;
  binCode: string | null;
  batchNo: string | null;
  lotNo: string | null;
  expiryDate: string | null;
  uom: string | null;
  receivedQty: number;
  issuedQty: number;
  balanceQty: number;
  unitCost: number;
  stockValue: number;
  qcStatus: string | null;
  batchQcStatus: string | null;
  againstName: string | null;
  province: string | null;
  district: string | null;
  llg: string | null;
  sdp: string | null;
  warehouseType: string | null;
  programmeCode: string | null;
  programmeName: string | null;
  ptrNo: string | null;
  blNo: string | null;
  risNo: string | null;
  rsdNo: string | null;
  gpNo: string | null;
  nodNo: string | null;
  rfiNo: string | null;
  contractNo: string | null;
  donorName: string | null;
  remark: string | null;
};

export type StockDetailData = {
  items: StockDetailLine[];
  period: ReportPeriod | null;
  pagination: ReportPagination | null;
};

export async function fetchStockDetailReportData(
  templateId: number | null,
  filters?: ReportFilters,
  page = 1
): Promise<StockDetailData> {
  const params = new URLSearchParams();
  params.set("page", String(page));
  if (templateId !== null && templateId > 0) {
    params.set("template_id", String(templateId));
  } else {
    applyFilters(params, filters);
  }

  const response = await apiFetch(
    `/api/reports/stock-detail/data?${params.toString()}`,
    {},
    REPORT_TIMEOUT_MS
  );
  const data = await response.json();
  const p = data.pagination;

  return {
    items: data.items as StockDetailLine[],
    period: (data.period ?? null) as ReportPeriod | null,
    pagination: p
      ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
      : null,
  };
}

export type DispenseLine = {
  dispenseNo: string | null;
  dispenseDate: string | null;
  postedDate: string | null;
  businessUnitCode: string | null;
  businessUnitName: string | null;
  warehouseCode: string | null;
  warehouseName: string | null;
  productCode: string | null;
  productDesc: string | null;
  productGroup: string | null;
  uom: string | null;
  dispenseQty: number;
  batchNo: string | null;
  expiryDate: string | null;
  vvmStage: string | null;
  salesPrice: number | string | null;
  type: string | null;
  description: string | null;
  patientId: string | null;
  patientCount: number;
  province: string | null;
  district: string | null;
  llg: string | null;
  sdp: string | null;
  sourceDocumentNo: string | null;
  healthFacilityType: string | null;
  programmeCode: string | null;
  programmeName: string | null;
  docStatus: string | null;
};

export type DispenseData = {
  items: DispenseLine[];
  period: ReportPeriod | null;
  pagination: ReportPagination | null;
};

export async function fetchDispenseReportData(
  templateId: number | null,
  filters?: ReportFilters,
  page = 1,
  perPage?: number
): Promise<DispenseData> {
  const params = new URLSearchParams();
  params.set("page", String(page));
  if (perPage) params.set("per_page", String(perPage));
  if (templateId !== null && templateId > 0) {
    params.set("template_id", String(templateId));
  } else {
    applyFilters(params, filters);
  }

  const response = await apiFetch(
    `/api/reports/dispense/data?${params.toString()}`,
    {},
    REPORT_TIMEOUT_MS
  );
  const data = await response.json();
  const p = data.pagination;

  return {
    items: data.items as DispenseLine[],
    period: (data.period ?? null) as ReportPeriod | null,
    pagination: p
      ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
      : null,
  };
}

export type TabularVariant =
  | "pending-receive"
  | "receive-status"
  | "dispose-detail"
  | "batch-wise-statement"
  | "in-transit"
  | "requisition-summary";

export type TabularRow = Record<string, string | number | null>;

export type TabularData = {
  items: TabularRow[];
  period: ReportPeriod | null;
  pagination: ReportPagination | null;
};

export async function fetchTabularReportData(
  variant: TabularVariant,
  templateId: number | null,
  filters?: ReportFilters,
  page = 1,
  perPage?: number
): Promise<TabularData> {
  const params = new URLSearchParams();
  params.set("page", String(page));
  if (perPage) params.set("per_page", String(perPage));
  if (templateId !== null && templateId > 0) {
    params.set("template_id", String(templateId));
  } else {
    applyFilters(params, filters);
  }

  const response = await apiFetch(
    `/api/reports/${variant}/data?${params.toString()}`,
    {},
    REPORT_TIMEOUT_MS
  );
  const data = await response.json();
  const p = data.pagination;

  return {
    items: data.items as TabularRow[],
    period: (data.period ?? null) as ReportPeriod | null,
    pagination: p
      ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
      : null,
  };
}

export type FiscalYearOption = {
  periodId: number;
  label: string;
  fromDate: string;
  toDate: string;
  isCurrent: boolean;
};

export async function fetchFiscalYears(): Promise<FiscalYearOption[]> {
  try {
    const response = await apiFetch("/api/reports/dispense/fiscal-years");
    const data = await response.json();
    return (data.fiscal_years as Array<Record<string, unknown>>).map((y) => ({
      periodId: y.period_id as number,
      label: y.label as string,
      fromDate: y.from_date as string,
      toDate: y.to_date as string,
      isCurrent: Boolean(y.is_current),
    }));
  } catch {
    return [];
  }
}

export type WarehouseDetailsLine = {
    warehouseId: string | null;
    warehouseCode: string | null;
    warehouseName: string | null;
    businessUnit: string | null;
    isQuarantine: string | null;
    quarantineWarehouse: string | null;
    address: string | null;
    contactNo: string | null;
    province: string | null;
    district: string | null;
    llg: string | null;
    sdp: string | null;
    accessMode: string | null;
    healthFacilityType: string | null;
    status: string | null;
};

export type WarehouseDetailsData = {
    items: WarehouseDetailsLine[];
    extractedOn: string | null;
    pagination: ReportPagination | null;
};

export async function fetchWarehouseDetailsReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1
): Promise<WarehouseDetailsData> {
    const params = new URLSearchParams();
    params.set("page", String(page));
    if (templateId !== null && templateId > 0) {
        params.set("template_id", String(templateId));
    } else {
        applyFilters(params, filters);
    }

    const response = await apiFetch(
        `/api/reports/warehouse-details/data?${params.toString()}`,
        {},
        REPORT_TIMEOUT_MS
    );
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as WarehouseDetailsLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        pagination: p
            ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
            : null,
    };
}

export type UserStatusLine = {
    userId: string | null; userName: string | null; title: string | null; fullName: string | null; displayName: string | null;
    employeeFullName: string | null; joinedDate: string | null; designation: string | null;
    warehouseName: string | null; province: string | null; district: string | null; llg: string | null;
    sdp: string | null; orgName: string | null; userLevel: string | null; userRole: string | null;
    userStatus: string | null; activity: string | null; lastActiveDate: string | null; createdDate: string | null;
};

export type UserStatusData = {
    items: UserStatusLine[];
    extractedOn: string | null;
    extractedOnBs: string | null;
    pagination: ReportPagination | null;
};

export async function fetchUserStatusReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<UserStatusData> {
    const params = new URLSearchParams();
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    if (templateId !== null && templateId > 0) {
        params.set("template_id", String(templateId));
    } else {
        applyFilters(params, filters);
    }

    const response = await apiFetch(
        `/api/reports/user-status/data?${params.toString()}`,
        {},
        REPORT_TIMEOUT_MS
    );
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as UserStatusLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        extractedOnBs: (data.extracted_on_bs ?? null) as string | null,
        pagination: p
            ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
            : null,
    };
}

export type OrgHierarchyLine = {
    orgId: string | null;
    regionId: string | null; regionCode: string | null; regionName: string | null;
    provinceId: string | null; provinceCode: string | null; provinceName: string | null;
    municipalId: string | null; municipalCode: string | null; municipalName: string | null;
    budgetSource: string | null; hfType: string | null; unitCode: string | null; unitName: string | null;
    prefix: string | null; officeInCharge: string | null; phone: string | null; email: string | null;
    ecologicalZone: string | null; environment: string | null; oldRegion: string | null; oldRegionId: string | null;
    ownershipType: string | null; reportingInterval: string | null; accessMode: string | null; status: string | null;
};

export type OrgHierarchyData = {
    items: OrgHierarchyLine[];
    extractedOn: string | null;
    extractedOnBs: string | null;
    pagination: ReportPagination | null;
};

export async function fetchOrgHierarchyReportData(
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<OrgHierarchyData> {
    const params = new URLSearchParams();
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(
        `/api/reports/org-hierarchy/data?${params.toString()}`,
        {},
        REPORT_TIMEOUT_MS
    );
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as OrgHierarchyLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        extractedOnBs: (data.extracted_on_bs ?? null) as string | null,
        pagination: p
            ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages }
            : null,
    };
}
export type FundingSourceLine = {
    id: string | null; code: string | null; description: string | null; contactName: string | null;
    phone1: string | null; phone2: string | null; mobile: string | null; email: string | null;
    fax: string | null; address: string | null; website: string | null; designation: string | null;
    country: string | null; status: string | null; docStatus: string | null; createdUser: string | null;
    createdDate: string | null; releasedDate: string | null;
};

export type FundingSourceData = {
    items: FundingSourceLine[];
    extractedOn: string | null;
    extractedAt: string | null;
};

export async function fetchFundingSourceReportData(): Promise<FundingSourceData> {
    const response = await apiFetch(`/api/reports/funding-source/data`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    return {
        items: data.items as FundingSourceLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        extractedAt: (data.extracted_at ?? null) as string | null,
    };
}

export type ProgrammeLine = {
    id: string | null; code: string | null; description: string | null; contactName: string | null;
    phone1: string | null; phone2: string | null; mobile: string | null; email: string | null;
    fax: string | null; address: string | null; website: string | null; designation: string | null;
    status: string | null; docStatus: string | null; createdUser: string | null;
    createdDate: string | null; releasedDate: string | null;
};

export type ProgrammeData = {
    items: ProgrammeLine[];
    extractedOn: string | null;
    extractedAt: string | null;
};

export async function fetchProgrammeReportData(): Promise<ProgrammeData> {
    const response = await apiFetch(`/api/reports/programme/data`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    return {
        items: data.items as ProgrammeLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        extractedAt: (data.extracted_at ?? null) as string | null,
    };
}

export type ManufacturerLine = {
    id: string | null; code: string | null; name: string | null; contactName: string | null;
    phone1: string | null; phone2: string | null; mobile: string | null; email: string | null;
    fax: string | null; address: string | null; website: string | null; designation: string | null;
    country: string | null; status: string | null; docStatus: string | null; createdUser: string | null;
    createdDate: string | null; ddaListed: string | null;
};

export type ManufacturerData = {
    items: ManufacturerLine[];
    extractedOn: string | null;
    extractedAt: string | null;
};

export async function fetchManufacturerReportData(): Promise<ManufacturerData> {
    const response = await apiFetch(`/api/reports/manufacturer/data`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    return {
        items: data.items as ManufacturerLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        extractedAt: (data.extracted_at ?? null) as string | null,
    };
}

export type PurchaseReturnLine = {
    returnNo: string | null; returnDate: string | null; vendorCode: string | null; vendorName: string | null;
    description: string | null; referenceNo: string | null; programmeCode: string | null; programme: string | null;
    donorCode: string | null; donorName: string | null; currencyCode: string | null; contractNo: string | null;
    warehouseCode: string | null; warehouseName: string | null; productCode: string | null; productDesc: string | null;
    productGroup: string | null; uom: string | null; batchNo: string | null; lotNo: string | null;
    qty: number | null; unitPrice: number | null; totalCost: number | null; packingUnit: string | null; packQty: number | null;
    returnReason: string | null; remark: string | null; baseDocNo: string | null; tranStatus: string | null;
    distributionType: string | null; hfType: string | null; region: string | null; province: string | null;
    city: string | null; office: string | null; transporter: string | null; vehicleNo: string | null; driverName: string | null;
};

export type PurchaseReturnData = {
    items: PurchaseReturnLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchPurchaseReturnReportData(
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<PurchaseReturnData> {
    const params = new URLSearchParams();
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/purchase-return/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as PurchaseReturnLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type VendorLine = {
    id: string | null;
    type: string | null;
    code: string | null;
    name: string | null;
    createdDate: string | null;
    releasedDate: string | null;
    docStatus: string | null;
    createdUser: string | null;
    status: string | null;
    currency: string | null;
    group: string | null;
    website: string | null;
    searchTag: string | null;
    assetServiceProvider: string | null;
    contactName: string | null;
    phone1: string | null;
    phone2: string | null;
    mobile: string | null;
    fax: string | null;
    email: string | null;
    designation: string | null;
    address: string | null;
    taxRegistrationNo: string | null;
};

export type VendorData = {
    items: VendorLine[];
    extractedOn: string | null;
    extractedAt: string | null;
};

export async function fetchVendorReportData(): Promise<VendorData> {
    const response = await apiFetch(`/api/reports/vendor/data`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    return {
        items: data.items as VendorLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        extractedAt: (data.extracted_at ?? null) as string | null,
    };
}
export type CommodityIssueLine = {
    issueNo: string | null; issuedDate: string | null; unit: string | null;
    unitCost: number | null; qty: number | null; totalAmount: number | null;
    batchNo: string | null; expiryDate: string | null; vvmStage: string | null;
    hfType: string | null; hfName: string | null;
    productGroup: string | null; productCode: string | null; productDesc: string | null;
    warehouseName: string | null; centralWarehouseName: string | null;
    region: string | null; province: string | null; city: string | null; office: string | null;
};

export type CommodityIssueData = {
    items: CommodityIssueLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchCommodityIssueReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<CommodityIssueData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/commodity-issue/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as CommodityIssueLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}


export type CommodityReceiveSummaryLine = {
    receiveNo: string | null; receiveDate: string | null; againstType: string | null;
    fromCode: string | null; fromName: string | null; toCode: string | null; toName: string | null;
    status: string | null; createdUser: string | null; tranche: string | null; rsdNo: string | null;
    region: string | null; province: string | null; city: string | null; office: string | null;
    centralWarehouseName: string | null;
};

export type CommodityReceiveSummaryData = {
    items: CommodityReceiveSummaryLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchCommodityReceiveSummaryReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<CommodityReceiveSummaryData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/commodity-receive-summary/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as CommodityReceiveSummaryLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type CommodityIssueSummaryLine = {
    issueType: string | null; issueNo: string | null; issuedDate: string | null;
    issuingFrom: string | null; receivedBy: string | null; description: string | null;
    name: string | null; contactNumber: string | null; totalWeight: number | null;
    transporter: string | null; status: string | null;
    ptrNo: string | null; risNo: string | null; blNo: string | null; rsdNo: string | null;
    gpNo: string | null; plNo: string | null; nodNo: string | null; rfiNo: string | null;
    region: string | null; province: string | null; city: string | null; office: string | null;
    centralWarehouseName: string | null;
};

export type CommodityIssueSummaryData = {
    items: CommodityIssueSummaryLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchCommodityIssueSummaryReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<CommodityIssueSummaryData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);
    // Receiving Warehouse box (only this report uses it).
    for (const id of filters?.receivingWarehouseIds ?? []) params.append("receiving_warehouse_ids[]", String(id));

    const response = await apiFetch(`/api/reports/commodity-issue-summary/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as CommodityIssueSummaryLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type StockSummaryLine = {
    warehouseId: string;
    region: string | null; province: string | null; city: string | null; healthFacility: string | null;
    warehouseCode: string | null; warehouseName: string | null;
    productCode: string | null; productDescription: string | null; uom: string | null;
    openingBalance: number; receivedQty: number; issuedQty: number;
    lossesAdjustments: number; disposedQty: number; balanceQty: number;
};

export type StockSummaryData = {
    items: StockSummaryLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchStockSummaryReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<StockSummaryData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/stock-summary/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as StockSummaryLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type OutboundSummaryLine = {
  endUser: string | null; controlNo: string | null; sourceSupplier: string | null; dateReleased: string | null;
  sku: string | null; itemDescription: string | null; expDate: string | null;
  quantity: number; uom: string | null; unitCost: number; totalCost: number;
  qtyPerCarton: number; height: number; width: number; length: number; weightKg: number;
  cartons: number; cbm: number; recipient: string | null; shipmentNo: string | null; office: string | null;
};

export type OutboundSummaryData = {
  items: OutboundSummaryLine[];
  extractedOn: string | null;
  period: { fromDate: string; toDate: string } | null;
  pagination: ReportPagination | null;
};

export async function fetchOutboundSummaryReportData(
  templateId: number | null,
  filters?: ReportFilters,
  page = 1,
  perPage?: number
): Promise<OutboundSummaryData> {
  const params = new URLSearchParams();
  if (templateId) params.set("template_id", String(templateId));
  params.set("page", String(page));
  if (perPage) params.set("per_page", String(perPage));
  applyFilters(params, filters);

  const response = await apiFetch(`/api/reports/outbound-summary/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
  const data = await response.json();
  const p = data.pagination;

  return {
    items: data.items as OutboundSummaryLine[],
    extractedOn: (data.extracted_on ?? null) as string | null,
    period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
    pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
  };
}
export type InboundSummaryLine = {
    receiveNo: string | null; receiveDate: string | null; supplierName: string | null; programmeName: string | null;
    referenceDocNo: string | null; productCode: string | null; productDesc: string | null; batchNo: string | null;
    expiryDate: string | null; quantity: number; uom: string | null; unitCost: number; totalCost: number;
    packQty: number; length: number; width: number; height: number; grossWeight: number; cartons: number; cbm: number;
    qcStatus: string | null; createdUser: string | null; office: string | null;
};

export type InboundSummaryData = {
    items: InboundSummaryLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchInboundSummaryReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<InboundSummaryData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/inbound-summary/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as InboundSummaryLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}


export type AbcInventoryLine = {
    productCode: string | null; productDesc: string | null; batchNo: string | null; expiryDate: string | null;
    programmeName: string | null; stockBalance: number; uom: string | null;
    qcPending: number; qcPassed: number; qcFailed: number; quarantine: number; disposed: number; damaged: number;
    reserved: number; available: number;
    region: string | null; province: string | null; lgu: string | null; warehouseName: string | null;
};

export type AbcInventoryData = {
    items: AbcInventoryLine[];
    extractedOn: string | null;
    pagination: ReportPagination | null;
};

export async function fetchAbcInventoryReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<AbcInventoryData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);
    params.delete("from_date");
    params.delete("to_date");

    const response = await apiFetch(`/api/reports/abc-inventory/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as AbcInventoryLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}
export type StockCardLine = {
    transactionType: string | null; transactionNo: string | null; transactionDate: string | null;
    batchNo: string | null; lotNo: string | null; receivedQty: number; issuedQty: number; adjustmentQty: number;
    contractNo: string | null; productCode: string | null; productDesc: string | null; warehouseName: string | null;
};

export type StockCardData = {
    items: StockCardLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchStockCardReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<StockCardData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/stock-card/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as StockCardLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type MovementPerSkuLine = {
    warehouseName: string | null; productCode: string | null; productDesc: string | null; uom: string | null;
    batchNo: string | null; expiryDate: string | null; bin: string | null; sourceDocNo: string | null;
    qcStatus: string | null; endUser: string | null; transactionDate: string | null; transactionNo: string | null;
    receivedQty: number; issuedQty: number; adjustmentQty: number; disposeQty: number;
    balanceQty: number; unitCost: number; stockValue: number; againstName: string | null;
};

export type MovementPerSkuData = {
    items: MovementPerSkuLine[];
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchMovementPerSkuReportData(
    templateId: number | null,
    filters?: ReportFilters,
    page = 1,
    perPage?: number,
    includeZero = false
): Promise<MovementPerSkuData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    if (includeZero) params.set("include_zero", "1");
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/movement-per-sku/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as MovementPerSkuLine[],
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}


export type QuarterlyStockOutSummaryLine = {
    productCode: string | null; productDesc: string | null; productGroup: string | null; facilityType: string | null;
    facilities: number; reported: number; stocked: number; stockout: number;
};

export type QuarterlyStockOutDetailLine = {
    productCode: string | null; productDesc: string | null; productGroup: string | null; facilityType: string | null;
    facilityName: string | null; stockBalance: number; status: string | null;
};

export type QuarterlyStockOutView = "summary" | "detail";

export type QuarterlyStockOutTotals = {
    rows: number; reported: number; stocked: number; stockout: number; balance: number;
};

export type QuarterlyStockOutData = {
    view: QuarterlyStockOutView;
    summary: QuarterlyStockOutSummaryLine[];
    detail: QuarterlyStockOutDetailLine[];
    year: string | null;
    quarter: number;
    totals: QuarterlyStockOutTotals | null;
    extractedOn: string | null;
    pagination: ReportPagination | null;
};

export async function fetchQuarterlyStockOutReportData(
    templateId: number | null,
    filters: ReportFilters | undefined,
    quarter: number,
    view: QuarterlyStockOutView,
    page = 1,
    perPage?: number,
    sort: "stocked" | "code" = "stocked"
): Promise<QuarterlyStockOutData> {
    const params = new URLSearchParams();
    if (templateId) params.set("template_id", String(templateId));
    params.set("quarter", String(quarter));
    params.set("view", view);
    params.set("sort", sort);
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/quarterly-stock-out/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;
    const v = (data.view ?? view) as QuarterlyStockOutView;

    return {
        view: v,
        summary: v === "summary" ? (data.items as QuarterlyStockOutSummaryLine[]) : [],
        detail: v === "detail" ? (data.items as QuarterlyStockOutDetailLine[]) : [],
        year: (data.year ?? null) as string | null,
        quarter: Number(data.quarter ?? quarter),
        totals: (data.totals ?? null) as QuarterlyStockOutTotals | null,
        extractedOn: (data.extracted_on ?? null) as string | null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type ExpiredDrugListLine = {
    warehouse: string | null; region: string | null; province: string | null; city: string | null; healthFacility: string | null;
    productCode: string | null; productDesc: string | null; batchNo: string | null; expiryDate: string | null;
    vvmStage: string | null; qcStatus: string | null; qtyExpired: number; uom: string | null; poNumber: string | null;
};

export type ExpiredDrugListData = {
    items: ExpiredDrugListLine[];
    totalQty: number;
    extractedOn: string | null;
    pagination: ReportPagination | null;
};

export async function fetchExpiredDrugListReportData(
    templateId: number | null,
    filters: ReportFilters | undefined,
    page = 1,
    perPage?: number
): Promise<ExpiredDrugListData> {
    const params = new URLSearchParams();
    if (templateId && templateId > 0) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/expired-drug-list/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: (data.items ?? []) as ExpiredDrugListLine[],
        totalQty: Number(data.total_qty ?? 0),
        extractedOn: (data.extracted_on ?? null) as string | null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type NearExpirySupplierLine = {
    warehouse: string | null; region: string | null; province: string | null; city: string | null; healthFacility: string | null;
    healthFacilityType: string | null; productCode: string | null; productDesc: string | null; batchNo: string | null;
    expiryDate: string | null; vvmStage: string | null; uom: string | null; productGroup: string | null;
    programmeCode: string | null; programmeName: string | null;
    bucket: number; stockBalance: number; unitCost: number; totalValue: number;
    poNumber: string | null; manufacturerCode: string | null; manufacturerName: string | null;
    supplierCode: string | null; supplierName: string | null;
};

export const NEAR_EXPIRY_BUCKETS = [1, 3, 6, 9, 12, 24, 36] as const;

export type NearExpirySupplierTotals = { qty: number; value: number; buckets: Record<string, number> };

export type NearExpirySupplierData = {
    items: NearExpirySupplierLine[];
    totals: NearExpirySupplierTotals | null;
    extractedOn: string | null;
    pagination: ReportPagination | null;
};

export async function fetchNearExpirySupplierReportData(
    templateId: number | null,
    filters: ReportFilters | undefined,
    page = 1,
    perPage?: number
): Promise<NearExpirySupplierData> {
    const params = new URLSearchParams();
    if (templateId && templateId > 0) params.set("template_id", String(templateId));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/near-expiry-supplier/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: (data.items ?? []) as NearExpirySupplierLine[],
        totals: (data.totals ?? null) as NearExpirySupplierTotals | null,
        extractedOn: (data.extracted_on ?? null) as string | null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}
export type AllocationListDetailLine = {
    allocationNo: string | null; allocationDate: string | null; postedDate: string | null; status: string | null;
    priority: string | null; region: string | null; province: string | null; city: string | null; office: string | null;
    issuingWarehouseCode: string | null; issuingWarehouse: string | null;
    receivingWarehouseCode: string | null; receivingWarehouse: string | null; healthFacilityType: string | null;
    productCode: string | null; productDesc: string | null; uom: string | null;
    programmeCode: string | null; programmeName: string | null;
    allocatedQty: number; issueNo: string | null; issuedQty: number | null; receiptNo: string | null; receivedQty: number | null;
    movementStatus: string | null; remark: string | null;
};

export type AllocationListDetailTotals = { allocated: number; issued: number; received: number };

export type AllocationListDetailData = {
    items: AllocationListDetailLine[];
    totals: AllocationListDetailTotals;
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchAllocationListDetailReportData(
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<AllocationListDetailData> {
    const params = new URLSearchParams();
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/allocation-list-detail/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as AllocationListDetailLine[],
        totals: (data.totals ?? { allocated: 0, issued: 0, received: 0 }) as AllocationListDetailTotals,
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}
export type StockAdjustmentDetailLine = {
    adjustmentNo: string | null; adjustmentDate: string | null; postedDate: string | null;
    warehouseCode: string | null; warehouse: string | null;
    region: string | null; province: string | null; city: string | null; office: string | null; healthFacilityType: string | null;
    productCode: string | null; productDesc: string | null; productGroup: string | null; uom: string | null;
    batchNo: string | null; expiryDate: string | null; vvmStage: string | null;
    adjustmentType: string | null; adjustmentReason: string | null;
    lineQty: number; batchQty: number; unitPrice: number | null;
    manufacturer: string | null; programmeCode: string | null; programmeName: string | null;
    sourceDocumentNo: string | null; stockBookPageNo: string | null; remark: string | null;
};

export type StockAdjustmentDetailTotals = { plus: number; minus: number; adjustments: number };

export type StockAdjustmentDetailData = {
    items: StockAdjustmentDetailLine[];
    totals: StockAdjustmentDetailTotals;
    extractedOn: string | null;
    period: { fromDate: string; toDate: string } | null;
    pagination: ReportPagination | null;
};

export async function fetchStockAdjustmentDetailReportData(
    filters?: ReportFilters,
    page = 1,
    perPage?: number
): Promise<StockAdjustmentDetailData> {
    const params = new URLSearchParams();
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);

    const response = await apiFetch(`/api/reports/stock-adjustment-detail/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as StockAdjustmentDetailLine[],
        totals: (data.totals ?? { plus: 0, minus: 0, adjustments: 0 }) as StockAdjustmentDetailTotals,
        extractedOn: (data.extracted_on ?? null) as string | null,
        period: data.period ? { fromDate: data.period.from_date, toDate: data.period.to_date } : null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export type AdjustmentReasonOption = { id: string; name: string; type: string };

let adjustmentReasonCache: AdjustmentReasonOption[] | null = null;

export async function fetchAdjustmentReasonOptions(search: string): Promise<AdjustmentReasonOption[]> {
    if (!adjustmentReasonCache) {
        try {
            const response = await apiFetch(`/api/reports/filters/adjustment-reasons`);
            const data = await response.json();
            adjustmentReasonCache = data.reasons as AdjustmentReasonOption[];
        } catch {
            return [];
        }
    }
    const q = search.trim().toLowerCase();
    return q ? adjustmentReasonCache.filter((r) => r.name.toLowerCase().includes(q)) : adjustmentReasonCache;
}
export type StockAvailabilityLine = {
    fiscalYear: string | null; quarter: number;
    region: string | null; province: string | null; city: string | null; office: string | null;
    warehouseCode: string | null; warehouse: string | null; healthFacilityType: string | null;
    accessMode: string | null; reported: boolean; dataEntryNo: string | null;
    productCode: string | null; productDesc: string | null; uom: string | null; productGroup: string | null;
    openingBalance: number; receivedQty: number; issuedQty: number; requestedQty: number; disposedQty: number;
    stockBalance: number; consumption: number; amc: number; stockOnHand: number; mos: number | null;
    qcPendingQty: number; qcPassedQty: number; qcFailedQty: number; reservedQty: number; availableQty: number;
};

export type StockAvailabilityData = {
    items: StockAvailabilityLine[];
    periodId: number | null;
    quarter: number;
    fiscalYear: string | null;
    extractedOn: string | null;
    pagination: ReportPagination | null;
};

export async function fetchStockAvailabilityReportData(
    filters: ReportFilters | undefined,
    periodId: number | null,
    quarter: number,
    page = 1,
    perPage?: number
): Promise<StockAvailabilityData> {
    const params = new URLSearchParams();
    params.set("quarter", String(quarter));
    params.set("page", String(page));
    if (perPage) params.set("per_page", String(perPage));
    applyFilters(params, filters);
    params.delete("period_id");
    params.delete("month_id");
    params.delete("from_date");
    params.delete("to_date");
    if (periodId) params.set("period_id", String(periodId));

    const response = await apiFetch(`/api/reports/stock-availability-consumption/data?${params.toString()}`, {}, REPORT_TIMEOUT_MS);
    const data = await response.json();
    const p = data.pagination;

    return {
        items: data.items as StockAvailabilityLine[],
        periodId: (data.period_id ?? null) as number | null,
        quarter: Number(data.quarter ?? quarter),
        fiscalYear: (data.fiscal_year ?? null) as string | null,
        extractedOn: (data.extracted_on ?? null) as string | null,
        pagination: p ? { page: p.page, perPage: p.per_page, total: p.total, totalPages: p.total_pages } : null,
    };
}

export async function fetchStockAvailabilityFiscalYears(): Promise<FiscalYearOption[]> {
    try {
        const response = await apiFetch("/api/reports/stock-availability-consumption/fiscal-years");
        const data = await response.json();
        return (data.fiscal_years as Array<Record<string, unknown>>).map((y) => ({
            periodId: y.period_id as number,
            label: y.label as string,
            fromDate: y.from_date as string,
            toDate: y.to_date as string,
            isCurrent: Boolean(y.is_current),
        }));
    } catch {
        return [];
    }
}



