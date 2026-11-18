<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Based on [reports].[OrganizationHierarchyDetail], made faster by filtering FIRST:
//   1. #Scope : every office with its Region / Province / City (hierarchy table + inactive offices)
//   2. remove the offices outside the filters (or outside the user's default office)
//   3. final SELECT: details and lookup names, ONLY for the offices left, one page at a time
// The original built all ~37,000 offices, 9 lookup tables and 11 UPDATE passes, then filtered at the end.
class ErpOrgHierarchyQuery
{
    private const TOTAL_COLUMN = '__total';

    private const ORDER_BY = 'ORDER BY OH.[ProvinceEng], OH.[DistrictEng], OH.[LLGEng], A.[OrgName]';

    public static function run(
        int $tenantId,
        int $orgId,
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
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        ?int $defaultForUserId,
        int $page,
        int $perPage,
    ): string {
        // The procedure's @ProvinceString / @DistrictString / @LLGString / @SDPString filters.
        // (Region = ProvinceId, Province = DistrictId, City = LLGId, Office = OrgId, same as the original.)
        $conditions = [];
        if ($provinces !== null) {
            $conditions[] = "ProvinceId IN ({$provinces})";
        }
        if ($districts !== null) {
            $conditions[] = "DistrictId IN ({$districts})";
        }
        if ($llgs !== null) {
            $conditions[] = "LLGId IN ({$llgs})";
        }
        if ($sdps !== null) {
            $conditions[] = "OrgId IN ({$sdps})";
        }

        // Default scope (no filter picked): the logged-in user's default office, at that office's own level.
        // Read ONCE into variables first (speed rule 5).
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
    OR (@DefOffice <> 0 AND OrgId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND ProvinceId = @DefRegion)
)';
        }

        $scopeDelete = $conditions === []
            ? ''
            : "DELETE FROM #Scope WHERE NOT (\n    ".implode("\n    AND ", $conditions)."\n) OPTION (RECOMPILE);";

        $totalColumn = $perPage > 0 ? "\n    ,COUNT(*) OVER () AS [".self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{SCOPE_DELETE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, $scopeDelete, $totalColumn, self::ORDER_BY, $paging],
            self::sql(),
        );
    }

    // Only digits are allowed into the SQL text (stops SQL injection).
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

    private static function sql(): string
    {
        return <<<'ORGHIERARCHY'
SET NOCOUNT ON;
DECLARE @BSDate NVARCHAR(20) = [common].[GetBSDate](CAST(GETDATE() AS DATE));
DECLARE @ParentCompanyId INT = 0;
SELECT TOP 1 @ParentCompanyId = OrgId
FROM [org].[Organization] WITH (NOLOCK)
WHERE TenantId = {{TENANT_ID}} AND IsBalancingLevel = 1;
{{DECLARE}}
-- 1. Every office with its Region / Province / City.
SELECT OH.OrgId, OH.ProvinceId, OH.ProvinceCode, OH.ProvinceEng,
       OH.DistrictId, OH.DistrictCode, OH.DistrictEng,
       OH.LLGId, OH.LLGCode, OH.LLGEng
INTO #Scope
FROM [org].[OrganizationHierarchy] OH WITH (NOLOCK)
WHERE OH.TenantId = {{TENANT_ID}}
UNION ALL
-- Inactive offices (Status 3) are not in the hierarchy table: work out their parents.
SELECT X.OrgId, X.ProvinceId, ISNULL(PR.OrgCode, ''), ISNULL(PR.EngOrgName, ''),
       X.DistrictId, ISNULL(DI.OrgCode, ''), ISNULL(DI.EngOrgName, ''),
       X.LLGId, ISNULL(LL.OrgCode, ''), ISNULL(LL.EngOrgName, '')
FROM (
    SELECT A.OrgId,
           CASE A.SbuNotationId WHEN 1 THEN A.OrgId WHEN 2 THEN P1.OrgId WHEN 3 THEN P2.OrgId WHEN 4 THEN P3.OrgId ELSE 0 END AS ProvinceId,
           CASE A.SbuNotationId WHEN 2 THEN A.OrgId WHEN 3 THEN P1.OrgId WHEN 4 THEN P2.OrgId ELSE 0 END AS DistrictId,
           CASE A.SbuNotationId WHEN 3 THEN A.OrgId WHEN 4 THEN P1.OrgId ELSE 0 END AS LLGId
    FROM [org].[Organization] A WITH (NOLOCK)
    LEFT JOIN [org].[Organization] P1 WITH (NOLOCK) ON P1.TenantId = A.TenantId AND P1.OrgId = A.ParentId
    LEFT JOIN [org].[Organization] P2 WITH (NOLOCK) ON P2.TenantId = A.TenantId AND P2.OrgId = P1.ParentId
    LEFT JOIN [org].[Organization] P3 WITH (NOLOCK) ON P3.TenantId = A.TenantId AND P3.OrgId = P2.ParentId
    WHERE A.TenantId = {{TENANT_ID}} AND A.[Status] = 3
      AND NOT EXISTS (SELECT 1 FROM [org].[OrganizationHierarchy] Z WITH (NOLOCK)
                      WHERE Z.TenantId = A.TenantId AND Z.OrgId = A.OrgId)
) X
LEFT JOIN [org].[Organization] PR WITH (NOLOCK) ON PR.TenantId = {{TENANT_ID}} AND PR.OrgId = X.ProvinceId
LEFT JOIN [org].[Organization] DI WITH (NOLOCK) ON DI.TenantId = {{TENANT_ID}} AND DI.OrgId = X.DistrictId
LEFT JOIN [org].[Organization] LL WITH (NOLOCK) ON LL.TenantId = {{TENANT_ID}} AND LL.OrgId = X.LLGId;

-- 2. Keep only the offices in scope.
{{SCOPE_DELETE}}
CREATE CLUSTERED INDEX IX_Scope ON #Scope(OrgId);

-- 3. Details, only for the offices left.
SELECT A.OrgId
    ,OH.ProvinceId, OH.ProvinceCode, OH.ProvinceEng AS [Province]
    ,OH.DistrictId, OH.DistrictCode, OH.DistrictEng AS [District]
    ,OH.LLGId AS [MunicipalId], OH.LLGCode AS [MunicipalCode], OH.LLGEng AS [MunicipalName]
    ,ISNULL(BD.ListValue, '') AS [BudgetSource]
    ,ISNULL(E.ListValue, '') AS [HealthFacilityType]
    ,A.OrgCode
    ,A.OrgName
    ,ISNULL(A.EngOrgName, '') AS [EngOrgName]
    ,A.Prefix
    ,ISNULL(CASE WHEN LEN(J.Title) > 0 THEN J.Title + ' ' + J.FullName ELSE J.DisplayName END, '') AS [OfficeInCharge]
    ,A.Phone1
    ,A.Email
    ,ISNULL(H.ListValue, '') AS [EcologicalZone]
    ,ISNULL(G.ListValue, '') AS [Environment]
    ,A.RegionId
    ,CASE A.RegionId WHEN 1 THEN 'Eastern' WHEN 2 THEN 'Central' WHEN 3 THEN 'Western'
                     WHEN 4 THEN 'Mid-Western' WHEN 5 THEN 'Far-Western' ELSE '' END AS [Region]
    ,ISNULL(F.ListValue, '') AS [OwnershipType]
    ,CASE WHEN A.AccessMode IN (1,2,3) THEN 'N/A'
          ELSE CASE A.ReportingInterval WHEN 1 THEN 'Daily' WHEN 2 THEN 'Weekly' WHEN 3 THEN 'Monthly'
                                        WHEN 4 THEN 'Quarterly' WHEN 5 THEN 'Non-Reporting' ELSE '' END END AS [ReportingInterval]
    ,CASE A.AccessMode WHEN 0 THEN 'None' WHEN 1 THEN 'Online' WHEN 2 THEN 'Offline' WHEN 3 THEN 'Mobile'
                       WHEN 4 THEN 'Online - Summarized Transactions' ELSE 'Non-Reporting' END AS [AccessMode]
    ,ISNULL(S.ListValue, '') AS [Status]
    ,@BSDate AS [ReportExtractionBSDate]{{TOTAL_COLUMN}}
FROM #Scope OH
INNER JOIN [org].[Organization] A WITH (NOLOCK)
    ON A.TenantId = {{TENANT_ID}} AND A.OrgId = OH.OrgId
LEFT JOIN [org].[Employee] J WITH (NOLOCK)
    ON J.TenantId = {{TENANT_ID}} AND J.EmpId = A.EmpInCharge
LEFT JOIN [system].[ListValue] E WITH (NOLOCK)
    ON E.TenantId = {{TENANT_ID}} AND E.ListId = 117 AND E.OrgId = {{ORG_ID}} AND E.[Status] <> 0 AND E.ListValueId = A.HealthFacilityId AND E.ListValueId <> 0
LEFT JOIN [system].[ListValue] F WITH (NOLOCK)
    ON F.TenantId = {{TENANT_ID}} AND F.ListId = 118 AND F.OrgId = 0 AND F.[Status] <> 0 AND F.ListValueId = A.OwnershipId AND F.ListValueId <> 0
LEFT JOIN [system].[ListValue] G WITH (NOLOCK)
    ON G.TenantId = {{TENANT_ID}} AND G.ListId = 119 AND G.OrgId = 0 AND G.[Status] <> 0 AND G.ListValueId = A.EnvironmentId AND G.ListValueId <> 0
LEFT JOIN [system].[ListValue] H WITH (NOLOCK)
    ON H.TenantId = {{TENANT_ID}} AND H.ListId = 64 AND H.OrgId = 0 AND H.[Status] <> 0 AND H.ListValueId = A.EcoLocationId AND H.ListValueId <> 0
LEFT JOIN [system].[ListValue] S WITH (NOLOCK)
    ON S.TenantId = {{TENANT_ID}} AND S.ListId = 11 AND S.OrgId = @ParentCompanyId AND S.ListValueId = A.[Status]
LEFT JOIN [system].[ListValue] BD WITH (NOLOCK)
    ON BD.TenantId = {{TENANT_ID}} AND BD.ListId = 151 AND BD.OrgId = @ParentCompanyId AND BD.ListValueId = A.BudgetSourceId
{{ORDER_BY}}{{PAGING}};

DROP TABLE #Scope;
ORGHIERARCHY;
    }
}
