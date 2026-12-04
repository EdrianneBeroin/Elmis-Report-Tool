<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpAbcInventoryQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY X.[Region], X.[Province], X.[LGU], X.[Warehouse Name], X.WarehouseId, X.[Product Code], X.ProductId, X.[Batch No], X.[Expiry Date], X.[Programme Name], X.[Stock Balance], X.[QC Pending Quantity], X.[Reserved Quantity]';

    public static function run(
        int $tenantId,
        int $userId,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $productGroupIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        bool $useDefaultOffice,
        bool $includeZero = false,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
    ): array {
        $total = 0;

        $sql = self::build(
            $tenantId, $userId,
            self::intList($warehouseIds), self::intList($productIds), self::intList($productGroupIds),
            self::intList($provinceIds), self::intList($districtIds), self::intList($llgIds), self::intList($sdpIds),
            $useDefaultOffice, $includeZero, $page, $perPage,
        );

        $stmt = DB::connection('sqlsrv_report')->getPdo()->query($sql);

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
        int $userId,
        ?string $warehouses,
        ?string $products,
        ?string $productGroups,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        bool $useDefaultOffice,
        bool $includeZero,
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

        $zeroWhere = $includeZero ? '' : "
WHERE NOT (X.[Stock Balance] = 0 AND X.[QC Pending Quantity] = 0 AND X.[QC Passed Quantity] = 0
       AND X.[QC Failed Quantity] = 0 AND X.[Quarantine Quantity] = 0 AND X.[Disposed Quantity] = 0
       AND X.[Damaged Quantity] = 0 AND X.[Reserved Quantity] = 0 AND X.[Available for Allocation Quantity] = 0)";

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{WH_WHERE}}', '{{ST_WHERE}}', '{{ZERO_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, $whWhere, $stWhere, $zeroWhere, $totalColumn, self::ORDER_BY, $paging],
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
        return <<<'ABCINVENTORY'
SET NOCOUNT ON;
{{DECLARE}}
SELECT F.WarehouseId, F.WarehouseName, F.QuarantineWarehouseId, K.HealthFacilityId
     , K.ProvinceEng AS Region, K.DistrictEng AS Province, K.LLGEng AS LGU
INTO #W
FROM [inventory].[Warehouse] F WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = F.TenantId AND K.OrgId = F.BusinessUnitId
WHERE F.TenantId = {{TENANT_ID}}
  AND F.IsQuarantine = 0{{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_W ON #W(WarehouseId);

SELECT WarehouseId AS StockWh, WarehouseId INTO #M FROM #W
UNION
SELECT QuarantineWarehouseId, WarehouseId FROM #W WHERE ISNULL(QuarantineWarehouseId, 0) <> 0;
CREATE CLUSTERED INDEX IX_M ON #M(StockWh);

SELECT A.ProductId, A.WarehouseId AS StockWh, M.WarehouseId, A.BatchNo, A.ExpiryDate, A.ProgrammeId, A.OrgId
     , SUM(A.BalQty) AS Bal
INTO #S
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
INNER JOIN #M M ON M.StockWh = A.WarehouseId
WHERE A.TenantId = {{TENANT_ID}}
  AND A.DocType <> 1265{{ST_WHERE}}
GROUP BY A.ProductId, A.WarehouseId, M.WarehouseId, A.BatchNo, A.ExpiryDate, A.ProgrammeId, A.OrgId
OPTION (RECOMPILE);

SELECT A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId
     , CASE WHEN A.QcStatus IN (0, 2) THEN 2 ELSE A.QcStatus END AS QcStatus
     , SUM(A.BalQty) AS QCQty
INTO #QC
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}}
  AND A.BalQty > 0
  AND A.WarehouseId IN (SELECT StockWh FROM #M)
  AND A.ProductId IN (SELECT ProductId FROM #S)
GROUP BY A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, CASE WHEN A.QcStatus IN (0, 2) THEN 2 ELSE A.QcStatus END
OPTION (RECOMPILE);

SELECT A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, SUM(A.BalQty) AS DMGQty
INTO #DMG
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
INNER JOIN [inventory].[StockAdjustmentDetail] SAD WITH (NOLOCK)
    ON SAD.TenantId = A.TenantId AND SAD.AdjustmentId = A.DocId AND SAD.LineId = A.LineId
   AND SAD.ProductId = A.ProductId AND SAD.WarehouseId = A.WarehouseId AND SAD.ProgrammeId = A.ProgrammeId
INNER JOIN [inventory].[StockAdjustmentReasonHeader] ARH WITH (NOLOCK)
    ON ARH.TenantId = A.TenantId AND ARH.ReasonId = SAD.AdjustmentResonId AND ARH.TypeId = 4
WHERE A.TenantId = {{TENANT_ID}}
  AND A.DocType = 1042 AND A.BalQty > 0 AND A.QcStatus = 6
  AND A.WarehouseId IN (SELECT WarehouseId FROM #W)
  AND A.ProductId IN (SELECT ProductId FROM #S)
GROUP BY A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId
OPTION (RECOMPILE);

SELECT A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, ABS(SUM(A.Qty)) AS ResQty
INTO #RES
FROM [inventory].[Stock] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}}
  AND A.IsReserve = 1
  AND A.WarehouseId IN (SELECT StockWh FROM #M)
  AND A.ProductId IN (SELECT ProductId FROM #S)
GROUP BY A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId
OPTION (RECOMPILE);

SELECT A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, SUM(A.Qty) AS DisposedQty
INTO #DSP
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}}
  AND A.DocType = 1265
  AND A.WarehouseId IN (SELECT QuarantineWarehouseId FROM #W)
  AND A.ProductId IN (SELECT ProductId FROM #S)
GROUP BY A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId
OPTION (RECOMPILE);

SELECT X.[Product Code], X.[Product Description], X.[Batch No], X.[Expiry Date], X.[Programme Name]
     , X.[Stock Balance], X.[Default UOM], X.[QC Pending Quantity], X.[QC Passed Quantity], X.[QC Failed Quantity]
     , X.[Quarantine Quantity], X.[Disposed Quantity], X.[Damaged Quantity], X.[Reserved Quantity]
     , X.[Available for Allocation Quantity], X.[Region], X.[Province], X.[LGU], X.[Warehouse Name]{{TOTAL_COLUMN}}
FROM (
    SELECT S.ProductId, W.WarehouseId
         , B.ProductCode AS [Product Code], B.ProductDesc AS [Product Description]
         , S.BatchNo AS [Batch No], S.ExpiryDate AS [Expiry Date], H.[Description] AS [Programme Name]
         , SUM(S.Bal) AS [Stock Balance], G.ListValue AS [Default UOM]
         , ISNULL(I.QCQty, 0) AS [QC Pending Quantity]
         , ISNULL(IA.QCQty, 0) AS [QC Passed Quantity]
         , ISNULL(IB.QCQty, 0) AS [QC Failed Quantity]
         , ISNULL(QUR.QCQty, 0) - ISNULL(DMG.DMGQty, 0) AS [Quarantine Quantity]
         , ISNULL(DSP.DisposedQty, 0) AS [Disposed Quantity]
         , ISNULL(DMG.DMGQty, 0) AS [Damaged Quantity]
         , ISNULL(J.ResQty, 0) AS [Reserved Quantity]
         , ISNULL(SUM(S.Bal), 0) - ISNULL(J.ResQty, 0) - ISNULL(I.QCQty, 0) - ISNULL(IB.QCQty, 0) - ISNULL(QUR.QCQty, 0)
               AS [Available for Allocation Quantity]
         , W.Region AS [Region], W.Province AS [Province], W.LGU AS [LGU], W.WarehouseName AS [Warehouse Name]
    FROM #S S
    INNER JOIN #W W ON W.WarehouseId = S.WarehouseId
    INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = {{TENANT_ID}} AND B.ProductId = S.ProductId
    INNER JOIN [system].[ListValue] G WITH (NOLOCK)
        ON G.TenantId = {{TENANT_ID}} AND G.OrgId = S.OrgId AND G.ListId = 88 AND G.ListValueId = B.UOMId
    INNER JOIN [purchase].[Donor] H WITH (NOLOCK)
        ON H.TenantId = {{TENANT_ID}} AND H.DonorId = S.ProgrammeId AND H.DocType = 1280
    LEFT JOIN #QC I ON I.ProductId = S.ProductId AND I.WarehouseId = S.StockWh AND I.BatchNo = S.BatchNo
                   AND I.ProgrammeId = S.ProgrammeId AND I.QcStatus = 1
    LEFT JOIN #QC IA ON IA.ProductId = S.ProductId AND IA.WarehouseId = S.StockWh AND IA.BatchNo = S.BatchNo
                    AND IA.ProgrammeId = S.ProgrammeId AND IA.QcStatus = 2
    LEFT JOIN #QC IB ON IB.ProductId = S.ProductId AND IB.WarehouseId = W.QuarantineWarehouseId AND IB.BatchNo = S.BatchNo
                    AND IB.ProgrammeId = S.ProgrammeId AND IB.QcStatus = 3
    LEFT JOIN #QC QUR ON QUR.ProductId = S.ProductId AND QUR.WarehouseId = S.StockWh AND QUR.BatchNo = S.BatchNo
                     AND QUR.ProgrammeId = S.ProgrammeId AND QUR.QcStatus = 6
    LEFT JOIN #RES J ON J.ProductId = S.ProductId AND J.WarehouseId = S.StockWh AND J.BatchNo = S.BatchNo
                    AND J.ProgrammeId = S.ProgrammeId
    LEFT JOIN #DMG DMG ON DMG.ProductId = S.ProductId AND DMG.WarehouseId = W.WarehouseId AND DMG.BatchNo = S.BatchNo
                      AND DMG.ProgrammeId = S.ProgrammeId
    LEFT JOIN #DSP DSP ON DSP.ProductId = S.ProductId AND DSP.WarehouseId = W.QuarantineWarehouseId AND DSP.BatchNo = S.BatchNo
                      AND DSP.ProgrammeId = S.ProgrammeId
    WHERE EXISTS (SELECT 1 FROM [system].[ListValue] E WITH (NOLOCK)
                  WHERE E.TenantId = {{TENANT_ID}} AND E.OrgId = B.OrgId AND E.ListId = 27 AND E.ListValueId = B.ProductGroupId)
      AND EXISTS (SELECT 1 FROM [system].[ListValue] HF WITH (NOLOCK)
                  WHERE HF.TenantId = {{TENANT_ID}} AND HF.OrgId = S.OrgId AND HF.ListId = 117 AND HF.ListValueId = W.HealthFacilityId)
    GROUP BY S.ProductId, W.WarehouseId, B.ProductCode, B.ProductDesc, S.BatchNo, S.ExpiryDate, H.[Description], G.ListValue
           , I.QCQty, IA.QCQty, IB.QCQty, QUR.QCQty, J.ResQty, DMG.DMGQty, DSP.DisposedQty
           , W.Region, W.Province, W.LGU, W.WarehouseName
) X{{ZERO_WHERE}}
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);
ABCINVENTORY;
    }
}
