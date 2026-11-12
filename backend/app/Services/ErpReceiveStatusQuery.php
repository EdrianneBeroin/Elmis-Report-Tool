<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpReceiveStatusQuery
{
    public const PENDING = 'pending';

    public const DETAILED = 'detailed';

    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY X.[RequessionDesDate], X.[RequessionDesNo], X.[ProductCode], X.[LineId], X.[Commodity Received No], X.[HAFANo], X.[DhakilaNo], X.[TransactionCreatedWarehouse], X.[ReceivedQty], X.[RequestedQty]';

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

        $warehouseList = self::intList($warehouseIds);
        $provinceList = self::intList($provinceIds);
        $reqScope = '';
        if ($warehouseList !== '') {
            $reqScope .= "\n\tAND (H.DocId IN (SELECT A.RefDocId FROM [common].[TransactionDetail] A WITH (NOLOCK) INNER JOIN [common].[TransactionHeader] B WITH (NOLOCK) ON A.TenantId = B.TenantId AND A.DocId = B.DocId AND B.DocType = 1097 AND B.DocStatus = 3 WHERE A.TenantId = @TenantId AND A.WarehouseId IN ({$warehouseList}))"
                ."\n\t\tOR H.DocNo IN (SELECT B.External_Document_No FROM [navision].[OutboundShipmentTask] B WITH (NOLOCK) WHERE B.TenantId = @TenantId AND B.WarehouseId IN ({$warehouseList})))";
        }
        if ($provinceList !== '') {
            $reqScope .= "\n\tAND H.PostOrgId IN (SELECT T.OrgId FROM [org].[OrganizationHierarchy] T WITH (NOLOCK) WHERE T.TenantId = @TenantId AND T.ProvinceId IN ({$provinceList}))";
        }
        $issueWarehouseScope = $warehouseList !== '' ? "\nWHERE Id IN ({$warehouseList})" : '';

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = $perPage > 0 ? "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY" : '';
        $inner = $variant === self::DETAILED ? self::detailed() : self::pending();

        $sql = $declarations
            ."\n\n".self::temporaryTables($variant, $reqScope, $issueWarehouseScope)
            .($variant === self::DETAILED ? '' : self::pendingStaging())
            ."\n\nSELECT X.*{$totalColumn}\nFROM (\n".$inner."\n) X\nWHERE 1 = 1{$scope}\n"
            .self::ORDER_BY
            .$paging
            ."\n\nDROP TABLE #TempWarehouse"
            .($variant === self::DETAILED ? '' : "\nDROP TABLE #TempIssueWarehouse\nDROP TABLE #ReqDocs\nDROP TABLE #TempIssueRecDocList\nDROP TABLE #ISS\nDROP TABLE #Rec");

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

    private static function temporaryTables(string $variant, string $reqScope, string $issueWarehouseScope): string
    {
        $warehouses = <<<'SQL'
SELECT *
INTO #TempWarehouse
FROM
(
	SELECT 0 AS 'Id', '' AS 'Code', '' AS 'Name', 0 AS 'BusinessUnitId'
	UNION ALL
	SELECT A.[WarehouseId], A.[WarehouseCode], A.[WarehouseName], A.BusinessUnitId
	FROM [inventory].[Warehouse] A WITH (NOLOCK)
	WHERE A.TenantId = @TenantId
		AND A.DocStatus = 3
		AND A.[Status] = 2
		AND A.IsQuarantine = 0
) X
CREATE UNIQUE CLUSTERED INDEX idx_uc_warehouseid
ON #TempWarehouse(Id)
SQL;

        if ($variant === self::DETAILED) {
            return $warehouses;
        }

        $requisitions = <<<'SQL'

SELECT *
INTO #TempIssueWarehouse
FROM #TempWarehouse/*ISSUEWAREHOUSE*/
CREATE UNIQUE CLUSTERED INDEX idx_uc_issuewarehouseid
ON #TempIssueWarehouse(Id)

SELECT H.DocId
INTO #ReqDocs
FROM [common].[TransactionHeader] H WITH (NOLOCK)
WHERE H.TenantId = @TenantId
	AND H.DocType = 1109
	AND H.ProcessId <> 123
	AND H.DocStatus NOT IN (1,2,4,9)
	AND H.PostedDate >= @FromDate
	AND H.PostedDate <= DATEADD(MINUTE, @TimeOffset, @ToDate)/*REQSCOPE*/
CREATE UNIQUE CLUSTERED INDEX ix_reqdocs ON #ReqDocs(DocId)

SELECT A.DocId, A.DocType, A.DocNo, B.RefDocNo, B.BaseDocNo, B.BaseDocId, A.DocDate
INTO #TempIssueRecDocList
FROM [common].TransactionHeader A WITH (NOLOCK)
INNER JOIN [common].Transactiondetail B WITH (NOLOCK)
	ON A.TenantId = @TenantId
	AND A.BaseDocType = 1109
	AND A.ProcessId IN (9,113,120,121,122)
	AND A.DocStatus NOT IN (1,2,4,9)
	AND A.TenantId = B.TenantId
	AND A.DocId = B.DocId
WHERE B.BaseDocId IN (SELECT DocId FROM #ReqDocs)
GROUP BY A.DocId, A.DocType, A.DocNo, B.RefDocNo, B.BaseDocNo, B.BaseDocId, A.DocDate
SQL;

        return $warehouses.str_replace(
            ['/*ISSUEWAREHOUSE*/', '/*REQSCOPE*/'],
            [$issueWarehouseScope, $reqScope],
            $requisitions,
        );
    }

    private static function pendingStaging(): string
    {
        return <<<'SQL'

SELECT *
INTO #ISS
FROM (
						SELECT A.TenantId,A.RefDocId,CONCAT(F.Code,' [',F.[Name],']') AS 'IssuingWarehouse',ISNULL(B.[DocDate],0) AS 'HAFADate',B.DocNo AS 'HAFANo',A.DocId AS 'IssueId',F.BusinessUnitId AS 'BusinessUnitId',F.Id AS 'WarehouseId',F.Code AS 'WarehouseCode',F.[Name] AS 'WarehouseName', A.ProductId,A.RefLineId,A.RefDocNo
						FROM common.TransactionDetail A WITH (NOLOCK)
						INNER JOIN common.TransactionHeader B WITH (NOLOCK)
							ON A.TenantId = B.TenantId
							AND A.DocId = B.DocId
							AND B.DocType =1097
							AND B.DocStatus = 3
						INNER JOIN #TempIssueWarehouse F
							ON A.WarehouseId = F.Id
						WHERE A.TenantId = @TenantId
						GROUP BY A.TenantId
								,A.RefDocId
								,A.RefLineId
								,A.RefDocNo
								,ISNULL(B.[DocDate],0)
								,B.DocNo
								,A.DocId
								,F.BusinessUnitId
								,F.Id
								,F.Code
								,F.[Name]
								,A.ProductId

							UNION ALL

							SELECT A.TenantId,NRH.DocId AS 'RefDocId',CONCAT(F.Code,' [',F.[Name],']') AS 'IssuingWarehouse',ISNULL(B.[DocDate],0) AS 'HAFADate',B.DocNo AS 'HAFANo',A.ShipmentId AS 'IssueId',F.BusinessUnitId AS 'BusinessUnitId',F.Id AS 'WarehouseId',F.Code AS 'WarehouseCode',F.[Name] AS 'WarehouseName', A.ELMISProductId AS 'ProductId',NRD.LineId AS 'RefLineId',NRH.DocNo AS 'RefDocNo'
							FROM navision.OutboundShipmentTaskDetail A WITH (NOLOCK)
							INNER JOIN navision.OutboundShipmentTask B WITH (NOLOCK)
								ON A.TenantId = @TenantId
								AND A.TenantId = B.TenantId
								AND A.ShipmentId = B.ShipmentId
							INNER JOIN #TempIssueWarehouse F
								ON B.WarehouseId = F.Id
							INNER JOIN common.TransactionHeader NRH WITH(NOLOCK)
								ON A.TenantId = NRH.TenantId
								AND B.External_Document_No = NRH.DocNo
								AND NRH.DocStatus NOT IN (1,4)
							INNER JOIN common.TransactionDetail NRD WITH(NOLOCK)
								ON A.TenantId = NRD.TenantId
								AND NRH.DocId = NRD.DocId
								AND A.ELMISProductId = NRD.ProductId
								AND A.LineId = NRD.LineId
							GROUP BY A.TenantId
									,NRH.DocId
									,NRD.LineId
									,NRH.DocNo
									,ISNULL(B.[DocDate],0)
									,B.DocNo
									,A.ShipmentId
									,F.BusinessUnitId
									,F.Id
									,F.Code
									,F.[Name]
									,A.ELMISProductId
) Z
WHERE Z.RefDocId IN (SELECT DocId FROM #ReqDocs)
CREATE CLUSTERED INDEX ix_iss ON #ISS (RefDocId, ProductId, RefLineId)

SELECT *
INTO #Rec
FROM (
						   SELECT 0 AS 'TenantId',0  AS 'RefDocId','' AS 'RecievingWarehouse','1753-01-01' AS 'DhakilaDate','' AS 'DhakilaNo',0 AS 'IssueId',0 AS 'DocStatus', 0 AS 'ReceivedQty', 0 AS 'ProductId', 0 AS 'ReqId', 1 AS 'Mode'
						   UNION ALL

						   SELECT A.TenantId,A.RefDocId,CONCAT(F.Code,' [',F.[Name],']') AS 'RecievingWarehouse',ISNULL(B.[DocDate],0) AS 'DhakilaDate',B.DocNo AS 'DhakilaNo',A.DocId AS 'ReceiveId',B.DocStatus AS 'DocStatus', SUM(A.Qty) AS 'ReceivedQty',A.ProductId,ISA.RefDocId 'ReqId',1 'Mode'
						   FROM common.TransactionDetail A WITH (NOLOCK)
							INNER JOIN common.TransactionHeader B WITH (NOLOCK)
								ON A.TenantId = @TenantId
								AND B.DocType =1045
								AND B.DocStatus NOT IN(0,4)
								AND A.TenantId = B.TenantId
								AND A.DocId = B.DocId

							INNER JOIN common.TransactionDetail ISA WITH (NOLOCK)
								ON A.TenantId = ISA.TenantId
								AND A.ProductId = ISA.ProductId
								AND A.RefDocId = ISA.DocId
								AND A.RefLineId = ISA.LineId
							INNER JOIN common.TransactionHeader ISH WITH (NOLOCK)
								ON A.TenantId = ISH.TenantId
								AND ISA.DocId = ISH.DocId
								AND A.RefDocId = ISH.DocId
								AND ISH.DocStatus = 3
							INNER JOIN #TempWarehouse F
							    ON A.WarehouseId = F.Id
						   WHERE A.TenantId = @TenantId
						   GROUP BY A.TenantId,A.RefDocId,F.Code,F.[Name],B.[DocDate],B.DocNo,A.DocId,B.DocStatus,A.ProductId,ISA.RefDocId
					  UNION ALL

					 SELECT SYNC.TenantId,SYNC.IssuedDocId AS 'RefDocId',CONCAT(F.Code,' [',F.[Name],']') AS 'RecievingWarehouse',ISNULL(SYNC.[Shipment Date],0) AS 'DhakilaDate',SYNC.[Shipment No] AS 'DhakilaNo',SYNC.ShipmentId AS 'ReceiveId',SYNC.DocState AS 'DocStatus', SUM(SYNC.Quantity) AS 'ReceivedQty',SYNC.productId,SYNC.RequisitionId 'ReqId',2 'Mode'
					 FROM [schedule].[CommodityReceivedDetailMobileOffline] SYNC
					 INNER JOIN #TempWarehouse F
						ON SYNC.WarehouseId = F.Id
						AND SYNC.DocState IN(1,3)
					INNER JOIN common.TransactionDetail ISA WITH (NOLOCK)
						ON  ISA.TenantId = @TenantId
						AND SYNC.TenantId = ISA.TenantId
						AND SYNC.ProductId = ISA.ProductId
						AND SYNC.IssuedDocId = ISA.DocId
					INNER JOIN common.TransactionHeader ISH WITH (NOLOCK)
						ON SYNC.TenantId = ISH.TenantId
						AND ISA.DocId = ISH.DocId
						AND SYNC.IssuedDocId = ISH.DocId
						AND ISH.DocStatus = 3
					 WHERE SYNC.TenantId = @TenantId
					 GROUP BY SYNC.TenantId,SYNC.IssuedDocId,F.Code,F.[Name],SYNC.[Shipment Date],SYNC.[Shipment No],SYNC.ShipmentId,SYNC.DocState,SYNC.productId,SYNC.RequisitionId

					UNION ALL

					SELECT A.TenantId,A.RefDocId,CONCAT(F.Code,' [',F.[Name],']') AS 'RecievingWarehouse',ISNULL(B.[DocDate],0) AS 'DhakilaDate',B.DocNo AS 'DhakilaNo',A.DocId AS 'ReceiveId',B.DocStatus AS 'DocStatus', SUM(A.Qty) AS 'ReceivedQty',A.ProductId,NRH.DocId 'ReqId',1 'Mode'
						   FROM common.TransactionDetail A WITH (NOLOCK)
							INNER JOIN common.TransactionHeader B WITH (NOLOCK)
								ON A.TenantId = @TenantId
								AND B.DocType =1045
								AND B.DocStatus NOT IN(0,4)
								AND A.TenantId = B.TenantId
								AND A.DocId = B.DocId

							INNER JOIN navision.OutboundShipmentTaskDetail ISA WITH (NOLOCK)
								ON A.TenantId = ISA.TenantId
								AND A.ProductId = ISA.ELMISProductId
								AND A.RefDocId = ISA.ShipmentId
								AND A.RefLineId = ISA.LineId
							INNER JOIN navision.OutboundShipmentTask ISH WITH (NOLOCK)
								ON A.TenantId = ISH.TenantId
								AND ISA.ShipmentId = ISH.ShipmentId
							INNER JOIN common.TransactionHeader NRH WITH(NOLOCK)
								ON A.TenantId = NRH.TenantId
								AND ISH.External_Document_No = NRH.DocNo
								AND NRH.DocStatus NOT IN (1,4)
							INNER JOIN #TempWarehouse F
							    ON A.WarehouseId = F.Id
						   WHERE A.TenantId = @TenantId
						   GROUP BY A.TenantId,A.RefDocId,F.Code,F.[Name],B.[DocDate],B.DocNo,A.DocId,B.DocStatus,A.ProductId,NRH.DocId
) Z
WHERE Z.RefDocId IN (SELECT IssueId FROM #ISS)
CREATE CLUSTERED INDEX ix_rec ON #Rec (RefDocId, ProductId)
SQL;
    }

    private static function pending(): string
    {
        return <<<'SQL'
SELECT T.ProvinceId AS 'ProvinceId'
				,T.DistrictId AS 'DistrictId'
				,T.LLGId AS 'LLGId'
				,T.SDPId AS 'SDPId'
				,T.ProvinceEng AS 'Province'
				,T.DistrictEng AS 'District'
				,T.LLGEng AS 'LLG'
				,ISS.WarehouseId AS 'WarehouseId'
				,ISS.WarehouseCode AS 'WarehouseCode'
				,CONCAT(ISS.WarehouseCode,' [',ISS.[WarehouseName],']') AS 'WarehouseName'
				,H.DocNo AS 'RequessionDesNo'
				,ISNULL(DATEADD(MINUTE,@TimeOffset ,H.[DocDate]),'1753-01-01') AS 'RequessionDesDate'
				,CASE WHEN H.ProcessId = 9 THEN 'Emergency Requisition'
						WHEN H.ProcessId = 113 THEN 'Distribution'
						WHEN H.ProcessId = 120 THEN 'Regular Requisition'
						WHEN H.ProcessId = 121 THEN 'Transfer Order'
						WHEN H.ProcessId = 122 THEN 'Aggregated Requisition'
				ELSE '' END AS 'Requession Type'
				,TD.DocNo  AS 'Commodity Received No'
				,TD.DocDate AS 'Commodity Received Date'
				,TE.DocNo AS 'Commodity Issued No'
				,TE.DocDate AS 'Commodity Issued Date'
				,ISNULL((TDD.Qty / A.Qty),0) * 100 AS 'Order Fill Rate'
				,ISS.IssuingWarehouse
				,ISS.HAFANo
				,ISNULL(DATEADD(MINUTE,@TimeOffset ,ISS.[HAFADate]),'1753-01-01') AS 'HAFADate'
				,CONCAT(R.Code,' [',R.[Name],']')  AS 'RecievingWarehouse'
				,ISNULL(R.Id,0) 'RecievingWarehouseId'
				,CASE WHEN Rec.DocStatus=2 THEN 'N/A' ELSE ISNULL(Rec.DhakilaNo,'') END  AS 'DhakilaNo'
				,CASE WHEN Rec.DocStatus=2 THEN '1753-01-01' ELSE  ISNULL(DATEADD(MINUTE,@TimeOffset ,Rec.[DhakilaDate]),'1753-01-01') END AS 'DhakilaDate'
				,CASE WHEN Rec.DocStatus=3 THEN 'Received'
				      WHEN Rec.DocStatus=1 THEN 'Pending draft'
					  ELSE 'Pending' END AS 'Status'
				,CASE WHEN (Rec.DocStatus=3 ) THEN DATEDIFF(DAY, ISNULL(DATEADD(MINUTE,@TimeOffset ,ISS.[HAFADate]),'1753-01-01'), ISNULL(DATEADD(MINUTE,@TimeOffset ,Rec.[DhakilaDate]),'1753-01-01'))  WHEN (ISNULL(ISS.HAFANo,'') <> '')  THEN DATEDIFF(DAY, ISNULL(DATEADD(MINUTE,@TimeOffset ,ISS.[HAFADate]),'1753-01-01'), GETUTCDATE()) ELSE DATEDIFF(DAY, ISNULL(DATEADD(MINUTE,@TimeOffset ,H.[DocDate]),'1753-01-01'), GETUTCDATE()) END AS 'IntransitDays'
				,ISNULL(H.Longitude ,'') 'RequessionDesDateNP'
				,CONCAT(D.Code,' [',D.[Name],']') AS 'TransactionCreatedWarehouse'
				,S.[ListValue] AS 'Health Facility Type'
				,SUM(A.Qty) AS 'RequestedQty'
				,ISNULL(Rec.[ReceivedQty],0) 'ReceivedQty'
				,Rec.RecievingWarehouse AS 'ReceivingWarehouseCR'
				,REQPro.ProductCode
				,REQPro.ProductDesc
				,A.ProductId
				,A.LineId
				,PRO.DonorCode AS 'ProgrammeCode'
				,PRO.[Description] AS 'ProgrammeName'
		FROM [common].[TransactionDetail] A WITH (NOLOCK)
				INNER JOIN	[common].[TransactionHeader] H WITH (NOLOCK)
					ON  A.TenantId=@TenantId
						AND H.DocType=1109
						AND A.TenantId = H.TenantId
						AND A.DocId = H.DocId
						AND H.DocStatus NOT IN (1,2,4,9)
				INNER JOIN (SELECT E.TenantId, E.DocId, E.WarehouseId
							FROM [common].[TransactionDetail] E WITH (NOLOCK)
							WHERE E.TenantId = @TenantId
								AND E.DocId IN (SELECT DocId FROM #ReqDocs)
							GROUP BY E.TenantId, E.DocId, E.WarehouseId)  B
					ON A.TenantId = B.TenantId
						AND A.DocId = B.DocId
				INNER JOIN #TempWarehouse D
					ON B.WarehouseId = D.[Id]
				INNER JOIN #TempWarehouse R
				    ON  H.DestinationId=R.Id
				INNER JOIN [org].[OrganizationHierarchy] T WITH (NOLOCK)
					ON H.TenantId = T.TenantId
					AND H.PostOrgId = T.OrgId
				INNER JOIN [system].[ListValue] S
					ON T.TenantId = S.TenantId
						AND S.OrgId = @OrgId
						AND T.HealthFacilityId = S.ListValueId
						AND S.ListId = 117
				INNER JOIN inventory.Product REQPro
					ON A.TenantId = REQPro.TenantId
					AND A.ProductId = REQPro.ProductId
				INNER JOIN [purchase].[Donor] PRO WITH (NOLOCK)
					ON A.TenantId = PRO.TenantId
						AND A.ProgrammeId = PRO.DonorId
						AND PRO.DocType = 1280
				LEFT JOIN #ISS ISS
				ON A.TenantId = ISS.TenantId
				AND H.DocId = ISS.RefDocId
				AND ISS.ProductId = A.ProductId
				AND ISS.RefLineId = A.LineId
				LEFT OUTER JOIN #Rec Rec
				ON A.TenantId = Rec.TenantId
				AND ISS.IssueId = Rec.RefDocId
				AND ISS.ProductId = Rec.ProductId
				AND (CAST(AgainstRefNo AS nvarchar(50)) = CASE WHEN (H.ProcessId  = 121 AND Mode = 2) THEN CAST(Rec.ReqId AS nvarchar(50)) ELSE CAST(AgainstRefNo AS nvarchar(50)) END
				AND H.DocId = CASE WHEN Mode = 1 THEN Rec.ReqId ELSE H.DocId  END)
		LEFT JOIN #TempIssueRecDocList TD
			ON TD.BaseDocId = A.DocId
			AND TD.DocType = 1045
		LEFT JOIN [common].[TransactionDetail] TDD
			ON TDD.TenantId = @TenantId
				AND TDD.DocId = TD.DocId
				AND TDD.ProductId = A.ProductId
		LEFT JOIN #TempIssueRecDocList TE
			ON TE.BaseDocId = A.DocId
			AND TE.DocType = 1097
		WHERE H.TenantId=@TenantId
			AND H.ProcessId <> 123
			AND H.DocType=1109
			AND H.PostedDate >= @FromDate AND H.PostedDate <= DATEADD(MINUTE,@TimeOffset ,@ToDate)
			AND H.DocId IN (SELECT DocId FROM #ReqDocs)
		GROUP BY ISS.WarehouseId
				,ISS.WarehouseCode
				,ISS.WarehouseName
				,A.[BaseDocNo]
				,H.ReferenceNo
				,H.[DocDate]
				,H.PostOrgId
				,ISS.IssuingWarehouse
				,ISS.HAFANo
				,ISS.[HAFADate]
				,Rec.RecievingWarehouse
				,Rec.DhakilaNo
				,Rec.[DhakilaDate]
				,Rec.DocStatus
				,R.Code
				,R.[Name]
				,D.Code
				,D.[Name]
				,S.[ListValue]
				,T.ProvinceId
				,T.DistrictId
				,T.LLGId
				,T.SDPId
				,T.ProvinceEng
				,T.DistrictEng
				,T.LLGEng
				,H.Longitude
				,Rec.[ReceivedQty]
				,Rec.RecievingWarehouse
				,REQPro.ProductCode
				,REQPro.ProductDesc
				,A.ProductId
				,A.LineId
				,H.ProcessId
				,ISS.RefDocNo
				,H.AgainstRefNo
				,H.DocNo
				,R.Id
				,TD.DocNo
				,TD.DocDate
				,TE.DocNo
				,TE.DocDate
				,TDD.Qty , A.Qty
				,ISS.IssuingWarehouse
				,PRO.DonorCode
				,PRO.[Description]
SQL;
    }

    private static function detailed(): string
    {
        return <<<'SQL'
SELECT F.ProvinceId AS 'ProvinceId'
					,F.DistrictId AS 'DistrictId'
					,F.LLGId AS 'LLGId'
					,F.SDPId AS 'SDPId'
					,F.Province AS 'Province'
					,F.District AS 'District'
					,F.LLG AS 'LLG'
					,F.WarehouseId AS 'WarehouseId'
					,F.WarehouseCode AS 'WarehouseCode'
					,F.WarehouseName 'WarehouseName'
					,F.RequessionDesNo
					,F.RequessionDesDate AS 'RequessionDesDate'
					,F.[Requession Type]
					,F.[Commodity Received No]  AS 'Commodity Received No'
					,F.[Commodity Received Date] AS 'Commodity Received Date'
					,F.[Commodity Issued No] AS 'Commodity Issued No'
					,F.[Commodity Issued Date] AS 'Commodity Issued Date'
					,F.[Order Fill Rate] AS 'Order Fill Rate'
					,F.IssuingWarehouse
					,F.HAFANo
					,F.HAFADate AS 'HAFADate'
					,F.RecievingWarehouse AS 'RecievingWarehouse'
					,F.RecievingWarehouseId 'RecievingWarehouseId'
					,F.DhakilaNo  AS 'DhakilaNo'
					,F.DhakilaDate
					,F.[Status]
					,F.IntransitDays AS 'IntransitDays'
					,F.RequessionDesDateNP 'RequessionDesDateNP'
					,F.TransactionCreatedWarehouse AS 'TransactionCreatedWarehouse'
					,F.[Health Facility Type] AS 'Health Facility Type'
					,SUM(F.RequestedQty) AS 'RequestedQty'
					,F.ReceivedQty 'ReceivedQty'
					,F.ReceivingWarehouseCR AS 'ReceivingWarehouseCR'
					,F.ProductCode
					,F.ProductDesc
					,F.ProductId
					,F.LineId
					,SUM(F.BalQty) OVER (PARTITION BY F.TenantId,F.TransactionCreatedWarehouseId,F.ReceiveId,F.ProductId ORDER BY F.TenantId,F.TransactionCreatedWarehouseId,F.ReceiveId) AS 'BalQty'
				FROM (
					SELECT A.TenantId
						,T.ProvinceId AS 'ProvinceId'
						,T.DistrictId AS 'DistrictId'
						,T.LLGId AS 'LLGId'
						,T.SDPId AS 'SDPId'
						,T.ProvinceEng AS 'Province'
						,T.DistrictEng AS 'District'
						,T.LLGEng AS 'LLG'
						,ISS.WarehouseId AS 'WarehouseId'
						,ISS.WarehouseCode AS 'WarehouseCode'
						,CONCAT(ISS.WarehouseCode,' [',ISS.[WarehouseName],']') AS 'WarehouseName'
						,H.DocNo AS 'RequessionDesNo'
						,ISNULL(DATEADD(MINUTE,@TimeOffset ,H.[DocDate]),'1753-01-01') AS 'RequessionDesDate'
						,CASE WHEN H.ProcessId = 9 THEN 'Emergency Requisition'
								WHEN H.ProcessId = 113 THEN 'Distribution'
								WHEN H.ProcessId = 120 THEN 'Regular Requisition'
								WHEN H.ProcessId = 121 THEN 'Transfer Order'
								WHEN H.ProcessId = 122 THEN 'Aggregated Requisition'
						ELSE '' END AS 'Requession Type'
						,Rec.DhakilaNo  AS 'Commodity Received No'
						,Rec.DhakilaDate AS 'Commodity Received Date'
						,Rec.ReceiveId
						,ISS.HAFANo AS 'Commodity Issued No'
						,ISS.HAFADate AS 'Commodity Issued Date'
						,ISNULL((Rec.ReceivedQty / A.Qty),0 ) * 100 AS 'Order Fill Rate'
						,ISS.IssuingWarehouse
						,ISS.HAFANo
						,ISNULL(DATEADD(MINUTE,@TimeOffset ,ISS.[HAFADate]),'1753-01-01') AS 'HAFADate'
						,CONCAT(R.Code,' [',R.[Name],']')  AS 'RecievingWarehouse'
						,ISNULL(R.Id,0) 'RecievingWarehouseId'
						,CASE WHEN Rec.DocStatus=2 THEN 'N/A' ELSE ISNULL(Rec.DhakilaNo,'') END  AS 'DhakilaNo'
						,CASE WHEN Rec.DocStatus=2 THEN '1753-01-01' ELSE  ISNULL(DATEADD(MINUTE,@TimeOffset ,Rec.[DhakilaDate]),'1753-01-01') END AS 'DhakilaDate'
						,CASE WHEN Rec.DocStatus=3 THEN 'Received'
							  WHEN Rec.DocStatus=1 THEN 'Pending draft'
							  ELSE 'Pending' END AS 'Status'
						,CASE WHEN (Rec.DocStatus=3 ) THEN DATEDIFF(DAY, ISNULL(DATEADD(MINUTE,@TimeOffset ,ISS.[HAFADate]),'1753-01-01'), ISNULL(DATEADD(MINUTE,@TimeOffset ,Rec.[DhakilaDate]),'1753-01-01'))  WHEN (ISNULL(ISS.HAFANo,'') <> '')  THEN DATEDIFF(DAY, ISNULL(DATEADD(MINUTE,@TimeOffset ,ISS.[HAFADate]),'1753-01-01'), GETUTCDATE()) ELSE DATEDIFF(DAY, ISNULL(DATEADD(MINUTE,@TimeOffset ,H.[DocDate]),'1753-01-01'), GETUTCDATE()) END AS 'IntransitDays'
						,ISNULL(H.Longitude ,'') 'RequessionDesDateNP'
						,CONCAT(D.Code,' [',D.[Name],']') AS 'TransactionCreatedWarehouse'
						,ISNULL(D.Id,0) 'TransactionCreatedWarehouseId'
						,S.[ListValue] AS 'Health Facility Type'
						,SUM(A.Qty) AS 'RequestedQty'
						,ISNULL(Rec.[ReceivedQty],0) 'ReceivedQty'
						,Rec.RecievingWarehouse AS 'ReceivingWarehouseCR'
						,REQPro.ProductCode
						,REQPro.ProductDesc
						,A.ProductId
						,A.LineId
						,SUM(A.BalQty) AS 'BalQty'
					FROM [common].[TransactionDetail] A WITH (NOLOCK)
					INNER JOIN	[common].[TransactionHeader] H WITH (NOLOCK)
					ON  A.TenantId=@TenantId
						AND H.DocType=1109
						AND A.TenantId = H.TenantId
						AND A.DocId = H.DocId
						AND H.DocStatus NOT IN (1,2,4,9)
					INNER JOIN #TempWarehouse D
						ON H.PostOrgId = D.[BusinessUnitId]
					INNER JOIN #TempWarehouse R
						ON  H.DestinationId=R.Id
					INNER JOIN [org].[OrganizationHierarchy] T WITH (NOLOCK)
					ON H.TenantId = T.TenantId
						AND H.PostOrgId = T.OrgId
					INNER JOIN [system].[ListValue] S
						ON T.TenantId = S.TenantId
							AND S.OrgId = @OrgId
							AND T.HealthFacilityId = S.ListValueId
							AND S.ListId = 117
					INNER JOIN inventory.Product REQPro
						ON A.TenantId = REQPro.TenantId
						AND A.ProductId = REQPro.ProductId
					LEFT JOIN (
						SELECT
							A.TenantId,
							A.RefDocId,
							A.LineId,
							CONCAT(F.Code, ' [', F.[Name], ']') AS 'IssuingWarehouse',
							ISNULL(B.[DocDate], 0) AS 'HAFADate',
							B.DocNo AS 'HAFANo',
							A.DocId AS 'IssueId',
							F.BusinessUnitId AS 'BusinessUnitId',
							F.Id AS 'WarehouseId',
							F.Code AS 'WarehouseCode',
							F.[Name] AS 'WarehouseName',
							A.ProductId,
							A.RefLineId,
							A.RefDocNo,
							A.BaseDocId,
							A.BaseLineId
							FROM
							common.TransactionDetail A WITH (NOLOCK)
							INNER JOIN common.TransactionHeader B WITH (NOLOCK)
								ON   A.TenantId = @TenantId
								AND A.TenantId = B.TenantId
								AND A.DocId = B.DocId
								AND B.DocType = 1097
								AND B.BaseDocType = 1109
								AND B.DocStatus = 3
							INNER JOIN #TempWarehouse F
							ON A.WarehouseId = F.Id
							GROUP BY
									A.TenantId,
									A.RefDocId,
									A.LineId,
									A.RefLineId,
									A.RefDocNo,
									ISNULL(B.[DocDate], 0),
									B.DocNo,
									A.DocId,
									F.BusinessUnitId,
									F.Id,
									F.Code,
									F.[Name],
									A.ProductId ,
									A.BaseDocId,
									A.BaseLineId

							UNION ALL

							SELECT
								A.TenantId,
								NRH.DocId AS 'RefDocId',
								A.LineId,
								CONCAT(F.Code,' [',F.[Name],']') AS 'IssuingWarehouse',
								ISNULL(B.[DocDate],0) AS 'HAFADate',
								B.DocNo AS 'HAFANo',
								A.ShipmentId AS 'IssueId',
								F.BusinessUnitId AS 'BusinessUnitId',
								F.Id AS 'WarehouseId',
								F.Code AS 'WarehouseCode',
								F.[Name] AS 'WarehouseName',
								A.ELMISProductId AS 'ProductId',
								NRD.LineId AS 'RefLineId',
								NRH.DocNo AS 'RefDocNo',
								0 AS 'BaseDocId',
								0 AS 'BaseLineId'
							FROM navision.OutboundShipmentTaskDetail A WITH (NOLOCK)
							INNER JOIN navision.OutboundShipmentTask B WITH (NOLOCK)
								ON A.TenantId = @TenantId
								AND A.TenantId = B.TenantId
								AND A.ShipmentId = B.ShipmentId
							INNER JOIN #TempWarehouse F
								ON B.WarehouseId = F.Id
							INNER JOIN common.TransactionHeader NRH WITH(NOLOCK)
								ON A.TenantId = NRH.TenantId
								AND B.External_Document_No = NRH.DocNo
								AND NRH.DocStatus NOT IN (1,4)
							INNER JOIN common.TransactionDetail NRD WITH(NOLOCK)
								ON A.TenantId = NRD.TenantId
								AND NRH.DocId = NRD.DocId
								AND A.ELMISProductId = NRD.ProductId
								AND A.LineId = NRD.LineId
							GROUP BY A.TenantId
								,NRH.DocId
								,A.LineId
								,NRD.LineId
								,NRH.DocNo
								,ISNULL(B.[DocDate],0)
								,B.DocNo
								,A.ShipmentId
								,F.BusinessUnitId
								,F.Id
								,F.Code
								,F.[Name]
								,A.ELMISProductId
							) ISS
						ON A.TenantId = ISS.TenantId
						AND A.DocId = ISS.BaseDocId
						AND A.LineId = ISS.BaseLineId
						AND ISS.ProductId = A.ProductId
					LEFT OUTER JOIN (
						SELECT
							0 AS 'TenantId',
							0 AS 'RefDocId',
							0 AS 'RefLineId',
							'' AS 'RecievingWarehouse',
							'1753-01-01' AS 'DhakilaDate',
							'' AS 'DhakilaNo',
							0 AS 'ReceiveId',
							0 AS 'DocStatus',
							0 AS 'ReceivedQty',
							0 AS 'ProductId',
							0 AS 'ReqId',
							1 AS 'Mode' ,
							0 AS 'BaseDocId ',
							0 AS 'BaseLineId'

							UNION ALL

						SELECT
							A.TenantId,
							A.RefDocId,
							A.RefLineId,
							CONCAT(F.Code, ' [', F.[Name], ']') AS 'RecievingWarehouse',
							ISNULL(B.[DocDate], 0) AS 'DhakilaDate',
							B.DocNo AS 'DhakilaNo',
							A.DocId AS 'ReceiveId',
							B.DocStatus AS 'DocStatus',
							SUM(A.Qty) AS 'ReceivedQty',
							A.ProductId,
							A.BaseDocId 'ReqId',
							1 'Mode',
							A.BaseDocId,
							A.BaseLineId
						FROM  common.TransactionDetail A WITH (NOLOCK)
						INNER JOIN common.TransactionHeader B WITH (NOLOCK)
							ON A.TenantId = @TenantId
							AND A.TenantId = B.TenantId
							AND A.DocId = B.DocId
							AND B.DocType = 1045
							AND B.BaseDocType = 1109
							AND B.DocStatus NOT IN(0, 4)
						INNER JOIN #TempWarehouse F
							ON A.WarehouseId = F.Id
						GROUP BY
							A.TenantId,
							A.RefDocId,
							A.RefLineId,
							F.Code,
							F.[Name],
							B.[DocDate],
							B.DocNo,
							A.DocId,
							B.DocStatus,
							A.ProductId,
							A.BaseDocId,
							A.BaseLineId
						UNION ALL

						SELECT
							SYNC.TenantId,
							SYNC.IssuedDocId AS 'RefDocId',
							0 AS 'RefLineId',
							CONCAT(F.Code,' [',F.[Name],']') AS 'RecievingWarehouse',
							ISNULL(SYNC.[Shipment Date],0) AS 'DhakilaDate',
							SYNC.[Shipment No] AS 'DhakilaNo',
							SYNC.ShipmentId AS 'ReceiveId',
							SYNC.DocState AS 'DocStatus',
							SUM(SYNC.Quantity) AS 'ReceivedQty',
							SYNC.productId,SYNC.RequisitionId 'ReqId',
							2 'Mode',
							0 AS 'BaseDocId',
							0 AS 'BaseLineId'
						FROM [schedule].[CommodityReceivedDetailMobileOffline] SYNC
						INNER JOIN #TempWarehouse F
						ON SYNC.WarehouseId = F.Id
						AND SYNC.DocState IN(1,3)
					INNER JOIN common.TransactionDetail ISA WITH (NOLOCK)
						ON  ISA.TenantId = @TenantId
						AND SYNC.TenantId = ISA.TenantId
						AND SYNC.ProductId = ISA.ProductId
						AND SYNC.IssuedDocId = ISA.DocId
					INNER JOIN common.TransactionHeader ISH WITH (NOLOCK)
						ON SYNC.TenantId = ISH.TenantId
						AND ISA.DocId = ISH.DocId
						AND SYNC.IssuedDocId = ISH.DocId
						AND ISH.DocStatus = 3
						WHERE SYNC.TenantId = @TenantId
						GROUP BY SYNC.TenantId,SYNC.IssuedDocId,F.Code,F.[Name],SYNC.[Shipment Date],SYNC.[Shipment No],SYNC.ShipmentId,SYNC.DocState,SYNC.productId,SYNC.RequisitionId

					UNION ALL

					SELECT
						A.TenantId,
						A.RefDocId,
						0 AS 'RefLineId',
						CONCAT(F.Code,' [',F.[Name],']') AS 'RecievingWarehouse',
						ISNULL(B.[DocDate],0) AS 'DhakilaDate',
						B.DocNo AS 'DhakilaNo',
						A.DocId AS 'ReceiveId',
						B.DocStatus AS 'DocStatus',
						SUM(A.Qty) AS 'ReceivedQty',
						A.ProductId,
						NRH.DocId 'ReqId',
						1 'Mode',
						0 AS 'BaseDocId',
						0 AS 'BaseLineId'
					FROM common.TransactionDetail A WITH (NOLOCK)
					INNER JOIN common.TransactionHeader B WITH (NOLOCK)
						ON A.TenantId = @TenantId
						AND B.DocType =1045
						AND B.DocStatus NOT IN(0,4)
						AND A.TenantId = B.TenantId
						AND A.DocId = B.DocId
					INNER JOIN navision.OutboundShipmentTaskDetail ISA WITH (NOLOCK)
						ON A.TenantId = ISA.TenantId
						AND A.ProductId = ISA.ELMISProductId
						AND A.RefDocId = ISA.ShipmentId
						AND A.RefLineId = ISA.LineId
					INNER JOIN navision.OutboundShipmentTask ISH WITH (NOLOCK)
						ON A.TenantId = ISH.TenantId
						AND ISA.ShipmentId = ISH.ShipmentId
					INNER JOIN common.TransactionHeader NRH WITH(NOLOCK)
						ON A.TenantId = NRH.TenantId
						AND ISH.External_Document_No = NRH.DocNo
						AND NRH.DocStatus NOT IN (1,4)
					INNER JOIN #TempWarehouse F
						ON A.WarehouseId = F.Id
					WHERE A.TenantId = @TenantId
					GROUP BY A.TenantId,A.RefDocId,F.Code,F.[Name],B.[DocDate],B.DocNo,A.DocId,B.DocStatus,A.ProductId,NRH.DocId

				) Rec
				ON A.TenantId = Rec.TenantId
				AND ISS.IssueId = Rec.RefDocId
				AND ISS.LineId = Rec.RefLineId
				AND ISS.ProductId = Rec.ProductId
				AND A.DocId = Rec.BaseDocId
				AND A.LineId = Rec.BaseLineId
				AND A.ProductId = Rec.ProductId
				AND ( CAST( AgainstRefNo AS nvarchar(50) ) = CASE WHEN ( H.ProcessId = 121  AND Mode = 2 ) THEN CAST( Rec.ReqId AS nvarchar(50) ) ELSE CAST( AgainstRefNo AS nvarchar(50) ) END  AND H.DocId = CASE WHEN Mode = 1 THEN Rec.ReqId ELSE H.DocId END )
			WHERE
				H.TenantId = @TenantId
				AND H.ProcessId <> 123
				AND H.DocType = 1109
				AND H.PostedDate >= @FromDate
				AND H.PostedDate <= DATEADD(MINUTE, @TimeOffset, @ToDate)
			GROUP BY ISS.WarehouseId,
				  ISS.WarehouseCode,
				  ISS.WarehouseName,
				  A.[BaseDocNo],
				  H.ReferenceNo,
				  H.[DocDate],
				  H.PostOrgId,
				  ISS.IssuingWarehouse,
				  ISS.HAFANo,
				  ISS.[HAFADate],
				  ISS.IssueId,
				  Rec.RecievingWarehouse,
				  Rec.DhakilaNo,
				  Rec.[DhakilaDate],
				  Rec.DocStatus,
				  R.Code,
				  R.[Name],
				  D.Code,
				  D.[Name],
				  D.Id,
				  S.[ListValue],
				  T.ProvinceId,
				  T.DistrictId,
				  T.LLGId,
				  T.SDPId,
				  T.ProvinceEng,
				  T.DistrictEng,
				  T.LLGEng,
				  H.Longitude,
				  Rec.[ReceivedQty],
				  Rec.RecievingWarehouse,
				  Rec.ReceiveId,
				  REQPro.ProductCode,
				  REQPro.ProductDesc,
				  A.ProductId,
				  A.LineId,
				  H.ProcessId,
				  ISS.RefDocNo,
				  H.AgainstRefNo,
				  H.DocNo,
				  R.Id,
				  A.Qty,
				  H.DocId,
				  ISS.IssuingWarehouse,
				  A.TenantId

			) F
			GROUP BY F.ProvinceId
				,F.DistrictId
				,F.LLGId
				,F.SDPId
				,F.Province
				,F.District
				,F.LLG
				,F.WarehouseId
				,F.WarehouseCode
				,F.WarehouseName
				,F.RequessionDesNo
				,F.RequessionDesDate
				,F.[Requession Type]
				,F.[Commodity Received No]
				,F.[Commodity Received Date]
				,F.[Commodity Issued No]
				,F.[Commodity Issued Date]
				,F.[Order Fill Rate]
				,F.IssuingWarehouse
				,F.HAFANo
				,F.HAFADate
				,F.RecievingWarehouse
				,F.RecievingWarehouseId
				,F.DhakilaNo
				,F.DhakilaDate
				,F.[Status]
				,F.IntransitDays
				,F.RequessionDesDateNP
				,F.TransactionCreatedWarehouse
				,F.[Health Facility Type]
				,F.ReceivedQty
				,F.ReceivingWarehouseCR
				,F.ProductCode
				,F.ProductDesc
				,F.ProductId
				,F.LineId
				,F.TenantId
				,F.TransactionCreatedWarehouseId
				,F.ReceiveId
				,F.BalQty
SQL;
    }
}
