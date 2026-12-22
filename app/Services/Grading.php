<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\CourseRegistration;
use App\Models\GradingScale;
use Illuminate\Support\Facades\DB;
use App\Models\SpecialCode;

class Grading
{
    protected static array $scales = [];

    protected static ?array $codes = null;

    public static function flush(): void
    {
        static::$scales = [];
        static::$codes = null;
    }

    /** Grading bands for a session, falling back to the latest earlier session, then the default 5-point scale. */
    public static function scaleFor(int $sessionId): array
    {
        if (isset(static::$scales[$sessionId])) {
            return static::$scales[$sessionId];
        }
        $rows = GradingScale::where('academic_session_id', $sessionId)->orderByDesc('min_score')->get();
        if ($rows->isEmpty()) {
            $session = AcademicSession::find($sessionId);
            if ($session) {
                $earlier = AcademicSession::where('start_year', '<', $session->start_year)->orderByDesc('start_year')->pluck('id');
                foreach ($earlier as $id) {
                    $rows = GradingScale::where('academic_session_id', $id)->orderByDesc('min_score')->get();
                    if ($rows->isNotEmpty()) {
                        break;
                    }
                }
            }
        }
        $bands = $rows->isNotEmpty()
            ? $rows->map(fn ($r) => ['min' => (float) $r->min_score, 'max' => (float) $r->max_score, 'grade' => $r->grade, 'point' => (float) $r->grade_point])->all()
            : array_map(fn ($b) => ['min' => $b[0], 'max' => $b[1], 'grade' => $b[2], 'point' => (float) $b[3]], GradingScale::DEFAULT_BANDS);

        return static::$scales[$sessionId] = $bands;
    }

    /** @return array{0:string,1:float}|null [grade, point] */
    public static function grade(float $total, int $sessionId): ?array
    {
        foreach (static::scaleFor($sessionId) as $b) {
            if ($total >= $b['min'] && $total <= $b['max'] + 0.0049) {
                return [$b['grade'], $b['point']];
            }
        }
        // Scores between bands (e.g. 69.995) go to the nearest lower band.
        foreach (static::scaleFor($sessionId) as $b) {
            if ($total >= $b['min']) {
                return [$b['grade'], $b['point']];
            }
        }

        return null;
    }

    public static function codes(): array
    {
        if (static::$codes === null) {
            static::$codes = SpecialCode::all()->keyBy('code')->map(fn ($c) => ['label' => $c->label, 'counts_as' => $c->counts_as])->all();
        }

        return static::$codes;
    }

    /** Rules for the grading bands of a session; both the screen and the Excel import use them. */
    public static function bandRules(): array
    {
        return [
            'bands' => 'required|array|min:2',
            'bands.*.min' => 'required|numeric|min:0|max:100',
            'bands.*.max' => 'required|numeric|min:0|max:100|gte:bands.*.min',
            'bands.*.grade' => 'required|string|max:3',
            'bands.*.point' => 'required|numeric|min:0|max:10',
        ];
    }

    /**
     * Overlap and gap checks: bands must not overlap, and together must reach from 0 to 100.
     * A gap between two bands is allowed (a score in it goes to the lower band, see grade()).
     */
    public static function checkBands(array $bands): ?string
    {
        $bands = collect($bands)->sortByDesc('min')->values();
        if ($bands->count() < 2) {
            return 'A grading scale needs at least two bands.';
        }
        $grades = $bands->pluck('grade')->map(fn ($g) => strtoupper((string) $g));
        if ($grades->duplicates()->isNotEmpty()) {
            return 'Grade '.$grades->duplicates()->first().' appears more than once.';
        }
        for ($i = 0; $i < $bands->count() - 1; $i++) {
            if ($bands[$i + 1]['max'] >= $bands[$i]['min']) {
                return 'Bands overlap: '.$bands[$i + 1]['grade'].' and '.$bands[$i]['grade'].'.';
            }
        }
        if ($bands->last()['min'] > 0 || $bands->first()['max'] < 100) {
            return 'The bands must cover every score from 0 to 100.';
        }

        return null;
    }

    /** Replace a session's scale, re-grade its scores and recalculate the students. Returns the number of students recalculated. */
    public static function saveScale(AcademicSession $session, array $bands): int
    {
        $bands = collect($bands)->sortByDesc('min')->values();
        DB::transaction(function () use ($session, $bands) {
            GradingScale::where('academic_session_id', $session->id)->delete();
            foreach ($bands as $b) {
                GradingScale::create(['academic_session_id' => $session->id, 'min_score' => $b['min'], 'max_score' => $b['max'], 'grade' => strtoupper($b['grade']), 'grade_point' => $b['point']]);
            }
        });
        static::flush();
        $regs = CourseRegistration::where('academic_session_id', $session->id)->whereHas('score')->with('score')->get();
        foreach ($regs as $r) {
            if ($r->score->total !== null && ! $r->score->special_code) {
                [$g, $p] = static::grade($r->score->total, $session->id);
                $r->score->update(['grade' => $g, 'grade_point' => $p]);
            }
        }

        return ResultCalculator::recomputeStudents($regs->pluck('student_id'));
    }
}
