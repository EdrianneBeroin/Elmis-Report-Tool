<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Based on [reports].[PurchaseReturnOrderDetails] (ERP form 6372), rewritten filter-first:
//   1. #Docs : only the purchase returns in scope (date range + office / warehouse / product filters)
//   2. lines, batches and lookups ONLY for those documents, one page at a time
// Fixes vs the original (checked 2026-11-19):
//   - the original crashed with "Incorrect syntax near FROM" because template 20075 gave an empty column list;
//   - ProductPackingDetails was joined on product only (up to 7 rows per product), repeating lines;
//   - an unused AuthorizationDetails join, missing NOLOCKs, and INNER JOINs that could drop lines.
class ErpPurchaseReturnQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY D.DocDate DESC, D.DocNo, B.ProductCode';

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        string $fromDate,
        string $toDate,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        bool $useDefaultOffice,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
    ): array {
        $total = 0;

        $sql = self::build(
            $tenantId, $orgId, $userId,
            self::intList($warehouseIds), self::intList($productIds),
            self::intList($provinceIds), self::intList($districtIds), self::intList($llgIds), self::intList($sdpIds),
            $useDefaultOffice, $page, $perPage,
        );

        $pdo = DB::connection('sqlsrv_report')->getPdo();
        $stmt = $pdo->prepare($sql);
        // Dates are bound parameters, never pasted into the SQL text.
        $stmt->bindValue(':from_date', $fromDate);
        $stmt->bindValue(':to_date', $toDate);
        $stmt->execute();

        $rows = [];
        do {
            if ($stmt->columnCount() === 0) {
                continue;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($perPage > 0) {
                    $total = (int) ($row[self::TOTAL_COLUMN] ?? 0);
                    unset($row[self::TOTAL_COLUMN]);
                }
                $rows[] = $row;
            }
        } while ($stmt->nextRowset());

        if ($perPage <= 0) {
            $total = count($rows);
        }

        return $rows;
    }

    public static function build(
        int $tenantId,
        int $orgId,
        int $userId,
        ?string $warehouses,
        ?string $products,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        bool $useDefaultOffice,
        int $page,
        int $perPage,
    ): string {
        // Header-level filters, applied while picking #Docs.
        $docConditions = [];
        if ($provinces !== null) {
            $docConditions[] = "K.ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $docConditions[] = "K.DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $docConditions[] = "K.LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $docConditions[] = "K.SDPId IN ({$sdps})";
        }

        // Default scope: the user's default office, at that office's own level, read ONCE into variables.
        $declare = '';
        if ($useDefaultOffice) {
            $declare = "
DECLARE @HasDefault BIT = 0, @DefRegion INT = 0, @DefProvince INT = 0, @DefCity INT = 0, @DefOffice INT = 0;
SELECT TOP 1 @HasDefault = 1,
       @DefRegion = ISNULL(UOH.ProvinceId, 0), @DefProvince = ISNULL(UOH.DistrictId, 0),
       @DefCity = ISNULL(UOH.LLGId, 0), @DefOffice = ISNULL(UOH.SDPId, 0)
FROM [admin].[UserOrganization] UO WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] UOH WITH (NOLOCK)
    ON UO.TenantId = UOH.TenantId AND UO.BussinessUnitId = UOH.OrgId
WHERE UO.TenantId = {$tenantId} AND UO.UserId = {$userId} AND UO.IsDefault = 1;
";
            $docConditions[] = '(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND K.SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND K.LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND K.DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND K.ProvinceId = @DefRegion)
)';
        }

        // Line-level filters.
        $lineConditions = [];
        if ($warehouses !== null) {
            $lineConditions[] = "C.WarehouseId IN ({$warehouses})";
        }
        if ($products !== null) {
            $lineConditions[] = "C.ProductId IN ({$products})";
        }

        $docWhere = $docConditions === [] ? '' : "\n  AND ".implode("\n  AND ", $docConditions);
        $lineWhere = $lineConditions === [] ? '' : "\nWHERE ".implode("\n  AND ", $lineConditions);

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{DOC_WHERE}}', '{{LINE_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $docWhere, $lineWhere, $totalColumn, self::ORDER_BY, $paging],
            self::sql(),
        );
    }

    // Only digits are allowed into the SQL text (stops SQL injection).
    private static function intList(?string $ids): ?string
    {
        if ($ids === null || trim($ids) === '') {
            return null;
        }

        $parts = array_filter(array_map('trim', explode(',', $ids)), static fn ($v) => $v !== '');
        foreach ($parts as $part) {
            if (preg_match('/^\d{1,19}$/', $part) !== 1) {
                throw new \InvalidArgumentException('Report scope id list must contain only integers.');
            }
        }

        return $parts === [] ? null : implode(',', $parts);
    }

    private static function sql(): string
    {
        return <<<'PURCHASERETURN'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
-- The user picks local dates; PostedDate is stored in UTC, so shift by the user's time offset.
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
-- 1. Return documents in scope FIRST.
SELECT A.DocId, A.DocNo, A.DocDate, A.AgainstId, A.[Description], A.ReferenceNo, A.CurrencyId, A.PostOrgId, A.OrgId,
       A.[Status], A.DistributionType, A.Transporter, A.EmailAddress, A.Destination, A.TelephoneNo, A.TotalWeight,
       A.CompanyName, A.VehicleNo, A.DriverName, A.VehicleType,
       K.ProvinceId, K.DistrictId, K.LLGId, K.SDPId, K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng, K.SDPCode
INTO #Docs
FROM [common].[TransactionHeader] A WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = A.TenantId AND K.OrgId = A.PostOrgId
WHERE A.TenantId = {{TENANT_ID}}
  AND A.DocType = 1097
  AND A.ProcessId = 125
  AND A.PostedDate >= @FromUtc AND A.PostedDate < @ToUtc{{DOC_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_Docs ON #Docs(DocId);

-- 2. Lines and lookups, only for those documents.
SELECT D.DocNo AS [Purchase Return No]
     , DATEADD(MINUTE, @TimeOffset, D.DocDate) AS [Purchase Return Date]
     , V.VendorCode AS [Vendor Code], V.VendorName AS [Vendor Name]
     , D.[Description], ISNULL(D.ReferenceNo, '') AS [ReferenceNo]
     , ISNULL(PG.DonorCode, '') AS [ProgrammeCode], ISNULL(PG.[Description], '') AS [Programme]
     , ISNULL(F.DonorCode, '') AS [DonorCode], ISNULL(F.[Description], '') AS [DonorName]
     , ISNULL(CUR.CurrencyCode, '') AS [CurrencyCode]
     , C.ContractNo AS [Contract No]
     , G.WarehouseCode, G.WarehouseName
     , B.ProductCode
     , CASE WHEN LEN(B.PurchaseDesc) > 0 THEN B.PurchaseDesc ELSE B.ProductDesc END AS [ProductDesc]
     , ISNULL(C.ExtendedDesc, '') AS [ExtendedDesc]
     , ISNULL(PGRP.ListValue, '') AS [ProductGroupCode]
     , ISNULL(U.ListValue, '') AS [UOM]
     , ISNULL(SB.BatchNo, '') AS [BatchNo]
     , C.LotNo
     , C.Qty, C.UnitPrice, C.GrossAmount AS [TotalCost]
     , ISNULL(PU.ListValue, '') AS [PackingUnit]
     , ISNULL(PK.PackingQty, 0) AS [PackingQty]
     , ROUND(C.Qty / NULLIF(ISNULL(PK.PackingQty, 0), 0), 0) AS [PackQty]
     , ISNULL(RR.ListValue, '') AS [Return Reason]
     , ISNULL(C.Remark, '') AS [Remark]
     , C.BaseDocNo
     , CASE C.[Status] WHEN 1 THEN 'Approved' WHEN 2 THEN 'Disapproved' WHEN 3 THEN 'Duplicate / Wrong Encoding'
                       WHEN 4 THEN 'Partial approved' WHEN 5 THEN 'Pending request' ELSE '' END AS [TranStatus]
     , ISNULL(SS.ListValue, '--None--') AS [Type of Distribution]
     , ISNULL(HF.ListValue, '') AS [HealthFacilityType]
     , D.ProvinceEng AS [Province], D.DistrictEng AS [District], D.LLGEng AS [LLG], D.SDPEng AS [SDP], D.SDPCode
     , D.Transporter AS [Name], D.EmailAddress AS [Designation], D.Destination AS [Office Name]
     , D.TelephoneNo AS [Contact Number], D.TotalWeight AS [Total Weight (Kilograms)]
     , D.CompanyName AS [Transporter], D.VehicleNo AS [Vehicle No], D.DriverName AS [Driver Name], D.VehicleType AS [Vehicle Type]{{TOTAL_COLUMN}}
FROM #Docs D
INNER JOIN [common].[TransactionDetail] C WITH (NOLOCK)
    ON C.TenantId = {{TENANT_ID}} AND C.DocId = D.DocId
LEFT JOIN [inventory].[SerialBatchTransaction] SB WITH (NOLOCK)
    ON SB.TenantId = {{TENANT_ID}} AND SB.DocId = D.DocId AND SB.LineId = C.LineId AND SB.ProductId = C.ProductId
INNER JOIN [inventory].[Product] B WITH (NOLOCK)
    ON B.TenantId = {{TENANT_ID}} AND B.ProductId = C.ProductId
LEFT JOIN [purchase].[Vendor] V WITH (NOLOCK)
    ON V.TenantId = {{TENANT_ID}} AND V.VendorId = D.AgainstId
LEFT JOIN [inventory].[Warehouse] G WITH (NOLOCK)
    ON G.TenantId = {{TENANT_ID}} AND G.WarehouseId = C.WarehouseId
LEFT JOIN [system].[ListValue] PGRP WITH (NOLOCK)
    ON PGRP.TenantId = {{TENANT_ID}} AND PGRP.OrgId = {{ORG_ID}} AND PGRP.ListId = 27 AND PGRP.ListValueId = B.ProductGroupId
LEFT JOIN [system].[ListValue] U WITH (NOLOCK)
    ON U.TenantId = {{TENANT_ID}} AND U.OrgId = {{ORG_ID}} AND U.ListId = 88 AND U.ListValueId = B.UOMId
LEFT JOIN [purchase].[Donor] PG WITH (NOLOCK)
    ON PG.TenantId = {{TENANT_ID}} AND PG.DonorId = C.ProgrammeId AND PG.DocType = 1280
LEFT JOIN [org].[Organization] J WITH (NOLOCK)
    ON J.TenantId = {{TENANT_ID}} AND J.OrgId = D.PostOrgId
LEFT JOIN [system].[ListValue] HF WITH (NOLOCK)
    ON HF.TenantId = {{TENANT_ID}} AND HF.OrgId = D.OrgId AND HF.ListId = 117 AND HF.ListValueId = J.HealthFacilityId
-- ONE packing row per product (the original matched every packing level, repeating each line).
OUTER APPLY (SELECT TOP 1 P.PackingQty, P.UOMId
             FROM [inventory].[ProductPackingDetails] P WITH (NOLOCK)
             WHERE P.TenantId = {{TENANT_ID}} AND P.ProductId = B.ProductId
             ORDER BY CASE WHEN P.ReportingPackingLevel = 1 THEN 0 ELSE 1 END, P.PackingLevel) PK
LEFT JOIN [system].[ListValue] PU WITH (NOLOCK)
    ON PU.TenantId = {{TENANT_ID}} AND PU.OrgId = {{ORG_ID}} AND PU.ListId = 88 AND PU.ListValueId = PK.UOMId
LEFT JOIN [system].[ListValue] RR WITH (NOLOCK)
    ON RR.TenantId = {{TENANT_ID}} AND RR.OrgId = {{ORG_ID}} AND RR.ListId = 130 AND RR.ListValueId = C.ReturnReasonId
LEFT JOIN [system].[ListValue] SS WITH (NOLOCK)
    ON SS.TenantId = {{TENANT_ID}} AND SS.OrgId = D.OrgId AND SS.ListId = 140 AND SS.ListValueId = D.DistributionType
-- The original receipt this return points to: its donor and currency.
LEFT JOIN [common].[TransactionHeader] FF WITH (NOLOCK)
    ON FF.TenantId = {{TENANT_ID}} AND FF.DocId = C.RefDocId
LEFT JOIN [purchase].[Donor] F WITH (NOLOCK)
    ON F.TenantId = {{TENANT_ID}} AND F.DonorId = FF.DonorId
LEFT JOIN [finance].[Currency] CUR WITH (NOLOCK)
    ON CUR.TenantId = {{TENANT_ID}} AND CUR.CurrencyId = FF.CurrencyId{{LINE_WHERE}}
{{ORDER_BY}}{{PAGING}};

DROP TABLE #Docs;
PURCHASERETURN;
    }
}
