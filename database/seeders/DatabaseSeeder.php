<?php

namespace Database\Seeders;

use App\Models\AcademicSession;
use App\Models\ClassBand;
use App\Models\GradingScale;
use App\Models\SpecialCode;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Base data every installation needs. Run DemoSeeder for sample schools and results. */
    public function run(): void
    {
        SpecialCode::firstOrCreate(['code' => 'ABS'], ['label' => 'Absent', 'counts_as' => 'zero']);
        SpecialCode::firstOrCreate(['code' => 'INC'], ['label' => 'Incomplete', 'counts_as' => 'exclude']);

        if (ClassBand::count() === 0) {
            foreach ([['Distinction', 4.50, 5.00], ['Credit', 3.50, 4.49], ['Merit', 2.40, 3.49], ['Pass', 1.00, 2.39]] as [$l, $a, $b]) {
                ClassBand::create(['label' => $l, 'min_cgpa' => $a, 'max_cgpa' => $b]);
            }
        }

        foreach ([2024, 2025] as $y) {
            $s = AcademicSession::firstOrCreate(['start_year' => $y], [
                'name' => AcademicSession::nameFor($y),
                'status' => $y === 2025 ? 'open' : 'closed',
                'is_current' => $y === 2025,
            ]);
            if ($s->gradingScales()->count() === 0) {
                foreach (GradingScale::DEFAULT_BANDS as [$min, $max, $g, $p]) {
                    GradingScale::create(['academic_session_id' => $s->id, 'min_score' => $min, 'max_score' => $max, 'grade' => $g, 'grade_point' => $p]);
                }
            }
            foreach ([1, 2] as $sem) {
                $s->windows()->firstOrCreate(['semester' => $sem]);
            }
        }

        // The first login must replace this password and set up two-step login.
        User::firstOrCreate(['email' => 'superadmin@kasu.edu.ng'], [
            'name' => 'Super Admin', 'password' => 'password', 'role' => 'super_admin', 'must_change_password' => true,
        ]);
    }
}
