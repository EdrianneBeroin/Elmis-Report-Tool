<?php

namespace App\Http\Controllers;

use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use App\Services\ErpStockDetailQuery;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class StockDetailReportController extends Controller
{
    private const FORM_ID = 6369;

    private const DEFAULT_PER_PAGE = 200;

    private const MAX_PER_PAGE = 2000;

    /**
     * Raw ERP column name => the key we expose. The proc emits 77 columns; these are the
     * ones the Stock Detail layout shows, in the ERP's own DisplayOrder.
     *
     * @var array<string, string>
     */
    private const COLUMN_MAP = [
        'Transaction Type' => 'transactionType',
        'Transaction No' => 'transactionNo',
        'Transaction Date' => 'transactionDate',
        'DocDate' => 'docDate',
        'Product Code' => 'productCode',
        'Product Description' => 'productDesc',
        'ProductGroup' => 'productGroup',
        'Warehouse Code' => 'warehouseCode',
        'Warehouse Name' => 'warehouseName',
        'BinCode' => 'binCode',
        'Batch No' => 'batchNo',
        'Lot No' => 'lotNo',
        'Expiry Date' => 'expiryDate',
        'UOM' => 'uom',
        'Received Qty' => 'receivedQty',
        'Issued Qty' => 'issuedQty',
        'Balance Qty' => 'balanceQty',
        'Unit Cost' => 'unitCost',
        'Stock Value' => 'stockValue',
        'QC Status' => 'qcStatus',
        'BatchQCStatus' => 'batchQcStatus',
        'Against Name' => 'againstName',
        'Province' => 'province',
        'District' => 'district',
        'LLG' => 'llg',
        'SDP' => 'sdp',
        'WarehouseType' => 'warehouseType',
        'ProgrammeCode' => 'programmeCode',
        'ProgrammeName' => 'programmeName',
        'PTRNo' => 'ptrNo',
        'BLNo' => 'blNo',
        'RISNo' => 'risNo',
        'RSDNo' => 'rsdNo',
        'GPNo' => 'gpNo',
        'NODNo' => 'nodNo',
        'RFINo' => 'rfiNo',
        'SourceDocRefDocNo_2' => 'contractNo',
        'DonorName' => 'donorName',
        'Remark' => 'remark',
    ];

    /** @var list<string> */
    private const NUMERIC_KEYS = [
        'receivedQty', 'issuedQty', 'balanceQty', 'unitCost', 'stockValue',
    ];

    /** @var list<string> */
    private const DATE_KEYS = ['transactionDate', 'docDate', 'expiryDate'];

    public function show(Request $request)
    {
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'warehouse_ids' => ['nullable', 'array'],
            'warehouse_ids.*' => ['integer'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['integer'],
            'province_ids' => ['nullable', 'array'],
            'province_ids.*' => ['integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');
        $orgId = (int) $user->org_id;
        $userId = (int) $user->erp_user_id;

        $sqlWhere = null;
        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $productIds = self::idList($validated['product_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);

        if (! empty($validated['template_id'])) {
            $erpTemplateId = (int) $validated['template_id'];

            if (! ErpReportTemplateDirectory::isGrantedTo($tenantId, self::FORM_ID, $userId, $orgId, $erpTemplateId)) {
                throw ValidationException::withMessages([
                    'template_id' => 'This saved template is not available to your account.',
                ]);
            }

            try {
                $scope = ErpReportTemplateResolver::resolve($tenantId, $erpTemplateId);
            } catch (Throwable $e) {
                report($e);

                return response()->json([
                    'message' => 'Could not load live report data from the ERP.',
                ], 502);
            }

            if ($scope === null) {
                throw ValidationException::withMessages([
                    'template_id' => 'The ERP no longer has this saved template.',
                ]);
            }

            $sqlWhere = $scope['sqlWhere'];
            $warehouseIds = $scope['warehouseIds'];
            $productIds = $scope['productIds'];
            $provinceIds = $scope['provinceIds'];
        }

        // The ERP pre-fills the warehouse filter from admin.User.WarehouseId, so a run with
        // the template dropdown on --None-- and nothing typed is still scoped to the user's
        // own warehouse rather than the whole country. Without this our reports would either
        // refuse to run or scan everything, neither of which is what eLMIS does.
        if ($warehouseIds === null && $productIds === null && $provinceIds === null
            && $user->warehouse_id !== null) {
            $warehouseIds = (string) $user->warehouse_id;
        }

        // This one walks every stock transaction, so a genuinely unscoped run is refused
        // rather than left to crawl. Users with a default warehouse never reach this.
        if ($warehouseIds === null && $productIds === null && $provinceIds === null) {
            throw ValidationException::withMessages([
                'template_id' => 'Choose a saved template or a warehouse/province scope before running this report.',
            ]);
        }

        // The range only bounds the ledger window; the ERP defaults it the same way.
        $fromDate = $validated['from_date'] ?? date('Y-01-01');
        $toDate = $validated['to_date'] ?? date('Y-m-d');

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        $total = null;

        try {
            $rows = ErpStockDetailQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                sqlWhere: $sqlWhere,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                productGroupIds: null,
                provinceIds: $provinceIds,
                districtIds: null,
                llgIds: null,
                sdpIds: null,
                fromDate: $fromDate,
                toDate: $toDate,
                periodId: 0,
                page: $page,
                perPage: $perPage,
                total: $total,
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        return response()->json([
            'items' => array_map([self::class, 'mapRow'], $rows),
            'period' => ['from_date' => $fromDate, 'to_date' => $toDate],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total ?? count($rows),
                'total_pages' => $perPage > 0 ? (int) ceil(($total ?? count($rows)) / $perPage) : 1,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function mapRow(array $row): array
    {
        $mapped = [];

        foreach (self::COLUMN_MAP as $sqlColumn => $key) {
            $value = $row[$sqlColumn] ?? null;

            if (in_array($key, self::NUMERIC_KEYS, true)) {
                $value = is_numeric($value) ? (float) $value : 0;
            } elseif (in_array($key, self::DATE_KEYS, true)) {
                // The proc substitutes 1753-01-01 for "no date"; showing that helps nobody.
                $value = is_string($value) && ! str_starts_with($value, '1753-01-01')
                    ? substr($value, 0, 10)
                    : null;
            }

            $mapped[$key] = $value;
        }

        return $mapped;
    }

    /**
     * @param  array<int, int|string>|null  $ids
     */
    private static function idList(?array $ids): ?string
    {
        if ($ids === null || $ids === []) {
            return null;
        }

        return implode(',', array_map('intval', $ids));
    }
}
