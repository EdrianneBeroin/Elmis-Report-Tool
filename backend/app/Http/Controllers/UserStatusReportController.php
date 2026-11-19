<?php

namespace App\Http\Controllers;

use App\Services\ErpUserStatusQuery;
use Illuminate\Http\Request;
use Throwable;

class UserStatusReportController extends Controller
{
    // ERP form id of "User Status Report" (from GetReportDetails in the procedure).
    //private const FORM_ID = 6341;

    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        // 1. Check what the front end sent.
        $validated = $request->validate([
            'warehouse_ids' => ['nullable', 'array'],
            'warehouse_ids.*' => ['integer'],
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

        $warehouseIds = self::idList($validated['warehouse_ids'] ?? null);
        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $districtIds = self::idList($validated['district_ids'] ?? null);
        $llgIds = self::idList($validated['llg_ids'] ?? null);
        $sdpIds = self::idList($validated['sdp_ids'] ?? null);

        // 3. No filter picked: default to the logged-in user's default office.
        $defaultForUserId = null;
        if ($warehouseIds === null && $provinceIds === null && $districtIds === null
            && $llgIds === null && $sdpIds === null) {
            $defaultForUserId = $userId;
        }

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        // 4. Run the query.
        try {
            $items = ErpUserStatusQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
                warehouseIds: $warehouseIds,
                provinceIds: $provinceIds,
                districtIds: $districtIds,
                llgIds: $llgIds,
                sdpIds: $sdpIds,
                defaultForUserId: $defaultForUserId,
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
            'extracted_on_bs' => $items[0]['ReportExtractionBSDate'] ?? null,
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
        $date = static fn ($v) => is_string($v) && (int) substr($v, 0, 4) >= 1900 ? substr($v, 0, 10) : null;

        return [
            'userId' => $text($row['UserId'] ?? null),
            'userName' => $text($row['User Name'] ?? null),
            'title' => $text($row['Title'] ?? null),
            'fullName' => $text($row['FullName'] ?? null),
            'displayName' => $text($row['DisplayName'] ?? null),
            'email' => $text($row['Email'] ?? null),
            'phoneNo' => $text($row['PhoneNo'] ?? null),
            'employeeFullName' => $text($row['Employee Full Name'] ?? null),
            'employeeEmail' => $text($row['EmpEmail'] ?? null),
            'employeeContactNo' => $text($row['EmpContactNo'] ?? null),
            'gender' => $text($row['Gender'] ?? null),
            'joinedDate' => $date($row['JoinedDate'] ?? null),
            'designation' => $text($row['Designation'] ?? null),
            'warehouseName' => $text($row['Warehouse Name'] ?? null),
            'province' => $text($row['Province'] ?? null),
            'district' => $text($row['District'] ?? null),
            'llg' => $text($row['LLG'] ?? null),
            'sdp' => $text($row['SDP'] ?? null),
            'orgName' => $text($row['OrgName'] ?? null),
            'userLevel' => $text($row['UserLevel'] ?? null),
            'userRole' => $text($row['UserRole'] ?? null),
            'userStatus' => $text($row['User Status'] ?? null),
            'activity' => $text($row['Status'] ?? null),
            'lastActiveDate' => $date($row['LastActiveDate'] ?? null),
            'createdDate' => $date($row['CreatedDate'] ?? null),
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
