<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEmployee
{
    /**
     * Allow only users that have the Employee role and an associated employee record.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermissionTo('employee-portal.dashboard') || ! $user->employee) {
            abort(403, $this->deniedMessage($user));
        }

        return $next($request);
    }

    /**
     * Only suggest creating the employee record to users who are able to do that themselves.
     */
    private function deniedMessage(?User $user): string
    {
        if ($user && ! $user->employee && ($user->can('users.create-employee') || $user->can('users.*'))) {
            return __('Access denied. You must be registered as an employee to access this view. From menu bar, go to Management → System → Users, locate your user, and click "Create Employee" to create an employee for your account.');
        }

        return __('Access denied. The employee portal is only available to registered employees. Please ask your company administrator or support to set it up for your account.');
    }
}
