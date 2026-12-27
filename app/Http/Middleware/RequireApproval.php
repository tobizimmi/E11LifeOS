<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs members out whose household still waits for an administrator. The sign-in pages refuse them
 * already; this holds for every other way to a session. App tokens are checked in AuthenticateApiToken.
 */
class RequireApproval
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->awaitsHouseholdApproval() !== true) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $message = __('Your account is waiting for an administrator to approve it.');

        return $request->expectsJson() ? response()->json(['message' => $message], 401) : redirect()->route('login')->with('status', $message);
    }
}
