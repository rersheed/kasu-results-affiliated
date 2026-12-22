<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * Laravel's password confirmation (15-minute window, config auth.password_timeout), made to work
 * for actions sent from Inertia forms: instead of redirecting a POST to a page (which would lose the
 * form), it sends the user back with a "confirm_password" error. The form stays open, the layout
 * asks for the password in a modal and then repeats the original request, so the action continues.
 * GET pages (e.g. a backup download) use the normal confirm-password page and come back after it.
 */
class ConfirmPasswordForAction extends RequirePassword
{
    public const ERROR = 'confirm_password';

    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        if (! $this->shouldConfirmPassword($request, $passwordTimeoutSeconds ? (int) $passwordTimeoutSeconds : null)) {
            return $next($request);
        }
        if ($request->header('X-Inertia') && ! $request->isMethod('GET')) {
            return back(303)->withErrors([self::ERROR => 'Please confirm your password to continue.'], $request->header('X-Inertia-Error-Bag') ?: 'default');
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password confirmation required.', 'confirm_password' => true], 423);
        }
        if (! $request->isMethod('GET')) {
            return back(303)->withErrors([self::ERROR => 'Please confirm your password, then repeat the action.']);
        }

        return redirect()->guest(route($redirectToRoute ?: 'password.confirm'));
    }

    protected function shouldConfirmPassword($request, $passwordTimeoutSeconds = null)
    {
        $confirmedAt = time() - $request->session()->get('auth.password_confirmed_at', 0);

        // 15 minutes by default (config auth.password_timeout).
        return $confirmedAt > ($passwordTimeoutSeconds ?? (int) config('auth.password_timeout', 900));
    }
}
