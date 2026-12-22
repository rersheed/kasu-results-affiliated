<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Two-step login: setup (QR + confirm), the code challenge after password login, and recovery codes. */
class TwoFactorController extends Controller
{
    public const SESSION_KEY = 'two_factor_verified';

    /** 5 code attempts per minute per user. */
    protected function throttle(Request $request): void
    {
        $key = '2fa:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }
        RateLimiter::hit($key, 60);
    }

    public function setup(Request $request)
    {
        $user = $request->user();
        if ($user->hasTwoFactor()) {
            return redirect()->route('profile.edit')->with('success', 'Two-step login is already on.');
        }
        // The secret stays in the session until the user proves the app works by entering a code.
        $secret = $request->session()->get('two_factor_setup_secret') ?: TwoFactor::newSecret();
        $request->session()->put('two_factor_setup_secret', $secret);

        return Inertia::render('Auth/TwoFactorSetup', [
            'qr' => TwoFactor::qrDataUri(TwoFactor::otpauthUrl($user, $secret)),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'required' => $user->requiresTwoFactor(),
        ]);
    }

    public function confirm(Request $request)
    {
        $request->validate(['code' => 'required|string']);
        $this->throttle($request);
        $user = $request->user();
        $secret = $request->session()->get('two_factor_setup_secret');
        if (! $secret || ! TwoFactor::verifyFor($secret, $request->string('code'))) {
            throw ValidationException::withMessages(['code' => 'That code is not right. Check the time on your phone and try the newest code.']);
        }
        $codes = TwoFactor::enable($user, $secret);
        $request->session()->forget('two_factor_setup_secret');
        $request->session()->put(self::SESSION_KEY, true);
        RateLimiter::clear('2fa:'.$user->id);
        AuditLog::record('user.2fa_enabled', 'user', $user->id);

        return redirect()->route('two-factor.recovery')->with('recovery_codes', $codes);
    }

    /** Shows the recovery codes once, right after they are made. */
    public function recovery(Request $request)
    {
        $codes = $request->session()->get('recovery_codes');
        if (! $codes) {
            return redirect()->route('profile.edit');
        }

        return Inertia::render('Auth/TwoFactorRecoveryCodes', ['codes' => $codes]);
    }

    public function challenge(Request $request)
    {
        if (! $request->user()->hasTwoFactor() || $request->session()->get(self::SESSION_KEY)) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        return Inertia::render('Auth/TwoFactorChallenge');
    }

    public function verify(Request $request)
    {
        $request->validate(['code' => 'nullable|string|required_without:recovery_code', 'recovery_code' => 'nullable|string']);
        $this->throttle($request);
        $user = $request->user();
        if ($request->filled('recovery_code')) {
            if (! TwoFactor::useRecoveryCode($user, $request->string('recovery_code'))) {
                AuditLog::record('user.2fa_failed', 'user', $user->id, null, ['ip' => $request->ip(), 'type' => 'recovery']);
                throw ValidationException::withMessages(['recovery_code' => 'That recovery code is not valid or was already used.']);
            }
            AuditLog::record('user.2fa_recovery_used', 'user', $user->id, null, ['ip' => $request->ip(), 'left' => count($user->two_factor_recovery_codes ?? [])]);
        } elseif (! TwoFactor::verify($user, $request->string('code'))) {
            AuditLog::record('user.2fa_failed', 'user', $user->id, null, ['ip' => $request->ip(), 'type' => 'code']);
            throw ValidationException::withMessages(['code' => 'That code is not right.']);
        }
        RateLimiter::clear('2fa:'.$user->id);
        $request->session()->put(self::SESSION_KEY, true);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /** New recovery codes (password confirmed); the old ones stop working. */
    public function regenerate(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactor(), 422);
        $codes = TwoFactor::newRecoveryCodes($user);
        AuditLog::record('user.2fa_recovery_regenerated', 'user', $user->id);

        return redirect()->route('two-factor.recovery')->with('recovery_codes', $codes);
    }

    /** Turn off two-step login (password confirmed); not allowed where it is required. */
    public function disable(Request $request)
    {
        $user = $request->user();
        if ($user->requiresTwoFactor()) {
            return back()->with('error', 'Two-step login is required for your role and cannot be turned off.');
        }
        TwoFactor::disable($user);
        AuditLog::record('user.2fa_disabled', 'user', $user->id);

        return back()->with('success', 'Two-step login is off.');
    }

    /** Super admin: reset another user's two-step login (lost phone). They set it up again at next login. */
    public function reset(Request $request, User $user)
    {
        abort_if($user->id === $request->user()->id, 422, 'Use your own account page to change your two-step login.');
        TwoFactor::disable($user);
        $user->deleteSessions();
        AuditLog::record('user.2fa_reset', 'user', $user->id, null, ['by' => $request->user()->email]);

        return back()->with('success', 'Two-step login reset for '.$user->name.'. '.($user->requiresTwoFactor() ? 'They must set it up again at their next login.' : ''));
    }
}
