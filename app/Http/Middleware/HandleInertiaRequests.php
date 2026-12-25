<?php

namespace App\Http\Middleware;

use App\Models\AcademicSession;
use App\Models\ResultEntryPermission;
use App\Models\Setting;
use App\Support\Media;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function handle(Request $request, \Closure $next)
    {
        // Result entry status is cached per request only.
        ResultEntryPermission::flush();

        return parent::handle($request, $next);
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? array_merge($user->only(['id', 'name', 'email', 'role', 'school_id']), [
                    'school' => $user->school?->only(['id', 'name', 'code', 'short_name']),
                    'is_kasu' => $user->isKasu(),
                    'is_kasu_admin' => $user->isKasuAdmin(),
                    'is_super' => $user->isSuperAdmin(),
                    'can_manage_curriculum' => $user->canManageCurriculum(),
                    'is_school' => $user->isSchool(),
                    'is_school_admin' => $user->isSchoolAdmin(),
                    'is_school_officer' => $user->isSchoolOfficer(),
                    'letters_enabled' => $user->isKasuAdmin() || ($user->isSchoolAdmin() && (bool) $user->school?->letters_enabled),
                ]) : null,
                // Shown on the school dashboard and score pages while KASU has not enabled result entry.
                'entry_block' => $user && $user->isSchool() && $user->school_id && ($cur = AcademicSession::current())
                    ? ResultEntryPermission::blockMessage((int) $user->school_id, $cur->id) : null,
            ],
            'app' => fn () => [
                'university' => Setting::get('university_name'),
                'institute' => Setting::get('institute_name'),
                'logo' => Media::url(Setting::get('logo_path')),
                'current_session' => AcademicSession::current()?->only(['id', 'name']),
            ],
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'credentials' => $request->session()->get('credentials'),
            ],
        ];
    }
}
