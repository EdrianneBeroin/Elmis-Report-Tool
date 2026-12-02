<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Outbound Summary Report (old eLMIS form 6279, print layout template 20060, over [reports].[CommodityIssueDetail]),
// rewritten filter-first. One row per issue line (shipment + line + batch), like the old print.
//   1. #L: issue lines in scope (date, warehouse, product, office), quantities added up per line.
//   2. Lookups only for those lines: recipient names, requisition (allocation list) no., packing, release date.
//   3. Rows + offline (mobile) issues, one page, ordered like the template: Posted Date, Shipment No.
//
// Print column  ->  source (checked against the old proc on 2026-12-01, shipments RITMW-CI-2026-10-00661/00662):
//   END-USER            programme (Donor) description
//   Control Number      TransactionDetail.RefDocNo (the allocation list / requisition no.)
//   SOURCE / SUPPLIER   the receiving office name (the old print's HFName)
//   DATE RELEASED       TransactionHeader.ReleasedDate, in the user's local time
//   Qty per carton, H x W x L (cm), Wt   the line's packing unit (product or multi-level packing)
//   RECIPIENT           the name of what the issue was made against (warehouse, supplier, ...)
//   Tracking Number     the shipment (issue) no.
class ErpOutboundSummaryQuery
{
    private const TOTAL_COLUMN = '__total';

    // One PDF section per issuing office, then template 20060's order: Posted Date, Shipment No.
    // Extra columns at the end keep the order fixed, so paging never repeats or skips a row between pages.
    private const ORDER_BY = 'ORDER BY X.[Office], X.[Posted Date], X.[Shipment No], X.[SKU], X.[Batch No], X.[Exp Date], X.[Control No], X.[Unit Cost], X.[Quantity]';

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
        // The same filters for online lines (A = line, K = issuing office) and offline lines (SH has its own columns).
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
        $offWhere = $off === [] ? '' : "\n      AND ".implode("\n      AND ", $off);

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
        return <<<'OUTBOUNDSUMMARY'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
-- The user picks local dates; PostDate is stored in UTC, so shift by the user's time offset.
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
-- Same switch as the original: in the Philippines a product's own packing unit counts only when it is set.
DECLARE @PackingInfoEnabled BIT = CASE WHEN EXISTS (SELECT 1 FROM [org].[Organization] WITH (NOLOCK)
    WHERE TenantId = {{TENANT_ID}} AND IsBalancingLevel = 1 AND Country = 'Philippines') THEN 1 ELSE 0 END;
{{DECLARE}}
-- 1. Issue lines in scope FIRST, quantities added up per line (the original's first pass).
SELECT A.DocId, A.DocNo, A.PostDate, A.LineId, A.ProductId, A.AgainstId, A.AgainstType
     , A.ProgrammeId, A.PackingUnitId, ISNULL(A.BatchNo, '') AS BatchNo, A.ExpiryDate, A.UnitCost
     , SUM(ISNULL(ABS(A.Qty), 0)) AS Qty
     , S.ProductCode, S.ProductDesc, S.UOMId, W.BusinessUnitId
INTO #L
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
GROUP BY A.DocId, A.DocNo, A.PostDate, A.LineId, A.ProductId, A.AgainstId, A.AgainstType
       , A.ProgrammeId, A.PackingUnitId, ISNULL(A.BatchNo, ''), A.ExpiryDate, A.UnitCost
       , S.ProductCode, S.ProductDesc, S.UOMId, W.BusinessUnitId
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_L ON #L(DocId, LineId);

-- 2a. Recipient names: ONE row per id (supplier, warehouse, employee, reason, reporting entity), this org only.
SELECT Y.AgainstId, Y.AgainstCode, Y.AgainstName
INTO #Ag
FROM (
    SELECT X.*, ROW_NUMBER() OVER (PARTITION BY X.AgainstId ORDER BY X.Pick) AS RN
    FROM (
        SELECT CAST(0 AS BIGINT) AS AgainstId, '' AS AgainstCode, '' AS AgainstName, 0 AS Pick   -- issues against nothing
        UNION ALL
        SELECT A.VendorId, A.VendorCode, A.VendorName, 1
        FROM [purchase].[Vendor] A WITH (NOLOCK)
        WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.VendorId IN (SELECT AgainstId FROM #L)
        UNION ALL
        SELECT A.WarehouseId, A.WarehouseCode, A.WarehouseName, 2 FROM [inventory].[Warehouse] A WITH (NOLOCK)
        WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.WarehouseId IN (SELECT AgainstId FROM #L)
        UNION ALL
        SELECT A.EmpId, A.EmpCode, A.NameWithInitials, 3 FROM [org].[Employee] A WITH (NOLOCK)
        WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.EmpId IN (SELECT AgainstId FROM #L)
        UNION ALL
        SELECT A.ListValueId, A.ListValue, A.ListValue, 4 FROM [system].[ListValue] A WITH (NOLOCK)
        WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.ListId = 30 AND A.ListValueId <> 0
          AND A.ListValueId IN (SELECT AgainstId FROM #L)
        UNION ALL
        SELECT A.ReportingEntityId, A.ReportingEntityCode + '[' + A.ReportingEntityName + ']', A.ReportingEntityName, 5
        FROM [inventory].[ReportingEntity] A WITH (NOLOCK)
        WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.ReportingEntityId IN (SELECT AgainstId FROM #L)
    ) X
) Y
WHERE Y.RN = 1;
CREATE CLUSTERED INDEX IX_Ag ON #Ag(AgainstId);

-- 2b. Packing per product + packing unit, in cm, ONE row per key (product's own packing, or multi-level packing).
SELECT Y.ProductId, Y.UOMId, Y.PackingQty, Y.[Length], Y.Width, Y.Height, Y.GrossWeight
INTO #P
FROM (
    SELECT X.*, ROW_NUMBER() OVER (PARTITION BY X.ProductId, X.UOMId ORDER BY X.Pick) AS RN
    FROM (
        SELECT PD.ProductId, PD.UOMId, PD.PackingQty
             , ISNULL(PD.[Length], 0) * CASE ISNULL(PD.LengthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END AS [Length]
             , ISNULL(PD.Width, 0) * CASE ISNULL(PD.WidthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END AS Width
             , ISNULL(PD.Height, 0) * CASE ISNULL(PD.HeightUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END AS Height
             , PD.GrossWeight, 1 AS Pick
        FROM [inventory].[Product] PD WITH (NOLOCK)
        INNER JOIN [system].[ListValue] LV WITH (NOLOCK)
            ON LV.TenantId = PD.TenantId AND LV.OrgId = PD.OrgId AND LV.ListId = 88 AND LV.ListValueId = PD.PackingUnit
        WHERE PD.TenantId = {{TENANT_ID}} AND PD.OrgId = {{ORG_ID}} AND PD.IsMultiLevelPacking = 0
          AND PD.PackingUnit <> CASE WHEN @PackingInfoEnabled = 1 THEN 0 ELSE -1 END
          AND PD.ProductId IN (SELECT ProductId FROM #L)
        UNION ALL
        SELECT A.ProductId, A.UOMId, A.PackingQty
             , ISNULL(A.[Length], 0) * CASE ISNULL(A.LengthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END
             , ISNULL(A.Width, 0) * CASE ISNULL(A.WidthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END
             , ISNULL(A.Height, 0) * CASE ISNULL(A.HeightUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END
             , A.GrossWeight, 2
        FROM [inventory].[ProductPackingDetails] A WITH (NOLOCK)
        INNER JOIN [inventory].[Product] PD WITH (NOLOCK)
            ON PD.TenantId = A.TenantId AND PD.OrgId = {{ORG_ID}} AND PD.ProductId = A.ProductId AND PD.IsMultiLevelPacking = 1
        INNER JOIN [system].[ListValue] LV WITH (NOLOCK)
            ON LV.TenantId = A.TenantId AND LV.OrgId = {{ORG_ID}} AND LV.ListId = 88 AND LV.ListValueId = A.UOMId
        WHERE A.TenantId = {{TENANT_ID}} AND A.UOMId <> 0
          AND A.ProductId IN (SELECT ProductId FROM #L)
    ) X
) Y
WHERE Y.RN = 1;
CREATE CLUSTERED INDEX IX_P ON #P(ProductId, UOMId);

-- 3. Rows (one per shipment line + batch), plus offline (mobile) issues, one page.
SELECT X.*{{TOTAL_COLUMN}}
FROM (
    SELECT ISNULL(TD.[Description], '') AS [End User]
         , ISNULL(RQ.RefDocNo, '') AS [Control No]
         , CASE WHEN RH.ProcessId = 116 THEN RH.[Subject]
                WHEN L.AgainstType = 1026 THEN AG.AgainstCode
                ELSE N.EngOrgName END AS [Source Supplier]
         , DATEADD(MINUTE, @TimeOffset, RH.ReleasedDate) AS [Date Released]
         , L.ProductCode AS [SKU], L.ProductDesc AS [Item Description], L.ExpiryDate AS [Exp Date]
         , SUM(L.Qty) AS [Quantity], U.ListValue AS [UOM]
         , AVG(L.UnitCost) AS [Unit Cost], SUM(L.Qty) * AVG(L.UnitCost) AS [Total Cost]
         , ISNULL(P.PackingQty, 0) AS [Qty Per Carton]
         , ISNULL(P.Height, 0) AS [Height], ISNULL(P.Width, 0) AS [Width], ISNULL(P.[Length], 0) AS [Length]
         , ISNULL(P.GrossWeight, 0) AS [Weight Kg]
         , AG.AgainstName AS [Recipient]
         , L.DocNo AS [Shipment No]
         , DATEADD(MINUTE, @TimeOffset, L.PostDate) AS [Posted Date]
         , L.BatchNo AS [Batch No]
         , BO.EngOrgName AS [Office]
    FROM #L L
    INNER JOIN #Ag AG ON AG.AgainstId = L.AgainstId
    LEFT JOIN [purchase].[Donor] TD WITH (NOLOCK)
        ON TD.TenantId = {{TENANT_ID}} AND TD.DonorId = L.ProgrammeId AND L.ProgrammeId <> 0
    LEFT JOIN [system].[ListValue] U WITH (NOLOCK)
        ON U.TenantId = {{TENANT_ID}} AND U.OrgId = {{ORG_ID}} AND U.ListId = 88 AND U.ListValueId = L.UOMId
    LEFT JOIN [common].[TransactionHeader] RH WITH (NOLOCK)
        ON RH.TenantId = {{TENANT_ID}} AND RH.DocId = L.DocId
    OUTER APPLY (SELECT TOP 1 R.RefDocNo FROM [common].[TransactionDetail] R WITH (NOLOCK)
                 WHERE R.TenantId = {{TENANT_ID}} AND R.DocId = L.DocId AND R.ProductId = L.ProductId AND R.LineId = L.LineId) RQ
    -- The receiving side: a warehouse and its office.
    LEFT JOIN [inventory].[Warehouse] AW WITH (NOLOCK)
        ON AW.TenantId = {{TENANT_ID}} AND AW.WarehouseId = L.AgainstId
    LEFT JOIN [org].[Organization] N WITH (NOLOCK)
        ON N.TenantId = {{TENANT_ID}} AND N.OrgId = AW.BusinessUnitId
    LEFT JOIN #P P ON P.ProductId = L.ProductId AND P.UOMId = L.PackingUnitId
    -- The issuing office (the print's heading).
    LEFT JOIN [org].[Organization] BO WITH (NOLOCK)
        ON BO.TenantId = {{TENANT_ID}} AND BO.OrgId = L.BusinessUnitId
    GROUP BY L.DocId, L.DocNo, L.PostDate, L.LineId, L.ProductId, L.BatchNo, L.ExpiryDate, L.PackingUnitId, L.ProgrammeId
           , L.AgainstId, L.AgainstType, L.ProductCode, L.ProductDesc
           , TD.[Description], RQ.RefDocNo, RH.ProcessId, RH.[Subject], RH.ReleasedDate, AG.AgainstCode, AG.AgainstName, N.EngOrgName
           , U.ListValue, P.PackingQty, P.Height, P.Width, P.[Length], P.GrossWeight, BO.EngOrgName

    UNION ALL

    -- Offline (mobile) issues: already flat in their own table; no programme, allocation list or packing there.
    SELECT '', '', SH.[HFName], DATEADD(MINUTE, @TimeOffset, SH.[Shipment Date])
         , SH.[Product Code], SH.[Product Description], SH.[ExpiryDate]
         , SUM(SH.[Quantity]), SH.[UOM], AVG(SH.[UnitCost]), SUM(SH.[Quantity]) * AVG(SH.[UnitCost])
         , 0, 0, 0, 0, 0
         , SH.[Against Name], SH.[Shipment No]
         , DATEADD(MINUTE, @TimeOffset, SH.[Posted Date]), CAST(ISNULL(SH.[BatchNo], '') AS NVARCHAR(50))
         , SH.[Post Business Unit Name]
    FROM [schedule].[CommodityIssueDetailMobileOffline] SH WITH (NOLOCK)
    WHERE SH.TenantId = {{TENANT_ID}}
      AND SH.DocStatus = 3
      AND SH.[Posted Date] >= @FromUtc AND SH.[Posted Date] < @ToUtc{{OFF_WHERE}}
    GROUP BY SH.ShipmentId, SH.LineId, SH.[Shipment No], SH.[Shipment Date], SH.[Posted Date], SH.[HFName], SH.[Against Name]
           , SH.[Product Code], SH.[Product Description], SH.[ExpiryDate], SH.[UOM], CAST(ISNULL(SH.[BatchNo], '') AS NVARCHAR(50))
           , SH.[Post Business Unit Name]
) X
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);

DROP TABLE #L;
DROP TABLE #Ag;
DROP TABLE #P;
OUTBOUNDSUMMARY;
    }
}
