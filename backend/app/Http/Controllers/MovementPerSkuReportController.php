<?php

namespace App\Http\Controllers;

use App\Services\ErpMovementPerSkuQuery;
use App\Services\ErpReportTemplateDirectory;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Services\ErpReportAccess;
use Throwable;

class MovementPerSkuReportController extends Controller
{
    private const FORM_ID = 6369;

    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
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
            'include_zero' => ['nullable', 'boolean'],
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

        $fromDate = $validated['from_date'] ?? date('Y').'-01-01';
        $toDate = $validated['to_date'] ?? date('Y-m-d');

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $productIds = self::idList($validated['product_ids'] ?? null);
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
            $items = ErpMovementPerSkuQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                fromDate: $fromDate,
                toDate: $toDate,
                warehouseIds: $warehouseIds,
                productIds: $productIds,
                productGroupIds: self::idList($validated['product_group_ids'] ?? null),
                provinceIds: $provinceIds,
                districtIds: $districtIds,
                llgIds: $llgIds,
                sdpIds: $sdpIds,
                useDefaultOffice: $useDefaultOffice,
                includeZero: (bool) ($validated['include_zero'] ?? false),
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
        $num = static fn ($v) => $v === null || $v === '' ? 0.0 : (float) $v;
        $date = static fn ($v) => is_string($v) && (int) substr($v, 0, 4) >= 1900 ? substr($v, 0, 10) : null;

        return [
            'warehouseName' => $text($row['Warehouse Name'] ?? null),
            'productCode' => $text($row['Product Code'] ?? null),
            'productDesc' => $text($row['Product Description'] ?? null),
            'uom' => $text($row['UOM'] ?? null),
            'batchNo' => $text($row['Batch No'] ?? null),
            'expiryDate' => $date($row['Expiry Date'] ?? null),
            'bin' => $text($row['Bin'] ?? null),
            'sourceDocNo' => $text($row['Source Doc No'] ?? null),
            'qcStatus' => $text($row['QC Status'] ?? null),
            'endUser' => $text($row['End User'] ?? null),
            'transactionDate' => $date($row['Transaction Date'] ?? null),
            'transactionNo' => $text($row['Transaction No'] ?? null),
            'receivedQty' => $num($row['Received Qty'] ?? null),
            'issuedQty' => $num($row['Issued Qty'] ?? null),
            'adjustmentQty' => $num($row['Adjustment Qty'] ?? null),
            'disposeQty' => $num($row['Dispose Qty'] ?? null),
            'balanceQty' => $num($row['Balance Qty'] ?? null),
            'unitCost' => $num($row['Unit Cost'] ?? null),
            'stockValue' => $num($row['Stock Value'] ?? null),
            'againstName' => $text($row['Against Name'] ?? null),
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
