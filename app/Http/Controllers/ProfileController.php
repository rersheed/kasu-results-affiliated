<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\AuditLog;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => session('status'),
            'twoFactor' => [
                'enabled' => $user->hasTwoFactor(),
                'required' => $user->requiresTwoFactor(),
                'confirmed_at' => $user->two_factor_confirmed_at?->toDayDateTimeString(),
                'recovery_left' => $user->hasTwoFactor() ? count($user->two_factor_recovery_codes ?? []) : 0,
            ],
            'sessions' => $this->sessions($request),
        ]);
    }

    /** The user's active sessions (database session driver): browser, IP and last activity. */
    protected function sessions(Request $request): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }
        $lifetime = now()->subMinutes((int) config('session.lifetime'))->getTimestamp();

        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $request->user()->id)->where('last_activity', '>=', $lifetime)
            ->orderByDesc('last_activity')->get()
            ->map(fn ($s) => [
                'id' => substr(hash('sha256', $s->id), 0, 12),
                'device' => self::device((string) $s->user_agent),
                'ip' => $s->ip_address,
                'last_active' => Carbon::createFromTimestamp($s->last_activity)->diffForHumans(),
                'current' => $s->id === $request->session()->getId(),
            ])->all();
    }

    /** "Chrome on Windows" from a user agent, without a parsing library. */
    public static function device(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            $ua === '' => 'Unknown browser',
            default => 'Other browser',
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? "$browser on $os" : $browser;
    }

    /** "Log out other devices": needs the current password; ends every other session of this user. */
    public function logoutOtherDevices(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        Auth::logoutOtherDevices($request->input('password'));
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        $count = $user->deleteSessions($request->session()->getId());
        AuditLog::record('user.logout_other_devices', 'user', $user->id, null, ['sessions' => $count, 'ip' => $request->ip()]);

        return back()->with('success', $count ? "Logged out of $count other ".($count === 1 ? 'device' : 'devices').'.' : 'No other devices were signed in.');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
