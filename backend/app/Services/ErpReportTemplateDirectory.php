<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Which saved templates a user may see, read live from METADATAWEB.
 *
 * The ERP grants templates per user through metadata.ReportTemplateUser: a template is
 * only offered to you if a row grants it to you. This mirrors metadata.GetReportTemplates,
 * which the original's Report/GetReportTemplatesMetadata endpoint calls:
 *
 *     FROM metadata.ReportTemplateUser A
 *     INNER JOIN metadata.ReportTemplate B
 *       ON A.TenantId = B.TenantId AND A.TemplateId = B.TemplateId
 *     WHERE B.TenantId = @TenantId AND B.FormId = @FormId
 *       AND A.UserId = @UserId AND B.OrgId = @OrgId
 *       AND B.Status <> 0
 *
 * Reading this live rather than mirroring it locally is deliberate: the grant is per user,
 * so any local copy would have to carry the user dimension to stay correct.
 */
class ErpReportTemplateDirectory
{
    /**
     * The ERP FormId behind each report we expose.
     *
     * @var array<string, int>
     */
    private const REPORT_FORMS = [
        'a10-monthly-inventory' => 6367,
        'current-stock-status' => 6364,
        'near-expiry' => 6287,
        'stock-detail' => 6369,
    ];

    public static function formIdFor(string $reportKey): ?int
    {
        return self::REPORT_FORMS[$reportKey] ?? null;
    }

    /**
     * The templates granted to one user for one form, named as the dropdown shows them.
     *
     * @return list<array{id: int, name: string, filters: array<string, mixed>}>
     */
    public static function forUser(int $tenantId, int $formId, int $userId, int $orgId): array
    {
        $rows = DB::connection('sqlsrv_metadata')->select(
            'SELECT B.TemplateId, B.TemplateName, B.JsonFilters
             FROM metadata.ReportTemplateUser A WITH(NOLOCK)
             INNER JOIN metadata.ReportTemplate B WITH(NOLOCK)
               ON A.TenantId = B.TenantId AND A.TemplateId = B.TemplateId
             WHERE B.TenantId = ? AND B.FormId = ? AND A.UserId = ? AND B.OrgId = ?
               AND B.Status <> 0 AND B.TemplateType = 1
             ORDER BY B.TemplateName',
            [$tenantId, $formId, $userId, $orgId],
        );

        return array_map(static fn ($row) => [
            'id' => (int) $row->TemplateId,
            'name' => (string) $row->TemplateName,
            'filters' => self::periodFilters($row->JsonFilters),
        ], $rows);
    }

    /**
     * Whether this user may run this template.
     *
     * The listing alone is not access control: template_id arrives from the client, so
     * every report run re-checks the grant before the scope is resolved.
     */
    public static function isGrantedTo(int $tenantId, int $formId, int $userId, int $orgId, int $templateId): bool
    {
        return DB::connection('sqlsrv_metadata')->selectOne(
            'SELECT TOP 1 1 AS granted
             FROM metadata.ReportTemplateUser A WITH(NOLOCK)
             INNER JOIN metadata.ReportTemplate B WITH(NOLOCK)
               ON A.TenantId = B.TenantId AND A.TemplateId = B.TemplateId
             WHERE B.TenantId = ? AND B.FormId = ? AND A.UserId = ? AND B.OrgId = ?
               AND B.TemplateId = ? AND B.Status <> 0 AND B.TemplateType = 1',
            [$tenantId, $formId, $userId, $orgId, $templateId],
        ) !== null;
    }

    /**
     * The period a template saved, when it has one. A10's query genuinely filters by
     * PeriodId/QuarterString; Stock Status and Near Expiry declare those parameters but
     * never read them, so a missing period there is not a problem.
     *
     * @return array<string, mixed>
     */
    private static function periodFilters(?string $jsonFilters): array
    {
        if ($jsonFilters === null || trim($jsonFilters) === '') {
            return [];
        }

        $decoded = json_decode($jsonFilters, true);
        if (! is_array($decoded)) {
            return [];
        }

        $quarter = $decoded['FillFinancialQuarter'][0] ?? null;
        if (! is_array($quarter)) {
            return [];
        }

        $out = [];
        if (isset($quarter['periodId']) && (int) $quarter['periodId'] > 0) {
            $out['periodId'] = (int) $quarter['periodId'];
        }
        if (isset($quarter['QuarterId']) && (int) $quarter['QuarterId'] > 0) {
            $out['quarterId'] = (int) $quarter['QuarterId'];
        }

        return $out;
    }
}
