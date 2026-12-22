<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirm password view.
     */
    public function show(): Response
    {
        return Inertia::render('Auth/ConfirmPassword');
    }

    /**
     * Confirm the user's password. The layout's modal sends this as JSON and then repeats the
     * action; the full page (GET pages such as a backup download) goes back to where the user was going.
     */
    public function store(Request $request)
    {
        $request->validate(['password' => 'required|string']);
        $key = 'confirm-password:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['password' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }
        if (! Auth::guard('web')->validate([
            'email' => $request->user()->email,
            'password' => $request->password,
        ])) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }
        RateLimiter::clear($key);

        $request->session()->put('auth.password_confirmed_at', time());

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['confirmed' => true]);
        }

        // A full page load, so the intended page may also be a file download (backups).
        $url = redirect()->intended(route('dashboard', absolute: false))->getTargetUrl();

        return $request->header('X-Inertia') ? Inertia::location($url) : redirect($url);
    }
}
