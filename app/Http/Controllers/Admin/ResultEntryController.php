<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\ResultEntryPermission;
use App\Models\School;
use Illuminate\Http\Request;

/** KASU admins enable or block result entry for one or more schools in a session. */
class ResultEntryController extends Controller
{
    public function update(Request $request)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $data = $request->validate([
            'school_ids' => 'required|array|min:1',
            'school_ids.*' => 'integer|exists:schools,id',
            'session_id' => 'required|exists:academic_sessions,id',
            'enabled' => 'required|boolean',
            'note' => 'nullable|string|max:500',
        ]);
        $session = AcademicSession::findOrFail($data['session_id']);
        $ids = array_values(array_unique(array_map('intval', $data['school_ids'])));
        foreach ($ids as $id) {
            ResultEntryPermission::set($id, $session->id, (bool) $data['enabled'], $data['note'] ?? null, $request->user());
        }
        $names = School::whereIn('id', $ids)->orderBy('name')->pluck('code')->implode(', ');
        $verb = $data['enabled'] ? 'enabled' : 'blocked';

        return back()->with('success', 'Result entry for '.$session->name.' '.$verb.' for '.(count($ids) === 1 ? $names : count($ids).' colleges ('.$names.')').'.');
    }
}
