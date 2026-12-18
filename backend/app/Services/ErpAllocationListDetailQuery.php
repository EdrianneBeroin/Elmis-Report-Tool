<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpAllocationListDetailQuery
{
    private const TOTAL_COLUMN = '__total';

    private const TOTALS_COLUMNS = ['__t_alloc', '__t_issued', '__t_received'];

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
        ?array &$totals = null,
    ): array {
        $total = 0;
        $totals = ['allocated' => 0.0, 'issued' => 0.0, 'received' => 0.0];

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
                if (! $gotTotals && array_key_exists('__t_alloc', $row)) {
                    $totals = [
                        'allocated' => (float) $row['__t_alloc'],
                        'issued' => (float) $row['__t_issued'],
                        'received' => (float) $row['__t_received'],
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

        $line = [];
        if ($products !== null) {
            $line[] = "AA.ProductId IN ({$products})";
        }
        if ($productGroups !== null) {
            $line[] = "AA.ProductId IN (SELECT PR.ProductId FROM [inventory].[Product] PR WITH (NOLOCK)
                       WHERE PR.TenantId = {$tenantId} AND PR.ProductGroupId IN ({$productGroups}))";
        }

        $whWhere = $wh === [] ? '' : "\n  AND ".implode("\n  AND ", $wh);
        $lineWhere = $line === [] ? '' : "\n  AND ".implode("\n  AND ", $line);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{WH_WHERE}}', '{{LINE_WHERE}}', '{{TOTAL_COLUMN}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $whWhere, $lineWhere, $totalColumn, $paging],
            self::sql(),
        );
    }

    public static function sql(): string
    {
        return <<<'ALD'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
SELECT W.WarehouseId, W.WarehouseCode, W.WarehouseName, K.ProvinceEng, K.DistrictEng, K.LLGEng, K.SDPEng
INTO #AL_W
FROM [inventory].[Warehouse] W WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK) ON K.TenantId = W.TenantId AND K.OrgId = W.BusinessUnitId
WHERE W.TenantId = {{TENANT_ID}}{{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_AL_W ON #AL_W(WarehouseId);

SELECT A.DocId, A.DocNo, A.DocDate, A.PostedDate, A.DocStatus, A.OrgId, A.PostOrgId, A.PriorityId
     , AA.LineId, AA.ProductId, AA.WarehouseId, AA.DestinationId, AA.ProgrammeId, AA.BalQty, AA.Remark
INTO #AL
FROM [common].[TransactionHeader] A WITH (NOLOCK)
INNER JOIN [common].[TransactionDetail] AA WITH (NOLOCK) ON AA.TenantId = A.TenantId AND AA.DocId = A.DocId
INNER JOIN #AL_W W ON W.WarehouseId = AA.WarehouseId
INNER JOIN [purchase].[Donor] F WITH (NOLOCK) ON F.TenantId = A.TenantId AND F.DonorId = A.DonorId
INNER JOIN [admin].[User] B WITH (NOLOCK) ON B.TenantId = A.TenantId AND B.OrgId = A.OrgId AND B.UserId = A.CreatedUserId
WHERE A.TenantId = {{TENANT_ID}} AND A.DocType = 1297
  AND A.PostedDate >= @FromUtc AND A.PostedDate < @ToUtc
  AND (A.CurrencyId = 0 OR EXISTS (SELECT 1 FROM [finance].[Currency] C WITH (NOLOCK)
                                   WHERE C.TenantId = A.TenantId AND C.CurrencyId = A.CurrencyId)){{LINE_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_AL ON #AL(DocId, LineId);

SELECT AL.DocId, AL.LineId, AL.ProductId
     , CI.DocId AS CiDocId, ISNULL(CI.DocNo, '') AS CiDocNo, ISNULL(B.Qty, 0) AS CiQty, ISNULL(B.BalQty, 0) AS CiBalQty
     , E.DocId AS CrDocId, ISNULL(E.DocNo, '') AS CrDocNo, SUM(ISNULL(F.BalQty, 0)) AS CrQty
INTO #AL_F
FROM #AL AL
INNER JOIN [common].[TransactionDetail] B WITH (NOLOCK)
    ON B.TenantId = {{TENANT_ID}} AND B.RefDocId = AL.DocId AND B.RefLineId = AL.LineId AND B.ProductId = AL.ProductId
INNER JOIN [common].[TransactionHeader] CI WITH (NOLOCK)
    ON CI.TenantId = B.TenantId AND CI.DocId = B.DocId AND CI.DocType = 1097 AND CI.ProcessId = 126 AND CI.DocStatus = 3
LEFT JOIN [common].[TransactionDetail] D WITH (NOLOCK)
    ON D.TenantId = CI.TenantId AND D.RefDocId = CI.DocId AND D.RefLineId = B.LineId AND D.ProductId = B.ProductId
LEFT JOIN [common].[TransactionHeader] E WITH (NOLOCK) ON E.TenantId = D.TenantId AND E.DocId = D.DocId
LEFT JOIN [common].[TransactionDetail] F WITH (NOLOCK)
    ON F.TenantId = E.TenantId AND F.DocId = E.DocId AND F.ProductId = D.ProductId AND F.LineId = D.LineId AND E.DocStatus = 3
GROUP BY AL.DocId, AL.LineId, AL.ProductId, CI.DocId, CI.DocNo, B.Qty, B.BalQty, E.DocId, E.DocNo;
CREATE CLUSTERED INDEX IX_AL_F ON #AL_F(DocId, LineId, ProductId);

SELECT H.ProductId, H.ProductCode, H.ProductDesc, K.ListValue AS UOM
INTO #AL_P
FROM [inventory].[Product] H WITH (NOLOCK)
INNER JOIN [system].[ListValue] K WITH (NOLOCK) ON K.TenantId = H.TenantId AND K.OrgId = {{ORG_ID}} AND K.ListId = 88 AND K.ListValueId = H.UOMId
WHERE H.TenantId = {{TENANT_ID}} AND H.ProductId IN (SELECT DISTINCT ProductId FROM #AL);
CREATE UNIQUE CLUSTERED INDEX IX_AL_P ON #AL_P(ProductId);

SELECT JJ.WarehouseId, JJ.WarehouseCode, JJ.WarehouseName
INTO #AL_R
FROM [inventory].[Warehouse] JJ WITH (NOLOCK)
WHERE JJ.TenantId = {{TENANT_ID}} AND JJ.WarehouseId IN (SELECT DISTINCT DestinationId FROM #AL);
CREATE UNIQUE CLUSTERED INDEX IX_AL_R ON #AL_R(WarehouseId);

SELECT FF.DonorId, FF.DonorCode, FF.[Description]
INTO #AL_D
FROM [purchase].[Donor] FF WITH (NOLOCK)
WHERE FF.TenantId = {{TENANT_ID}} AND FF.DocType = 1280 AND FF.DonorId IN (SELECT DISTINCT ProgrammeId FROM #AL);
CREATE UNIQUE CLUSTERED INDEX IX_AL_D ON #AL_D(DonorId);

SELECT X.DocId, S.ListValue AS [Status], P.ListValue AS [Priority], HF.ListValue AS HealthFacilityType
INTO #AL_H
FROM (SELECT DISTINCT DocId, DocStatus, OrgId, PostOrgId, PriorityId FROM #AL) X
INNER JOIN [org].[Organization] J WITH (NOLOCK) ON J.TenantId = {{TENANT_ID}} AND J.OrgId = X.PostOrgId
INNER JOIN [system].[ListValue] S WITH (NOLOCK) ON S.TenantId = {{TENANT_ID}} AND S.OrgId = {{ORG_ID}} AND S.ListId = 10 AND S.ListValueId = X.DocStatus
INNER JOIN [system].[ListValue] HF WITH (NOLOCK) ON HF.TenantId = {{TENANT_ID}} AND HF.OrgId = X.OrgId AND HF.ListId = 117 AND HF.ListValueId = J.HealthFacilityId
INNER JOIN [system].[ListValue] P WITH (NOLOCK) ON P.TenantId = {{TENANT_ID}} AND P.OrgId = X.OrgId AND P.ListId = 8 AND P.ListValueId = X.PriorityId;
CREATE UNIQUE CLUSTERED INDEX IX_AL_H ON #AL_H(DocId);

SELECT AL.DocNo AS [Allocation List No]
     , CONVERT(VARCHAR(10), DATEADD(MINUTE, @TimeOffset, AL.DocDate), 23) AS [Allocation List Date]
     , CONVERT(VARCHAR(10), DATEADD(MINUTE, @TimeOffset, AL.PostedDate), 23) AS [Posted Date]
     , HD.[Status], HD.[Priority], W.ProvinceEng AS [Region], W.DistrictEng AS [Province], W.LLGEng AS [City]
     , W.SDPEng AS [Office]
     , W.WarehouseCode AS [Issuing Warehouse Code], W.WarehouseName AS [Issuing Warehouse]
     , R.WarehouseCode AS [Receiving Warehouse Code], R.WarehouseName AS [Receiving Warehouse]
     , HD.HealthFacilityType AS [Health Facility Type], P.ProductCode AS [Product Code], P.ProductDesc AS [Product Description]
     , P.UOM, D.DonorCode AS [Programme Code], D.[Description] AS [Programme Name]
     , AL.BalQty AS [Allocated Quantity], L.CiDocNo AS [Issue No], L.CiQty AS [Issued Quantity]
     , L.CrDocNo AS [Receipt No], L.CrQty AS [Received Quantity]
     , CASE WHEN AL.BalQty > 0 THEN 'Allocated' WHEN L.CiQty > 0 THEN 'Issued In Transit'
            WHEN L.CrQty > 0 THEN 'Received' END AS [Stock Movement Status]
     , ISNULL(AL.Remark, '') AS [Remark]
     , SUM(AL.BalQty) OVER () AS [__t_alloc], SUM(ISNULL(L.CiQty, 0)) OVER () AS [__t_issued]
     , SUM(ISNULL(L.CrQty, 0)) OVER () AS [__t_received]{{TOTAL_COLUMN}}
FROM #AL AL
INNER JOIN #AL_W W ON W.WarehouseId = AL.WarehouseId
INNER JOIN #AL_H HD ON HD.DocId = AL.DocId
INNER JOIN #AL_P P ON P.ProductId = AL.ProductId
INNER JOIN #AL_R R ON R.WarehouseId = AL.DestinationId
INNER JOIN #AL_D D ON D.DonorId = AL.ProgrammeId
LEFT JOIN #AL_F L ON L.DocId = AL.DocId AND L.LineId = AL.LineId AND L.ProductId = AL.ProductId
ORDER BY W.WarehouseName, W.WarehouseId, AL.PostedDate, AL.DocNo, AL.DocId, P.ProductCode, AL.LineId
       , R.WarehouseCode, L.CiDocNo, L.CiDocId, L.CrDocNo, L.CrDocId{{PAGING}};

DROP TABLE #AL_H, #AL_D, #AL_R, #AL_P, #AL_F, #AL, #AL_W;
ALD;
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
