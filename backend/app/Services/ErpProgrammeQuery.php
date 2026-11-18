<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// Based on [reports].[ProgrammeDetail] (ERP form 9041).
// A plain list from purchase.Donor. The procedure's location filters were never used, so there are none here.
// LEFT JOINs instead of the original INNER JOINs, so a programme with a missing lookup is never dropped
class ErpProgrammeQuery
{
    public static function run(int $tenantId, int $orgId): array
    {
        $sql = <<<'PROGRAMME'
SELECT A.[DonorId]      AS [ProgrammeId]
     , A.[DonorCode]    AS [Programme Code]
     , A.[Description]  AS [Programme Name]
     , A.[ContactName]  AS [Contact Name]
     , A.[Phone1], A.[Phone2], A.[Mobile], A.[Email], A.[Fax], A.[Address]
     , A.[Website]      AS [Web Site]
     , A.[Designation]
     , ISNULL(C.ListValue, '') AS [Status]
     , ISNULL(L.ListValue, '') AS [Doc Status]
     , ISNULL(J.Email, '')     AS [Created User]
     , A.[CreatedDate]  AS [Created Date]
     , A.[ReleasedDate] AS [Released Date]
FROM [purchase].[Donor] A WITH (NOLOCK)
LEFT JOIN [system].[ListValue] C WITH (NOLOCK)
    ON C.TenantId = A.TenantId AND C.OrgId = A.OrgId AND C.ListId = 11 AND C.ListValueId = A.[Status]
LEFT JOIN [system].[ListValue] L WITH (NOLOCK)
    ON L.TenantId = A.TenantId AND L.OrgId = A.OrgId AND L.ListId = 10 AND L.ListValueId = A.[DocStatus]
LEFT JOIN [admin].[User] J WITH (NOLOCK)
    ON J.TenantId = A.TenantId AND J.UserId = A.CreatedUserId
WHERE A.TenantId = ?
  AND A.OrgId = ?
  AND A.DocType = 1280
  AND A.DonorCode <> ''
ORDER BY CASE WHEN C.ListValue = 'Active' THEN 0 ELSE 1 END, A.[Description]
PROGRAMME;

        // Bound parameters (?), so nothing is pasted into the SQL text.
        return array_map(
            static fn ($row) => (array) $row,
            DB::connection('sqlsrv_report')->select($sql, [$tenantId, $orgId]),
        );
    }
}
