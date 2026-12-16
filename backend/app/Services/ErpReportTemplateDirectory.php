<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ErpReportTemplateDirectory
{
    private const REPORT_FORMS = [
        'a10-monthly-inventory' => 6367,
        'current-stock-status' => 6364,
        'near-expiry' => 6287,
        'stock-detail' => 6369,
        'dispense' => 6357,
        'pending-receive' => 6309,
        'receive-status' => 9039,
        'dispose-detail' => 6280,
        'batch-wise-statement' => 6302,
        'in-transit' => 6373,
        'requisition-summary' => 6303,
        'warehouse-details' => 6071,
        'commodity-issue-detail' => 6279,
        'stock-summary' => 6369,
        'expired-drug-list' => 6288,
        'near-expiry-supplier' => 9038,
        
    ];

    public static function formIdFor(string $reportKey): ?int
    {
        return self::REPORT_FORMS[$reportKey] ?? null;
    }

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
