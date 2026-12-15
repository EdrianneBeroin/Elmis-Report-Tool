<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

class ErpAccountStatus
{
    public const COLUMNS = 'A.[UserId], A.[Status], A.[DocStatus], A.[EndDate], A.[UserLevel],
                    ISNULL(A.[ImeiNo], \'\') AS [ImeiNo],
                    CASE WHEN BO.[OrgId] IS NULL THEN 0 ELSE 1 END AS [AccessModeFound], BO.[AccessMode],
                    CASE WHEN EXISTS (SELECT 1 FROM [admin].[UserProfile] UP WITH (NOLOCK)
                                      WHERE UP.[TenantId] = A.[TenantId] AND UP.[UserId] = A.[UserId]
                                        AND UP.[CurrentProfile] = 1) THEN 1 ELSE 0 END AS [HasProfile]';

    public const JOINS = 'OUTER APPLY (SELECT TOP 1 UO.[BussinessUnitId] FROM [admin].[UserOrganization] UO WITH (NOLOCK)
                         WHERE UO.[TenantId] = A.[TenantId] AND UO.[UserId] = A.[UserId]
                         ORDER BY UO.[IsDefault] DESC) BU
             LEFT JOIN [org].[Organization] BO WITH (NOLOCK)
                 ON BO.[TenantId] = A.[TenantId] AND BO.[OrgId] = BU.[BussinessUnitId]';

    private const NO_END_DATE = '1753-01-01 00:00:00';

    private const ACTIVE = 2;

    private const LOCKED = 3;

    private const TERMINATED = 24;

    private const APPROVED_DOC = 3;

    private const NO_EXPIRY_USER_LEVEL = 3;

    private const MULTI_LOGIN_USER_LEVEL = 4;

    private const MOBILE_USER_LEVELS = [5, 6, 7];

    private const SYSTEM_USERS = [1, 2];

    public static function problem(object $account): ?string
    {
        $userId = (int) $account->UserId;
        $status = (int) $account->Status;
        $level = (int) $account->UserLevel;
        $hasImei = trim((string) $account->ImeiNo) !== '';
        $mode = (int) $account->AccessModeFound === 0 ? 0 : ($account->AccessMode === null ? null : (int) $account->AccessMode);

        if ($status === self::TERMINATED) {
            return 'Your account has been terminated.';
        }
        if ((int) $account->DocStatus !== self::APPROVED_DOC) {
            return 'Your account is not active yet. Please contact your administrator.';
        }
        if ($status === self::LOCKED && ! self::endDatePassed($account->EndDate)) {
            return 'Your account is locked. Please contact your administrator.';
        }
        if ($status !== self::ACTIVE && $status !== self::LOCKED && $userId !== 1) {
            return 'Your account is not active. Please contact your administrator.';
        }
        if ($status === self::ACTIVE && $level !== self::NO_EXPIRY_USER_LEVEL && self::endDatePassed($account->EndDate)) {
            return 'Your account has passed its active period. Please contact your administrator.';
        }
        if ($userId === 1) {
            return null;
        }
        if ($mode === 2 || $mode === 3) {
            return 'This account is set up for offline or mobile use only and cannot sign in on the web.';
        }
        if (($mode === 0 && $hasImei)
            || ($mode === 1 && ! in_array($level, self::MOBILE_USER_LEVELS, true) && $hasImei)) {
            return 'An incorrect business unit is assigned to your account. Please contact your administrator.';
        }
        if ($mode === 1 && in_array($level, self::MOBILE_USER_LEVELS, true)) {
            return 'This is a mobile account and cannot sign in on the web.';
        }
        if ($mode !== null && ! in_array($mode, [1, 2, 3, 4], true)
            && ! in_array($userId, self::SYSTEM_USERS, true) && $level !== self::MULTI_LOGIN_USER_LEVEL) {
            return 'Access is denied for this account. Please contact your administrator.';
        }
        if ((int) $account->HasProfile === 0) {
            return 'Your account does not have a profile. Please contact your administrator.';
        }

        return null;
    }

    public static function check(int $tenantId, int $userId): ?string
    {
        $account = DB::connection('sqlsrv')->selectOne(
            'SELECT '.self::COLUMNS.'
             FROM [admin].[User] A WITH (NOLOCK)
             '.self::JOINS.'
             WHERE A.[TenantId] = ? AND A.[UserId] = ?',
            [$tenantId, $userId],
        );

        return $account === null ? 'Your account no longer exists in eLMIS.' : self::problem($account);
    }

    private static function endDatePassed(mixed $endDate): bool
    {
        if ($endDate === null) {
            return false;
        }

        $utc = new DateTimeZone('UTC');
        $end = new DateTimeImmutable((string) $endDate, $utc);

        return $end != new DateTimeImmutable(self::NO_END_DATE, $utc) && $end < new DateTimeImmutable('now', $utc);
    }
}
