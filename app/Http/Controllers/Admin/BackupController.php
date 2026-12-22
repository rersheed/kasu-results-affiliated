<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Backups;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Super admin: list the daily backups and download one (password confirmation required). */
class BackupController extends Controller
{
    public function index(Request $request)
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        return Inertia::render('Admin/Backups/Index', [
            'backups' => collect(Backups::all())->map(fn ($b) => [
                'path' => $b['path'],
                'name' => $b['name'],
                'size' => $b['size'],
                'date' => $b['date']->toDayDateTimeString(),
                'age' => $b['date']->diffForHumans(),
            ]),
            'passwordConfirmed' => time() - $confirmedAt < (int) config('auth.password_timeout', 900),
            'schedule' => 'Every day at 01:30. Keeps 14 daily and 8 weekly backups.',
        ]);
    }

    public function download(Request $request)
    {
        $backup = Backups::find($request->string('file')->toString());
        abort_unless($backup, 404);
        AuditLog::record('backup.downloaded', 'backup', null, null, ['file' => $backup['path'], 'ip' => $request->ip()]);

        return Backups::disk()->download($backup['path'], $backup['name'], [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
