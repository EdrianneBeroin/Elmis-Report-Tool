<?php

namespace App\Http\Controllers;

use App\Services\ErpNearExpirySupplierQuery;
use App\Services\ErpReportAccess;
use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class NearExpirySupplierReportController extends Controller
{
    private const FORM_ID = 9038;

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
            $items = ErpNearExpirySupplierQuery::run(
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
            'healthFacilityType' => self::text($row['Health Facility Type'] ?? null),
            'productCode' => self::text($row['Product Code'] ?? null),
            'productDesc' => self::text($row['Product Description'] ?? null),
            'batchNo' => self::text($row['Batch No'] ?? null),
            'expiryDate' => self::text($row['Expiry Date'] ?? null),
            'vvmStage' => self::text($row['VVM Stage'] ?? null),
            'uom' => self::text($row['UOM'] ?? null),
            'productGroup' => self::text($row['Product Group'] ?? null),
            'programmeCode' => self::text($row['Programme Code'] ?? null),
            'programmeName' => self::text($row['Programme Name'] ?? null),
            'bucket' => (int) ($row['Bucket'] ?? 0),
            'stockBalance' => (float) ($row['Stock Balance'] ?? 0),
            'unitCost' => (float) ($row['Unit Cost'] ?? 0),
            'totalValue' => (float) ($row['Total Value'] ?? 0),
            'poNumber' => self::text($row['PO Number'] ?? null),
            'manufacturerCode' => self::text($row['Manufacturer Code'] ?? null),
            'manufacturerName' => self::text($row['Manufacturer Name'] ?? null),
            'supplierCode' => self::text($row['Supplier Code'] ?? null),
            'supplierName' => self::text($row['Supplier Name'] ?? null),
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
