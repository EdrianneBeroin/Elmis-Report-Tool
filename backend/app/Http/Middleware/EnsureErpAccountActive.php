<?php

namespace App\Http\Middleware;

use App\Services\ErpAccountStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureErpAccountActive
{
    public const CHECKED_AT = 'erp_account_checked_at';

    private const RECHECK_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }

        $checkedAt = (int) $request->session()->get(self::CHECKED_AT, 0);
        if (time() - $checkedAt < self::RECHECK_SECONDS) {
            return $next($request);
        }

        $problem = $user->erp_user_id === null
            ? 'Your account is not linked to eLMIS.'
            : ErpAccountStatus::check((int) config('erp.tenant_id'), (int) $user->erp_user_id);

        if ($problem !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => $problem, 'error' => 'account_inactive'], 401);
        }

        $request->session()->put(self::CHECKED_AT, time());

        return $next($request);
    }
}
