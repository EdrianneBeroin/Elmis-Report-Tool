<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpUserStatusQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY U.[Province], U.[District], U.[LLG], U.[SDP], U.[User Name]';

    public static function run(
        int $tenantId,
        int $orgId,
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

    public static function build(
        int $tenantId,
        int $orgId,
        ?string $warehouses,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        ?int $defaultForUserId,
        int $page,
        int $perPage,
    ): string {
        // The procedure's @WarehouseString / @ProvinceString ... filters, one AND line each.
        $conditions = [];
        if ($warehouses !== null) {
            $conditions[] = "F.WarehouseId IN ({$warehouses})";
        }
        if ($provinces !== null) {
            $conditions[] = "D.ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $conditions[] = "D.DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $conditions[] = "D.LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $conditions[] = "D.SDPId IN ({$sdps})";
        }

        // Default scope (no filter picked): the logged-in user's default office, at that office's own level.
        // Looked up ONCE into variables first; a per-row lookup here made SQL Server take over a minute.
        $declare = '';
        if ($defaultForUserId !== null) {
            $declare = "
DECLARE @HasDefault BIT = 0, @DefRegion INT = 0, @DefProvince INT = 0, @DefCity INT = 0, @DefOffice INT = 0;
SELECT TOP 1 @HasDefault = 1,
       @DefRegion = ISNULL(UOH.ProvinceId, 0), @DefProvince = ISNULL(UOH.DistrictId, 0),
       @DefCity = ISNULL(UOH.LLGId, 0), @DefOffice = ISNULL(UOH.SDPId, 0)
FROM [admin].[UserOrganization] UO WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] UOH WITH (NOLOCK)
    ON UO.TenantId = UOH.TenantId AND UO.BussinessUnitId = UOH.OrgId
WHERE UO.TenantId = {$tenantId} AND UO.UserId = {$defaultForUserId} AND UO.IsDefault = 1;
";
            $conditions[] = '(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND D.SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND D.LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND D.DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND D.ProvinceId = @DefRegion)
)';
        }

        $where = $conditions === [] ? '' : "\n  AND ".implode("\n  AND ", $conditions);

        $totalColumn = $perPage > 0 ? "\n     , COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{SCOPE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, $where, $totalColumn, self::ORDER_BY, $paging],
            self::sql(),
        );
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

    // Based on [reports].[UserStatusReport], made faster by filtering FIRST:
    //   1. #Users      : only the users in scope (filters applied here, not at the end)
    //   2. #LastActive : last login / audit / unlock date, ONLY for those users
    //   3. #Roles      : roles, ONLY for those users
    //   4. final SELECT: one page of rows, roles joined into one text per user
    // The original computed steps 2 and 3 for every user in the system, then filtered.
    // Left out on purpose (personal data, not on the old printout): DOB, citizenship no., personal address.
    private static function sql(): string
    {
        return <<<'USERSTATUS'
SET NOCOUNT ON;
DECLARE @BSDate NVARCHAR(20) = [common].[GetBSDate](CAST(GETDATE() AS DATE));
{{DECLARE}}
SELECT A.[UserId]
    ,A.[UserName] AS [User Name]
    ,A.[Title]
    ,A.[FullName]
    ,A.[DisplayName]
    ,A.[Email]
    ,ISNULL(A.PhoneNo, '') AS [PhoneNo]
    ,ISNULL(B.[FullName], '') AS [Employee Full Name]
    ,ISNULL(B.[Email], '') AS [EmpEmail]
    ,ISNULL(B.[ContactNo], '') AS [EmpContactNo]
    ,CASE WHEN B.Gender = 1 THEN 'Male' ELSE 'Female' END AS [Gender]
    ,B.[DateOfEmployment] AS [JoinedDate]
    ,B.[DesignationId]
    ,E.WarehouseId
    ,E.WarehouseName AS [Warehouse Name]
    ,C.BussinessUnitId
    ,D.ProvinceId, D.DistrictId, D.LLGId, D.SDPId
    ,D.[ProvinceEng] AS [Province]
    ,D.[DistrictEng] AS [District]
    ,D.[LLGEng] AS [LLG]
    ,D.[SDPEng] AS [SDP]
    ,D.OrgCode
    ,D.OrgEng AS [OrgName]
    ,CASE A.UserLevel WHEN 1 THEN 'Standard' WHEN 2 THEN 'Super' WHEN 4 THEN 'Report' END AS [UserLevel]
    ,H.ListValue AS [User Status]
    ,A.CreatedDate
INTO #Users
FROM [admin].[User] A WITH (NOLOCK)
INNER JOIN [system].[ListValue] H WITH (NOLOCK)
    ON A.[TenantId] = {{TENANT_ID}}
    AND A.[DocStatus] = 3
    AND A.TenantId = H.TenantId
    AND A.[Status] = H.ListValueId
    AND H.OrgId = {{ORG_ID}}
    AND H.ListId = 11
INNER JOIN [admin].[UserProfile] B WITH (NOLOCK)
    ON A.[TenantId] = B.[TenantId]
    AND A.[UserId] = B.[UserId]
    AND B.[CurrentProfile] = 1
INNER JOIN [admin].[UserOrganization] C WITH (NOLOCK)
    ON A.TenantId = C.TenantId
    AND A.UserId = C.UserId
    AND C.IsDefault = 1
INNER JOIN [org].[OrganizationHierarchy] D WITH (NOLOCK)
    ON D.[TenantId] = A.[TenantId]
    AND D.[OrgId] = C.[BussinessUnitId]
INNER JOIN [inventory].[WarehouseUser] F WITH (NOLOCK)
    ON A.TenantId = F.TenantId
    AND A.UserId = F.UserId
    AND C.BussinessUnitId = F.OrgId
    AND F.IsDefault = 1
INNER JOIN [inventory].[Warehouse] E WITH (NOLOCK)
    ON A.TenantId = E.TenantId
    AND F.WarehouseId = E.WarehouseId
    AND E.IsQuarantine = 0
WHERE 1 = 1{{SCOPE}}
OPTION (RECOMPILE);

CREATE CLUSTERED INDEX IX_Users ON #Users ([UserId]);

SELECT S.[UserId], MAX(S.[LastDate]) AS [LastActiveDate]
INTO #LastActive
FROM (
    SELECT L.[UserId], MAX(L.[LoginDate]) AS [LastDate]
    FROM [admin].[UserLog] L WITH (NOLOCK)
    WHERE L.[TenantId] = {{TENANT_ID}} AND L.[UserId] IN (SELECT [UserId] FROM #Users)
    GROUP BY L.[UserId]
    UNION ALL
    SELECT T.[UserId], MAX(T.[ActionDate])
    FROM [common].[AuditTrial] T WITH (NOLOCK)
    WHERE T.[TenantId] = {{TENANT_ID}} AND T.[UserId] IN (SELECT [UserId] FROM #Users)
    GROUP BY T.[UserId]
    UNION ALL
    SELECT K.[UserId], MAX(K.[UnlockedDate])
    FROM [admin].[UserUnlockHistoryDetails] K WITH (NOLOCK)
    WHERE K.[TenantId] = {{TENANT_ID}} AND K.[UserId] IN (SELECT [UserId] FROM #Users)
    GROUP BY K.[UserId]
) S
GROUP BY S.[UserId];

SELECT DISTINCT UR.[UserId], R.[Description] AS [Role]
INTO #Roles
FROM [METADATAWEB].[metadata].[UserAttachedRole] UR WITH (NOLOCK)
INNER JOIN [METADATAWEB].[metadata].[Role] R WITH (NOLOCK)
    ON UR.TenantId = R.TenantId
    AND UR.RoleId = R.RoleId
WHERE UR.TenantId = {{TENANT_ID}} AND UR.[UserId] IN (SELECT [UserId] FROM #Users);

SELECT U.[UserId], U.[User Name], U.[Title], U.[FullName], U.[DisplayName], U.[Email], U.[PhoneNo],
       U.[Employee Full Name], U.[EmpEmail], U.[EmpContactNo], U.[Gender], U.[JoinedDate],
       ISNULL(DE.[ListValue], '') AS [Designation],
       U.WarehouseId, U.[Warehouse Name], U.BussinessUnitId,
       LA.[LastActiveDate],
       CASE WHEN DATEDIFF(DAY, LA.[LastActiveDate], GETUTCDATE()) <= 7 THEN 'Active'
            WHEN DATEDIFF(DAY, LA.[LastActiveDate], GETUTCDATE()) <= 15 THEN 'Semi-active'
            ELSE 'Inactive' END AS [Status],
       U.ProvinceId, U.DistrictId, U.LLGId, U.SDPId,
       U.[Province], U.[District], U.[LLG], U.[SDP], U.OrgCode, U.[OrgName],
       U.[UserLevel], U.[User Status],
       STUFF((SELECT ',' + RR.[Role] FROM #Roles RR WHERE RR.[UserId] = U.[UserId]
              FOR XML PATH('')), 1, 1, '') AS [UserRole],
       U.CreatedDate,
       @BSDate AS [ReportExtractionBSDate]{{TOTAL_COLUMN}}
FROM #Users U
LEFT JOIN #LastActive LA ON LA.[UserId] = U.[UserId]
LEFT JOIN [system].[ListValue] DE WITH (NOLOCK)
    ON DE.TenantId = {{TENANT_ID}}
    AND DE.ListValueId = U.[DesignationId]
    AND DE.OrgId = {{ORG_ID}}
    AND DE.ListId = 141
{{ORDER_BY}}{{PAGING}};
USERSTATUS;
    }
}
