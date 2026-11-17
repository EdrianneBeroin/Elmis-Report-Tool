<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpWarehouseDetailsQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY [ProvinceEng], [DistrictEng], [LLGEng], [SDPEng], [Warehouse Name]';

    public static function run(
        int $tenantId,
        int $orgId,
        ?string $sqlWhere,
        ?string $warehouseIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        ?int $defaultForUserId,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
    ): array {
        $total = 0;

        $sql = self::build(
            $tenantId,
            $orgId,
            $sqlWhere,
            self::intList($warehouseIds),
            self::intList($provinceIds),
            self::intList($districtIds),
            self::intList($llgIds),
            self::intList($sdpIds),
            $defaultForUserId,
            $page,
            $perPage,
        );

        $pdo = DB::connection('sqlsrv_report')->getPdo();
        $stmt = $pdo->prepare($sql);
        $stmt->execute();

        $rows = [];
        do {
            if ($stmt->columnCount() === 0) {
                continue;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($perPage > 0) {
                    $total = (int) ($row[self::TOTAL_COLUMN] ?? 0);
                    unset($row[self::TOTAL_COLUMN]);
                }
                $rows[] = $row;
            }
        } while ($stmt->nextRowset());

        if ($perPage <= 0) {
            $total = count($rows);
        }

        return $rows;
    }

    private static function build(
        int $tenantId,
        int $orgId,
        ?string $sqlWhere,
        ?string $warehouses,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        ?int $defaultForUserId,
        int $page,
        int $perPage,
    ): string {
        // Same idea as @Exsits in the stored procedure: one AND line per filter that was given.
        $conditions = [];
        if ($warehouses !== null) {
            $conditions[] = "X.WarehouseId IN ({$warehouses})";
        }
        if ($provinces !== null) {
            $conditions[] = "X.ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $conditions[] = "X.DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $conditions[] = "X.LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $conditions[] = "X.SDPId IN ({$sdps})";
        }
        // Default scope: the user's default office in the ERP (admin.UserOrganization, IsDefault = 1),
        // matched at that office's own level: an Office/SDP user sees their office, a city-level user
        // their city, a province-level user their province, a regional office user their region.
        // Users with no default office (no row) get no default filter.
        if ($defaultForUserId !== null) {
            $conditions[] = "(
    NOT EXISTS (
        SELECT 1 FROM [admin].[UserOrganization] UO WITH (NOLOCK)
        WHERE UO.TenantId = {$tenantId} AND UO.UserId = {$defaultForUserId} AND UO.IsDefault = 1
    )
    OR EXISTS (
        SELECT 1
        FROM [admin].[UserOrganization] UO WITH (NOLOCK)
        INNER JOIN [org].[OrganizationHierarchy] UOH WITH (NOLOCK)
            ON UO.TenantId = UOH.TenantId AND UO.BussinessUnitId = UOH.OrgId
        WHERE UO.TenantId = {$tenantId} AND UO.UserId = {$defaultForUserId} AND UO.IsDefault = 1
          AND (
                (ISNULL(UOH.SDPId, 0) <> 0 AND X.SDPId = UOH.SDPId)
             OR (ISNULL(UOH.SDPId, 0) = 0 AND ISNULL(UOH.LLGId, 0) <> 0 AND X.LLGId = UOH.LLGId)
             OR (ISNULL(UOH.SDPId, 0) = 0 AND ISNULL(UOH.LLGId, 0) = 0 AND ISNULL(UOH.DistrictId, 0) <> 0 AND X.DistrictId = UOH.DistrictId)
             OR (ISNULL(UOH.SDPId, 0) = 0 AND ISNULL(UOH.LLGId, 0) = 0 AND ISNULL(UOH.DistrictId, 0) = 0 AND X.ProvinceId = UOH.ProvinceId)
          )
    )
)";
        }
        if ($sqlWhere !== null && $sqlWhere !== '') {
            $conditions[] = '('.str_replace("''", "'", $sqlWhere).')';
        }
        $where = $conditions === [] ? '' : "\nWHERE ".implode("\n  AND ", $conditions);

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return 'SELECT X.*'.$totalColumn."\nFROM ".self::innerSql($tenantId, $orgId).$where."\n".self::ORDER_BY.$paging;
    }

    private static function intList(?string $ids): ?string
    {
        if ($ids === null || trim($ids) === '') {
            return null;
        }

        $parts = array_filter(array_map('trim', explode(',', $ids)), static fn ($v) => $v !== '');
        foreach ($parts as $part) {
            if (preg_match('/^\d{1,19}$/', $part) !== 1) {
                throw new \InvalidArgumentException('Report scope id list must contain only integers.');
            }
        }

        return $parts === [] ? null : implode(',', $parts);
    }

    // The @Sql block from [reports].[WarehouseDetail], with '' turned back into '
    // and @TenantId_ / @OrgId_ replaced by the real numbers.
    private static function innerSql(int $tenantId, int $orgId): string
    {
        $sql = <<<'WAREHOUSEDETAIL'
(
    SELECT A.[WarehouseId]
        ,A.[WarehouseCode] AS 'Warehouse Code'
        ,A.[WarehouseName] AS 'Warehouse Name'
        ,D.DisplayName AS 'Business Unit'
        ,CASE WHEN A.[IsQuarantine] = 1 THEN 'Yes' ELSE 'No' END AS 'Is Quarantine'
        ,C.[WarehouseCode] AS 'Quarantine Warehouse'
        ,A.[Address] AS 'Address'
        ,A.[Phone1] AS 'Contact No'
        ,OH.ProvinceId AS 'ProvinceId'
        ,OH.ProvinceCode
        ,OH.ProvinceEng
        ,OH.ProvinceNpl
        ,OH.DistrictId AS 'DistrictId'
        ,OH.DistrictCode
        ,OH.DistrictEng
        ,OH.DistrictNpl
        ,OH.LLGId
        ,OH.LLGCode
        ,OH.LLGEng
        ,OH.LLGNpl
        ,OH.SDPId
        ,OH.SDPCode
        ,OH.SDPEng
        ,OH.SDPNpl
        ,CASE D.[AccessMode] WHEN 0 THEN 'None'
            WHEN 1 THEN 'Online'
            WHEN 2 THEN 'Offline'
            WHEN 3 THEN 'Mobile'
            WHEN 4 THEN 'Non-Reporting' ELSE '' END AS 'AccessMode'
        ,D.SbuNotationId AS 'SbuNotationId'
        ,D.HealthFacilityId AS 'HealthFacilityTypeId'
        ,B.ListValue AS 'HealthFacilityTypeCode'
        ,E.ListValue AS 'Status'
    FROM [inventory].[Warehouse] A WITH (NOLOCK)
    INNER JOIN [org].[Organization] D WITH (NOLOCK)
        ON A.TenantId = {{TENANT_ID}}
        AND A.OrgId = {{ORG_ID}}
        AND A.[TenantId] = D.[TenantId]
        AND A.[BusinessUnitId] = D.OrgId
        AND A.IsQuarantine = 0
    INNER JOIN [org].[OrganizationHierarchy] OH WITH (NOLOCK)
        ON A.TenantId = OH.TenantId
        AND A.BusinessUnitId = OH.OrgId
    INNER JOIN [system].[ListValue] B WITH (NOLOCK)
        ON A.[TenantId] = B.[TenantId]
        AND A.[OrgId] = B.[OrgId]
        AND D.[HealthFacilityId] = B.[ListValueId]
        AND B.[ListId] = 117
    INNER JOIN [system].[ListValue] E
        ON A.TenantId = E.TenantId
        AND A.[OrgId] = E.[OrgId]
        AND E.ListId = 11
        AND A.[Status] = E.ListValueId
    LEFT OUTER JOIN [inventory].[Warehouse] C WITH (NOLOCK)
        ON A.[TenantId] = C.[TenantId]
        AND A.[QuarantineWarehouseId] = C.[WarehouseId]
) X
WAREHOUSEDETAIL;

        return str_replace(['{{TENANT_ID}}', '{{ORG_ID}}'], [(string) $tenantId, (string) $orgId], $sql);
    }
}
