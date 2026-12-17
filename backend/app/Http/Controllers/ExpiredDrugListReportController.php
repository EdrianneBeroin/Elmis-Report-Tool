<?php

namespace App\Http\Controllers;

use App\Services\ErpExpiredDrugListQuery;
use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Services\ErpReportAccess;
use Throwable;

class ExpiredDrugListReportController extends Controller
{
    private const FORM_ID = 6288;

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

        if (! empty($validated['template_id'])) {
            $templateId = (int) $validated['template_id'];

            if (! ErpReportTemplateDirectory::isGrantedTo($tenantId, self::FORM_ID, $userId, $orgId, $templateId)) {
                throw ValidationException::withMessages([
                    'template_id' => 'This saved template is not available to your account.',
                ]);
            }

            try {
                $scope = ErpReportTemplateResolver::resolve($tenantId, $templateId);
            } catch (Throwable $e) {
                report($e);

                return response()->json(['message' => 'Could not read this saved template.'], 502);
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
        }

        $useDefaultOffice = $warehouseIds === null && $provinceIds === null && $districtIds === null
            && $llgIds === null && $sdpIds === null;

        $warehouseIds = ErpReportAccess::limitWarehouses($user, $warehouseIds);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        try {
            $items = ErpExpiredDrugListQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                provinceIds: $provinceIds,
                districtIds: $districtIds,
                llgIds: $llgIds,
                sdpIds: $sdpIds,
                useDefaultOffice: $useDefaultOffice,
                page: $page,
                perPage: $perPage,
                total: $total,
                totalQty: $totalQty,
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        return response()->json([
            'items' => array_map([self::class, 'mapRow'], $items),
            'total_qty' => $totalQty,
            'extracted_on' => date('Y-m-d'),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
            ],
        ]);
    }

    private static function text($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $t = trim((string) $v);

        return $t === '' ? null : $t;
    }

    private static function mapRow(array $row): array
    {
        return [
            'warehouse' => self::text($row['Warehouse'] ?? null),
            'region' => self::text($row['Region'] ?? null),
            'province' => self::text($row['Province'] ?? null),
            'city' => self::text($row['City'] ?? null),
            'healthFacility' => self::text($row['Health Facility'] ?? null),
            'productCode' => self::text($row['Product Code'] ?? null),
            'productDesc' => self::text($row['Product Description'] ?? null),
            'batchNo' => self::text($row['Batch Number'] ?? null),
            'expiryDate' => self::text($row['Expiry Date'] ?? null),
            'vvmStage' => self::text($row['VVM Stage'] ?? null),
            'qcStatus' => self::text($row['QC Status'] ?? null),
            'qtyExpired' => (float) ($row['Quantity Expired'] ?? 0),
            'uom' => self::text($row['UOM'] ?? null),
            'poNumber' => self::text($row['PO Number'] ?? null),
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
