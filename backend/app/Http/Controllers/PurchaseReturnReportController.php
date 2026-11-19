<?php

namespace App\Http\Controllers;

use App\Services\ErpPurchaseReturnQuery;
use Illuminate\Http\Request;
use Throwable;

class PurchaseReturnReportController extends Controller
{
    // ERP form id of "Purchase Return Order Details" (from GetReportDetails in the procedure).
    //private const FORM_ID = 6372;

    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        // 1. Check what the front end sent.
        $validated = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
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

        // 2. @TenantId, @OrgId, @UserId come from config and the logged-in user.
        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');
        $orgId = (int) $user->org_id;
        $userId = (int) $user->erp_user_id;

        // No dates picked: January 1st of this year to today, like the old system.
        $fromDate = $validated['from_date'] ?? date('Y').'-01-01';
        $toDate = $validated['to_date'] ?? date('Y-m-d');

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $productIds = self::idList($validated['product_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $districtIds = self::idList($validated['district_ids'] ?? null);
        $llgIds = self::idList($validated['llg_ids'] ?? null);
        $sdpIds = self::idList($validated['sdp_ids'] ?? null);

        // 3. No office or warehouse picked: default to the user's default office.
        $useDefaultOffice = $warehouseIds === null && $provinceIds === null && $districtIds === null
            && $llgIds === null && $sdpIds === null;

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        // 4. Run the query.
        try {
            $items = ErpPurchaseReturnQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                userId: $userId,
                fromDate: $fromDate,
                toDate: $toDate,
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
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        // 5. Send JSON back.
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

    // SQL column name (left) => JSON name (right).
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
        $date = static fn ($v) => is_string($v) && (int) substr($v, 0, 4) >= 1900 ? substr($v, 0, 10) : null;

        return [
            'returnNo' => $text($row['Purchase Return No'] ?? null),
            'returnDate' => $date($row['Purchase Return Date'] ?? null),
            'vendorCode' => $text($row['Vendor Code'] ?? null),
            'vendorName' => $text($row['Vendor Name'] ?? null),
            'description' => $text($row['Description'] ?? null),
            'referenceNo' => $text($row['ReferenceNo'] ?? null),
            'programmeCode' => $text($row['ProgrammeCode'] ?? null),
            'programme' => $text($row['Programme'] ?? null),
            'donorCode' => $text($row['DonorCode'] ?? null),
            'donorName' => $text($row['DonorName'] ?? null),
            'currencyCode' => $text($row['CurrencyCode'] ?? null),
            'contractNo' => $text($row['Contract No'] ?? null),
            'warehouseCode' => $text($row['WarehouseCode'] ?? null),
            'warehouseName' => $text($row['WarehouseName'] ?? null),
            'productCode' => $text($row['ProductCode'] ?? null),
            'productDesc' => $text($row['ProductDesc'] ?? null),
            'productGroup' => $text($row['ProductGroupCode'] ?? null),
            'uom' => $text($row['UOM'] ?? null),
            'batchNo' => $text($row['BatchNo'] ?? null),
            'lotNo' => $text($row['LotNo'] ?? null),
            'qty' => $num($row['Qty'] ?? null),
            'unitPrice' => $num($row['UnitPrice'] ?? null),
            'totalCost' => $num($row['TotalCost'] ?? null),
            'packingUnit' => $text($row['PackingUnit'] ?? null),
            'packQty' => $num($row['PackQty'] ?? null),
            'returnReason' => $text($row['Return Reason'] ?? null),
            'remark' => $text($row['Remark'] ?? null),
            'baseDocNo' => $text($row['BaseDocNo'] ?? null),
            'tranStatus' => $text($row['TranStatus'] ?? null),
            'distributionType' => $text($row['Type of Distribution'] ?? null),
            'hfType' => $text($row['HealthFacilityType'] ?? null),
            'region' => $text($row['Province'] ?? null),
            'province' => $text($row['District'] ?? null),
            'city' => $text($row['LLG'] ?? null),
            'office' => $text($row['SDP'] ?? null),
            'transporter' => $text($row['Transporter'] ?? null),
            'vehicleNo' => $text($row['Vehicle No'] ?? null),
            'driverName' => $text($row['Driver Name'] ?? null),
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
