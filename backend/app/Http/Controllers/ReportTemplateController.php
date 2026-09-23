<?php

namespace App\Http\Controllers;

use App\Services\ErpReportTemplateDirectory;
use App\Services\ErpReportTemplateWriter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ReportTemplateController extends Controller
{
    public function index(Request $request, string $reportKey)
    {
        $none = ['id' => -1, 'name' => '--None--', 'filters' => []];

        $formId = ErpReportTemplateDirectory::formIdFor($reportKey);
        $user = $request->user();

        if ($formId === null || $user->erp_user_id === null || $user->org_id === null) {
            return response()->json(['templates' => [$none]]);
        }

        $templates = ErpReportTemplateDirectory::forUser(
            (int) ($user->tenant_id ?? config('erp.tenant_id')),
            $formId,
            (int) $user->erp_user_id,
            (int) $user->org_id,
        );

        return response()->json([
            'templates' => [$none, ...$templates],
        ]);
    }

    public function store(Request $request, string $reportKey)
    {
        $formId = ErpReportTemplateDirectory::formIdFor($reportKey);
        if ($formId === null) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'filters' => ['nullable', 'array'],
            'filters.periodId' => ['nullable', 'integer'],
            'filters.warehouseIds' => ['nullable', 'array'],
            'filters.warehouseIds.*' => ['string'],
            'filters.productIds' => ['nullable', 'array'],
            'filters.productIds.*' => ['string'],
            'filters.provinceIds' => ['nullable', 'array'],
            'filters.provinceIds.*' => ['integer'],
        ]);

        $filters = $validated['filters'] ?? [];
        $warehouseIds = $filters['warehouseIds'] ?? [];
        $productIds = $filters['productIds'] ?? [];
        $provinceIds = $filters['provinceIds'] ?? [];

        if ($warehouseIds === [] && $productIds === [] && $provinceIds === []) {
            throw ValidationException::withMessages([
                'filters' => 'Select at least one warehouse, product, or province before saving a template.',
            ]);
        }

        $user = $request->user();
        if ($user->erp_user_id === null || $user->org_id === null) {
            abort(422, 'Your account is not linked to an ERP user.');
        }

        $jsonFilters = [];
        if ($warehouseIds !== []) {
            $jsonFilters['FillWare'] = array_map(
                static fn ($id) => ['WarehouseId' => (string) $id, 'filter' => 1],
                $warehouseIds,
            );
        }
        if ($productIds !== []) {
            $jsonFilters['FillProd'] = array_map(
                static fn ($id) => ['ProductId' => (string) $id],
                $productIds,
            );
        }
        if ($provinceIds !== []) {
            $jsonFilters['FillPostOrg1'] = array_map(
                static fn ($id) => ['OrgId' => (int) $id, 'filter' => 1],
                $provinceIds,
            );
        }
        if (! empty($filters['periodId'])) {
            $jsonFilters['FillFinancialQuarter'] = [['periodId' => (int) $filters['periodId']]];
        }

        $templateId = ErpReportTemplateWriter::save(
            tenantId: (int) ($user->tenant_id ?? config('erp.tenant_id')),
            formId: $formId,
            orgId: (int) $user->org_id,
            userId: (int) $user->erp_user_id,
            templateName: $validated['name'],
            jsonFilters: $jsonFilters,
        );

        return response()->json([
            'template' => [
                'id' => $templateId,
                'name' => $validated['name'],
                'filters' => $filters,
            ],
        ], 201);
    }
}
