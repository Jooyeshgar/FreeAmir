<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class InvalidateImpersonationSession
{
    public function handle(Request $request, Closure $next): Response
    {
        // Sessions created before impersonation was retired require a fresh login.
        if ($request->session()->exists('impersonated_by')) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        return $next($request);
    }
}
