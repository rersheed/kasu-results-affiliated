<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Programme;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ProgrammeController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/Programmes/Index', [
            'programmes' => Programme::withCount(['curricula', 'schools'])->withCount(['curricula as active_curricula_count' => fn ($q) => $q->where('status', 'active')])->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:200', 'code' => 'required|alpha_num|max:12|unique:programmes,code']);
        $p = Programme::create(['name' => $data['name'], 'code' => strtoupper($data['code']), 'semesters' => 4]);
        AuditLog::record('programme.created', 'programme', $p->id, null, $p->toArray());

        return back()->with('success', 'Programme added.');
    }

    public function update(Request $request, Programme $programme)
    {
        $data = $request->validate(['name' => 'required|string|max:200', 'code' => ['required', 'alpha_num', 'max:12', Rule::unique('programmes', 'code')->ignore($programme->id)]]);
        $programme->update(['name' => $data['name'], 'code' => strtoupper($data['code'])]);

        return back()->with('success', 'Programme updated.');
    }

    public function destroy(Programme $programme)
    {
        if ($programme->courses()->whereHas('registrations')->exists() || \App\Models\Student::where('programme_id', $programme->id)->exists()) {
            return back()->with('error', 'This programme has students and cannot be deleted.');
        }
        $programme->delete();

        return back()->with('success', 'Programme deleted.');
    }
}
