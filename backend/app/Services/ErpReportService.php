<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpReportService
{
    private const A10_GROUP_COLUMNS = [
        'ProductId', 'ProductCode', 'ProductDesc', 'IsVaccine', 'DosePerPatient',
        'DoseDuration', 'DoseDurationType', 'ProductGroupId', 'ProductGroup',
        'PackingLevelCode', 'DefaultUOM', 'IsReportingUOM', 'PackingUnit', 'PackingQty',
        'Length', 'LengthUom', 'Width', 'WidthUom', 'Height', 'HeightUom', 'Volume',
        'VolumeUom', 'NetWeight', 'NetWeightUom', 'GrossWeight', 'GrossWeightUom',
        'Capacity', 'CapacityUom', 'WarehouseId', 'WarehouseCode', 'WarehouseName',
        'BatchNo', 'UnitCost', 'BinCode', 'BinName', 'ManufactureDate', 'ExpiryDate',
        'ShelfLife', 'QcStatus', 'ProgrammeCode', 'ProgrammeName', 'SourceDocno',
        'SourceDocDate', 'SourceDocRefDocNo_1', 'Source_of_SuppLier_Consignor',
        'SourceDocRefDocNo_2', 'SourceDocRefDocNo_3', 'SourceDocRefDocNo_4',
        'SourceDocRefNo', 'ProvinceId', 'ProvinceEng', 'ProvinceCode', 'DistrictId',
        'DistrictCode', 'DistrictEng', 'LLGId', 'LLGCode', 'LLGEng', 'SDPId', 'SDPCode',
        'SDPEng', 'HealthFacilityType', 'WarehouseType', 'WarehouseTypeId', 'GrnDate',
        'StockAgingInMonths', 'RemainingMonthsBeforeExpire', 'GrossWeightUomId',
    ];

    private const A10_TOTAL_COLUMN = '__total';

    private const A10_MEASURE_COLUMNS = [
        'MonthId', 'yearId', 'PeriodId', 'Post Date', 'BalQty', 'Received Qty', 'Issued Qty',
        'Qty', 'Stock Value', 'SeqId', 'CreatedDate', 'Type', 'QC Pending Quantity',
        'QC Passed Quantity', 'QC Failed Quantity', 'Reserved Quantity',
        'Available for Allocation Quantity', 'Damaged Quantity', 'Quarantine Quantity',
    ];

    private const A10_FORMATTED_DATE_COLUMNS = ['ManufactureDate', 'ExpiryDate'];

    private const A10_COLUMN_MAP = [
        'ProductId' => 'productId',
        'ProductCode' => 'productCode',
        'ProductDesc' => 'productDesc',
        'IsVaccine' => 'isVaccine',
        'DosePerPatient' => 'dosePerPatient',
        'DoseDuration' => 'doseDuration',
        'DoseDurationType' => 'doseDurationType',
        'ProductGroupId' => 'productGroupId',
        'ProductGroup' => 'productGroup',
        'PackingLevelCode' => 'packingLevelCode',
        'DefaultUOM' => 'defaultUOM',
        'IsReportingUOM' => 'isReportingUOM',
        'PackingUnit' => 'packingUnit',
        'PackingQty' => 'packingQty',
        'Length' => 'length',
        'LengthUom' => 'lengthUom',
        'Width' => 'width',
        'WidthUom' => 'widthUom',
        'Height' => 'height',
        'HeightUom' => 'heightUom',
        'Volume' => 'volume',
        'VolumeUom' => 'volumeUom',
        'NetWeight' => 'netWeight',
        'NetWeightUom' => 'netWeightUom',
        'GrossWeight' => 'grossWeight',
        'GrossWeightUom' => 'grossWeightUom',
        'Capacity' => 'capacity',
        'CapacityUom' => 'capacityUom',
        'WarehouseId' => 'warehouseId',
        'WarehouseCode' => 'warehouseCode',
        'WarehouseName' => 'warehouseName',
        'BalQty' => 'balQty',
        'BatchNo' => 'batchNo',
        'UnitCost' => 'unitCost',
        'BinCode' => 'binCode',
        'BinName' => 'binName',
        'ManufactureDate' => 'manufactureDate',
        'ExpiryDate' => 'expiryDate',
        'ShelfLife' => 'shelfLife',
        'QcStatus' => 'qcStatus',
        'ProgrammeCode' => 'programmeCode',
        'ProgrammeName' => 'programmeName',
        'SourceDocno' => 'sourceDocno',
        'SourceDocDate' => 'sourceDocDate',
        'SourceDocRefDocNo_1' => 'sourceDocRefDocNo1',
        'Source_of_SuppLier_Consignor' => 'sourceOfSupplierConsignor',
        'SourceDocRefDocNo_2' => 'sourceDocRefDocNo2',
        'SourceDocRefDocNo_3' => 'sourceDocRefDocNo3',
        'SourceDocRefDocNo_4' => 'sourceDocRefDocNo4',
        'SourceDocRefNo' => 'sourceDocRefNo',
        'ProvinceId' => 'provinceId',
        'ProvinceEng' => 'provinceEng',
        'ProvinceCode' => 'provinceCode',
        'DistrictId' => 'districtId',
        'DistrictCode' => 'districtCode',
        'DistrictEng' => 'districtEng',
        'LLGId' => 'llgId',
        'LLGCode' => 'llgCode',
        'LLGEng' => 'llgEng',
        'SDPId' => 'sdpId',
        'SDPCode' => 'sdpCode',
        'SDPEng' => 'sdpEng',
        'HealthFacilityType' => 'healthFacilityType',
        'WarehouseTypeId' => 'warehouseTypeId',
        'WarehouseType' => 'warehouseType',
        'MonthId' => 'monthId',
        'yearId' => 'yearId',
        'PeriodId' => 'periodId',
        'GrnDate' => 'grnDate',
        'StockAgingInMonths' => 'stockAgingInMonths',
        'RemainingMonthsBeforeExpire' => 'remainingMonthsBeforeExpire',
        'Post Date' => 'postDate',
        'Received Qty' => 'receivedQty',
        'Issued Qty' => 'issuedQty',
        'Qty' => 'qty',
        'Stock Value' => 'stockValue',
        'SeqId' => 'seqId',
        'CreatedDate' => 'createdDate',
        'Type' => 'type',
        'GrossWeightUomId' => 'grossWeightUomId',
        'QC Pending Quantity' => 'qcPendingQuantity',
        'QC Passed Quantity' => 'qcPassedQuantity',
        'QC Failed Quantity' => 'qcFailedQuantity',
        'Reserved Quantity' => 'reservedQuantity',
        'Available for Allocation Quantity' => 'availableForAllocationQuantity',
        'Damaged Quantity' => 'damagedQuantity',
        'Quarantine Quantity' => 'quarantineQuantity',
    ];

    /**
     * @param  string|null  $sqlWhere  A single WHERE condition, e.g. "([ProgrammeCode] LIKE '%HIV%')".
     * @param  string|null  $warehouseIds  Comma-separated warehouse IDs, or null for unrestricted.
     * @param  string|null  $productIds  Comma-separated product IDs, or null for unrestricted. This is
     * @param  string|null  $provinceIds  Comma-separated province/region OrgIds (FillPostOrg1 in the
     */
    public static function getA10MonthlyInventory(
        int $tenantId,
        int $orgId,
        int $userId,
        string $fromDate,
        string $toDate,
        ?string $sqlWhere,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        ?int $quarterId,
        ?int $periodId,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
    ): array {
        $total = 0;

        if ($quarterId === null || $periodId === null) {
            return [];
        }

        $scope = ErpCurrentPeriodResolver::monthScope($tenantId, $orgId, $periodId, $quarterId);
        if ($scope === null) {
            return [];
        }

        $sql = self::buildA10Sql(
            tenantId: $tenantId,
            periodId: $periodId,
            monthId: $quarterId,
            yearId: $scope['yearId'],
            minYear: $scope['minYear'],
            minMonth: $scope['minMonth'],
            dateFormat: self::orgDateFormat($tenantId, $orgId),
            sqlWhere: $sqlWhere,
            warehouseIds: $warehouseIds,
            productIds: $productIds,
            provinceIds: $provinceIds,
            page: $page,
            perPage: $perPage,
        );

        $pdo = DB::connection('sqlsrv_report')->getPdo();
        $stmt = $pdo->prepare($sql);
        $stmt->execute();

        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($perPage > 0) {
                $total = (int) ($row[self::A10_TOTAL_COLUMN] ?? 0);
                unset($row[self::A10_TOTAL_COLUMN]);
            }
            $rows[] = self::mapA10Row($row);
        }

        if ($perPage <= 0) {
            $total = count($rows);
        }

        return $rows;
    }

    private static function buildA10Sql(
        int $tenantId,
        int $periodId,
        int $monthId,
        int $yearId,
        int $minYear,
        int $minMonth,
        string $dateFormat,
        ?string $sqlWhere,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        int $page = 1,
        int $perPage = 0,
    ): string {
        $inner = implode(', ', array_map(static fn ($c) => "[{$c}]", self::A10_GROUP_COLUMNS));
        $groupBy = $inner;

        $outerCols = [];
        foreach (self::A10_GROUP_COLUMNS as $column) {
            $outerCols[] = in_array($column, self::A10_FORMATTED_DATE_COLUMNS, true)
                ? sprintf(
                    "CASE WHEN CONVERT(DATE, Z.[%s]) = '1753-01-01' THEN NULL"
                    ." ELSE FORMAT(CONVERT(DATE, Z.[%s]), '%s') END AS [%s]",
                    $column, $column, $dateFormat, $column,
                )
                : "Z.[{$column}]";
        }
        foreach (self::A10_MEASURE_COLUMNS as $column) {
            $outerCols[] = "Z.[{$column}]";
        }
        $outerSelect = implode("\n     , ", $outerCols);

        $scope = '';
        foreach ([
            'WarehouseId' => $warehouseIds,
            'ProductId' => $productIds,
            'ProvinceId' => $provinceIds,
        ] as $column => $ids) {
            $list = self::intList($ids);
            if ($list !== null) {
                $scope .= "\n      AND [{$column}] IN ({$list})";
            }
        }

        $where = '';
        if ($sqlWhere !== null && $sqlWhere !== '') {
            $where = "\nWHERE (".str_replace("''", "'", $sqlWhere).')';
        }

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::A10_TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return "
SELECT {$outerSelect}{$totalColumn}
FROM (
    SELECT {$inner}
         , {$monthId} AS [MonthId]
         , {$yearId} AS [yearId]
         , {$periodId} AS [PeriodId]
         , '1753-01-01' AS [Post Date]
         , SUM([BalQty]) AS [BalQty]
         , 0 AS [Received Qty]
         , 0 AS [Issued Qty]
         , 0 AS [Qty]
         , SUM(CASE WHEN [PeriodId] = {$periodId} AND [MonthId] = {$monthId} THEN [Stock Value] ELSE 0 END) AS [Stock Value]
         , 0 AS [SeqId]
         , '1753-01-01' AS [CreatedDate]
         , '' AS [Type]
         , SUM([QC Pending Quantity]) AS [QC Pending Quantity]
         , SUM([QC Passed Quantity]) AS [QC Passed Quantity]
         , SUM([QC Failed Quantity]) AS [QC Failed Quantity]
         , SUM([Reserved Quantity]) AS [Reserved Quantity]
         , SUM([Available for Allocation Quantity]) AS [Available for Allocation Quantity]
         , 'N/A' AS [Damaged Quantity]
         , SUM([Quarantine Quantity]) AS [Quarantine Quantity]
    FROM [schedule].[LocationMapAndMonthlyInventoryReport] WITH(NOLOCK)
    WHERE [TenantId] = {$tenantId}
      AND (
            ([yearId] < {$minYear} OR ([yearId] = {$minYear} AND [MonthId] <= {$minMonth}))
            OR ([PeriodId] = {$periodId} AND [MonthId] = {$monthId})
          ){$scope}
    GROUP BY {$groupBy}
    HAVING SUM([BalQty]) > 0
) Z{$where}
".self::a10OrderBy().$paging;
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

    private static function orgDateFormat(int $tenantId, int $orgId): string
    {
        $row = DB::connection('sqlsrv_report')->selectOne(
            'SELECT [DateFormat] FROM [org].[Organization] WITH(NOLOCK) WHERE TenantId = ? AND OrgId = ?',
            [$tenantId, $orgId],
        );

        $format = $row->DateFormat ?? null;

        return is_string($format) && preg_match('#^[dMyHhmst/:\-. ]{1,32}$#', $format) === 1
            ? $format
            : 'MM/dd/yyyy';
    }

    /**
     * @param  string|null  $sqlWhere  A single WHERE condition, e.g. "([HealthFacilityType] LIKE '%RHU%')".
     * @param  string|null  $warehouseIds  Comma-separated warehouse IDs (FillWare, filter:1 —
     * @param  string|null  $productIds  Comma-separated product IDs (FillProd -> @ProductString), or
     * @param  string|null  $provinceIds  Comma-separated province/region OrgIds (FillPostOrg1 ->
     */
    public static function getStockAvailabilityAndStatus(
        int $tenantId,
        int $orgId,
        int $userId,
        string $fromDate,
        string $toDate,
        ?string $sqlWhere,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        ?int $periodId,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
        bool $aggregate = true,
    ): array {
        // The printed report is one line per product and programme, summed across batches.
        // Aggregating in SQL keeps pagination and the row total consistent with what is shown.
        $rows = ErpStockStatusQuery::run(
            tenantId: $tenantId,
            sqlWhere: $sqlWhere,
            warehouseIds: $warehouseIds,
            productIds: $productIds,
            provinceIds: $provinceIds,
            page: $page,
            perPage: $perPage,
            total: $total,
            aggregate: $aggregate,
        );

        return array_map([self::class, 'mapStockStatusRow'], $rows);
    }

    private static function fetchLargestRowset(\PDOStatement $stmt, callable $mapRow): array
    {
        $rows = [];
        do {
            if ($stmt->columnCount() > 10) {
                $candidate = [];
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $candidate[] = $mapRow($row);
                }
                if (count($candidate) > count($rows)) {
                    $rows = $candidate;
                }
            }
        } while ($stmt->nextRowset());

        return $rows;
    }

    private static function literal(?string $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        return "N'".str_replace("'", "''", $value)."'";
    }

    private const A10_NUMERIC_KEYS = [
        'dosePerPatient', 'doseDuration', 'packingQty', 'length', 'width', 'height',
        'volume', 'netWeight', 'grossWeight', 'capacity', 'balQty', 'unitCost', 'shelfLife',
        'monthId', 'yearId', 'periodId', 'stockAgingInMonths', 'remainingMonthsBeforeExpire',
        'receivedQty', 'issuedQty', 'qty', 'stockValue', 'seqId', 'qcPendingQuantity',
        'qcPassedQuantity', 'qcFailedQuantity', 'reservedQuantity',
        'availableForAllocationQuantity', 'damagedQuantity', 'quarantineQuantity',
    ];

    /**
     * ORDER BY the grouping key, in the order the GROUP BY declares it. Sorting on the raw
     * columns rather than the SELECT aliases matters for the dates: ExpiryDate is projected
     * as a formatted MM/dd/yyyy string, which would sort by month.
     */
    private static function a10OrderBy(): string
    {
        return 'ORDER BY '.implode(', ', array_map(
            static fn ($c) => "Z.[{$c}]",
            self::A10_GROUP_COLUMNS,
        ));
    }

    private const A10_DATE_KEYS = [
        'manufactureDate', 'expiryDate', 'sourceDocDate', 'grnDate', 'postDate', 'createdDate',
    ];

    private static function mapA10Row(array $row): array
    {
        $mapped = [];
        foreach (self::A10_COLUMN_MAP as $sqlColumn => $key) {
            $value = $row[$sqlColumn] ?? null;
            if (in_array($key, self::A10_NUMERIC_KEYS, true)) {
                $value = is_numeric($value) ? (float) $value : 0;
            } elseif (in_array($key, self::A10_DATE_KEYS, true)) {
                $value = is_string($value) && str_starts_with($value, '1753-01-01') ? null : $value;
            }
            $mapped[$key] = $value;
        }

        return $mapped;
    }

    private const STOCK_STATUS_COLUMN_MAP = [
        'ProductId' => 'productId',
        'ProductCode' => 'productCode',
        'ProductDesc' => 'productDesc',
        'IsVaccine' => 'isVaccine',
        'BatchNo' => 'batchNo',
        'LotNo' => 'lotNo',
        'WarehouseId' => 'warehouseId',
        'WarehouseCode' => 'warehouseCode',
        'WarehouseName' => 'warehouseName',
        'ProductGroupId' => 'productGroupId',
        'ProductGroup' => 'productGroup',
        'UOM' => 'uom',
        'BalanceQty' => 'balanceQty',
        'ProgrammeCode' => 'programmeCode',
        'ProgrammeName' => 'programmeName',
        'SDPId' => 'sdpId',
        'SDP' => 'sdp',
        'SDPEng' => 'sdpEng',
        'LLGId' => 'llgId',
        'LLG' => 'llg',
        'LLGEng' => 'llgEng',
        'DistrictId' => 'districtId',
        'District' => 'district',
        'DistrictEng' => 'districtEng',
        'ProvinceId' => 'provinceId',
        'Province' => 'province',
        'ProvinceEng' => 'provinceEng',
        'HealthFacility' => 'healthFacility',
        'Presentation (Dose)' => 'presentationDose',
        'Vaccine' => 'vaccine',
        'Quantity in Doses' => 'quantityInDoses',
        'ExpiryDate' => 'expiryDate',
        'WarehouseTypeId' => 'warehouseTypeId',
        'WarehouseType' => 'warehouseType',
        'SourceReferenceDoc' => 'sourceReferenceDoc',
        'SourceDoc' => 'sourceDoc',
        'QC Pending Quantity' => 'qcPendingQuantity',
        'QC Passed Quantity' => 'qcPassedQuantity',
        'QC Failed Quantity' => 'qcFailedQuantity',
        'Reserved Quantity' => 'reservedQuantity',
        'Available for Allocation Quantity' => 'availableForAllocationQuantity',
        'Damaged Quantity' => 'damagedQuantity',
        'Qurantine Quantity' => 'quarantineQuantity',
        'QCStatus' => 'qcStatus',
    ];

    private const STOCK_STATUS_NUMERIC_KEYS = [
        'balanceQty', 'quantityInDoses', 'qcPendingQuantity', 'qcPassedQuantity',
        'qcFailedQuantity', 'reservedQuantity', 'availableForAllocationQuantity',
        'damagedQuantity', 'quarantineQuantity',
    ];

    private static function mapStockStatusRow(array $row): array
    {
        $mapped = [];
        foreach (self::STOCK_STATUS_COLUMN_MAP as $sqlColumn => $key) {
            $value = $row[$sqlColumn] ?? null;
            if (in_array($key, self::STOCK_STATUS_NUMERIC_KEYS, true)) {
                $value = is_numeric($value) ? (float) $value : 0;
            }
            $mapped[$key] = $value;
        }

        return $mapped;
    }
}
