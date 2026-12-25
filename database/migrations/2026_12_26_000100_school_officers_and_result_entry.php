<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. School result officers: staff a school admin adds to enter scores for chosen courses.
 *    An assignment is a course (by code) in a programme, for one session, so it can change each year
 *    and stays valid when the programme's curriculum changes.
 * 2. Result entry control: KASU enables or blocks score entry per school per session.
 *    Every school is enabled for the sessions that exist now, so current data keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_officer_courses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $t->string('course_code', 20);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'academic_session_id', 'programme_id', 'course_code'], 'officer_course_unique');
            $t->index(['school_id', 'academic_session_id']);
        });

        Schema::create('result_entry_permissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->foreignId('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('enabled_at')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamps();
            $t->unique(['school_id', 'academic_session_id']);
        });

        $now = now();
        $rows = [];
        foreach (DB::table('schools')->pluck('id') as $schoolId) {
            foreach (DB::table('academic_sessions')->pluck('id') as $sessionId) {
                $rows[] = [
                    'school_id' => $schoolId, 'academic_session_id' => $sessionId, 'enabled' => true,
                    'enabled_at' => $now, 'note' => 'Enabled when result entry control was introduced.',
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('result_entry_permissions')->insert($chunk);
        }

        // Two Help page questions about these features.
        if (Schema::hasTable('help_faqs')) {
            $faqs = [
                ['How do I add a result officer?', "College admins: open My college › Result officers and press \"Add officer\". Enter the officer's name and email and tick the courses they may enter scores for in the session. The officer can sign in at once with the temporary password shown on screen (it is also emailed) and must choose a new password at first sign-in. Officers enter scores only for their assigned courses; they cannot submit results, register students or change course registration. Use \"Copy last session's assignments\" at the start of a new session, or the Excel template to add many officers at once."],
                ['Why can\'t my college enter results?', "KASU enables result entry for each college in each session, once the college has completed its requirements. Until then a notice at the top of the dashboard and score pages says result entry is not yet enabled, with KASU's reason if one was given. You can still sign in, view students and results, register students and do course registration. Contact the Institute of Education; when KASU enables your college you continue from where you stopped. Nothing is deleted."],
            ];
            $order = (int) DB::table('help_faqs')->max('sort_order');
            foreach ($faqs as [$q, $a]) {
                if (! DB::table('help_faqs')->where('question', $q)->exists()) {
                    DB::table('help_faqs')->insert(['question' => $q, 'answer' => $a, 'audience' => 'all', 'sort_order' => ++$order, 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('help_faqs')) {
            DB::table('help_faqs')->whereIn('question', ['How do I add a result officer?', 'Why can\'t my college enter results?', 'Why can\'t my school enter results?'])->delete();
        }
        Schema::dropIfExists('result_entry_permissions');
        Schema::dropIfExists('school_officer_courses');
    }
};
