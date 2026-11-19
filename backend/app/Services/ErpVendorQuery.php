<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// Based on [reports].[VendorDetail] (old eLMIS form 6066, "Supplier Information").
// A plain list from purchase.Vendor. The procedure ignores dates and locations; its only filter is a supplier list.
// LEFT JOINs instead of the original INNER JOINs, so a supplier with a missing lookup is never dropped.
// One address per supplier (OUTER APPLY TOP 1), so a second address can never duplicate a row.
// Missing dates stay NULL instead of the original's fake 1753-01-01. Sorted by supplier name.
class ErpVendorQuery
{
    public static function run(int $tenantId, int $orgId): array
    {
        $sql = <<<'VENDOR'
SELECT A.[VendorId] AS [SupplierId]
     , CASE A.[VendorType] WHEN 1 THEN 'External Organization' WHEN 2 THEN 'External Person'
                           WHEN 3 THEN 'Internal Organization' WHEN 4 THEN 'Internal Employee' ELSE '' END AS [Supplier Type]
     , A.[VendorCode] AS [Supplier Code]
     , A.[VendorName] AS [Supplier Name]
     , A.CreatedDate  AS [Created Date]
     , A.ReleasedDate AS [Released Date]
     , ISNULL(L.ListValue, '') AS [Doc Status]
     , ISNULL(J.Email, '')     AS [Created User]
     , ISNULL(C.ListValue, '') AS [Status]
     , B.[CurrencyCode]        AS [Currency]
     , ISNULL(H.[ListValue], '') AS [Supplier Group]
     , A.Web AS [Web Site], A.SearchTag AS [Search Tag], A.AssetServiceProvider AS [Asset Service Provider]
     , D.[ContactName] AS [Contact Name], D.[Phone1] AS [Phone 1], D.[Phone2] AS [Phone 2], D.[Mobile]
     , D.Fax, D.[Email] AS [E-mail], D.Designation
     , E.[PrintAddress] AS [Default Address]
     , A.TaxRegistrationNo AS [Tax Registration No]
FROM [purchase].[Vendor] A WITH (NOLOCK)
LEFT JOIN [system].[ListValue] C WITH (NOLOCK) ON C.TenantId = A.TenantId AND C.OrgId = A.OrgId AND C.ListId = 11 AND C.ListValueId = A.[Status]
LEFT JOIN [system].[ListValue] L WITH (NOLOCK) ON L.TenantId = A.TenantId AND L.OrgId = A.OrgId AND L.ListId = 10 AND L.ListValueId = A.[DocStatus]
LEFT JOIN [system].[ListValue] H WITH (NOLOCK) ON H.TenantId = A.TenantId AND H.OrgId = A.OrgId AND H.ListId = 29 AND H.ListValueId = A.VendorGroupId
LEFT JOIN [admin].[User] J WITH (NOLOCK) ON J.TenantId = A.TenantId AND J.UserId = A.CreatedUserId
LEFT JOIN [finance].[Currency] B WITH (NOLOCK) ON B.TenantId = A.TenantId AND B.[CurrencyId] = A.[CurrencyId]
LEFT JOIN [crm].[Contact] D WITH (NOLOCK) ON D.TenantId = A.TenantId AND D.[ContactId] = A.[ContactId]
OUTER APPLY (SELECT TOP 1 E.[PrintAddress] FROM [common].[Address] E WITH (NOLOCK)
             WHERE E.TenantId = A.TenantId AND E.Id = A.VendorId) E
WHERE A.TenantId = ?
  AND A.OrgId = ?
  AND A.VendorCode <> ''
ORDER BY A.[VendorName]
VENDOR;

        // Bound parameters (?), so nothing is pasted into the SQL text.
        return array_map(
            static fn ($row) => (array) $row,
            DB::connection('sqlsrv_report')->select($sql, [$tenantId, $orgId]),
        );
    }
}
