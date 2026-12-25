<?php

namespace Database\Seeders;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\Programme;
use App\Models\ResultBatch;
use App\Models\ResultEntryPermission;
use App\Models\School;
use App\Models\Signatory;
use App\Models\Student;
use App\Models\User;
use App\Services\RegistrationService;
use App\Services\ResultCalculator;
use App\Services\SchoolOfficers;
use App\Services\ScoreService;
use App\Services\SemesterPlanner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/** Sample data for demos and screenshots. Names of schools and people are invented. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('DemoSeeder refused: APP_ENV is production. The demo data (sample colleges, students and users with the password "password") must never be loaded on a live server.');
        }
        $this->call(DatabaseSeeder::class);
        mt_srand(42);

        $admin = User::firstOrCreate(['email' => 'admin@kasu.edu.ng'], ['name' => 'Result Admin', 'password' => 'password', 'role' => 'kasu_admin']);
        User::firstOrCreate(['email' => 'admin2@kasu.edu.ng'], ['name' => 'Second Admin', 'password' => 'password', 'role' => 'kasu_admin']);
        User::firstOrCreate(['email' => 'officer@kasu.edu.ng'], ['name' => 'Result Officer', 'password' => 'password', 'role' => 'kasu_officer']);

        $s1 = AcademicSession::byYear(2024);
        $s2 = AcademicSession::byYear(2025);
        $s1->windows()->update(['deadline' => '2025-08-31']);
        $s2->windows()->where('semester', 1)->update(['opens_on' => '2026-01-05', 'deadline' => '2026-03-31']);
        $s2->windows()->where('semester', 2)->update(['opens_on' => '2026-05-04', 'deadline' => '2026-08-31']);

        Storage::disk('public')->makeDirectory('signatures');
        foreach ([$s1, $s2] as $sess) {
            if ($sess->signatories()->count() === 0) {
                Signatory::create(['academic_session_id' => $sess->id, 'name' => 'Exams Officer Name', 'title' => 'Examinations Officer, Institute of Education', 'position' => 'left', 'sort' => 1, 'signature_path' => $this->signature('sig_exams_'.$sess->start_year, 11)]);
                Signatory::create(['academic_session_id' => $sess->id, 'name' => 'Director Name', 'title' => 'Director, Institute of Education', 'position' => 'right', 'sort' => 2, 'signature_path' => $this->signature('sig_director_'.$sess->start_year, 23)]);
            }
        }

        $dpe = Programme::firstOrCreate(['code' => 'DPE'], ['name' => 'Diploma in Education (Primary Education Studies)']);
        $dis = Programme::firstOrCreate(['code' => 'DIS'], ['name' => 'Diploma in Education (Islamic Studies)']);
        // Curricula. DPE changed its curriculum for the 2025/2026 intake: a copy of the 2024 one with
        // EDU 113 revised and a new elective PES 217. So in 2025/2026, Diploma 2 (2024 intake) and
        // Diploma 1 (2025 intake) of the same school follow different curricula.
        // Skipped when curricula already exist (e.g. created by the migration from older data).
        if (! Curriculum::whereIn('programme_id', [$dpe->id, $dis->id])->exists()) {
            $dpe2024 = $this->curriculum($dpe, 'DPE 2024 Curriculum', 'PES');
            $dis2024 = $this->curriculum($dis, 'DIS 2024 Curriculum', 'ISS');
            $dpe2025 = Curriculum::where(['programme_id' => $dpe->id, 'name' => 'DPE 2025 Curriculum'])->first();
            if (! $dpe2025) {
                $dpe2025 = $dpe2024->load(['courses', 'electiveRules'])->copyAs('DPE 2025 Curriculum');
                $dpe2025->courses()->where('code', 'EDU 113')->update(['title' => 'Child Development and Learning', 'credit_units' => 2]);
                $dpe2025->courses()->create(['programme_id' => $dpe->id, 'code' => 'PES 217', 'title' => 'Early Literacy (new elective)', 'credit_units' => 2, 'level' => 2, 'semester' => 1, 'type' => 'elective']);
                $dpe2025->update(['status' => 'active', 'notes' => 'Revised for the 2025/2026 intake: EDU 113 updated, new elective PES 217.']);
            }
            foreach ([[$dpe, $s1, $dpe2024], [$dpe, $s2, $dpe2025], [$dis, $s1, $dis2024], [$dis, $s2, $dis2024]] as [$p, $s, $cur]) {
                CurriculumIntake::firstOrCreate(['programme_id' => $p->id, 'entry_session_id' => $s->id], ['curriculum_id' => $cur->id]);
            }
        }

        $ucz = School::firstOrCreate(['code' => 'UCZ'], ['name' => 'Unity College of Education, Zaria', 'short_name' => 'Unity College', 'address' => '12 Sokoto Road, Zaria', 'lga' => 'Zaria', 'state' => 'Kaduna', 'email' => 'info@unitycollege.example', 'phone' => '08030000001', 'head_name' => 'Provost Name']);
        $cck = School::firstOrCreate(['code' => 'CCK'], ['name' => 'Crescent College of Education, Kaduna', 'short_name' => 'Crescent College', 'address' => '4 Ahmadu Bello Way, Kaduna', 'lga' => 'Kaduna North', 'state' => 'Kaduna', 'email' => 'info@crescent.example', 'phone' => '08030000002', 'head_name' => 'Provost Name']);
        $ucz->programmes()->syncWithoutDetaching([$dpe->id, $dis->id]);
        $cck->programmes()->syncWithoutDetaching([$dpe->id]);
        User::firstOrCreate(['email' => 'school@unitycollege.example'], ['name' => 'Unity Results Desk', 'password' => 'password', 'role' => 'school_admin', 'school_id' => $ucz->id]);
        User::firstOrCreate(['email' => 'school@crescent.example'], ['name' => 'Crescent Results Desk', 'password' => 'password', 'role' => 'school_admin', 'school_id' => $cck->id]);

        // Result entry is enabled for both schools in both demo sessions.
        foreach ([$ucz, $cck] as $sch) {
            foreach ([$s1, $s2] as $sess) {
                ResultEntryPermission::firstOrCreate(['school_id' => $sch->id, 'academic_session_id' => $sess->id], ['enabled' => true, 'enabled_at' => now(), 'note' => 'Demo data']);
            }
        }

        // A school result officer at Crescent College, assigned two Diploma 1 first-semester courses
        // of the class that entered in 2025/2026 (the DPE 2025 curriculum).
        $officer = User::firstOrCreate(['email' => 'officer@crescent.example'], ['name' => 'Crescent Result Officer', 'password' => 'password', 'role' => 'school_officer', 'school_id' => $cck->id]);
        if (! $officer->officerCourses()->exists() && ($cur = Curriculum::forIntake($dpe->id, $s2->id))) {
            $codes = $cur->courses()->where('level', 1)->where('semester', 1)->where('type', 'core')->orderBy('code')->limit(2)->pluck('code')->all();
            SchoolOfficers::syncCourses($officer, $s2->id, [$dpe->id => $codes], null);
        }

        if (Student::count() > 0) {
            return;
        }

        $names = [['Abdullahi', 'Aisha Musa'], ['Bello', 'Ibrahim Sani'], ['Danjuma', 'Grace Ladi'], ['Garba', 'Usman Ali'], ['Haruna', 'Zainab Idris'], ['Ibrahim', 'Maryam Yusuf'], ['John', 'Peter Audu'], ['Kabir', 'Fatima Bala'], ['Lawal', 'Sadiq Umar'], ['Mohammed', 'Hauwa Adamu'], ['Nuhu', 'Esther Kande'], ['Suleiman', 'Ahmad Tijjani'], ['Tanko', 'Rukayya Shehu'], ['Usman', 'Halima Jibril']];
        $more = [['Yakubu', 'Daniel Bature'], ['Zakari', 'Amina Lawan'], ['Adamu', 'Bilkisu Garba'], ['Bulus', 'Joseph Maigari'], ['Chindo', 'Hadiza Salisu'], ['Dauda', 'Nafisa Kabir'], ['Emmanuel', 'Ruth Yohanna'], ['Falalu', 'Musa Abubakar']];

        // Unity College: a class that entered in 2024/2025, now in Diploma 2.
        $cohort = [];
        foreach ($names as $i => [$sn, $on]) {
            $cohort[] = RegistrationService::createStudent([
                'programme_id' => $dpe->id, 'surname' => $sn, 'other_names' => $on, 'sex' => $i % 2 ? 'M' : 'F',
                'dob' => sprintf('200%d-%02d-%02d', 3 + $i % 4, 1 + $i % 12, 3 + $i), 'phone' => '0803'.str_pad((string) (1000000 + $i), 7, '0', STR_PAD_LEFT),
                'state' => 'Kaduna', 'lga' => 'Zaria',
            ], $ucz, $s1);
        }
        // Crescent College: a new class in 2025/2026.
        $newClass = [];
        foreach ($more as $i => [$sn, $on]) {
            $newClass[] = RegistrationService::createStudent([
                'programme_id' => $dpe->id, 'surname' => $sn, 'other_names' => $on, 'sex' => $i % 2 ? 'F' : 'M',
                'dob' => sprintf('200%d-%02d-%02d', 4 + $i % 3, 1 + $i % 12, 5 + $i), 'state' => 'Kaduna', 'lga' => 'Kaduna North',
            ], $cck, $s2);
        }

        // Electives: everyone takes the elective of each semester of their own curriculum.
        foreach (array_merge($cohort, $newClass) as $st) {
            foreach (Course::where('curriculum_id', $st->curriculum_id)->where('type', 'elective')->where('code', '!=', 'PES 217')->get() as $c) {
                $sess = $c->level == 1 ? $st->entrySession : $st->entrySession->next();
                if ($sess && $sess->start_year <= 2025) {
                    CourseRegistration::firstOrCreate(['student_id' => $st->id, 'course_id' => $c->id, 'academic_session_id' => $sess->id], ['semester' => $c->semester]);
                }
            }
        }

        $school = User::where('email', 'school@unitycollege.example')->first();
        auth()->login($school);
        $this->scoreSemester($cohort, $s1, 1, $school, [2 => 'EDU 113', 9 => 'PES 111']);
        $this->batch($ucz, $dpe, $s1, 1, 1, 'approved', $admin);
        $this->scoreSemester($cohort, $s1, 2, $school, [5 => 'GSE 102']);
        $this->batch($ucz, $dpe, $s1, 1, 2, 'approved', $admin);

        foreach ($cohort as $st) {
            RegistrationService::addCarryOvers($st, $s2);
        }
        $this->scoreSemester($cohort, $s2, 1, $school, []);
        $this->batch($ucz, $dpe, $s2, 2, 1, 'approved', $admin);
        auth()->login($admin);
        $this->scoreSemester($cohort, $s2, 2, $admin, [12 => 'EDU 212']);
        $this->batch($ucz, $dpe, $s2, 2, 2, 'approved', $admin);

        $cckUser = User::where('email', 'school@crescent.example')->first();
        auth()->login($cckUser);
        $this->scoreSemester($newClass, $s2, 1, $cckUser, [3 => 'GSE 101']);
        $this->batch($cck, $dpe, $s2, 1, 1, 'submitted', $cckUser);
        $this->batch($cck, $dpe, $s2, 1, 2, 'draft', null);
        auth()->logout();

        ResultCalculator::recomputeStudents(Student::pluck('id'));
        foreach ($cohort as $st) {
            ResultCalculator::evaluateGraduation($st->fresh());
        }
    }

    /** A four-semester curriculum: four cores per semester and one elective in the first three. */
    protected function curriculum(Programme $p, string $name, string $prefix): Curriculum
    {
        if ($existing = Curriculum::where(['programme_id' => $p->id, 'name' => $name])->first()) {
            return $existing;
        }
        $cur = Curriculum::create(['programme_id' => $p->id, 'name' => $name, 'status' => 'active']);
        $list = [
            [1, 1, [['EDU 111', 'Introduction to Education', 2], ['EDU 113', 'Child Development', 3], ['GSE 101', 'Use of English I', 2], [$prefix.' 111', 'Foundations of '.($prefix === 'PES' ? 'Primary Education' : 'Islamic Studies'), 3]], [$prefix.' 115', 'Elective Studies I', 2]],
            [1, 2, [['EDU 112', 'Educational Psychology', 2], ['EDU 114', 'Curriculum Studies', 3], ['GSE 102', 'Use of English II', 2], [$prefix.' 112', 'Teaching Methods I', 3]], [$prefix.' 116', 'Elective Studies II', 2]],
            [2, 1, [['EDU 211', 'Educational Measurement', 3], ['EDU 213', 'Guidance and Counselling', 2], ['GSE 201', 'Nigerian Peoples and Culture', 2], [$prefix.' 211', 'Teaching Methods II', 3]], [$prefix.' 215', 'Elective Studies III', 2]],
            [2, 2, [['EDU 212', 'Research Methods', 3], ['EDU 214', 'Teaching Practice', 4], [$prefix.' 212', 'Classroom Management', 3], [$prefix.' 214', 'Project', 2]], null],
        ];
        foreach ($list as [$level, $sem, $cores, $elective]) {
            foreach ($cores as [$code, $title, $cu]) {
                $cur->courses()->create(['programme_id' => $p->id, 'code' => $code, 'title' => $title, 'credit_units' => $cu, 'level' => $level, 'semester' => $sem, 'type' => 'core']);
            }
            if ($elective) {
                $cur->courses()->create(['programme_id' => $p->id, 'code' => $elective[0], 'title' => $elective[1], 'credit_units' => $elective[2], 'level' => $level, 'semester' => $sem, 'type' => 'elective']);
                $cur->electiveRules()->firstOrCreate(['level' => $level, 'semester' => $sem], ['min_units' => 2, 'max_units' => 4]);
            }
        }

        return $cur;
    }

    /** Fill scores for a semester. $fails maps a student index to a course code they fail. */
    protected function scoreSemester(array $students, AcademicSession $sess, int $semester, User $user, array $fails): void
    {
        foreach ($students as $i => $st) {
            $regs = CourseRegistration::with(['course', 'score'])->where('student_id', $st->id)
                ->where('academic_session_id', $sess->id)->where('semester', $semester)->get();
            foreach ($regs as $r) {
                if (($fails[$i] ?? null) === $r->course->code) {
                    $vals = ['ca' => 12, 'exam' => 19, 'total' => 31, 'special_code' => null];
                } elseif ($r->is_carry_over) {
                    $vals = ['ca' => 22, 'exam' => 30, 'total' => 52, 'special_code' => null];
                } else {
                    $ca = mt_rand(18, 38);
                    $exam = mt_rand(24, 58);
                    $vals = ['ca' => $ca, 'exam' => $exam, 'total' => $ca + $exam, 'special_code' => null];
                }
                ScoreService::save($r, $vals, $user, 'seed');
            }
        }
    }

    protected function batch(School $school, Programme $p, AcademicSession $sess, int $level, int $sem, string $status, ?User $by): ResultBatch
    {
        $b = SemesterPlanner::batch($school->id, $p->id, $sess->id, $level, $sem);
        $b->update([
            'status' => $status,
            'submitted_at' => in_array($status, ['submitted', 'approved']) ? now() : null,
            'submitted_by' => in_array($status, ['submitted', 'approved']) ? $by?->id : null,
            'approved_at' => $status === 'approved' ? now() : null,
            'approved_by' => $status === 'approved' ? $by?->id : null,
        ]);

        return $b;
    }

    /** Draw a simple pen-stroke signature image for the demo signatories. */
    protected function signature(string $name, int $seed): string
    {
        $w = 260; $h = 80;
        $img = imagecreatetruecolor($w, $h);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));
        $ink = imagecolorallocate($img, 20, 40, 120);
        imagesetthickness($img, 3);
        mt_srand($seed);
        $px = 15; $py = 50;
        for ($x = 15; $x < 240; $x += 6) {
            $y = (int) (45 + 18 * sin($x / (9 + $seed % 5)) + mt_rand(-6, 6));
            imageline($img, $px, $py, $x, $y, $ink);
            $px = $x; $py = $y;
        }
        imageline($img, 30, 66, 220, 60, $ink);
        $path = "signatures/$name.png";
        ob_start();
        imagepng($img);
        Storage::disk('public')->put($path, ob_get_clean());
        imagedestroy($img);
        mt_srand(42 + $seed);

        return $path;
    }
}
