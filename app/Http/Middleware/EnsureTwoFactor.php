<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\TwoFactorController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * After the password: users with two-step login must enter a code before any other page, and
 * users whose role requires it but who have not set it up are sent to the setup page.
 * Also ends the session of a user who was deactivated or locked meanwhile.
 */
class EnsureTwoFactor
{
    protected const OPEN = ['two-factor.*', 'logout', 'verify', 'media'];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }
        if ($user->is_active === false) { // null only for a model built in memory (tests)
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Your account is not active.']);
        }
        if ($request->session()->get(TwoFactorController::SESSION_KEY) || $request->routeIs(...self::OPEN)) {
            return $next($request);
        }
        if ($user->hasTwoFactor()) {
            return $this->redirect($request, 'two-factor.challenge');
        }
        if ($user->requiresTwoFactor()) {
            return $this->redirect($request, 'two-factor.setup');
        }

        return $next($request);
    }

    protected function redirect(Request $request, string $route)
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Two-step login required.'], 403);
        }

        return redirect()->guest(route($route));
    }
}
