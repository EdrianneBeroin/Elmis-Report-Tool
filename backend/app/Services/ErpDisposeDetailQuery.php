<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Port of [reports].[CommodityDisposeDetail] (v3 form 6280).
 *
 * Online disposals come from QuarantineHeader/QuarantineDetail, limited to posted documents of the
 * signed-in organization, posted in the date range, into quarantine warehouses. Mobile/offline
 * disposals come from [schedule].[StockQuarantineDetailReportMobileOffline]; as in v3, that part has
 * no date or organization filter, only the product/warehouse/region filters applied on the outer query.
 *
 * Unlike the procedure, #SerialBatchTran and #TempSourceDocList are staged only for the disposal
 * documents in range instead of the whole tenant. Both are only ever joined to those documents,
 * so the output is unchanged.
 */
class ErpDisposeDetailQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY X.[QuarantineNo], X.[Description], X.[QuarantineId], X.[ProductCode], X.[BatchNo], X.[ExpiryDate], X.[Qty]';

    public static function run(
        int $tenantId,
        int $orgId,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        string $fromDate,
        string $toDate,
        int $page,
        int $perPage,
        ?int &$total = null,
    ): array {
        $offset = max(0, ($page - 1) * $perPage);

        $declarations = implode("\n", [
            'DECLARE @TenantId AS INT = '.$tenantId,
            'DECLARE @OrgId AS SMALLINT = '.$orgId,
            'DECLARE @FromDate AS DATETIME = '.self::quote($fromDate.' 00:00:00'),
            'DECLARE @ToDate AS DATETIME = '.self::quote($toDate.' 23:59:59'),
            'DECLARE @TimeOffset AS INT = 0',
            'SELECT @TimeOffset = A.[TimeOffset] FROM [org].[Organization] A WITH (NOLOCK) WHERE A.[TenantId] = @TenantId AND A.[OrgId] = @OrgId',
        ]);

        $scope = '';
        foreach ([
            'ProductId' => $productIds,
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
            ."\n\n".self::staging()
            ."\n\nSELECT X.*{$totalColumn}\nFROM (\n".self::online()."\n\nUNION ALL\n\n".self::mobileOffline()."\n) X\nWHERE 1 = 1{$scope}\n"
            .self::ORDER_BY
            .$paging
            ."\n\nDROP TABLE #Docs\nDROP TABLE #SerialBatchTran\nDROP TABLE #TempSourceDocList";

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

    private static function staging(): string
    {
        return <<<'SQL'
SELECT A.[QuarantineId]
INTO #Docs
FROM [inventory].[QuarantineHeader] A WITH (NOLOCK)
WHERE A.TenantId = @TenantId
	AND A.OrgId = @OrgId
	AND A.DocStatus = 3
	AND A.PostedDate >= @FromDate
	AND A.PostedDate <= @ToDate
GROUP BY A.[QuarantineId]
CREATE UNIQUE CLUSTERED INDEX ix_docs ON #Docs(QuarantineId)

SELECT A.TenantId
	,A.RefId
	,A.DocId
	,A.LineId
	,A.ProductId
	,A.WarehouseId
	,A.BatchNo
	,A.VVMId
	,A.ExpiryDate
	,A.ProgrammeId
	,K.[DonorCode] AS 'Programme Code'
	,K.[Description] AS 'Programme Name'
INTO #SerialBatchTran
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
LEFT JOIN [purchase].[Donor] K WITH (NOLOCK)
	ON A.TenantId = K.TenantId
	AND A.ProgrammeId = K.DonorId
WHERE A.TenantId = @TenantId
	AND A.DocType = 1265
	AND A.DocId IN (SELECT QuarantineId FROM #Docs)
GROUP BY A.TenantId
	,A.RefId
	,A.DocId
	,A.LineId
	,A.ProductId
	,A.WarehouseId
	,A.BatchNo
	,A.VVMId
	,A.ExpiryDate
	,A.ProgrammeId
	,K.[DonorCode]
	,K.[Description]
CREATE NONCLUSTERED INDEX idx_nc_SerialBatchTranId
ON #SerialBatchTran(TenantId, DocId, ProductId, LineId)

SELECT X.[SeqId], X.[ProductId], X.DocId, X.DocNo, X.[ReferenceDoc], X.RefLineId
INTO #TempSourceDocList
FROM (
	SELECT SRD.[SeqId], SRD.[ProductId]
		,CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END AS 'DocId'
		,CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END AS 'DocNo'
		,SRD.[ReferenceDoc], SRD.RefLineId
	FROM [inventory].[StockRefNoDetails] SRD WITH (NOLOCK)
	WHERE SRD.[TenantId] = @TenantId
		AND SRD.[SeqId] IN (SELECT RefId FROM #SerialBatchTran)

	UNION ALL

	SELECT SRD.[SeqId], SRD.[ProductId]
		,CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END AS 'DocId'
		,CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END AS 'DocNo'
		,SRD.[ReferenceDoc], SRD.RefLineId
	FROM [inventory].[StockRefNoDetailsHistory] SRD WITH (NOLOCK)
	WHERE SRD.[TenantId] = @TenantId
		AND SRD.[SeqId] IN (SELECT RefId FROM #SerialBatchTran)
) X
GROUP BY X.[SeqId], X.[ProductId], X.DocId, X.DocNo, X.[ReferenceDoc], X.RefLineId
CREATE NONCLUSTERED INDEX idx_nc_TempSourceDocList ON #TempSourceDocList(SeqId)
SQL;
    }

    private static function online(): string
    {
        return <<<'SQL'
		SELECT A.[QuarantineId]
			,A.[QuarantineNo]
			,DATEADD(MINUTE, @TimeOffset, A.[QuarantineDate]) AS 'QuarantineDate'
			,A.[PostOrgId]
			,B.[OrgCode] AS 'PostOrgCode'
			,B.[EngOrgName] AS 'PostOrgName'
			,A.[RefDocNo]
			,A.[DueDate]
			,A.[PostedDate]
			,A.[Description]
			,C.[ProductId]
			,D.[ProductCode]
			,D.[ProductDesc]
			,K.[ListValue] AS 'UOM'
			,D.[ProductGroupId]
			,E.ListValue AS 'ProductGroup'
			,C.[ManufacturerId]
			,ISNULL(F.[ManufacturerCode], '') AS 'ManufacturerCode'
			,ISNULL(F.[ManufacturerName], '') AS 'ManufacturerName'
			,ISNULL(G.[BatchNo], '') AS 'BatchNo'
			,G.[ExpiryDate]
			,ISNULL(G.[VVMId], 0) AS 'VVMId'
			,ISNULL(H.[ListValue], '') AS 'VVMStage'
			,C.[Qty]
			,C.[BinExpiryInfo]
			,C.[Description] AS 'Remarks'
			,C.[WarehouseId]
			,I.[WarehouseCode]
			,I.[WarehouseName]
			,C.[QuarantineReasonId]
			,J.[AdjustmentReason] AS 'DisposeReason'
			,O.[ProvinceId] AS 'ProvinceId'
			,O.[ProvinceEng] AS 'Province'
			,O.[DistrictId] AS 'DistrictId'
			,O.[DistrictEng] AS 'District'
			,O.[LLGId] AS 'LLGId'
			,O.[LLGEng] AS 'LLG'
			,O.[SDPId] AS 'SDPId'
			,O.[SDPEng] AS 'SDP'
			,HFT.ListValue AS 'HealthFacilityType'
			,A.[QuarantineDateBS] AS 'QuarantineDateNP'
			,G.ProgrammeId
			,G.[Programme Code]
			,G.[Programme Name]
			,ISNULL(REF.DocNo, 'N/A') AS 'SourceDocRefDocNo_1'
			,ISNULL(REF.ReferenceDoc, 'N/A') AS 'SourceDocRefDocNo_2'
		FROM [inventory].[QuarantineHeader] A WITH (NOLOCK)
			INNER JOIN [inventory].[QuarantineDetail] C WITH (NOLOCK)
				ON A.TenantId = @TenantId
				AND A.OrgId = @OrgId
				AND A.DocStatus = 3
				AND A.PostedDate >= @FromDate
				AND A.PostedDate <= @ToDate
				AND A.TenantId = C.TenantId
				AND A.QuarantineId = C.QuarantineId
			INNER JOIN [org].[Organization] B WITH (NOLOCK)
				ON A.TenantId = B.TenantId
				AND A.PostOrgId = B.OrgId
			INNER JOIN [inventory].[Product] D WITH (NOLOCK)
				ON A.TenantId = D.TenantId
				AND C.ProductId = D.ProductId
			INNER JOIN [system].[ListValue] E
				ON E.ListId = 27
				AND D.TenantId = E.TenantId
				AND D.OrgId = E.OrgId
				AND D.ProductGroupId = E.ListValueId
			INNER JOIN [inventory].[Warehouse] I WITH (NOLOCK)
				ON A.TenantId = I.TenantId
				AND I.IsQuarantine = 1
				AND I.DocStatus = 3
				AND C.QuarantineWarehouseId = I.WarehouseId
			INNER JOIN [org].[OrganizationHierarchy] O WITH (NOLOCK)
				ON A.TenantId = O.TenantId
				AND I.BusinessUnitId = O.OrgId
			INNER JOIN [system].[ListValue] K
				ON A.TenantId = K.TenantId
				AND D.OrgId = K.OrgId
				AND K.ListId = 88
				AND D.UOMId = K.ListValueId
			INNER JOIN #SerialBatchTran G
				ON G.TenantId = A.TenantId
				AND G.DocId = C.QuarantineId
				AND G.ProductId = C.ProductId
				AND G.WarehouseId = C.WarehouseId
				AND G.LineId = C.LineId
			INNER JOIN [system].[ListValue] HFT
				ON B.TenantId = HFT.TenantId
				AND HFT.OrgId = @OrgId
				AND B.HealthFacilityId = HFT.ListValueId
				AND HFT.ListId = 117
			LEFT OUTER JOIN [inventory].[ProductManufacturer] F WITH (NOLOCK)
				ON A.TenantId = F.TenantId
				AND C.ManufacturerId = F.ManufacturerId
			LEFT OUTER JOIN [system].[ListValue] H
				ON H.TenantId = @TenantId
				AND H.OrgId = @OrgId
				AND H.ListId = 122
				AND G.VVMId = H.ListValueId
			LEFT OUTER JOIN [inventory].[StockAdjustmentReasonHeader] J WITH (NOLOCK)
				ON C.TenantId = J.TenantId
				AND C.QuarantineReasonId = J.ReasonId
			LEFT JOIN #TempSourceDocList REF
				ON G.RefId = REF.SeqId
		GROUP BY A.[QuarantineId]
			,A.[QuarantineNo]
			,A.[QuarantineDate]
			,A.[PostOrgId]
			,B.[OrgCode]
			,B.[EngOrgName]
			,A.[RefDocNo]
			,A.[DueDate]
			,A.[PostedDate]
			,A.[Description]
			,C.[ProductId]
			,D.[ProductCode]
			,D.[ProductDesc]
			,K.[ListValue]
			,D.[ProductGroupId]
			,E.ListValue
			,C.[ManufacturerId]
			,ISNULL(F.[ManufacturerCode], '')
			,ISNULL(F.[ManufacturerName], '')
			,ISNULL(G.[BatchNo], '')
			,G.[ExpiryDate]
			,ISNULL(G.[VVMId], 0)
			,ISNULL(H.[ListValue], '')
			,C.[Qty]
			,C.[BinExpiryInfo]
			,C.[Description]
			,C.[WarehouseId]
			,I.[WarehouseCode]
			,I.[WarehouseName]
			,C.[QuarantineReasonId]
			,J.[AdjustmentReason]
			,O.[ProvinceId]
			,O.[ProvinceEng]
			,O.[DistrictId]
			,O.[DistrictEng]
			,O.[LLGId]
			,O.[LLGEng]
			,O.[SDPId]
			,O.[SDPEng]
			,HFT.ListValue
			,A.[QuarantineDateBS]
			,G.ProgrammeId
			,G.[Programme Code]
			,G.[Programme Name]
			,ISNULL(REF.DocNo, 'N/A')
			,ISNULL(REF.ReferenceDoc, 'N/A')
SQL;
    }

    private static function mobileOffline(): string
    {
        return <<<'SQL'
		SELECT A.[QuarantineId]
			,A.[QuarantineNo]
			,DATEADD(MINUTE, @TimeOffset, CAST(A.[QuarantineDate] AS DATETIME)) AS 'QuarantineDate'
			,A.[PostOrgId]
			,A.[OrgCode] AS 'PostOrgCode'
			,A.[PostOrgName] AS 'PostOrgName'
			,'' AS 'RefDocNo'
			,DATEADD(MINUTE, @TimeOffset, CAST(A.[QuarantineDate] AS DATETIME)) AS 'DueDate'
			,A.[PostedDate]
			,A.[Remark] AS 'Remarks'
			,A.[ProductId]
			,A.[ProductCode]
			,A.[ProductDesc]
			,A.UOM
			,A.[ProductGroupId]
			,A.ProductGroup AS 'ProductGroup'
			,A.[ManufacturerId]
			,A.ManufacturerCode
			,A.ManufacturerName
			,A.BatchNo
			,CAST(A.[ExpiryDate] AS DATETIME) AS 'ExpiryDate'
			,A.VVMId
			,A.VVMStage
			,A.[Quantity] AS 'Qty'
			,A.[binExpiryInfo] AS 'BinExpiryInfo'
			,A.Remark AS 'Remarks'
			,A.[WarehouseId]
			,A.[WHCode] AS 'WarehouseCode'
			,A.[WarehouseName]
			,A.[QuarantineResonId] AS 'QuarantineReasonId'
			,A.AdjustmentReason AS 'DisposeReason'
			,A.ProvinceId
			,A.Province
			,A.DistrictId
			,A.District
			,A.LLGId
			,A.LLG
			,A.SDPId
			,A.SDP
			,HFT.ListValue AS 'HealthFacilityType'
			,A.[NPQuarantineDate] AS 'QuarantineDateNP'
			,A.ProgrammeId
			,A.[Programme Code]
			,A.[Programme Name]
			,'' AS 'SourceDocRefDocNo_1'
			,'' AS 'SourceDocRefDocNo_2'
		FROM [schedule].[StockQuarantineDetailReportMobileOffline] A WITH (NOLOCK)
		INNER JOIN [system].[ListValue] HFT
			ON A.TenantId = @TenantId
			AND A.TenantId = HFT.TenantId
			AND HFT.OrgId = @OrgId
			AND A.HealthFacilityId = HFT.ListValueId
			AND HFT.ListId = 117
		GROUP BY A.[QuarantineId]
			,A.[QuarantineNo]
			,A.[QuarantineDate]
			,A.[PostOrgId]
			,A.[OrgCode]
			,A.[PostOrgName]
			,A.[PostedDate]
			,A.[Remark]
			,A.[ProductId]
			,A.[ProductCode]
			,A.[ProductDesc]
			,A.UOM
			,A.[ProductGroupId]
			,A.ProductGroup
			,A.[ManufacturerId]
			,A.ManufacturerCode
			,A.ManufacturerName
			,A.BatchNo
			,CAST(A.[ExpiryDate] AS DATETIME)
			,A.VVMId
			,A.VVMStage
			,A.[Quantity]
			,A.[binExpiryInfo]
			,A.Remark
			,A.[WarehouseId]
			,A.[WHCode]
			,A.[WarehouseName]
			,A.[QuarantineResonId]
			,A.AdjustmentReason
			,A.ProvinceId
			,A.Province
			,A.DistrictId
			,A.District
			,A.LLGId
			,A.LLG
			,A.SDPId
			,A.SDP
			,HFT.ListValue
			,A.[NPQuarantineDate]
			,A.ProgrammeId
			,A.[Programme Code]
			,A.[Programme Name]
SQL;
    }
}
