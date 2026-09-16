<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ErpCurrentPeriodResolver
{
    /**
     * @return array{periodId: int, monthId: int, fromDate: string, toDate: string}|null
     */
    public static function resolve(int $tenantId, int $orgId, ?string $onDate = null): ?array
    {
        $onDate ??= date('Y-m-d');

        $row = DB::connection('sqlsrv_report')->selectOne(
            'SELECT TOP 1 FP.PeriodId, MP.BSMonth, MP.ADStartDate, MP.ADEndDate
             FROM [admin].FinancialPeriod FP WITH(NOLOCK)
             INNER JOIN [admin].NepaliMonthMapping MP WITH(NOLOCK)
                 ON MP.SubPeriodId = FP.SubPeriodId
             WHERE FP.TenantId = ? AND FP.OrgId = ?
               AND CAST(? AS DATE) BETWEEN CAST(MP.ADStartDate AS DATE) AND CAST(MP.ADEndDate AS DATE)
             ORDER BY FP.Status, FP.PeriodId DESC',
            [$tenantId, $orgId, $onDate],
        );

        if (! $row) {
            return null;
        }

        return [
            'periodId' => (int) $row->PeriodId,
            'monthId' => (int) $row->BSMonth,
            'fromDate' => substr((string) $row->ADStartDate, 0, 10),
            'toDate' => substr((string) $row->ADEndDate, 0, 10),
        ];
    }

    /**
     * @return array{fromDate: string, toDate: string}|null
     */
    public static function rangeFor(int $tenantId, int $orgId, int $periodId, int $monthId): ?array
    {
        $row = DB::connection('sqlsrv_report')->selectOne(
            'SELECT TOP 1 MP.ADStartDate, MP.ADEndDate
             FROM [admin].FinancialPeriod FP WITH(NOLOCK)
             INNER JOIN [admin].NepaliMonthMapping MP WITH(NOLOCK)
                 ON MP.SubPeriodId = FP.SubPeriodId
             WHERE FP.TenantId = ? AND FP.OrgId = ? AND FP.PeriodId = ? AND MP.BSMonth = ?',
            [$tenantId, $orgId, $periodId, $monthId],
        );

        if (! $row) {
            return null;
        }

        return [
            'fromDate' => substr((string) $row->ADStartDate, 0, 10),
            'toDate' => substr((string) $row->ADEndDate, 0, 10),
        ];
    }

    /**
     * @return array{yearId: int, minYear: int, minMonth: int}|null
     */
    public static function monthScope(int $tenantId, int $orgId, int $periodId, int $monthId): ?array
    {
        $row = DB::connection('sqlsrv_report')->selectOne(
            'SELECT TOP 1 MP.BSYear, MP.BSMonth
             FROM [admin].FinancialPeriod FP WITH(NOLOCK)
             INNER JOIN [admin].NepaliMonthMapping MP WITH(NOLOCK)
                 ON MP.SubPeriodId = FP.SubPeriodId
             WHERE FP.TenantId = ? AND FP.OrgId = ? AND FP.PeriodId = ? AND MP.BSMonth = ?',
            [$tenantId, $orgId, $periodId, $monthId],
        );

        if (! $row) {
            return null;
        }

        $year = (int) $row->BSYear;
        $month = (int) $row->BSMonth;

        return [
            'yearId' => $year,
            'minYear' => $month === 1 ? $year - 1 : $year,
            'minMonth' => $month === 1 ? 12 : $month - 1,
        ];
    }
}
