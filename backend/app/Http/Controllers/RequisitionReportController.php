<?php

namespace App\Http\Controllers;

use App\Services\ErpReportAccess;
use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use App\Services\ErpRequisitionReportQuery;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class RequisitionReportController extends Controller
{
    private const FORM_IDS = [
        ErpRequisitionReportQuery::IN_TRANSIT => 6373,
        ErpRequisitionReportQuery::SUMMARY => 6303,
    ];

    private const DEFAULT_PER_PAGE = 200;

    private const MAX_PER_PAGE = 2000;

    private const COLUMN_MAPS = [
        ErpRequisitionReportQuery::IN_TRANSIT => [
            'DocNo' => 'docNo',
            'Issuing Warehouse Code' => 'issuingWarehouseCode',
            'Issuing Warehouse Name' => 'issuingWarehouseName',
            'Receiving Warehouse Code' => 'receivingWarehouseCode',
            'Receiving Warehouse Name' => 'receivingWarehouseName',
            'Issuing SDP Code' => 'sdpCode',
            'Issuing SDP Name' => 'sdpName',
            'Product Code' => 'productCode',
            'Product Description' => 'productDesc',
            'Product Group' => 'productGroup',
            'Default UOM' => 'uom',
            'IsVaccine' => 'isVaccine',
            'Presentation (Dose)' => 'presentation',
            'Batch No' => 'batchNo',
            'Expiry Date' => 'expiryDate',
            'Quantity' => 'quantity',
            'Programme Code' => 'programmeCode',
            'Programme Name' => 'programmeName',
            'Region' => 'region',
            'Province' => 'province',
            'LGU' => 'lgu',
            'SDP' => 'sdp',
            'Health Facility Type' => 'healthFacilityType',
            'WarehouseType' => 'warehouseType',
        ],
        ErpRequisitionReportQuery::SUMMARY => [
            'OrderNo' => 'transactionNo',
            'OrderDate' => 'transactionDate',
            'PostDate' => 'postDate',
            'Description' => 'description',
            'TransactionType' => 'requisitionType',
            'DocStatus' => 'docStatus',
            'Priority' => 'priority',
            'PostOrgCode' => 'facilityCode',
            'PostOrgName' => 'facilityName',
            'Issuing Warehouse' => 'issuingWarehouseCode',
            'Issuing Warehouse Name' => 'issuingWarehouseName',
            'Receiving Warehouse' => 'receivingWarehouseCode',
            'Receiving Warehouse Name' => 'receivingWarehouseName',
            'CreatedUserFullName' => 'createdBy',
            'Province' => 'region',
            'District' => 'province',
            'LLG' => 'lgu',
            'SDP' => 'sdp',
            'HealthFacilityType' => 'healthFacilityType',
            'ProgrammeCode' => 'programmeCode',
            'ProgrammeName' => 'programmeName',
        ],
    ];

    private const NUMERIC_KEYS = ['quantity'];

    private const DATE_KEYS = ['expiryDate', 'transactionDate', 'postDate'];

    public function inTransit(Request $request)
    {
        return $this->show($request, ErpRequisitionReportQuery::IN_TRANSIT);
    }

    public function summary(Request $request)
    {
        return $this->show($request, ErpRequisitionReportQuery::SUMMARY);
    }

    private function show(Request $request, string $variant)
    {
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
            'period_id' => ['nullable', 'integer'],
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

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $productIds = self::idList($validated['product_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $periodId = (int) ($validated['period_id'] ?? 0);

        if (! empty($validated['template_id'])) {
            $erpTemplateId = (int) $validated['template_id'];

            if (! ErpReportTemplateDirectory::isGrantedTo($tenantId, self::FORM_IDS[$variant], $userId, $orgId, $erpTemplateId)) {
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
            $periodId = (int) ($scope['periodId'] ?? 0);
        }

        if ($warehouseIds === null && $productIds === null && $provinceIds === null
            && $user->warehouse_id !== null) {
            $warehouseIds = (string) $user->warehouse_id;
        }

        if ($warehouseIds === null && $productIds === null && $provinceIds === null) {
            throw ValidationException::withMessages([
                'template_id' => 'Choose a saved template or a warehouse/province scope before running this report.',
            ]);
        }

        $fromDate = $validated['from_date'] ?? date('Y-m-01');
        $toDate = $validated['to_date'] ?? date('Y-m-d');

        $warehouseIds = ErpReportAccess::limitWarehouses($user, $warehouseIds);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        $total = null;

        try {
            $rows = ErpRequisitionReportQuery::run(
                variant: $variant,
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                provinceIds: $provinceIds,
                fromDate: $fromDate,
                toDate: $toDate,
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

        $map = self::COLUMN_MAPS[$variant];

        return response()->json([
            'items' => array_map(static fn (array $row) => self::mapRow($row, $map), $rows),
            'period' => ['from_date' => $fromDate, 'to_date' => $toDate],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total ?? count($rows),
                'total_pages' => $perPage > 0 ? (int) ceil(($total ?? count($rows)) / $perPage) : 1,
            ],
        ]);
    }

    private static function mapRow(array $row, array $map): array
    {
        $mapped = [];

        foreach ($map as $sqlColumn => $key) {
            $value = $row[$sqlColumn] ?? null;

            if (in_array($key, self::NUMERIC_KEYS, true)) {
                $value = is_numeric($value) ? (float) $value : null;
            } elseif (in_array($key, self::DATE_KEYS, true)) {
                $value = is_string($value) && (int) substr($value, 0, 4) >= 1900
                    ? substr($value, 0, 10)
                    : null;
            } elseif (is_string($value)) {
                $value = trim($value);
                if ($value === '' || $value === 'N/A') {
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
