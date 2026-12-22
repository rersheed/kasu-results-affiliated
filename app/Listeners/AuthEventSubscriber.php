<?php

namespace App\Listeners;

use App\Mail\AccountLocked;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Login events in the audit log (email tried, IP and browser; never the password), and the
 * account lock: 10 failed logins within 60 minutes lock the account for 30 minutes, and the
 * super admins get one email per lock.
 */
class AuthEventSubscriber
{
    public const MAX_FAILURES = 10;

    public const WINDOW_MINUTES = 60;

    public const LOCK_MINUTES = 30;

    protected function client(): array
    {
        $request = request();

        return [
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
        ];
    }

    public function onLogin(Login $event): void
    {
        $user = $event->user;
        AuditLog::create([
            'user_id' => $user->getAuthIdentifier(),
            'action' => 'auth.login',
            'entity' => 'user',
            'entity_id' => $user->getAuthIdentifier(),
            'after' => ['email' => $user->email] + $this->client(),
        ]);
    }

    public function onFailed(Failed $event): void
    {
        $email = Str::limit((string) ($event->credentials['email'] ?? ''), 191, '');
        // The user is looked up by email, so failures on inactive accounts count too.
        $user = $event->user ?: User::where('email', $email)->first();

        AuditLog::create([
            'user_id' => null,
            'action' => 'auth.failed',
            'entity' => 'user',
            'entity_id' => $user?->id,
            'after' => ['email' => $email] + $this->client(),
        ]);

        if ($user && ! $user->isLocked()) {
            $this->lockIfNeeded($user);
        }
    }

    public function onLockout(Lockout $event): void
    {
        $email = Str::limit((string) $event->request->input('email', ''), 191, '');
        AuditLog::create([
            'user_id' => null,
            'action' => 'auth.lockout',
            'entity' => 'user',
            'entity_id' => User::where('email', $email)->value('id'),
            'after' => ['email' => $email] + $this->client(),
        ]);
    }

    protected function lockIfNeeded(User $user): void
    {
        // Only failures since the last lock ended count, so an expired lock is not renewed at once.
        $since = now()->subMinutes(self::WINDOW_MINUTES);
        if ($user->locked_until && $user->locked_until->greaterThan($since)) {
            $since = $user->locked_until;
        }
        $failures = AuditLog::where('action', 'auth.failed')->where('entity', 'user')
            ->where('entity_id', $user->id)->where('created_at', '>=', $since)->count();
        if ($failures < self::MAX_FAILURES) {
            return;
        }

        $user->forceFill(['locked_until' => now()->addMinutes(self::LOCK_MINUTES)])->save();
        AuditLog::create([
            'user_id' => null,
            'action' => 'auth.account_locked',
            'entity' => 'user',
            'entity_id' => $user->id,
            'after' => ['email' => $user->email, 'failures' => $failures, 'locked_until' => $user->locked_until->toDateTimeString()] + $this->client(),
        ]);

        $admins = User::where('role', 'super_admin')->where('is_active', true)->pluck('email')->filter()->all();
        if ($admins) {
            try {
                Mail::to($admins)->send(new AccountLocked($user, $failures, $this->client()['ip']));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'onLogin',
            Failed::class => 'onFailed',
            Lockout::class => 'onLockout',
        ];
    }
}
