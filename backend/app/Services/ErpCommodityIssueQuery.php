<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Commodity Issued Detail (old eLMIS form 6279, [reports].[CommodityIssueDetail]), rewritten filter-first.
// Only the columns of the old print are read. Checked against CommodityIssueDetail_v3 on 2026-11-20.
//   1. #Lines: issue lines in scope (date, warehouse, product, product group, office), quantities added up per line.
//   2. Names and lookups are attached only to those lines; offline (mobile) issues are added; one page is returned.
class ErpCommodityIssueQuery
{
    private const TOTAL_COLUMN = '__total';

    // Same order as the print: issuing warehouse, product group, product, then date and issue no.
    // Extra columns at the end keep the order fixed, so paging never repeats or skips a row between pages.
    private const ORDER_BY = 'ORDER BY X.[Warehouse Name], X.[Product Group], X.[Product Code], X.[Issued Date], X.[Issue No], X.[Batch Number], X.[Expiry Date], X.[Unit Cost], X.[Issued Quantity], X.[VVM Stage]';

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        string $fromDate,
        string $toDate,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $productGroupIds,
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
            self::intList($warehouseIds), self::intList($productIds), self::intList($productGroupIds),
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
        ?string $productGroups,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        bool $useDefaultOffice,
        int $page,
        int $perPage,
    ): string {
        // The same filters for online lines (A = line, S = product, K = issuing office)
        // and for offline lines (SH has its own columns).
        $line = [];
        $off = [];
        $add = static function (?string $ids, string $onlineCol, string $offlineCol) use (&$line, &$off): void {
            if ($ids !== null) {
                $line[] = "{$onlineCol} IN ({$ids})";
                $off[] = "{$offlineCol} IN ({$ids})";
            }
        };
        $add($warehouses, 'A.WarehouseId', 'SH.WarehouseId');
        $add($products, 'A.ProductId', 'SH.ProductId');
        $add($productGroups, 'S.ProductGroupId', 'SH.ProductGroupId');
        $add($provinces, 'K.ProvinceId', 'SH.ProvinceId');
        $add($districts, 'K.DistrictId', 'SH.DistrictId');
        $add($llgs, 'K.LLGId', 'SH.LLGId');
        $add($sdps, 'K.SDPId', 'SH.SDPId');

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
            $scope = static fn (string $p) => "(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND {$p}SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND {$p}LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND {$p}DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND {$p}ProvinceId = @DefRegion)
)";
            $line[] = $scope('K.');
            $off[] = $scope('SH.');
        }

        $lineWhere = $line === [] ? '' : "\n  AND ".implode("\n  AND ", $line);
        $offWhere = $off === [] ? '' : "\n  AND ".implode("\n  AND ", $off);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{LINE_WHERE}}', '{{OFF_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $lineWhere, $offWhere, $totalColumn, self::ORDER_BY, $paging],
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

    public static function sql(): string
    {
        return <<<'COMMODITYISSUE'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
-- The user picks local dates; PostDate is stored in UTC, so shift by the user's time offset.
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
-- 1. Issue lines in scope FIRST, quantities added up per line (like the original's GROUP BY).
SELECT A.DocId, A.DocNo, A.LineId, A.ProductId, A.WarehouseId, A.AgainstId, A.AgainstType, A.UnitCost
     , ISNULL(A.BatchNo, '') AS BatchNo, A.ExpiryDate, A.VVMId
     , SUM(ISNULL(ABS(A.Qty), 0)) AS Qty
     , W.WarehouseName, W.BusinessUnitId
     , K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng
INTO #Lines
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
INNER JOIN [inventory].[Warehouse] W WITH (NOLOCK)
    ON W.TenantId = A.TenantId AND W.WarehouseId = A.WarehouseId
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = A.TenantId AND K.OrgId = W.BusinessUnitId
INNER JOIN [inventory].[Product] S WITH (NOLOCK)
    ON S.TenantId = A.TenantId AND S.OrgId = {{ORG_ID}} AND S.ProductId = A.ProductId
WHERE A.TenantId = {{TENANT_ID}}
  AND A.OrgId = {{ORG_ID}}
  AND A.DocType = 1097
  AND A.Qty < 0
  AND A.PostDate >= @FromUtc AND A.PostDate < @ToUtc
  -- Same rule as the original's programme join: no programme, or a programme of type 1280.
  AND (A.ProgrammeId = 0 OR EXISTS (SELECT 1 FROM [purchase].[Donor] PD WITH (NOLOCK)
                                    WHERE PD.TenantId = A.TenantId AND PD.DonorId = A.ProgrammeId AND PD.DocType IN (1280, 0))){{LINE_WHERE}}
GROUP BY A.DocId, A.DocNo, A.LineId, A.ProductId, A.WarehouseId, A.AgainstId, A.AgainstType, A.UnitCost
       , ISNULL(A.BatchNo, ''), A.ExpiryDate, A.VVMId
       , W.WarehouseName, W.BusinessUnitId, K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_Lines ON #Lines(DocId, LineId);

-- 2. Names for those lines only, plus offline (mobile) issues, one page.
SELECT X.*{{TOTAL_COLUMN}}
FROM
(
    SELECT L.DocNo AS [Issue No]
         -- Stored in UTC: shown in the user's local time (same for the offline part below).
         , DATEADD(MINUTE, @TimeOffset, RH.ReleasedDate) AS [Issued Date]
         , ISNULL(Z.ListValue, '') AS [Unit]
         , L.UnitCost AS [Unit Cost]
         , L.Qty AS [Issued Quantity]
         , L.Qty * L.UnitCost AS [Total Amount]
         , L.BatchNo AS [Batch Number]
         , L.ExpiryDate AS [Expiry Date]
         , ISNULL(VV.ListValue, 'N/A') AS [VVM Stage]
         , CASE WHEN RH.ProcessId = 116 THEN 'Received By'
                WHEN L.AgainstType = 1026 THEN ''
                ELSE ISNULL(O.ListValue, '') END AS [HF Type]
         , CASE WHEN RH.ProcessId = 116 THEN RH.[Subject]
                WHEN L.AgainstType = 1026 THEN AG.Code
                ELSE N.EngOrgName END AS [HF Name]
         , ISNULL(PG.ListValue, '') AS [Product Group]
         , S.ProductCode AS [Product Code]
         , S.ProductDesc AS [Product Description]
         , L.WarehouseName AS [Warehouse Name]
         , B.EngOrgName AS [Central Warehouse Name]
         , L.ProvinceEng AS [Region], L.DistrictEng AS [Province], L.LLGEng AS [City], L.SDPEng AS [Office]
    FROM #Lines L
    INNER JOIN [inventory].[Product] S WITH (NOLOCK)
        ON S.TenantId = {{TENANT_ID}} AND S.ProductId = L.ProductId AND S.OrgId = {{ORG_ID}}
    LEFT JOIN [system].[ListValue] PG WITH (NOLOCK)
        ON PG.TenantId = {{TENANT_ID}} AND PG.OrgId = {{ORG_ID}} AND PG.ListId = 27 AND PG.ListValueId = S.ProductGroupId
    LEFT JOIN [system].[ListValue] Z WITH (NOLOCK)
        ON Z.TenantId = {{TENANT_ID}} AND Z.OrgId = {{ORG_ID}} AND Z.ListId = 88 AND Z.ListValueId = S.UOMId
    LEFT JOIN [system].[ListValue] VV WITH (NOLOCK)
        ON VV.TenantId = {{TENANT_ID}} AND VV.OrgId = {{ORG_ID}} AND VV.ListId = 122 AND VV.ListValueId = L.VVMId
    LEFT JOIN [common].[TransactionHeader] RH WITH (NOLOCK)
        ON RH.TenantId = {{TENANT_ID}} AND RH.DocId = L.DocId
    LEFT JOIN [org].[Organization] B WITH (NOLOCK)
        ON B.TenantId = {{TENANT_ID}} AND B.OrgId = L.BusinessUnitId
    -- The receiving side: a warehouse, its office, and that office's health facility type.
    LEFT JOIN [inventory].[Warehouse] AW WITH (NOLOCK)
        ON AW.TenantId = {{TENANT_ID}} AND AW.WarehouseId = L.AgainstId
    LEFT JOIN [org].[Organization] N WITH (NOLOCK)
        ON N.TenantId = {{TENANT_ID}} AND N.OrgId = AW.BusinessUnitId
    LEFT JOIN [system].[ListValue] O WITH (NOLOCK)
        ON O.TenantId = {{TENANT_ID}} AND O.OrgId = {{ORG_ID}} AND O.ListId = 117 AND O.ListValueId = N.HealthFacilityId
    -- Issue type 1026: the HF name is the code of whatever the issue was made against.
    OUTER APPLY (SELECT CASE WHEN L.AgainstType <> 1026 THEN NULL ELSE COALESCE(
            (SELECT TOP 1 V.VendorCode FROM [purchase].[Vendor] V WITH (NOLOCK)
             WHERE V.TenantId = {{TENANT_ID}} AND V.OrgId = {{ORG_ID}} AND V.VendorId = L.AgainstId),
            AW.WarehouseCode,
            (SELECT TOP 1 E.EmpCode FROM [org].[Employee] E WITH (NOLOCK)
             WHERE E.TenantId = {{TENANT_ID}} AND E.OrgId = {{ORG_ID}} AND E.EmpId = L.AgainstId),
            (SELECT TOP 1 LV.ListValue FROM [system].[ListValue] LV WITH (NOLOCK)
             WHERE LV.TenantId = {{TENANT_ID}} AND LV.OrgId = {{ORG_ID}} AND LV.ListId = 30 AND LV.ListValueId = L.AgainstId),
            (SELECT TOP 1 RE.ReportingEntityCode + '[' + RE.ReportingEntityName + ']' FROM [inventory].[ReportingEntity] RE WITH (NOLOCK)
             WHERE RE.TenantId = {{TENANT_ID}} AND RE.OrgId = {{ORG_ID}} AND RE.ReportingEntityId = L.AgainstId)
        ) END AS Code) AG

    UNION ALL

    -- Offline (mobile) issues: already flat in their own table.
    SELECT SH.[Shipment No], DATEADD(MINUTE, @TimeOffset, SH.[Shipment Date]), SH.[UOM], SH.[UnitCost], SH.[Quantity], SH.[Quantity] * SH.[UnitCost]
         , CAST(SH.[BatchNo] AS NVARCHAR(50)), SH.[ExpiryDate], SH.[VVM Stage], SH.[HealthFacilityType], SH.[HFName]
         , SH.[Product Group], SH.[Product Code], SH.[Product Description]
         , SH.[Warehouse Name], SH.[Post Business Unit Name]
         , SH.[ProvinceEng], SH.[DistrictEng], SH.[LLGEng], SH.[SDPEng]
    FROM [schedule].[CommodityIssueDetailMobileOffline] SH WITH (NOLOCK)
    WHERE SH.TenantId = {{TENANT_ID}}
      AND SH.DocStatus = 3
      AND SH.[Posted Date] >= @FromUtc AND SH.[Posted Date] < @ToUtc{{OFF_WHERE}}
) X
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);

DROP TABLE #Lines;
COMMODITYISSUE;
    }
}
