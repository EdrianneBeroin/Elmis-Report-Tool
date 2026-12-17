<?php

namespace App\Http\Controllers;

use App\Services\ErpQuarterlyStockOutQuery;
use App\Services\ErpReportTemplateDirectory;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Services\ErpReportAccess;
use Throwable;

class QuarterlyStockOutReportController extends Controller
{
    private const FORM_ID = 6314;

    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
            'period_id' => ['nullable', 'integer', 'min:1'],
            'quarter' => ['nullable', 'integer', 'between:1,4'],
            'view' => ['nullable', 'in:summary,detail'],
            'sort' => ['nullable', 'in:stocked,code'],
            'warehouse_ids' => ['nullable', 'array'],
            'warehouse_ids.*' => ['integer'],
            'product_group_ids' => ['nullable', 'array'],
            'product_group_ids.*' => ['integer'],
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

        if (! empty($validated['template_id'])
            && ! ErpReportTemplateDirectory::isGrantedTo($tenantId, self::FORM_ID, $userId, $orgId, (int) $validated['template_id'])) {
            throw ValidationException::withMessages([
                'template_id' => 'This saved template is not available to your account.',
            ]);
        }

        $periodId = isset($validated['period_id']) ? (int) $validated['period_id'] : null;
        $quarter = (int) ($validated['quarter'] ?? (int) ceil(((int) date('n')) / 3));
        $view = $validated['view'] ?? 'summary';

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $districtIds = self::idList($validated['district_ids'] ?? null);
        $llgIds = self::idList($validated['llg_ids'] ?? null);
        $sdpIds = self::idList($validated['sdp_ids'] ?? null);

        $useDefaultRegion = $warehouseIds === null && $provinceIds === null && $districtIds === null
            && $llgIds === null && $sdpIds === null;

        $warehouseIds = ErpReportAccess::limitWarehouses($user, $warehouseIds);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        try {
            $items = ErpQuarterlyStockOutQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                periodId: $periodId,
                quarter: $quarter,
                view: $view,
                warehouseIds: $warehouseIds,
                productIds: self::idList($validated['product_ids'] ?? null),
                productGroupIds: self::idList($validated['product_group_ids'] ?? null),
                provinceIds: $provinceIds,
                districtIds: $districtIds,
                llgIds: $llgIds,
                sdpIds: $sdpIds,
                useDefaultRegion: $useDefaultRegion,
                page: $page,
                perPage: $perPage,
                total: $total,
                year: $year,
                sort: $validated['sort'] ?? 'stocked',
                totals: $totals,
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        $map = $view === 'summary' ? [self::class, 'mapSummary'] : [self::class, 'mapDetail'];

        return response()->json([
            'items' => array_map($map, $items),
            'view' => $view,
            'year' => $year,
            'quarter' => $quarter,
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

    private static function mapDetail(array $row): array
    {
        return [
            'productCode' => self::text($row['Product Code'] ?? null),
            'productDesc' => self::text($row['Product Description'] ?? null),
            'productGroup' => self::text($row['Product Group'] ?? null),
            'facilityType' => self::text($row['Health Facility Type'] ?? null),
            'facilityName' => self::text($row['Health Facility Name'] ?? null),
            'stockBalance' => (float) ($row['Stock Balance'] ?? 0),
            'status' => self::text($row['Status'] ?? null),
        ];
    }

    private static function mapSummary(array $row): array
    {
        return [
            'productCode' => self::text($row['Product Code'] ?? null),
            'productDesc' => self::text($row['Product Description'] ?? null),
            'productGroup' => self::text($row['Product Group'] ?? null),
            'facilityType' => self::text($row['Health Facility Type'] ?? null),
            'facilities' => (int) ($row['Facilities'] ?? 0),
            'reported' => (int) ($row['Reported'] ?? 0),
            'stocked' => (int) ($row['Stocked'] ?? 0),
            'stockout' => (int) ($row['Stockout'] ?? 0),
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
