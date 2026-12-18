<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpStockAvailabilityConsumptionQuery
{
    private const TOTAL_COLUMN = '__total';

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        int $periodId,
        string $quarters,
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
        ?string &$fiscalYear = null,
    ): array {
        $total = 0;
        $fiscalYear = null;

        $sql = self::build(
            $tenantId, $orgId, $userId, $periodId, self::intList($quarters) ?? '1,2,3,4',
            self::intList($warehouseIds), self::intList($productIds), self::intList($productGroupIds),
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
                }
                unset($row[self::TOTAL_COLUMN]);
                $fiscalYear ??= isset($row['Fiscal Year']) ? (string) $row['Fiscal Year'] : null;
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
        int $periodId,
        string $quarters,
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
            $wh[] = "C.WarehouseId IN ({$warehouses})";
        }
        if ($provinces !== null) {
            $wh[] = "PV.ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $wh[] = "PV.DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $wh[] = "PV.LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $wh[] = "PV.SDPId IN ({$sdps})";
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
    OR (@DefOffice <> 0 AND PV.SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND PV.LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND PV.DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND PV.ProvinceId = @DefRegion)
)";
        }

        $prod = [];
        if ($products !== null) {
            $prod[] = "B.ProductId IN ({$products})";
        }
        if ($productGroups !== null) {
            $prod[] = "B.ProductGroupId IN ({$productGroups})";
        }

        $whWhere = $wh === [] ? '' : "\n  AND ".implode("\n  AND ", $wh);
        $prodWhere = $prod === [] ? '' : "\n  AND ".implode("\n  AND ", $prod);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        $quarterValues = implode(',', array_map(static fn ($q) => "({$q})", explode(',', $quarters)));

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{PERIOD_ID}}', '{{QUARTER_VALUES}}', '{{WH_WHERE}}', '{{PROD_WHERE}}', '{{TOTAL_COLUMN}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $periodId, $quarterValues, $whWhere, $prodWhere, $totalColumn, $paging],
            self::sql(),
        );
    }

    public static function sql(): string
    {
        return <<<'SAC'
SET NOCOUNT ON;
{{DECLARE}}
SELECT Q.[Quarter], FP.PeriodId
     , LEFT(FP.[Description], LEN(FP.[Description]) - CHARINDEX('|', FP.[Description])) AS FiscalYear
INTO #SC_Q
FROM (VALUES {{QUARTER_VALUES}}) Q([Quarter])
CROSS JOIN [admin].[FinancialPeriod] FP WITH (NOLOCK)
WHERE FP.TenantId = {{TENANT_ID}} AND FP.PeriodId = {{PERIOD_ID}};

SELECT C.WarehouseId, C.WarehouseCode, C.DisplayName AS WarehouseName, ISNULL(C.QuarantineWarehouseId, 0) AS QuarantineWarehouseId
     , O.OrgId, O.AccessMode, O.ReportingInterval
     , PV.ProvinceEng, PV.DistrictEng, PV.LLGEng, PV.SDPEng, H.ListValue AS HealthFacilityType
INTO #SC_W
FROM [inventory].[Warehouse] C WITH (NOLOCK)
INNER JOIN [org].[Organization] O WITH (NOLOCK) ON O.TenantId = C.TenantId AND O.OrgId = C.BusinessUnitId
INNER JOIN [org].[OrganizationHierarchy] PV WITH (NOLOCK) ON PV.TenantId = C.TenantId AND PV.OrgId = O.OrgId
INNER JOIN [system].[ListValue] H WITH (NOLOCK)
    ON H.TenantId = C.TenantId AND H.OrgId = {{ORG_ID}} AND H.ListId = 117 AND H.ListValueId = PV.HealthFacilityId
   AND H.[Status] <> 0 AND H.ListValueId <> 0
WHERE C.TenantId = {{TENANT_ID}} AND C.DocStatus = 3 AND C.Isquarantine = 0
  AND O.SbuNotationId IN (3, 4) AND O.OrgId <> 5542
  AND EXISTS (SELECT 1 FROM #SC_Q QQ
              WHERE O.ReportStartingPeriod <= CASE WHEN O.ReportStartingPeriod = 0 OR O.ReportStartingFinancialPeriod <> {{PERIOD_ID}}
                                                   THEN O.ReportStartingPeriod ELSE QQ.[Quarter] END
                AND O.ReportStartingFinancialPeriod <= CASE WHEN O.ReportStartingFinancialPeriod = 0
                                                            THEN O.ReportStartingFinancialPeriod ELSE {{PERIOD_ID}} END){{WH_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_SC_W ON #SC_W(WarehouseId);

SELECT A.OrgId, A.[Quarter], MAX(A.MonthId) AS MonthId
INTO #SC_AM0
FROM [org].[ReportAccessModeHistory] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}} AND A.PeriodId = {{PERIOD_ID}} AND A.OrgId IN (SELECT DISTINCT OrgId FROM #SC_W)
GROUP BY A.OrgId, A.[Quarter];
SELECT M.OrgId, M.[Quarter], MAX(B.AccessMode) AS AccessMode, MAX(B.ReportingInterval) AS ReportingInterval
INTO #SC_AM
FROM #SC_AM0 M
INNER JOIN [org].[ReportAccessModeHistory] B WITH (NOLOCK)
    ON B.TenantId = {{TENANT_ID}} AND B.OrgId = M.OrgId AND B.PeriodId = {{PERIOD_ID}} AND B.MonthId = M.MonthId
GROUP BY M.OrgId, M.[Quarter];

SELECT W.WarehouseId, Q.[Quarter], Q.PeriodId, Q.FiscalYear
     , ISNULL(AM.AccessMode, W.AccessMode) AS AccessMode
INTO #SC_WQ
FROM #SC_W W
CROSS JOIN #SC_Q Q
LEFT JOIN #SC_AM AM ON AM.OrgId = W.OrgId AND AM.[Quarter] = Q.[Quarter]
WHERE ISNULL(AM.AccessMode, W.AccessMode) IN (1, 2, 3)
   OR (ISNULL(AM.AccessMode, W.AccessMode) = 0 AND ISNULL(AM.ReportingInterval, W.ReportingInterval) NOT IN (5, 3));

SELECT B.ProductId, B.ProductCode, B.ProductDesc, B.ProductGroupId, D.ListValue AS UOM, PG.ListValue AS ProductGroup
INTO #SC_PR
FROM [inventory].[Product] B WITH (NOLOCK)
INNER JOIN [system].[ListValue] D WITH (NOLOCK)
    ON D.TenantId = B.TenantId AND D.OrgId = {{ORG_ID}} AND D.ListId = 88 AND D.ListValueId = B.UOMId AND D.[Status] <> 0 AND D.ListValueId <> 0
INNER JOIN [system].[ListValue] PG WITH (NOLOCK)
    ON PG.TenantId = B.TenantId AND PG.OrgId = {{ORG_ID}} AND PG.ListId = 27 AND PG.ListValueId = B.ProductGroupId AND PG.[Status] <> 0 AND PG.ListValueId <> 0
WHERE B.TenantId = {{TENANT_ID}} AND B.DocStatus = 3{{PROD_WHERE}}
OPTION (RECOMPILE);
CREATE UNIQUE CLUSTERED INDEX IX_SC_PR ON #SC_PR(ProductId);

SELECT DISTINCT WarehouseId INTO #SC_WS FROM #SC_WQ;
CREATE UNIQUE CLUSTERED INDEX IX_SC_WS ON #SC_WS(WarehouseId);

CREATE TABLE #SC_P (WarehouseId BIGINT NOT NULL, ProductId BIGINT NOT NULL);
IF (SELECT COUNT(*) FROM #SC_WS) <= 20
    INSERT #SC_P (WarehouseId, ProductId)
    SELECT PW.WarehouseId, PW.ProductId
    FROM [inventory].[ProductWarehouse] PW WITH (NOLOCK)
    INNER JOIN #SC_WS WS ON WS.WarehouseId = PW.WarehouseId
    INNER JOIN #SC_PR PR ON PR.ProductId = PW.ProductId
    WHERE PW.TenantId = {{TENANT_ID}} AND PW.Inactive = 0
    OPTION (RECOMPILE);
ELSE
    INSERT #SC_P (WarehouseId, ProductId)
    SELECT PW.WarehouseId, PW.ProductId
    FROM [inventory].[ProductWarehouse] PW WITH (NOLOCK)
    INNER JOIN #SC_WS WS ON WS.WarehouseId = PW.WarehouseId
    INNER JOIN #SC_PR PR ON PR.ProductId = PW.ProductId
    WHERE PW.TenantId = {{TENANT_ID}} AND PW.Inactive = 0
    OPTION (RECOMPILE, HASH JOIN);
CREATE CLUSTERED INDEX IX_SC_P ON #SC_P(WarehouseId, ProductId);

SELECT DISTINCT V.WarehouseId
INTO #SC_SW
FROM #SC_W W
CROSS APPLY (VALUES (W.WarehouseId), (W.QuarantineWarehouseId)) V(WarehouseId)
WHERE V.WarehouseId <> 0 AND W.WarehouseId IN (SELECT WarehouseId FROM #SC_WQ);
CREATE UNIQUE CLUSTERED INDEX IX_SC_SW ON #SC_SW(WarehouseId);

SELECT A.ProductId, A.WarehouseId
     , CASE WHEN A.PeriodId < {{PERIOD_ID}} THEN 0 ELSE DATEPART(QUARTER, DATEADD(MINUTE, 480, A.PostDate)) END AS QtrKey
     , SUM(CASE WHEN A.QCStatus = 1 THEN A.Qty ELSE 0 END) AS QC_Pending
     , SUM(CASE WHEN A.QCStatus IN (2, 0) THEN A.Qty ELSE 0 END) AS QC_Passed
     , SUM(CASE WHEN A.QCStatus = 3 THEN A.Qty ELSE 0 END) AS QC_Failed
INTO #SC_QC0
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
WHERE A.TenantId = {{TENANT_ID}} AND A.PeriodId <= {{PERIOD_ID}}
  AND A.WarehouseId IN (SELECT WarehouseId FROM #SC_SW)
GROUP BY A.ProductId, A.WarehouseId
       , CASE WHEN A.PeriodId < {{PERIOD_ID}} THEN 0 ELSE DATEPART(QUARTER, DATEADD(MINUTE, 480, A.PostDate)) END
OPTION (RECOMPILE, HASH GROUP);

SELECT X.ProductId, X.WarehouseId, Q.[Quarter]
     , SUM(X.QC_Pending) AS QC_Pending, SUM(X.QC_Passed) AS QC_Passed, SUM(X.QC_Failed) AS QC_Failed
INTO #SC_QC
FROM #SC_QC0 X
INNER JOIN #SC_Q Q ON X.QtrKey <= Q.[Quarter]
GROUP BY X.ProductId, X.WarehouseId, Q.[Quarter];
CREATE CLUSTERED INDEX IX_SC_QC ON #SC_QC(WarehouseId, ProductId, [Quarter]);

SELECT S.ProductId, S.WarehouseId, S.DocId, S.BatchNo, S.LotNo, S.VVMId, S.ProgrammeId
INTO #SC_R0
FROM [inventory].[Stock] S WITH (NOLOCK)
INNER JOIN #SC_SW SW ON SW.WarehouseId = S.WarehouseId
WHERE S.TenantId = {{TENANT_ID}} AND S.IsReserve = 1
GROUP BY S.ProductId, S.WarehouseId, S.DocId, S.BatchNo, S.LotNo, S.VVMId, S.ProgrammeId
HAVING SUM(S.Qty) <> 0;
CREATE CLUSTERED INDEX IX_SC_R0 ON #SC_R0(ProductId, WarehouseId, DocId);

SELECT A.ProductId, A.WarehouseId
     , CASE WHEN A.PeriodId < {{PERIOD_ID}} THEN 0 ELSE DATEPART(QUARTER, DATEADD(MINUTE, 480, A.PostDate)) END AS QtrKey
     , SUM(A.Qty) AS Qty
INTO #SC_RS0
FROM [inventory].[SerialBatchTransaction] A WITH (NOLOCK)
INNER JOIN #SC_R0 R
    ON R.ProductId = A.ProductId AND R.WarehouseId = A.WarehouseId AND R.DocId = A.DocId AND R.BatchNo = A.BatchNo
   AND R.LotNo = A.LotNo AND R.VVMId = A.VVMId AND R.ProgrammeId = A.ProgrammeId
WHERE A.TenantId = {{TENANT_ID}} AND A.IsValid = 1 AND A.PeriodId <= {{PERIOD_ID}}
GROUP BY A.ProductId, A.WarehouseId
       , CASE WHEN A.PeriodId < {{PERIOD_ID}} THEN 0 ELSE DATEPART(QUARTER, DATEADD(MINUTE, 480, A.PostDate)) END;

SELECT X.ProductId, X.WarehouseId, Q.[Quarter], ABS(SUM(X.Qty)) AS ResQty
INTO #SC_RS
FROM #SC_RS0 X
INNER JOIN #SC_Q Q ON X.QtrKey <= Q.[Quarter]
GROUP BY X.ProductId, X.WarehouseId, Q.[Quarter];
CREATE CLUSTERED INDEX IX_SC_RS ON #SC_RS(WarehouseId, ProductId, [Quarter]);

SELECT WQ.FiscalYear AS [Fiscal Year], WQ.[Quarter]
     , W.ProvinceEng AS [Region], W.DistrictEng AS [Province], W.LLGEng AS [City], W.SDPEng AS [Office]
     , W.WarehouseCode AS [Warehouse Code], W.WarehouseName AS [Warehouse], W.HealthFacilityType AS [Health Facility Type]
     , CASE WQ.AccessMode WHEN 1 THEN 'Online' WHEN 2 THEN 'Offline' WHEN 3 THEN 'Mobile' ELSE 'None' END AS [Access Mode]
     , CASE WHEN WQ.AccessMode IN (1, 2, 3) OR (ISNULL(DD.Reported, 0) = 1 AND WQ.AccessMode = 0) THEN 1 ELSE 0 END AS [Reported]
     , ISNULL(DH.DocNo, 'N/A') AS [Data Entry No]
     , PR.ProductCode AS [Product Code], PR.ProductDesc AS [Product Description], PR.UOM, PR.ProductGroup AS [Product Group]
     , ISNULL(A.BFSystemQty, 0) AS [Opening Balance], ISNULL(A.ReceivedQty, 0) AS [Received Qty]
     , ISNULL(A.TotalIssuedQty, 0) AS [Issued Qty], ISNULL(A.RequestedQty, 0) AS [Requested Qty]
     , ISNULL(A.NonUsableQty, 0) AS [Disposed Qty], ISNULL(A.CFSystemQty, 0) AS [Stock Balance]
     , CASE WHEN WQ.AccessMode <> 0 THEN ISNULL(A.IssueThroughRequisitionQty, 0) ELSE ISNULL(A.TotalIssuedQty, 0) END AS [Consumption]
     , ISNULL(A.AMCQty, 0) AS [AMC]
     , ISNULL(I.QC_Pending, 0) + ISNULL(I.QC_Passed, 0) AS [Stock On Hand]
     , ROUND(CASE WHEN ISNULL(A.AMCQty, 0) = 0 THEN 0
                  ELSE NULLIF(ISNULL(I.QC_Pending, 0) + ISNULL(I.QC_Passed, 0), 0) / NULLIF(A.AMCQty, 0) END, 2) AS [MOS]
     , ISNULL(I.QC_Pending, 0) AS [QC Pending Qty], ISNULL(I.QC_Passed, 0) AS [QC Passed Qty], ISNULL(QF.QC_Failed, 0) AS [QC Failed Qty]
     , ISNULL(J.ResQty, 0) AS [Reserved Qty], ISNULL(I.QC_Passed, 0) - ISNULL(J.ResQty, 0) AS [Available for Allocation]{{TOTAL_COLUMN}}
FROM #SC_WQ WQ
INNER JOIN #SC_W W ON W.WarehouseId = WQ.WarehouseId
INNER JOIN #SC_P P ON P.WarehouseId = WQ.WarehouseId
INNER JOIN #SC_PR PR ON PR.ProductId = P.ProductId
LEFT JOIN [inventory].[QuarterlyStockSummery] A WITH (NOLOCK)
    ON A.TenantId = {{TENANT_ID}} AND A.ProductId = P.ProductId AND A.WarehouseId = WQ.WarehouseId
   AND A.PeriodId = WQ.PeriodId AND A.[Quarter] = WQ.[Quarter]
LEFT JOIN [inventory].[DataEntryHeader] DH WITH (NOLOCK)
    ON DH.TenantId = {{TENANT_ID}} AND DH.FacilityId = W.OrgId AND DH.PeriodId = WQ.PeriodId AND DH.Interval = WQ.[Quarter]
   AND DH.ReportingInterval = 4 AND DH.DocStatus = 3
LEFT JOIN [inventory].[DataEntryDetail] DD WITH (NOLOCK)
    ON DD.TenantId = {{TENANT_ID}} AND DD.DocId = DH.DocId AND DD.ProductId = P.ProductId
LEFT JOIN #SC_QC I ON I.WarehouseId = WQ.WarehouseId AND I.ProductId = P.ProductId AND I.[Quarter] = WQ.[Quarter]
LEFT JOIN #SC_QC QF ON QF.WarehouseId = W.QuarantineWarehouseId AND QF.ProductId = P.ProductId AND QF.[Quarter] = WQ.[Quarter]
LEFT JOIN #SC_RS J ON J.WarehouseId = WQ.WarehouseId AND J.ProductId = P.ProductId AND J.[Quarter] = WQ.[Quarter]
WHERE ISNULL(I.QC_Pending, 0) + ISNULL(I.QC_Passed, 0) <> 0 OR ISNULL(A.CFSystemQty, 0) <> 0
ORDER BY W.WarehouseName, W.WarehouseId, WQ.[Quarter], PR.ProductGroup, PR.ProductDesc, PR.ProductCode, DH.DocNo{{PAGING}};

DROP TABLE #SC_RS, #SC_RS0, #SC_R0, #SC_QC, #SC_QC0, #SC_SW, #SC_P, #SC_WS, #SC_PR, #SC_WQ, #SC_AM, #SC_AM0, #SC_W, #SC_Q;
SAC;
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
