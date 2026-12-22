<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\School;
use App\Models\User;

class FilterOptions
{
    public static function for(User $user): array
    {
        $schools = School::with('programmes:id,name,code')->orderBy('name')->get(['id', 'name', 'code'])
            ->filter(fn ($s) => $user->canAccessSchool($s->id))->values();

        return [
            'schools' => $schools->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'code' => $s->code, 'programmes' => $s->programmes->map->only(['id', 'name', 'code'])->values()])->values(),
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name', 'status']),
            'current_session_id' => AcademicSession::current()?->id,
            'fixed_school_id' => $user->isSchool() ? $user->school_id : null,
        ];
    }
}
