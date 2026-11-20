<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Port of [reports].[BatchWiseStatement] (v3 form 6302), Philippines branch.
 *
 * The report covers one fiscal period (admin.FinancialPeriod). It returns:
 *  - a "B/F Balance" line per product, warehouse, batch and source document, worked out live from
 *    inventory.StockTransaction posted before the period start (serial products, rack transfers and
 *    document types 1266, 1269 and 1270 are left out), and
 *  - the period's transactions from the prepared table [Schedule].[BatchWiseStatement], which
 *    [schedule].[GetBatchWiseStatement] rebuilds.
 *
 * The procedure works out B/F balances for the whole organization and filters at the end. Here the
 * product, warehouse and region filters go into the first step instead. Every filter column is a
 * grouping key of the balance, so the output is unchanged.
 */
class ErpBatchWiseStatementQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY X.[Transaction Date], X.[Received Qty] DESC, X.[Issued Qty] ASC, X.[CreatedDate], X.[Product Code], X.[Warehouse Code], X.[Batch No], X.[Expiry Date], X.[SourceDoc], X.[SourceReferenceDoc], X.[Transaction No], X.[DocId]';

    /**
     * The fiscal period (top level of admin.FinancialPeriod) for a period id, or the one containing
     * $date when no id is given. Dates are in the user's local time.
     *
     * @return array{periodId: int, fromDate: string, toDate: string}|null
     */
    public static function fiscalPeriod(int $tenantId, int $orgId, int $userId, ?int $periodId, ?string $date): ?array
    {
        $sql = 'SELECT TOP 1 FP.PeriodId,
                       DATEADD(MINUTE, ISNULL(U.TimeOffset, 0), FP.StartDate) AS fp_start,
                       DATEADD(MINUTE, ISNULL(U.TimeOffset, 0), FP.EndDate) AS fp_end
                FROM admin.FinancialPeriod FP WITH (NOLOCK)
                LEFT JOIN admin.[User] U WITH (NOLOCK)
                  ON U.TenantId = FP.TenantId AND U.UserId = ?
                WHERE FP.TenantId = ? AND FP.OrgId = ?';
        $bindings = [$userId, $tenantId, $orgId];

        if ($periodId !== null && $periodId > 0) {
            $sql .= ' AND FP.PeriodId = ?';
            $bindings[] = $periodId;
        } elseif ($date !== null) {
            $sql .= ' AND FP.ParentId = 0
                      AND CAST(DATEADD(MINUTE, ISNULL(U.TimeOffset, 0), FP.StartDate) AS DATE) <= ?
                      AND CAST(DATEADD(MINUTE, ISNULL(U.TimeOffset, 0), FP.EndDate) AS DATE) >= ?
                      ORDER BY FP.PeriodId DESC';
            array_push($bindings, $date, $date);
        } else {
            return null;
        }

        $row = DB::connection('sqlsrv_report')->selectOne($sql, $bindings);

        if (! $row) {
            return null;
        }

        return [
            'periodId' => (int) $row->PeriodId,
            'fromDate' => substr((string) $row->fp_start, 0, 10),
            'toDate' => substr((string) $row->fp_end, 0, 10),
        ];
    }

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        int $periodId,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        int $page,
        int $perPage,
        ?int &$total = null,
    ): array {
        $offset = max(0, ($page - 1) * $perPage);

        $declarations = implode("\n", [
            'DECLARE @TenantId AS INT = '.$tenantId,
            'DECLARE @OrgId AS SMALLINT = '.$orgId,
            'DECLARE @UserId AS BIGINT = '.$userId,
            'DECLARE @PeriodId AS INT = '.$periodId,
            'DECLARE @TimeOffset AS INT = 0, @FromDate AS DATETIME, @ToDate AS DATETIME',
            'SELECT @TimeOffset = ISNULL(A.[TimeOffset], 0) FROM [admin].[User] A WITH (NOLOCK) WHERE A.[TenantId] = @TenantId AND A.[UserId] = @UserId',
            'SELECT @FromDate = A.[StartDate], @ToDate = A.[EndDate] FROM [admin].[FinancialPeriod] A WITH (NOLOCK) WHERE A.[TenantId] = @TenantId AND A.[OrgId] = @OrgId AND A.PeriodId = @PeriodId',
        ]);

        $lists = [
            'WarehouseId' => self::intList($warehouseIds),
            'ProductId' => self::intList($productIds),
            'ProvinceId' => self::intList($provinceIds),
            'DistrictId' => self::intList($districtIds),
            'LLGId' => self::intList($llgIds),
            'SDPId' => self::intList($sdpIds),
        ];

        $scope = '';
        $txnScope = '';
        $orgLevels = [];
        foreach ($lists as $column => $list) {
            if ($list === '') {
                continue;
            }
            $scope .= "\n   AND X.[{$column}] IN ({$list})";
            if ($column === 'WarehouseId' || $column === 'ProductId') {
                $txnScope .= "\n\tAND A.[{$column}] IN ({$list})";
            } else {
                $orgLevels[] = "H.[{$column}] IN ({$list})";
            }
        }
        if ($orgLevels !== []) {
            $txnScope .= "\n\tAND A.[PostOrgId] IN (SELECT H.[OrgId] FROM [org].[OrganizationHierarchy] H WITH (NOLOCK) WHERE H.[TenantId] = @TenantId AND "
                .implode(' AND ', $orgLevels).')';
        }

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = $perPage > 0 ? "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY" : '';

        $sql = $declarations
            ."\n\n".str_replace('/*TXNSCOPE*/', $txnScope, self::staging())
            ."\n\nSELECT X.*{$totalColumn}\nFROM (\n".self::broughtForward()."\n\n\tUNION ALL\n\n".self::periodTransactions()."\n) X\nWHERE X.[TenantId] = @TenantId{$scope}\n"
            .self::ORDER_BY
            .$paging
            ."\n\nDROP TABLE #Txn\nDROP TABLE #Seq\nDROP TABLE #TempStockTransaction\nDROP TABLE #TempStockOpeningBalance1";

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

    /**
     * #Txn holds the stock transactions the B/F balance can use (the procedure's StockTransaction
     * conditions, plus the report scope). #TempStockTransaction is the procedure's source-document
     * list, limited to the SeqIds those transactions join on.
     */
    private static function staging(): string
    {
        $balanceColumns = <<<'SQL'
				A.ProductId
				,A.[WarehouseId]
				,0 AS 'PeriodId'
				,%RECEIVED% AS 'Received Qty'
				,%ISSUED% AS 'Issued Qty'
				,SUM(A.Qty) AS 'Qty'
				,A.[BatchNo]
				,A.ExpiryDate
				,F.LLGId AS 'LLGId'
				,F.ProvinceId AS 'ProvinceId'
				,F.DistrictId AS 'DistrictId'
				,F.SDPId AS 'SDPId'
				,A.TenantId
				,J.ListValue AS 'UOM'
				,B.ProductCode AS 'Product Code'
				,B.ProductDesc AS 'Product Description'
				,B.ProductGroupId
				,D.[WarehouseCode]
				,D.[WarehouseName]
				,F.ProvinceCode
				,F.ProvinceEng
				,F.ProvinceNpl
				,F.DistrictCode
				,F.DistrictEng
				,F.DistrictNpl
				,F.LLGCode
				,F.LLGEng
				,F.LLGNpl
				,F.SDPCode
				,F.SDPEng
				,F.SDPNpl
				,WTYPE.ListValue AS 'WarehouseType'
				,D.WarehouseType AS 'WarehouseTypeId'
				,T.ReferenceDoc AS 'SourceReferenceDoc'
				,CASE WHEN T.RefDocNo IS NULL OR T.RefDocNo = '' THEN T.DocNo ELSE T.RefDocNo END AS 'SourceDoc'
				,F.HealthFacilityId AS 'HealthFacilityTypeId'
				,HF.ListValue AS 'HealthFacilityType'
			FROM #Txn A
			INNER JOIN [inventory].[Product] B
				ON A.TenantId = @TenantId
				AND B.TenantId = A.TenantId
				AND B.ProductId = A.ProductId
				AND B.AllowInventory = 1
				AND A.OrgId = @OrgId
			INNER JOIN inventory.Warehouse D
				ON A.TenantId = D.TenantId
				AND A.[WarehouseId] = D.[WarehouseId]
			INNER JOIN [system].[ListValue] J
				ON A.TenantId = B.TenantId
				AND B.UOMId = J.ListValueId
				AND J.ListId = 88
				AND B.TenantId = J.TenantId
				AND J.OrgId = @OrgId
			INNER JOIN org.OrganizationHierarchy F
				ON A.TenantId = F.TenantId
				AND A.PostOrgId = F.OrgId
			INNER JOIN #TempStockTransaction T
				ON A.TenantId = T.TenantId
				AND %SEQ% = T.SeqId
			INNER JOIN [system].ListValue HF WITH (NOLOCK)
				ON A.TenantId = HF.TenantId
				AND A.OrgId = HF.OrgId
				AND F.HealthFacilityId = HF.ListValueId
				AND HF.ListId = 117
			LEFT JOIN [admin].[FinancialPeriod] M
				ON A.TenantId = M.TenantId
				AND A.OrgId = M.OrgId
				AND A.PeriodId = M.PeriodId
			LEFT JOIN [admin].[FinancialPeriod] MM
				ON MM.TenantId = M.TenantId
				AND MM.OrgId = M.OrgId
				AND CAST(MM.StartDate AS DATE) = CAST(M.EndDate AS DATE)
				AND MM.StartDate <= GETUTCDATE()
			LEFT JOIN [system].[ListValue] WTYPE WITH (NOLOCK)
				ON A.TenantId = WTYPE.TenantId
				AND A.[OrgId] = WTYPE.[OrgId]
				AND D.WarehouseType = WTYPE.ListValueId
				AND WTYPE.ListId = 144
			WHERE %SIGN%
				AND B.IsSerial = 0
				AND WarehouseCode <> ''
			GROUP BY A.ProductId
				,A.[WarehouseId]
				,A.[PostOrgId]
				,A.[BatchNo]
				,A.ExpiryDate
				,A.TenantId
				,J.ListValue
				,B.ProductCode
				,B.ProductDesc
				,B.ProductGroupId
				,D.[WarehouseCode]
				,D.[WarehouseName]
				,F.LLGId
				,F.ProvinceId
				,F.DistrictId
				,F.SDPId
				,F.ProvinceCode
				,F.ProvinceEng
				,F.ProvinceNpl
				,F.DistrictCode
				,F.DistrictEng
				,F.DistrictNpl
				,F.LLGCode
				,F.LLGEng
				,F.LLGNpl
				,F.SDPCode
				,F.SDPEng
				,F.SDPNpl
				,WTYPE.ListValue
				,D.WarehouseType
				,T.ReferenceDoc
				,CASE WHEN T.RefDocNo IS NULL OR T.RefDocNo = '' THEN T.DocNo ELSE T.RefDocNo END
				,F.HealthFacilityId
				,HF.ListValue
SQL;

        $received = strtr($balanceColumns, ['%RECEIVED%' => 'SUM(A.Qty)', '%ISSUED%' => '0', '%SEQ%' => 'A.SeqId', '%SIGN%' => 'A.Qty > 0']);
        $issued = strtr($balanceColumns, ['%RECEIVED%' => '0', '%ISSUED%' => 'SUM(A.Qty) * -1', '%SEQ%' => 'A.RefId', '%SIGN%' => 'A.Qty < 0']);

        return <<<SQL
SELECT A.TenantId, A.OrgId, A.PeriodId, A.ProductId, A.WarehouseId, A.PostOrgId, A.BatchNo, A.ExpiryDate, A.Qty, A.SeqId, A.RefId
INTO #Txn
FROM [inventory].[StockTransaction] A
WHERE A.TenantId = @TenantId
	AND A.OrgId = @OrgId
	AND A.DocType NOT IN (1266, 1269, 1270)
	AND A.PostDate > '01/01/1753 00:00:00'
	AND A.PostDate < @FromDate
	AND A.Qty <> 0
	AND A.WarehouseId <> 0
	AND A.[RackTransferId] = 0/*TXNSCOPE*/

SELECT S.SeqId
INTO #Seq
FROM (
	SELECT SeqId FROM #Txn WHERE Qty > 0
	UNION
	SELECT RefId FROM #Txn WHERE Qty < 0
) S
CREATE UNIQUE CLUSTERED INDEX ix_seq ON #Seq(SeqId)

SELECT X.*
INTO #TempStockTransaction
FROM (
	SELECT SRD.TenantId, SRD.SeqId, CASE WHEN SRD.[DocType] = 1063 THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END AS 'DocNo', SRD.RefDocNo, SRD.RefDocType, SRD.ReferenceDoc, SRD.DocReference
	FROM inventory.StockRefNoDetails SRD WITH (NOLOCK)
	WHERE SRD.TenantId = @TenantId
		AND SRD.SeqId IN (SELECT SeqId FROM #Seq)
	GROUP BY SRD.TenantId, SRD.SeqId, SRD.DocNo, SRD.RefDocNo, SRD.RefDocType, SRD.ReferenceDoc, SRD.DocReference, SRD.DocType

	UNION ALL

	SELECT SRDH.TenantId, SRDH.SeqId, CASE WHEN SRDH.[DocType] = 1063 THEN SRDH.[RefDocNo] ELSE SRDH.[DocNo] END AS 'DocNo', SRDH.RefDocNo, SRDH.RefDocType, SRDH.ReferenceDoc, SRDH.DocReference
	FROM inventory.StockRefNoDetailsHistory SRDH WITH (NOLOCK)
	WHERE SRDH.TenantId = @TenantId
		AND SRDH.SeqId IN (SELECT SeqId FROM #Seq)
	GROUP BY SRDH.TenantId, SRDH.SeqId, SRDH.DocNo, SRDH.RefDocNo, SRDH.RefDocType, SRDH.ReferenceDoc, SRDH.DocReference, SRDH.DocType
) X
CREATE NONCLUSTERED INDEX idx_nc_stockTransactionId
ON #TempStockTransaction(TenantId, SeqId)

SELECT X.ProductId
	,X.[WarehouseId]
	,X.PeriodId
	,SUM(X.[Received Qty]) AS 'Received Qty'
	,SUM(X.[Issued Qty]) AS 'Issued Qty'
	,SUM(X.Qty) AS 'Qty'
	,X.[BatchNo]
	,X.ExpiryDate
	,X.TenantId
	,X.ProvinceId
	,X.LLGId
	,X.SDPId
	,X.DistrictId
	,X.UOM
	,X.WarehouseCode
	,X.WarehouseName
	,X.[Product Code]
	,X.[Product Description]
	,X.[ProductGroupId]
	,X.SourceReferenceDoc
	,X.SourceDoc
	,X.HealthFacilityType
INTO #TempStockOpeningBalance1
FROM (
			SELECT {$received}

			UNION ALL

			SELECT {$issued}
) X
GROUP BY X.ProductId
	,X.[WarehouseId]
	,X.PeriodId
	,X.BatchNo
	,X.ExpiryDate
	,X.TenantId
	,X.ProvinceId
	,X.LLGId
	,X.SDPId
	,X.DistrictId
	,X.UOM
	,X.WarehouseCode
	,X.WarehouseName
	,X.[Product Code]
	,X.[Product Description]
	,X.ProductGroupId
	,X.ProvinceCode
	,X.ProvinceEng
	,X.ProvinceNpl
	,X.DistrictCode
	,X.DistrictEng
	,X.DistrictNpl
	,X.LLGCode
	,X.LLGEng
	,X.LLGNpl
	,X.SDPCode
	,X.SDPEng
	,X.SDPNpl
	,X.WarehouseType
	,X.WarehouseTypeId
	,X.SourceReferenceDoc
	,X.SourceDoc
	,X.HealthFacilityTypeId
	,X.HealthFacilityType
SQL;
    }

    private static function broughtForward(): string
    {
        return <<<'SQL'
	SELECT 0 AS 'DocId'
		,'' AS 'Transaction Type'
		,'B/F Balance' AS 'Transaction No'
		,A.PeriodId AS 'PeriodId'
		,ISNULL(DATEADD(MINUTE, @TimeOffset, @FromDate), 0) AS 'Transaction Date'
		,A.ProductId
		,A.[Product Code]
		,A.[Product Description]
		,A.ProductGroupId
		,A.[WarehouseId]
		,A.[WarehouseCode] AS 'Warehouse Code'
		,A.[WarehouseName] AS 'Warehouse Name'
		,A.UOM
		,ISNULL(A.BatchNo, '') AS 'Batch No'
		,A.[Received Qty] AS 'Received Qty'
		,A.[Issued Qty] AS 'Issued Qty'
		,A.Qty AS 'Balance Qty'
		,ISNULL(A.ExpiryDate, '1753-01-01') AS 'Expiry Date'
		,A.ProvinceId
		,A.DistrictId
		,A.LLGId
		,A.SDPId
		,'' AS 'Remark'
		,A.TenantId
		,CAST('1753-01-01' AS DATETIME) AS 'CreatedDate'
		,A.SourceReferenceDoc
		,A.SourceDoc
		,A.HealthFacilityType
	FROM #TempStockOpeningBalance1 A
	WHERE A.TenantId = @TenantId
		AND A.Qty <> 0
SQL;
    }

    private static function periodTransactions(): string
    {
        return <<<'SQL'
	SELECT X.DocId
		,X.[Transaction Type]
		,X.[Transaction No]
		,X.PeriodId
		,ISNULL(DATEADD(MINUTE, @TimeOffset, X.[PostedDate]), 0) AS 'Transaction Date'
		,X.ProductId
		,X.[Product Code]
		,X.[Product Description]
		,X.[ProductGroupId]
		,X.[WarehouseId]
		,X.[Warehouse Code]
		,X.[Warehouse Name]
		,X.[UOM]
		,X.[Batch No]
		,X.[Received Qty]
		,X.[Issued Qty]
		,X.[Balance Qty]
		,ISNULL(X.[Expiry Date], '1753-01-01') AS 'Expiry Date'
		,X.ProvinceId
		,X.DistrictId
		,X.LLGId
		,X.SDPId
		,X.Remark
		,X.TenantId
		,X.[CreatedDate]
		,X.SourceReferenceDoc
		,X.SourceDoc
		,X.HealthFacilityType
	FROM [Schedule].[BatchWiseStatement] X
	WHERE X.TenantId = @TenantId
		AND X.PeriodId = CASE WHEN @PeriodId = 0 THEN X.PeriodId ELSE @PeriodId END
		AND X.DocTypeId NOT IN (1269, 1270)
SQL;
    }
}
