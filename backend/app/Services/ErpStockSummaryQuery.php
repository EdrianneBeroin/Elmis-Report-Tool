<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Stock Summary Report (old eLMIS form 6369, template 20056 over [reports].[BinCardDetailWithRefDocNo]),
// rewritten as one pass over StockTransaction, one row per product per warehouse.
// Checked against the old print on 2026-11-30 (RITM, 01/01/2026 - 11/30/2026): 33 = 33 products, 0 differences, 96 ms.
//
// Column rules (the old print's layout):
//   Opening Balance     = everything posted before From
//   Received / Issued   = + / - movements in the period, INCLUDING bin transfers,
//                         EXCLUDING Stock Adjustment (1042) and Commodity Dispose (1265)
//   Losses/Adjustments  = net of Stock Adjustment (1042) in the period (negative = loss)
//   Disposed Qty        = Commodity Dispose (1265) in the period
//   Balance Qty         = everything posted up to To, with the SAME rule as Opening Balance,
//                         so this period's Balance is always next period's Opening (carry-over).
//                         Usually equal to Opening + Received - Issued + Losses/Adjustments - Disposed;
//                         run review-fixes/check-in-ssms.sql PART 2 to list any product where it is not.
// Products are read for the signed-in organization only (a product in 2 orgs would otherwise show twice).
class ErpStockSummaryQuery
{
    private const TOTAL_COLUMN = '__total';

    // One PDF section per warehouse, products by code inside it.
    // S.ProductId at the end keeps the order fixed, so paging never repeats or skips a row between pages.
    private const ORDER_BY = 'ORDER BY W.WarehouseName, W.WarehouseId, P.ProductCode, S.ProductId';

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
        $wh = [];
        if ($warehouses !== null) {
            $wh[] = "W.WarehouseId IN ({$warehouses})";
        }
        foreach ([[$provinces, 'ProvinceId'], [$districts, 'DistrictId'], [$llgs, 'LLGId'], [$sdps, 'SDPId']] as [$ids, $col]) {
            if ($ids !== null) {
                $wh[] = "K.{$col} IN ({$ids})";
            }
        }

        $lines = [];
        if ($products !== null) {
            $lines[] = "A.ProductId IN ({$products})";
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
            $wh[] = "(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND K.SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND K.LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND K.DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND K.ProvinceId = @DefRegion)
)";
        }

        $join = static fn (array $c, string $indent) => $c === [] ? '' : "\n{$indent}AND ".implode("\n{$indent}AND ", $c);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{WH_WHERE}}', '{{LINE_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $join($wh, '  '), $join($lines, '  '), $totalColumn, self::ORDER_BY, $paging],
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
        return <<<'STOCKSUMMARY'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
-- The user picks local dates; PostDate is stored in UTC, so shift by the user's time offset.
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
-- 1. Warehouses in scope (not quarantine, with a code, like the old report).
SELECT W.WarehouseId, W.WarehouseCode, W.WarehouseName
     , K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng
INTO #W
FROM [inventory].[Warehouse] W WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK) ON K.TenantId = W.TenantId AND K.OrgId = W.BusinessUnitId
WHERE W.TenantId = {{TENANT_ID}} AND W.OrgId = {{ORG_ID}}
  AND W.WarehouseId <> 0 AND W.WarehouseCode <> '' AND W.IsQuarantine = 0{{WH_WHERE}};
CREATE CLUSTERED INDEX IX_W ON #W(WarehouseId);

-- 2. ONE pass over the stock ledger up to the To date, bucketed per product + warehouse.
--    Online-sync documents (1266, 1269) are left out, like the old report.
SELECT A.ProductId, A.WarehouseId,
  SUM(CASE WHEN A.PostDate < @FromUtc AND P.IsSerial = 0 THEN A.Qty ELSE 0 END) AS Opening,
  -- Closing = the Opening rule up to To, so it carries over to the next period's Opening.
  SUM(CASE WHEN P.IsSerial = 0 THEN A.Qty ELSE 0 END) AS Closing,
  SUM(CASE WHEN A.PostDate >= @FromUtc AND P.DocStatus = 3 AND A.Qty > 0
            AND (A.DocType NOT IN (1042, 1265, 1270) OR (A.DocType = 1042 AND A.RackTransferId <> 0))
           THEN A.Qty ELSE 0 END) AS Received,
  SUM(CASE WHEN A.PostDate >= @FromUtc AND P.DocStatus = 3 AND A.Qty < 0
            AND ((A.DocType NOT IN (1042, 1265) AND (A.DocType <> 1045 OR A.RackTransferId <> 0))
                 OR (A.DocType = 1042 AND A.RackTransferId <> 0))
           THEN -A.Qty ELSE 0 END) AS Issued,
  SUM(CASE WHEN A.PostDate >= @FromUtc AND P.DocStatus = 3 AND A.DocType = 1042 AND A.RackTransferId = 0
           THEN A.Qty ELSE 0 END) AS LossAdj,
  SUM(CASE WHEN A.PostDate >= @FromUtc AND P.DocStatus = 3 AND A.DocType = 1265
           THEN -A.Qty ELSE 0 END) AS Disposed
INTO #S
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
INNER JOIN #W ON #W.WarehouseId = A.WarehouseId
INNER JOIN [inventory].[Product] P WITH (NOLOCK)
    ON P.TenantId = A.TenantId AND P.OrgId = {{ORG_ID}} AND P.ProductId = A.ProductId AND P.AllowInventory = 1
WHERE A.TenantId = {{TENANT_ID}}
  AND A.PostDate < @ToUtc
  AND A.DocType NOT IN (1266, 1269){{LINE_WHERE}}
GROUP BY A.ProductId, A.WarehouseId
OPTION (RECOMPILE);

-- 3. Names, one page.
SELECT W.WarehouseId AS [Warehouse Id]
     , W.ProvinceEng AS [Region], W.DistrictEng AS [Province], W.LLGEng AS [City], W.SDPEng AS [Health Facility]
     , W.WarehouseCode AS [Warehouse Code], W.WarehouseName AS [Warehouse Name]
     , P.ProductCode AS [Product Code], P.ProductDesc AS [Product Description], U.ListValue AS [UOM]
     , S.Opening AS [Opening Balance], S.Received AS [Received Qty], S.Issued AS [Issued Qty]
     , S.LossAdj AS [Losses Adjustments], S.Disposed AS [Disposed Qty]
     , S.Closing AS [Balance Qty]{{TOTAL_COLUMN}}
FROM #S S
INNER JOIN #W W ON W.WarehouseId = S.WarehouseId
INNER JOIN [inventory].[Product] P WITH (NOLOCK)
    ON P.TenantId = {{TENANT_ID}} AND P.OrgId = {{ORG_ID}} AND P.ProductId = S.ProductId
LEFT JOIN [system].[ListValue] U WITH (NOLOCK)
    ON U.TenantId = {{TENANT_ID}} AND U.OrgId = P.OrgId AND U.ListValueId = P.UOMId AND U.ListId = 88
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);

DROP TABLE #W;
DROP TABLE #S;
STOCKSUMMARY;
    }
}
