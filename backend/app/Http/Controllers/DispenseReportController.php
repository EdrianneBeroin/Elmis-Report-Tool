<?php

namespace App\Http\Controllers;

use App\Services\ErpDispenseQuery;
use App\Services\ErpReportAccess;
use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class DispenseReportController extends Controller
{
    private const FORM_ID = 6357;

    private const DEFAULT_PER_PAGE = 200;

    private const MAX_PER_PAGE = 2000;

    private const COLUMN_MAP = [
        'Dispense No' => 'dispenseNo',
        'Dispense Date' => 'dispenseDate',
        'Posted Date' => 'postedDate',
        'Post Business Unit Code' => 'businessUnitCode',
        'Post Business Unit Name' => 'businessUnitName',
        'WarehouseCode' => 'warehouseCode',
        'WarehouseName' => 'warehouseName',
        'ProductCode' => 'productCode',
        'ProductDesc' => 'productDesc',
        'ProductGroup' => 'productGroup',
        'UOM' => 'uom',
        'Dispense Quantity' => 'dispenseQty',
        'Batch No' => 'batchNo',
        'Expiry Date' => 'expiryDate',
        'VVM Stage' => 'vvmStage',
        'Sales Price' => 'salesPrice',
        'Type' => 'type',
        'Description' => 'description',
        'PatientId' => 'patientId',
        'PatientCount' => 'patientCount',
        'Province' => 'province',
        'District' => 'district',
        'LLG' => 'llg',
        'SDP' => 'sdp',
        'SourceDocumentNo' => 'sourceDocumentNo',
        'HealthFacilityType' => 'healthFacilityType',
        'ProgrammeCode' => 'programmeCode',
        'ProgrammeName' => 'programmeName',
        'DocStatus' => 'docStatus',
    ];

    private const NUMERIC_KEYS = ['dispenseQty', 'patientCount'];

    private const DATE_KEYS = ['dispenseDate', 'postedDate', 'expiryDate'];

    public function show(Request $request)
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
            $rows = ErpDispenseQuery::run(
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

    public function fiscalYears(Request $request)
    {
        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');

        try {
            $rows = DB::connection('sqlsrv_report')->select(
                'SELECT FP.PeriodId,
                        DATEADD(MINUTE, ISNULL(U.TimeOffset, 0), FP.StartDate) AS fp_start,
                        DATEADD(MINUTE, ISNULL(U.TimeOffset, 0), FP.EndDate) AS fp_end,
                        CASE WHEN GETUTCDATE() BETWEEN FP.StartDate AND FP.EndDate THEN 1 ELSE 0 END AS is_current
                 FROM admin.FinancialPeriod FP WITH(NOLOCK)
                 LEFT JOIN admin.[User] U WITH(NOLOCK)
                   ON U.TenantId = FP.TenantId AND U.UserId = ?
                 WHERE FP.TenantId = ? AND FP.OrgId = ? AND FP.ParentId = 0
                 ORDER BY FP.PeriodId DESC',
                [(int) $user->erp_user_id, $tenantId, (int) $user->org_id],
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json(['fiscal_years' => []]);
        }

        $today = date('Y-m-d');
        $years = [];
        foreach ($rows as $row) {
            $from = substr((string) $row->fp_start, 0, 10);
            $end = substr((string) $row->fp_end, 0, 10);
            if ($from > $today) {
                continue;
            }

            $fromYear = substr($from, 0, 4);
            $endYear = substr($end, 0, 4);

            $years[] = [
                'period_id' => (int) $row->PeriodId,
                'label' => $fromYear === $endYear ? $fromYear : $fromYear.'/'.$endYear,
                'from_date' => $from,
                'to_date' => min($end, $today),
                'is_current' => (bool) $row->is_current,
            ];
        }

        if ($years !== [] && ! in_array(true, array_column($years, 'is_current'), true)) {
            $years[0]['is_current'] = true;
        }

        return response()->json(['fiscal_years' => $years]);
    }

    private static function mapRow(array $row): array
    {
        $mapped = [];

        foreach (self::COLUMN_MAP as $sqlColumn => $key) {
            $value = $row[$sqlColumn] ?? null;

            if (in_array($key, self::NUMERIC_KEYS, true)) {
                $value = is_numeric($value) ? (float) $value : 0;
            } elseif (in_array($key, self::DATE_KEYS, true)) {
                $value = is_string($value) && (int) substr($value, 0, 4) >= 1900
                    ? substr($value, 0, 10)
                    : null;
            } elseif ($key === 'salesPrice') {
                $value = is_numeric($value) ? (float) $value : ($value === null ? null : (string) $value);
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
