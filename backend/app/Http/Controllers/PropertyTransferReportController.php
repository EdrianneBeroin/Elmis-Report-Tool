<?php

namespace App\Http\Controllers;

use App\Services\ErpPropertyTransferReport;
use App\Services\ErpReportAccess;
use Illuminate\Http\Request;
use Throwable;

class PropertyTransferReportController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            return response()->json([
                'documents' => ErpPropertyTransferReport::search(
                    (int) config('erp.tenant_id'),
                    (int) $request->user()->org_id,
                    self::accessUserId($request),
                    $validated['q'] ?? null,
                ),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load commodity issues from the ERP.',
            ], 502);
        }
    }

    public function show(Request $request, string $docId)
    {
        if (! preg_match('/^\d{1,19}$/', $docId)) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        try {
            $report = ErpPropertyTransferReport::forDocument(
                (int) config('erp.tenant_id'),
                (int) $request->user()->org_id,
                self::accessUserId($request),
                $docId,
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not load the property transfer report from the ERP.',
            ], 502);
        }

        if ($report === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return response()->json($report);
    }

    private static function accessUserId(Request $request): ?int
    {
        return ErpReportAccess::enabled() ? (int) $request->user()->erp_user_id : null;
    }
}
