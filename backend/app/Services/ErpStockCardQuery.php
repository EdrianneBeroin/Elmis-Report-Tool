<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpStockCardQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY X.[Warehouse Name], X.WarehouseId, X.[Product Code], X.ProductId, X.[Transaction Date], X.[Received Qty] DESC, X.[Issued Qty] ASC, X.IsLine, X.[Transaction No], X.[Batch No], X.[Contract No], X.LineId';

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
        $wh = [];
        if ($warehouses !== null) {
            $wh[] = "F.WarehouseId IN ({$warehouses})";
        }
        if ($provinces !== null) {
            $wh[] = "K.ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $wh[] = "K.DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $wh[] = "K.LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $wh[] = "K.SDPId IN ({$sdps})";
        }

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
            $wh[] = "(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND K.SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND K.LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND K.DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND K.ProvinceId = @DefRegion)
)";
        }

        $st = [];
        if ($products !== null) {
            $st[] = "A.ProductId IN ({$products})";
        }
        if ($productGroups !== null) {
            $st[] = "EXISTS (SELECT 1 FROM [inventory].[Product] PG WITH (NOLOCK)
      WHERE PG.TenantId = A.TenantId AND PG.ProductId = A.ProductId AND PG.ProductGroupId IN ({$productGroups}))";
        }

        $whWhere = $wh === [] ? '' : "\n  AND ".implode("\n  AND ", $wh);
        $stWhere = $st === [] ? '' : "\n  AND ".implode("\n  AND ", $st);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{WH_WHERE}}', '{{ST_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $whWhere, $stWhere, $totalColumn, self::ORDER_BY, $paging],
            self::sql(),
        );
    }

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
        return <<<'STOCKCARD'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
SELECT F.WarehouseId, F.WarehouseName, K.HealthFacilityId
INTO #W
FROM [inventory].[Warehouse] F WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = F.TenantId AND K.OrgId = F.BusinessUnitId
WHERE F.TenantId = {{TENANT_ID}}
  AND F.IsQuarantine = 0
  AND F.WarehouseCode <> ''{{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_W ON #W(WarehouseId);

SELECT A.TenantId, A.SeqId, A.RefId, A.DocId, A.DocType, A.DocNo, A.LineId, A.ProductId, A.WarehouseId
     , A.BatchNo, A.ExpiryDate, A.RackId, A.ProgrammeId, A.QcStatus, A.Qty, A.UnitCost
     , A.PostDate, A.CreatedDate, A.PeriodId, A.OrgId, A.AgainstId, A.RackTransferId
INTO #A
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}}
  AND A.WarehouseId IN (SELECT WarehouseId FROM #W)
  AND A.PostDate < @ToUtc
  AND A.Qty <> 0
  AND A.DocType NOT IN (1266, 1269){{ST_WHERE}}
OPTION (RECOMPILE);
DELETE A FROM #A A
WHERE NOT EXISTS (SELECT 1 FROM [inventory].[Product] B WITH (NOLOCK)
                  INNER JOIN [system].[ListValue] J WITH (NOLOCK)
                      ON J.TenantId = B.TenantId AND J.OrgId = B.OrgId AND J.ListId = 88 AND J.ListValueId = B.UOMId
                  WHERE B.TenantId = A.TenantId AND B.ProductId = A.ProductId AND B.AllowInventory = 1)
   OR NOT EXISTS (SELECT 1 FROM [system].[Module] C WITH (NOLOCK) WHERE C.TenantId = A.TenantId AND C.FormId = A.DocType);
CREATE CLUSTERED INDEX IX_A ON #A(SeqId);

SELECT DISTINCT X.SeqId, X.ReferenceDoc
INTO #REF
FROM (
    SELECT SRD.SeqId, CASE WHEN SRD.DocType = 1045 AND SRD.ReferenceDoc = '' THEN SRD.RefDocNo ELSE SRD.ReferenceDoc END AS ReferenceDoc
    FROM [inventory].[StockRefNoDetails] SRD WITH (NOLOCK)
    WHERE SRD.TenantId = {{TENANT_ID}} AND (SRD.SeqId IN (SELECT SeqId FROM #A) OR SRD.SeqId IN (SELECT RefId FROM #A))
    UNION ALL
    SELECT SRD.SeqId, CASE WHEN SRD.DocType = 1045 AND SRD.ReferenceDoc = '' THEN SRD.RefDocNo ELSE SRD.ReferenceDoc END
    FROM [inventory].[StockRefNoDetailsHistory] SRD WITH (NOLOCK)
    WHERE SRD.TenantId = {{TENANT_ID}} AND (SRD.SeqId IN (SELECT SeqId FROM #A) OR SRD.SeqId IN (SELECT RefId FROM #A))
) X
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_REF ON #REF(SeqId);

SELECT A.ProductId, A.WarehouseId, ISNULL(A.BatchNo, 'N/A') AS BatchNo, A.ExpiryDate, A.ProgrammeId
     , ISNULL(REF.ReferenceDoc, 'N/A') AS ContractNo
     , SUM(CASE WHEN A.Qty > 0 THEN A.Qty ELSE 0 END) AS Received
     , SUM(CASE WHEN A.Qty < 0 THEN -A.Qty ELSE 0 END) AS Issued
INTO #BF
FROM #A A
INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = A.TenantId AND B.ProductId = A.ProductId
LEFT JOIN #REF REF ON REF.SeqId = CASE WHEN A.Qty > 0 THEN A.SeqId ELSE A.RefId END
WHERE A.PostDate < @FromUtc
  AND (A.Qty > 0 OR A.PostDate > '1753-01-01')
  AND B.IsSerial = 0
  AND EXISTS (SELECT 1 FROM [system].[ListValue] H WITH (NOLOCK)
              WHERE H.TenantId = B.TenantId AND H.OrgId = {{ORG_ID}} AND H.ListId = 27 AND H.ListValueId = B.ProductGroupId)
  AND EXISTS (SELECT 1 FROM [system].[ListValue] K WITH (NOLOCK)
              WHERE K.TenantId = B.TenantId AND K.OrgId = {{ORG_ID}} AND K.ListId = 88 AND K.ListValueId = B.ReportingUOMId)
  AND EXISTS (SELECT 1 FROM [system].[ListValue] J WITH (NOLOCK)
              WHERE J.TenantId = B.TenantId AND J.OrgId = {{ORG_ID}} AND J.ListId = 88 AND J.ListValueId = B.UOMId)
  AND EXISTS (SELECT 1 FROM [inventory].[Warehouse] D WITH (NOLOCK)
              INNER JOIN [org].[Organization] G WITH (NOLOCK) ON G.TenantId = D.TenantId AND G.OrgId = D.BusinessUnitId
              INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
                  ON HF.TenantId = G.TenantId AND HF.OrgId = A.OrgId AND HF.ListId = 117 AND HF.ListValueId = G.HealthFacilityId
              WHERE D.TenantId = A.TenantId AND D.WarehouseId = A.WarehouseId)
  AND (A.ProgrammeId = 0 OR EXISTS (SELECT 1 FROM [purchase].[Donor] Z WITH (NOLOCK) WHERE Z.TenantId = A.TenantId AND Z.DonorId = A.ProgrammeId))
GROUP BY A.ProductId, A.WarehouseId, ISNULL(A.BatchNo, 'N/A'), A.ExpiryDate, A.ProgrammeId, ISNULL(REF.ReferenceDoc, 'N/A');

SELECT A.ProductId, A.WarehouseId, A.LineId
     , CASE WHEN A.RackTransferId <> 0 THEN A.RackTransferId ELSE A.DocId END AS DocId
     , CASE WHEN A.Qty < 0 AND ISNULL(TH.ProcessId, 0) = 123 THEN 'Return Shipment'
            WHEN A.RackTransferId <> 0 AND ISNULL(TH.ProcessId, 0) = 123 THEN 'Return Shipment'
            WHEN A.RackTransferId <> 0 THEN 'Bin Transfer'
            ELSE C.ModuleName END AS TranType
     , CASE WHEN A.RackTransferId <> 0 THEN RT.DocNo ELSE A.DocNo END AS TranNo
     , CASE WHEN A.RackTransferId = 0 THEN A.PostDate
            WHEN A.Qty < 0 THEN ISNULL(DATEADD(MINUTE, 2, RT.PostedDate), '1753-01-01')
            ELSE ISNULL(DATEADD(MINUTE, 1, RT.PostedDate), '1753-01-01') END AS PostDate
     , A.BatchNo, A.ExpiryDate, A.CreatedDate, A.UnitCost, A.QcStatus, A.ProgrammeId
     , ISNULL(REF.ReferenceDoc, 'N/A') AS ContractNo
     , SUM(CASE WHEN (A.Qty > 0 AND A.RackTransferId = 0) OR (A.Qty < 0 AND A.RackTransferId <> 0) THEN ABS(A.Qty) ELSE 0 END) AS Received
     , SUM(CASE WHEN (A.Qty < 0 AND A.RackTransferId = 0) OR (A.Qty > 0 AND A.RackTransferId <> 0) THEN ABS(A.Qty) ELSE 0 END) AS Issued
INTO #L
FROM #A A
INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = A.TenantId AND B.ProductId = A.ProductId
INNER JOIN [system].[Module] C WITH (NOLOCK) ON C.TenantId = A.TenantId AND C.FormId = A.DocType
INNER JOIN [inventory].[Warehouse] D WITH (NOLOCK) ON D.TenantId = A.TenantId AND D.WarehouseId = A.WarehouseId
INNER JOIN [org].[OrganizationHierarchy] ORGH WITH (NOLOCK) ON ORGH.TenantId = D.TenantId AND ORGH.OrgId = D.BusinessUnitId
LEFT JOIN [common].[TransactionHeader] TH WITH (NOLOCK)
    ON TH.TenantId = A.TenantId AND TH.OrgId = A.OrgId AND TH.DocId = A.DocId
   AND ((A.Qty > 0 AND TH.DocType = 1045) OR (A.Qty < 0 AND TH.DocType IN (1097, 1281)))
LEFT JOIN [inventory].[RackTransfer] RT WITH (NOLOCK) ON RT.TenantId = A.TenantId AND RT.DocId = A.RackTransferId
LEFT JOIN #REF REF ON REF.SeqId = CASE WHEN A.Qty > 0 THEN A.SeqId ELSE A.RefId END
WHERE A.PostDate >= @FromUtc
  AND B.DocStatus = 3
  AND NOT (A.Qty > 0 AND A.DocType = 1270)
  AND NOT (A.Qty < 0 AND A.RackTransferId = 0 AND A.DocType = 1045)
  AND EXISTS (SELECT 1 FROM [common].[AuditTrial] T WITH (NOLOCK)
              WHERE T.TenantId = A.TenantId AND T.OrgId = A.OrgId AND T.FormId = A.DocType AND T.TranId = A.DocId AND T.ActionType = 'Release')
  AND EXISTS (SELECT 1 FROM [admin].[FinancialPeriod] M WITH (NOLOCK)
              WHERE M.TenantId = A.TenantId AND M.OrgId = A.OrgId AND M.PeriodId = A.PeriodId)
  AND EXISTS (SELECT 1 FROM [system].[ListValue] J WITH (NOLOCK)
              WHERE J.TenantId = B.TenantId AND J.OrgId = B.OrgId AND J.ListId = 88 AND J.ListValueId = B.UOMId)
  AND EXISTS (SELECT 1 FROM [system].[ListValue] H WITH (NOLOCK)
              WHERE H.TenantId = B.TenantId AND H.OrgId = {{ORG_ID}} AND H.ListId = 27 AND H.ListValueId = B.ProductGroupId)
  AND EXISTS (SELECT 1 FROM [system].[ListValue] HF WITH (NOLOCK)
              WHERE HF.TenantId = A.TenantId AND HF.OrgId = A.OrgId AND HF.ListId = 117 AND HF.ListValueId = ORGH.HealthFacilityId)
  AND (A.RackId = 0 OR EXISTS (SELECT 1 FROM [inventory].[Rack] RK WITH (NOLOCK)
              WHERE RK.TenantId = A.TenantId AND RK.RackId = A.RackId AND RK.WarehouseId = A.WarehouseId))
  AND (A.ProgrammeId = 0 OR EXISTS (SELECT 1 FROM [purchase].[Donor] Z WITH (NOLOCK) WHERE Z.TenantId = A.TenantId AND Z.DonorId = A.ProgrammeId))
  AND (ISNULL(TH.DonorId, 0) = 0 OR EXISTS (SELECT 1 FROM [purchase].[Donor] Z WITH (NOLOCK) WHERE Z.TenantId = A.TenantId AND Z.DonorId = TH.DonorId))
  AND (A.AgainstId = 0
       OR EXISTS (SELECT 1 FROM [purchase].[Vendor] V WITH (NOLOCK) WHERE V.TenantId = A.TenantId AND V.VendorId = A.AgainstId AND V.DocStatus = 3)
       OR EXISTS (SELECT 1 FROM [org].[Employee] E WITH (NOLOCK) WHERE E.TenantId = A.TenantId AND E.EmpId = A.AgainstId AND E.DocStatus = 3)
       OR EXISTS (SELECT 1 FROM [inventory].[Warehouse] W2 WITH (NOLOCK)
                  INNER JOIN [org].[OrganizationHierarchy] O2 WITH (NOLOCK) ON O2.TenantId = W2.TenantId AND O2.OrgId = W2.BusinessUnitId
                  INNER JOIN [system].[ListValue] HF2 WITH (NOLOCK)
                      ON HF2.TenantId = W2.TenantId AND HF2.OrgId = W2.OrgId AND HF2.ListId = 117 AND HF2.ListValueId = O2.HealthFacilityId
                  WHERE W2.TenantId = A.TenantId AND W2.WarehouseId = A.AgainstId AND W2.DocStatus = 3)
       OR EXISTS (SELECT 1 FROM [system].[ListValue] LV WITH (NOLOCK)
                  WHERE LV.TenantId = A.TenantId AND LV.OrgId = 0 AND LV.ListId = 30 AND LV.ListValueId = A.AgainstId)
       OR EXISTS (SELECT 1 FROM [inventory].[ReportingEntity] RE WITH (NOLOCK)
                  WHERE RE.TenantId = A.TenantId AND RE.ReportingEntityId = A.AgainstId AND RE.DocStatus = 3))
GROUP BY A.ProductId, A.WarehouseId, A.LineId
       , CASE WHEN A.RackTransferId <> 0 THEN A.RackTransferId ELSE A.DocId END
       , CASE WHEN A.Qty < 0 AND ISNULL(TH.ProcessId, 0) = 123 THEN 'Return Shipment'
              WHEN A.RackTransferId <> 0 AND ISNULL(TH.ProcessId, 0) = 123 THEN 'Return Shipment'
              WHEN A.RackTransferId <> 0 THEN 'Bin Transfer'
              ELSE C.ModuleName END
       , CASE WHEN A.RackTransferId <> 0 THEN RT.DocNo ELSE A.DocNo END
       , CASE WHEN A.RackTransferId = 0 THEN A.PostDate
              WHEN A.Qty < 0 THEN ISNULL(DATEADD(MINUTE, 2, RT.PostedDate), '1753-01-01')
              ELSE ISNULL(DATEADD(MINUTE, 1, RT.PostedDate), '1753-01-01') END
       , SIGN(A.Qty), A.BatchNo, A.ExpiryDate, A.CreatedDate, A.UnitCost, A.QcStatus, A.ProgrammeId, ISNULL(REF.ReferenceDoc, 'N/A')
OPTION (RECOMPILE);

SELECT X.[Transaction Type], X.[Transaction No], X.[Transaction Date], X.[Batch No], X.[Lot No]
     , X.[Received Qty], X.[Issued Qty], X.[AdjustmentQty], X.[Contract No]
     , X.[Product Code], X.[Product Description], X.[Warehouse Name]{{TOTAL_COLUMN}}
FROM (
    SELECT S.ProductId, S.WarehouseId, 0 AS IsLine, 0 AS LineId
         , 'B/F' AS [Transaction Type], 'B/F' AS [Transaction No]
         , DATEADD(MINUTE, @TimeOffset, @FromUtc) AS [Transaction Date]
         , S.BatchNo AS [Batch No], '' AS [Lot No]
         , S.Received AS [Received Qty], S.Issued AS [Issued Qty], 0 AS [AdjustmentQty], S.ContractNo AS [Contract No]
         , B.ProductCode AS [Product Code], B.ProductDesc AS [Product Description], W.WarehouseName AS [Warehouse Name]
    FROM #BF S
    INNER JOIN #W W ON W.WarehouseId = S.WarehouseId
    INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = {{TENANT_ID}} AND B.ProductId = S.ProductId

    UNION ALL

    SELECT S.ProductId, S.WarehouseId, 1, S.LineId
         , S.TranType, S.TranNo, DATEADD(MINUTE, @TimeOffset, S.PostDate)
         , S.BatchNo, '', S.Received, S.Issued, 0, S.ContractNo
         , B.ProductCode, B.ProductDesc, W.WarehouseName
    FROM #L S
    INNER JOIN #W W ON W.WarehouseId = S.WarehouseId
    INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = {{TENANT_ID}} AND B.ProductId = S.ProductId
) X
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);
STOCKCARD;
    }
}
