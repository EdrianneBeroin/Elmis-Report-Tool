<?php

namespace App\Http\Controllers;

use App\Services\ErpManufacturerQuery;
use Illuminate\Http\Request;
use Throwable;

class ManufacturerReportController extends Controller
{
    // ERP form id of "Manufacturer Information" (from GetReportDetails in the procedure).
    //private const FORM_ID = 9042;

    public function show(Request $request)
    {
        // @TenantId and @OrgId come from config and the logged-in user. No filters: the list is the same for everyone.
        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');
        $orgId = (int) $user->org_id;

        try {
            $items = ErpManufacturerQuery::run($tenantId, $orgId);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load live report data from the ERP.',
            ], 502);
        }

        return response()->json([
            'items' => array_map([self::class, 'mapRow'], $items),
            'extracted_on' => date('Y-m-d'),
            'extracted_at' => date('H:i'),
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
        $date = static fn ($v) => is_string($v) && (int) substr($v, 0, 4) >= 1900 ? substr($v, 0, 10) : null;

        return [
            'id' => $text($row['ManufacturerId'] ?? null),
            'code' => $text($row['Manufacturer Code'] ?? null),
            'name' => $text($row['Manufacturer Name'] ?? null),
            'contactName' => $text($row['Contact Name'] ?? null),
            'phone1' => $text($row['Phone1'] ?? null),
            'phone2' => $text($row['Phone2'] ?? null),
            'mobile' => $text($row['Mobile'] ?? null),
            'email' => $text($row['Email'] ?? null),
            'fax' => $text($row['Fax'] ?? null),
            'address' => $text($row['Address'] ?? null),
            'website' => $text($row['Web Site'] ?? null),
            'designation' => $text($row['Designation'] ?? null),
            'country' => $text($row['Country'] ?? null),
            'status' => $text($row['Status'] ?? null),
            'docStatus' => $text($row['Doc Status'] ?? null),
            'createdUser' => $text($row['Created User'] ?? null),
            'createdDate' => $date($row['Created Date'] ?? null),
            'ddaListed' => $text($row['DDAListed'] ?? null),
        ];
    }
}
