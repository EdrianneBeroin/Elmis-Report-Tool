<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpNearExpiryQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY [WarehouseName], [ProductDesc], [BatchNo], [ExpiryDate], [ProgrammeCode]';

    private const COLUMNS = [
        'ProductId', 'ProductDesc', 'BatchNo', 'ExpiryDate', 'VVMId', 'VVM Stage',
        'WarehouseId', 'WarehouseName', 'SDP', 'LLGId', 'LLG', 'DistrictId',
        'District', 'ProvinceId', 'Province', 'ExpiryingIn36PlusMonths', 'ExpiryingIn36Months',
        'ExpiryingIn24Months', 'ExpiryingIn12Months', 'ExpiryingIn9Months', 'ExpiryingIn6Months',
        'ExpiryingIn3Months', 'ExpiryingIn1Months', 'ProvinceEng', 'DistrictEng', 'LLGEng',
        'SDPEng', 'ReportExtractionBSDate', 'ProductCode', 'DefaultUOM', 'IsVaccine',
        'ProductGroup', 'StockBalance', 'ProgrammeCode', 'ProgrammeName', 'HealthFacilityType',
        'WarehouseTypeId', 'WarehouseType', 'UnitCost', 'TotalValue', 'QCStatus',
    ];

    /**
     * @param  string|null  $sqlWhere  Template fragment from METADATAWEB.
     * @param  string|null  $warehouseIds  Comma-separated ids, or null for every warehouse.
     * @param  string|null  $productIds  Comma-separated ids, or null for every product.
     * @param  string|null  $provinceIds  Comma-separated region/province OrgIds, or null.
     * @param  int  $perPage  0 returns everything; anything else pages the result.
     * @param  int|null  $total  Out: rows before paging.
     * @return list<array<string, mixed>>
     */
    public static function run(
        int $tenantId,
        ?string $sqlWhere,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
    ): array {
        $total = 0;

        $sql = self::build(
            $tenantId,
            $sqlWhere,
            self::intList($warehouseIds),
            self::intList($productIds),
            self::intList($provinceIds),
            $page,
            $perPage,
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
                $rows[] = $row;
            }
        } while ($stmt->nextRowset());

        if ($perPage <= 0) {
            $total = count($rows);
        }

        return $rows;
    }

    private static function build(
        int $tenantId,
        ?string $sqlWhere,
        ?string $warehouses,
        ?string $products,
        ?string $provinces,
        int $page,
        int $perPage,
    ): string {
        $productScope = $products !== null ? "\t\t\t\t\tAND A.ProductId IN ({$products})\n" : '';
        $warehouseScope = $warehouses !== null ? "\t\t\t\t\tAND A.WarehouseId IN ({$warehouses})" : '';

        $inner = str_replace(
            ['{{PRODUCT_SCOPE}}', '{{WAREHOUSE_SCOPE}}'],
            [$productScope, $warehouseScope],
            self::innerSql($tenantId),
        );

        $conditions = [];
        if ($provinces !== null) {
            $conditions[] = "X.ProvinceId IN ({$provinces})";
        }
        if ($sqlWhere !== null && $sqlWhere !== '') {
            $conditions[] = '('.str_replace("''", "'", $sqlWhere).')';
        }
        $where = $conditions === [] ? '' : "\nWHERE ".implode(' AND ', $conditions);

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        $select = implode(', ', array_map(static fn ($c) => "[{$c}]", self::COLUMNS));

        return "SELECT {$select}{$totalColumn}\nFROM ".$inner.$where."\n".self::ORDER_BY.$paging;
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

    private static function innerSql(int $tenantId): string
    {
        $sql = <<<'NEAREXPIRY'
(
		SELECT XX.ProductId
				,XX.ProductDesc AS'ProductDesc'
				,XX.[BatchNo]
				,XX.ExpiryDate 
				,XX.VVMId
				,XX.[VVM Stage] AS 'VVM Stage'
				,XX.WarehouseId
				,XX.WarehouseName
				,XX.SDPId
				,XX.SDP
				,XX.LLGId
				,XX.LLG
				,XX.DistrictId
				,XX.District
				,XX.ProvinceId
				,XX.Province
				,XX.ExpiryingIn36PlusMonths
				,XX.ExpiryingIn36Months
				,XX.ExpiryingIn24Months
				,XX.ExpiryingIn12Months
				,XX.ExpiryingIn9Months
				,XX.ExpiryingIn6Months
				,XX.ExpiryingIn3Months
				,XX.ExpiryingIn1Months
				,XX.ProvinceEng
				,XX.DistrictEng
				,XX.LLGEng
				,XX.SDPEng
				,XX.ReportExtractionBSDate
				--,0 AS 'IsVaccine'
				,'' AS 'PurchaseOrderNumber'
				,'' AS 'PurchasedSupplierName'
				,XX.ProductGroupId
				--newly added
				,XX.ProductCode
				,XX.DefaultUOM
				,XX.IsVaccine
				,XX.ProductGroup
				,XX.StockBalance
				,XX.ProgrammeCode
				,XX.ProgrammeName
				,XX.HealthFacilityType
				,XX.WarehouseType
				,XX.WarehouseTypeId
				,AVG(XX.UnitCost) 'UnitCost'
				,SUM(XX.TotalValue) 'TotalValue'
				,CASE WHEN XX.QcStatus = 1 THEN 'QC Pending' WHEN XX.QcStatus = 2 THEN 'QC Passed' WHEN XX.QcStatus = 3 THEN 'QC Failed' WHEN XX.QcStatus = 6 THEN 'Quarantine' ELSE '' END AS 'QCStatus'
	 FROM (	
		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,SUM(A.BalQty) AS 'ExpiryingIn36PlusMonths'
			,0 AS 'ExpiryingIn36Months'
			,0 AS 'ExpiryingIn24Months'
			,0 AS 'ExpiryingIn12Months'
			,0 AS 'ExpiryingIn9Months'
			,0 AS 'ExpiryingIn6Months'
			,0 AS 'ExpiryingIn3Months'
			,0 AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(GETUTCDATE() AS DATE) AND CAST(DATEADD(MONTH, 6, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,36,@CurrentDate_ ) AS DATE)
					AND A.[ExpiryDate] > CAST(DATEADD(MONTH,36,@CurrentDate_ ) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId			
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG WITH (NOLOCK)
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--	ON A.ProductId = Y.ProductId
			--		AND A.WarehouseId = Y.WarehouseId
			--		AND A.BatchNo = Y.BatchNo
			--		AND A.LotNo = Y.LotNo
			--		AND A.VVMId = Y.VVMID
			--		AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0

		UNION ALL

		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,0 AS 'ExpiryingIn36PlusMonths'
			,SUM(A.BalQty) AS 'ExpiryingIn36Months'
			,0 AS 'ExpiryingIn24Months'
			,0 AS 'ExpiryingIn12Months'
			,0 AS 'ExpiryingIn9Months'
			,0 AS 'ExpiryingIn6Months'
			,0 AS 'ExpiryingIn3Months'
			,0 AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A  WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(GETUTCDATE() AS DATE) AND CAST(DATEADD(MONTH, 6, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] > CAST(DATEADD(MONTH,24,@CurrentDate_) AS DATE)
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,36,@CurrentDate_) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId
			--newly added
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG WITH (NOLOCK)
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--ON A.ProductId = Y.ProductId
			--	AND A.WarehouseId = Y.WarehouseId
			--	AND A.BatchNo = Y.BatchNo
			--	AND A.LotNo = Y.LotNo
			--	AND A.VVMId = Y.VVMID
				--AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0

		UNION ALL
 
		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,0 AS 'ExpiryingIn36PlusMonths'
			,0 AS 'ExpiryingIn36Months'
			,SUM(A.BalQty) AS 'ExpiryingIn24Months'
			,0 AS 'ExpiryingIn12Months'
			,0 AS 'ExpiryingIn9Months'
			,0 AS 'ExpiryingIn6Months'
			,0 AS 'ExpiryingIn3Months'
			,0 AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(GETUTCDATE() AS DATE) AND CAST(DATEADD(MONTH, 6, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] > CAST(DATEADD(MONTH,12,@CurrentDate_) AS DATE)
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,24,@CurrentDate_) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId
			--newly added
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--ON A.ProductId = Y.ProductId
			--	AND A.WarehouseId = Y.WarehouseId
			--	AND A.BatchNo = Y.BatchNo
			--	AND A.LotNo = Y.LotNo
			--	AND A.VVMId = Y.VVMID
			--	AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0

		UNION ALL 

		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,0 AS 'ExpiryingIn36PlusMonths'
			,0 AS 'ExpiryingIn36Months'
			,0 AS 'ExpiryingIn24Months'
			,SUM(A.BalQty) AS 'ExpiryingIn12Months'
			,0 AS 'ExpiryingIn9Months'
			,0 AS 'ExpiryingIn6Months'
			,0 AS 'ExpiryingIn3Months'
			,0 AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(GETUTCDATE() AS DATE) AND CAST(DATEADD(MONTH, 6, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] > CAST(DATEADD(MONTH,9,@CurrentDate_) AS DATE)
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,12,@CurrentDate_) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId
			--newly added
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG WITH (NOLOCK)
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--ON A.ProductId = Y.ProductId
			--	AND A.WarehouseId = Y.WarehouseId
			--	AND A.BatchNo = Y.BatchNo
			--	AND A.LotNo = Y.LotNo
			--	AND A.VVMId = Y.VVMID
			--	AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0

		UNION ALL
			
		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,0 AS 'ExpiryingIn36PlusMonths'
			,0 AS 'ExpiryingIn36Months'
			,0 AS 'ExpiryingIn24Months'
			,0 AS 'ExpiryingIn12Months'
			,SUM(A.BalQty) AS 'ExpiryingIn9Months'
			,0 AS 'ExpiryingIn6Months'
			,0 AS 'ExpiryingIn3Months'
			,0 AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(GETUTCDATE() AS DATE) AND CAST(DATEADD(MONTH, 6, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] > CAST(DATEADD(MONTH,6,@CurrentDate_) AS DATE)
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,9,@CurrentDate_) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId
			--newly added
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG WITH (NOLOCK)
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--ON A.ProductId = Y.ProductId
			--	AND A.WarehouseId = Y.WarehouseId
			--	AND A.BatchNo = Y.BatchNo
			--	AND A.LotNo = Y.LotNo
			--	AND A.VVMId = Y.VVMID
			--	AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0
		
		UNION ALL

		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,0 AS 'ExpiryingIn36PlusMonths'
			,0 AS 'ExpiryingIn36Months'
			,0 AS 'ExpiryingIn24Months'
			,0 AS 'ExpiryingIn12Months'
			,0 AS 'ExpiryingIn9Months'
			,SUM(A.BalQty) AS 'ExpiryingIn6Months'
			,0 AS 'ExpiryingIn3Months'
			,0 AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(GETUTCDATE() AS DATE) AND CAST(DATEADD(MONTH, 6, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] > CAST(DATEADD(MONTH,3,@CurrentDate_) AS DATE)
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,6,@CurrentDate_) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId
			--newly added
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG WITH (NOLOCK)
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--ON A.ProductId = Y.ProductId
			--	AND A.WarehouseId = Y.WarehouseId
			--	AND A.BatchNo = Y.BatchNo
			--	AND A.LotNo = Y.LotNo
			--	AND A.VVMId = Y.VVMID
			--	AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0

		UNION ALL 

		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,0 AS 'ExpiryingIn36PlusMonths'
			,0 AS 'ExpiryingIn36Months'
			,0 AS 'ExpiryingIn24Months'
			,0 AS 'ExpiryingIn12Months'
			,0 AS 'ExpiryingIn9Months'
			,0 AS 'ExpiryingIn6Months'
			,SUM(A.BalQty) AS 'ExpiryingIn3Months'
			,0 AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A  WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(DATEADD(MONTH, 2, GETUTCDATE()) AS DATE) AND CAST(DATEADD(MONTH, 3, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] > CAST(DATEADD(MONTH,1,@CurrentDate_) AS DATE)
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,3,@CurrentDate_) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId
			--newly added
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG WITH (NOLOCK)
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--ON A.ProductId = Y.ProductId
			--	AND A.WarehouseId = Y.WarehouseId
			--	AND A.BatchNo = Y.BatchNo
			--	AND A.LotNo = Y.LotNo
			--	AND A.VVMId = Y.VVMID
			--	AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0

		UNION ALL 

		SELECT	A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,CASE WHEN (A.VVMId = 0) THEN 'N/A' ELSE ISNULL(H.ListValue,'N/A')END AS 'VVM Stage'
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId AS 'SDPId'
			,D.OrgNpl AS 'SDP'
			,D.OrgEng AS 'SDPEng'
			,D.LLGId AS 'LLGId'
			,D.LLGNpl AS 'LLG'
			,D.LLGEng AS 'LLGEng'
			,D.DistrictId AS 'DistrictId'
			,D.DistrictNpl AS 'District'
			,D.DistrictEng AS 'DistrictEng'
			,D.ProvinceId AS 'ProvinceId'
			,D.ProvinceNpl AS 'Province'
			,D.ProvinceEng AS 'ProvinceEng'
			,0 AS 'ExpiryingIn36PlusMonths'
			,0 AS 'ExpiryingIn36Months'
			,0 AS 'ExpiryingIn24Months'
			,0 AS 'ExpiryingIn12Months'
			,0 AS 'ExpiryingIn9Months'
			,0 AS 'ExpiryingIn6Months'
			,0 AS 'ExpiryingIn3Months'
			,SUM(A.BalQty) AS 'ExpiryingIn1Months'
			,B.ProductGroupId
			,[common].[GetBSDate](CAST(GETDATE() AS DATE)) 'ReportExtractionBSDate'
			--newly added
			,B.ProductCode
			,UOM.ListValue AS 'DefaultUOM'
			,B.IsVaccine
			,PROG.ListValue AS 'ProductGroup'
			,SUM(A.BalQty) AS 'StockBalance'
			,PRG.DonorCode AS 'ProgrammeCode'
			,PRG.Description AS 'ProgrammeName'
			,HF.ListValue AS 'HealthFacilityType'
			,WTYPE.ListValue AS 'WarehouseType'
			,C.WarehouseType AS 'WarehouseTypeId'
			,AVG(A.UnitCost) 'UnitCost'
			,AVG(A.UnitCost) * SUM(A.BalQty) 'TotalValue'
			,A.QcStatus
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
			INNER JOIN [inventory].[Product] B WITH (NOLOCK)
				ON A.TenantId = @TenantId_
{{PRODUCT_SCOPE}}{{WAREHOUSE_SCOPE}}
					--AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE) BETWEEN CAST(GETUTCDATE() AS DATE) AND CAST(DATEADD(MONTH, 1, GETUTCDATE()) AS DATE)
					AND CAST(ISNULL(A.[ExpiryDate], '1753-01-01') AS DATE)  <> '1753-01-01'
					AND A.[ExpiryDate] >= CAST(@CurrentDate_ AS DATE)
					AND A.[ExpiryDate] <= CAST(DATEADD(MONTH,1,@CurrentDate_) AS DATE)
					AND A.[BatchNo] <> 'N/A'
					AND A.TenantId = B.TenantId
					AND A.ProductId = B.ProductId
			INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
				ON A.TenantId = C.TenantId
					AND A.WarehouseId = C.WarehouseId
					AND C.IsQuarantine = 0
			INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
				ON C.TenantId = D.TenantId
					AND C.BusinessUnitId = D.OrgId
			INNER JOIN [system].[ListValue] H WITH (NOLOCK)
				ON H.ListId = 122
					AND A.TenantId = H.TenantId
					AND A.OrgId = H.OrgId
					AND A.VVMId = H.ListValueId
			--newly added
			INNER JOIN [system].[ListValue] UOM WITH (NOLOCK)
				ON A.[TenantId] = UOM.[TenantId]
					AND A.[OrgId] = UOM.[OrgId]
					AND UOM.[ListId] = 88
					AND B.[UOMId] = UOM.[ListValueId]
			INNER JOIN [system].[ListValue] PROG WITH (NOLOCK)
				ON A.[TenantId] = PROG.[TenantId]
					AND A.[OrgId] = PROG.[OrgId]
					AND PROG.[ListId] = 27
					AND B.[ProductGroupId] = PROG.[ListValueId]
			INNER JOIN [purchase].[Donor] PRG WITH (NOLOCK)
				ON A.TenantId = PRG.TenantId
					AND PRG.DocType = 1280
					AND A.ProgrammeId =  PRG.DonorId
			--INNER JOIN [org].[Organization] O WITH (NOLOCK)
			--	ON C.TenantId = O.TenantId
			--		AND O.[Status] = 2
			--		AND C.[BusinessUnitId] = O.OrgId
			INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
					AND A.[OrgId] = HF.OrgId
					AND HF.[Status] = 2
					AND D.HealthFacilityId = HF.ListValueId 
					AND HF.ListId = 117
			--INNER JOIN #TempStock Y
			--ON A.ProductId = Y.ProductId
			--	AND A.WarehouseId = Y.WarehouseId
			--	AND A.BatchNo = Y.BatchNo
			--	AND A.LotNo = Y.LotNo
			--	AND A.VVMId = Y.VVMID
			--	AND A.ProgrammeId = Y.ProgrammeId
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND C.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
		GROUP BY A.ProductId
			,B.ProductDesc
			,A.BatchNo
			,A.ExpiryDate
			,A.VVMId
			,H.ListValue
			,A.WarehouseId
			,C.WarehouseName
			,D.OrgId
			,D.OrgNpl
			,D.OrgEng
			,D.LLGId
			,D.LLGNpl
			,D.LLGEng
			,D.DistrictId
			,D.DistrictNpl
			,D.DistrictEng
			,D.ProvinceId
			,D.ProvinceNpl
			,D.ProvinceEng 
			,B.ProductGroupId
			--newly added
			,B.ProductCode
			,UOM.ListValue
			,B.IsVaccine
			,PROG.ListValue
			,PRG.DonorCode
			,PRG.Description
			,HF.ListValue
			,WTYPE.ListValue
			,C.WarehouseType
			--,A.UnitCost
			,A.QcStatus
		HAVING SUM(A.BalQty) > 0 )XX
		GROUP BY XX.ProductId
				,XX.ProductDesc
				,XX.[BatchNo]
				,XX.ExpiryDate 
				,XX.VVMId
				,XX.[VVM Stage] 
				,XX.WarehouseId
				,XX.WarehouseName
				,XX.SDP
				,XX.LLGId
				,XX.LLG
				,XX.DistrictId
				,XX.District
				,XX.ProvinceId
				,XX.Province
				,XX.ExpiryingIn36PlusMonths
				,XX.ExpiryingIn36Months
				,XX.ExpiryingIn24Months
				,XX.ExpiryingIn12Months
				,XX.ExpiryingIn9Months
				,XX.ExpiryingIn6Months
				,XX.ExpiryingIn3Months
				,XX.ExpiryingIn1Months
				,XX.ProvinceEng
				,XX.DistrictEng
				,XX.LLGEng
				,XX.SDPEng
				,XX.ReportExtractionBSDate
				,XX.SDPId
				,XX.ProductGroupId
				--newly added
				,XX.ProductCode
				,XX.DefaultUOM
				,XX.IsVaccine
				,XX.ProductGroup
				,XX.StockBalance
				,XX.ProgrammeCode
				,XX.ProgrammeName
				,XX.HealthFacilityType
				,XX.WarehouseType
				,XX.WarehouseTypeId
				--,XX.UnitCost
				--,XX.TotalValue
				,CASE WHEN XX.QcStatus = 1 THEN 'QC Pending' WHEN XX.QcStatus = 2 THEN 'QC Passed' WHEN XX.QcStatus = 3 THEN 'QC Failed' WHEN XX.QcStatus = 6 THEN 'Quarantine' ELSE '' END
	) X 
NEAREXPIRY;

        return str_replace(
            ['@TenantId_', '@CurrentDate_'],
            [(string) $tenantId, 'CAST(CAST(FLOOR(CAST(GETDATE() AS FLOAT)) AS DATETIME) AS DATE)'],
            $sql,
        );
    }
}
