<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Services\LetterService;
use Illuminate\Http\Request;

/** KASU admins decide which colleges may generate admission and To Whom It May Concern letters. */
class LetterSwitchController extends Controller
{
    public function update(Request $request)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $data = $request->validate([
            'school_ids' => 'required|array|min:1',
            'school_ids.*' => 'integer|exists:schools,id',
            'enabled' => 'required|boolean',
        ]);
        $schools = School::whereIn('id', array_unique(array_map('intval', $data['school_ids'])))->orderBy('name')->get();
        foreach ($schools as $school) {
            LetterService::setEnabled($school, (bool) $data['enabled']);
        }
        $verb = $data['enabled'] ? 'enabled' : 'disabled';

        return back()->with('success', 'Letters '.$verb.' for '.($schools->count() === 1 ? $schools->first()->code : $schools->count().' colleges ('.$schools->pluck('code')->implode(', ').')').'.');
    }
}
