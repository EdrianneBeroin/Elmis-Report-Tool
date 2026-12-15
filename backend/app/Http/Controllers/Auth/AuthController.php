<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Http\Middleware\EnsureErpAccountActive;
use App\Services\ErpAuthenticator;
use App\Services\ErpReportAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $erpUser = ErpAuthenticator::attempt($credentials['email'], $credentials['password']);

        if (! $erpUser) {
            throw ValidationException::withMessages([
                'email' => 'Invalid email or password.',
            ]);
        }

        if ($erpUser['account_problem'] !== null) {
            throw ValidationException::withMessages([
                'email' => $erpUser['account_problem'],
            ]);
        }

        if (ErpReportAccess::enabled()) {
            ErpReportAccess::forget((int) $erpUser['user_id']);
            $orgId = $erpUser['org_id'] === null ? null : (int) $erpUser['org_id'];
            if (ErpReportAccess::allowedReports((int) $erpUser['user_id'], $orgId) === []) {
                throw ValidationException::withMessages([
                    'email' => 'Your account does not have access to any reports. Ask your eLMIS administrator to grant report permissions.',
                ]);
            }
        }

        $user = User::firstOrNew([
            'tenant_id' => $erpUser['tenant_id'],
            'erp_user_id' => $erpUser['user_id'],
        ]);
        $user->name = $erpUser['display_name'];
        $user->email = $credentials['email'];
        $user->org_id = $erpUser['org_id'];
        $user->warehouse_id = $erpUser['warehouse_id'];
        if (! $user->exists) {
            $user->password = Str::random(40);
        }
        $user->save();

        Auth::login($user, remember: true);
        $request->session()->put('erp_profile', [
            'role_id' => $erpUser['role_id'],
            'role' => $erpUser['role'],
        ]);
        $request->session()->put(EnsureErpAccountActive::CHECKED_AT, time());
        $request->session()->regenerate();

        return response()->json([
            'user' => $this->userPayload($user, $request),
        ]);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function user(Request $request)
    {
        return response()->json([
            'user' => $this->userPayload($request->user(), $request),
        ]);
    }

    private function userPayload(User $user, Request $request): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'org_id' => $user->org_id,
            'warehouse_id' => $user->warehouse_id === null ? null : (string) $user->warehouse_id,
            'allowed_reports' => ErpReportAccess::enabled() ? ErpReportAccess::allowedReportsFor($user) : null,
            ...$request->session()->get('erp_profile', []),
        ];
    }
}
