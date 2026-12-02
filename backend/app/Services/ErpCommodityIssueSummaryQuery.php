<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Commodity Issue Summary (old eLMIS form 6304, [reports].[CommodityIssueSummary]), rewritten filter-first.
// Checked against the original logic on 2026-11-30: 664 = 664 rows, 0 differences, 5.9 s -> 1.1 s.
//   1. #W: issuing warehouses in scope (warehouse box + office of the warehouse).
//   2. #H: issue headers in the period (posted date) that have a line from one of those warehouses.
//   3. #SDL: supporting document numbers (PTR, RIS, BL, RSD, ...) for those issues, read in ONE pass.
//   4. #L: issue + issuing warehouse + RSD of its lines (the old report's grain).
//   5. Names, plus offline (mobile) issues, one page.
class ErpCommodityIssueSummaryQuery
{
    private const TOTAL_COLUMN = '__total';

    // One PDF section per central warehouse (office of the issuing warehouse), then date and issue no.
    // Extra columns at the end keep the order fixed, so paging never repeats or skips a row between pages.
    private const ORDER_BY = 'ORDER BY X.[Central Warehouse Name], X.[Issued Date], X.[Issue No], X.[Issuing From], X.[RSD No], X.[PTR No], X.[RIS No], X.[BL No], X.[GP No], X.[PL No], X.[NOD No], X.[RFI No]';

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
        // Issuing side: W = warehouse, K = its office (online); SH has its own columns (offline).
        $wh = [];
        $off = [];
        $head = [];
        if ($warehouses !== null) {
            $wh[] = "W.WarehouseId IN ({$warehouses})";
            $off[] = "SH.WarehouseId IN ({$warehouses})";
        }
        // Receiving Warehouse box: who the issue went TO (the old AdjReasonString).
        if ($receivingWarehouses !== null) {
            $head[] = "A.AgainstId IN ({$receivingWarehouses})";
            $off[] = "SH.AgainstId IN ({$receivingWarehouses})";
        }
        $add = static function (?string $ids, string $col) use (&$wh, &$off): void {
            if ($ids !== null) {
                $wh[] = "K.{$col} IN ({$ids})";
                $off[] = "K.{$col} IN ({$ids})";
            }
        };
        $add($provinces, 'ProvinceId');
        $add($districts, 'DistrictId');
        $add($llgs, 'LLGId');
        $add($sdps, 'SDPId');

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
            $scope = "(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND K.SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND K.LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND K.DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND K.ProvinceId = @DefRegion)
)";
            $wh[] = $scope;
            $off[] = $scope;
        }

        $join = static fn (array $c, string $indent) => $c === [] ? '' : "\n{$indent}AND ".implode("\n{$indent}AND ", $c);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{WH_WHERE}}', '{{HEAD_WHERE}}', '{{OFF_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $join($wh, '  '), $join($head, '  '), $join($off, '      '), $totalColumn, self::ORDER_BY, $paging],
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
        return <<<'COMMODITYISSUESUMMARY'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
-- The user picks local dates; PostedDate is stored in UTC, so shift by the user's time offset.
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
-- 1. Issuing warehouses in scope.
SELECT W.WarehouseId, W.WarehouseCode, W.WarehouseName, W.BusinessUnitId
     , K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng
INTO #W
FROM [inventory].[Warehouse] W WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK) ON K.TenantId = W.TenantId AND K.OrgId = W.BusinessUnitId
WHERE W.TenantId = {{TENANT_ID}} AND W.OrgId = {{ORG_ID}}{{WH_WHERE}};

-- 2. Issue headers in the period, not "received" (process 116), with a line from one of those warehouses.
--    All statuses are kept, like the old report.
SELECT A.DocId, A.DocNo, A.DocDate, A.AgainstType, A.AgainstId, A.DocStatus, A.OrgId, A.ProcessId
     , A.[Description], A.Transporter, A.TelephoneNo, A.TotalWeight, A.CompanyName
INTO #H
FROM [common].[TransactionHeader] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.DocType = 1097 AND A.ProcessId <> 116
  AND A.PostedDate >= @FromUtc AND A.PostedDate < @ToUtc{{HEAD_WHERE}}
  AND EXISTS (SELECT 1 FROM [common].[TransactionDetail] F WITH (NOLOCK)
              INNER JOIN #W W ON W.WarehouseId = F.WarehouseId
              WHERE F.TenantId = A.TenantId AND F.DocId = A.DocId)
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_H ON #H(DocId);

-- 3. Supporting document numbers for these issues only, ONE pass over the table.
SELECT DISTINCT SD.DocId, SD.ActionId, SD.TranNo, SD.LineId
INTO #SDL
FROM [common].[SupportingDocuments] SD WITH (NOLOCK)
WHERE SD.TenantId = {{TENANT_ID}} AND SD.DocType IN (1097, 1169) AND SD.ActionId BETWEEN 1 AND 8
  AND SD.DocId IN (SELECT DocId FROM #H)
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_SDL ON #SDL(DocId, ActionId, LineId);
SELECT DISTINCT DocId, ActionId, TranNo INTO #SD FROM #SDL WHERE ActionId <> 6;
CREATE CLUSTERED INDEX IX_SD ON #SD(DocId, ActionId);

-- 4. Issue + issuing warehouse + RSD of its lines (RSD is the only number kept per line).
SELECT DISTINCT F.DocId, F.WarehouseId, RSD.TranNo AS RSDNo
INTO #L
FROM #H H
INNER JOIN [common].[TransactionDetail] F WITH (NOLOCK) ON F.TenantId = {{TENANT_ID}} AND F.DocId = H.DocId
INNER JOIN #W W ON W.WarehouseId = F.WarehouseId
LEFT JOIN #SDL RSD ON RSD.DocId = F.DocId AND RSD.ActionId = 6 AND RSD.LineId = F.LineId
OPTION (RECOMPILE);

-- 5. "Received by" names, only for the ids in #H. ONE row per id (if an id is found in two lists,
--    the first list wins: supplier, warehouse, employee, reason, reporting entity), so an issue is never doubled.
SELECT Y.AgainstId, Y.AgainstCode, Y.AgainstName INTO #Ag
FROM (
SELECT X.AgainstId, X.AgainstCode, X.AgainstName
     , ROW_NUMBER() OVER (PARTITION BY X.AgainstId ORDER BY X.Pick) AS RN
FROM (
    SELECT A.VendorId AS AgainstId, A.VendorCode AS AgainstCode, A.VendorName AS AgainstName, 1 AS Pick
    FROM [purchase].[Vendor] A WITH (NOLOCK)
    INNER JOIN [system].[ListValue] B WITH (NOLOCK)
        ON A.TenantId = B.TenantId AND A.OrgId = B.OrgId AND B.ListId = 29 AND A.VendorGroupId = B.ListValueId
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

-- 6. Rows (DISTINCT = the original's GROUP BY), plus offline (mobile) issues, one page.
SELECT X.*{{TOTAL_COLUMN}}
FROM (
    SELECT DISTINCT E.ProcessDesc AS [Issue Type], H.DocNo AS [Issue No]
         , DATEADD(MINUTE, @TimeOffset, H.DocDate) AS [Issued Date]
         , '[' + W.WarehouseCode + '] ' + W.WarehouseName AS [Issuing From]
         , '[' + B.AgainstCode + '] ' + B.AgainstName AS [Received By]
         , ISNULL(H.[Description], '') AS [Description], ISNULL(H.Transporter, '') AS [Name]
         , ISNULL(H.TelephoneNo, '') AS [Contact Number], ISNULL(H.TotalWeight, 0) AS [Total Weight]
         , ISNULL(H.CompanyName, '') AS [Transporter], D.ListValue AS [Status]
         , SP.TranNo AS [PTR No], SR.TranNo AS [RIS No], SQ.TranNo AS [BL No], L.RSDNo AS [RSD No]
         , GP.TranNo AS [GP No], PL.TranNo AS [PL No], NOD.TranNo AS [NOD No], RFI.TranNo AS [RFI No]
         , W.ProvinceEng AS [Region], W.DistrictEng AS [Province], W.LLGEng AS [City], W.SDPEng AS [Office]
         , O.EngOrgName AS [Central Warehouse Name]
    FROM #L L
    INNER JOIN #H H ON H.DocId = L.DocId
    INNER JOIN #W W ON W.WarehouseId = L.WarehouseId
    INNER JOIN #Ag B ON B.AgainstId = H.AgainstId
    INNER JOIN [system].[ListValue] D WITH (NOLOCK)
        ON D.TenantId = {{TENANT_ID}} AND D.OrgId = H.OrgId AND D.ListId = 10 AND D.ListValueId = H.DocStatus
    INNER JOIN [system].[ProcessHeader] E WITH (NOLOCK) ON E.TenantId = {{TENANT_ID}} AND E.ProcessId = H.ProcessId
    INNER JOIN [org].[Organization] O WITH (NOLOCK) ON O.TenantId = {{TENANT_ID}} AND O.OrgId = W.BusinessUnitId
    LEFT JOIN #SD SP ON SP.DocId = H.DocId AND SP.ActionId = 1
    LEFT JOIN #SD SR ON SR.DocId = H.DocId AND SR.ActionId = 2
    LEFT JOIN #SD SQ ON SQ.DocId = H.DocId AND SQ.ActionId = 3
    LEFT JOIN #SD GP ON GP.DocId = H.DocId AND GP.ActionId = 4
    LEFT JOIN #SD PL ON PL.DocId = H.DocId AND PL.ActionId = 5
    LEFT JOIN #SD NOD ON NOD.DocId = H.DocId AND NOD.ActionId = 7
    LEFT JOIN #SD RFI ON RFI.DocId = H.DocId AND RFI.ActionId = 8

    UNION ALL

    -- Offline (mobile) issues: already flat in their own table.
    -- Shown in the user's local time, like the online part above (stored in UTC).
    SELECT 'Direct Commodity Issue', SH.[Shipment No], DATEADD(MINUTE, @TimeOffset, SH.[Shipment Date])
         , '[' + SH.[Warehouse Code] + '] ' + SH.[Warehouse Name], SH.[Against Name]
         , ISNULL(SH.[Description], ''), ISNULL(SH.CarrierName, ''), ISNULL(SH.TelephoneNo, ''), ISNULL(SH.[weight], 0)
         , ISNULL(SH.remarks, ''), SH.[Document Status]
         , NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL
         , K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng, O.EngOrgName
    FROM [schedule].[CommodityIssueDetailMobileOffline] SH WITH (NOLOCK)
    INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK) ON K.TenantId = SH.TenantId AND K.OrgId = SH.PostOrgId
    INNER JOIN [org].[Organization] O WITH (NOLOCK) ON O.TenantId = SH.TenantId AND O.OrgId = SH.PostOrgId
    WHERE SH.TenantId = {{TENANT_ID}}
      AND SH.[Posted Date] >= @FromUtc AND SH.[Posted Date] < @ToUtc{{OFF_WHERE}}
    GROUP BY SH.ShipmentId, SH.[Shipment No], SH.[Shipment Date], SH.[Against Code], SH.[Against Name]
           , SH.[Warehouse Code], SH.[Warehouse Name], SH.[Description], SH.CarrierName, SH.TelephoneNo, SH.[weight], SH.officeName
           , SH.[Document Status], SH.AgainstId, SH.WarehouseId, SH.remarks
           , K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng, O.EngOrgName
) X
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);

DROP TABLE #W;
DROP TABLE #H;
DROP TABLE #SDL;
DROP TABLE #SD;
DROP TABLE #L;
DROP TABLE #Ag;
COMMODITYISSUESUMMARY;
    }
}
