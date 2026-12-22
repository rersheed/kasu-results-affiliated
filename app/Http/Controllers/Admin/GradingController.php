<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\ClassBand;
use App\Models\CourseRegistration;
use App\Models\Score;
use App\Models\SpecialCode;
use App\Services\Grading;
use App\Services\ResultCalculator;
use Illuminate\Http\Request;
use Inertia\Inertia;

class GradingController extends Controller
{
    public function index(Request $request)
    {
        $session = $request->integer('session_id') ? AcademicSession::findOrFail($request->integer('session_id')) : AcademicSession::current();

        return Inertia::render('Admin/Grading/Index', [
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name']),
            'session' => $session,
            'bands' => $session ? Grading::scaleFor($session->id) : [],
            'classBands' => ClassBand::orderByDesc('min_cgpa')->get(),
            'codes' => SpecialCode::orderBy('code')->get(),
        ]);
    }

    public function updateScale(Request $request, AcademicSession $session)
    {
        $data = $request->validate(Grading::bandRules());
        if ($error = Grading::checkBands($data['bands'])) {
            return back()->withErrors(['bands' => $error]);
        }
        $before = Grading::scaleFor($session->id);
        $n = Grading::saveScale($session, $data['bands']);
        AuditLog::record('grading.updated', 'session', $session->id, $before, collect($data['bands'])->sortByDesc('min')->values()->all());

        return back()->with('success', 'Grading scale saved for '.$session->name.'. '.$n.' students recalculated.');
    }

    public function updateClassBands(Request $request)
    {
        $data = $request->validate([
            'bands' => 'array', 'bands.*.label' => 'required|string|max:50',
            'bands.*.min_cgpa' => 'required|numeric|min:0|max:10', 'bands.*.max_cgpa' => 'required|numeric|min:0|max:10',
        ]);
        ClassBand::query()->delete();
        foreach ($data['bands'] ?? [] as $b) {
            ClassBand::create($b);
        }
        AuditLog::record('class_bands.updated', 'class_bands', null, null, $data['bands'] ?? []);

        return back()->with('success', 'Classes of diploma saved.');
    }

    public function updateCodes(Request $request)
    {
        $data = $request->validate([
            'codes' => 'array', 'codes.*.code' => 'required|alpha|max:6', 'codes.*.label' => 'required|string|max:60',
            'codes.*.counts_as' => 'required|in:zero,exclude',
        ]);
        $keep = collect($data['codes'] ?? [])->pluck('code')->map(fn ($c) => strtoupper($c));
        $inUse = Score::whereNotNull('special_code')->whereNotIn('special_code', $keep)->pluck('special_code')->unique();
        if ($inUse->isNotEmpty()) {
            return back()->withErrors(['codes' => 'These codes are used in scores and cannot be removed: '.$inUse->implode(', ')]);
        }
        SpecialCode::whereNotIn('code', $keep)->delete();
        foreach ($data['codes'] ?? [] as $c) {
            SpecialCode::updateOrCreate(['code' => strtoupper($c['code'])], ['label' => $c['label'], 'counts_as' => $c['counts_as']]);
        }
        Grading::flush();
        ResultCalculator::recomputeStudents(CourseRegistration::whereHas('score', fn ($q) => $q->whereNotNull('special_code'))->pluck('student_id'));

        return back()->with('success', 'Special codes saved.');
    }
}
