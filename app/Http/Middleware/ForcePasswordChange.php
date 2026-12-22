<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class ForcePasswordChange
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if ($user && $user->must_change_password && ! $request->routeIs('password.force', 'password.force.update', 'logout', 'two-factor.*', 'verify', 'media')) {
            return redirect()->route('password.force');
        }

        return $next($request);
    }
}
