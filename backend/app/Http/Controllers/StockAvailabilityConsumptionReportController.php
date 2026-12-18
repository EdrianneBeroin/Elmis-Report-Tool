<?php

namespace App\Http\Controllers;

use App\Services\ErpCurrentPeriodResolver;
use App\Services\ErpReportAccess;
use App\Services\ErpStockAvailabilityConsumptionQuery;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class StockAvailabilityConsumptionReportController extends Controller
{
    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        $validated = $request->validate([
            'period_id' => ['nullable', 'integer', 'min:1'],
            'quarter' => ['nullable', 'integer', 'between:1,4'],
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
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');
        $orgId = (int) $user->org_id;
        $userId = (int) $user->erp_user_id;

        $periodId = isset($validated['period_id']) ? (int) $validated['period_id'] : null;
        if ($periodId === null) {
            $current = ErpCurrentPeriodResolver::resolve($tenantId, $orgId);
            $periodId = $current['periodId'] ?? null;
        }
        if ($periodId === null) {
            throw ValidationException::withMessages(['period_id' => 'Pick a fiscal year.']);
        }
        $quarter = (int) ($validated['quarter'] ?? (int) ceil(((int) date('n')) / 3));

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $productIds = self::idList($validated['product_ids'] ?? null);
        $productGroupIds = self::idList($validated['product_group_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $districtIds = self::idList($validated['district_ids'] ?? null);
        $llgIds = self::idList($validated['llg_ids'] ?? null);
        $sdpIds = self::idList($validated['sdp_ids'] ?? null);

        $useDefaultOffice = $warehouseIds === null && $provinceIds === null && $districtIds === null
            && $llgIds === null && $sdpIds === null;

        $warehouseIds = ErpReportAccess::limitWarehouses($user, $warehouseIds);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        try {
            $items = ErpStockAvailabilityConsumptionQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                periodId: $periodId,
                quarters: (string) $quarter,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                productGroupIds: $productGroupIds,
                provinceIds: $provinceIds,
                districtIds: $districtIds,
                llgIds: $llgIds,
                sdpIds: $sdpIds,
                useDefaultOffice: $useDefaultOffice,
                page: $page,
                perPage: $perPage,
                total: $total,
                fiscalYear: $fiscalYear,
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        return response()->json([
            'items' => array_map([self::class, 'mapRow'], $items),
            'period_id' => $periodId,
            'quarter' => $quarter,
            'fiscal_year' => $fiscalYear,
            'extracted_on' => date('Y-m-d'),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
            ],
        ]);
    }

    public function fiscalYears(Request $request)
    {
        return app(DispenseReportController::class)->fiscalYears($request);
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
            'fiscalYear' => $text($row['Fiscal Year'] ?? null),
            'quarter' => (int) ($row['Quarter'] ?? 0),
            'region' => $text($row['Region'] ?? null),
            'province' => $text($row['Province'] ?? null),
            'city' => $text($row['City'] ?? null),
            'office' => $text($row['Office'] ?? null),
            'warehouseCode' => $text($row['Warehouse Code'] ?? null),
            'warehouse' => $text($row['Warehouse'] ?? null),
            'healthFacilityType' => $text($row['Health Facility Type'] ?? null),
            'accessMode' => $text($row['Access Mode'] ?? null),
            'reported' => (int) ($row['Reported'] ?? 0) === 1,
            'dataEntryNo' => $text($row['Data Entry No'] ?? null),
            'productCode' => $text($row['Product Code'] ?? null),
            'productDesc' => $text($row['Product Description'] ?? null),
            'uom' => $text($row['UOM'] ?? null),
            'productGroup' => $text($row['Product Group'] ?? null),
            'openingBalance' => (float) ($row['Opening Balance'] ?? 0),
            'receivedQty' => (float) ($row['Received Qty'] ?? 0),
            'issuedQty' => (float) ($row['Issued Qty'] ?? 0),
            'requestedQty' => (float) ($row['Requested Qty'] ?? 0),
            'disposedQty' => (float) ($row['Disposed Qty'] ?? 0),
            'stockBalance' => (float) ($row['Stock Balance'] ?? 0),
            'consumption' => (float) ($row['Consumption'] ?? 0),
            'amc' => (float) ($row['AMC'] ?? 0),
            'stockOnHand' => (float) ($row['Stock On Hand'] ?? 0),
            'mos' => $num($row['MOS'] ?? null),
            'qcPendingQty' => (float) ($row['QC Pending Qty'] ?? 0),
            'qcPassedQty' => (float) ($row['QC Passed Qty'] ?? 0),
            'qcFailedQty' => (float) ($row['QC Failed Qty'] ?? 0),
            'reservedQty' => (float) ($row['Reserved Qty'] ?? 0),
            'availableQty' => (float) ($row['Available for Allocation'] ?? 0),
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
