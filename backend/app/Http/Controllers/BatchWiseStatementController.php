<?php

namespace App\Http\Controllers;

use App\Services\ErpBatchWiseStatementQuery;
use App\Services\ErpReportAccess;
use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class BatchWiseStatementController extends Controller
{
    private const FORM_ID = 6302;

    private const DEFAULT_PER_PAGE = 200;

    private const MAX_PER_PAGE = 2000;

    private const COLUMN_MAP = [
        'Transaction Date' => 'transactionDate',
        'Transaction Type' => 'transactionType',
        'Transaction No' => 'transactionNo',
        'Product Code' => 'productCode',
        'Product Description' => 'productDesc',
        'Warehouse Name' => 'warehouseName',
        'UOM' => 'uom',
        'Batch No' => 'batchNo',
        'Expiry Date' => 'expiryDate',
        'SourceDoc' => 'sourceDoc',
        'SourceReferenceDoc' => 'sourceReferenceDoc',
        'Received Qty' => 'receivedQty',
        'Issued Qty' => 'issuedQty',
        'Balance Qty' => 'balanceQty',
        'Remark' => 'remark',
    ];

    private const NUMERIC_KEYS = ['receivedQty', 'issuedQty', 'balanceQty'];

    private const DATE_KEYS = ['transactionDate', 'expiryDate'];

    public function show(Request $request)
    {
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'warehouse_ids' => ['nullable', 'array'],
            'warehouse_ids.*' => ['integer'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['integer'],
            'province_ids' => ['nullable', 'array'],
            'province_ids.*' => ['integer'],
            'district_ids' => ['nullable', 'array'],
            'district_ids.*' => ['integer'],
            'llg_ids' => ['nullable', 'array'],
            'llg_ids.*' => ['integer'],
            'sdp_ids' => ['nullable', 'array'],
            'sdp_ids.*' => ['integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');
        $orgId = (int) $user->org_id;
        $userId = (int) $user->erp_user_id;

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $productIds = self::idList($validated['product_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $districtIds = self::idList($validated['district_ids'] ?? null);
        $llgIds = self::idList($validated['llg_ids'] ?? null);
        $sdpIds = self::idList($validated['sdp_ids'] ?? null);
        $templatePeriodId = null;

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

            $warehouseIds = $scope['warehouseIds'];
            $productIds = $scope['productIds'];
            $provinceIds = $scope['provinceIds'];
            $districtIds = $scope['districtIds'];
            $llgIds = $scope['llgIds'];
            $sdpIds = $scope['sdpIds'];
            $templatePeriodId = $scope['periodId'];
        }

        // As in v3, the fiscal year is the only required filter. With no warehouse, product or
        // region chosen, the report covers the whole organization.

        $warehouseIds = ErpReportAccess::limitWarehouses($user, $warehouseIds);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        $total = null;

        try {
            // The report covers a whole fiscal period: the template's, or the one containing From.
            $period = ErpBatchWiseStatementQuery::fiscalPeriod(
                $tenantId,
                $orgId,
                $userId,
                $templatePeriodId,
                $validated['from_date'] ?? date('Y-m-d'),
            );

            if ($period === null) {
                throw ValidationException::withMessages([
                    'from_date' => 'Choose a fiscal year before running this report.',
                ]);
            }

            $rows = ErpBatchWiseStatementQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                periodId: $period['periodId'],
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                provinceIds: $provinceIds,
                districtIds: $districtIds,
                llgIds: $llgIds,
                sdpIds: $sdpIds,
                page: $page,
                perPage: $perPage,
                total: $total,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        return response()->json([
            'items' => array_map([self::class, 'mapRow'], $rows),
            'period' => ['from_date' => $period['fromDate'], 'to_date' => $period['toDate']],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total ?? count($rows),
                'total_pages' => $perPage > 0 ? (int) ceil(($total ?? count($rows)) / $perPage) : 1,
            ],
        ]);
    }

    private static function mapRow(array $row): array
    {
        $mapped = [];

        foreach (self::COLUMN_MAP as $sqlColumn => $key) {
            $value = $row[$sqlColumn] ?? null;

            if (in_array($key, self::NUMERIC_KEYS, true)) {
                $value = is_numeric($value) ? (float) $value : null;
            } elseif (in_array($key, self::DATE_KEYS, true)) {
                $value = is_string($value) && (int) substr($value, 0, 4) >= 1900
                    ? substr($value, 0, 10)
                    : null;
            } elseif (is_string($value)) {
                $value = trim($value);
                if ($value === '[]' || $value === '') {
                    $value = null;
                }
            }

            $mapped[$key] = $value;
        }

        return $mapped;
    }

    private static function idList(?array $ids): ?string
    {
        if ($ids === null || $ids === []) {
            return null;
        }

        return implode(',', array_map('intval', $ids));
    }
}
