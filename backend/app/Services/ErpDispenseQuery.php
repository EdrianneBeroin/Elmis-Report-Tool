<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpDispenseQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY X.[Dispense No], X.[ProductCode], X.[Batch No]';

    public static function run(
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

        $scope = '';
        foreach ([
            'ProductId' => $productIds,
            'WarehouseId' => $warehouseIds,
            'ProvinceId' => $provinceIds,
        ] as $column => $ids) {
            $list = self::intList($ids);
            if ($list !== '') {
                $scope .= "\n   AND X.[{$column}] IN ({$list})";
            }
        }

        $innerScope = '';
        $refScope = '';
        foreach ([
            'W.WarehouseId' => $warehouseIds,
            'S.ProductId' => $productIds,
            'XZ.ProvinceId' => $provinceIds,
        ] as $column => $ids) {
            $list = self::intList($ids);
            if ($list !== '') {
                $innerScope .= "\n\tAND {$column} IN ({$list})";
            }
        }
        $warehouseList = self::intList($warehouseIds);
        if ($warehouseList !== '') {
            $refScope .= "\n\tAND R.WarehouseId IN ({$warehouseList})";
        }
        $productList = self::intList($productIds);
        if ($productList !== '') {
            $refScope .= "\n\tAND R.ProductId IN ({$productList})";
        }

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = $perPage > 0 ? "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY" : '';

        $sql = $declarations
            ."\n\n".str_replace('/*REFSCOPE*/', $refScope, self::temporaryTables())
            ."\n\nSELECT X.*{$totalColumn}\nFROM (\n".str_replace('/*SCOPE*/', $innerScope, self::inner())."\n) X\nWHERE 1 = 1{$scope}\n"
            .self::ORDER_BY
            .$paging
            ."\n\nDROP TABLE #TempListValue\nDROP TABLE #TempPatient\nDROP TABLE #TempDocs\nDROP TABLE #TempSourceDocList";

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

    private static function temporaryTables(): string
    {
        return <<<'SQL'
SELECT *
INTO #TempListValue
FROM
(
	SELECT 0 AS 'TenantId',0 AS 'OrgId', 0 AS 'ListId', 0 AS 'ListValueId','' AS 'ListValue'
	UNION ALL
	SELECT A.TenantId, A.OrgId, A.ListId, A.ListValueId, A.ListValue
	FROM [system].[ListValue] A
	WHERE A.TenantId = @TenantId
		AND A.OrgId = @OrgId
		AND A.ListId IN (88,122,27)
) X
CREATE UNIQUE CLUSTERED INDEX idx_uc_listvalueId
ON #TempListValue(TenantId, OrgId, ListId, ListValueId)

SELECT DISTINCT A.DocId, R.RefId
INTO #TempDocs
FROM [common].[TransactionHeader] A WITH (NOLOCK)
	INNER JOIN [common].[TransactionDetail] R WITH (NOLOCK)
		ON A.TenantId = R.TenantId
			AND A.DocId = R.DocId
WHERE A.TenantId = @TenantId
	AND A.OrgId = @OrgId
	AND A.DocType = 1281
	AND A.[ProcessId] <> 116
	AND A.PostedDate >= @FromDate
	AND A.PostedDate <= @ToDate
	AND A.PeriodId = CASE WHEN (@PeriodId = 0) THEN A.PeriodId ELSE @PeriodId END/*REFSCOPE*/
CREATE CLUSTERED INDEX ix_docs ON #TempDocs (DocId)

SELECT *
INTO #TempPatient
FROM
(
	SELECT 0 AS 'TenantId',0 AS 'DocId', '' AS 'Type' , '' AS 'Description', '' AS 'PatientId'
	UNION ALL
	SELECT A.TenantId, A.DocId, CASE WHEN JSON_VALUE(A.PatientDetail,'$.Type') = 1 THEN 'Patient' WHEN JSON_VALUE(A.PatientDetail,'$.Type') = 2 THEN 'Laboratory' WHEN JSON_VALUE(A.PatientDetail,'$.Type') = 3 THEN 'Other' END, ISNULL(JSON_VALUE(A.PatientDetail,'$.Description'), '') AS 'Description', ISNULL(JSON_VALUE(A.PatientDetail,'$.PatientID'), '') AS 'PatientId'
	FROM [common].[TransactionHeader] A
	WHERE A.TenantId = @TenantId
		AND A.OrgId = @OrgId
		AND A.DocType = 1281
		AND A.DocId IN (SELECT DocId FROM #TempDocs)
		AND JSON_VALUE (A.PatientDetail, '$.Type') IN (1,2,3)
) X
CREATE UNIQUE CLUSTERED INDEX idx_uc_docId
ON #TempPatient(TenantId, DocId)

SELECT X.[SeqId], X.[ProductId],X.DocId,X.DocNo,X.[ReferenceDoc],X.RefLineId
INTO #TempSourceDocList
FROM (
	SELECT SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END 'DocId', CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END 'DocNo', SRD.[ReferenceDoc],SRD.RefLineId
	FROM [inventory].[StockRefNoDetails] SRD WITH (NOLOCK)
	WHERE SRD.[TenantId] = @TenantId
		AND (SRD.[DocId] IN (SELECT RefId FROM #TempDocs WHERE RefId > 0) OR SRD.[RefDocId] IN (SELECT RefId FROM #TempDocs WHERE RefId > 0))
	GROUP BY SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END, CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END, SRD.[ReferenceDoc],SRD.RefLineId

	UNION ALL

	SELECT SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END 'DocId', CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END 'DocNo', SRD.[ReferenceDoc],SRD.RefLineId
	FROM [inventory].[StockRefNoDetailsHistory] SRD WITH (NOLOCK)
	WHERE SRD.[TenantId] = @TenantId
		AND (SRD.[DocId] IN (SELECT RefId FROM #TempDocs WHERE RefId > 0) OR SRD.[RefDocId] IN (SELECT RefId FROM #TempDocs WHERE RefId > 0))
	GROUP BY SRD.[SeqId], SRD.[ProductId], CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocId] ELSE SRD.[DocId] END, CASE WHEN (SRD.[DocType] = 1063 OR (SRD.[DocType] = 1045 AND SRD.[RefDocId] > 0)) THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END, SRD.[ReferenceDoc],SRD.RefLineId
)X
GROUP BY X.[SeqId], X.[ProductId],X.DocId,X.DocNo,X.[ReferenceDoc],X.RefLineId

CREATE CLUSTERED INDEX ix_opt_sdl ON #TempSourceDocList (DocId, ProductId)
SQL;
    }

    private static function inner(): string
    {
        return <<<'SQL'
SELECT	A.DocId
	,A.DocNo AS 'Dispense No'
	,DATEADD(MINUTE, @TimeOffset, A.DocDate) AS 'Dispense Date'
	,A.PostedDate AS 'Posted Date'
	,W.BusinessUnitId AS 'PostOrgId'
	,B.OrgCode AS 'Post Business Unit Code'
	,B.EngOrgName AS 'Post Business Unit Name'
	,W.WarehouseId
	,W.WarehouseCode
	,W.WarehouseName
	,S.ProductId
	,S.ProductCode
	,S.ProductDesc
	,T.ListValue AS ProductGroup
	,Z.ListValue AS 'UOM'
	,SUM(ISNULL(ABS(D.Qty), 0)) AS 'Dispense Quantity'
	,D.BatchNo AS 'Batch No'
	,D.[ExpiryDate] AS 'Expiry Date'
	,ISNULL(L.ListValue, 'N/A') AS 'VVM Stage'
	,ISNULL(R.UnitPrice, 'N/A') AS 'Sales Price'
	,U.Type
	,U.Description AS 'Description'
	,U.PatientId
	,XZ.[LLGId] AS 'LLGId'
	,XZ.[ProvinceId] AS 'ProvinceId'
	,XZ.[DistrictId] AS 'DistrictId'
	,XZ.[SDPId] AS 'SDPId'
	,XZ.ProvinceEng AS 'Province'
	,XZ.DistrictEng AS 'District'
	,XZ.LLGEng AS 'LLG'
	,XZ.SDPEng AS 'SDP'
	,ISNULL(R.[PatientCount],0) AS 'PatientCount'
	,ISNULL(R.RefId,0) AS 'SourceDocId'
	,X.[SourceDocumentNo]
	,B.HealthFacilityId AS 'HealthFacilityTypeId'
	,HF.ListValue AS 'HealthFacilityType'
	,PRO.DonorCode AS 'ProgrammeCode'
	,PRO.[Description] AS 'ProgrammeName'
	,A.DocStatus AS 'DocStatusId'
	,DS.ListValue AS 'DocStatus'
FROM [common].[TransactionHeader] A WITH (NOLOCK)
	INNER JOIN [common].[TransactionDetail] R WITH (NOLOCK)
		ON A.TenantId = @TenantId
			AND A.OrgId = @OrgId
			AND A.DocType = 1281
			AND A.[ProcessId] <> 116
			AND A.PostedDate >= @FromDate
			AND A.PostedDate <= @ToDate
			AND A.PeriodId = CASE WHEN (@PeriodId = 0) THEN A.PeriodId ELSE @PeriodId END
			AND A.TenantId = R.TenantId
			AND A.DocId = R.DocId
	INNER JOIN [inventory].[Warehouse] W WITH (NOLOCK)
		ON R.TenantId = W.TenantId
			AND R.WarehouseId = W.WarehouseId
	INNER JOIN [org].[Organization] B WITH (NOLOCK)
		ON A.TenantId = B.TenantId
			AND W.BusinessUnitId = B.OrgId
	INNER JOIN [inventory].[Product] S WITH (NOLOCK)
		ON R.TenantId = S.TenantId
			AND S.OrgId = @OrgId
			AND R.ProductId = S.ProductId
	INNER JOIN #TempListValue T
		ON S.ProductGroupId = T.ListValueId
			AND T.ListId = 27
	INNER JOIN #TempPatient U
		ON A.TenantId = U.TenantId
		AND A.DocId = U.DocId
	INNER JOIN [org].[OrganizationHierarchy] XZ WITH (NOLOCK)
		ON A.TenantId = XZ.TenantId
		AND W.BusinessUnitId = XZ.OrgId
	INNER JOIN [system].ListValue HF WITH (NOLOCK)
		ON A.TenantId = HF.TenantId
			AND A.OrgId = HF.OrgId
			AND B.HealthFacilityId = HF.ListValueId
			AND HF.ListId = 117
	INNER JOIN [system].[ListValue] DS
		ON A.TenantId = DS.TenantId
		AND A.OrgId = DS.OrgId
		AND DS.ListId = 10
		AND A.DocStatus = DS.ListValueId
	LEFT JOIN [purchase].[Donor] PRO WITH (NOLOCK)
		ON A.TenantId = PRO.TenantId
			AND R.ProgrammeId = PRO.DonorId
			AND PRO.DocType = 1280
	LEFT OUTER JOIN #TempListValue Z
		ON S.UOMId = Z.ListValueId
			AND Z.ListId = 88
	LEFT OUTER JOIN
	(
		SELECT DD.TenantId, DD.DocId, DD.LineId, DD.ProductId, DD.BatchNo, SUM(DD.Qty) AS 'Qty', DD.ExpiryDate, DD.VVMId, DD.ProgrammeId
		FROM [inventory].[SerialBatchTransaction] DD WITH (NOLOCK)
		WHERE DD.[TenantId] = @TenantId
			AND DD.[DocId] IN (SELECT DocId FROM #TempDocs)
		GROUP BY DD.TenantId, DD.DocId, DD.LineId, DD.ProductId, DD.BatchNo, DD.ExpiryDate, DD.VVMId, DD.ProgrammeId
	)D
		ON R.TenantId = D.TenantId
			AND R.DocId = D.DocId
			AND R.LineId = D.LineId
			AND R.ProductId = D.ProductId
	LEFT OUTER JOIN #TempListValue L
		ON D.VVMId = L.ListValueId
			AND L.ListId = 122
	LEFT JOIN
	(
		SELECT SDL.DocId, SDL.ProductId, CASE WHEN SDL.[ReferenceDoc] IS NOT NULL AND SDL.[ReferenceDoc] != '' THEN ISNULL(SDL.[ReferenceDoc], '') ELSE ISNULL(SDL.[DocNo], '') END AS 'SourceDocumentNo'
		FROM #TempSourceDocList SDL
		GROUP BY SDL.DocId, SDL.ProductId, CASE WHEN SDL.[ReferenceDoc] IS NOT NULL AND SDL.[ReferenceDoc] != '' THEN ISNULL(SDL.[ReferenceDoc], '') ELSE ISNULL(SDL.[DocNo], '') END
	) X
		ON R.RefId = X.DocId
		AND R.ProductId = X.ProductId
	WHERE 1 = 1/*SCOPE*/
	GROUP BY A.DocId
		,A.DocNo
		,DATEADD(MINUTE, @TimeOffset, A.DocDate)
		,A.PostedDate
		,W.BusinessUnitId
		,B.OrgCode
		,B.EngOrgName
		,W.WarehouseId
		,W.WarehouseCode
		,W.WarehouseName
		,S.ProductId
		,S.ProductCode
		,S.ProductDesc
		,T.ListValue
		,Z.ListValue
		,D.BatchNo
		,D.[ExpiryDate]
		,ISNULL(L.ListValue, 'N/A')
		,ISNULL(R.UnitPrice, 'N/A')
		,U.Type
		,U.Description
		,U.PatientId
		,XZ.[LLGId]
		,XZ.[ProvinceId]
		,XZ.[DistrictId]
		,XZ.[SDPId]
		,XZ.ProvinceEng
		,XZ.DistrictEng
		,XZ.LLGEng
		,XZ.SDPEng
		,ISNULL(R.[PatientCount],0)
		,R.RefId
		,X.[SourceDocumentNo]
		,B.HealthFacilityId
		,HF.ListValue
		,PRO.DonorCode
		,PRO.[Description]
		,A.DocStatus
		,DS.ListValue

	UNION ALL

	SELECT OD.DocId
		,OD.dispenseNo AS 'Dispense No'
		,DATEADD(MINUTE, @TimeOffset, OD.documentDate) AS 'Dispense Date'
		,OD.createdAt AS 'Posted Date'
		,W.BusinessUnitId AS 'PostOrgId'
		,B.OrgCode AS 'Post Business Unit Code'
		,B.EngOrgName AS 'Post Business Unit Name'
		,W.WarehouseId
		,W.WarehouseCode
		,W.WarehouseName
		,S.ProductId
		,S.ProductCode
		,S.ProductDesc
		,T.ListValue AS 'ProductGroup'
		,Z.ListValue AS 'UOM'
		,ISNULL(ABS(DP.quantity), 0) AS 'Dispense Quantity'
		,'N\A' AS 'Batch No'
		,'01/01/1773 00:00:00' AS 'Expiry Date'
		,'N\A' AS 'VVM Stage'
		,0 AS 'Sales Price'
		,'N\A'  AS 'Type'
		,ISNULL(OD.[description],'N\A') AS 'Description'
		,ISNULL(OD.patientId,'N\A') AS 'PatientId'
		,XZ.[LLGId] AS 'LLGId'
		,XZ.[ProvinceId] AS 'ProvinceId'
		,XZ.[DistrictId] AS 'DistrictId'
		,XZ.[SDPId] AS 'SDPId'
		,XZ.ProvinceEng AS 'Province'
		,XZ.DistrictEng AS 'District'
		,XZ.LLGEng AS 'LLG'
		,XZ.SDPEng AS 'SDP'
		,0 AS 'PatientCount'
		,0 AS 'SourceDocId'
		,'' AS 'SourceDocumentNo'
		,B.HealthFacilityId AS 'HealthFacilityTypeId'
		,HF.ListValue AS 'HealthFacilityType'
		,'' AS 'ProgrammeCode'
		,'' AS 'ProgrammeName'
		,0 AS 'DocStatusId'
		,'' AS 'DocStatus'
FROM [offline].[Dispenses] OD WITH (NOLOCK)
	INNER JOIN [inventory].[Warehouse] W WITH (NOLOCK)
		ON OD.TenantId = @TenantId
			AND OD.WarehouseId = W.WarehouseId
			AND OD.updatedAt >= @FromDate
			AND OD.updatedAt <= @ToDate
	INNER JOIN [org].[Organization] B WITH (NOLOCK)
		ON OD.TenantId = B.TenantId
			AND W.BusinessUnitId = B.OrgId
	INNER JOIN [inventory].[Product] S WITH (NOLOCK)
		ON OD.TenantId = S.TenantId
			AND S.OrgId = @OrgId
	LEFT OUTER JOIN #TempListValue Z
			ON S.UOMId = Z.ListValueId
			AND Z.ListId = 88
	INNER JOIN [offline].[DispenseProducts] DP WITH (NOLOCK)
		ON OD.TenantId = DP.TenantId
			AND OD.DocId = DP.DocId
			AND S.ProductId = DP.ProductId
	INNER JOIN #TempListValue T
		ON S.ProductGroupId = T.ListValueId
			AND T.ListId = 27
	INNER JOIN [org].[OrganizationHierarchy] XZ WITH (NOLOCK)
		ON OD.TenantId = XZ.TenantId
			AND W.BusinessUnitId = XZ.OrgId
	INNER JOIN [system].ListValue HF WITH (NOLOCK)
		ON B.TenantId = HF.TenantId
			AND HF.OrgId = @OrgId
			AND B.HealthFacilityId = HF.ListValueId
			AND HF.ListId = 117
WHERE 1 = 1/*SCOPE*/
SQL;
    }
}
