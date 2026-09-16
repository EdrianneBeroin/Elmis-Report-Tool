<?php

namespace App\Http\Controllers;

use App\Services\ErpNearExpiryQuery;
use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class NearExpiryReportController extends Controller
{
    private const FORM_ID = 6287;

    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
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
            $items = ErpNearExpiryQuery::run(
                tenantId: $tenantId,
                sqlWhere: $sqlWhere,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                provinceIds: $provinceIds,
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
            'items' => array_map([self::class, 'mapRow'], $items),
            'extracted_on' => date('Y-m-d'),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function mapRow(array $row): array
    {
        $number = static fn ($v) => is_numeric($v) ? (float) $v : 0.0;
        $text = static function ($v) {
            if ($v === null) {
                return null;
            }
            $t = trim((string) $v);

            return $t === '' ? null : $t;
        };

        return [
            'productId' => $text($row['ProductId'] ?? null),
            'productCode' => $text($row['ProductCode'] ?? null),
            'productDesc' => $text($row['ProductDesc'] ?? null),
            'batchNo' => $text($row['BatchNo'] ?? null),
            'expiryDate' => $row['ExpiryDate'] !== null ? substr((string) $row['ExpiryDate'], 0, 10) : null,
            'vvmStage' => $text($row['VVM Stage'] ?? null),
            'warehouseId' => $text($row['WarehouseId'] ?? null),
            'warehouseName' => $text($row['WarehouseName'] ?? null),
            'defaultUOM' => $text($row['DefaultUOM'] ?? null),
            'productGroup' => $text($row['ProductGroup'] ?? null),
            'programmeCode' => $text($row['ProgrammeCode'] ?? null),
            'programmeName' => $text($row['ProgrammeName'] ?? null),
            'province' => $text($row['Province'] ?? null),
            'district' => $text($row['District'] ?? null),
            'llg' => $text($row['LLG'] ?? null),
            'sdp' => $text($row['SDP'] ?? null),
            'healthFacilityType' => $text($row['HealthFacilityType'] ?? null),
            'warehouseType' => $text($row['WarehouseType'] ?? null),
            'qcStatus' => $text($row['QCStatus'] ?? null),
            'stockBalance' => $number($row['StockBalance'] ?? null),
            'unitCost' => $number($row['UnitCost'] ?? null),
            'totalValue' => $number($row['TotalValue'] ?? null),
            'expiringIn1Months' => $number($row['ExpiryingIn1Months'] ?? null),
            'expiringIn3Months' => $number($row['ExpiryingIn3Months'] ?? null),
            'expiringIn6Months' => $number($row['ExpiryingIn6Months'] ?? null),
            'expiringIn9Months' => $number($row['ExpiryingIn9Months'] ?? null),
            'expiringIn12Months' => $number($row['ExpiryingIn12Months'] ?? null),
            'expiringIn24Months' => $number($row['ExpiryingIn24Months'] ?? null),
            'expiringIn36Months' => $number($row['ExpiryingIn36Months'] ?? null),
            'expiringIn36PlusMonths' => $number($row['ExpiryingIn36PlusMonths'] ?? null),
        ];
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
