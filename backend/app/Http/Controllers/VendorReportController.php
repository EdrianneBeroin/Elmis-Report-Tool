<?php

namespace App\Http\Controllers;

use App\Services\ErpVendorQuery;
use Illuminate\Http\Request;
use Throwable;

class VendorReportController extends Controller
{
    // Old eLMIS form id: 6066 "Supplier Information" (reference only; no template or permission check uses it).

    public function show(Request $request)
    {
        // @TenantId and @OrgId come from config and the logged-in user. No filters: the list is the same for everyone.
        $user = $request->user();
        $tenantId = (int) config('erp.tenant_id');
        $orgId = (int) $user->org_id;

        try {
            $items = ErpVendorQuery::run($tenantId, $orgId);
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
            'id' => $text($row['SupplierId'] ?? null),
            'type' => $text($row['Supplier Type'] ?? null),
            'code' => $text($row['Supplier Code'] ?? null),
            'name' => $text($row['Supplier Name'] ?? null),
            'createdDate' => $date($row['Created Date'] ?? null),
            'releasedDate' => $date($row['Released Date'] ?? null),
            'docStatus' => $text($row['Doc Status'] ?? null),
            'createdUser' => $text($row['Created User'] ?? null),
            'status' => $text($row['Status'] ?? null),
            'currency' => $text($row['Currency'] ?? null),
            'group' => $text($row['Supplier Group'] ?? null),
            'website' => $text($row['Web Site'] ?? null),
            'searchTag' => $text($row['Search Tag'] ?? null),
            'assetServiceProvider' => $text($row['Asset Service Provider'] ?? null),
            'contactName' => $text($row['Contact Name'] ?? null),
            'phone1' => $text($row['Phone 1'] ?? null),
            'phone2' => $text($row['Phone 2'] ?? null),
            'mobile' => $text($row['Mobile'] ?? null),
            'fax' => $text($row['Fax'] ?? null),
            'email' => $text($row['E-mail'] ?? null),
            'designation' => $text($row['Designation'] ?? null),
            'address' => $text($row['Default Address'] ?? null),
            'taxRegistrationNo' => $text($row['Tax Registration No'] ?? null),
        ];
    }
}
