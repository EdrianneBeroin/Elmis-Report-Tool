<?php

namespace App\Http\Controllers;

use App\Services\ErpOutboundSummaryQuery;
use App\Services\ErpReportTemplateDirectory;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class OutboundSummaryReportController extends Controller
{
    // ERP form id of "Outbound Summary Report" (old form 6279, print layout 20060; shared with Commodity Issue Detail).
    private const FORM_ID = 6279;

    private const DEFAULT_PER_PAGE = 500;

    // The PDF asks for everything in one go, up to this many rows.
    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        // 1. Check what the front end sent.
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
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

        // A saved template: the screen has already loaded its filters into the request.
        // Here we only check that the template belongs to this user, like Warehouse Details does.
        if (! empty($validated['template_id'])
            && ! ErpReportTemplateDirectory::isGrantedTo($tenantId, self::FORM_ID, $userId, $orgId, (int) $validated['template_id'])) {
            throw ValidationException::withMessages([
                'template_id' => 'This saved template is not available to your account.',
            ]);
        }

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
            $items = ErpOutboundSummaryQuery::run(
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
        $num = static fn ($v) => $v === null || $v === '' ? 0.0 : (float) $v;
        // The ERP uses 1753 / 1773 dates to mean "no date".
        $date = static fn ($v) => is_string($v) && (int) substr($v, 0, 4) >= 1900 ? substr($v, 0, 10) : null;

        $qty = $num($row['Quantity'] ?? null);
        $perCarton = $num($row['Qty Per Carton'] ?? null);
        $height = $num($row['Height'] ?? null);
        $width = $num($row['Width'] ?? null);
        $length = $num($row['Length'] ?? null);
        // Cartons = quantity / quantity per carton (150 / 1 = 150 on the old print); 0 when no packing is set.
        $cartons = $perCarton > 0 ? $qty / $perCarton : 0.0;

        return [
            'endUser' => $text($row['End User'] ?? null),
            'controlNo' => $text($row['Control No'] ?? null),
            'sourceSupplier' => $text($row['Source Supplier'] ?? null),
            'dateReleased' => $date($row['Date Released'] ?? null),
            'sku' => $text($row['SKU'] ?? null),
            'itemDescription' => $text($row['Item Description'] ?? null),
            'expDate' => $date($row['Exp Date'] ?? null),
            'quantity' => $qty,
            'uom' => $text($row['UOM'] ?? null),
            'unitCost' => $num($row['Unit Cost'] ?? null),
            'totalCost' => $num($row['Total Cost'] ?? null),
            'qtyPerCarton' => $perCarton,
            'height' => $height,
            'width' => $width,
            'length' => $length,
            'weightKg' => $num($row['Weight Kg'] ?? null),
            'cartons' => $cartons,
            // Cubic metres: one carton (cm x cm x cm / 1,000,000) times the cartons.
            'cbm' => $height * $width * $length / 1000000 * $cartons,
            'recipient' => $text($row['Recipient'] ?? null),
            'shipmentNo' => $text($row['Shipment No'] ?? null),
            'office' => $text($row['Office'] ?? null),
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
