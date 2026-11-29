<?php

namespace App\Http\Middleware;

use App\Auth\AdminAuthenticatorSession;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RequireAdminTotp
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user('web');
        if (! $user instanceof User) {
            return $next($request);
        }
        $proof = AdminAuthenticatorSession::proof($user);
        if ($proof === null && $user->admin_totp_required) {
            return redirect()->guest(route('filament.admin.auth.multi-factor-authentication.set-up-required'));
        }
        if ($proof !== null && $request->session()->get(AdminAuthenticatorSession::KEY) !== $proof) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->guest(route('filament.admin.auth.login'));
        }

        return $next($request);
    }
}
