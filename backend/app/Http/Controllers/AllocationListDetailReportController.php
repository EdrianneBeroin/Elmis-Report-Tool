<?php

namespace App\Http\Controllers;

use App\Services\ErpAllocationListDetailQuery;
use App\Services\ErpReportAccess;
use Illuminate\Http\Request;
use Throwable;

class AllocationListDetailReportController extends Controller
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

        $useDefaultOffice = $warehouseIds === null && $provinceIds === null && $districtIds === null
            && $llgIds === null && $sdpIds === null;

        $warehouseIds = ErpReportAccess::limitWarehouses($user, $warehouseIds);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        try {
            $items = ErpAllocationListDetailQuery::run(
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
            'allocationNo' => $text($row['Allocation List No'] ?? null),
            'allocationDate' => $text($row['Allocation List Date'] ?? null),
            'postedDate' => $text($row['Posted Date'] ?? null),
            'status' => $text($row['Status'] ?? null),
            'priority' => $text($row['Priority'] ?? null),
            'region' => $text($row['Region'] ?? null),
            'province' => $text($row['Province'] ?? null),
            'city' => $text($row['City'] ?? null),
            'office' => $text($row['Office'] ?? null),
            'issuingWarehouseCode' => $text($row['Issuing Warehouse Code'] ?? null),
            'issuingWarehouse' => $text($row['Issuing Warehouse'] ?? null),
            'receivingWarehouseCode' => $text($row['Receiving Warehouse Code'] ?? null),
            'receivingWarehouse' => $text($row['Receiving Warehouse'] ?? null),
            'healthFacilityType' => $text($row['Health Facility Type'] ?? null),
            'productCode' => $text($row['Product Code'] ?? null),
            'productDesc' => $text($row['Product Description'] ?? null),
            'uom' => $text($row['UOM'] ?? null),
            'programmeCode' => $text($row['Programme Code'] ?? null),
            'programmeName' => $text($row['Programme Name'] ?? null),
            'allocatedQty' => (float) ($row['Allocated Quantity'] ?? 0),
            'issueNo' => $text($row['Issue No'] ?? null),
            'issuedQty' => $num($row['Issued Quantity'] ?? null),
            'receiptNo' => $text($row['Receipt No'] ?? null),
            'receivedQty' => $num($row['Received Quantity'] ?? null),
            'movementStatus' => $text($row['Stock Movement Status'] ?? null),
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
