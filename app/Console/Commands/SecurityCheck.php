<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Backups;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/** Production readiness: prints PASS/FAIL for each check and exits non-zero if any fails. */
class SecurityCheck extends Command
{
    protected $signature = 'app:security-check {--skip-http : Do not request the site to test the document root} {--skip-composer : Do not run composer audit}';

    protected $description = 'Check the production security settings (PASS/FAIL)';

    /** Accounts created by DemoSeeder; they must not exist on a live server. */
    public const DEMO_EMAILS = ['admin@kasu.edu.ng', 'admin2@kasu.edu.ng', 'officer@kasu.edu.ng', 'school@unitycollege.example', 'school@crescent.example'];

    protected array $results = [];

    public function handle(): int
    {
        $url = (string) config('app.url');

        $this->check('APP_DEBUG is off', ! config('app.debug'), 'Set APP_DEBUG=false.');
        $this->check('APP_ENV is production', app()->environment('production'), 'Set APP_ENV=production (now: '.app()->environment().').');
        $this->check('APP_KEY is set', filled(config('app.key')), 'Run php artisan key:generate.');
        $this->check('APP_URL uses HTTPS', str_starts_with(strtolower($url), 'https://'), "APP_URL is $url.");
        $this->check('SESSION_SECURE_COOKIE is on', (bool) config('session.secure'), 'Set SESSION_SECURE_COOKIE=true (needs HTTPS).');

        if ($this->option('skip-http')) {
            $this->line('  SKIP  public/ is the document root');
        } else {
            [$ok, $why] = $this->documentRoot($url);
            $this->check('public/ is the document root (.env and storage not reachable)', $ok, $why);
        }

        $demo = User::whereIn('email', self::DEMO_EMAILS)->pluck('email')->all();
        $this->check('Demo users absent', ! $demo, 'Delete or rename: '.implode(', ', $demo).'.');

        $supers = User::where('role', 'super_admin')->where('is_active', true)->get();
        $no2fa = $supers->reject->hasTwoFactor()->pluck('email')->all();
        $this->check('Super admin has two-step login', $supers->isNotEmpty() && ! $no2fa, $supers->isEmpty() ? 'No active super admin.' : 'Not set up: '.implode(', ', $no2fa).'.');
        $weak = $supers->filter(fn ($u) => Hash::check('password', $u->password))->pluck('email')->all();
        $this->check('Super admin password changed from the default', ! $weak, 'Still "password": '.implode(', ', $weak).'.');

        $newest = Backups::newest();
        $this->check('Last backup under 26 hours old', $newest && $newest['date']->greaterThan(now()->subHours(26)),
            $newest ? 'Newest backup is from '.$newest['date']->diffForHumans().'. Check the cron job (schedule:run).' : 'No backup found in storage/app/backups.');

        if ($this->option('skip-composer')) {
            $this->line('  SKIP  composer audit');
        } else {
            [$ok, $why] = $this->composerAudit();
            $this->check('composer audit is clean', $ok, $why);
        }

        $failed = count(array_filter($this->results, fn ($r) => ! $r));
        $this->newLine();
        $failed ? $this->error("$failed check(s) failed.") : $this->info('All checks passed.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    protected function check(string $label, bool $ok, string $hint = ''): void
    {
        $this->results[$label] = $ok;
        $ok ? $this->line("  <fg=green>PASS</>  $label") : $this->line("  <fg=red>FAIL</>  $label".($hint ? "  <fg=gray>– $hint</>" : ''));
    }

    /**
     * If the web server's document root were the project folder instead of public/, these files
     * would be downloadable. Each must not answer 200 with its real content.
     */
    protected function documentRoot(string $url): array
    {
        $base = rtrim($url, '/');
        $exposed = [];
        try {
            foreach (['/.env' => 'APP_KEY=', '/storage/logs/laravel.log' => '', '/composer.json' => '"require"', '/public/index.php' => ''] as $path => $marker) {
                $res = Http::timeout(8)->withoutRedirecting()->get($base.$path);
                if ($res->status() === 200 && ($marker === '' || str_contains($res->body(), $marker))) {
                    $exposed[] = $path;
                }
            }
        } catch (\Throwable $e) {
            return [false, 'Could not reach '.$base.' ('.class_basename($e).'). Run this check on the server with APP_URL set.'];
        }

        return [! $exposed, 'Reachable from the web: '.implode(', ', $exposed).'. Point the domain at the public/ folder.'];
    }

    protected function composerAudit(): array
    {
        try {
            $result = Process::path(base_path())->timeout(120)->run(['composer', 'audit', '--locked', '--no-interaction', '--format=plain']);
        } catch (\Throwable $e) {
            return [false, 'Could not run composer ('.$e->getMessage().').'];
        }
        if ($result->successful()) {
            return [true, ''];
        }
        $out = trim($result->output()."\n".$result->errorOutput());

        return [false, $out !== '' ? strtok($out, "\n") : 'composer audit failed (exit '.$result->exitCode().').'];
    }
}
