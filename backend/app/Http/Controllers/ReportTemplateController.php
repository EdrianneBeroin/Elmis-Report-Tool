<?php

namespace App\Http\Controllers;

use App\Services\ErpReportTemplateDirectory;
use Illuminate\Http\Request;

class ReportTemplateController extends Controller
{
    public function index(Request $request, string $reportKey)
    {
        // The original prepends --None-- in reportpool.js rather than storing it, so it is
        // always present even when the user has been granted nothing.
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
}
