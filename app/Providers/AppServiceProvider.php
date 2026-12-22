<?php

namespace App\Providers;

use App\Listeners\AuthEventSubscriber;
use App\Mail\BackupFailed;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);
        Gate::define('manage-curriculum', fn (User $user) => $user->canManageCurriculum());

        // At least 10 characters with letters and numbers; in production also not found in known data breaches.
        Password::defaults(function () {
            $rule = Password::min(10)->letters()->numbers();

            return $this->app->environment('production') ? $rule->uncompromised() : $rule;
        });

        Event::subscribe(AuthEventSubscriber::class);

        RateLimiter::for('verify', fn (Request $r) => Limit::perMinute(30)->by('verify|'.$r->ip()));
        RateLimiter::for('media', fn (Request $r) => Limit::perMinute(120)->by('media|'.$r->ip()));
        RateLimiter::for('uploads', fn (Request $r) => Limit::perMinute(60)->by('uploads|'.($r->user()?->id ?: $r->ip())));
        // Help videos: the player sends at most one event every 15 seconds, plus play/pause/end.
        RateLimiter::for('help-events', fn (Request $r) => Limit::perMinute(30)->by('help|'.($r->user()?->id ?: $r->ip())));

        // Backup failures: email the super admins.
        foreach ([
            \Spatie\Backup\Events\BackupHasFailed::class => 'daily backup',
            \Spatie\Backup\Events\CleanupHasFailed::class => 'backup clean-up',
        ] as $event => $what) {
            Event::listen($event, function ($e) use ($what) {
                $admins = User::where('role', 'super_admin')->where('is_active', true)->pluck('email')->filter()->all();
                if ($admins) {
                    Mail::to($admins)->send(new BackupFailed($what, $e->exception->getMessage()));
                }
            });
        }
    }
}
