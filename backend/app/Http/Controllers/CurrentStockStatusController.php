<?php

namespace App\Http\Controllers;

use App\Services\ErpCurrentPeriodResolver;
use App\Services\ErpReportService;
use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class CurrentStockStatusController extends Controller
{
    private const FORM_ID = 6364;

    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
            'period_id' => ['nullable', 'integer'],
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
        $warehouseIds = null;
        $productIds = null;
        $provinceIds = null;
        $periodId = $validated['period_id'] ?? null;

        if (! empty($validated['template_id'])) {
            $erpTemplateId = (int) $validated['template_id'];

            // template_id arrives from the client, so the grant is re-checked here:
            // appearing in the dropdown and being allowed to run must not be separate
            // guarantees.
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
            $periodId = $scope['periodId'] ?? $periodId;

            $fromDate = $localTemplate->filters['dateFrom'] ?? null;
            $toDate = $localTemplate->filters['dateTo'] ?? null;
        } else {
            $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
            $productIds = self::idList($validated['product_ids'] ?? null);
            $provinceIds = self::idList($validated['province_ids'] ?? null);
            $fromDate = null;
            $toDate = null;
        }

        if ($fromDate === null || $toDate === null) {
            try {
                $period = ErpCurrentPeriodResolver::resolve($tenantId, $orgId);
            } catch (Throwable $e) {
                report($e);

                return response()->json([
                    'message' => 'Could not load live report data from the ERP.',
                ], 502);
            }

            if ($period === null) {
                return response()->json([
                    'message' => 'The ERP has no financial period covering today for this organization.',
                ], 422);
            }

            $fromDate ??= $period['fromDate'];
            $toDate ??= $period['toDate'];
            $periodId ??= $period['periodId'];
        }

        // The ERP pre-fills the warehouse filter from admin.User.WarehouseId, so a run with
        // the template dropdown on --None-- and nothing typed is still scoped to the user's
        // own warehouse rather than the whole country. Without this our reports would either
        // refuse to run or scan everything, neither of which is what eLMIS does.
        if ($warehouseIds === null && $productIds === null && $provinceIds === null
            && $user->warehouse_id !== null) {
            $warehouseIds = (string) $user->warehouse_id;
        }

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        try {
            $items = ErpReportService::getStockAvailabilityAndStatus(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                fromDate: $fromDate,
                toDate: $toDate,
                sqlWhere: $sqlWhere,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                provinceIds: $provinceIds,
                periodId: $periodId,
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
            'items' => $items,
            'period' => ['from_date' => $fromDate, 'to_date' => $toDate],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
            ],
        ]);
    }

    /**
     * @param  array<int, int>|null  $ids
     */
    private static function idList(?array $ids): ?string
    {
        if (empty($ids)) {
            return null;
        }

        return implode(',', array_map('intval', $ids));
    }
}
