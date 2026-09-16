<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpStockStatusQuery
{
    /**
     * @param  string|null  $sqlWhere  Template fragment from METADATAWEB, applied outside the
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
        bool $aggregate = false,
    ): array {
        $total = 0;

        $warehouses = self::intList($warehouseIds);
        $products = self::intList($productIds);
        $provinces = self::intList($provinceIds);

        $sql = self::build($tenantId, $sqlWhere, $warehouses, $products, $provinces, $page, $perPage, $aggregate);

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

    private const TOTAL_COLUMN = '__total';

    private const DETAIL_COLUMNS = <<<'COLS'
[ProductId], [Presentation (Dose)], [ProductCode], [ProductDesc], [IsVaccine], [BatchNo],
       [LotNo], [WarehouseId], [WarehouseCode], [WarehouseName], [ProductGroupId], [ProductGroup],
       [UOM], [BalanceQty], [ProgrammeCode], [ProgrammeName], [SDPId], [SDP], [SDPEng], [LLGId],
       [LLG], [LLGEng], [DistrictId], [District], [DistrictEng], [ProvinceId], [Province],
       [ProvinceEng], [HealthFacility], [Vaccine], [Quantity in Doses], [ExpiryDate],
       [WarehouseTypeId], [WarehouseType], [SourceReferenceDoc], [SourceDoc],
       [QC Pending Quantity], [QC Passed Quantity], [QC Failed Quantity], [Reserved Quantity],
       [Available for Allocation Quantity], [Damaged Quantity], [Qurantine Quantity], [QCStatus]
COLS;

    private const ORDER_BY = 'ORDER BY [ProductId], [WarehouseId], [BatchNo], [LotNo], [ExpiryDate], [QCStatus], [SourceDoc]';

    /**
     * What the printed Current Stock Status Report groups by: one line per product and
     * programme within a warehouse. The org columns come along so the page header
     * (Region / Province / City-Municipality / Health Facility / Warehouse) still resolves.
     */
    private const AGGREGATE_GROUP_COLUMNS = '[ProductCode], [ProductDesc], [ProgrammeCode], [ProgrammeName], [UOM]'
        .', [WarehouseCode], [WarehouseName], [ProvinceEng], [DistrictEng], [LLGEng], [SDPEng], [HealthFacility]';

    private const AGGREGATE_ORDER_BY = 'ORDER BY [WarehouseName], [ProgrammeName], [ProductCode]';

    private static function build(
        int $tenantId,
        ?string $sqlWhere,
        ?string $warehouses,
        ?string $products,
        ?string $provinces,
        int $page,
        int $perPage,
        bool $aggregate = false,
    ): string {
        $orgScope = '';
        if ($warehouses !== null) {
            $orgScope .= "\n      AND C.WarehouseId IN ({$warehouses})";
        }
        if ($provinces !== null) {
            $orgScope .= "\n      AND G.ProvinceId IN ({$provinces})";
        }

        $stockScope = '';
        if ($warehouses !== null) {
            $stockScope .= "\n      AND A.WarehouseId IN ({$warehouses})";
        }
        if ($products !== null) {
            $stockScope .= "\n      AND A.ProductId IN ({$products})";
        }

        $where = '';
        if ($sqlWhere !== null && $sqlWhere !== '') {
            $where = "\nWHERE (".str_replace("''", "'", $sqlWhere).')';
        }

        $orderBy = self::ORDER_BY;
        $selectList = self::DETAIL_COLUMNS;
        $grouping = '';

        if ($aggregate) {
            $selectList = self::AGGREGATE_GROUP_COLUMNS."\n     , SUM([BalanceQty]) AS [BalanceQty]";
            $grouping = "\nGROUP BY ".self::AGGREGATE_GROUP_COLUMNS."\nHAVING SUM([BalanceQty]) <> 0";
            $orderBy = self::AGGREGATE_ORDER_BY;
        }
        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return <<<SQL
SET NOCOUNT ON;

SELECT G.TenantId, G.OrgId, G.OrgNpl, G.OrgEng, G.LLGId, G.LLGNpl, G.LLGEng,
       G.DistrictId, G.DistrictNpl, G.DistrictEng, G.ProvinceId, G.ProvinceNpl, G.ProvinceEng,
       G.HealthFacilityId, C.WarehouseId, C.WarehouseCode, C.WarehouseName, C.WarehouseType
INTO #TempOrgData
FROM [org].[OrganizationHierarchy] G WITH(NOLOCK)
INNER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
    ON G.TenantId = {$tenantId} AND G.TenantId = C.TenantId
    AND G.OrgId = C.BusinessUnitId AND C.Isquarantine = 0{$orgScope};

SELECT * INTO #TempStockTransaction FROM (
    SELECT 0 AS TenantId, 0 AS SeqId, '' AS DocNo, '' AS RefDocNo, 0 AS RefDocType, '' AS ReferenceDoc, '' AS DocReference
    UNION ALL
    SELECT SRD.TenantId, SRD.SeqId,
           CASE WHEN SRD.[DocType] = 1063 THEN SRD.[RefDocNo] ELSE SRD.[DocNo] END,
           SRD.RefDocNo, SRD.RefDocType, SRD.ReferenceDoc, SRD.DocReference
    FROM inventory.StockRefNoDetails SRD WITH (NOLOCK)
    WHERE SRD.TenantId = {$tenantId}
    GROUP BY SRD.TenantId, SRD.SeqId, SRD.DocNo, SRD.RefDocNo, SRD.RefDocType, SRD.ReferenceDoc, SRD.DocReference, SRD.DocType
    UNION ALL
    SELECT SRDH.TenantId, SRDH.SeqId,
           CASE WHEN SRDH.[DocType] = 1063 THEN SRDH.[RefDocNo] ELSE SRDH.[DocNo] END,
           SRDH.RefDocNo, SRDH.RefDocType, SRDH.ReferenceDoc, SRDH.DocReference
    FROM inventory.StockRefNoDetailsHistory SRDH WITH (NOLOCK)
    WHERE SRDH.TenantId = {$tenantId}
    GROUP BY SRDH.TenantId, SRDH.SeqId, SRDH.DocNo, SRDH.RefDocNo, SRDH.RefDocType, SRDH.ReferenceDoc, SRDH.DocReference, SRDH.DocType
) X1;
CREATE NONCLUSTERED INDEX idx_nc_stockTransactionId ON #TempStockTransaction(TenantId, SeqId);

SELECT A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, A.LotNo, A.VVMId,
       CASE WHEN A.QCStatus IN (0,2) THEN 2 ELSE A.QcStatus END AS QCStatus,
       ISNULL(SUM(BalQty),0) AS QCQty
INTO #TempQCQtyTbl
FROM [inventory].[StockTransaction] A WITH (NOLOCK)
WHERE A.TenantId = {$tenantId} AND A.BalQty > 0{$stockScope}
GROUP BY A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, A.LotNo, A.VVMId,
         CASE WHEN A.QCStatus IN (0,2) THEN 2 ELSE A.QcStatus END;

SELECT A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, A.LotNo, A.VVMId,
       ISNULL(ABS(SUM(A.Qty)),0) AS ResQty
INTO #TempResevedTbl
FROM [inventory].[Stock] A WITH (NOLOCK)
WHERE A.TenantId = {$tenantId} AND A.IsReserve = 1{$stockScope}
GROUP BY A.ProductId, A.WarehouseId, A.BatchNo, A.ProgrammeId, A.LotNo, A.VVMId;

SELECT {$selectList}{$totalColumn}
FROM (
    SELECT A.ProductId
        ,B.ProductCode
        ,B.ProductDesc
        ,B.IsVaccine
        ,B.VaccineDose AS 'Presentation (Dose)'
        ,A.BatchNo
        ,A.LotNo
        ,OD.WarehouseId
        ,OD.WarehouseCode
        ,OD.WarehouseName
        ,B.ProductGroupId
        ,D.ListValue AS 'ProductGroup'
        ,E.ListValue AS 'UOM'
        ,SUM(A.BalQty) AS 'BalanceQty'
        ,F.[DonorCode] AS 'ProgrammeCode'
        ,F.[Description] AS 'ProgrammeName'
        ,OD.OrgId AS 'SDPId'
        ,OD.OrgNpl AS 'SDP'
        ,OD.OrgEng AS 'SDPEng'
        ,OD.LLGId AS 'LLGId'
        ,OD.LLGNpl AS 'LLG'
        ,OD.LLGEng AS 'LLGEng'
        ,OD.DistrictId AS 'DistrictId'
        ,OD.DistrictNpl AS 'District'
        ,OD.DistrictEng AS 'DistrictEng'
        ,OD.ProvinceId AS 'ProvinceId'
        ,OD.ProvinceNpl AS 'Province'
        ,OD.ProvinceEng AS 'ProvinceEng'
        ,H.ListValue AS 'HealthFacility'
        ,A.ExpiryDate
        ,CASE WHEN B.IsVaccine = 1 THEN 'True' ELSE 'False' END AS 'Vaccine'
        ,(SUM(A.BalQty) - SUM(ISNULL(QUR.QCQty,0))) * B.VaccineDose AS 'Quantity in Doses'
        ,WTYPE.ListValue AS 'WarehouseType'
        ,OD.WarehouseType AS 'WarehouseTypeId'
        ,T.ReferenceDoc AS 'SourceReferenceDoc'
        ,CASE WHEN T.RefDocNo IS NULL OR T.RefDocNo = '' THEN T.DocNo ELSE T.RefDocNo END AS 'SourceDoc'
        ,CASE WHEN A.QcStatus = 1 THEN 'QC Pending' WHEN A.QcStatus IN (0,2) THEN 'QC Passed' WHEN A.QcStatus = 3 THEN 'QC Failed' WHEN A.QcStatus = 6 THEN 'Quarantine' ELSE '' END AS 'QCStatus'
        ,CASE WHEN A.QcStatus <> 6 THEN ISNULL(I.QCQty,0) ELSE 0 END AS 'QC Pending Quantity'
        ,CASE WHEN A.QcStatus <> 6 THEN ISNULL(IA.QCQty,0) ELSE 0 END AS 'QC Passed Quantity'
        ,CASE WHEN A.QcStatus <> 6 THEN ISNULL(IB.QCQty,0) ELSE 0 END AS 'QC Failed Quantity'
        ,CASE WHEN A.QcStatus <> 6 THEN ISNULL(J.ResQty,0) ELSE 0 END AS 'Reserved Quantity'
        ,CASE WHEN A.QcStatus <> 6 THEN (((ISNULL(SUM(A.BalQty),0) - ISNULL(J.ResQty,0)) - ISNULL(I.QCQty,0)) - ISNULL(IB.QCQty,0)) ELSE 0 END AS 'Available for Allocation Quantity'
        ,'N/A' AS 'Damaged Quantity'
        ,CASE WHEN A.QcStatus = 6 THEN ISNULL(QUR.QCQty,0) ELSE 0 END AS 'Qurantine Quantity'
    FROM [inventory].[StockTransaction] A WITH (NOLOCK)
    INNER JOIN [inventory].[Product] B WITH (NOLOCK)
        ON A.TenantId = {$tenantId}
        AND A.Doctype NOT IN (1269,1266,1270)
        AND A.TenantId = B.TenantId
        AND A.ProductId = B.ProductId{$stockScope}
    INNER JOIN #TempOrgData OD
        ON A.TenantId = OD.TenantId AND A.WarehouseId = OD.WarehouseId
    INNER JOIN [system].[ListValue] D
        ON B.TenantId = D.TenantId AND B.OrgId = D.OrgId AND D.ListId = 27 AND D.ListValueId = B.ProductGroupId
    INNER JOIN [system].[ListValue] E
        ON B.TenantId = E.TenantId AND B.OrgId = E.OrgId AND E.ListId = 88 AND E.ListValueId = B.UOMId
    INNER JOIN [purchase].[Donor] F WITH (NOLOCK)
        ON F.TenantID = A.TenantId AND F.DonorId = A.ProgrammeId
    INNER JOIN [system].[ListValue] H
        ON OD.TenantId = H.TenantId AND H.OrgId = A.OrgId AND H.ListId = 117 AND H.ListValueId = OD.HealthFacilityId
    INNER JOIN #TempStockTransaction T
        ON A.TenantId = T.TenantId AND A.SeqId = T.SeqId
    LEFT JOIN [system].[ListValue] WTYPE WITH(NOLOCK)
        ON A.TenantId = WTYPE.TenantId AND A.[OrgId] = WTYPE.[OrgId]
        AND OD.WarehouseType = WTYPE.ListValueId AND WTYPE.ListId = 144
    LEFT JOIN #TempQCQtyTbl I
        ON I.ProductId = A.ProductId AND I.WarehouseId = A.WarehouseId AND I.BatchNo = A.BatchNo
        AND I.LotNo = A.LotNo AND I.VVMId = A.VVMId AND I.ProgrammeId = A.ProgrammeId AND I.QCStatus IN (1)
    LEFT JOIN #TempQCQtyTbl IA
        ON IA.ProductId = A.ProductId AND IA.WarehouseId = A.WarehouseId AND IA.BatchNo = A.BatchNo
        AND IA.LotNo = A.LotNo AND IA.VVMId = A.VVMId AND IA.ProgrammeId = A.ProgrammeId AND IA.QCStatus IN (2,0)
    LEFT JOIN #TempQCQtyTbl IB
        ON IB.ProductId = A.ProductId AND IB.WarehouseId = A.WarehouseId AND IB.BatchNo = A.BatchNo
        AND IB.LotNo = A.LotNo AND IB.VVMId = A.VVMId AND IB.ProgrammeId = A.ProgrammeId AND IB.QCStatus IN (3)
    LEFT JOIN #TempResevedTbl J
        ON J.ProductId = A.ProductId AND J.WarehouseId = A.WarehouseId AND J.BatchNo = A.BatchNo
        AND J.LotNo = A.LotNo AND J.VVMId = A.VVMId AND J.ProgrammeId = A.ProgrammeId
    LEFT JOIN #TempQCQtyTbl QUR
        ON QUR.ProductId = A.ProductId AND QUR.WarehouseId = A.WarehouseId AND QUR.BatchNo = A.BatchNo
        AND QUR.LotNo = A.LotNo AND QUR.VVMId = A.VVMId AND QUR.ProgrammeId = A.ProgrammeId AND QUR.QcStatus IN (6)
    GROUP BY A.ProductId, B.ProductCode, B.ProductDesc, B.IsVaccine, B.VaccineDose, A.BatchNo,
        A.LotNo, OD.WarehouseId, OD.WarehouseCode, OD.WarehouseName, B.ProductGroupId,
        D.ListValue, E.ListValue, F.[DonorCode], F.[Description], OD.OrgId, OD.OrgNpl, OD.OrgEng,
        OD.LLGId, OD.LLGNpl, OD.LLGEng, OD.DistrictId, OD.DistrictNpl, OD.DistrictEng,
        OD.ProvinceId, OD.ProvinceNpl, OD.ProvinceEng, H.ListValue, A.ExpiryDate, WTYPE.ListValue,
        OD.WarehouseType, T.ReferenceDoc,
        CASE WHEN T.RefDocNo IS NULL OR T.RefDocNo = '' THEN T.DocNo ELSE T.RefDocNo END,
        CASE WHEN A.QcStatus = 1 THEN 'QC Pending' WHEN A.QcStatus IN (0,2) THEN 'QC Passed' WHEN A.QcStatus = 3 THEN 'QC Failed' WHEN A.QcStatus = 6 THEN 'Quarantine' ELSE '' END,
        I.QCQty, IA.QCQty, IB.QCQty, J.ResQty, QUR.QCQty, A.QcStatus
) X{$where}{$grouping}
{$orderBy}{$paging}
SQL;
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
