<?php

namespace App\Http\Controllers;

use App\Services\ErpReportFilterOptions;
use Illuminate\Http\Request;
use Throwable;

class ReportFilterOptionsController extends Controller
{
    public function periods(Request $request)
    {
        return $this->guard(fn () => [
            'periods' => ErpReportFilterOptions::periods(
                (int) config('erp.tenant_id'),
                (int) $request->user()->org_id,
            ),
        ]);
    }

    public function warehouses(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->guard(fn () => [
            'warehouses' => ErpReportFilterOptions::warehouses(
                (int) config('erp.tenant_id'),
                (int) $request->user()->erp_user_id,
                $validated['q'] ?? null,
            ),
        ]);
    }

    public function products(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->guard(fn () => [
            'products' => ErpReportFilterOptions::products(
                (int) config('erp.tenant_id'),
                $validated['q'] ?? null,
            ),
        ]);
    }

    public function organizations(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->guard(fn () => [
            'organizations' => ErpReportFilterOptions::organizations(
                (int) config('erp.tenant_id'),
                $validated['q'] ?? null,
            ),
        ]);
    }

    public function adjustmentReasons(Request $request)
    {
        return $this->guard(fn () => [
            'reasons' => ErpReportFilterOptions::adjustmentReasons((int) config('erp.tenant_id')),
        ]);
    }

    public function locations(Request $request)
    {
        $validated = $request->validate([
            'level' => ['required', 'in:region,province,city,office'],
            'parent_ids' => ['nullable', 'array'],
            'parent_ids.*' => ['integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->guard(fn () => [
            'locations' => ErpReportFilterOptions::locations(
                (int) config('erp.tenant_id'),
                $validated['level'],
                $validated['parent_ids'] ?? [],
                $validated['q'] ?? null,
            ),
        ]);
    }

    private function guard(callable $fetch)
    {
        try {
            return response()->json($fetch());
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load filter options from the ERP.',
            ], 502);
        }
    }
}
