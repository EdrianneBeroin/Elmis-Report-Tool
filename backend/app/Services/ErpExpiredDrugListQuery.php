<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpExpiredDrugListQuery
{
    private const TOTAL_COLUMN = '__total';

    private const TOTALS_COLUMNS = ['__t_qty'];

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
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
        ?float &$totalQty = null,
    ): array {
        $total = 0;
        $totalQty = 0.0;

        $sql = self::build(
            $tenantId, $orgId, $userId,
            self::intList($warehouseIds), self::intList($productIds),
            self::intList($provinceIds), self::intList($districtIds), self::intList($llgIds), self::intList($sdpIds),
            $useDefaultOffice, $page, $perPage,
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
                $totalQty = (float) ($row['__t_qty'] ?? $totalQty);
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

        $whWhere = $wh === [] ? '' : "\n  AND ".implode("\n  AND ", $wh);
        $stWhere = $st === [] ? '' : "\n  AND ".implode("\n  AND ", $st);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{WH_WHERE}}', '{{ST_WHERE}}', '{{TOTAL_COLUMN}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $whWhere, $stWhere, $totalColumn, $paging],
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
        return <<<'EDL'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
DECLARE @Now DATETIME = GETUTCDATE();
{{DECLARE}}
SELECT W.WarehouseId, W.WarehouseName, K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng
INTO #ED_W
FROM [inventory].[Warehouse] W WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = W.TenantId AND K.OrgId = W.BusinessUnitId
INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
    ON HF.TenantId = K.TenantId AND HF.OrgId = {{ORG_ID}} AND HF.ListId = 117 AND HF.ListValueId = K.HealthFacilityId
WHERE W.TenantId = {{TENANT_ID}}
  AND W.IsQuarantine = 0{{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_ED_W ON #ED_W(WarehouseId);

SELECT A.ProductId, A.BatchNo, A.ExpiryDate, A.VVMId, A.WarehouseId, A.PostOrgId, A.DocId, A.DocType
     , CASE WHEN A.QcStatus IN (0, 2) THEN 'QC Pass' ELSE 'Quarantine' END AS QcStatus
     , A.BalQty
INTO #ED_S
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
INNER JOIN #ED_W W ON W.WarehouseId = A.WarehouseId
WHERE A.TenantId = {{TENANT_ID}}
  AND A.BalQty > 0
  AND A.QcStatus IN (0, 2, 6)
  AND A.ExpiryDate < @Now AND A.ExpiryDate <> '1753-01-01'{{ST_WHERE}}
OPTION (RECOMPILE);

SELECT DISTINCT S.DocId, C.DocNo
INTO #ED_PO
FROM (SELECT DISTINCT DocId FROM #ED_S WHERE DocType = 1045) S
INNER JOIN [common].[TransactionDetail] B WITH (NOLOCK) ON B.DocId = S.DocId
INNER JOIN [common].[TransactionHeader] C WITH (NOLOCK) ON C.DocId = B.RefDocId AND C.BaseDocType = 1054;

SELECT W.WarehouseName AS [Warehouse], W.ProvinceEng AS [Region], W.DistrictEng AS [Province], W.LLGEng AS [City]
     , W.SDPEng AS [Health Facility]
     , P.ProductCode AS [Product Code], P.ProductDesc AS [Product Description], A.BatchNo AS [Batch Number]
     , CONVERT(VARCHAR(10), DATEADD(MINUTE, @TimeOffset, A.ExpiryDate), 23) AS [Expiry Date]
     , VV.ListValue AS [VVM Stage], A.QcStatus AS [QC Status]
     , SUM(A.BalQty) AS [Quantity Expired], U.ListValue AS [UOM], ISNULL(PO.DocNo, '') AS [PO Number]
     , SUM(SUM(A.BalQty)) OVER () AS [__t_qty]{{TOTAL_COLUMN}}
FROM #ED_S A
INNER JOIN #ED_W W ON W.WarehouseId = A.WarehouseId
INNER JOIN [inventory].[Product] P WITH (NOLOCK)
    ON P.TenantId = {{TENANT_ID}} AND P.ProductId = A.ProductId AND P.IsBatch = 1 AND P.DocStatus = 3 AND P.[Status] = 2
INNER JOIN [system].[ListValue] U WITH (NOLOCK)
    ON U.TenantId = {{TENANT_ID}} AND U.OrgId = {{ORG_ID}} AND U.ListId = 88 AND U.ListValueId = P.UOMId
INNER JOIN [system].[ListValue] VV WITH (NOLOCK)
    ON VV.TenantId = {{TENANT_ID}} AND VV.OrgId = {{ORG_ID}} AND VV.ListId = 122 AND VV.ListValueId = A.VVMId
LEFT JOIN #ED_PO PO ON PO.DocId = A.DocId
GROUP BY W.WarehouseName, A.WarehouseId, A.PostOrgId, W.ProvinceEng, W.DistrictEng, W.LLGEng, W.SDPEng
       , P.ProductCode, P.ProductDesc, A.ProductId, A.BatchNo, A.ExpiryDate, A.VVMId, VV.ListValue, A.QcStatus, U.ListValue, PO.DocNo
ORDER BY W.WarehouseName, A.WarehouseId, P.ProductDesc, A.ProductId, A.BatchNo, A.ExpiryDate, A.QcStatus, PO.DocNo, A.VVMId, A.PostOrgId{{PAGING}};

DROP TABLE #ED_PO, #ED_S, #ED_W;
EDL;
    }
}
