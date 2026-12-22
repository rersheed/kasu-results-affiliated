<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\DoubleEntry;
use App\Models\Setting;
use App\Services\Grading;
use App\Services\ResultCalculator;
use App\Services\ScoreService;
use App\Services\SemesterPlanner;
use App\Support\Scope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Double entry for KASU scores: two officers enter the same course separately,
 * the system shows only the differences, and a third person settles them.
 */
class DoubleEntryController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->isKasu(), 403);
        $scope = Scope::fromRequest($request, false);
        $user = $request->user();
        $props = [
            'scope' => $scope?->params(), 'filterOptions' => FilterOptions::for($user),
            'mode' => ScoreService::mode(), 'caMax' => (float) Setting::get('ca_max'), 'examMax' => (float) Setting::get('exam_max'),
            'codes' => collect(Grading::codes())->map(fn ($v, $k) => ['code' => $k] + $v)->values(),
        ];
        if ($scope) {
            $props['courses'] = $scope->courses()->map(fn ($c) => $c->only(['id', 'code', 'title', 'credit_units']))->values();
            $props['blockReason'] = SemesterPlanner::editBlockReason($user, $scope->batch());
            $props['batch'] = $scope->batch()->only(['id', 'status']);
            if ($cid = $request->integer('course_id')) {
                $regs = $scope->registrationsQuery()->where('course_id', $cid)->with(['student', 'score', 'doubleEntries.user:id,name'])->get()
                    ->sortBy(fn ($r) => [$r->student->surname, $r->student->other_names])->values();
                $props['course'] = Course::find($cid)?->only(['id', 'code', 'title', 'credit_units']);
                $props['rows'] = $regs->map(function ($r) {
                    $e = $r->doubleEntries->keyBy('round');
                    $fmt = fn ($x) => $x ? ['ca' => $x->ca, 'exam' => $x->exam, 'total' => $x->total, 'code' => $x->special_code, 'by' => $x->user->name, 'by_id' => $x->entered_by] : null;
                    $r1 = $fmt($e[1] ?? null); $r2 = $fmt($e[2] ?? null);
                    $match = $r1 && $r2 && $r1['total'] == $r2['total'] && $r1['code'] === $r2['code'] && $r1['ca'] == $r2['ca'] && $r1['exam'] == $r2['exam'];

                    return [
                        'registration_id' => $r->id, 'reg_no' => $r->student->reg_no, 'name' => $r->student->full_name,
                        'round1' => $r1, 'round2' => $r2, 'match' => $match,
                        'final' => $r->score ? ['ca' => $r->score->ca, 'exam' => $r->score->exam, 'total' => $r->score->total, 'code' => $r->score->special_code] : null,
                    ];
                });
            }
        }

        return Inertia::render('Scores/DoubleEntry', $props);
    }

    public function save(Request $request)
    {
        abort_unless($request->user()->isKasu(), 403);
        $data = $request->validate(['round' => 'required|in:1,2', 'entries' => 'required|array', 'entries.*.registration_id' => 'required|integer']);
        // validate() keeps only keys that have rules, so read the full rows from the input.
        $data['entries'] = $request->input('entries');
        $user = $request->user();
        $errors = []; $saved = 0;
        foreach ($data['entries'] as $e) {
            $reg = CourseRegistration::with(['student', 'course'])->find($e['registration_id']);
            if (! $reg) {
                continue;
            }
            try {
                ScoreService::assertEditable($user, $reg);
            } catch (ValidationException $ex) {
                $errors[$reg->id] = collect($ex->errors())->flatten()->first();

                continue;
            }
            $other = DoubleEntry::where('course_registration_id', $reg->id)->where('round', $data['round'] == 1 ? 2 : 1)->first();
            if ($other && $other->entered_by === $user->id) {
                $errors[$reg->id] = 'You entered the other round. A different officer must enter this one.';

                continue;
            }
            [$vals, $err] = ScoreService::normalise($e);
            if ($err) {
                $errors[$reg->id] = $err;

                continue;
            }
            if ($vals['total'] === null && $vals['special_code'] === null) {
                DoubleEntry::where('course_registration_id', $reg->id)->where('round', $data['round'])->where('entered_by', $user->id)->delete();

                continue;
            }
            DoubleEntry::updateOrCreate(['course_registration_id' => $reg->id, 'round' => $data['round']], $vals + ['entered_by' => $user->id]);
            $saved++;
        }
        AuditLog::record('double_entry.saved', 'double_entry', null, null, ['round' => $data['round'], 'count' => $saved]);

        return response()->json(['saved' => $saved, 'errors' => $errors]);
    }

    /** Copy every row where both rounds agree into the final scores. */
    public function acceptMatches(Request $request)
    {
        abort_unless($request->user()->isKasu(), 403);
        $scope = Scope::fromRequest($request);
        $cid = $request->validate(['course_id' => 'required|exists:courses,id'])['course_id'];
        $user = $request->user();
        if ($reason = SemesterPlanner::editBlockReason($user, $scope->batch())) {
            return back()->with('error', $reason);
        }
        $n = 0; $students = [];
        DB::transaction(function () use ($scope, $cid, $user, &$n, &$students) {
            foreach ($scope->registrationsQuery()->where('course_id', $cid)->with(['doubleEntries', 'score'])->get() as $r) {
                $e = $r->doubleEntries->keyBy('round');
                if (! isset($e[1], $e[2])) {
                    continue;
                }
                $a = $e[1]->only(['ca', 'exam', 'total', 'special_code']);
                $b = $e[2]->only(['ca', 'exam', 'total', 'special_code']);
                if ($a != $b) {
                    continue;
                }
                ScoreService::save($r, $a, $user, 'double-entry:match');
                $n++;
                $students[] = $r->student_id;
            }
        });
        ResultCalculator::recomputeStudents($students);

        return back()->with('success', $n.' matching scores accepted.');
    }

    /** A third person settles a difference by choosing round 1, round 2 or typing the correct value. */
    public function resolve(Request $request)
    {
        abort_unless($request->user()->isKasu(), 403);
        $data = $request->validate(['registration_id' => 'required|exists:course_registrations,id', 'choice' => 'required|in:1,2,custom', 'reason' => 'nullable|string|max:300']);
        $user = $request->user();
        $reg = CourseRegistration::with(['student', 'course', 'doubleEntries', 'score'])->findOrFail($data['registration_id']);
        ScoreService::assertEditable($user, $reg);
        $entrants = $reg->doubleEntries->pluck('entered_by');
        if ($entrants->contains($user->id)) {
            throw ValidationException::withMessages(['choice' => 'You entered one of the rounds, so a third person must settle this difference.']);
        }
        if ($data['choice'] === 'custom') {
            [$vals, $err] = ScoreService::normalise($request->only(['ca', 'exam', 'total', 'code']));
            if ($err) {
                throw ValidationException::withMessages(['total' => $err]);
            }
        } else {
            $e = $reg->doubleEntries->firstWhere('round', (int) $data['choice']);
            abort_unless($e, 422, 'That round has not been entered.');
            $vals = $e->only(['ca', 'exam', 'total', 'special_code']);
        }
        ScoreService::save($reg, $vals, $user, 'double-entry:resolved');
        AuditLog::record('double_entry.resolved', 'course_registration', $reg->id, $reg->doubleEntries->map->only(['round', 'total', 'special_code', 'entered_by'])->all(), $vals, $data['reason'] ?? 'Choice: '.$data['choice']);
        ResultCalculator::recomputeStudents([$reg->student_id]);

        return back()->with('success', 'Difference settled for '.$reg->student->reg_no.'.');
    }
}
