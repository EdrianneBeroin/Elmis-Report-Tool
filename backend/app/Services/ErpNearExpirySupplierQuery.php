<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpNearExpirySupplierQuery
{
    private const TOTAL_COLUMN = '__total';

    private const TOTALS_COLUMNS = ['__t_qty', '__t_value', '__t_b1', '__t_b3', '__t_b6', '__t_b9', '__t_b12', '__t_b24', '__t_b36'];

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
        ?array &$totals = null,
    ): array {
        $total = 0;
        $totals = ['qty' => 0.0, 'value' => 0.0, 'buckets' => ['1' => 0.0, '3' => 0.0, '6' => 0.0, '9' => 0.0, '12' => 0.0, '24' => 0.0, '36' => 0.0]];
        $gotTotals = false;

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
                if (! $gotTotals && array_key_exists('__t_qty', $row)) {
                    $totals = [
                        'qty' => (float) $row['__t_qty'],
                        'value' => (float) $row['__t_value'],
                        'buckets' => [
                            '1' => (float) $row['__t_b1'], '3' => (float) $row['__t_b3'], '6' => (float) $row['__t_b6'],
                            '9' => (float) $row['__t_b9'], '12' => (float) $row['__t_b12'], '24' => (float) $row['__t_b24'],
                            '36' => (float) $row['__t_b36'],
                        ],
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
        return <<<'NES'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
DECLARE @Today DATE = CAST(GETDATE() AS DATE);
DECLARE @M1 DATE = DATEADD(MONTH, 1, @Today), @M3 DATE = DATEADD(MONTH, 3, @Today), @M6 DATE = DATEADD(MONTH, 6, @Today),
        @M9 DATE = DATEADD(MONTH, 9, @Today), @M12 DATE = DATEADD(MONTH, 12, @Today), @M24 DATE = DATEADD(MONTH, 24, @Today),
        @M36 DATE = DATEADD(MONTH, 36, @Today);
{{DECLARE}}
SELECT W.WarehouseId, W.WarehouseName, K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng, HF.ListValue AS HealthFacilityType
INTO #NE_W
FROM [inventory].[Warehouse] W WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK) ON K.TenantId = W.TenantId AND K.OrgId = W.BusinessUnitId
INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
    ON HF.TenantId = K.TenantId AND HF.OrgId = {{ORG_ID}} AND HF.ListId = 117 AND HF.[Status] = 2 AND HF.ListValueId = K.HealthFacilityId
WHERE W.TenantId = {{TENANT_ID}}
  AND W.IsQuarantine = 0{{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_NE_W ON #NE_W(WarehouseId);

SELECT A.DocId, A.LineId, A.SeqId, A.ProductId, A.BatchNo, A.ExpiryDate, A.VVMId, A.WarehouseId, A.ProgrammeId, A.AgainstId
     , A.BalQty, A.UnitCost
     , CASE WHEN A.ExpiryDate <= @M1 THEN 1 WHEN A.ExpiryDate <= @M3 THEN 3 WHEN A.ExpiryDate <= @M6 THEN 6
            WHEN A.ExpiryDate <= @M9 THEN 9 WHEN A.ExpiryDate <= @M12 THEN 12 WHEN A.ExpiryDate <= @M24 THEN 24 ELSE 36 END AS Bucket
INTO #NE_S
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
INNER JOIN #NE_W W ON W.WarehouseId = A.WarehouseId
WHERE A.TenantId = {{TENANT_ID}}
  AND A.BatchNo <> 'N/A'
  AND A.ExpiryDate >= @Today AND A.ExpiryDate <= @M36
  AND CAST(A.ExpiryDate AS DATE) <> '1753-01-01'{{ST_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_NE_S ON #NE_S(DocId, LineId);

SELECT DISTINCT SBT.DocId, SBT.LineId, SBT.ManufactureId
INTO #NE_SB
FROM [inventory].[SerialBatchTransaction] SBT WITH (NOLOCK)
INNER JOIN (SELECT DISTINCT DocId, LineId FROM #NE_S) S ON S.DocId = SBT.DocId AND S.LineId = SBT.LineId
WHERE SBT.TenantId = {{TENANT_ID}}
  AND SBT.WarehouseId IN (SELECT WarehouseId FROM #NE_W)
  AND CAST(ISNULL(SBT.ExpiryDate, '1753-01-01') AS DATE) <> '1753-01-01'
  AND SBT.BatchNo <> 'N/A';

SELECT X.SeqId, X.DocNo, X.ReferenceNo
INTO #NE_PO
FROM (
    SELECT RD.SeqId, PO.DocId, PO.DocNo, PO.ReferenceNo
    FROM [inventory].[StockRefNoDetails] RD WITH (NOLOCK)
    INNER JOIN [common].[TransactionHeader] PO WITH (NOLOCK) ON PO.TenantId = RD.TenantId AND PO.DocId = RD.RefDocId AND PO.DocType = 1054
    WHERE RD.TenantId = {{TENANT_ID}} AND RD.SeqId IN (SELECT SeqId FROM #NE_S)
    GROUP BY RD.SeqId, PO.DocId, PO.DocNo, PO.ReferenceNo
    UNION ALL
    SELECT RD.SeqId, PO.DocId, PO.DocNo, PO.ReferenceNo
    FROM [inventory].[StockRefNoDetailsHistory] RD WITH (NOLOCK)
    INNER JOIN [common].[TransactionHeader] PO WITH (NOLOCK) ON PO.TenantId = RD.TenantId AND PO.DocId = RD.RefDocId AND PO.DocType = 1054
    WHERE RD.TenantId = {{TENANT_ID}} AND RD.SeqId IN (SELECT SeqId FROM #NE_S)
    GROUP BY RD.SeqId, PO.DocId, PO.DocNo, PO.ReferenceNo
) X;

SELECT A.ProductId, P.ProductCode, P.ProductDesc, A.BatchNo, A.ExpiryDate, A.VVMId
     , CASE WHEN A.VVMId = 0 THEN 'N/A' ELSE ISNULL(VV.ListValue, 'N/A') END AS VVMStage
     , A.WarehouseId, W.WarehouseName, W.ProvinceEng, W.DistrictEng, W.LLGEng, W.SDPEng, W.HealthFacilityType
     , U.ListValue AS DefaultUOM, PG.ListValue AS ProductGroup, D.DonorCode AS ProgrammeCode, D.[Description] AS ProgrammeName
     , A.Bucket, SUM(A.BalQty) AS StockBalance, AVG(A.UnitCost) AS UnitCost, AVG(A.UnitCost) * SUM(A.BalQty) AS TotalValue
     , ISNULL(PO.DocNo, PO.ReferenceNo) AS PONumber
     , M.ManufacturerId, M.ManufacturerCode, M.ManufacturerName, V.VendorId, V.VendorCode, V.VendorName
INTO #NE_I
FROM #NE_S A
INNER JOIN #NE_W W ON W.WarehouseId = A.WarehouseId
INNER JOIN [inventory].[Product] P WITH (NOLOCK) ON P.TenantId = {{TENANT_ID}} AND P.ProductId = A.ProductId
INNER JOIN [system].[ListValue] VV WITH (NOLOCK) ON VV.TenantId = {{TENANT_ID}} AND VV.OrgId = {{ORG_ID}} AND VV.ListId = 122 AND VV.ListValueId = A.VVMId
INNER JOIN [system].[ListValue] U WITH (NOLOCK) ON U.TenantId = {{TENANT_ID}} AND U.OrgId = {{ORG_ID}} AND U.ListId = 88 AND U.ListValueId = P.UOMId
INNER JOIN [system].[ListValue] PG WITH (NOLOCK) ON PG.TenantId = {{TENANT_ID}} AND PG.OrgId = {{ORG_ID}} AND PG.ListId = 27 AND PG.ListValueId = P.ProductGroupId
INNER JOIN [purchase].[Donor] D WITH (NOLOCK) ON D.TenantId = {{TENANT_ID}} AND D.DocType = 1280 AND D.DonorId = A.ProgrammeId
INNER JOIN #NE_SB SB ON SB.DocId = A.DocId AND SB.LineId = A.LineId
LEFT JOIN [inventory].[ProductManufacturer] M WITH (NOLOCK) ON M.TenantId = {{TENANT_ID}} AND M.ManufacturerId = SB.ManufactureId
LEFT JOIN [purchase].[Vendor] V WITH (NOLOCK) ON V.TenantId = {{TENANT_ID}} AND V.VendorId = A.AgainstId
LEFT JOIN #NE_PO PO ON PO.SeqId = A.SeqId
GROUP BY A.ProductId, P.ProductCode, P.ProductDesc, A.BatchNo, A.ExpiryDate, A.VVMId, VV.ListValue, A.WarehouseId, W.WarehouseName
       , W.ProvinceEng, W.DistrictEng, W.LLGEng, W.SDPEng, W.HealthFacilityType, U.ListValue, PG.ListValue, D.DonorCode, D.[Description]
       , A.Bucket, PO.DocNo, PO.ReferenceNo, M.ManufacturerId, M.ManufacturerCode, M.ManufacturerName, V.VendorId, V.VendorCode, V.VendorName
HAVING SUM(A.BalQty) > 0;

SELECT I.WarehouseName AS [Warehouse], I.ProvinceEng AS [Region], I.DistrictEng AS [Province], I.LLGEng AS [City]
     , I.SDPEng AS [Health Facility], I.HealthFacilityType AS [Health Facility Type]
     , I.ProductCode AS [Product Code], I.ProductDesc AS [Product Description], I.BatchNo AS [Batch No]
     , CONVERT(VARCHAR(10), DATEADD(MINUTE, @TimeOffset, I.ExpiryDate), 23) AS [Expiry Date]
     , I.VVMStage AS [VVM Stage], I.DefaultUOM AS [UOM], I.ProductGroup AS [Product Group]
     , I.ProgrammeCode AS [Programme Code], I.ProgrammeName AS [Programme Name]
     , I.Bucket AS [Bucket], I.StockBalance AS [Stock Balance], AVG(I.UnitCost) AS [Unit Cost], SUM(I.TotalValue) AS [Total Value]
     , I.PONumber AS [PO Number], I.ManufacturerCode AS [Manufacturer Code], I.ManufacturerName AS [Manufacturer Name]
     , I.VendorCode AS [Supplier Code], I.VendorName AS [Supplier Name]
     , SUM(I.StockBalance) OVER () AS [__t_qty], SUM(SUM(I.TotalValue)) OVER () AS [__t_value]
     , SUM(CASE WHEN I.Bucket = 1 THEN I.StockBalance ELSE 0 END) OVER () AS [__t_b1]
     , SUM(CASE WHEN I.Bucket = 3 THEN I.StockBalance ELSE 0 END) OVER () AS [__t_b3]
     , SUM(CASE WHEN I.Bucket = 6 THEN I.StockBalance ELSE 0 END) OVER () AS [__t_b6]
     , SUM(CASE WHEN I.Bucket = 9 THEN I.StockBalance ELSE 0 END) OVER () AS [__t_b9]
     , SUM(CASE WHEN I.Bucket = 12 THEN I.StockBalance ELSE 0 END) OVER () AS [__t_b12]
     , SUM(CASE WHEN I.Bucket = 24 THEN I.StockBalance ELSE 0 END) OVER () AS [__t_b24]
     , SUM(CASE WHEN I.Bucket = 36 THEN I.StockBalance ELSE 0 END) OVER () AS [__t_b36]{{TOTAL_COLUMN}}
FROM #NE_I I
GROUP BY I.ProductId, I.ProductCode, I.ProductDesc, I.BatchNo, I.ExpiryDate, I.VVMId, I.VVMStage, I.WarehouseId, I.WarehouseName
       , I.ProvinceEng, I.DistrictEng, I.LLGEng, I.SDPEng, I.HealthFacilityType, I.DefaultUOM, I.ProductGroup, I.ProgrammeCode
       , I.ProgrammeName, I.Bucket, I.StockBalance, I.PONumber, I.ManufacturerId, I.ManufacturerCode, I.ManufacturerName
       , I.VendorId, I.VendorCode, I.VendorName
ORDER BY I.WarehouseName, I.WarehouseId, I.ProductDesc, I.ProductId, I.ExpiryDate, I.BatchNo, I.ProgrammeCode, I.ProgrammeName
       , I.VVMId, I.Bucket, I.StockBalance, I.PONumber, I.ManufacturerId, I.VendorId{{PAGING}};

DROP TABLE #NE_I, #NE_PO, #NE_SB, #NE_S, #NE_W;
NES;
    }
}
