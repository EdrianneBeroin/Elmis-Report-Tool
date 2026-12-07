<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpMovementPerSkuQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY X.[Warehouse Name], X.WarehouseId, X.[Product Code], X.ProductId, X.[Batch No], X.[Source Doc No], X.[Bin], X.QcKey, X.SortNo';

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
        bool $includeZero = false,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
    ): array {
        $total = 0;

        $sql = self::build(
            $tenantId, $orgId, $userId,
            self::intList($warehouseIds), self::intList($productIds), self::intList($productGroupIds),
            self::intList($provinceIds), self::intList($districtIds), self::intList($llgIds), self::intList($sdpIds),
            $useDefaultOffice, $includeZero, $page, $perPage,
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

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        $zeroWhere = $includeZero ? '' : "\nWHERE X.HasLine = 1 OR X.SectionOpening <> 0";

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{WH_WHERE}}', '{{ST_WHERE}}', '{{TOTAL_COLUMN}}', '{{ZERO_WHERE}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $whWhere, $stWhere, $totalColumn, $zeroWhere, self::ORDER_BY, $paging],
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
        return <<<'MOVEMENTSKU'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
SELECT F.WarehouseId, F.WarehouseName
INTO #MS_W
FROM [inventory].[Warehouse] F WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = F.TenantId AND K.OrgId = F.BusinessUnitId
WHERE F.TenantId = {{TENANT_ID}}
  AND F.IsQuarantine = 0
  AND F.WarehouseCode <> ''{{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_MS_W ON #MS_W(WarehouseId);

SELECT A.TenantId, A.SeqId, A.RefId, A.DocId, A.DocType, A.DocNo, A.LineId, A.ProductId, A.WarehouseId
     , A.BatchNo, A.ExpiryDate, A.RackId, A.ProgrammeId, A.QcStatus, A.Qty, A.UnitCost
     , A.PostDate, A.CreatedDate, A.PeriodId, A.OrgId, A.AgainstId, A.AgainstType, A.RackTransferId, SIGN(A.Qty) AS Sgn
INTO #MS_A
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}}
  AND A.WarehouseId IN (SELECT WarehouseId FROM #MS_W)
  AND A.PostDate < @ToUtc
  AND A.Qty <> 0
  AND A.DocType NOT IN (1266, 1269){{ST_WHERE}}
OPTION (RECOMPILE);
DELETE A FROM #MS_A A
WHERE NOT EXISTS (SELECT 1 FROM [inventory].[Product] B WITH (NOLOCK)
                  INNER JOIN [system].[ListValue] J WITH (NOLOCK)
                      ON J.TenantId = B.TenantId AND J.OrgId = B.OrgId AND J.ListId = 88 AND J.ListValueId = B.UOMId
                  WHERE B.TenantId = A.TenantId AND B.ProductId = A.ProductId AND B.AllowInventory = 1)
   OR NOT EXISTS (SELECT 1 FROM [system].[Module] C WITH (NOLOCK) WHERE C.TenantId = A.TenantId AND C.FormId = A.DocType)
   OR NOT (A.RackId = 0 OR EXISTS (SELECT 1 FROM [inventory].[Rack] RK WITH (NOLOCK)
                  WHERE RK.TenantId = A.TenantId AND RK.RackId = A.RackId AND RK.WarehouseId = A.WarehouseId))
   OR NOT (A.ProgrammeId = 0 OR EXISTS (SELECT 1 FROM [purchase].[Donor] Z WITH (NOLOCK)
                  WHERE Z.TenantId = A.TenantId AND Z.DonorId = A.ProgrammeId));
CREATE CLUSTERED INDEX IX_MS_A ON #MS_A(SeqId);

SELECT DISTINCT X.SeqId, X.SourceDocNo
INTO #MS_REF
FROM (
    SELECT SRD.SeqId, CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocNo ELSE SRD.DocNo END AS SourceDocNo
    FROM [inventory].[StockRefNoDetails] SRD WITH (NOLOCK)
    WHERE SRD.TenantId = {{TENANT_ID}} AND (SRD.SeqId IN (SELECT SeqId FROM #MS_A) OR SRD.SeqId IN (SELECT RefId FROM #MS_A))
    UNION ALL
    SELECT SRD.SeqId, CASE WHEN SRD.DocType = 1063 OR (SRD.DocType = 1045 AND SRD.RefDocId > 0) THEN SRD.RefDocNo ELSE SRD.DocNo END
    FROM [inventory].[StockRefNoDetailsHistory] SRD WITH (NOLOCK)
    WHERE SRD.TenantId = {{TENANT_ID}} AND (SRD.SeqId IN (SELECT SeqId FROM #MS_A) OR SRD.SeqId IN (SELECT RefId FROM #MS_A))
) X
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_MS_REF ON #MS_REF(SeqId);

SELECT A.ProductId, A.WarehouseId, A.RackId, ISNULL(A.BatchNo, 'N/A') AS BatchNo
     , ISNULL(REF.SourceDocNo, 'N/A') AS SourceDocNo
     , CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END AS QcStatus
     , MAX(A.ExpiryDate) AS ExpiryDate
     , MAX(ISNULL(TH.DonorId, 0)) AS DonorId
     , SUM(CASE WHEN A.Qty > 0 THEN A.Qty ELSE 0 END) AS Received
     , SUM(CASE WHEN A.Qty < 0 THEN -A.Qty ELSE 0 END) AS Issued
     , SUM(A.Qty * A.UnitCost) AS StockValue
INTO #MS_BF
FROM #MS_A A
INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = A.TenantId AND B.ProductId = A.ProductId
LEFT JOIN #MS_REF REF ON REF.SeqId = CASE WHEN A.Qty > 0 THEN A.SeqId ELSE A.RefId END
OUTER APPLY (SELECT TOP 1 T.DonorId FROM [common].[TransactionHeader] T WITH (NOLOCK)
             WHERE T.TenantId = A.TenantId AND T.OrgId = A.OrgId AND T.DocId = A.DocId) TH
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
  AND (ISNULL(TH.DonorId, 0) = 0 OR EXISTS (SELECT 1 FROM [purchase].[Donor] Z WITH (NOLOCK) WHERE Z.TenantId = A.TenantId AND Z.DonorId = TH.DonorId))
GROUP BY A.ProductId, A.WarehouseId, A.RackId, ISNULL(A.BatchNo, 'N/A'), ISNULL(REF.SourceDocNo, 'N/A')
       , CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END;

SELECT A.ProductId, A.WarehouseId, A.RackId, A.LineId
     , ISNULL(A.BatchNo, 'N/A') AS BatchNo
     , ISNULL(REF.SourceDocNo, 'N/A') AS SourceDocNo
     , CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END AS QcStatus
     , A.ExpiryDate
     , ISNULL(TH.DonorId, 0) AS DonorId
     , CASE WHEN A.RackTransferId <> 0 THEN 1 ELSE 0 END AS IsBinTransfer
     , CASE WHEN A.RackTransferId <> 0 THEN RT.DocNo ELSE A.DocNo END AS TranNo
     , CASE WHEN A.RackTransferId = 0 THEN A.PostDate
            WHEN A.Sgn < 0 THEN ISNULL(DATEADD(MINUTE, 2, RT.PostedDate), '1753-01-01')
            ELSE ISNULL(DATEADD(MINUTE, 1, RT.PostedDate), '1753-01-01') END AS PostDate
     , CASE WHEN A.RackTransferId <> 0 THEN RT.CreatedDate ELSE A.CreatedDate END AS CreatedDate
     , CASE WHEN B.InboundCostingMethod = 2 THEN ISNULL(A.UnitCost, 0.00) / ISNULL(SUM(A.Qty), 1.00) ELSE A.UnitCost END AS UnitCost
     , SUM(CASE WHEN (A.Qty > 0 AND A.RackTransferId = 0) OR (A.Qty < 0 AND A.RackTransferId <> 0) THEN ABS(A.Qty) ELSE 0 END) AS Received
     , SUM(CASE WHEN (A.Qty < 0 AND A.RackTransferId = 0) OR (A.Qty > 0 AND A.RackTransferId <> 0) THEN ABS(A.Qty) ELSE 0 END) AS Issued
     , CASE WHEN A.AgainstType = 1002 AND A.DocType = 1097 THEN TH.[Subject]
            WHEN A.Sgn < 0 AND A.DocType = 1281 AND ISJSON(TH.PatientDetail) > 0
                THEN CASE WHEN JSON_VALUE(TH.PatientDetail, '$.Type') = 1 THEN 'PID : ' + JSON_VALUE(TH.PatientDetail, '$.PatientID')
                          ELSE JSON_VALUE(TH.PatientDetail, '$.Description') END
            WHEN A.DocType = 1042 AND A.RackTransferId = 0
                THEN CASE WHEN SAJR.CategoryId = 0
                              THEN CASE SAJR.TypeId WHEN 1 THEN 'Plus Adjustment' WHEN 2 THEN 'Minus Adjustment'
                                                    WHEN 3 THEN 'VVM Adjustment' WHEN 4 THEN 'Quarantine'
                                                    WHEN 5 THEN 'Programme Change' END
                          WHEN SAJR.CategoryId = 2 THEN 'Opening Balance'
                          WHEN SAJR.CategoryId = 3 THEN 'Access Mode Transfer'
                          WHEN SAJR.CategoryId = 4 THEN 'Quality Check'
                          WHEN SAJR.CategoryId = 5 THEN 'Quarantine'
                          ELSE N'Stock Adjustment' END
            WHEN A.DocType IN (1045, 1042) AND A.RackTransferId <> 0 THEN 'Bin Transfer'
            ELSE AG.AgainstName END AS AgainstName
INTO #MS_L
FROM #MS_A A
INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = A.TenantId AND B.ProductId = A.ProductId
INNER JOIN [inventory].[Warehouse] D WITH (NOLOCK) ON D.TenantId = A.TenantId AND D.WarehouseId = A.WarehouseId
INNER JOIN [org].[OrganizationHierarchy] ORGH WITH (NOLOCK) ON ORGH.TenantId = D.TenantId AND ORGH.OrgId = D.BusinessUnitId
OUTER APPLY (SELECT TOP 1 T.DonorId, T.[Subject], T.PatientDetail FROM [common].[TransactionHeader] T WITH (NOLOCK)
             WHERE T.TenantId = A.TenantId AND T.OrgId = A.OrgId AND T.DocId = A.DocId
               AND ((A.Qty > 0 AND T.DocType = 1045) OR (A.Qty < 0 AND T.DocType IN (1097, 1281)))) TH
OUTER APPLY (SELECT TOP 1 R.TypeId, R.CategoryId
             FROM [inventory].[StockAdjustmentDetail] SAJ WITH (NOLOCK)
             INNER JOIN [inventory].[StockAdjustmentReasonHeader] R WITH (NOLOCK)
                 ON R.TenantId = SAJ.TenantId AND R.ReasonId = SAJ.AdjustmentResonId
             WHERE A.DocType = 1042 AND SAJ.TenantId = A.TenantId AND SAJ.AdjustmentId = A.DocId AND SAJ.ProductId = A.ProductId
               AND (A.Qty < 0 OR R.TypeId IN (1, 3))) SAJR
OUTER APPLY (SELECT TOP 1 G.AgainstName FROM (
                 SELECT CAST('' AS NVARCHAR(500)) AS AgainstName WHERE A.AgainstId = 0
                 UNION ALL
                 SELECT V.VendorName FROM [purchase].[Vendor] V WITH (NOLOCK)
                 WHERE V.TenantId = A.TenantId AND V.VendorId = A.AgainstId AND V.DocStatus = 3
                 UNION ALL
                 SELECT E.FullName FROM [org].[Employee] E WITH (NOLOCK)
                 WHERE E.TenantId = A.TenantId AND E.EmpId = A.AgainstId AND E.DocStatus = 3
                 UNION ALL
                 SELECT W2.WarehouseName FROM [inventory].[Warehouse] W2 WITH (NOLOCK)
                 INNER JOIN [org].[OrganizationHierarchy] O2 WITH (NOLOCK) ON O2.TenantId = W2.TenantId AND O2.OrgId = W2.BusinessUnitId
                 INNER JOIN [system].[ListValue] HF2 WITH (NOLOCK)
                     ON HF2.TenantId = W2.TenantId AND HF2.OrgId = W2.OrgId AND HF2.ListId = 117 AND HF2.ListValueId = O2.HealthFacilityId
                 WHERE W2.TenantId = A.TenantId AND W2.WarehouseId = A.AgainstId AND W2.DocStatus = 3
                 UNION ALL
                 SELECT LV.ListValue FROM [system].[ListValue] LV WITH (NOLOCK)
                 WHERE LV.TenantId = A.TenantId AND LV.OrgId = 0 AND LV.ListId = 30 AND LV.ListValueId = A.AgainstId AND LV.ListValueId <> 0
                 UNION ALL
                 SELECT RE.ReportingEntityName FROM [inventory].[ReportingEntity] RE WITH (NOLOCK)
                 WHERE RE.TenantId = A.TenantId AND RE.ReportingEntityId = A.AgainstId AND RE.DocStatus = 3
             ) G) AG
LEFT JOIN [inventory].[RackTransfer] RT WITH (NOLOCK) ON RT.TenantId = A.TenantId AND RT.DocId = A.RackTransferId
LEFT JOIN #MS_REF REF ON REF.SeqId = CASE WHEN A.Qty > 0 THEN A.SeqId ELSE A.RefId END
WHERE A.PostDate >= @FromUtc
  AND B.DocStatus = 3
  AND NOT (A.Qty > 0 AND A.DocType = 1270)
  AND NOT (A.Qty < 0 AND A.RackTransferId = 0 AND A.DocType = 1045)
  AND (A.AgainstId = 0 OR AG.AgainstName IS NOT NULL)
  AND EXISTS (SELECT 1 FROM [common].[AuditTrial] T WITH (NOLOCK)
              WHERE T.TenantId = A.TenantId AND T.OrgId = A.OrgId AND T.FormId = A.DocType AND T.TranId = A.DocId AND T.ActionType = 'Release')
  AND EXISTS (SELECT 1 FROM [admin].[FinancialPeriod] M WITH (NOLOCK)
              WHERE M.TenantId = A.TenantId AND M.OrgId = A.OrgId AND M.PeriodId = A.PeriodId)
  AND EXISTS (SELECT 1 FROM [system].[ListValue] H WITH (NOLOCK)
              WHERE H.TenantId = B.TenantId AND H.OrgId = {{ORG_ID}} AND H.ListId = 27 AND H.ListValueId = B.ProductGroupId)
  AND EXISTS (SELECT 1 FROM [system].[ListValue] HF WITH (NOLOCK)
              WHERE HF.TenantId = A.TenantId AND HF.OrgId = A.OrgId AND HF.ListId = 117 AND HF.ListValueId = ORGH.HealthFacilityId)
  AND (ISNULL(TH.DonorId, 0) = 0 OR EXISTS (SELECT 1 FROM [purchase].[Donor] Z WITH (NOLOCK) WHERE Z.TenantId = A.TenantId AND Z.DonorId = TH.DonorId))
GROUP BY A.ProductId, A.WarehouseId, A.RackId, A.LineId, A.DocId, A.DocType, A.DocNo, A.RackTransferId, RT.DocNo, RT.PostedDate, RT.CreatedDate
       , A.PostDate, A.CreatedDate, A.Sgn, ISNULL(A.BatchNo, 'N/A'), ISNULL(REF.SourceDocNo, 'N/A')
       , CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END, A.ExpiryDate, ISNULL(TH.DonorId, 0), TH.[Subject], TH.PatientDetail
       , B.InboundCostingMethod, A.UnitCost, A.AgainstType, SAJR.TypeId, SAJR.CategoryId, AG.AgainstName
OPTION (RECOMPILE);

SELECT U.*
     , MAX(U.IsLine) OVER (PARTITION BY U.WarehouseId, U.ProductId, U.RackId, U.BatchNo, U.SourceDocNo, U.QcStatus) AS HasLine
     , SUM(CASE WHEN U.IsLine = 0 THEN U.Received - U.Issued ELSE 0 END) OVER (PARTITION BY U.WarehouseId, U.ProductId, U.RackId, U.BatchNo, U.SourceDocNo, U.QcStatus) AS SectionOpening
     , SUM(U.Received - U.Issued) OVER (PARTITION BY U.WarehouseId, U.ProductId, U.RackId, U.BatchNo, U.SourceDocNo, U.QcStatus
                                         ORDER BY U.IsLine, U.SortDate, U.SortReceived DESC, U.SortIssued ASC, U.CreatedDate, U.SortLine
                                         ROWS UNBOUNDED PRECEDING) AS Balance
     , ROW_NUMBER() OVER (PARTITION BY U.WarehouseId, U.ProductId, U.RackId, U.BatchNo, U.SourceDocNo, U.QcStatus
                          ORDER BY U.IsLine, U.SortDate, U.SortReceived DESC, U.SortIssued ASC, U.CreatedDate, U.SortLine) AS SortNo
INTO #MS_U
FROM (
    SELECT S.ProductId, S.WarehouseId, S.RackId, S.BatchNo, S.SourceDocNo, S.QcStatus, S.ExpiryDate, S.DonorId
         , 0 AS IsLine, 'B/F' AS TranNo, @FromUtc AS PostDate, @FromUtc AS CreatedDate
         , @FromUtc AS SortDate, 0 AS SortReceived, 0 AS SortIssued, 0 AS SortLine
         , S.Received, S.Issued
         , CAST(CASE WHEN S.Received - S.Issued <> 0 THEN S.StockValue / (S.Received - S.Issued) ELSE 0 END AS DECIMAL(38, 6)) AS UnitCost
         , S.StockValue, N'Brought Forward' AS AgainstName
    FROM #MS_BF S
    UNION ALL
    SELECT S.ProductId, S.WarehouseId, S.RackId, S.BatchNo, S.SourceDocNo, S.QcStatus, S.ExpiryDate, S.DonorId
         , 1, S.TranNo, S.PostDate, S.CreatedDate
         , CASE WHEN S.IsBinTransfer = 1 THEN S.CreatedDate ELSE S.PostDate END
         , CASE WHEN S.IsBinTransfer = 1 THEN 0 ELSE S.Received END
         , CASE WHEN S.IsBinTransfer = 1 THEN 0 ELSE S.Issued END
         , CASE WHEN S.IsBinTransfer = 1 THEN 0 ELSE S.LineId END
         , S.Received, S.Issued, CAST(S.UnitCost AS DECIMAL(38, 6)), NULL, S.AgainstName
    FROM #MS_L S
) U;

SELECT X.[Warehouse Name], X.[Product Code], X.[Product Description], X.[UOM], X.[Batch No], X.[Expiry Date]
     , X.[Bin], X.[Source Doc No], X.[QC Status], X.[End User]
     , X.[Transaction Date], X.[Transaction No], X.[Received Qty], X.[Issued Qty], X.[Adjustment Qty], X.[Dispose Qty]
     , X.[Balance Qty], X.[Unit Cost], X.[Stock Value], X.[Against Name]{{TOTAL_COLUMN}}
FROM (
    SELECT U.WarehouseId, U.ProductId, U.SortNo, U.HasLine, U.SectionOpening
         , CASE WHEN U.QcStatus = 0 THEN 2 ELSE U.QcStatus END AS QcKey
         , W.WarehouseName AS [Warehouse Name]
         , B.ProductCode AS [Product Code], B.ProductDesc AS [Product Description], J.ListValue AS [UOM]
         , U.BatchNo AS [Batch No]
         , DATEADD(MINUTE, @TimeOffset, U.ExpiryDate) AS [Expiry Date]
         , ISNULL(RK.RackCode, 'Free Area') AS [Bin]
         , U.SourceDocNo AS [Source Doc No]
         , CASE U.QcStatus WHEN 1 THEN 'QC Pending' WHEN 2 THEN 'QC Passed' WHEN 3 THEN 'QC Failed' WHEN 6 THEN 'Quarantine' ELSE '' END AS [QC Status]
         , DN.DonorCode + ' [' + DN.[Description] + ']' AS [End User]
         , DATEADD(MINUTE, @TimeOffset, U.PostDate) AS [Transaction Date]
         , U.TranNo AS [Transaction No]
         , U.Received AS [Received Qty], U.Issued AS [Issued Qty]
         , 0 AS [Adjustment Qty], 0 AS [Dispose Qty]
         , U.Balance AS [Balance Qty]
         , U.UnitCost AS [Unit Cost]
         , CASE WHEN U.IsLine = 0 THEN U.StockValue ELSE U.Balance * U.UnitCost END AS [Stock Value]
         , U.AgainstName AS [Against Name]
    FROM #MS_U U
    INNER JOIN #MS_W W ON W.WarehouseId = U.WarehouseId
    INNER JOIN [inventory].[Product] B WITH (NOLOCK) ON B.TenantId = {{TENANT_ID}} AND B.ProductId = U.ProductId
    LEFT JOIN [system].[ListValue] J WITH (NOLOCK)
        ON J.TenantId = B.TenantId AND J.OrgId = B.OrgId AND J.ListId = 88 AND J.ListValueId = B.UOMId
    LEFT JOIN [inventory].[Rack] RK WITH (NOLOCK) ON RK.TenantId = {{TENANT_ID}} AND RK.RackId = U.RackId AND RK.WarehouseId = U.WarehouseId AND U.RackId <> 0
    LEFT JOIN [purchase].[Donor] DN WITH (NOLOCK) ON DN.TenantId = {{TENANT_ID}} AND DN.DonorId = U.DonorId AND U.DonorId <> 0
) X{{ZERO_WHERE}}
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);

DROP TABLE #MS_U, #MS_L, #MS_BF, #MS_REF, #MS_A, #MS_W;
MOVEMENTSKU;
    }
}
