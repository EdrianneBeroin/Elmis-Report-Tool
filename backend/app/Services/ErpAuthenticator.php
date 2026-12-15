<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ErpAuthenticator
{
    public static function attempt(string $username, string $password): ?array
    {
        $profile = DB::connection('sqlsrv')->selectOne(
            'SELECT A.OrgId, A.WarehouseId, A.DisplayName, A.RoleId, R.Description AS Role,
                    '.ErpAccountStatus::COLUMNS.'
             FROM admin.[User] A WITH (NOLOCK)
             LEFT JOIN METADATAWEB.metadata.Role R WITH (NOLOCK)
                 ON R.TenantId = A.TenantId AND R.RoleId = A.RoleId
             '.ErpAccountStatus::JOINS."
             WHERE A.TenantId = :tenantId
                 AND A.UserName = :userName
                 AND A.[Password] = HASHBYTES('SHA2_512', :password)",
            [
                'tenantId' => config('erp.tenant_id'),
                'userName' => $username,
                'password' => $password,
            ],
        );

        if (! $profile) {
            return null;
        }

        return [
            'tenant_id' => config('erp.tenant_id'),
            'user_id' => $profile->UserId,
            'org_id' => $profile->OrgId,
            'warehouse_id' => $profile->WarehouseId,
            'display_name' => $profile->DisplayName,
            'role_id' => $profile->RoleId,
            'role' => $profile->Role,
            'account_problem' => ErpAccountStatus::problem($profile),
        ];
    }
}
