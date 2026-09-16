<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Stock Detail Report (ERP FormId 6369), ported from reports.BinCardDetailWithRefDocNo.
 *
 * GENERATED FILE — do not hand-edit. Regenerate from the proc with the builder in the
 * scratchpad so the 2,400 lines of temp-table SQL stay byte-for-byte identical to the ERP's.
 *
 * Two deliberate departures from the proc:
 *
 *  1. The proc ends by calling reports.GetReportDetails to fetch the template's column
 *     list and then builds its SELECT dynamically. We select the dataset as-is and let
 *     the API shape the columns, so one query serves every template.
 *
 *  2. It pages with COUNT(*) OVER () + OFFSET/FETCH instead of returning the whole set.
 *
 * Warehouse and product scope are already pushed down inside the proc's temp tables (14
 * sites each), which is why those filters are fast. Province/district/LLG/SDP are applied
 * on the outer result exactly as the proc does — pushing them further down would change
 * which rows the grouping sees.
 */
class ErpStockDetailQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY [BatchQCStatus], CASE WHEN [DocTypeId] = 1063 THEN [CreatedDate] ELSE [Transaction Date] END, CASE WHEN [DocTypeId] = 1063 THEN 0 ELSE [Received Qty] END DESC, CASE WHEN [DocTypeId] = 1063 THEN 0 ELSE [Issued Qty] END ASC';

    /**
     * @return list<array<string, mixed>>
     */
    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        ?string $sqlWhere,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $productGroupIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        string $fromDate,
        string $toDate,
        int $periodId,
        int $page,
        int $perPage,
        ?int &$total = null,
    ): array {
        $offset = max(0, ($page - 1) * $perPage);

        // The ERP always sends '' rather than NULL: common.SplitData(NULL) yields a NULL
        // row, and IN (NULL) is UNKNOWN, which silently returns nothing.
        $declarations = implode("\n", [
            'DECLARE @TenantId AS INT = '.$tenantId,
            'DECLARE @OrgId AS SMALLINT = '.$orgId,
            'DECLARE @UserId AS BIGINT = '.$userId,
            'DECLARE @TemplateId AS BIGINT = 0',
            'DECLARE @FromDate AS DATETIME = '.self::quote($fromDate),
            'DECLARE @ToDate AS DATETIME = '.self::quote($toDate),
            'DECLARE @SqlString AS NVARCHAR(MAX) = '.self::quote((string) $sqlWhere),
            'DECLARE @ViewType AS TINYINT = 0',
            'DECLARE @DateFilterType AS TINYINT = 0',
            'DECLARE @PeriodId AS INT = '.$periodId,
            'DECLARE @ProductString AS NVARCHAR(MAX) = '.self::quote(self::intList($productIds)),
            'DECLARE @ProductGroupString AS NVARCHAR(MAX) = '.self::quote(self::intList($productGroupIds)),
            'DECLARE @WarehouseString AS NVARCHAR(MAX) = '.self::quote(self::intList($warehouseIds)),
            'DECLARE @ProvinceString AS NVARCHAR(MAX) = '.self::quote(self::intList($provinceIds)),
            'DECLARE @DistrictString AS NVARCHAR(MAX) = '.self::quote(self::intList($districtIds)),
            'DECLARE @LLGString AS NVARCHAR(MAX) = '.self::quote(self::intList($llgIds)),
            'DECLARE @SDPString AS NVARCHAR(MAX) = '.self::quote(self::intList($sdpIds)),
            'DECLARE @QuarterString AS NVARCHAR(MAX) = '.self::quote(''),
        ]);

        $scope = '';
        foreach ([
            'ProductId' => $productIds,
            'ProductGroupId' => $productGroupIds,
            'WarehouseId' => $warehouseIds,
            'ProvinceId' => $provinceIds,
            'DistrictId' => $districtIds,
            'LLGId' => $llgIds,
            'SDPId' => $sdpIds,
        ] as $column => $ids) {
            $list = self::intList($ids);
            if ($list !== '') {
                $scope .= "\n   AND X.[{$column}] IN ({$list})";
            }
        }

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = $perPage > 0 ? "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY" : '';

        $sql = $declarations
            ."\n\n".self::body()
            ."\n\nSELECT X.*{$totalColumn}\nFROM (\n".self::inner()."\n) X\nWHERE 1 = 1{$scope}\n"
            .self::ORDER_BY
            .$paging
            ."\n\n".self::drops();

        // Temp tables are scoped to the batch that made them, and PDO::prepare would run
        // each statement through sp_prepexec in its own scope, so this goes as one batch.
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

    /**
     * Only digits, commas and minus signs reach the SQL text, so a scope list cannot
     * carry anything injectable.
     */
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

    private static function drops(): string
    {
        return "DROP TABLE #TempStockOpeningBalance\nDROP TABLE #TempWarehouseIds\nDROP TABLE #TempProductIds\nDROP TABLE #TempListValue\nDROP TABLE #TempBF\nDROP TABLE #TempAgainst\nDROP TABLE #TempStockDetail\nDROP TABLE #TempProgramme\nDROP TABLE #TempRack\nDROP TABLE #TempSupportingDocuments\nDROP TABLE #TempDetailRemark\nDROP TABLE #TempSourceDocList";
    }

    private static function body(): string
    {
        return <<<'SQL'


	
	DECLARE @TimeOffset AS INT
	DECLARE @Sql AS NVARCHAR(MAX)= ''

	DECLARE @SqlFinal AS NVARCHAR(MAX) = ''
	DECLARE @SqlSelect AS NVARCHAR(MAX) = '*'
	DECLARE @SqlWhere AS NVARCHAR(MAX) = ''
	DECLARE @SqlOrderBy AS NVARCHAR(MAX) = ''
	DECLARE @JoinSql AS NVARCHAR(MAX) = ''

	DECLARE @ParaDef AS NVARCHAR(MAX)

	SELECT @TimeOffset= A.[TimeOffset]
	FROM [admin].[User] A WITH (NOLOCK)
	WHERE A.[TenantId]=@TenantId
		AND A.[UserId]=@UserId
	
	DECLARE @OrgString AS NVARCHAR(MAX)
	DECLARE @LevelId  SMALLINT

	IF (@SDPString = '')
	BEGIN
		IF (@LLGString = '')
		BEGIN
			IF (@DistrictString = '')
			BEGIN
				IF (@ProvinceString = '')
				BEGIN
					SET @OrgString = ''
					SET @LevelId = 0
				END
				ELSE
				BEGIN
					SET @OrgString = @ProvinceString
					SET @LevelId = 4
				END
			END
			ELSE
			BEGIN
				SET @OrgString = @DistrictString
				SET @LevelId = 5
			END
		END
		ELSE
		BEGIN
			SET @OrgString = @LLGString
			SET @LevelId = 6
		END
	END
	ELSE
	BEGIN
		SET @OrgString = @SDPString
		SET @LevelId = 7
	END

		SELECT *
	INTO #TempWarehouseIds
	FROM
	(	
		SELECT Id,CAST ([Data] AS BIGINT) 'WarehouseId'
	FROM [common].[SplitData] (@WarehouseString, ',')
	) X

	SELECT *
	INTO #TempProductIds
	FROM
	(	
		SELECT Id,CAST ([Data] AS BIGINT)  'ProductId'
	FROM [common].[SplitData] (@ProductString, ',')
	) X
	
	SELECT *
	INTO #TempListValue
	FROM
	(	
		SELECT 0 AS 'TenantId',0 AS 'OrgId', 0 AS 'ListId', 0 AS 'ListValueId','' AS 'ListValue'
		UNION ALL
		SELECT A.TenantId, A.OrgId, A.ListId, A.ListValueId, A.ListValue
		FROM [system].[ListValue] A WITH (NOLOCK)
		WHERE A.TenantId = @TenantId
		AND A.OrgId = @OrgId 
	) X
	CREATE UNIQUE CLUSTERED INDEX idx_uc_listvalueId      
	ON #TempListValue(TenantId, OrgId, ListId, ListValueId)



		
	--SELECT *
	--INTO #TempWarehouse
	--FROM
	--(	
	--	SELECT   0 AS 'TenantId', 0 AS 'WarehouseId', '' AS 'WarehouseCode', '' AS 'WarehouseName',0 AS 'BusinessUnitId',0 AS 'WarehouseType'
	--	UNION ALL
	--	SELECT A.TenantId, A.[WarehouseId], A.[WarehouseCode], A.[WarehouseName],A.BusinessUnitId,A.[WarehouseType]
	--	FROM [inventory].[Warehouse] A WITH (NOLOCK)
	--	WHERE A.TenantId = @TenantId
	--		AND A.[IsQuarantine] = 0
	--) X
	--CREATE UNIQUE CLUSTERED INDEX idx_uc_warehouseid            
	--ON #TempWarehouse(TenantId,WarehouseId)

	SELECT *
	INTO #TempRack
	FROM
	(	
		SELECT  0 AS 'TenantId', 0 AS 'RackId', 0 AS 'WarehouseId', 'Free Area' AS 'RackCode'
		UNION ALL
		SELECT A.TenantId, A.RackId, A.WarehouseId,A.RackCode
		FROM [inventory].[Rack] A WITH (NOLOCK)
		WHERE A.TenantId = @TenantId
	) X
	CREATE NONCLUSTERED INDEX idx_uc_rackid           
	ON #TempRack(TenantId,RackId)

	SELECT *
	INTO #TempAgainst
	FROM
	(	
		SELECT 0 AS 'AgainstId', '' AS 'AgainstCode','' AS 'AgainstName',0 AS 'OwnerId', 0 AS 'Type',0 AS 'TenantId', 0 AS 'HealthFacilityId', 'N/A' AS 'AgHealthFacilityType'
		UNION ALL
		SELECT A.[VendorId] AS 'AgainstId' ,A.[VendorCode] AS 'AgainstCode',A.[VendorName] AS 'AgainstName',0 AS 'OwnerId', 1008 AS 'Type',A.TenantId , 0 AS 'HealthFacilityId', 'N/A' AS 'AgHealthFacilityType'
		FROM [purchase].[Vendor] A WITH (NOLOCK)
		WHERE A.[TenantId] = @TenantId
			AND A.[DocStatus] = 3
		 
		UNION ALL
		SELECT A.[EmpId] AS 'AgainstId', A.[EmpCode] AS 'AgainstCode',A.[FullName] AS 'AgainstName',0 AS 'OwnerId', 1002 AS 'Type' ,A.TenantId  AS 'TenantId', 0 AS 'HealthFacilityId', 'N/A' AS 'AgHealthFacilityType'
		FROM [org].[Employee] A WITH (NOLOCK)
		WHERE A.[TenantId] = @TenantId
			AND A.[DocStatus] = 3

		UNION ALL
		SELECT A.[WarehouseId] AS 'AgainstId', A.[WarehouseCode] AS 'AgainstCode',A.[WarehouseName] AS 'AgainstName',0 AS 'OwnerId', 1030 AS 'Type',A.TenantId  AS 'TenantId', B.HealthFacilityId AS 'HealthFacilityId', HF.ListValue AS 'AgHealthFacilityType'
		FROM [inventory].[Warehouse] A WITH (NOLOCK)
		INNER JOIN [org].[OrganizationHierarchy] B WITH (NOLOCK)
			ON A.[TenantId] = @TenantId
			AND A.[DocStatus] = 3
			AND B.[TenantId] = A.[TenantId]
			AND B.[OrgId] = A.[BusinessUnitId]
		INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
			ON A.TenantId = HF.TenantId
				AND A.OrgId = HF.OrgId
				AND B.HealthFacilityId = HF.ListValueId 
				AND HF.ListId = 117

		UNION ALL
		SELECT A.[ListValueId] AS 'AgainstId', A.[ListValue] AS 'AgainstCode', A.[ListValue] AS 'AgainstName', 0 AS 'OwnerId', 1026 AS 'Type',A.TenantId  AS 'TenantId', 0 AS 'HealthFacilityId', 'N/A' AS 'AgHealthFacilityType'
		FROM [system].[ListValue] A WITH (NOLOCK) 
		WHERE A.[TenantId] = @TenantId
			AND A.OrgId =0
			AND A.ListId = 30
			AND A.ListValueId  <> 0

		UNION ALL
		SELECT A.[ReportingEntityId] AS 'AgainstId', A.[ReportingEntityCode] + '[' + A.[ReportingEntityName] + ']'  AS 'AgainstCode', A.[ReportingEntityName] AS 'AgainstName', 0 AS 'OwnerId', 1271 AS 'Type',A.TenantId  AS 'TenantId', 0 AS 'HealthFacilityId', 'N/A' AS 'AgHealthFacilityType'
		FROM [inventory].[ReportingEntity] A WITH (NOLOCK) 
		WHERE A.[TenantId] = @TenantId
			AND A.[DocStatus] = 3
		
	) X
	CREATE NONCLUSTERED INDEX idx_uc_againstid            
	ON #TempAgainst(AgainstId,TenantId)

	--SELECT *
	--INTO #TempUser
	--FROM
	--(	
	--	SELECT  0 AS 'UserId', '' AS 'DisplayName', '' AS 'FullName' , NULL AS 'Signature'
	--	UNION ALL
	--	SELECT A.UserId,B.DisplayName,A.FullName,A.[Signature]
	--	FROM [admin].[User]  A WITH (NOLOCK)	
	--	INNER JOIN [admin].[UserProfile] B WITH (NOLOCK)
	--		ON A.TenantId = @TenantId 
	--			AND A.TenantId = B.TenantId
	--			AND A.UserId = B.UserId
	--			AND B.CurrentProfile = 1
	--) X
	--CREATE UNIQUE CLUSTERED INDEX idx_uc_userid          
	--ON #TempUser(UserId) 

	SELECT *
	INTO #TempProgramme
	FROM
		(
		SELECT 0 AS 'ProgrammeId' , '' AS 'Programme', '' AS 'ProgrammeDesc', '' AS 'ProgrammeCode'
		UNION ALL
		SELECT DonorId AS 'ProgrammeId', [DonorCode] + ' [' + [Description] +']' AS 'Programme', [Description] AS 'ProgrammeDesc', DonorCode AS 'ProgrammeCode'
		FROM [purchase].[Donor] WITH (NOLOCK)
		WHERE TenantId  = @TenantId
			--AND DocType = 1280
	)A
	CREATE NONCLUSTERED INDEX idx_nc_programmeId         
	ON #TempProgramme(ProgrammeId) 

	SELECT *
	INTO #TempSupportingDocuments
	FROM
	(
		SELECT   0 AS 'DocId',0 as 'ActionId','' AS 'TranNo' , 0 AS 'LineId'
		UNION ALL
		SELECT  A.DocId, A.ActionId , A.TranNo, A.LineId
		FROM [common].[SupportingDocuments] A WITH(NOLOCK)
		WHERE A.TenantId = @TenantId
		GROUP BY  A.DocId, A.ActionId , A.TranNo, A.LineId
 
	) X

	SELECT *
	INTO #TempDetailRemark
	FROM
		(
		SELECT 0 AS 'DocId' , 0 AS 'LineId', '' AS 'Remark','' AS 'TranStatus' ,'1753-01-01 00:00:00.000' AS 'NTPReleasedDate',0 AS 'NTPDays','1753-01-01 00:00:00.000' AS 'NTPCompleteDate',0 AS 'PackingUnitId','' AS 'PackingUnit',0 AS 'TranDetailPackingQty',0 AS 'PackQty',0 AS 'TranDetailLength',0 AS 'TranDetailWidth',0 AS 'TranDetailHeight',0 AS 'VolumeLevel',0 AS 'TranDetailGrossWeight',0 AS 'TranDetailNetWeight'
		UNION ALL
		SELECT A.DocId, A.LineId, A.Remark, A.[Status] AS 'TranStatus',A.[NTPReleasedDate],A.[NTPDays],A.[NTPCompleteDate],A.[PackingUnitId],PU.ListValue AS 'PackingUnit',A.[PackingQty] AS 'TranDetailPackingQty',A.[PackQty],A.[Length] AS 'TranDetailLength',A.[Width] AS 'TranDetailWidth',A.[Height] AS 'TranDetailHeight',A.[VolumeLevel],A.[GrossWeight] AS 'TranDetailGrossWeight',A.[NetWeight] AS 'TranDetailNetWeight'
		FROM [common].[TransactionDetail] A WITH (NOLOCK)
		LEFT JOIN [system].[ListValue] PU WITH (NOLOCK)
			ON PU.[TenantId] = A.[TenantId]
				AND PU.[OrgId] = @OrgId
				AND PU.[ListId] = 88
				AND PU.[ListValueId] = A.[PackingUnitId]
		WHERE A.TenantId  = @TenantId
			AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
			AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)

		UNION ALL

		SELECT A.AdjustmentId AS 'DocId', A.LineId, A.Remark, '' AS 'TranStatus' ,'1753-01-01 00:00:00.000' AS 'NTPReleasedDate',0 AS 'NTPDays','1753-01-01 00:00:00.000' AS 'NTPCompleteDate',0 AS 'PackingUnitId','' AS 'PackingUnit',0 AS 'TranDetailPackingQty',0 AS 'PackQty',0 AS 'TranDetailLength',0 AS 'TranDetailWidth',0 AS 'TranDetailHeight',0 AS 'VolumeLevel',0 AS 'TranDetailGrossWeight',0 AS 'TranDetailNetWeight'
		FROM [inventory].[StockAdjustmentDetail] A WITH (NOLOCK)
		WHERE A.TenantId  = @TenantId
			AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
			AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)

		UNION ALL

		SELECT A.QuarantineId AS 'DocId', A.LineId, A.[Description] AS 'Remark','' AS 'TranStatus' ,'1753-01-01 00:00:00.000' AS 'NTPReleasedDate',0 AS 'NTPDays','1753-01-01 00:00:00.000' AS 'NTPCompleteDate',0 AS 'PackingUnitId','' AS 'PackingUnit',0 AS 'TranDetailPackingQty',0 AS 'PackQty',0 AS 'TranDetailLength',0 AS 'TranDetailWidth',0 AS 'TranDetailHeight',0 AS 'VolumeLevel',0 AS 'TranDetailGrossWeight',0 AS 'TranDetailNetWeight'
		FROM [inventory].[QuarantineDetail] A WITH (NOLOCK)
		WHERE A.TenantId  = @TenantId
			AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
			AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)

		UNION ALL

		SELECT A.StockTakeId AS 'DocId', A.LineId, '' AS 'Remark','' AS 'TranStatus' ,'1753-01-01 00:00:00.000' AS 'NTPReleasedDate',0 AS 'NTPDays','1753-01-01 00:00:00.000' AS 'NTPCompleteDate',0 AS 'PackingUnitId','' AS 'PackingUnit',0 AS 'TranDetailPackingQty',0 AS 'PackQty',0 AS 'TranDetailLength',0 AS 'TranDetailWidth',0 AS 'TranDetailHeight',0 AS 'VolumeLevel',0 AS 'TranDetailGrossWeight',0 AS 'TranDetailNetWeight'
		FROM [inventory].[StockTakeDetail] A WITH (NOLOCK)
		WHERE A.TenantId  = @TenantId
	)A
	CREATE NONCLUSTERED INDEX idx_nc_dRemarkId        
	ON #TempDetailRemark(DocId) 


	SELECT X.[SeqId], X.[ProductId],X.DocId,X.DocNo,X.[ReferenceDoc],X.RefLineId
	INTO #TempSourceDocList
	FROM (
		
		SELECT SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END 'DocId', CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END 'DocNo', SRD.[ReferenceDoc],SRD.RefLineId
		FROM [inventory].[StockRefNoDetails] SRD WITH (NOLOCK)
		WHERE SRD.[TenantId] = @TenantId
			
		GROUP BY SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0))  THEN SRD.[RefDocId] ELSE SRD.[DocId] END, CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0))THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END, SRD.[ReferenceDoc],SRD.RefLineId

		UNION ALL

		SELECT SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END 'DocId', CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END 'DocNo', SRD.[ReferenceDoc],SRD.RefLineId
		FROM [inventory].[StockRefNoDetailsHistory] SRD WITH (NOLOCK)
		WHERE SRD.[TenantId] = @TenantId
			
		GROUP BY SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END, CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END, SRD.[ReferenceDoc],SRD.RefLineId	

	)X
	GROUP BY X.[SeqId], X.[ProductId],X.DocId,X.DocNo,X.[ReferenceDoc],X.RefLineId

	SELECT   X.[TenantId]
			,X.ProductId
			,X.[WarehouseId]
			,X.PeriodId
			,SUM(X.[Received Qty]) AS 'Received Qty'
			,SUM(X.[Issued Qty]) AS 'Issued Qty'
			,SUM(X.Qty) AS 'Qty'
			,SUM(X.[Stock Value]) AS 'Stock Value'
			,X.[LLG]			
			,X.[Province]			
			,X.[District]
			,X.[SDP]
			,X.PostOrgId
			,X.PostDate
			,X.OrgId
			,MIN(X.StartDate) 'StartDate'
			,MAX(X.EndDate) 'EndDate'
			,X.UOMId
		    ,X.UOM
			,X.[LLGId]			
			,X.[ProvinceId]			
			,X.[DistrictId]
			,X.[SDPId]
			,X.Province_NP
			,X.District_NP
			,X.LLG_NP
			,X.SDP_NP
			,CONVERT(NVARCHAR(100),ISNULL(DATEPART(year,DATEADD(MINUTE,@TimeOffset,MAX(X.StartDate))),0)) +'/' + CONVERT(NVARCHAR(100),ISNULL(DATEPART(year,DATEADD(MINUTE,@TimeOffset,MAX(X.EndDate))),0)) AS 'FiscalYear'
			,X.[BatchNo]
			,X.[LotNo]
			,X.ExpiryDate
			,X.[RackId]
			,X.[ProgrammeId]
			,X.[DonorId]
			,X.IsVaccine
			,X.VaccineDose
			,X.QcStatus
			,X.PTRNo
			,X.BLNo
			,X.RISNo
			,X.RSDNo
			,X.GPNo
			,X.PLNo
			,X.NODNo
			,X.RFINo
			,X.SourceDocRefDocNo_1
			,X.SourceDocRefDocNo_2
	INTO #TempStockOpeningBalance
	FROM
	(
		SELECT  A.TenantId
			,A.ProductId
			,A.[WarehouseId]
			,0 'PeriodId'
			,SUM(A.Qty) AS 'Received Qty'
			,0 AS 'Issued Qty'
			,SUM(A.Qty) AS 'Qty'
			,SUM(A.Qty * A.UnitCost) AS 'Stock Value'
			,OH.LLGId AS 'LLGId'
			,OH.ProvinceId AS 'ProvinceId'
			,OH.DistrictId AS 'DistrictId'
			,OH.SDPId AS 'SDPId'
			,OH.LLGEng AS 'LLG'
			,OH.ProvinceEng AS 'Province'
			,OH.DistrictEng AS 'District'
			,OH.SDPEng AS 'SDP'
			,OH.LLGNpl AS 'LLG_NP'
			,OH.ProvinceNpl AS 'Province_NP'
			,OH.DistrictNpl AS 'District_NP'
			,OH.SDPNpl AS 'SDP_NP'
			,D.BusinessUnitId 'PostOrgId'
			,ISNULL(@FromDate,'1753-01-01') AS 'PostDate'
			--,ISNULL(MM.StartDate,'1753-01-01') AS 'PostDate'
			,A.OrgId
			,ISNULL(MIN(MM.StartDate),MIN(M.[StartDate])) AS 'StartDate'
			,ISNULL(MAX(MM.EndDate),MAX(M.[EndDate])) AS 'EndDate'
			,B.UOMId
			,J.ListValue AS 'UOM'
			,A.[BatchNo]
			,A.[LotNo]
			,A.ExpiryDate
			,A.[RackId]
			,A.[ProgrammeId]
			,ISNULL(TH.DonorId, 0) AS 'DonorId'
			,B.IsVaccine AS 'IsVaccine'
			,B.VaccineDose AS 'VaccineDose'
			,A.QcStatus AS 'QcStatus'
			,WTYPE.ListValue AS 'WarehouseType'
			,D.WarehouseType AS 'WarehouseTypeId'
			,SP.TranNo AS 'PTRNo'
			,SQ.TranNo AS 'BLNo'
			,SR.TranNo AS 'RISNo'
			,ST.TranNo AS 'RSDNo'
			,GP.TranNo AS 'GPNo'
			,PL.TranNo AS 'PLNo'
			,NOD.TranNo AS 'NODNo'
			,RFI.TranNo AS 'RFINo'
			,ISNULL(REF.DocNo,'N/A') AS 'SourceDocRefDocNo_1'
			,ISNULL(REF.ReferenceDoc,'N/A') AS 'SourceDocRefDocNo_2'
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
		INNER JOIN [inventory].[Product] B WITH (NOLOCK)
			ON  A.TenantId = @TenantId
			AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
			AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
			-- AND A.PeriodId =CASE WHEN (@PeriodId = 0) THEN A.PeriodId ELSE @PeriodId END
			AND B.TenantId = A.TenantId
			AND B.ProductId = A.ProductId 
			AND B.AllowInventory = 1
			AND A.Qty > 0
		--AND CAST(A.PostDate AS DATE) >  '1753-01-01'
			AND A.PostDate < @FromDate
			AND B.IsSerial = 0
			AND A.WarehouseId <> 0
			AND A.DocType NOT IN ( 1266,1269) --Online Data
		INNER JOIN [system].[Module] C WITH (NOLOCK)
			ON C.TenantId = A.TenantId
			AND C.FormId = A.DocType
		INNER JOIN [inventory].[Warehouse] D WITH (NOLOCK)
			ON A.TenantId=D.TenantId
			AND A.[WarehouseId] = D.[WarehouseId]
			AND WarehouseCode <> ''
		INNER JOIN [org].[OrganizationHierarchy] OH WITH (NOLOCK)
			ON D.TenantId = OH.TenantId
			AND D.BusinessUnitId = OH.OrgId
		INNER JOIN [system].[ListValue] J WITH (NOLOCK)
			ON A.TenantId = J.TenantId
			AND B.OrgId = J.OrgId
			AND B.UOMId = J.ListValueId 
			AND J.ListId = 88
		LEFT JOIN #TempSourceDocList REF WITH (NOLOCK) 
			ON  A.SeqId = REF.SeqId 
		LEFT JOIN [common].[TransactionHeader] TH WITH (NOLOCK)
			ON  A.TenantId = TH.TenantId 
			AND A.OrgId = TH.OrgId
			--AND TH.DocType IN (1045)
			AND A.DocId = TH.DocId
		LEFT JOIN [admin].[FinancialPeriod] M  WITH(NOLOCK)
			ON A.TenantId = M.TenantId
			AND A.OrgId = M.OrgId
			AND A.PeriodId = M.PeriodId
		LEFT JOIN [admin].[FinancialPeriod] MM  WITH(NOLOCK)
			ON MM.TenantId = M.TenantId
			AND MM.OrgId = M.OrgId
			AND CAST(MM.StartDate AS DATE) = CAST(M.EndDate AS DATE)  
		LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
			ON A.TenantId = WTYPE.TenantId
			AND A.[OrgId] = WTYPE.[OrgId]
			AND D.WarehouseType = WTYPE.ListValueId
			AND WTYPE.ListId = 144
		LEFT JOIN #TempSupportingDocuments SP
			ON SP.DocId = A.DocId
			AND SP.ActionId = 1
			AND SP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SR
			ON SR.DocId = A.DocId
			AND SR.ActionId = 2
			AND SR.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SQ
			ON SQ.DocId = A.DocId
			AND SQ.ActionId = 3
			AND SQ.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments GP
			ON GP.DocId = A.DocId
			AND GP.ActionId = 4
			AND GP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments PL
			ON PL.DocId = A.DocId
			AND PL.ActionId = 5
			AND PL.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments ST
			ON ST.DocId = A.DocId
			AND ST.ActionId = 6
			AND ST.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments NOD
			ON NOD.DocId = A.DocId
			AND NOD.ActionId = 7
			AND NOD.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments RFI
			ON RFI.DocId = A.DocId
			AND RFI.ActionId = 8
			AND RFI.LineId = A.LineId
		GROUP BY A.ProductId
			,A.[WarehouseId]
			,D.BusinessUnitId
			,A.[TenantId]
			,A.[OrgId]
			,B.UOMId
		    ,J.ListValue
			,OH.LLGId
			,OH.ProvinceId
			,OH.DistrictId
			,OH.SDPId
			,OH.LLGEng
			,OH.ProvinceEng 
			,OH.DistrictEng
			,OH.SDPEng
			,OH.LLGNpl
			,OH.ProvinceNpl
			,OH.DistrictNpl
			,OH.SDPNpl
			,A.[BatchNo]
			,A.[LotNo]
			,A.ExpiryDate
			,A.[RackId]
			,A.[ProgrammeId]
			,ISNULL(TH.DonorId, 0)
			,B.IsVaccine 
			,B.VaccineDose
			,A.QcStatus
			,WTYPE.ListValue
			,D.WarehouseType
			,SP.TranNo
			,SQ.TranNo
			,SR.TranNo
			,ST.TranNo
			,GP.TranNo
			,PL.TranNo
			,NOD.TranNo
			,RFI.TranNo
			,ISNULL(REF.DocNo,'N/A') 
			,ISNULL(REF.ReferenceDoc,'N/A') 

		UNION ALL
	
		SELECT  A.TenantId
			,A.ProductId
			,A.[WarehouseId]
			,0 'PeriodId'
			,0 AS 'Received Qty'
			,SUM(A.Qty) * -1 AS 'Issued Qty'
			,SUM(A.Qty) AS 'Qty'
			,ABS(SUM(A.Qty * A.UnitCost)) AS 'Stock Value'
			,OH.LLGId AS 'LLGId'
			,OH.ProvinceId AS 'ProvinceId'
			,OH.DistrictId AS 'DistrictId'
			,OH.SDPId AS 'SDPId'
			,OH.LLGEng AS 'LLG'
			,OH.ProvinceEng AS 'Province'
			,OH.DistrictEng AS 'District'
			,OH.SDPEng AS 'SDP'
			,OH.LLGNpl AS 'LLG_NP'
			,OH.ProvinceNpl AS 'Province_NP'
			,OH.DistrictNpl AS 'District_NP'
			,OH.SDPNpl AS 'SDP_NP'
			,D.BusinessUnitId 'PostOrgId'
			,ISNULL(@FromDate,'1753-01-01') AS 'PostDate'
			--,ISNULL(MM.StartDate,'1753-01-01') AS 'PostDate'
			,A.OrgId
			,ISNULL(MIN(MM.StartDate),MIN(M.[StartDate])) AS 'StartDate'
			,ISNULL(MAX(MM.EndDate),MAX(M.[EndDate])) AS 'EndDate'
			,B.UOMId
			,J.ListValue AS 'UOM'
			,A.[BatchNo]
			,A.[LotNo]
			,A.ExpiryDate
			,A.[RackId]
			,A.[ProgrammeId]
			,ISNULL(TH.DonorId, 0) AS 'DonorId'
			,B.IsVaccine AS 'IsVaccine'
			,B.VaccineDose AS 'VaccineDose'
			,A.QcStatus AS 'QcStatus'
			,WTYPE.ListValue AS 'WarehouseType'
			,D.WarehouseType AS 'WarehouseTypeId'
			,SP.TranNo AS 'PTRNo'
			,SQ.TranNo AS 'BLNo'
			,SR.TranNo AS 'RISNo'
			,ST.TranNo AS 'RSDNo'
			,GP.TranNo AS 'GPNo'
			,PL.TranNo AS 'PLNo'
			,NOD.TranNo AS 'NODNo'
			,RFI.TranNo AS 'RFINo'
			,ISNULL(REF.DocNo,'N/A') AS 'SourceDocRefDocNo_1'
			,ISNULL(REF.ReferenceDoc,'N/A') AS 'SourceDocRefDocNo_2'
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
		INNER JOIN [inventory].[Product] B WITH (NOLOCK)
			ON  A.TenantId = @TenantId
			AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
			AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
		--	AND A.PeriodId =CASE WHEN (@PeriodId = 0) THEN A.PeriodId ELSE @PeriodId END  
			AND A.TenantId =@TenantId
			AND B.TenantId = A.TenantId
			AND B.ProductId = A.ProductId 
			AND B.AllowInventory = 1
			AND A.Qty < 0
			AND A.PostDate > '1753-01-01'
			AND A.PostDate < @FromDate
			AND B.IsSerial = 0
			AND A.WarehouseId <> 0
			AND A.DocType NOT IN ( 1266,1269) --Online Data
		INNER JOIN [system].[Module] C WITH (NOLOCK)
			ON C.TenantId = A.TenantId
			AND C.FormId = A.DocType
		INNER JOIN [inventory].[Warehouse] D WITH (NOLOCK)
			ON  A.TenantId=D.TenantId
			AND A.[WarehouseId] = D.[WarehouseId]
			AND WarehouseCode <> ''
		INNER JOIN [org].[OrganizationHierarchy] OH WITH (NOLOCK)
			ON D.TenantId = OH.TenantId
			AND D.BusinessUnitId = OH.OrgId
		INNER JOIN [system].[ListValue] J WITH (NOLOCK)
			ON A.TenantId = J.TenantId
			AND B.OrgId = J.OrgId
			AND B.UOMId = J.ListValueId 
			AND J.ListId = 88
		LEFT JOIN #TempSourceDocList REF WITH (NOLOCK) 
			ON  A.RefId = REF.SeqId 
		LEFT JOIN [common].[TransactionHeader] TH WITH (NOLOCK)
			ON  A.TenantId = TH.TenantId 
			AND A.OrgId = TH.OrgId
			--AND TH.DocType IN (1045)
			AND A.DocId = TH.DocId
		LEFT JOIN [admin].[FinancialPeriod] M WITH(NOLOCK) -- n financial period
			ON A.TenantId = M.TenantId
			AND A.OrgId = M.OrgId
			AND A.PeriodId = M.PeriodId
		LEFT JOIN [admin].[FinancialPeriod] MM WITH(NOLOCK) -- n + 1 financial period
			ON MM.TenantId = M.TenantId
			AND MM.OrgId = M.OrgId
			AND CAST(MM.StartDate AS DATE) = CAST(M.EndDate AS DATE)
		LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
			ON A.TenantId = WTYPE.TenantId
			AND A.[OrgId] = WTYPE.[OrgId]
			AND D.WarehouseType = WTYPE.ListValueId
			AND WTYPE.ListId = 144
		LEFT JOIN #TempSupportingDocuments SP
			ON SP.DocId = A.DocId
			AND SP.ActionId = 1
			AND SP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SR
			ON SR.DocId = A.DocId
			AND SR.ActionId = 2
			AND SR.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SQ
			ON SQ.DocId = A.DocId
			AND SQ.ActionId = 3
			AND SQ.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments GP
			ON GP.DocId = A.DocId
			AND GP.ActionId = 4
			AND GP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments PL
			ON PL.DocId = A.DocId
			AND PL.ActionId = 5
			AND PL.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments ST
			ON ST.DocId = A.DocId
			AND ST.ActionId = 6
			AND ST.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments NOD
			ON NOD.DocId = A.DocId
			AND NOD.ActionId = 7
			AND NOD.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments RFI
			ON RFI.DocId = A.DocId
			AND RFI.ActionId = 8
			AND RFI.LineId = A.LineId
		GROUP BY A.ProductId
			,A.[WarehouseId]
			,D.BusinessUnitId
			,A.[TenantId]
			,A.[OrgId]
			,B.UOMId
		    ,J.ListValue
			,OH.LLGId
			,OH.ProvinceId
			,OH.DistrictId
			,OH.SDPId
			,OH.LLGEng
			,OH.ProvinceEng 
			,OH.DistrictEng
			,OH.SDPEng
			,OH.LLGNpl
			,OH.ProvinceNpl
			,OH.DistrictNpl
			,OH.SDPNpl
			,A.[BatchNo]
			,A.[LotNo]
			,A.ExpiryDate
			,A.[RackId]
			,A.[ProgrammeId]
			,ISNULL(TH.DonorId, 0)
			,B.IsVaccine
			,B.VaccineDose 
			,A.QcStatus
			,WTYPE.ListValue
			,D.WarehouseType
			,SP.TranNo
			,SQ.TranNo
			,SR.TranNo
			,ST.TranNo
			,GP.TranNo
			,PL.TranNo
			,NOD.TranNo
			,RFI.TranNo
			,ISNULL(REF.DocNo,'N/A') 
			,ISNULL(REF.ReferenceDoc,'N/A') 
	
	) X
	GROUP BY X.TenantId
	    ,X.ProductId
		,X.[WarehouseId]
		,X.PeriodId
		,X.[LLG]			
		,X.[Province]			
		,X.[District]
		,X.[SDP]
		,X.PostOrgId
		,X.[PostDate]
		,X.OrgId
		,X.[LLGId]			
		,X.[ProvinceId]			
		,X.[DistrictId]
		,X.[SDPId]
		,X.UOMId
		,X.UOM
		,X.Province_NP
		,X.District_NP
		,X.LLG_NP
		,X.SDP_NP
		,X.[BatchNo]
		,X.[LotNo]
		,X.ExpiryDate
		,X.[RackId]
		,X.[ProgrammeId]
		,X.[DonorId]
		,X.IsVaccine
		,X.VaccineDose 
		,X.QcStatus
		,X.WarehouseType
		,X.WarehouseTypeId
		,X.PTRNo
		,X.BLNo
		,X.RISNo
		,X.RSDNo
		,X.GPNo
		,X.PLNo
		,X.NODNo
		,X.RFINo
		,X.SourceDocRefDocNo_1
		,X.SourceDocRefDocNo_2


	SELECT 0 AS 'DocId'
		,0 AS 'DocTypeId'
		,'B/F' AS 'Transaction Type'
		,'B/F' AS 'Transaction No'
		,A.PeriodId AS 'PeriodId'
		,A.[PostOrgId] AS 'PostOrgId'
		,G.OrgCode AS 'PostOrgCode'
		,G.OrgName AS 'PostOrgName'
		,CONVERT(DATETIME, @FromDate) AS 'DocDate'
		,CONVERT(DATETIME, @FromDate) AS 'Post Date'
		,A.ProductId
		,B.ProductCode AS 'Product Code'
		,B.ProductDesc AS 'Product Description'
		,B.ProductGroupId
		,H.ListValue AS 'ProductGroup'
		,A.[WarehouseId]
		,D.[WarehouseCode]
		,D.[WarehouseName]
		,B.UOMId
		,J.ListValue AS 'UOM'
		,B.ReportingUOMId
		,K.ListValue AS 'ReportingUOM'
		,B.ConvertionRate
		,ISNULL(A.[BatchNo],'N/A') AS 'BatchNo'
		,ISNULL(A.[LotNo],'N/A') AS 'LotNo'
		,SUM(A.[Received Qty]) AS 'Received Qty'
		,SUM(A.[Issued Qty]) AS 'Issued Qty'
		,0 AS 'Balance Qty'
		,0 AS 'UnitCost'
		,SUM(A.[Stock Value]) AS 'Stock Value'
		,ISNULL(A.ExpiryDate, '1753-01-01') AS 'Expiry Date'
		,0 AS 'SeqId'
		,B.ManufactureProductCode
		,N'Brought Forward' AS 'Against Name'
		,'N/A' AS 'FiscalYear'
		,'1753-01-01' AS 'StartDate'
		,'1753-01-01' AS 'EndDate'
		,0 AS 'DisposeQty'
		,0 AS 'AdjustmentQty'
		,A.ProvinceId AS 'ProvinceId'
		,A.[Province]
		,A.DistrictId AS 'DistrictId'
		,A.[District]
		,A.LLGId AS 'LLGId'
		,A.[LLG]
		,A.SDPId AS 'SDPId'
		,A.[SDP]
		,'N/A' AS 'NPDate'
		,CONVERT(DATETIME, @FromDate) AS 'CreatedDate'
		,CONVERT(DATETIME, @FromDate) AS 'PostedDate'
		,A.TenantId
		,A.OrgId
		,SUM(A.Qty) AS 'Qty'
		,A.[RackId]
		,HF.ListValue AS 'HealthFacilityType'
		,S.SbuCategoryId
		,S.SbuCategory
		,A.[ProgrammeId]
		,A.[DonorId]
		,'' AS 'Remark'
		,'' AS 'BaseDocType'
		,'' AS 'ProcessId'
		,'' AS 'TranStatus'
		,ISNULL(B.IsVaccine,0) AS 'IsVaccine'
		,ISNULL(B.VaccineDose,0) AS 'VaccineDose'
		,A.QcStatus AS 'QcStatus'
		,WTYPE.ListValue AS 'WarehouseType'
		,D.WarehouseType AS 'WarehouseTypeId'
		,A.PTRNo
		,A.BLNo
		,A.RISNo
		,A.RSDNo
		,A.GPNo
		,A.PLNo
		,A.NODNo
		,A.RFINo
		,A.SourceDocRefDocNo_1
		,A.SourceDocRefDocNo_2
	INTO #TempBF
	FROM #TempStockOpeningBalance A
	INNER JOIN [inventory].[Product] B WITH (NOLOCK)
		ON A.TenantId = @TenantId
			AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
			AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
			--AND A.OrgId = @OrgId
			AND B.TenantId = @TenantId
			--AND B.OrgId = @OrgId
			AND B.ProductId = A.ProductId 
			AND B.AllowInventory = 1
	INNER JOIN inventory.Warehouse D WITH (NOLOCK)
		ON A.[WarehouseId] = D.[WarehouseId]
		AND D.IsQuarantine = 0
	INNER JOIN #TempListValue H
		ON B.ProductGroupId = H.ListValueId
			AND H.ListId = 27
	INNER JOIN #TempListValue J
		ON B.UOMId = J.ListValueId 
			AND J.ListId = 88
	INNER JOIN #TempListValue K
		ON B.ReportingUOMId = K.ListValueId 
			AND K.ListId = 88
	--INNER JOIN [system].[UOM] AB
	--	ON B.TenantId = AB.TenantId
	--	AND B.LengthUom = AB.UnitId 
	INNER JOIN [org].[Organization] G WITH (NOLOCK)
		ON B.TenantId = G.TenantId
		AND A.PostOrgId = G.OrgId
	INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
		ON A.TenantId = HF.TenantId
			AND A.OrgId = HF.OrgId
			AND G.HealthFacilityId = HF.ListValueId 
			AND HF.ListId = 117
	LEFT JOIN [inventory].[ProductSbuStockLevel] S WITH (NOLOCK)
		ON A.TenantId = S.TenantId
			AND A.ProductId = S.ProductId
			AND G.HealthFacilityId = S.SbuCategoryId
	LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
		ON A.TenantId = WTYPE.TenantId
		AND A.[OrgId] = WTYPE.[OrgId]
		AND D.WarehouseType = WTYPE.ListValueId
		AND WTYPE.ListId = 144
	GROUP BY A.PeriodId 
		,A.[PostOrgId] 
		,G.OrgCode 
		,G.OrgName 
		,A.ProductId
		,B.ProductCode 
		,B.ProductDesc 
		,B.ProductGroupId
		,H.ListValue 
		,A.[WarehouseId]
		,D.[WarehouseCode]
		,D.[WarehouseName]
		,B.UOMId
		,J.ListValue 
		,B.ReportingUOMId
		,K.ListValue 
		,B.ConvertionRate
		,ISNULL(A.[BatchNo],'N/A')
		,ISNULL(A.[LotNo],'N/A')
		--,A.[Stock Value] 
		,A.ExpiryDate
		,B.ManufactureProductCode
		,B.[ShelfLife] 
		,A.ProvinceId 
		,A.[Province]
		,A.DistrictId 
		,A.[District]
		,A.LLGId 
		,A.[LLG]
		,A.SDPId 
		,A.[SDP]
		,A.TenantId
		,A.OrgId
		--,A.Qty
		,A.[RackId]
		,HF.ListValue 
		,S.SbuCategoryId
		,S.SbuCategory
		,B.[WarningLevel]
		,B.[MaximimLevel]
		,B.[ROLevel]
		,A.[ProgrammeId]
		,A.[DonorId]
		,B.IsVaccine
		,B.VaccineDose
		,A.QcStatus
		,WTYPE.ListValue
		,D.WarehouseType
		,A.PTRNo
		,A.BLNo
		,A.RISNo
		,A.RSDNo
		,A.GPNo
		,A.PLNo
		,A.NODNo
		,A.RFINo
		,A.SourceDocRefDocNo_1
		,A.SourceDocRefDocNo_2

	SELECT X.[TenantId]
		,X.[DocId]
		,X.[DocTypeId]
		,X.[Transaction Type]
		,X.[Transaction No]
		,X.[PeriodId]
		,X.[PostOrgId]
		,X.[PostOrgCode]
		,X.[PostOrgName] 
		,X.[PostOrgNameENG]
		,X.DocDate
		,X.[Post Date]
		,X.ProductId
		,X.[Product Code]
		,X.[Product Description]
		,X.ProductGroupId
		,X.[ProductGroup]
		,X.[WarehouseId]
		,X.[WarehouseCode]
		,X.[WarehouseName]
		,X.[Received Qty]
		,X.[Issued Qty]
		,X.[Qty]
		,X.[UnitCost]
		,X.[Stock Value]
		,X.[Against Name]
		,CONVERT(NVARCHAR(100),ISNULL(DATEPART(year,DATEADD(MINUTE,@TimeOffset,MIN(X.StartDate))),0)) +'/' + CONVERT(NVARCHAR(100),ISNULL(DATEPART(year,DATEADD(MINUTE,@TimeOffset,MAX(X.EndDate))),0)) AS 'FiscalYear'
		,X.[StartDate]
		,X.[EndDate]
		,X.[LLGId] 
		,X.[ProvinceId] 
		,X.[DistrictId] 
		,X.[SDPId] 
		,X.[LLG]
		,X.[Province] 
		,X.[District]
		,X.[SDP]
		,X.[LLG_NP] 
		,X.[Province_NP]
		,X.[District_NP]
		,X.[SDP_NP]
		,X.[NPDate]
		,X.[CreatedDate]
		,X.[Quater]
		,X.UOMId
		,X.UOM
		,X.SeqId
		,X.[BatchNo]
		,X.LotNo
		,ISNULL(X.ExpiryDate,'1753-01-01 00:00:00') AS 'Expiry Date'
		,X.[Post Date] AS 'PostedDate'
		,X.[RackId]
		,X.[HealthFacilityType]
		,X.SbuCategoryId
		,X.SbuCategory
		,X.[ProgrammeId]
		,X.[DonorId]
		,X.[Remark]
		,ISNULL(X.[BaseDocType],0) AS 'BaseDocType'
		,ISNULL(X.[ProcessId],0) AS 'ProcessId'
		,X.[TranStatus]
		,X.IsVaccine AS 'IsVaccine'
		,X.VaccineDose AS 'VaccineDose'
		,X.QcStatus AS 'QcStatus'
		,X.SourceDocRefDocNo_1
		,X.SourceDocRefDocNo_2
		,X.WarehouseType
		,X.WarehouseTypeId
		,X.PTRNo
		,X.BLNo
		,X.RISNo
		,X.RSDNo
		,X.GPNo
		,X.PLNo
		,X.NODNo
		,X.RFINo
	INTO #TempStockDetail
	FROM
	(				
		SELECT A.TenantId
			,A.DocId
			,A.DocType AS 'DocTypeId'
			,C.ModuleName AS 'Transaction Type'
			,A.DocNo AS 'Transaction No'
			,A.PeriodId
			,D.BusinessUnitId AS 'PostOrgId'
			,ORGH.[OrgCode] 'PostOrgCode'
			,ORGH.[OrgNpl] 'PostOrgName' 
			,ORGH.[OrgEng] 'PostOrgNameENG'
			,A.DocDate
			,A.Postdate AS 'Post Date'
			,A.ProductId
			,B.ProductCode AS 'Product Code'
			,B.ProductDesc AS 'Product Description'
			,B.ProductGroupId
			,H.ListValue AS 'ProductGroup'
			,A.[WarehouseId]
			,D.[WarehouseCode]
			,D.[WarehouseName]
			,SUM(A.Qty) AS 'Received Qty'
			,0 AS 'Issued Qty'
			,SUM(A.Qty) AS 'Qty'
			,CASE WHEN B.InboundCostingMethod = 2 THEN  ISNULL(A.[UnitCost],0.00)/ISNULL(SUM(A.Qty),1.00)
													ELSE A.[UnitCost] END AS 'UnitCost'
			,CASE WHEN (A.DocType = 1042) THEN  SUM(A.Qty * A.UnitCost) ELSE SUM((A.Qty * A.UnitCost) +  ISNULL((TD.TaxTotal /TD.Qty) * A.Qty,0))  END AS 'Stock Value'
			,CASE WHEN (A.AgainstType = 1002 AND A.DocType = 1097) 
				THEN TH.[Subject] 
				WHEN (A.DocType = 1042) 
					THEN CASE 
						WHEN (SAJR.CategoryId =0) 
						THEN CASE 
							WHEN (SAJR.TypeId =1)
							THEN 'Plus Adjustment'
							WHEN (SAJR.TypeId =2)
							THEN 'Minus Adjustment'
							WHEN (SAJR.TypeId =3)
							THEN 'VVM Adjustment'
							WHEN (SAJR.TypeId =4)
							THEN 'Quarantine' 
							WHEN (SAJR.TypeId =5)
							THEN 'Programme Change' END
						WHEN (SAJR.CategoryId =2) 
						THEN 'Opening Balance'
						WHEN (SAJR.CategoryId =3) 
						THEN 'Access Mode Transfer'
						WHEN (SAJR.CategoryId =4) 
						THEN 'Quality Check'
						WHEN (SAJR.CategoryId =5) 
						THEN 'Quarantine'
						ELSE  N'Stock Adjustment' END
				ELSE L.AgainstName END  AS 'Against Name'
			,'N/A' AS 'FiscalYear'
			,M.StartDate
			,M.EndDate
			,ORGH.[LLGId] 
			,ORGH.[ProvinceId] 
			,ORGH.[DistrictId] 
			,ORGH.[SDPId] 
			,ORGH.[LLGEng] 'LLG'
			,ORGH.[ProvinceEng] 'Province' 
			,ORGH.[DistrictEng] 'District'
			,ORGH.[SDPEng] 'SDP'
			,ORGH.[LLGNpl] 'LLG_NP' 
			,ORGH.[ProvinceNpl] 'Province_NP' 
			,ORGH.[DistrictNpl] 'District_NP'
			,ORGH.[SDPNpl] 'SDP_NP'
			,''  AS 'NPDate'
			,CONVERT(DATETIME, A.CreatedDate) AS 'CreatedDate'
			,0 AS 'Quater'
			,B.UOMId
			,J.ListValue AS 'UOM'
			,A.LineId AS 'SeqId'
			,A.[BatchNo]
			,A.LotNo
			,A.ExpiryDate
			,A.[RackId]
			,HF.ListValue AS 'HealthFacilityType'
			,S.SbuCategoryId
			,S.SbuCategory
			,A.[ProgrammeId]
			,ISNULL(TH.[DonorId], 0) AS 'DonorId'
			,R.Remark
			,TH.[BaseDocType]
			,TH.[ProcessId]
			,R.[TranStatus]
			,B.IsVaccine AS 'IsVaccine'
			,B.VaccineDose AS 'VaccineDose'
			,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END AS 'QcStatus'
			,ISNULL(REF.DocNo,'N/A') AS 'SourceDocRefDocNo_1'
			,ISNULL(REF.ReferenceDoc,'N/A') AS 'SourceDocRefDocNo_2'
			,WTYPE.ListValue AS 'WarehouseType'
			,D.WarehouseType AS 'WarehouseTypeId'
			,SP.TranNo AS 'PTRNo'
			,SQ.TranNo AS 'BLNo'
			,SR.TranNo AS 'RISNo'
			,ST.TranNo AS 'RSDNo'
			,GP.TranNo AS 'GPNo'
			,PL.TranNo AS 'PLNo'
			,NOD.TranNo AS 'NODNo'
			,RFI.TranNo AS 'RFINo'
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
		INNER JOIN [inventory].[Product] B WITH (NOLOCK)
			ON A.[TenantId] = @TenantId
				AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
				AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				AND A.[PostDate] >= @FromDate
				AND A.[PostDate] <= @ToDate
				AND A.TenantId =B.TenantId
				--AND A.[OrgId] = B.OrgId
				AND B.ProductId = A.ProductId 
				AND A.Qty > 0
				AND A.DocType NOT IN ( 1266,1269, 1270) --Online Data
				--AND B.IsSerial = 0
				AND A.WarehouseId <> 0
				AND B.AllowInventory = 1
				AND B.[DocStatus] = 3
				AND A.RackTransferId = 0
		INNER JOIN [system].[Module] C WITH (NOLOCK)
			ON C.TenantId = A.TenantId
				AND C.FormId = A.DocType
		INNER JOIN inventory.Warehouse D WITH (NOLOCK)
			ON A.TenantId= D.TenantId
				AND A.[WarehouseId] = D.[WarehouseId]
				AND D.WarehouseCode <> ''
				AND D.IsQuarantine = 0
		INNER JOIN #TempAgainst L
			ON A.TenantId = CASE WHEN (A.AgainstId = 0) THEN  A.TenantId ELSE L.TenantId END
				AND A.AgainstId = L.AgainstId
		INNER JOIN [admin].[FinancialPeriod] M WITH(NOLOCK)
			ON A.TenantId = M.TenantId
				AND A.OrgId = M.OrgId
				AND A.PeriodId = M.PeriodId
		INNER JOIN [system].[ListValue] J WITH (NOLOCK)
			ON A.TenantId = J.TenantId
				AND B.OrgId = J.OrgId
				AND B.UOMId = J.ListValueId 
				AND J.ListId = 88
		INNER JOIN [org].[OrganizationHierarchy] ORGH WITH (NOLOCK)
			ON ORGH.[TenantId] = A.[TenantId]
			AND ORGH.[OrgId] = D.[BusinessUnitId]
		INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
			ON A.TenantId = HF.TenantId
				AND A.OrgId = HF.OrgId
				AND ORGH.HealthFacilityId = HF.ListValueId 
				AND HF.ListId = 117
		INNER JOIN #TempListValue H
			ON B.ProductGroupId = H.ListValueId
				AND H.ListId = 27
		INNER JOIN [common].[AuditTrial] T WITH (NOLOCK)
			ON A.TenantId = T.TenantId
				AND A.OrgId = T.OrgId
				AND A.DocType = T.FormId
				AND A.DocId = T.TranId
				AND T.ActionType = 'Release'
		--LEFT JOIN #TempUser U
		--	ON T.UserId = U.UserId
		LEFT OUTER JOIN [common].[TransactionHeader] TH WITH (NOLOCK)
				ON  A.TenantId = TH.TenantId 
					AND A.OrgId = TH.OrgId
					AND TH.DocType IN (1045)
					AND A.DocId = TH.DocId
		LEFT JOIN [common].[TransactionDetail] TD WITH (NOLOCK)
				ON A.TenantId = TD.TenantId
				AND TH.OrgId = A.OrgId
				AND TD.DocId = TH.DocId
				AND TD.DocId = A.DocId
				AND TD.LineId = A.Lineid
		LEFT JOIN [inventory].[StockAdjustmentDetail] SAJ WITH (NOLOCK)
				ON A.TenantId = SAJ.TenantId
				AND A.DocId = SAJ.AdjustmentId
				AND A.DocType =1042
				AND A.ProductId = SAJ.ProductId
				AND A.LineId = SAJ.LineId
		LEFT JOIN [inventory].[StockAdjustmentReasonHeader] SAJR WITH (NOLOCK)
				ON A.TenantId = SAJR.TenantId
				AND SAJR.ReasonId = SAJ.AdjustmentResonId
				AND SAJR.TypeId IN (1,3)
		LEFT JOIN [inventory].[ProductSbuStockLevel] S WITH (NOLOCK)
				ON A.TenantId = S.TenantId
				AND A.ProductId = S.ProductId
				AND ORGH.HealthFacilityId = S.SbuCategoryId
		LEFT OUTER JOIN #TempDetailRemark R
				ON A.DocId = R.DocId
				AND A.LineId = R.LineId
		LEFT JOIN #TempSourceDocList REF WITH (NOLOCK) 
			ON  A.SeqId = REF.SeqId 
		LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
			ON A.TenantId = WTYPE.TenantId
			AND A.[OrgId] = WTYPE.[OrgId]
			AND D.WarehouseType = WTYPE.ListValueId
			AND WTYPE.ListId = 144
		LEFT JOIN #TempSupportingDocuments SP
			ON SP.DocId = A.DocId
			AND SP.ActionId = 1
			AND SP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SR
			ON SR.DocId = A.DocId
			AND SR.ActionId = 2
			AND SR.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SQ
			ON SQ.DocId = A.DocId
			AND SQ.ActionId = 3
			AND SQ.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments GP
			ON GP.DocId = A.DocId
			AND GP.ActionId = 4
			AND GP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments PL
			ON PL.DocId = A.DocId
			AND PL.ActionId = 5
			AND PL.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments ST
			ON ST.DocId = A.DocId
			AND ST.ActionId = 6
			AND ST.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments NOD
			ON NOD.DocId = A.DocId
			AND NOD.ActionId = 7
			AND NOD.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments RFI
			ON RFI.DocId = A.DocId
			AND RFI.ActionId = 8
			AND RFI.LineId = A.LineId
		GROUP BY A.TenantId
			,A.DocId
			,A.DocType
			,C.ModuleName
			,A.DocNo
			,A.PeriodId
			,D.BusinessUnitId
			,ORGH.[LLGId]
			,ORGH.[ProvinceId]
			,ORGH.[DistrictId]
			,ORGH.[SDPId]
			,ORGH.[LLGEng]
			,ORGH.[ProvinceEng]
			,ORGH.[DistrictEng]
			,ORGH.[SDPEng]
			,ORGH.[LLGNpl]
			,ORGH.[ProvinceNpl]
			,ORGH.[DistrictNpl]
			,ORGH.[SDPNpl]
			,ORGH.[OrgCode]
			,ORGH.[OrgNpl]
			,ORGH.[OrgEng]
			,A.DocDate
			,A.CreatedDate
			,A.ProductId
			,B.ProductCode
			,B.ProductDesc
			,A.[WarehouseId]
			,D.[WarehouseCode]
			,D.[WarehouseName]
			,A.[UnitCost]
			,B.[InboundCostingMethod]
			--,A.[ExpiryDate]
			,A.AgainstType
			,L.AgainstName
			,M.[Description]
			,M.StartDate
			,M.EndDate
			,A.PostDate
			,A.CreatedDate
			,TH.[Subject]
			,TD.SubTotal
			,TD.IndirectCost
			,B.UOMId
			,J.ListValue
			,A.[LineId]
			,B.ProductGroupId
			,A.[BatchNo]
			,A.LotNo
			,A.ExpiryDate
			--,A.[SeqId]
			,A.[RackId]
			,HF.ListValue
			,S.SbuCategoryId
			,S.SbuCategory
			,B.[WarningLevel] 
			,B.[MaximimLevel] 
			,B.[ROLevel]
			--,U.DisplayName
			,A.[ProgrammeId]
			,ISNULL(TH.[DonorId], 0)
			,H.ListValue
			,SAJR.TypeId
			,SAJR.CategoryId
			,L.AgHealthFacilityType
			,R.Remark
			,TH.[BaseDocType]
			,TH.[ProcessId]
			,R.[TranStatus]
			,B.IsVaccine 
			,B.VaccineDose
			,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END
			,ISNULL(REF.DocNo,'N/A')
			,ISNULL(REF.ReferenceDoc,'N/A')
			,WTYPE.ListValue
			,D.WarehouseType
			,SP.TranNo
			,SQ.TranNo
			,SR.TranNo
			,ST.TranNo
			,GP.TranNo
			,PL.TranNo
			,NOD.TranNo
			,RFI.TranNo
		
		UNION ALL
	
		SELECT  A.[TenantId]
			,A.DocId
			,A.DocType AS 'DocTypeId'
			,CASE WHEN ISNULL(TH.ProcessId, 0) = 123 THEN 'Return Shipment'
				  ELSE C.ModuleName END AS 'Transaction Type'
			,A.DocNo AS 'Transaction No'
			,A.PeriodId
			,D.BusinessUnitId AS 'PostOrgId'
			,ORGH.[OrgCode] 'PostOrgCode'
			,ORGH.[OrgNpl] 'PostOrgName'
			,ORGH.[OrgEng] 'PostOrgNameENG'
			,A.DocDate
			,CONVERT(DATETIME, A.PostDate) AS 'Post Date'
			,A.ProductId
			,B.ProductCode AS 'Product Code'
			,B.ProductDesc AS 'Product Description'
			,B.ProductGroupId
			,H.ListValue AS 'ProductGroup'
			,A.[WarehouseId]
			,D.[WarehouseCode]
			,D.[WarehouseName]
			,0 AS 'Received Qty'
			,SUM(A.Qty) * -1 AS 'Issued Qty'
			,SUM(A.Qty) AS 'Qty'
			,CASE WHEN B.InboundCostingMethod = 2 THEN  ISNULL(A.[UnitCost],0.00)/ISNULL(SUM(A.Qty),1.00)
													ELSE A.[UnitCost] END AS 'UnitCost'
			,ABS((SUM((A.Qty * A.UnitCost) +  ISNULL((CC.TaxTotal /CC.Qty) * A.Qty,0)))) AS 'Stock Value'
			,CASE WHEN (A.AgainstType = 1002 AND A.DocType = 1097) 
				THEN TH.[Subject] 
				WHEN (A.DocType = 1281 AND ISJSON(TH.PatientDetail) > 0) 
					THEN CASE WHEN JSON_VALUE(TH.PatientDetail,'$.Type') = 1 
						 THEN 'PID : ' + JSON_VALUE(TH.PatientDetail,'$.PatientID') 
						 ELSE JSON_VALUE(TH.PatientDetail,'$.Description') END 
				WHEN (A.DocType = 1042) 
					THEN CASE 
						WHEN (SAJR.CategoryId =0) 
						THEN CASE 
							WHEN (SAJR.TypeId =1)
							THEN 'Plus Adjustment'
							WHEN (SAJR.TypeId =2)
							THEN 'Minus Adjustment'
							WHEN (SAJR.TypeId =3)
							THEN 'VVM Adjustment'
							WHEN (SAJR.TypeId =4)
							THEN 'Quarantine' 
							WHEN (SAJR.TypeId =5)
							THEN 'Programme Change' END
						WHEN (SAJR.CategoryId =2) 
						THEN 'Opening Balance'
						WHEN (SAJR.CategoryId =3) 
						THEN 'Access Mode Transfer'
						WHEN (SAJR.CategoryId =4) 
						THEN 'Quality Check'
						WHEN (SAJR.CategoryId =5) 
						THEN 'Quarantine'
						ELSE  N'Stock Adjustment' END
				ELSE L.AgainstName END  AS 'Against Name'
			,'N/A' AS 'FiscalYear'
			,M.StartDate
			,M.EndDate
			,ORGH.[LLGId] 
			,ORGH.[ProvinceId]
			,ORGH.[DistrictId]
			,ORGH.[SDPId] 
			,ORGH.[LLGEng] 'LLG' 
			,ORGH.[ProvinceEng] 'Province' 
			,ORGH.[DistrictEng] 'District'
			,ORGH.[SDPEng] 'SDP'
			,ORGH.[LLGNpl] 'LLG_NP' 
			,ORGH.[ProvinceNpl] 'Province_NP' 
			,ORGH.[DistrictNpl] 'District_NP' 
			,ORGH.[SDPNpl] 'SDP_NP' 
			,'1753-01-01'  AS 'NPDate'
			,CONVERT(DATETIME, A.CreatedDate) AS 'CreatedDate'
			,0 AS 'Quater'
			,B.UOMId
			,J.ListValue AS 'UOM'
			,A.LineId AS 'SeqId'
			,A.[BatchNo]
			,A.LotNo
			,A.ExpiryDate
			,A.[RackId]
			,HF.ListValue AS 'HealthFacilityType'
			,S.SbuCategoryId
			,S.SbuCategory
			,A.[ProgrammeId]
			,ISNULL(TH.[DonorId], 0) AS 'DonorId'
			,R.Remark
			,'' AS 'BaseDocType'
			,'' AS 'ProcessId'
			,R.[TranStatus]
			,B.IsVaccine AS 'IsVaccine'
			,B.VaccineDose AS 'VaccineDose'
			,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END AS 'QcStatus'
			,ISNULL(REF.DocNo,'N/A') AS 'SourceDocRefDocNo_1'
			,ISNULL(REF.ReferenceDoc,'N/A') AS 'SourceDocRefDocNo_2'
			,WTYPE.ListValue AS 'WarehouseType'
			,D.WarehouseType AS 'WarehouseTypeId'
			,SP.TranNo AS 'PTRNo'
			,SQ.TranNo AS 'BLNo'
			,SR.TranNo AS 'RISNo'
			,ST.TranNo AS 'RSDNo'
			,GP.TranNo AS 'GPNo'
			,PL.TranNo AS 'PLNo'
			,NOD.TranNo AS 'NODNo'
			,RFI.TranNo AS 'RFINo'
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
		INNER JOIN [inventory].[Product] B WITH (NOLOCK)
			ON A.[TenantId] = @TenantId
				AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
				AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				AND A.[PostDate] >= @FromDate
				AND A.[PostDate] <= @ToDate
				AND A.TenantId = B.TenantId 
				--AND A.[OrgId] = B.[OrgId]
				AND B.ProductId = A.ProductId 
				AND B.AllowInventory = 1
				AND A.Qty < 0
				AND A.DocType NOT IN ( 1266,1269,1045) --Online Data
				--AND B.IsSerial = 0
				AND A.WarehouseId <> 0
				AND B.[DocStatus] = 3
				AND A.RackTransferId = 0
		INNER JOIN [system].[Module] C WITH (NOLOCK)
			ON C.TenantId = A.TenantId
				AND C.FormId = A.DocType
		INNER JOIN inventory.Warehouse D WITH (NOLOCK)
			ON  A.TenantId = D.TenantId
				AND A.[WarehouseId] = D.[WarehouseId]
				AND D.[WarehouseCode] <> ''
				AND D.IsQuarantine = 0
		INNER JOIN #TempAgainst L
			ON A.TenantId = CASE WHEN (A.AgainstId = 0) THEN  A.TenantId ELSE L.TenantId END
				AND A.AgainstId = L.AgainstId
		INNER JOIN [admin].[FinancialPeriod] M  WITH(NOLOCK)
			ON A.TenantId = M.TenantId
				AND A.OrgId = M.OrgId
				AND A.PeriodId = M.PeriodId
		INNER JOIN [system].[ListValue] J WITH (NOLOCK)
			ON A.TenantId = J.TenantId
				AND B.OrgId = J.OrgId
				AND B.UOMId = J.ListValueId 
				AND J.ListId = 88
		INNER JOIN [org].[OrganizationHierarchy] ORGH WITH (NOLOCK)
			ON ORGH.[TenantId] = A.[TenantId]
			AND ORGH.[OrgId] = D.[BusinessUnitId]
		INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
			ON A.TenantId = HF.TenantId
				AND A.OrgId = HF.OrgId
				AND ORGH.HealthFacilityId = HF.ListValueId 
				AND HF.ListId = 117
		INNER JOIN #TempListValue H
			ON B.ProductGroupId = H.ListValueId
				AND H.ListId = 27
		INNER JOIN [common].[AuditTrial] T WITH (NOLOCK)
			ON A.TenantId = T.TenantId
				AND A.OrgId = T.OrgId
				AND A.DocType = T.FormId
				AND A.DocId = T.TranId
				AND T.ActionType = 'Release'
		--LEFT JOIN #TempUser U
		--	ON T.UserId = U.UserId
		LEFT OUTER JOIN [common].[TransactionHeader] TH WITH (NOLOCK)
				ON  A.TenantId = TH.TenantId 
					AND A.OrgId = TH.OrgId
					AND TH.DocType IN (1097,1281)
					AND A.DocId = TH.DocId
		LEFT JOIN 
		(	
			SELECT BB.SeqId, BB.ProductId,SUM(C.Qty) AS 'Qty', ISNULL(C.TaxTotal,0) AS 'TaxTotal',ISNULL(C.UnitPrice,0) AS 'UnitPrice'
			FROM [inventory].[StockTransaction] BB WITH (NOLOCK)	
			INNER JOIN 
			(
				SELECT   AA.[LineId]
						,AA.[DocId]
						,AA.[UnitPrice]  AS 'UnitPrice'
						,SUM(AA.[Qty]) AS 'Qty'
						,ISNULL(AA.[TaxTotal],0) AS 'TaxTotal'
						,0 AS 'AdjustmentType'
						,AA.[ProductId]
				From [common].[TransactionDetail] AA WITH (NOLOCK)
					WHERE AA.TenantId = @TenantId
					AND AA.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN AA.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
					AND AA.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN AA.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				GROUP BY  AA.[LineId],AA.[DocId],AA.[UnitPrice],AA.[TaxTotal],AA.[ProductId]

				UNION ALL

				SELECT   AA.[LineId]
						,AA.[AdjustmentId] AS 'DocId'
						,AA.[UnitPrice]  AS 'UnitPrice'
						,SUM(AA.Qty)
						,0 AS 'TaxTotal'
						,AA.[AdjustmentType]
						,AA.[ProductId]
				FROM [inventory].[StockAdjustmentDetail] AA WITH (NOLOCK)
					WHERE AA.TenantId = @TenantId
					AND AA.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN AA.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
					AND AA.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN AA.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				GROUP BY AA.[LineId],AA.[AdjustmentId],AA.[UnitPrice],AA.[ProductId],AA.[AdjustmentType]
			) C
			ON BB.DocId = C.DocId
				AND BB.Lineid = C.LineId
			GROUP BY  BB.SeqId, BB.ProductId,BB.UnitCost,C.TaxTotal,C.UnitPrice
		) CC
			ON  A.[RtnRefId] = CC.SeqId
				AND A.[ProductId] = CC.[ProductId]
		LEFT JOIN [inventory].[StockAdjustmentDetail] SAJ WITH (NOLOCK)
				ON A.TenantId = SAJ.TenantId
				AND A.DocId = SAJ.AdjustmentId
				AND A.DocType =1042
				AND A.ProductId = SAJ.ProductId
				AND A.LineId = SAJ.LineId
		LEFT JOIN [inventory].[StockAdjustmentReasonHeader] SAJR WITH (NOLOCK)
				ON A.TenantId = SAJR.TenantId
				AND SAJR.ReasonId = SAJ.AdjustmentResonId
		LEFT JOIN [inventory].[ProductSbuStockLevel] S WITH (NOLOCK)
				ON A.TenantId = S.TenantId
				AND A.ProductId = S.ProductId
				AND ORGH.HealthFacilityId = S.SbuCategoryId
		LEFT OUTER JOIN #TempDetailRemark R
				ON A.DocId = R.DocId
				AND A.LineId = R.LineId	
		LEFT JOIN #TempSourceDocList REF WITH (NOLOCK) 
			ON A.RefId = REF.SeqId 
		LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
			ON A.TenantId = WTYPE.TenantId
			AND A.[OrgId] = WTYPE.[OrgId]
			AND D.WarehouseType = WTYPE.ListValueId
			AND WTYPE.ListId = 144
		LEFT JOIN #TempSupportingDocuments SP
			ON SP.DocId = A.DocId
			AND SP.ActionId = 1
			AND SP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SR
			ON SR.DocId = A.DocId
			AND SR.ActionId = 2
			AND SR.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SQ
			ON SQ.DocId = A.DocId
			AND SQ.ActionId = 3
			AND SQ.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments GP
			ON GP.DocId = A.DocId
			AND GP.ActionId = 4
			AND GP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments PL
			ON PL.DocId = A.DocId
			AND PL.ActionId = 5
			AND PL.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments ST
			ON ST.DocId = A.DocId
			AND ST.ActionId = 6
			AND ST.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments NOD
			ON NOD.DocId = A.DocId
			AND NOD.ActionId = 7
			AND NOD.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments RFI
			ON RFI.DocId = A.DocId
			AND RFI.ActionId = 8
			AND RFI.LineId = A.LineId	
		GROUP BY A.TenantId
				,A.DocId
				,A.DocType
				,C.ModuleName
				,A.DocNo
				,A.PeriodId
				,D.BusinessUnitId
				,ORGH.[LLGId]
				,ORGH.[ProvinceId]
				,ORGH.[DistrictId]
				,ORGH.[SDPId]
				,ORGH.[LLGEng]
				,ORGH.[ProvinceEng]
				,ORGH.[DistrictEng]
				,ORGH.[SDPEng]
				,ORGH.[LLGNpl]
				,ORGH.[ProvinceNpl]
				,ORGH.[DistrictNpl]
				,ORGH.[SDPNpl]
				,ORGH.[OrgCode]
				,ORGH.[OrgNpl]
				,ORGH.[OrgEng]
				,A.DocDate
				,A.CreatedDate
				,A.ProductId
				,B.ProductCode
				,B.ProductDesc
				,A.[WarehouseId]
				,D.[WarehouseCode]
				,D.[WarehouseName]
				,A.[UnitCost]
				,A.[CostStatus]
				,B.[InboundCostingMethod]
				,A.AgainstType	
				,L.AgainstName
				,M.[Description]
				,M.StartDate
				,M.EndDate
				,A.PostDate
				,A.CreatedDate
				,B.UOMId
				,J.ListValue
				,A.[LineId]
				,B.ProductGroupId
				,A.[BatchNo]
				,A.LotNo
				,A.ExpiryDate
				,A.[RackId]
				,HF.ListValue
				,S.SbuCategoryId
				,S.SbuCategory
				,B.[WarningLevel] 
				,B.[MaximimLevel] 
				,B.[ROLevel] 
				--,U.DisplayName
				,A.[ProgrammeId]
				,ISNULL(TH.[DonorId], 0)
				,TH.PatientDetail
				,H.ListValue
				,SAJR.TypeId
				,SAJR.CategoryId
				,L.AgHealthFacilityType
				,R.Remark
				,ISNULL(TH.ProcessId, 0)
				,R.[TranStatus]
				,B.IsVaccine 
				,B.VaccineDose 
				,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END
				,ISNULL(REF.DocNo,'N/A')
				,ISNULL(REF.ReferenceDoc,'N/A') 
				,TH.[Subject]
				,WTYPE.ListValue
				,D.WarehouseType
				,SP.TranNo
				,SQ.TranNo
				,SR.TranNo
				,ST.TranNo
				,GP.TranNo
				,PL.TranNo
				,NOD.TranNo
				,RFI.TranNo

				

			UNION ALL
			
			--BIN TRANSFER--

				SELECT A.TenantId
			--,A.DocId
			,CASE WHEN A.RackTransferId <> 0 THEN   A.RackTransferId ELSE A.DocId END AS 'DocId'
			,CASE WHEN A.RackTransferId <> 0 THEN  1063 ELSE A.DocType END AS 'DocTypeId'
			,CASE WHEN ISNULL(TH.ProcessId, 0) = 123 THEN 'Return Shipment' WHEN A.RackTransferId <> 0 THEN 'Bin Transfer'
				  ELSE C.ModuleName END AS 'Transaction Type'
			,CASE WHEN A.RackTransferId <> 0 THEN RT.DocNo ELSE A.DocNo END AS 'Transaction No'
			,A.PeriodId
			,D.BusinessUnitId AS 'PostOrgId'
			,ORGH.[OrgCode] 'PostOrgCode'
			,ORGH.[OrgNpl] 'PostOrgName' 
			,ORGH.[OrgEng] 'PostOrgNameENG'
			,RT.DocDate
			,CONVERT(DATETIME, ISNULL(DATEADD(MINUTE,1,RT.[PostedDate]),'1753-01-01'))AS 'Post Date'
			,A.ProductId
			,B.ProductCode AS 'Product Code'
			,B.ProductDesc AS 'Product Description'
			,B.ProductGroupId
			,H.ListValue AS 'ProductGroup'
			,A.[WarehouseId]
			,D.[WarehouseCode]
			,D.[WarehouseName]
			,SUM(A.Qty) AS 'Received Qty'
			,0  AS 'Issued Qty'
			,SUM(A.Qty) AS 'Qty'
			,CASE WHEN B.InboundCostingMethod = 2 THEN  ISNULL(A.[UnitCost],0.00)/ISNULL(SUM(A.Qty),1.00)
													ELSE A.[UnitCost] END AS 'UnitCost'
			,CASE WHEN (A.DocType = 1042) THEN  SUM(A.Qty * A.UnitCost) ELSE SUM((A.Qty * A.UnitCost) +  ISNULL((TD.TaxTotal /TD.Qty) * A.Qty,0))  END AS 'Stock Value'
			,CASE WHEN (A.AgainstType = 1002 AND A.DocType = 1097) 
				THEN TH.[Subject] 
				WHEN (A.DocType = 1042 AND A.RackTransferId = 0) 
					THEN CASE 
						WHEN (SAJR.CategoryId =0) 
						THEN CASE 
							WHEN (SAJR.TypeId =1)
							THEN 'Plus Adjustment'
							WHEN (SAJR.TypeId =2)
							THEN 'Minus Adjustment'
							WHEN (SAJR.TypeId =3)
							THEN 'VVM Adjustment'
							WHEN (SAJR.TypeId =4)
							THEN 'Quarantine' 
							WHEN (SAJR.TypeId =5)
							THEN 'Programme Change' END
						WHEN (SAJR.CategoryId =2) 
						THEN 'Opening Balance'
						WHEN (SAJR.CategoryId =3) 
						THEN 'Access Mode Transfer'
						WHEN (SAJR.CategoryId =4) 
						THEN 'Quality Check'
						WHEN (SAJR.CategoryId =5) 
						THEN 'Quarantine'
						ELSE  N'Stock Adjustment' END
				WHEN (A.DocType IN (1045, 1042) AND A.RackTransferId <> 0) 
					THEN 'Bin Transfer'
				ELSE L.AgainstName END  AS 'Against Name'
			,'N/A' AS 'FiscalYear'
			,M.StartDate
			,M.EndDate
			,ORGH.[LLGId] 
			,ORGH.[ProvinceId] 
			,ORGH.[DistrictId] 
			,ORGH.[SDPId] 
			,ORGH.[LLGEng] 'LLG'
			,ORGH.[ProvinceEng] 'Province' 
			,ORGH.[DistrictEng] 'District'
			,ORGH.[SDPEng] 'SDP'
			,ORGH.[LLGNpl] 'LLG_NP' 
			,ORGH.[ProvinceNpl] 'Province_NP' 
			,ORGH.[DistrictNpl] 'District_NP'
			,ORGH.[SDPNpl] 'SDP_NP'
			,''  AS 'NPDate'
			,CONVERT(DATETIME, RT.CreatedDate) AS 'CreatedDate'
			,0 AS 'Quater'
			,B.UOMId
			,J.ListValue AS 'UOM'
			,A.LineId AS 'SeqId'
			,A.[BatchNo]
			,A.LotNo
			,A.ExpiryDate
			,A.[RackId]
			,HF.ListValue AS 'HealthFacilityType'
			,S.SbuCategoryId
			,S.SbuCategory
			,A.[ProgrammeId]
			,ISNULL(TH.[DonorId], 0) AS 'DonorId'
			,R.Remark
			,TH.[BaseDocType]
			,TH.[ProcessId]
			,R.[TranStatus]
			,B.IsVaccine AS 'IsVaccine'
			,B.VaccineDose AS 'VaccineDose'
			,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END AS 'QcStatus'
			,ISNULL(REF.DocNo, 'N/A') AS 'SourceDocRefDocNo_1'
			,ISNULL(REF.ReferenceDoc,'N/A') AS 'SourceDocRefDocNo_2'
			,WTYPE.ListValue AS 'WarehouseType'
			,D.WarehouseType AS 'WarehouseTypeId'
			,SP.TranNo AS 'PTRNo'
			,SQ.TranNo AS 'BLNo'
			,SR.TranNo AS 'RISNo'
			,ST.TranNo AS 'RSDNo'
			,GP.TranNo AS 'GPNo'
			,PL.TranNo AS 'PLNo'
			,NOD.TranNo AS 'NODNo'
			,RFI.TranNo AS 'RFINo'
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
		INNER JOIN [inventory].[Product] B WITH (NOLOCK)
			ON A.[TenantId] = @TenantId
				AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
				AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				AND A.[PostDate] >= @FromDate
				AND A.[PostDate] <= @ToDate
				AND A.TenantId =B.TenantId
				--AND A.[OrgId] = B.OrgId
				AND B.ProductId = A.ProductId 
				AND A.Qty > 0
				AND A.DocType NOT IN ( 1266,1269, 1270) --Online Data
				--AND B.IsSerial = 0
				AND A.WarehouseId <> 0
				AND B.AllowInventory = 1
				AND B.[DocStatus] = 3
				AND A.RackTransferId <> 0
		INNER JOIN [system].[Module] C WITH (NOLOCK)
			ON C.TenantId = A.TenantId
				AND C.FormId = A.DocType
		INNER JOIN inventory.Warehouse D WITH (NOLOCK)
			ON A.TenantId= D.TenantId
				AND A.[WarehouseId] = D.[WarehouseId]
				AND D.WarehouseCode <> ''
				AND D.IsQuarantine = 0
		INNER JOIN #TempAgainst L
			ON A.TenantId = CASE WHEN (A.AgainstId = 0) THEN  A.TenantId ELSE L.TenantId END
				AND A.AgainstId = L.AgainstId
		INNER JOIN [admin].[FinancialPeriod] M WITH(NOLOCK)
			ON A.TenantId = M.TenantId
				AND A.OrgId = M.OrgId
				AND A.PeriodId = M.PeriodId
		INNER JOIN [system].[ListValue] J WITH (NOLOCK)
			ON A.TenantId = J.TenantId
				AND B.OrgId = J.OrgId
				AND B.UOMId = J.ListValueId 
				AND J.ListId = 88
		INNER JOIN [org].[OrganizationHierarchy] ORGH WITH (NOLOCK)
			ON ORGH.[TenantId] = A.[TenantId]
			AND ORGH.[OrgId] = D.[BusinessUnitId]
		INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
			ON A.TenantId = HF.TenantId
				AND A.OrgId = HF.OrgId
				AND ORGH.HealthFacilityId = HF.ListValueId 
				AND HF.ListId = 117
		INNER JOIN #TempListValue H
			ON B.ProductGroupId = H.ListValueId
				AND H.ListId = 27
		INNER JOIN [common].[AuditTrial] T WITH (NOLOCK)
			ON A.TenantId = T.TenantId
				AND A.OrgId = T.OrgId
				AND A.DocType = T.FormId
				AND A.DocId = T.TranId
				AND T.ActionType = 'Release'
		--LEFT JOIN #TempUser U
		--	ON T.UserId = U.UserId
		LEFT OUTER JOIN [common].[TransactionHeader] TH WITH (NOLOCK)
				ON  A.TenantId = TH.TenantId 
					AND A.OrgId = TH.OrgId
					AND TH.DocType IN (1045)
					AND A.DocId = TH.DocId
		LEFT JOIN [common].[TransactionDetail] TD WITH (NOLOCK)
				ON A.TenantId = TD.TenantId
				AND TH.OrgId = A.OrgId
				AND TD.DocId = TH.DocId
				AND TD.DocId = A.DocId
				AND TD.LineId = A.Lineid
		LEFT JOIN [inventory].[StockAdjustmentDetail] SAJ WITH (NOLOCK)
				ON A.TenantId = SAJ.TenantId
				AND A.DocId = SAJ.AdjustmentId
				AND A.DocType =1042
				AND A.ProductId = SAJ.ProductId
				AND A.LineId = SAJ.LineId
		LEFT JOIN [inventory].[StockAdjustmentReasonHeader] SAJR WITH (NOLOCK)
				ON A.TenantId = SAJR.TenantId
				AND SAJR.ReasonId = SAJ.AdjustmentResonId
				AND SAJR.TypeId IN (1,3)
		LEFT JOIN [inventory].[ProductSbuStockLevel] S WITH (NOLOCK)
				ON A.TenantId = S.TenantId
				AND A.ProductId = S.ProductId
				AND ORGH.HealthFacilityId = S.SbuCategoryId
		LEFT OUTER JOIN #TempDetailRemark R
				ON A.DocId = R.DocId
				AND A.LineId = R.LineId
		LEFT JOIN #TempSourceDocList REF WITH (NOLOCK) 
			ON  A.SeqId = REF.SeqId 
		LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
			ON A.TenantId = WTYPE.TenantId
			AND A.[OrgId] = WTYPE.[OrgId]
			AND D.WarehouseType = WTYPE.ListValueId
			AND WTYPE.ListId = 144
		LEFT JOIN #TempSupportingDocuments SP
			ON SP.DocId = A.DocId
			AND SP.ActionId = 1
			AND SP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SR
			ON SR.DocId = A.DocId
			AND SR.ActionId = 2
			AND SR.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SQ
			ON SQ.DocId = A.DocId
			AND SQ.ActionId = 3
			AND SQ.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments GP
			ON GP.DocId = A.DocId
			AND GP.ActionId = 4
			AND GP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments PL
			ON PL.DocId = A.DocId
			AND PL.ActionId = 5
			AND PL.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments ST
			ON ST.DocId = A.DocId
			AND ST.ActionId = 6
			AND ST.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments NOD
			ON NOD.DocId = A.DocId
			AND NOD.ActionId = 7
			AND NOD.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments RFI
			ON RFI.DocId = A.DocId
			AND RFI.ActionId = 8
			AND RFI.LineId = A.LineId
		LEFT JOIN [inventory].RackTransfer RT WITH (NOLOCK)
			ON RT.TenantId = A.TenantId
				AND RT.DocId = A.RackTransferId
		GROUP BY A.TenantId
			,A.DocId
			,A.DocType
			,C.ModuleName
			,A.DocNo
			,A.PeriodId
			,D.BusinessUnitId
			,ORGH.[LLGId]
			,ORGH.[ProvinceId]
			,ORGH.[DistrictId]
			,ORGH.[SDPId]
			,ORGH.[LLGEng]
			,ORGH.[ProvinceEng]
			,ORGH.[DistrictEng]
			,ORGH.[SDPEng]
			,ORGH.[LLGNpl]
			,ORGH.[ProvinceNpl]
			,ORGH.[DistrictNpl]
			,ORGH.[SDPNpl]
			,ORGH.[OrgCode]
			,ORGH.[OrgNpl]
			,ORGH.[OrgEng]
			--,A.DocDate
			,RT.CreatedDate
			,A.ProductId
			,B.ProductCode
			,B.ProductDesc
			,A.[WarehouseId]
			,D.[WarehouseCode]
			,D.[WarehouseName]
			,A.[UnitCost]
			,B.[InboundCostingMethod]
			--,A.[ExpiryDate]
			,A.AgainstType
			,L.AgainstName
			,M.[Description]
			,M.StartDate
			,M.EndDate
			--,A.PostDate
			--,A.CreatedDate
			,TH.[Subject]
			,TD.SubTotal
			,TD.IndirectCost
			,B.UOMId
			,J.ListValue
			,A.[LineId]
			,B.ProductGroupId
			,A.[BatchNo]
			,A.LotNo
			,A.ExpiryDate
			--,A.[SeqId]
			,A.[RackId]
			,HF.ListValue
			,S.SbuCategoryId
			,S.SbuCategory
			,B.[WarningLevel] 
			,B.[MaximimLevel] 
			,B.[ROLevel]
			--,U.DisplayName
			,A.[ProgrammeId]
			,ISNULL(TH.[DonorId], 0)
			,H.ListValue
			,SAJR.TypeId
			,SAJR.CategoryId
			,L.AgHealthFacilityType
			,R.Remark
			,TH.[BaseDocType]
			,TH.[ProcessId]
			,R.[TranStatus]
			,B.IsVaccine 
			,B.VaccineDose
			,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END
			,ISNULL(REF.DocNo,'N/A')
			,ISNULL(REF.ReferenceDoc,'N/A')
			,WTYPE.ListValue
			,D.WarehouseType
			,SP.TranNo
			,SQ.TranNo
			,SR.TranNo
			,ST.TranNo
			,GP.TranNo
			,PL.TranNo
			,NOD.TranNo
			,RFI.TranNo
		,CONVERT(DATETIME, ISNULL(DATEADD(MINUTE,1,RT.[PostedDate]),'1753-01-01'))
				,RT.DocDate
				,A.RackTransferId
				, RT.DocNo

		UNION ALL

		SELECT  A.[TenantId]
			--,A.DocId
			,CASE WHEN A.RackTransferId <> 0 THEN   A.RackTransferId ELSE A.DocId END AS 'DocId'
			,CASE WHEN A.RackTransferId <> 0 THEN  1063 ELSE A.DocType END AS 'DocTypeId'
			,CASE WHEN ISNULL(TH.ProcessId, 0) = 123 THEN 'Return Shipment' WHEN A.RackTransferId <> 0 THEN 'Bin Transfer'
				  ELSE C.ModuleName END AS 'Transaction Type'
			,CASE WHEN A.RackTransferId <> 0 THEN RT.DocNo ELSE A.DocNo END AS 'Transaction No'
			,A.PeriodId
			,D.BusinessUnitId AS 'PostOrgId'
			,ORGH.[OrgCode] 'PostOrgCode'
			,ORGH.[OrgNpl] 'PostOrgName'
			,ORGH.[OrgEng] 'PostOrgNameENG'
			,RT.DocDate
			,CONVERT(DATETIME, ISNULL(DATEADD(MINUTE,2,RT.[PostedDate]),'1753-01-01')) AS 'Post Date'
			,A.ProductId
			,B.ProductCode AS 'Product Code'
			,B.ProductDesc AS 'Product Description'
			,B.ProductGroupId
			,H.ListValue AS 'ProductGroup'
			,A.[WarehouseId]
			,D.[WarehouseCode]
			,D.[WarehouseName]
			,0 AS 'Received Qty'
			,SUM(A.Qty)*-1   AS 'Issued Qty'
			,SUM(A.Qty) AS 'Qty'
			,CASE WHEN B.InboundCostingMethod = 2 THEN  ISNULL(A.[UnitCost],0.00)/ISNULL(SUM(A.Qty),1.00)
													ELSE A.[UnitCost] END AS 'UnitCost'
			,ABS((SUM((A.Qty * A.UnitCost) +  ISNULL((CC.TaxTotal /CC.Qty) * A.Qty,0)))) AS 'Stock Value'
			,CASE WHEN (A.AgainstType = 1002 AND A.DocType = 1097) 
				THEN TH.[Subject] 
				WHEN (A.DocType = 1281 AND ISJSON(TH.PatientDetail) > 0) 
					THEN CASE WHEN JSON_VALUE(TH.PatientDetail,'$.Type') = 1 
						 THEN 'PID : ' + JSON_VALUE(TH.PatientDetail,'$.PatientID') 
						 ELSE JSON_VALUE(TH.PatientDetail,'$.Description') END 
					WHEN (A.DocType = 1042 AND A.RackTransferId = 0) 
					THEN CASE 
						WHEN (SAJR.CategoryId =0) 
						THEN CASE 
							WHEN (SAJR.TypeId =1)
							THEN 'Plus Adjustment'
							WHEN (SAJR.TypeId =2)
							THEN 'Minus Adjustment'
							WHEN (SAJR.TypeId =3)
							THEN 'VVM Adjustment'
							WHEN (SAJR.TypeId =4)
							THEN 'Quarantine' 
							WHEN (SAJR.TypeId =5)
							THEN 'Programme Change' END
						WHEN (SAJR.CategoryId =2) 
						THEN 'Opening Balance'
						WHEN (SAJR.CategoryId =3) 
						THEN 'Access Mode Transfer'
						WHEN (SAJR.CategoryId =4) 
						THEN 'Quality Check'
						WHEN (SAJR.CategoryId =5) 
						THEN 'Quarantine'
						ELSE  N'Stock Adjustment' END
				WHEN (A.DocType IN (1045, 1042) AND A.RackTransferId <> 0) 
					THEN 'Bin Transfer'
				ELSE L.AgainstName END  AS 'Against Name'
			,'N/A' AS 'FiscalYear'
			,M.StartDate
			,M.EndDate
			,ORGH.[LLGId] 
			,ORGH.[ProvinceId]
			,ORGH.[DistrictId]
			,ORGH.[SDPId] 
			,ORGH.[LLGEng] 'LLG' 
			,ORGH.[ProvinceEng] 'Province' 
			,ORGH.[DistrictEng] 'District'
			,ORGH.[SDPEng] 'SDP'
			,ORGH.[LLGNpl] 'LLG_NP' 
			,ORGH.[ProvinceNpl] 'Province_NP' 
			,ORGH.[DistrictNpl] 'District_NP' 
			,ORGH.[SDPNpl] 'SDP_NP' 
			,'1753-01-01'  AS 'NPDate'
			,CONVERT(DATETIME, RT.CreatedDate) AS 'CreatedDate'
			,0 AS 'Quater'
			,B.UOMId
			,J.ListValue AS 'UOM'
			,A.LineId  AS 'SeqId'
			,A.[BatchNo]
			,A.LotNo
			,A.ExpiryDate
			,A.[RackId]
			,HF.ListValue AS 'HealthFacilityType'
			,S.SbuCategoryId
			,S.SbuCategory
			,A.[ProgrammeId]
			,ISNULL(TH.[DonorId], 0) AS 'DonorId'
			,R.Remark
			,'' AS 'BaseDocType'
			,'' AS 'ProcessId'
			,R.[TranStatus]
			,B.IsVaccine AS 'IsVaccine'
			,B.VaccineDose AS 'VaccineDose'
			,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END AS 'QcStatus'
			,ISNULL(REF.DocNo,'N/A') AS 'SourceDocRefDocNo_1'
			,ISNULL(REF.ReferenceDoc,'N/A') AS 'SourceDocRefDocNo_2'
			,WTYPE.ListValue AS 'WarehouseType'
			,D.WarehouseType AS 'WarehouseTypeId'
			,SP.TranNo AS 'PTRNo'
			,SQ.TranNo AS 'BLNo'
			,SR.TranNo AS 'RISNo'
			,ST.TranNo AS 'RSDNo'
			,GP.TranNo AS 'GPNo'
			,PL.TranNo AS 'PLNo'
			,NOD.TranNo AS 'NODNo'
			,RFI.TranNo AS 'RFINo'
		FROM [inventory].[StockTransaction] A WITH (NOLOCK)
		INNER JOIN [inventory].[Product] B WITH (NOLOCK)
			ON A.[TenantId] = @TenantId
				AND A.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN A.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
				AND A.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN A.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				AND A.[PostDate] >= @FromDate
				AND A.[PostDate] <= @ToDate
				AND A.TenantId = B.TenantId 
				--AND A.[OrgId] = B.[OrgId]
				AND B.ProductId = A.ProductId 
				AND B.AllowInventory = 1
				AND A.Qty < 0
				AND A.DocType NOT IN ( 1266,1269) --Online Data
				--AND B.IsSerial = 0
				AND A.WarehouseId <> 0
				AND B.[DocStatus] = 3
				AND A.RackTransferId <> 0
		INNER JOIN [system].[Module] C WITH (NOLOCK)
			ON C.TenantId = A.TenantId
				AND C.FormId = A.DocType
		INNER JOIN inventory.Warehouse D WITH (NOLOCK)
			ON A.TenantId = D.TenantId
				AND A.[WarehouseId] = D.[WarehouseId]
				AND  D.[WarehouseCode] <> ''
				AND D.IsQuarantine = 0
		INNER JOIN #TempAgainst L
			ON A.TenantId = CASE WHEN (A.AgainstId = 0) THEN  A.TenantId ELSE L.TenantId END
				AND A.AgainstId = L.AgainstId
		INNER JOIN [admin].[FinancialPeriod] M  WITH(NOLOCK)
			ON A.TenantId = M.TenantId
				AND A.OrgId = M.OrgId
				AND A.PeriodId = M.PeriodId
		INNER JOIN [system].[ListValue] J WITH (NOLOCK)
			ON A.TenantId = J.TenantId
				AND B.OrgId = J.OrgId
				AND B.UOMId = J.ListValueId 
				AND J.ListId = 88
		INNER JOIN [org].[OrganizationHierarchy] ORGH WITH (NOLOCK)
			ON ORGH.[TenantId] = A.[TenantId]
			AND ORGH.[OrgId] = D.[BusinessUnitId]
		INNER JOIN [system].[ListValue] HF WITH (NOLOCK)
			ON A.TenantId = HF.TenantId
				AND A.OrgId = HF.OrgId
				AND ORGH.HealthFacilityId = HF.ListValueId 
				AND HF.ListId = 117
		INNER JOIN #TempListValue H
			ON B.ProductGroupId = H.ListValueId
				AND H.ListId = 27
		INNER JOIN [common].[AuditTrial] T WITH (NOLOCK)
			ON A.TenantId = T.TenantId
				AND A.OrgId = T.OrgId
				AND A.DocType = T.FormId
				AND A.DocId = T.TranId
				AND T.ActionType = 'Release'
		--LEFT JOIN #TempUser U
		--	ON T.UserId = U.UserId
		LEFT OUTER JOIN [common].[TransactionHeader] TH WITH (NOLOCK)
				ON  A.TenantId = TH.TenantId 
					AND A.OrgId = TH.OrgId
					AND TH.DocType IN (1097,1281)
					AND A.DocId = TH.DocId
		LEFT JOIN 
		(	
			SELECT BB.SeqId, BB.ProductId,SUM(C.Qty) AS 'Qty', ISNULL(C.TaxTotal,0) AS 'TaxTotal',ISNULL(C.UnitPrice,0) AS 'UnitPrice'
			FROM [inventory].[StockTransaction] BB WITH (NOLOCK)	
			INNER JOIN 
			(
				SELECT   AA.[LineId]
						,AA.[DocId]
						,AA.[UnitPrice]  AS 'UnitPrice'
						,SUM(AA.[Qty]) AS 'Qty'
						,ISNULL(AA.[TaxTotal],0) AS 'TaxTotal'
						,0 AS 'AdjustmentType'
						,AA.[ProductId]
				From [common].[TransactionDetail] AA WITH (NOLOCK)
					WHERE AA.TenantId = @TenantId
					AND AA.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN AA.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
					AND AA.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN AA.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				GROUP BY  AA.[LineId],AA.[DocId],AA.[UnitPrice],AA.[TaxTotal],AA.[ProductId]

				UNION ALL

				SELECT   AA.[LineId]
						,AA.[AdjustmentId] AS 'DocId'
						,AA.[UnitPrice]  AS 'UnitPrice'
						,SUM(AA.Qty)
						,0 AS 'TaxTotal'
						,AA.[AdjustmentType]
						,AA.[ProductId]
				FROM [inventory].[StockAdjustmentDetail] AA WITH (NOLOCK)
					WHERE AA.TenantId = @TenantId
					AND AA.WarehouseId IN (SELECT CASE WHEN  TH.WarehouseId = 0 THEN AA.WarehouseId ELSE TH.WarehouseId END FROM #TempWarehouseIds TH)
					AND AA.ProductId IN (SELECT CASE WHEN  TH.ProductId = 0 THEN AA.ProductId ELSE  TH.ProductId END FROM #TempProductIds TH)
				GROUP BY AA.[LineId],AA.[AdjustmentId],AA.[UnitPrice],AA.[ProductId],AA.[AdjustmentType]
			) C
			ON BB.DocId = C.DocId
				AND BB.Lineid = C.LineId
			GROUP BY  BB.SeqId, BB.ProductId,BB.UnitCost,C.TaxTotal,C.UnitPrice
		) CC
			ON  A.[RtnRefId] = CC.SeqId
				AND A.[ProductId] = CC.[ProductId]
		LEFT JOIN [inventory].[StockAdjustmentDetail] SAJ WITH (NOLOCK)
				ON A.TenantId = SAJ.TenantId
				AND A.DocId = SAJ.AdjustmentId
				AND A.DocType =1042
				AND A.ProductId = SAJ.ProductId
				AND A.LineId = SAJ.LineId
		LEFT JOIN [inventory].[StockAdjustmentReasonHeader] SAJR WITH (NOLOCK)
				ON A.TenantId = SAJR.TenantId
				AND SAJR.ReasonId = SAJ.AdjustmentResonId
		LEFT JOIN [inventory].[ProductSbuStockLevel] S WITH (NOLOCK)
				ON A.TenantId = S.TenantId
				AND A.ProductId = S.ProductId
				AND ORGH.HealthFacilityId = S.SbuCategoryId
		LEFT OUTER JOIN #TempDetailRemark R
				ON A.DocId = R.DocId
				AND A.LineId = R.LineId	
		LEFT JOIN #TempSourceDocList REF WITH (NOLOCK) 
			ON A.RefId = REF.SeqId 
		LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
			ON A.TenantId = WTYPE.TenantId
			AND A.[OrgId] = WTYPE.[OrgId]
			AND D.WarehouseType = WTYPE.ListValueId
			AND WTYPE.ListId = 144
		LEFT JOIN #TempSupportingDocuments SP
			ON SP.DocId = A.DocId
			AND SP.ActionId = 1
			AND SP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SR
			ON SR.DocId = A.DocId
			AND SR.ActionId = 2
			AND SR.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments SQ
			ON SQ.DocId = A.DocId
			AND SQ.ActionId = 3
			AND SQ.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments GP
			ON GP.DocId = A.DocId
			AND GP.ActionId = 4
			AND GP.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments PL
			ON PL.DocId = A.DocId
			AND PL.ActionId = 5
			AND PL.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments ST
			ON ST.DocId = A.DocId
			AND ST.ActionId = 6
			AND ST.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments NOD
			ON NOD.DocId = A.DocId
			AND NOD.ActionId = 7
			AND NOD.LineId = A.LineId
		LEFT JOIN #TempSupportingDocuments RFI
			ON RFI.DocId = A.DocId
			AND RFI.ActionId = 8
			AND RFI.LineId = A.LineId
		LEFT JOIN [inventory].RackTransfer RT WITH (NOLOCK)
			ON RT.TenantId = A.TenantId
				AND RT.DocId = A.RackTransferId
		GROUP BY A.TenantId
				,A.DocId
				,A.DocType
				,C.ModuleName
				,A.DocNo
				,A.PeriodId
				,D.BusinessUnitId
				,ORGH.[LLGId]
				,ORGH.[ProvinceId]
				,ORGH.[DistrictId]
				,ORGH.[SDPId]
				,ORGH.[LLGEng]
				,ORGH.[ProvinceEng]
				,ORGH.[DistrictEng]
				,ORGH.[SDPEng]
				,ORGH.[LLGNpl]
				,ORGH.[ProvinceNpl]
				,ORGH.[DistrictNpl]
				,ORGH.[SDPNpl]
				,ORGH.[OrgCode]
				,ORGH.[OrgNpl]
				,ORGH.[OrgEng]
				--,A.DocDate
				,A.CreatedDate
				,A.ProductId
				,B.ProductCode
				,B.ProductDesc
				,A.[WarehouseId]
				,D.[WarehouseCode]
				,D.[WarehouseName]
				,A.[UnitCost]
				,A.[CostStatus]
				,B.[InboundCostingMethod]
				,A.AgainstType	
				,L.AgainstName
				,M.[Description]
				,M.StartDate
				,M.EndDate
				--,A.PostDate
				,RT.CreatedDate
				,B.UOMId
				,J.ListValue
				,A.[LineId]
				,B.ProductGroupId
				,A.[BatchNo]
				,A.LotNo
				,A.ExpiryDate
				,A.[RackId]
				,HF.ListValue
				,S.SbuCategoryId
				,S.SbuCategory
				,B.[WarningLevel] 
				,B.[MaximimLevel] 
				,B.[ROLevel] 
				--,U.DisplayName
				,A.[ProgrammeId]
				,ISNULL(TH.[DonorId], 0)
				,TH.PatientDetail
				,H.ListValue
				,SAJR.TypeId
				,SAJR.CategoryId
				,L.AgHealthFacilityType
				,R.Remark
				,ISNULL(TH.ProcessId, 0)
				,R.[TranStatus]
				,B.IsVaccine 
				,B.VaccineDose 
				,CASE WHEN A.QcStatus = 0 THEN 2 ELSE A.QcStatus END
				,ISNULL(REF.DocNo,'N/A')
				,ISNULL(REF.ReferenceDoc,'N/A') 
				,TH.[Subject]
				,WTYPE.ListValue
				,D.WarehouseType
				,SP.TranNo
				,SQ.TranNo
				,SR.TranNo
				,ST.TranNo
				,GP.TranNo
				,PL.TranNo
				,NOD.TranNo
				,RFI.TranNo
				,CONVERT(DATETIME, ISNULL(DATEADD(MINUTE,2,RT.[PostedDate]),'1753-01-01'))
				,RT.DocDate
				,A.RackTransferId
				 ,RT.DocNo
		
		
		
	) X	
	GROUP BY X.[TenantId]
			,X.[DocId]
			,X.[DocTypeId]
			,X.[Transaction Type]
			,X.[Transaction No]
			,X.[PeriodId]
			,X.[PostOrgId]
			,X.[PostOrgCode]
			,X.[PostOrgName] 
			,X.[PostOrgNameENG]
			,X.DocDate
			,X.[Post Date]
			,X.ProductId
			,X.[Product Code]
			,X.[Product Description]
			,X.ProductGroupId
			,X.[ProductGroup]
			,X.[WarehouseId]
			,X.[WarehouseCode]
			,X.[WarehouseName]
			,X.[Received Qty]
			,X.[Issued Qty]
			,X.[Qty]
			,X.[UnitCost]
			,X.[Stock Value]
			,X.[Against Name]
			,X.[StartDate]
			,X.[EndDate]
			,X.[LLGId] 
			,X.[ProvinceId] 
			,X.[DistrictId] 
			,X.[SDPId] 
			,X.[LLG]
			,X.[Province] 
			,X.[District]
			,X.[SDP]
			,X.[LLG_NP] 
			,X.[Province_NP]
			,X.[District_NP]
			,X.[SDP_NP]
			,X.[NPDate]
			,X.[CreatedDate]
			,X.[Quater]
			,X.UOMId
			,X.UOM
			,X.SeqId
			,X.[BatchNo]
			,X.LotNo
			,X.ExpiryDate
			,X.[Post Date]
			,X.[RackId]
			,X.[HealthFacilityType]
			,X.SbuCategoryId
			,X.SbuCategory
			,X.[ProgrammeId]
			,X.[DonorId]	
			,X.[Remark]
			,X.[BaseDocType]
			,X.[ProcessId]
			,X.[TranStatus]
			,X.IsVaccine
			,X.VaccineDose
			,X.QcStatus
			,X.SourceDocRefDocNo_1
			,X.SourceDocRefDocNo_2
			,X.WarehouseType
			,X.WarehouseTypeId
			,X.PTRNo
			,X.BLNo
			,X.RISNo
			,X.RSDNo
			,X.GPNo
			,X.PLNo
			,X.NODNo
			,X.RFINo
SQL;
    }

    private static function inner(): string
    {
        return <<<'SQL'
	SELECT Y.DocId
			,Y.DocTypeId
			,Y.[Transaction Type]
			,Y.[Transaction No]
			,Y.PeriodId
			,Y.PostOrgId
			,Y.PostOrgCode
			,Y.PostOrgName
			,ISNULL(DATEADD(MINUTE,@TimeOffset,Y.[DocDate]),'1753-01-01') AS 'DocDate'
			,ISNULL(DATEADD(MINUTE,@TimeOffset,Y.[Post Date]),'1753-01-01') AS 'Transaction Date'
			,Y.ProductId
			,Y.[Product Code]
			,Y.[Product Description] AS 'Product Description'
			,Y.[ProductGroupId]
			,Y.[ProductGroup]
			,Y.[WarehouseId]
			,Y.[WarehouseCode] AS 'Warehouse Code'
			,Y.[WarehouseName] AS 'Warehouse Name'
			,Y.[UOMId]
			,Y.[UOM]
			,Y.[ReportingUOMId]
			,Y.[ReportingUOM]
			,Y.[ConvertionRate]
			,Y.[BatchNo] AS 'Batch No'
			,Y.[LotNo] AS 'Lot No'
			,Y.[Received Qty]
			,Y.[Issued Qty]
			,SUM(Y.Qty) OVER (PARTITION BY Y.ProductId, Y.WarehouseId, Y.RackId, Y.[BatchNo], Y.SourceDocRefDocNo_1, Y.RackId, Y.QcStatus
			ORDER BY CASE WHEN Y.DocTypeId = 1063 THEN Y.[CreatedDate] ELSE Y.[PostedDate] END
					, CASE WHEN Y.DocTypeId = 1063 THEN 0 ELSE Y.[Received Qty] END DESC
					, CASE WHEN Y.DocTypeId = 1063 THEN 0 ELSE Y.[Issued Qty] END ASC
			, Y.[CreatedDate] ASC, 
					CASE WHEN Y.DocTypeId = 1063 THEN 0 ELSE Y.SeqId END) AS 'Balance Qty'
			,Y.[UnitCost] AS 'Unit Cost'
			,CASE WHEN Y.[Transaction Type] = 'B/F' THEN Y.[Stock Value] ELSE 
			SUM(Y.Qty) OVER (PARTITION BY Y.ProductId, Y.WarehouseId, Y.RackId, Y.[BatchNo], Y.SourceDocRefDocNo_1, Y.RackId, Y.QcStatus
			ORDER BY CASE WHEN Y.DocTypeId = 1063 THEN Y.[CreatedDate] ELSE Y.[PostedDate] END
					, CASE WHEN Y.DocTypeId = 1063 THEN 0 ELSE Y.[Received Qty] END DESC
					, CASE WHEN Y.DocTypeId = 1063 THEN 0 ELSE Y.[Issued Qty] END ASC
			, Y.[CreatedDate] ASC, 
					CASE WHEN Y.DocTypeId = 1063 THEN 0 ELSE Y.SeqId END
			
			) * Y.[UnitCost] END AS 'Stock Value'
			,ISNULL(DATEADD(MINUTE,@TimeOffset,Y.[Expiry Date]),'1753-01-01') AS 'Expiry Date'
			,Y.SeqId
			,Y.[Against Name]
			,Y.[FiscalYear]
			,Y.[StartDate]
			,Y.[EndDate]
			,ISNULL(Y.[DisposeQty],0)AS 'DisposeQty'
			,ISNULL(Y.[AdjustmentQty],0)AS 'AdjustmentQty'
			,Y.ProvinceId
			,Y.Province
			,Y.DistrictId
			,Y.District
			,Y.LLGId
			,Y.LLG
			,Y.SDPId
			,Y.SDP
			,Y.[TenantId]
			,ISNULL(DATEADD(MINUTE,@TimeOffset,Y.[PostedDate]),'1753-01-01') AS 'PostedDate'
			,Y.[RackId] AS 'QC Status'
			,Y.RackCode AS 'BinCode'
			,Y.HealthFacilityType AS 'HealthFacilityType'
			,Y.SbuCategoryId
			,Y.SbuCategory
			--,Y.Programme
			,Y.ProgrammeCode
			,Y.ProgrammeName
			,Y.DonorId
			,Y.DonorName
			,Y.[CreatedDate]
			,Y.[Remark]
			,ISNULL(Y.[BaseDocType],0) AS 'BaseDocType'
			,ISNULL(Y.[ProcessId],0) AS 'ProcessId'
			,Y.[TranStatus]
			,Y.IsVaccine AS 'IsVaccine'
			,Y.VaccineDose AS 'VaccineDose'
			,CASE WHEN Y.QcStatus = 1 THEN 'QC Pending' WHEN Y.QcStatus = 2 THEN 'QC Passed' WHEN Y.QcStatus = 3 THEN 'QC Failed' WHEN Y.QcStatus = 6 THEN 'Quarantine' ELSE '' END AS 'BatchQCStatus'
			,Y.SourceDocRefDocNo_1
			,Y.SourceDocRefDocNo_2
			,Y.WarehouseType
			,Y.WarehouseTypeId
			,Y.PTRNo
			,Y.BLNo
			,Y.RISNo
			,Y.RSDNo
			,Y.GPNo
			,Y.PLNo
			,Y.NODNo
			,Y.RFINo
		FROM(			
			
				SELECT X.DocId
					,X.DocTypeId
					,X.[Transaction Type]
					,X.[Transaction No]
					,X.PeriodId
					,X.PostOrgId
					,X.PostOrgCode
					,X.PostOrgName
					,X.[DocDate]
					,X.[Post Date]
					,X.ProductId
					,X.[Product Code]
					,X.[Product Description]
					,X.[ProductGroupId]
					,X.[ProductGroup]
					,X.[WarehouseId]
					,X.[WarehouseCode]
					,X.[WarehouseName]
					,X.[UOMId]
					,X.[UOM]
					,X.[ReportingUOMId]
					,X.[ReportingUOM]
					,X.[ConvertionRate]
					,X.[BatchNo]
					,X.[LotNo]
					,X.[Received Qty]
					,X.[Issued Qty]
					,X.Qty
					,X.[UnitCost]
					,X.[Stock Value]
					,X.[Expiry Date]
					,X.SeqId
					,X.[Against Name]
					,X.[FiscalYear]
					,X.[StartDate]
					,X.[EndDate]
					,X.[DisposeQty]
					,X.[AdjustmentQty]
					,X.ProvinceId
					,X.Province
					,X.DistrictId
					,X.District
					,X.LLGId
					,X.LLG
					,X.SDPId
					,X.SDP
					,X.[TenantId]
					,X.[PostedDate] 
					,X.[CreatedDate]
					,X.[RackId]
					,Y.RackCode 
					,X.HealthFacilityType
					,X.SbuCategoryId
					,X.SbuCategory
					,X.[ProgrammeId]
					--,Z.Programme
					,Z.ProgrammeCode
					,Z.ProgrammeDesc AS 'ProgrammeName'
					,X.[DonorId] AS 'DonorId'
					,D.Programme AS 'DonorName'
					,X.[Remark]
					,X.[BaseDocType]
					,X.[ProcessId]
					,X.[TranStatus]
					,X.IsVaccine AS 'IsVaccine'
					,X.VaccineDose AS 'VaccineDose'
					,X.QcStatus
					,X.SourceDocRefDocNo_1 'SourceDocRefDocNo_1'
					,X.SourceDocRefDocNo_2 AS 'SourceDocRefDocNo_2'
					,X.WarehouseType
					,X.WarehouseTypeId
					,X.PTRNo
					,X.BLNo
					,X.RISNo
					,X.RSDNo
					,X.GPNo
					,X.PLNo
					,X.NODNo
					,X.RFINo
				FROM #TempBF X
				INNER JOIN #TempRack Y
					ON X.TenantId = @TenantId
					AND X.WarehouseId = CASE WHEN X.RackId = 0 THEN X.WarehouseId ELSE Y.WarehouseId END
					AND X.RackId = Y.RackId
				INNER JOIN #TempProgramme Z
					ON X.ProgrammeId = Z.ProgrammeId
				INNER JOIN #TempProgramme D
					ON D.ProgrammeId = X.DonorId

				UNION ALL		

				SELECT X.DocId
					,X.DocTypeId
					,X.[Transaction Type]
					,X.[Transaction No]
					,X.PeriodId
					,X.PostOrgId
					,X.PostOrgCode
					,X.PostOrgName
					,X.[DocDate]
					,X.[Post Date]
					,X.ProductId
					,X.[Product Code]
					,X.[Product Description]
					,X.[ProductGroupId]
					,X.[ProductGroup] AS 'ProductGroup'
					,X.[WarehouseId]
					,X.[WarehouseCode]
					,X.[WarehouseName]
					,X.[UOMId]
					,X.[UOM]
					,0 AS 'ReportingUOMId'
					,'' AS 'ReportingUOM'
					,0 AS 'ConvertionRate'
					,X.[BatchNo]
					,X.[LotNo]
					,X.[Received Qty]
					,X.[Issued Qty]
					,X.Qty
					,X.[UnitCost]
					,X.[Stock Value]
					,X.[Expiry Date]
					,X.SeqId
					,X.[Against Name]
					,X.[FiscalYear]
					,X.[StartDate]
					,X.[EndDate]
					,0 AS 'DisposeQty'
					,0 AS 'AdjustmentQty'
					,X.ProvinceId
					,X.Province
					,X.DistrictId
					,X.District
					,X.LLGId
					,X.LLG
					,X.SDPId
					,X.SDP
					,X.[TenantId]
					,X.[PostedDate] 
					,X.[CreatedDate]
					,X.[RackId]
					,Y.RackCode
					,X.[HealthFacilityType]
					,X.SbuCategoryId
					,X.SbuCategory
					,X.[ProgrammeId]
					--,Z.Programme
					,Z.ProgrammeCode
					,Z.ProgrammeDesc AS 'ProgrammeName'
					,X.[DonorId] AS 'DonorId'
					,D.Programme AS 'DonorName'
					,CASE WHEN X.DocTypeId = 1281 THEN X.[Against Name] ELSE X.[Remark] END
					,X.[BaseDocType]
					,X.[ProcessId]
					,X.[TranStatus]
					,X.IsVaccine AS 'IsVaccine'
					,X.VaccineDose AS 'VaccineDose'
					,X.QcStatus
					,X.SourceDocRefDocNo_1
					,X.SourceDocRefDocNo_2
					,X.WarehouseType
					,X.WarehouseTypeId
					,X.PTRNo
					,X.BLNo
					,X.RISNo
					,X.RSDNo
					,X.GPNo
					,X.PLNo
					,X.NODNo
					,X.RFINo
			FROM #TempStockDetail X
			INNER JOIN #TempRack Y
				ON X.TenantId = @TenantId
				AND X.WarehouseId = CASE WHEN X.RackId = 0 THEN X.WarehouseId ELSE Y.WarehouseId END
				AND X.RackId = Y.RackId
			INNER JOIN #TempProgramme Z
				ON X.ProgrammeId = Z.ProgrammeId
			INNER JOIN #TempProgramme D
				ON D.ProgrammeId = X.DonorId
			

			) Y
SQL;
    }
}
