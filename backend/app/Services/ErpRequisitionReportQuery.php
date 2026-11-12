<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpRequisitionReportQuery
{
    public const IN_TRANSIT = 'in-transit';

    public const SUMMARY = 'requisition-summary';

    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = [
        self::IN_TRANSIT => 'ORDER BY X.[Issuing Warehouse Code], X.[DocNo], X.[Product Code], X.[Batch No], X.[Expiry Date], X.[Receiving Warehouse Code], X.[Quantity], X.[Programme Code]',
        self::SUMMARY => 'ORDER BY X.[OrderDate] DESC, X.[OrderNo] DESC, X.[WarehouseId], X.[DestinationId], X.[ProgrammeCode]',
    ];

    public static function run(
        string $variant,
        int $tenantId,
        int $orgId,
        int $userId,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        string $fromDate,
        string $toDate,
        int $periodId,
        int $page,
        int $perPage,
        ?int &$total = null,
    ): array {
        $offset = max(0, ($page - 1) * $perPage);

        $declarations = implode("\n", [
            'DECLARE @TenantId AS INT = '.$tenantId,
            'DECLARE @OrgId AS SMALLINT = '.$orgId,
            'DECLARE @UserId AS BIGINT = '.$userId,
            'DECLARE @FromDate AS DATETIME = '.self::quote($fromDate.' 00:00:00'),
            'DECLARE @ToDate AS DATETIME = '.self::quote($toDate.' 23:59:59'),
            'DECLARE @PeriodId AS INT = '.$periodId,
            'DECLARE @TimeOffset AS INT',
            'SELECT @TimeOffset = A.[TimeOffset] FROM [admin].[User] A WITH (NOLOCK) WHERE A.[TenantId] = @TenantId AND A.[UserId] = @UserId',
        ]);

        $warehouseList = self::intList($warehouseIds);
        $productList = self::intList($productIds);
        $provinceList = self::intList($provinceIds);

        $innerScope = '';
        $outerScope = '';
        if ($variant === self::IN_TRANSIT) {
            foreach ([
                'H.WarehouseId' => $warehouseList,
                'H.ProductId' => $productList,
            ] as $column => $list) {
                if ($list !== '') {
                    $innerScope .= "\n\t\t\t\tAND {$column} IN ({$list})";
                }
            }
            foreach ([
                'IssuingWarehouseId' => $warehouseList,
                'ProductId' => $productList,
                'RegionId' => $provinceList,
            ] as $column => $list) {
                if ($list !== '') {
                    $outerScope .= "\n   AND X.[{$column}] IN ({$list})";
                }
            }
        } else {
            foreach ([
                'A.WarehouseId' => $warehouseList,
                'A.ProductId' => $productList,
            ] as $column => $list) {
                if ($list !== '') {
                    $innerScope .= "\n\t\t\t\tAND {$column} IN ({$list})";
                }
            }
            foreach ([
                'WarehouseId' => $warehouseList,
                'ProvinceId' => $provinceList,
            ] as $column => $list) {
                if ($list !== '') {
                    $outerScope .= "\n   AND X.[{$column}] IN ({$list})";
                }
            }
        }

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = $perPage > 0 ? "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY" : '';

        if ($variant === self::IN_TRANSIT) {
            $temporary = self::inTransitTemporaryTables();
            $inner = self::inTransit();
            $drops = "\n\nDROP TABLE #TempListValue";
        } else {
            $temporary = self::summaryTemporaryTables();
            $inner = self::summary();
            $drops = "\n\nDROP TABLE #TempWarehouse\nDROP TABLE #TempListValue";
        }

        $sql = $declarations
            ."\n\n".$temporary
            ."\n\nSELECT X.*{$totalColumn}\nFROM (\n".str_replace('/*SCOPE*/', $innerScope, $inner)."\n) X\nWHERE X.[TenantId] = @TenantId{$outerScope}\n"
            .self::ORDER_BY[$variant]
            .$paging
            .$drops;

        $pdo = DB::connection('sqlsrv_report')->getPdo();
        $stmt = $pdo->query($sql);

        $rows = [];
        do {
            if ($stmt->columnCount() === 0) {
                continue;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($total === null && array_key_exists(self::TOTAL_COLUMN, $row)) {
                    $total = (int) $row[self::TOTAL_COLUMN];
                }
                unset($row[self::TOTAL_COLUMN]);
                $rows[] = $row;
            }
        } while ($stmt->nextRowset());

        $total ??= count($rows);

        return $rows;
    }

    private static function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private static function intList(?string $ids): string
    {
        if ($ids === null || trim($ids) === '') {
            return '';
        }

        $parts = array_filter(
            array_map('trim', explode(',', $ids)),
            static fn ($p) => $p !== '' && preg_match('/^-?\d+$/', $p) === 1,
        );

        return implode(',', $parts);
    }

    private static function inTransitTemporaryTables(): string
    {
        return <<<'SQL'
SELECT *
INTO #TempListValue
FROM
(
	SELECT 0 AS 'ListValueId', '' AS 'ListValue', 0 AS 'OrgId'
	UNION ALL
	SELECT A.ListValueId, A.ListValue, A.OrgId
	FROM [system].[ListValue] A
	WHERE A.TenantId = @TenantId
		AND ListId IN (88)
) X
CREATE NONCLUSTERED INDEX idx_uc_ListValueId
ON #TempListValue(ListValueId)
SQL;
    }

    private static function inTransit(): string
    {
        return <<<'SQL'
	SELECT H.TenantId
		,H.ProductId
		,B.ProductCode AS 'Product Code'
		,B.ProductDesc AS 'Product Description'
		,G.ListValue AS 'Default UOM'
		,CASE WHEN B.IsVaccine = 1 THEN 'TRUE' ELSE 'FALSE' END AS 'IsVaccine'
		,B.VaccineDose AS 'Presentation (Dose)'
		,B.ProductGroupId
		,E.ListValue AS 'Product Group'
		,ST.DestinationId AS 'WarehouseId'
		,FD.WarehouseCode AS 'Receiving Warehouse Code'
		,FD.WarehouseName AS 'Receiving Warehouse Name'
		,ABS(TD.BalQty) AS 'Quantity'
		,H.BatchNo AS 'Batch No'
		,ISNULL(H.ExpiryDate,'1753-01-01') AS 'Expiry Date'
		,HH.DonorCode AS 'Programme Code'
		,HH.[Description] AS 'Programme Name'
		,ORGH.[ProvinceId] AS 'RegionId'
		,ORGH.[DistrictId] AS 'ProvinceId'
		,ORGH.[LLGId] AS 'LGUId'
		,ORGH.[SDPId] AS 'SDPId'
		,ORGH.[ProvinceEng] AS 'Region'
		,ORGH.[DistrictEng] AS 'Province'
		,ORGH.[LLGEng] AS 'LGU'
		,ORGH.[SDPEng] AS 'SDP'
		,HF.ListValue AS 'Health Facility Type'
		,OO.OrgCode AS 'Issuing SDP Code'
		,OO.OrgName AS 'Issuing SDP Name'
		,F.WarehouseCode AS 'Issuing Warehouse Code'
		,F.WarehouseName AS 'Issuing Warehouse Name'
		,H.DocNo
		,H.WarehouseId AS 'IssuingWarehouseId'
		,WTYPE.ListValue AS 'WarehouseType'
		,F.WarehouseType AS 'WarehouseTypeId'
	FROM [common].[Activity] A
		INNER JOIN [inventory].StockTransaction H
			ON A.TenantId = @TenantId
				AND A.ActivityType = 1027
				AND A.FormId = 1045
				AND A.[Subject] <> ''
				AND A.TenantId = H.TenantId
				AND A.[AgainstType] = H.DocType
				AND A.[AgainstId] = H.DocId
				AND H.PostDate >= @FromDate
				AND H.PostDate <= @ToDate
				AND H.PeriodId = CASE WHEN (@PeriodId = 0) THEN A.PeriodId ELSE @PeriodId END/*SCOPE*/
		INNER JOIN [inventory].Product B
			ON H.TenantId = B.TenantId
				AND H.ProductId = B.ProductId
		INNER JOIN [system].[ListValue] D WITH (NOLOCK)
			ON B.TenantId = D.TenantId
				AND B.[ProductId] = B.ProductId
				AND D.OrgId = B.OrgId
				AND D.ListId = 88
				AND D.ListValueId = B.UOMId
		INNER JOIN [system].ListValue E WITH (NOLOCK)
			ON B.TenantId = E.TenantId
				AND B.OrgId = E.OrgId
				AND B.ProductGroupId = E.ListValueId
				AND E.ListId = 27
		INNER JOIN [inventory].[Warehouse] F WITH (NOLOCK)
			ON F.TenantId = H.TenantId
				AND F.WarehouseId = H.WarehouseId
		INNER JOIN #TempListValue G WITH (NOLOCK)
			ON H.OrgId = G.OrgId
				AND B.UOMId = G.ListValueId
		INNER JOIN [purchase].[Donor] HH WITH (NOLOCK)
			ON H.TenantId = HH.TenantId
				AND H.ProgrammeId = HH.DonorId
				AND HH.DocType = 1280
		INNER JOIN [org].[OrganizationHierarchy] ORGH WITH (NOLOCK)
			ON ORGH.[TenantId] = A.[TenantId]
				AND ORGH.[OrgId] = F.[BusinessUnitId]
		INNER JOIN [system].[ListValue] HF
			ON HF.[TenantId] = ORGH.[TenantId]
				AND HF.[OrgId] = H.OrgId
				AND HF.ListValueId = ORGH.HealthFacilityId
				AND HF.ListId = 117
		INNER JOIN common.TransactionHeader ST
			ON ST.TenantId = A.TenantId
				AND ST.DocId = H.DocId
		INNER JOIN common.TransactionDetail TD
			ON TD.TenantId = H.TenantId
				AND TD.DocId = H.DocId
				AND TD.ProductId = H.ProductId
		INNER JOIN [inventory].[Warehouse] FD WITH (NOLOCK)
			ON FD.TenantId = H.TenantId
				AND FD.WarehouseId = ST.DestinationId
		INNER JOIN [org].[Organization] OO
			ON OO.TenantId = FD.TenantId
				AND OO.OrgId = FD.[BusinessUnitId]
		LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
			ON H.TenantId = WTYPE.TenantId
				AND H.[OrgId] = WTYPE.[OrgId]
				AND F.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
	GROUP BY H.TenantId
		,H.ProductId
		,B.ProductCode
		,B.ProductDesc
		,G.ListValue
		,B.IsVaccine
		,B.VaccineDose
		,B.ProductGroupId
		,E.ListValue
		,ST.DestinationId
		,FD.WarehouseCode
		,ABS(TD.BalQty)
		,H.BatchNo
		,H.ExpiryDate
		,HH.DonorCode
		,HH.[Description]
		,ORGH.[ProvinceId]
		,ORGH.[DistrictId]
		,ORGH.[LLGId]
		,ORGH.[SDPId]
		,ORGH.[ProvinceEng]
		,ORGH.[DistrictEng]
		,ORGH.[LLGEng]
		,ORGH.[SDPEng]
		,HF.ListValue
		,OO.OrgCode
		,OO.OrgName
		,F.WarehouseCode
		,F.WarehouseName
		,FD.WarehouseName
		,H.DocNo
		,H.WarehouseId
		,WTYPE.ListValue
		,F.WarehouseType
SQL;
    }

    private static function summaryTemporaryTables(): string
    {
        return <<<'SQL'
SELECT *
INTO #TempWarehouse
FROM
(
	SELECT 0 AS 'Id', '' AS 'Code', '' AS 'Address', '' AS 'WarehouseName', 0 AS 'UnitHeadId'
	UNION ALL
	SELECT A.[WarehouseId], A.[WarehouseCode], A.[Address], A.[WarehouseName], A.[UnitHeadId]
	FROM [inventory].[Warehouse] A WITH (NOLOCK)
	WHERE A.TenantId = @TenantId
		AND A.OrgId = @OrgId
) X
CREATE UNIQUE CLUSTERED INDEX idx_uc_warehouseid
ON #TempWarehouse(Id)

SELECT *
INTO #TempListValue
FROM
(
	SELECT 0 AS 'TenantId', 0 AS 'OrgId', 0 AS 'ListId', 0 AS 'ListValueId', '' AS 'ListValue'
	UNION ALL
	SELECT A.TenantId, A.OrgId, A.ListId, A.ListValueId, A.ListValue
	FROM [system].[ListValue] A WITH (NOLOCK)
	WHERE A.TenantId = @TenantId
		AND A.OrgId = @OrgId
		AND A.ListId IN (18,17,88,27,10)
) X
CREATE UNIQUE CLUSTERED INDEX idx_uc_listid
ON #TempListValue(TenantId, OrgId, ListId, ListValueId)
SQL;
    }

    private static function summary(): string
    {
        return <<<'SQL'
	SELECT H.[DocId] AS 'OrderId'
		,H.[DocNo] AS 'OrderNo'
		,CONVERT(DATE, ISNULL(DATEADD(MINUTE, @TimeOffset, H.[DocDate]), 0), 3) AS 'OrderDate'
		,ISNULL(DATEADD(MINUTE, @TimeOffset, H.[PostedDate]), 0) AS 'PostDate'
		,ISNULL(H.[Description], 'N/A') AS 'Description'
		,H.[ProcessId]
		,H.[PostOrgId]
		,OH.[OrgCode] AS 'PostOrgCode'
		,OH.[OrgEng] AS 'PostOrgName'
		,CASE WHEN H.ProcessId IN (120,9,113,121) AND H.ConsolidatedDelivery = 1 THEN 'Aggregated Requisition' ELSE P.[ProcessDesc] END AS 'TransactionType'
		,Q.ListValue AS 'DocStatus'
		,A.[WarehouseId]
		,E.[Code] AS 'Issuing Warehouse'
		,A.[DestinationId]
		,F.[Code] AS 'Receiving Warehouse'
		,F.[WarehouseName] AS 'Receiving Warehouse Name'
		,E.[WarehouseName] AS 'Issuing Warehouse Name'
		,O.[DisplayName] AS 'CreatedUserDisplayName'
		,O.[FullName] AS 'CreatedUserFullName'
		,CASE H.[PriorityId] WHEN 1 THEN 'Emergency'
			WHEN 2 THEN 'Regular'
			ELSE '' END AS 'Priority'
		,H.TenantId
		,OH.[ProvinceId]
		,OH.[DistrictId]
		,OH.[LLGId]
		,OH.[SDPId]
		,OH.[LLGEng] AS 'LLG'
		,OH.[ProvinceEng] AS 'Province'
		,OH.[DistrictEng] AS 'District'
		,OH.[SDPEng] AS 'SDP'
		,OH.HealthFacilityId AS 'HealthFacilityTypeId'
		,L.ListValue AS 'HealthFacilityType'
		,ISNULL(PRO.DonorCode, '') AS 'ProgrammeCode'
		,ISNULL(PRO.[Description], '') AS 'ProgrammeName'
	FROM [common].[TransactionHeader] H WITH (NOLOCK)
		INNER JOIN [common].[TransactionDetail] A WITH (NOLOCK)
			ON H.TenantId = @TenantId
				AND H.DocType = 1109
				AND H.[DocDate] > @FromDate
				AND H.[DocDate] <= @ToDate
				AND H.TenantId = A.TenantId
				AND H.DocId = A.DocId/*SCOPE*/
		INNER JOIN [inventory].[Product] B WITH (NOLOCK)
			ON B.TenantId = A.TenantId
				AND B.[ProductId] = A.[ProductId]
		INNER JOIN #TempWarehouse E
			ON A.[WarehouseId] = E.[Id]
		INNER JOIN #TempWarehouse F
			ON A.[DestinationId] = F.[Id]
		INNER JOIN [org].[OrganizationHierarchy] OH WITH (NOLOCK)
			ON H.TenantId = OH.TenantId
				AND H.[PostOrgId] = OH.[OrgId]
		INNER JOIN [admin].[User] O WITH (NOLOCK)
			ON O.[Tenantid] = A.[TenantId]
				AND O.UserId = H.CreatedUserId
		INNER JOIN [admin].[FinancialPeriod] M WITH (NOLOCK)
			ON O.TenantId = M.TenantId
				AND O.OrgId = M.OrgId
				AND H.[PeriodId] = M.[PeriodId]
		INNER JOIN #TempListValue Q
			ON H.TenantId = Q.TenantId
				AND H.[OrgId] = Q.[OrgId]
				AND Q.ListId = 10
				AND H.DocStatus = Q.ListValueId
		INNER JOIN [system].[ProcessHeader] P WITH (NOLOCK)
			ON A.TenantId = P.TenantId
				AND H.ProcessId = P.ProcessId
		INNER JOIN [system].ListValue L WITH (NOLOCK)
			ON A.TenantId = L.TenantId
				AND L.OrgId = @OrgId
				AND OH.HealthFacilityId = L.ListValueId
				AND L.ListId = 117
		LEFT JOIN [purchase].[Donor] PRO WITH (NOLOCK)
			ON A.TenantId = PRO.TenantId
				AND A.ProgrammeId = PRO.DonorId
				AND PRO.DocType = 1280
	GROUP BY H.[DocId]
		,H.[DocNo]
		,CONVERT(DATE, ISNULL(DATEADD(MINUTE, @TimeOffset, H.[DocDate]), 0), 3)
		,ISNULL(H.Longitude, 'N/A')
		,ISNULL(DATEADD(MINUTE, @TimeOffset, H.[PostedDate]), 0)
		,ISNULL(H.[Description], 'N/A')
		,H.[ProcessId]
		,H.[PostOrgId]
		,OH.[OrgCode]
		,OH.[OrgEng]
		,CASE WHEN H.ProcessId IN (120,9,113,121) AND H.ConsolidatedDelivery = 1 THEN 'Aggregated Requisition' ELSE P.[ProcessDesc] END
		,Q.ListValue
		,A.[WarehouseId]
		,E.[Code]
		,A.[DestinationId]
		,F.[Code]
		,F.[WarehouseName]
		,E.[WarehouseName]
		,M.StartDate
		,M.EndDate
		,O.[DisplayName]
		,O.[FullName]
		,H.[PriorityId]
		,H.TenantId
		,OH.[ProvinceId]
		,OH.[DistrictId]
		,OH.[LLGId]
		,OH.[SDPId]
		,OH.[LLGEng]
		,OH.[ProvinceEng]
		,OH.[DistrictEng]
		,OH.[SDPEng]
		,OH.HealthFacilityId
		,L.ListValue
		,ISNULL(PRO.DonorCode, '')
		,ISNULL(PRO.[Description], '')
SQL;
    }
}
