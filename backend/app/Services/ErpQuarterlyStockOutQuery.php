<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpQuarterlyStockOutQuery
{
    private const TOTAL_COLUMN = '__total';

    private const TOTALS_COLUMNS = ['__t_rows', '__t_reported', '__t_stocked', '__t_stockout', '__t_balance'];

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        ?int $periodId,
        int $quarter,
        string $view,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $productGroupIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        bool $useDefaultRegion,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
        ?string &$year = null,
        string $sort = 'stocked',
        ?array &$totals = null,
    ): array {
        $total = 0;
        $year = null;
        $totals = ['rows' => 0, 'reported' => 0, 'stocked' => 0, 'stockout' => 0, 'balance' => 0.0];
        $gotTotals = false;

        $sql = self::build(
            $tenantId, $orgId, $userId, $periodId, $quarter, $view,
            self::intList($warehouseIds), self::intList($productIds), self::intList($productGroupIds),
            self::intList($provinceIds), self::intList($districtIds), self::intList($llgIds), self::intList($sdpIds),
            $useDefaultRegion, $page, $perPage, $sort,
        );

        $pdo = DB::connection('sqlsrv_report')->getPdo();
        $stmt = $pdo->prepare($sql);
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
                $year = $row['Year'] ?? $year;
                unset($row['Year']);
                if (! $gotTotals && array_key_exists('__t_rows', $row)) {
                    $totals = [
                        'rows' => (int) $row['__t_rows'],
                        'reported' => (int) $row['__t_reported'],
                        'stocked' => (int) $row['__t_stocked'],
                        'stockout' => (int) $row['__t_stockout'],
                        'balance' => (float) $row['__t_balance'],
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
        ?int $periodId,
        int $quarter,
        string $view,
        ?string $warehouses,
        ?string $products,
        ?string $productGroups,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        bool $useDefaultRegion,
        int $page,
        int $perPage,
        string $sort = 'stocked',
    ): string {
        $wh = [];
        if ($warehouses !== null) {
            $wh[] = "C.WarehouseId IN ({$warehouses})";
        }
        if ($provinces !== null) {
            $wh[] = "D.ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $wh[] = "D.DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $wh[] = "D.LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $wh[] = "D.SDPId IN ({$sdps})";
        }

        $declare = '';
        if ($useDefaultRegion) {
            $declare = "
DECLARE @DefRegion INT = 0;
SELECT TOP 1 @DefRegion = ISNULL(UOH.ProvinceId, 0)
FROM [admin].[UserOrganization] UO WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] UOH WITH (NOLOCK)
    ON UO.TenantId = UOH.TenantId AND UO.BussinessUnitId = UOH.OrgId
WHERE UO.TenantId = {$tenantId} AND UO.UserId = {$userId} AND UO.IsDefault = 1;
";
            $wh[] = '(@DefRegion = 0 OR D.ProvinceId = @DefRegion)';
        }

        $pr = [];
        if ($products !== null) {
            $pr[] = "A.ProductId IN ({$products})";
        }
        if ($productGroups !== null) {
            $pr[] = "A.ProductGroupId IN ({$productGroups})";
        }

        $whWhere = $wh === [] ? '' : "\n  AND ".implode("\n  AND ", $wh);
        $prWhere = $pr === [] ? '' : "\n  AND ".implode("\n  AND ", $pr);
        $periodSql = $periodId !== null ? (string) $periodId : 'NULL';

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        $final = $view === 'summary' ? self::summarySql() : self::detailSql();
        $stockedFirst = $sort !== 'code';
        if ($view === 'summary') {
            $order = ($stockedFirst ? 'CASE WHEN SUM(CASE WHEN R.Reported = 1 AND R.Balance > 0 THEN 1 ELSE 0 END) > 0 THEN 0 ELSE 1 END, ' : '')
                .'R.ProductCode, R.FacilityType';
        } else {
            $order = ($stockedFirst ? 'CASE WHEN R.Reported = 1 AND R.Balance > 0 THEN 0 ELSE 1 END, ' : '')
                .'R.ProductCode, R.FacilityType, R.SDPEng, R.WarehouseId';
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{PERIOD_ID}}', '{{QUARTER}}', '{{WH_WHERE}}', '{{PR_WHERE}}', '{{TOTAL_COLUMN}}', '{{PAGING}}', '{{ORDER}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $periodSql, (string) $quarter, $whWhere, $prWhere, $totalColumn, $paging, $order],
            self::sql().$final,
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
        return <<<'QSO'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
DECLARE @Quarter INT = {{QUARTER}};
DECLARE @PeriodId INT = {{PERIOD_ID}};
IF @PeriodId IS NULL
    SELECT TOP 1 @PeriodId = PeriodId FROM [admin].[FinancialPeriod] WITH (NOLOCK)
    WHERE TenantId = {{TENANT_ID}} AND OrgId = {{ORG_ID}} AND GETUTCDATE() BETWEEN StartDate AND EndDate
    ORDER BY StartDate DESC;
DECLARE @Year NVARCHAR(10) = ISNULL((SELECT TOP 1 CONVERT(NVARCHAR(4), YEAR(DATEADD(MINUTE, @TimeOffset, StartDate))) + '/'
                                            + CONVERT(NVARCHAR(4), YEAR(DATEADD(MINUTE, @TimeOffset, EndDate)))
                                     FROM [admin].[FinancialPeriod] WITH (NOLOCK)
                                     WHERE TenantId = {{TENANT_ID}} AND PeriodId = @PeriodId), '');
{{DECLARE}}
SELECT C.WarehouseId, C.[Status] AS WhStatus, D.SDPEng, E.ListValue AS FacilityType
     , CASE WHEN F.AccessMode IN (1, 2, 3) THEN 1 ELSE 0 END AS AlwaysReported
INTO #QS_W
FROM [inventory].[Warehouse] C WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
    ON D.TenantId = C.TenantId AND D.OrgId = C.BusinessUnitId AND D.HealthFacilityId NOT IN (1, 2, 7, 12)
INNER JOIN [system].[ListValue] E WITH (NOLOCK)
    ON E.TenantId = D.TenantId AND E.OrgId = {{ORG_ID}} AND E.ListId = 117 AND E.ListValueId = D.HealthFacilityId
INNER JOIN [org].[Organization] F WITH (NOLOCK)
    ON F.TenantId = D.TenantId AND F.OrgId = D.OrgId
OUTER APPLY (SELECT TOP 1 H.AccessMode, H.ReportingInterval
             FROM [org].[ReportAccessModeHistory] H WITH (NOLOCK)
             WHERE H.TenantId = C.TenantId AND H.OrgId = F.OrgId AND H.PeriodId = @PeriodId AND H.[Quarter] = @Quarter
             ORDER BY H.MonthId DESC) JJ
WHERE C.TenantId = {{TENANT_ID}}
  AND C.IsQuarantine = 0
  AND (ISNULL(JJ.AccessMode, F.AccessMode) IN (1, 2, 3)
       OR (ISNULL(JJ.AccessMode, F.AccessMode) = 0 AND ISNULL(JJ.ReportingInterval, F.ReportingInterval) NOT IN (5, 3))){{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_QS_W ON #QS_W(WarehouseId);

SELECT A.ProductId, A.ProductCode, A.ProductDesc, H.ListValue AS ProductGroup
     , W.WarehouseId, W.FacilityType, W.SDPEng
     , ISNULL(G.CFSystemQty, 0) AS Balance
     , CASE WHEN W.AlwaysReported = 1 OR ISNULL(I.[Reported], 0) <> 0 THEN 1 ELSE 0 END AS Reported
INTO #QS_R
FROM #QS_W W
INNER JOIN [inventory].[ProductWarehouse] B WITH (NOLOCK)
    ON B.TenantId = {{TENANT_ID}} AND B.WarehouseId = W.WarehouseId AND B.Inactive = 0
INNER JOIN [inventory].[Product] A WITH (NOLOCK)
    ON A.TenantId = B.TenantId AND A.ProductId = B.ProductId AND A.DocStatus = 3
INNER JOIN [system].[ListValue] H WITH (NOLOCK)
    ON H.TenantId = A.TenantId AND H.OrgId = {{ORG_ID}} AND H.ListId = 27 AND H.ListValueId = A.ProductGroupId
LEFT JOIN [inventory].[QuarterlyStockSummery] G WITH (NOLOCK)
    ON G.TenantId = B.TenantId AND G.ProductId = B.ProductId AND G.WarehouseId = B.WarehouseId
   AND G.PeriodId = @PeriodId AND G.[Quarter] = @Quarter
LEFT JOIN [inventory].[DataEntryDetail] I WITH (NOLOCK)
    ON I.TenantId = G.TenantId AND I.DocId = G.DocId AND I.LineId = G.LineId
WHERE (G.CFSystemQty IS NOT NULL OR W.WhStatus = 2){{PR_WHERE}}
OPTION (RECOMPILE);

QSO;
    }

    private static function detailSql(): string
    {
        return <<<'QSO'
SELECT R.ProductCode AS [Product Code], R.ProductDesc AS [Product Description], R.ProductGroup AS [Product Group]
     , R.FacilityType AS [Health Facility Type], R.SDPEng AS [Health Facility Name]
     , R.Balance AS [Stock Balance]
     , CASE WHEN R.Reported = 0 THEN 'Not reported' WHEN R.Balance > 0 THEN 'Stocked' WHEN R.Balance = 0 THEN 'Stock-out' ELSE 'Negative balance' END AS [Status]
     , @Year AS [Year]{{TOTAL_COLUMN}}
     , COUNT(*) OVER () AS [__t_rows]
     , SUM(R.Reported) OVER () AS [__t_reported]
     , SUM(CASE WHEN R.Reported = 1 AND R.Balance > 0 THEN 1 ELSE 0 END) OVER () AS [__t_stocked]
     , SUM(CASE WHEN R.Reported = 1 AND R.Balance = 0 THEN 1 ELSE 0 END) OVER () AS [__t_stockout]
     , SUM(R.Balance) OVER () AS [__t_balance]
FROM #QS_R R
ORDER BY {{ORDER}}{{PAGING}};

DROP TABLE #QS_R, #QS_W;
QSO;
    }

    private static function summarySql(): string
    {
        return <<<'QSO'
SELECT R.ProductCode AS [Product Code], MAX(R.ProductDesc) AS [Product Description], MAX(R.ProductGroup) AS [Product Group]
     , R.FacilityType AS [Health Facility Type]
     , COUNT(*) AS [Facilities]
     , SUM(R.Reported) AS [Reported]
     , SUM(CASE WHEN R.Reported = 1 AND R.Balance > 0 THEN 1 ELSE 0 END) AS [Stocked]
     , SUM(CASE WHEN R.Reported = 1 AND R.Balance = 0 THEN 1 ELSE 0 END) AS [Stockout]
     , @Year AS [Year]{{TOTAL_COLUMN}}
     , SUM(COUNT(*)) OVER () AS [__t_rows]
     , SUM(SUM(R.Reported)) OVER () AS [__t_reported]
     , SUM(SUM(CASE WHEN R.Reported = 1 AND R.Balance > 0 THEN 1 ELSE 0 END)) OVER () AS [__t_stocked]
     , SUM(SUM(CASE WHEN R.Reported = 1 AND R.Balance = 0 THEN 1 ELSE 0 END)) OVER () AS [__t_stockout]
     , SUM(SUM(R.Balance)) OVER () AS [__t_balance]
FROM #QS_R R
GROUP BY R.ProductCode, R.FacilityType
ORDER BY {{ORDER}}{{PAGING}};

DROP TABLE #QS_R, #QS_W;
QSO;
    }
}
