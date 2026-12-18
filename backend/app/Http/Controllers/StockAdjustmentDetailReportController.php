<?php

namespace App\Http\Controllers;

use App\Services\ErpStockAdjustmentDetailQuery;
use App\Services\ErpReportAccess;
use Illuminate\Http\Request;
use Throwable;

class StockAdjustmentDetailReportController extends Controller
{
    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'warehouse_ids' => ['nullable', 'array'],
            'warehouse_ids.*' => ['integer'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['integer'],
            'product_group_ids' => ['nullable', 'array'],
            'product_group_ids.*' => ['integer'],
            'province_ids' => ['nullable', 'array'],
            'province_ids.*' => ['integer'],
            'district_ids' => ['nullable', 'array'],
            'district_ids.*' => ['integer'],
            'llg_ids' => ['nullable', 'array'],
            'llg_ids.*' => ['integer'],
            'sdp_ids' => ['nullable', 'array'],
            'sdp_ids.*' => ['integer'],
            'adjustment_reason_ids' => ['nullable', 'array'],
            'adjustment_reason_ids.*' => ['integer', 'min:0'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');
        $orgId = (int) $user->org_id;
        $userId = (int) $user->erp_user_id;

        $fromDate = $validated['from_date'] ?? date('Y').'-01-01';
        $toDate = $validated['to_date'] ?? date('Y-m-d');

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $productIds = self::idList($validated['product_ids'] ?? null);
        $productGroupIds = self::idList($validated['product_group_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $districtIds = self::idList($validated['district_ids'] ?? null);
        $llgIds = self::idList($validated['llg_ids'] ?? null);
        $sdpIds = self::idList($validated['sdp_ids'] ?? null);
        $reasonIds = self::idList($validated['adjustment_reason_ids'] ?? null);

        $useDefaultOffice = $warehouseIds === null && $provinceIds === null && $districtIds === null
            && $llgIds === null && $sdpIds === null;

        $warehouseIds = ErpReportAccess::limitWarehouses($user, $warehouseIds);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        try {
            $items = ErpStockAdjustmentDetailQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                fromDate: $fromDate,
                toDate: $toDate,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                productGroupIds: $productGroupIds,
                provinceIds: $provinceIds,
                districtIds: $districtIds,
                llgIds: $llgIds,
                sdpIds: $sdpIds,
                reasonIds: $reasonIds,
                useDefaultOffice: $useDefaultOffice,
                page: $page,
                perPage: $perPage,
                total: $total,
                totals: $totals,
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        return response()->json([
            'items' => array_map([self::class, 'mapRow'], $items),
            'totals' => $totals,
            'extracted_on' => date('Y-m-d'),
            'period' => ['from_date' => $fromDate, 'to_date' => $toDate],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
            ],
        ]);
    }

    private static function mapRow(array $row): array
    {
        $text = static function ($v) {
            if ($v === null) {
                return null;
            }
            $t = trim((string) $v);

            return $t === '' ? null : $t;
        };
        $num = static fn ($v) => $v === null || $v === '' ? null : (float) $v;

        return [
            'adjustmentNo' => $text($row['Adjustment No'] ?? null),
            'adjustmentDate' => $text($row['Adjustment Date'] ?? null),
            'postedDate' => $text($row['Posted Date'] ?? null),
            'warehouseCode' => $text($row['Warehouse Code'] ?? null),
            'warehouse' => $text($row['Warehouse'] ?? null),
            'region' => $text($row['Region'] ?? null),
            'province' => $text($row['Province'] ?? null),
            'city' => $text($row['City'] ?? null),
            'office' => $text($row['Office'] ?? null),
            'healthFacilityType' => $text($row['Health Facility Type'] ?? null),
            'productCode' => $text($row['Product Code'] ?? null),
            'productDesc' => $text($row['Product Description'] ?? null),
            'productGroup' => $text($row['Product Group'] ?? null),
            'uom' => $text($row['UOM'] ?? null),
            'batchNo' => $text($row['Batch No'] ?? null),
            'expiryDate' => $text($row['Expiry Date'] ?? null),
            'vvmStage' => $text($row['VVM Stage'] ?? null),
            'adjustmentType' => $text($row['Adjustment Type'] ?? null),
            'adjustmentReason' => $text($row['Adjustment Reason'] ?? null),
            'lineQty' => (float) ($row['Line Quantity'] ?? 0),
            'batchQty' => (float) ($row['Batch Quantity'] ?? 0),
            'unitPrice' => $num($row['Unit Price'] ?? null),
            'manufacturer' => $text($row['Manufacturer'] ?? null),
            'programmeCode' => $text($row['Programme Code'] ?? null),
            'programmeName' => $text($row['Programme Name'] ?? null),
            'sourceDocumentNo' => $text($row['Source Document No'] ?? null),
            'stockBookPageNo' => $text($row['Stock Book Page No'] ?? null),
            'remark' => $text($row['Remark'] ?? null),
        ];
    }

    private static function idList(?array $ids): ?string
    {
        if (empty($ids)) {
            return null;
        }

        return implode(',', array_map('intval', $ids));
    }
}
