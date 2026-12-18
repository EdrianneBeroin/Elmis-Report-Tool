<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ErpReportFilterOptions
{
    public static function periods(int $tenantId, int $orgId): array
    {
        $rows = DB::connection('sqlsrv_report')->select(
            'SELECT FP.PeriodId, MP.BSYear, MP.BSMonth, MP.Description, MP.ADStartDate, MP.ADEndDate
             FROM [admin].FinancialPeriod FP WITH(NOLOCK)
             INNER JOIN [admin].NepaliMonthMapping MP WITH(NOLOCK)
                 ON MP.SubPeriodId = FP.SubPeriodId
             WHERE FP.TenantId = ? AND FP.OrgId = ?
             ORDER BY MP.BSYear DESC, MP.BSMonth DESC',
            [$tenantId, $orgId],
        );

        return array_map(static fn ($r) => [
            'periodId' => (int) $r->PeriodId,
            'monthId' => (int) $r->BSMonth,
            'label' => trim((string) $r->Description).' '.$r->BSYear,
            'fromDate' => substr((string) $r->ADStartDate, 0, 10),
            'toDate' => substr((string) $r->ADEndDate, 0, 10),
        ], $rows);
    }

    public static function warehouses(int $tenantId, int $userId, ?string $search, int $limit = 50): array
    {
        $bindings = [$tenantId, $userId];
        $filter = '';
        if ($search !== null && $search !== '') {
            $filter = ' AND (W.WarehouseName LIKE ? OR W.WarehouseCode LIKE ?)';
            $like = '%'.self::escapeLike($search).'%';
            $bindings[] = $like;
            $bindings[] = $like;
        }

        $rows = DB::connection('sqlsrv_report')->select(
            "SELECT TOP {$limit} W.WarehouseId, W.WarehouseCode, W.WarehouseName
             FROM [admin].[ReportAccessibleWarehouse] RAW WITH(NOLOCK)
             INNER JOIN [inventory].[Warehouse] W WITH(NOLOCK)
                 ON W.TenantId = RAW.TenantId AND W.WarehouseId = RAW.WarehouseId
             WHERE RAW.TenantId = ? AND RAW.UserId = ? AND RAW.ReportEnabled = 1{$filter}
             ORDER BY W.WarehouseName",
            $bindings,
        );

        return array_map(static fn ($r) => [

            'id' => (string) $r->WarehouseId,
            'code' => (string) $r->WarehouseCode,
            'name' => (string) $r->WarehouseName,
        ], $rows);
    }

    public static function products(int $tenantId, ?string $search, int $limit = 50): array
    {
        $bindings = [$tenantId];
        $filter = '';
        if ($search !== null && $search !== '') {
            $filter = ' AND (P.ProductDesc LIKE ? OR P.ProductCode LIKE ?)';
            $like = '%'.self::escapeLike($search).'%';
            $bindings[] = $like;
            $bindings[] = $like;
        }

        $rows = DB::connection('sqlsrv_report')->select(
            "SELECT TOP {$limit} P.ProductId, P.ProductCode, P.ProductDesc
             FROM [inventory].[Product] P WITH(NOLOCK)
             WHERE P.TenantId = ?{$filter}
             ORDER BY P.ProductDesc",
            $bindings,
        );

        return array_map(static fn ($r) => [
            'id' => (string) $r->ProductId,
            'code' => (string) $r->ProductCode,
            'name' => (string) $r->ProductDesc,
        ], $rows);
    }

    public static function organizations(int $tenantId, ?string $search, int $limit = 50): array
    {
        $bindings = [$tenantId];
        $filter = '';
        if ($search !== null && $search !== '') {
            $filter = ' AND (O.OrgName LIKE ? OR O.OrgCode LIKE ?)';
            $like = '%'.self::escapeLike($search).'%';
            $bindings[] = $like;
            $bindings[] = $like;
        }

        $rows = DB::connection('sqlsrv_report')->select(
            "SELECT TOP {$limit} O.OrgId, O.OrgCode, O.OrgName, P.OrgName AS ParentName
             FROM [org].[Organization] O WITH(NOLOCK)
             LEFT JOIN [org].[Organization] P WITH(NOLOCK)
                 ON P.TenantId = O.TenantId AND P.OrgId = O.ParentId
             WHERE O.TenantId = ? AND O.CategoryId = 4{$filter}
             ORDER BY O.OrgName",
            $bindings,
        );

        return array_map(static fn ($r) => [
            'id' => (int) $r->OrgId,
            'code' => (string) $r->OrgCode,
            'name' => (string) $r->OrgName,
            'parent' => $r->ParentName !== null ? (string) $r->ParentName : null,
        ], $rows);
    }

    // Region / Province / City / Office options, read from the org hierarchy.
    // $level: 'region' | 'province' | 'city' | 'office'. $parentIds narrows to the level above.
    private const LOCATION_LEVELS = [
        'region' => ['id' => 'ProvinceId', 'code' => 'ProvinceCode', 'name' => 'ProvinceEng', 'parent' => null],
        'province' => ['id' => 'DistrictId', 'code' => 'DistrictCode', 'name' => 'DistrictEng', 'parent' => 'ProvinceId'],
        'city' => ['id' => 'LLGId', 'code' => 'LLGCode', 'name' => 'LLGEng', 'parent' => 'DistrictId'],
        'office' => ['id' => 'SDPId', 'code' => 'SDPCode', 'name' => 'SDPEng', 'parent' => 'LLGId'],
    ];

    public static function locations(int $tenantId, string $level, array $parentIds, ?string $search, int $limit = 50): array
    {
        $col = self::LOCATION_LEVELS[$level];
        $bindings = [$tenantId];
        $filter = '';

        if ($col['parent'] !== null && $parentIds !== []) {
            $filter .= " AND OH.{$col['parent']} IN (".implode(',', array_fill(0, count($parentIds), '?')).')';
            array_push($bindings, ...array_map('intval', $parentIds));
        }
        if ($search !== null && $search !== '') {
            $filter .= " AND (OH.{$col['name']} LIKE ? OR OH.{$col['code']} LIKE ?)";
            $like = '%'.self::escapeLike($search).'%';
            $bindings[] = $like;
            $bindings[] = $like;
        }

        $rows = DB::connection('sqlsrv_report')->select(
            "SELECT DISTINCT TOP {$limit} OH.{$col['id']} AS Id, OH.{$col['code']} AS Code, OH.{$col['name']} AS Name
             FROM [org].[OrganizationHierarchy] OH WITH(NOLOCK)
             WHERE OH.TenantId = ? AND ISNULL(OH.{$col['id']}, 0) <> 0{$filter}
             ORDER BY OH.{$col['name']}",
            $bindings,
        );

        return array_map(static fn ($r) => [
            'id' => (int) $r->Id,
            'code' => (string) $r->Code,
            'name' => (string) $r->Name,
        ], $rows);
    }

    // Stock adjustment reasons, plus "Physical Inventory" (reason 0), as the old proc lists them.
    public static function adjustmentReasons(int $tenantId): array
    {
        $rows = DB::connection('sqlsrv_report')->select(
            "SELECT R.ReasonId, R.TypeId, LTRIM(RTRIM(R.AdjustmentReason)) AS AdjustmentReason
             FROM [inventory].[StockAdjustmentReasonHeader] R WITH(NOLOCK)
             WHERE R.TenantId = ?
             ORDER BY LTRIM(RTRIM(R.AdjustmentReason))",
            [$tenantId],
        );

        $types = [1 => 'Plus', 2 => 'Minus', 3 => 'VVM', 4 => 'Minus', 5 => 'Programme Change'];
        $list = [['id' => '0', 'name' => 'Physical Inventory', 'type' => '']];
        foreach ($rows as $r) {
            $list[] = [
                'id' => (string) $r->ReasonId,
                'name' => (string) $r->AdjustmentReason,
                'type' => $types[(int) $r->TypeId] ?? '',
            ];
        }

        return $list;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $value);
    }
}
