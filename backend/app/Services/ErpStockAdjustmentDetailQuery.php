<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpStockAdjustmentDetailQuery
{
    private const TOTAL_COLUMN = '__total';

    private const TOTALS_COLUMNS = ['__t_plus', '__t_minus', '__t_adj'];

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
        ?string $reasonIds,
        bool $useDefaultOffice,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
        ?array &$totals = null,
    ): array {
        $total = 0;
        $totals = ['plus' => 0.0, 'minus' => 0.0, 'adjustments' => 0];

        $sql = self::build(
            $tenantId, $orgId, $userId,
            self::intList($warehouseIds), self::intList($productIds), self::intList($productGroupIds),
            self::intList($provinceIds), self::intList($districtIds), self::intList($llgIds), self::intList($sdpIds),
            self::intList($reasonIds), $useDefaultOffice, $page, $perPage,
        );

        $pdo = DB::connection('sqlsrv_report')->getPdo();
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':from_date', $fromDate);
        $stmt->bindValue(':to_date', $toDate);
        $stmt->execute();

        $rows = [];
        $gotTotals = false;
        do {
            if ($stmt->columnCount() === 0) {
                continue;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($perPage > 0) {
                    $total = (int) ($row[self::TOTAL_COLUMN] ?? 0);
                }
                unset($row[self::TOTAL_COLUMN]);
                if (! $gotTotals && array_key_exists('__t_plus', $row)) {
                    $totals = [
                        'plus' => (float) $row['__t_plus'],
                        'minus' => (float) $row['__t_minus'],
                        'adjustments' => (int) $row['__t_adj'],
                    ];
                    $gotTotals = true;
                }
                foreach (self::TOTALS_COLUMNS as $c) {
                    unset($row[$c]);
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
        ?string $reasons,
        bool $useDefaultOffice,
        int $page,
        int $perPage,
    ): string {
        $where = [];
        if ($warehouses !== null) {
            $where[] = "A.WarehouseId IN ({$warehouses})";
        }
        if ($provinces !== null) {
            $where[] = "O.ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $where[] = "O.DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $where[] = "O.LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $where[] = "O.SDPId IN ({$sdps})";
        }
        if ($products !== null) {
            $where[] = "D.ProductId IN ({$products})";
        }
        if ($productGroups !== null) {
            $where[] = "B.ProductGroupId IN ({$productGroups})";
        }
        if ($reasons !== null) {
            $where[] = "D.AdjustmentResonId IN ({$reasons})";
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
            $where[] = "(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND O.SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND O.LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND O.DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND O.ProvinceId = @DefRegion)
)";
        }

        $filterWhere = $where === [] ? '' : "\n  AND ".implode("\n  AND ", $where);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{FILTER_WHERE}}', '{{TOTAL_COLUMN}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $filterWhere, $totalColumn, $paging],
            self::sql(),
        );
    }

    public static function sql(): string
    {
        return <<<'SAD'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
SELECT A.AdjustmentId, A.AdjustmentNo, A.AdjustmentDate, A.PostedDate, A.PeriodId, A.OrgId, A.ReferenceDoc
     , D.LineId, D.ProductId, D.WarehouseId, D.Qty, D.UnitPrice, D.AdjustmentType, D.AdjustmentResonId
     , D.ManufacturerId, D.ProgrammeId, ISNULL(D.SourceDocId, 0) AS SourceDocId, D.Remark
     , O.ProvinceEng, O.DistrictEng, O.LLGEng, O.SDPEng, O.HealthFacilityId
     , B.ProductCode, B.ProductDesc, B.ProductGroupId, B.UOMId, B.OrgId AS ProductOrgId, B.IsBatch
INTO #SA
FROM [inventory].[StockAdjustmentHeader] A WITH (NOLOCK)
INNER JOIN [inventory].[StockAdjustmentDetail] D WITH (NOLOCK) ON D.TenantId = A.TenantId AND D.AdjustmentId = A.AdjustmentId
INNER JOIN [org].[OrganizationHierarchy] O WITH (NOLOCK) ON O.TenantId = A.TenantId AND O.OrgId = A.PostOrgId
INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = D.TenantId AND B.ProductId = D.ProductId
WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.DocStatus = 3
  AND A.PostedDate >= @FromUtc AND A.PostedDate < @ToUtc
  AND EXISTS (SELECT 1 FROM [admin].[FinancialPeriod] FP WITH (NOLOCK)
              WHERE FP.TenantId = A.TenantId AND FP.OrgId = A.OrgId AND FP.PeriodId = A.PeriodId){{FILTER_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_SA ON #SA(AdjustmentId, LineId);

SELECT S.AdjustmentId, S.LineId, T.BatchNo, T.ExpiryDate, T.UnitCost, T.VVMId, SUM(ABS(T.Qty)) AS BatchQty
INTO #SA_T
FROM #SA S
INNER JOIN [inventory].[StockTransaction] T WITH (NOLOCK)
    ON T.TenantId = {{TENANT_ID}} AND T.OrgId = S.OrgId AND T.DocType = 1042 AND T.DocId = S.AdjustmentId
   AND T.ProductId = S.ProductId AND T.LineId = S.LineId AND T.WarehouseId = S.WarehouseId AND T.RackTransferID = 0
GROUP BY S.AdjustmentId, S.LineId, T.BatchNo, T.ExpiryDate, T.UnitCost, T.VVMId;
CREATE CLUSTERED INDEX IX_SA_T ON #SA_T(AdjustmentId, LineId);

SELECT DISTINCT SourceDocId, ProductId INTO #SA_K FROM #SA WHERE SourceDocId > 0;
SELECT X.DocId, X.ProductId
     , MIN(CASE WHEN X.ReferenceDoc IS NOT NULL AND X.ReferenceDoc != '' THEN X.ReferenceDoc ELSE ISNULL(X.DocNo, '') END) AS DocNo
INTO #SA_S
FROM (
    SELECT SRD.ProductId, SRD.ReferenceDoc
         , CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocId ELSE SRD.DocId END AS DocId
         , CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocNo ELSE SRD.DocNo END AS DocNo
    FROM [inventory].[StockRefNoDetails] SRD WITH (NOLOCK)
    INNER JOIN #SA_K K ON K.ProductId = SRD.ProductId
     AND K.SourceDocId = CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocId ELSE SRD.DocId END
    WHERE SRD.TenantId = {{TENANT_ID}}
    UNION ALL
    SELECT SRD.ProductId, SRD.ReferenceDoc
         , CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocId ELSE SRD.DocId END
         , CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocNo ELSE SRD.DocNo END
    FROM [inventory].[StockRefNoDetailsHistory] SRD WITH (NOLOCK)
    INNER JOIN #SA_K K ON K.ProductId = SRD.ProductId
     AND K.SourceDocId = CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocId ELSE SRD.DocId END
    WHERE SRD.TenantId = {{TENANT_ID}}
) X
GROUP BY X.DocId, X.ProductId;
CREATE UNIQUE CLUSTERED INDEX IX_SA_S ON #SA_S(DocId, ProductId);

SELECT PS.ProductId, PS.WarehouseId, PS.PeriodId, MAX(PS.StockBookPageNo) AS StockBookPageNo
INTO #SA_B
FROM [inventory].[PeriodWiseStockBookPageNumber] PS WITH (NOLOCK)
WHERE PS.TenantId = {{TENANT_ID}} AND PS.StockBookPageNo > 0
  AND EXISTS (SELECT 1 FROM #SA S WHERE S.ProductId = PS.ProductId AND S.WarehouseId = PS.WarehouseId AND S.PeriodId = PS.PeriodId)
GROUP BY PS.ProductId, PS.WarehouseId, PS.PeriodId;
CREATE UNIQUE CLUSTERED INDEX IX_SA_B ON #SA_B(ProductId, WarehouseId, PeriodId);

SELECT LV.ListId, LV.ListValueId, MIN(LV.ListValue) AS ListValue
INTO #SA_L
FROM [system].[ListValue] LV WITH (NOLOCK)
WHERE LV.TenantId = {{TENANT_ID}} AND LV.OrgId = {{ORG_ID}} AND LV.ListId IN (27, 88, 117, 122)
GROUP BY LV.ListId, LV.ListValueId;
CREATE UNIQUE CLUSTERED INDEX IX_SA_L ON #SA_L(ListId, ListValueId);

SELECT CAST(0 AS BIGINT) AS ReasonId, 0 AS TypeId, CAST(N'Physical Inventory' AS NVARCHAR(500)) AS AdjustmentReason
INTO #SA_R
UNION ALL
SELECT R.ReasonId, R.TypeId, R.AdjustmentReason
FROM [inventory].[StockAdjustmentReasonHeader] R WITH (NOLOCK)
WHERE R.TenantId = {{TENANT_ID}};

SELECT S.AdjustmentId, S.LineId, S.AdjustmentNo, S.AdjustmentDate, S.PostedDate, S.AdjustmentType
     , C.WarehouseCode, C.WarehouseName, S.ProductCode, S.ProductDesc, E.ListValue AS ProductGroup, LV.ListValue AS UOM
     , ISNULL(T.BatchNo, 'N/A') AS BatchNo, T.ExpiryDate, T.BatchQty, ABS(S.Qty) AS Quantity
     , CASE WHEN S.IsBatch = 1 OR (S.AdjustmentType = 1 AND ISNULL(F.TypeId, 0) != 5) THEN S.UnitPrice
            ELSE ISNULL(T.UnitCost, 0) END AS UnitPrice
     , F.AdjustmentReason
     , CASE WHEN G.ManufacturerId IS NULL THEN NULL ELSE G.ManufacturerCode + '[' + G.ManufacturerName + ']' END AS Manufacturer
     , DD.DonorCode AS ProgrammeCode, DD.[Description] AS ProgrammeName
     , CASE WHEN S.SourceDocId = 0 THEN S.ReferenceDoc ELSE ISNULL(SDL.DocNo, '') END AS SourceDocumentNo
     , ISNULL(NULLIF(X.ListValue, ''), 'N/A') AS VVMStage
     , ISNULL(PSBN.StockBookPageNo, 0) AS StockBookPageNo
     , S.ProvinceEng, S.DistrictEng, S.LLGEng, S.SDPEng, HFC.ListValue AS HealthFacility, S.Remark
INTO #SA_OUT
FROM #SA S
INNER JOIN #SA_L LV ON S.ProductOrgId = {{ORG_ID}} AND LV.ListId = 88 AND LV.ListValueId = S.UOMId
INNER JOIN #SA_L E ON E.ListId = 27 AND E.ListValueId = S.ProductGroupId
INNER JOIN #SA_R F ON F.ReasonId = S.AdjustmentResonId
INNER JOIN #SA_T T ON T.AdjustmentId = S.AdjustmentId AND T.LineId = S.LineId
INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK) ON C.TenantId = {{TENANT_ID}} AND C.WarehouseId = S.WarehouseId
INNER JOIN #SA_L HFC ON HFC.ListId = 117 AND HFC.ListValueId = S.HealthFacilityId
LEFT JOIN [inventory].[ProductManufacturer] G WITH (NOLOCK) ON G.TenantId = {{TENANT_ID}} AND G.ManufacturerId = S.ManufacturerId
LEFT JOIN #SA_B PSBN ON PSBN.ProductId = S.ProductId AND PSBN.WarehouseId = S.WarehouseId AND PSBN.PeriodId = S.PeriodId
LEFT JOIN #SA_L X ON X.ListId = 122 AND X.ListValueId = T.VVMId
LEFT JOIN #SA_S SDL ON SDL.DocId = S.SourceDocId AND SDL.ProductId = S.ProductId
LEFT JOIN [purchase].[Donor] DD WITH (NOLOCK) ON DD.TenantId = {{TENANT_ID}} AND DD.DonorId = S.ProgrammeId AND DD.DocType = 1280;

DECLARE @Adj INT = (SELECT COUNT(DISTINCT AdjustmentId) FROM #SA_OUT);

SELECT O.AdjustmentNo AS [Adjustment No]
     , CONVERT(VARCHAR(10), DATEADD(MINUTE, @TimeOffset, O.AdjustmentDate), 23) AS [Adjustment Date]
     , CONVERT(VARCHAR(10), DATEADD(MINUTE, @TimeOffset, O.PostedDate), 23) AS [Posted Date]
     , O.WarehouseCode AS [Warehouse Code], O.WarehouseName AS [Warehouse]
     , O.ProvinceEng AS [Region], O.DistrictEng AS [Province], O.LLGEng AS [City], O.SDPEng AS [Office]
     , O.HealthFacility AS [Health Facility Type]
     , O.ProductCode AS [Product Code], O.ProductDesc AS [Product Description], O.ProductGroup AS [Product Group], O.UOM
     , O.BatchNo AS [Batch No]
     , CASE WHEN O.ExpiryDate IS NULL OR O.ExpiryDate <= '1753-01-01' THEN NULL
            ELSE CONVERT(VARCHAR(10), O.ExpiryDate, 23) END AS [Expiry Date]
     , O.VVMStage AS [VVM Stage]
     , CASE O.AdjustmentType WHEN 1 THEN 'Plus' WHEN 2 THEN 'Minus' WHEN 3 THEN 'VVM' END AS [Adjustment Type]
     , O.AdjustmentReason AS [Adjustment Reason]
     , O.Quantity AS [Line Quantity], O.BatchQty AS [Batch Quantity], O.UnitPrice AS [Unit Price]
     , O.Manufacturer, O.ProgrammeCode AS [Programme Code], O.ProgrammeName AS [Programme Name]
     , O.SourceDocumentNo AS [Source Document No], O.StockBookPageNo AS [Stock Book Page No]
     , ISNULL(O.Remark, '') AS [Remark]
     , SUM(CASE WHEN O.AdjustmentType = 1 THEN O.BatchQty ELSE 0 END) OVER () AS [__t_plus]
     , SUM(CASE WHEN O.AdjustmentType = 2 THEN O.BatchQty ELSE 0 END) OVER () AS [__t_minus]
     , @Adj AS [__t_adj]{{TOTAL_COLUMN}}
FROM #SA_OUT O
ORDER BY O.WarehouseName, O.WarehouseCode, O.PostedDate, O.AdjustmentNo, O.AdjustmentId, O.LineId, O.BatchNo, O.ExpiryDate
       , O.UnitPrice, O.VVMStage{{PAGING}};

DROP TABLE #SA_OUT, #SA_R, #SA_L, #SA_B, #SA_S, #SA_K, #SA_T, #SA;
SAD;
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
}
