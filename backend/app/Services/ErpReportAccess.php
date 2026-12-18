<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ErpReportAccess
{
    public const REPORT_FORMS = [
        'a10' => 6367,
        'stock-status' => 6364,
        'near-expiry' => 6287,
        'stock-detail' => 6369,
        'dispense' => 6357,
        'in-transit' => 6373,
        'requisition-summary' => 6303,
        'pending-receive' => 6309,
        'receive-status' => 9039,
        'dispose-detail' => 6280,
        'batch-wise-statement' => 6302,
        'ptr' => 1097,
        'warehouse-detail-report' => 6071,
        'user-status-report' => 6341,
        'org-hierarchy-report' => 6305,
        'funding-source-info' => 9043,
        'programme-info-report' => 9041,
        'manufacturer-report' => 9042,
        'purchase-return-report' => 6372,
        'vendor-info-report' => 6066,
        'commodity-issue-detail' => 6279,
        'commodity-receive-summary' => 6306,
        'commodity-issue-summary' => 6304,
        'stock-summary' => 6275,
        'outbound-summary' => 6279,
        'inbound-summary' => 6278,
        'abc-inventory' => 6371,
        'stock-card' => 9040,
        'movement-per-sku' => 6369,
        'quarterly-stock-out' => 6314,
        'expired-drug-list' => 6288,
        'near-expiry-supplier' => 9038,
        'allocation-list-detail' => 6360,
        'stock-adjustment-detail' => 6296,
        'stock-availability-consumption' => 6294,
    ];

    private const TEMPLATE_REPORTS = [
        'a10-monthly-inventory' => 'a10',
        'current-stock-status' => 'stock-status',
        'near-expiry' => 'near-expiry',
        'stock-detail' => 'stock-detail',
        'dispense' => 'dispense',
        'pending-receive' => 'pending-receive',
        'receive-status' => 'receive-status',
        'dispose-detail' => 'dispose-detail',
        'batch-wise-statement' => 'batch-wise-statement',
        'in-transit' => 'in-transit',
        'requisition-summary' => 'requisition-summary',
        'warehouse-details' => 'warehouse-detail-report',
        'commodity-issue-detail' => 'commodity-issue-detail',
        'stock-summary' => 'stock-summary',
        'expired-drug-list' => 'expired-drug-list',
        'near-expiry-supplier' => 'near-expiry-supplier',
    ];

    private const PRINT_REPORTS = ['ptr'];

    private const USER_PERMISSION = 1015;

    private const CACHE_SECONDS = 300;

    public static function enabled(): bool
    {
        return (bool) config('erp.report_permissions');
    }

    public static function allowedReports(int $erpUserId, ?int $orgId): array
    {
        if ($orgId === null) {
            return [];
        }

        $tenantId = (int) config('erp.tenant_id');

        return Cache::remember(self::reportsKey($erpUserId), self::CACHE_SECONDS, function () use ($tenantId, $erpUserId, $orgId) {
            $forms = implode(',', array_unique(self::REPORT_FORMS));
            $rows = DB::connection('sqlsrv')->select(
                "SELECT [FormId], MAX(CAST([AllowView] AS INT)) AS [CanView], MAX(CAST([AllowPrint] AS INT)) AS [CanPrint]
                 FROM [admin].[UserPermission] WITH(NOLOCK)
                 WHERE [TenantId] = ? AND [Id] = ? AND [OrgId] = ? AND [PermissionType] = ?
                   AND [FormId] IN ({$forms})
                 GROUP BY [FormId]",
                [$tenantId, $erpUserId, $orgId, self::USER_PERMISSION],
            );

            $granted = [];
            foreach ($rows as $row) {
                $granted[(int) $row->FormId] = ['view' => (int) $row->CanView === 1, 'print' => (int) $row->CanPrint === 1];
            }

            return array_keys(array_filter(
                self::REPORT_FORMS,
                static fn ($form, $kind) => $granted[$form][in_array($kind, self::PRINT_REPORTS, true) ? 'print' : 'view'] ?? false,
                ARRAY_FILTER_USE_BOTH,
            ));
        });
    }

    public static function allowedReportsFor(User $user): array
    {
        return self::allowedReports((int) $user->erp_user_id, $user->org_id === null ? null : (int) $user->org_id);
    }

    public static function reportForTemplateKey(string $templateKey): ?string
    {
        return self::TEMPLATE_REPORTS[$templateKey] ?? null;
    }

    public static function accessibleWarehouses(User $user): array
    {
        $tenantId = (int) config('erp.tenant_id');
        $erpUserId = (int) $user->erp_user_id;

        return Cache::remember(self::warehousesKey($erpUserId), self::CACHE_SECONDS, fn () => array_map(
            static fn ($r) => (string) $r->WarehouseId,
            DB::connection('sqlsrv_report')->select(
                'SELECT DISTINCT [WarehouseId] FROM [admin].[ReportAccessibleWarehouse] WITH(NOLOCK)
                 WHERE [TenantId] = ? AND [UserId] = ? AND [ReportEnabled] = 1',
                [$tenantId, $erpUserId],
            ),
        ));
    }

    public static function limitWarehouses(User $user, ?string $warehouseIds): ?string
    {
        if (! self::enabled()) {
            return $warehouseIds;
        }

        $accessible = self::accessibleWarehouses($user);
        if ($accessible === []) {
            abort(403, 'Your account has no warehouses enabled for reports in eLMIS.');
        }

        if ($warehouseIds === null) {
            return implode(',', $accessible);
        }

        $picked = array_filter(array_map('trim', explode(',', $warehouseIds)), static fn ($id) => $id !== '');
        $kept = array_values(array_intersect($picked, $accessible));
        if ($kept === []) {
            abort(403, 'Your account does not have report access to the selected warehouse.');
        }

        return implode(',', $kept);
    }

    public static function forget(int $erpUserId): void
    {
        Cache::forget(self::reportsKey($erpUserId));
        Cache::forget(self::warehousesKey($erpUserId));
    }

    private static function reportsKey(int $erpUserId): string
    {
        return 'erp.report_access.reports.'.config('erp.tenant_id').'.'.$erpUserId;
    }

    private static function warehousesKey(int $erpUserId): string
    {
        return 'erp.report_access.warehouses.'.config('erp.tenant_id').'.'.$erpUserId;
    }
}
