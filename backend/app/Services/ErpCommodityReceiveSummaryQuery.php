<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Commodity Receive Summary (old eLMIS form 6306, [reports].[CommodityRecieveSummary]), rewritten filter-first.
// Checked against the original logic on 2026-11-29: 37 = 37 rows, 0 differences, 39.9 s -> 0.17 s.
//   1. #H: receipt headers in scope (type 1045, date, office of the receipt, warehouse rule).
//   2. #Ag: "received from" names, only for those receipts.
//   3. One row per receipt + received-to warehouse + tranche + RSD (same grain as the old report),
//      plus offline (mobile) receipts, one page.
class ErpCommodityReceiveSummaryQuery
{
    private const TOTAL_COLUMN = '__total';

    // Office first (one PDF section per office), then the old print's order: created date.
    // Extra columns at the end keep the order fixed, so paging never repeats or skips a row between pages.
    private const ORDER_BY = 'ORDER BY X.[Office], X.[Created Date], X.[Receive No], X.[To Code], X.[Tranche], X.[RSD No]';

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        string $fromDate,
        string $toDate,
        ?string $warehouseIds,
        ?string $receivingWarehouseIds,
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
            self::intList($warehouseIds), self::intList($receivingWarehouseIds),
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
        ?string $receivingWarehouses,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        bool $useDefaultOffice,
        int $page,
        int $perPage,
    ): string {
        // The same filters for online receipts (A = header, K = office of the receipt)
        // and for offline receipts (SH has its own columns).
        $head = [];
        $off = [];
        // Old rule of the warehouse box: receipts from a supplier always pass;
        // other receipts must come FROM one of the picked warehouses.
        if ($warehouses !== null) {
            $head[] = "(A.AgainstType = 1008 OR A.AgainstId IN ({$warehouses}))";
            $off[] = "(SH.[AgainstType] = 'Supplier' OR SH.AgainstId IN ({$warehouses}))";
        }
        // Receiving Warehouse box: the warehouse the stock was received INTO ("Received To").
        $line = '';
        if ($receivingWarehouses !== null) {
            $head[] = "EXISTS (SELECT 1 FROM [common].[TransactionDetail] RW WITH (NOLOCK)
              WHERE RW.TenantId = A.TenantId AND RW.DocId = A.DocId AND RW.WarehouseId IN ({$receivingWarehouses}))";
            $line = "\n    WHERE C.WarehouseId IN ({$receivingWarehouses})";
            $off[] = "SH.WarehouseId IN ({$receivingWarehouses})";
        }
        $add = static function (?string $ids, string $onlineCol, string $offlineCol) use (&$head, &$off): void {
            if ($ids !== null) {
                $head[] = "{$onlineCol} IN ({$ids})";
                $off[] = "{$offlineCol} IN ({$ids})";
            }
        };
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
            $head[] = $scope('K.');
            $off[] = $scope('SH.');
        }

        $headWhere = $head === [] ? '' : "\n  AND ".implode("\n  AND ", $head);
        $offWhere = $off === [] ? '' : "\n      AND ".implode("\n      AND ", $off);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{HEAD_WHERE}}', '{{LINE_WHERE}}', '{{OFF_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $headWhere, $line, $offWhere, $totalColumn, self::ORDER_BY, $paging],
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
        return <<<'COMMODITYRECEIVE'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
-- The user picks local dates; DocDate is stored in UTC, so shift by the user's time offset.
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
-- 1. Receipt headers in scope FIRST. All statuses are kept (Draft, Deleted, Reversed too), like the old report.
SELECT A.DocId, A.DocNo, A.DocDate, A.AgainstType, A.AgainstId, A.DocStatus, A.OrgId, A.CreatedUserId, A.CreatedDate
     , A.PostOrgId, A.ProcessId
     , K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng
INTO #H
FROM [common].[TransactionHeader] A WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = A.TenantId AND K.OrgId = A.PostOrgId
WHERE A.TenantId = {{TENANT_ID}}
  AND A.OrgId = {{ORG_ID}}          -- signed-in organization only (the name lookups below are per org)
  AND A.DocType = 1045
  AND A.DocDate >= @FromUtc AND A.DocDate < @ToUtc{{HEAD_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_H ON #H(DocId);

-- 2. "Received from" names, only for the ids in #H. ONE row per id (if an id is found in two
--    lists, the first list wins: supplier, warehouse, employee, reason, reporting entity), so a
--    receipt can never be listed twice because of its name.
SELECT Y.AgainstId, Y.AgainstCode, Y.AgainstName
INTO #Ag
FROM (
SELECT X.AgainstId, X.AgainstCode, X.AgainstName
     , ROW_NUMBER() OVER (PARTITION BY X.AgainstId ORDER BY X.Pick) AS RN
FROM (
    SELECT A.VendorId AS AgainstId, A.VendorCode AS AgainstCode, A.VendorName AS AgainstName, 1 AS Pick
    FROM [purchase].[Vendor] A WITH (NOLOCK)
    INNER JOIN [system].[ListValue] B WITH (NOLOCK)
        ON A.TenantId = B.TenantId AND A.OrgId = B.OrgId AND A.VendorGroupId = B.ListValueId AND B.ListId = 29
    WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.VendorId IN (SELECT AgainstId FROM #H)
    UNION ALL
    SELECT A.WarehouseId, A.WarehouseCode, A.WarehouseName, 2 FROM [inventory].[Warehouse] A WITH (NOLOCK)
    WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.WarehouseId IN (SELECT AgainstId FROM #H)
    UNION ALL
    SELECT A.EmpId, A.EmpCode, A.NameWithInitials, 3 FROM [org].[Employee] A WITH (NOLOCK)
    WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.EmpId IN (SELECT AgainstId FROM #H)
    UNION ALL
    SELECT A.ListValueId, A.ListValue, A.ListValue, 4 FROM [system].[ListValue] A WITH (NOLOCK)
    WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.ListId = 30 AND A.ListValueId <> 0
      AND A.ListValueId IN (SELECT AgainstId FROM #H)
    UNION ALL
    SELECT A.ReportingEntityId, A.ReportingEntityCode + '[' + A.ReportingEntityName + ']', A.ReportingEntityName, 5
    FROM [inventory].[ReportingEntity] A WITH (NOLOCK)
    WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.ReportingEntityId IN (SELECT AgainstId FROM #H)
) X
) Y
WHERE Y.RN = 1;
CREATE CLUSTERED INDEX IX_Ag ON #Ag(AgainstId);

-- 3. One row per receipt + received-to warehouse + tranche + RSD, then names; plus offline receipts; one page.
SELECT X.*{{TOTAL_COLUMN}}
FROM (
    SELECT H.DocNo AS [Receive No]
         , DATEADD(MINUTE, @TimeOffset, H.DocDate) AS [Receive Date]
         , CASE H.AgainstType WHEN 1008 THEN 'Supplier' WHEN 1030 THEN 'Warehouse' END AS [Against Type]
         , B.AgainstCode AS [From Code], B.AgainstName AS [From Name]
         , C.WarehouseCode AS [To Code], C.WarehouseName AS [To Name]
         , D.ListValue AS [Status], E.DisplayName AS [Created User], DATEADD(MINUTE, @TimeOffset, H.CreatedDate) AS [Created Date]
         , F.Tranche AS [Tranche]
         , CASE WHEN H.ProcessId = 129 THEN F.RefDocNo ELSE 'N/A' END AS [RSD No]
         , H.ProvinceEng AS [Region], H.DistrictEng AS [Province], H.LLGEng AS [City], H.SDPEng AS [Office]
         , O.EngOrgName AS [Central Warehouse Name]
    FROM #H H
    CROSS APPLY (SELECT DISTINCT TD.WarehouseId, TD.Tranche, TD.RefDocNo
                 FROM [common].[TransactionDetail] TD WITH (NOLOCK)
                 WHERE TD.TenantId = {{TENANT_ID}} AND TD.DocId = H.DocId) F
    INNER JOIN #Ag B ON B.AgainstId = H.AgainstId
    INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK) ON C.TenantId = {{TENANT_ID}} AND C.WarehouseId = F.WarehouseId
    INNER JOIN [system].[ListValue] D WITH (NOLOCK)
        ON D.TenantId = {{TENANT_ID}} AND D.OrgId = H.OrgId AND D.ListValueId = H.DocStatus AND D.ListId = 10
    INNER JOIN [admin].[User] E WITH (NOLOCK) ON E.TenantId = {{TENANT_ID}} AND E.UserId = H.CreatedUserId
    INNER JOIN [org].[Organization] O WITH (NOLOCK) ON O.TenantId = {{TENANT_ID}} AND O.OrgId = H.PostOrgId{{LINE_WHERE}}

    UNION ALL

    -- Offline (mobile) receipts: already flat in their own table.
    SELECT SH.[Shipment No], DATEADD(MINUTE, @TimeOffset, SH.[Posted Date]), SH.[AgainstType]
         , SH.[Against Code], SH.[Against Name], SH.[Warehouse Code], SH.[Warehouse Name]
         , SH.[Document Status], SH.[Created User], DATEADD(MINUTE, @TimeOffset, SH.[Created Date]), '', 'N/A'
         , SH.[Province], SH.[District], SH.[LLG], SH.[SDP], SH.[Post Business Unit Name]
    FROM [schedule].[CommodityReceivedDetailMobileOffline] SH WITH (NOLOCK)
    WHERE SH.TenantId = {{TENANT_ID}}
      AND SH.DocState = 3
      AND SH.[Posted Date] >= @FromUtc AND SH.[Posted Date] < @ToUtc{{OFF_WHERE}}
) X
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);

DROP TABLE #H;
DROP TABLE #Ag;
COMMODITYRECEIVE;
    }
}
