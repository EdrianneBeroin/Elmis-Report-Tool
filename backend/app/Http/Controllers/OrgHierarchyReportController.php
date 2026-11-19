<?php

namespace App\Http\Controllers;

use App\Services\ErpOrgHierarchyQuery;
use Illuminate\Http\Request;
use Throwable;

class OrgHierarchyReportController extends Controller
{
    // ERP form id of "Organization Hierarchy Detail" (from GetReportDetails in the procedure).
    //private const FORM_ID = 6305;

    private const DEFAULT_PER_PAGE = 500;

    private const MAX_PER_PAGE = 5000;

    public function show(Request $request)
    {
        // 1. Check what the front end sent.
        $validated = $request->validate([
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

        $provinceIds = self::idList($validated['province_ids'] ?? null);
        $districtIds = self::idList($validated['district_ids'] ?? null);
        $llgIds = self::idList($validated['llg_ids'] ?? null);
        $sdpIds = self::idList($validated['sdp_ids'] ?? null);

        // 3. No filter picked: default to the logged-in user's default office.
        $defaultForUserId = null;
        if ($provinceIds === null && $districtIds === null && $llgIds === null && $sdpIds === null) {
            $defaultForUserId = $userId;
        }

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        // 4. Run the query.
        try {
            $items = ErpOrgHierarchyQuery::run(
                tenantId: $tenantId,
                orgId: $orgId,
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

        return [
            'orgId' => $text($row['OrgId'] ?? null),
            'regionId' => $text($row['ProvinceId'] ?? null),
            'regionCode' => $text($row['ProvinceCode'] ?? null),
            'regionName' => $text($row['Province'] ?? null),
            'provinceId' => $text($row['DistrictId'] ?? null),
            'provinceCode' => $text($row['DistrictCode'] ?? null),
            'provinceName' => $text($row['District'] ?? null),
            'municipalId' => $text($row['MunicipalId'] ?? null),
            'municipalCode' => $text($row['MunicipalCode'] ?? null),
            'municipalName' => $text($row['MunicipalName'] ?? null),
            'budgetSource' => $text($row['BudgetSource'] ?? null),
            'hfType' => $text($row['HealthFacilityType'] ?? null),
            'unitCode' => $text($row['OrgCode'] ?? null),
            'unitName' => $text($row['OrgName'] ?? null),
            'prefix' => $text($row['Prefix'] ?? null),
            'officeInCharge' => $text($row['OfficeInCharge'] ?? null),
            'phone' => $text($row['Phone1'] ?? null),
            'email' => $text($row['Email'] ?? null),
            'ecologicalZone' => $text($row['EcologicalZone'] ?? null),
            'environment' => $text($row['Environment'] ?? null),
            'oldRegion' => $text($row['Region'] ?? null),
            'oldRegionId' => (int) ($row['RegionId'] ?? 0) > 0 ? (string) $row['RegionId'] : null,
            'ownershipType' => $text($row['OwnershipType'] ?? null),
            'reportingInterval' => $text($row['ReportingInterval'] ?? null),
            'accessMode' => $text($row['AccessMode'] ?? null),
            'status' => $text($row['Status'] ?? null),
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
