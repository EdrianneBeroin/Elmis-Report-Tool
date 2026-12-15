<?php

namespace App\Http\Middleware;

use App\Services\ErpReportAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureReportAccess
{
    public function handle(Request $request, Closure $next, string $report): Response
    {
        if (! ErpReportAccess::enabled()) {
            return $next($request);
        }

        $allowed = ErpReportAccess::allowedReportsFor($request->user());

        if ($report === 'any') {
            $granted = $allowed !== [];
        } elseif ($report === 'template') {
            $kind = ErpReportAccess::reportForTemplateKey((string) $request->route('reportKey'));
            $granted = $kind === null || in_array($kind, $allowed, true);
        } else {
            $granted = in_array($report, $allowed, true);
        }

        if (! $granted) {
            return response()->json([
                'message' => 'Your account does not have access to this report. Ask your eLMIS administrator for permission.',
                'error' => 'report_forbidden',
            ], 403);
        }

        return $next($request);
    }
}
