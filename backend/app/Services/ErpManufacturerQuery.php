<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;


class ErpManufacturerQuery
{
    public static function run(int $tenantId, int $orgId): array
    {
        $sql = <<<'MANUFACTURER'
SELECT A.[ManufacturerId]   AS [ManufacturerId]
     , A.[ManufacturerCode] AS [Manufacturer Code]
     , A.[ManufacturerName] AS [Manufacturer Name]
     , A.[ContactName]      AS [Contact Name]
     , A.[Phone1], A.[Phone2], A.[Mobile], A.[Email], A.[Fax], A.[Address]
     , A.[Website]          AS [Web Site]
     , A.[Designation], A.[Country]
     , CASE WHEN A.[DDAListed] = 1 THEN 'True' ELSE 'False' END AS [DDAListed]
     , ISNULL(C.ListValue, '') AS [Status]
     , ISNULL(L.ListValue, '') AS [Doc Status]
     , ISNULL(J.Email, '')     AS [Created User]
     , A.[CreatedDate]      AS [Created Date]
FROM [inventory].[ProductManufacturer] A WITH (NOLOCK)
LEFT JOIN [system].[ListValue] C WITH (NOLOCK)
    ON C.TenantId = A.TenantId AND C.OrgId = A.OrgId AND C.ListId = 11 AND C.ListValueId = A.[Status]
LEFT JOIN [system].[ListValue] L WITH (NOLOCK)
    ON L.TenantId = A.TenantId AND L.OrgId = A.OrgId AND L.ListId = 10 AND L.ListValueId = A.[DocStatus]
LEFT JOIN [admin].[User] J WITH (NOLOCK)
    ON J.TenantId = A.TenantId AND J.UserId = A.CreatedUserId
WHERE A.TenantId = ?
  AND A.OrgId = ?
  AND A.ManufacturerCode <> ''
ORDER BY A.[ManufacturerName]
MANUFACTURER;

        
        return array_map(
            static fn ($row) => (array) $row,
            DB::connection('sqlsrv_report')->select($sql, [$tenantId, $orgId]),
        );
    }
}
