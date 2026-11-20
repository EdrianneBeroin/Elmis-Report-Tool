<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ErpReportTemplateResolver
{
    public static function resolve(int $tenantId, int $erpTemplateId): ?array
    {
        $row = DB::connection('sqlsrv_metadata')->selectOne(
            'SELECT SqlWhere, JsonFilters FROM metadata.ReportTemplate WHERE TenantId = ? AND TemplateId = ? AND Status = 1',
            [$tenantId, $erpTemplateId],
        );

        if (! $row) {
            return null;
        }

        $sqlWhere = null;
        if (! empty($row->SqlWhere)) {
            $sqlWhere = trim(urldecode($row->SqlWhere));
        }

        $filters = json_decode((string) $row->JsonFilters, true) ?? [];

        $warehouseIds = null;
        if (! empty($filters['FillWare'])) {
            $ids = array_map(
                static fn ($w) => (string) $w['WarehouseId'],
                array_filter($filters['FillWare'], static fn ($w) => ($w['filter'] ?? 0) == 1),
            );
            $warehouseIds = $ids !== [] ? implode(',', $ids) : null;
        }

        $productIds = null;
        if (! empty($filters['FillProd'])) {
            $ids = array_map(
                static fn ($p) => (string) $p['ProductId'],
                $filters['FillProd'],
            );
            $productIds = $ids !== [] ? implode(',', $ids) : null;
        }

        $orgLevel = static function (int $level) use ($filters): ?string {
            if (empty($filters['FillPostOrg1'])) {
                return null;
            }
            $ids = array_map(
                static fn ($p) => (string) $p['OrgId'],
                array_filter($filters['FillPostOrg1'], static fn ($p) => ($p['filter'] ?? 0) == $level),
            );

            return $ids !== [] ? implode(',', $ids) : null;
        };

        $provinceIds = $orgLevel(1);
        $districtIds = $orgLevel(2);
        $llgIds = $orgLevel(3);
        $sdpIds = $orgLevel(4);

        $vendorIds = null;
        if (! empty($filters['FillVend'])) {
            $ids = array_map(
                static fn ($v) => (string) $v['VendorId'],
                array_filter($filters['FillVend'], static fn ($v) => ($v['filter'] ?? 0) == 1),
            );
            $vendorIds = $ids !== [] ? implode(',', $ids) : null;
        }

        $reasonIds = null;
        if (! empty($filters['FillReason'])) {
            $ids = array_map(
                static fn ($r) => (string) $r['ReasonId'],
                array_filter($filters['FillReason'], static fn ($r) => ($r['filter'] ?? 0) == 1),
            );
            $reasonIds = $ids !== [] ? implode(',', $ids) : null;
        }

        $quarterId = null;
        $periodId = null;
        if (! empty($filters['FillFinancialQuarter'][0])) {
            $q = $filters['FillFinancialQuarter'][0];
            $quarterId = isset($q['QuarterId']) ? (int) $q['QuarterId'] : null;
            $periodId = isset($q['periodId']) ? (int) $q['periodId'] : null;
        }

        if ($warehouseIds === null && $provinceIds === null && $productIds === null
            && $vendorIds === null && $reasonIds === null
            && $districtIds === null && $llgIds === null && $sdpIds === null) {
            throw new \RuntimeException(
                "ERP template {$erpTemplateId} resolved with no warehouse/province/product/vendor/reason scope — ".
                'refusing to run unrestricted against the live ERP. The JsonFilters shape may have changed.'
            );
        }

        return [
            'sqlWhere' => $sqlWhere,
            'warehouseIds' => $warehouseIds,
            'productIds' => $productIds,
            'vendorIds' => $vendorIds,
            'reasonIds' => $reasonIds,
            'provinceIds' => $provinceIds,
            'districtIds' => $districtIds,
            'llgIds' => $llgIds,
            'sdpIds' => $sdpIds,
            'quarterId' => $quarterId,
            'periodId' => $periodId,
        ];
    }
}
