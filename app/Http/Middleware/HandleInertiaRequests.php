<?php

namespace App\Http\Middleware;

use App\Models\AcademicSession;
use App\Models\Setting;
use App\Support\Media;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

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
                ]) : null,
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
