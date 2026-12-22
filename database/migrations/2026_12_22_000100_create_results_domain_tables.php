<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->text('value')->nullable();
            $t->timestamps();
        });

        Schema::create('schools', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('short_name')->nullable();
            $t->string('code')->unique();
            $t->string('address')->nullable();
            $t->string('lga')->nullable();
            $t->string('state')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('head_name')->nullable();
            $t->string('contact_person')->nullable();
            $t->string('logo_path')->nullable();
            $t->boolean('allow_extra_users')->default(true);
            $t->string('status')->default('active'); // active, suspended
            $t->timestamps();
        });

        Schema::create('programmes', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code')->unique();
            $t->unsignedTinyInteger('semesters')->default(4);
            $t->timestamps();
        });

        Schema::create('programme_school', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $t->boolean('active')->default(true);
            $t->unique(['school_id', 'programme_id']);
        });

        Schema::create('academic_sessions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique(); // 2025/2026
            $t->unsignedSmallInteger('start_year')->unique();
            $t->string('status')->default('closed'); // open, closed
            $t->boolean('is_current')->default(false);
            $t->timestamps();
        });

        Schema::create('semester_windows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('semester'); // 1 or 2
            $t->date('opens_on')->nullable();
            $t->date('deadline')->nullable();
            $t->unique(['academic_session_id', 'semester']);
        });

        Schema::create('courses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $t->string('code');
            $t->string('title');
            $t->unsignedTinyInteger('credit_units');
            $t->unsignedTinyInteger('level'); // 1 = Diploma 1, 2 = Diploma 2
            $t->unsignedTinyInteger('semester'); // 1 or 2
            $t->string('type')->default('core'); // core, elective
            // Each session has its own course structure, copied from the previous session and edited for the year.
            $t->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
            $t->index(['programme_id', 'academic_session_id', 'level', 'semester']);
            $t->unique(['programme_id', 'academic_session_id', 'code']);
        });

        Schema::create('elective_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('level');
            $t->unsignedTinyInteger('semester');
            $t->unsignedTinyInteger('min_units')->default(0);
            $t->unsignedTinyInteger('max_units')->nullable();
            $t->unique(['programme_id', 'level', 'semester']);
        });

        Schema::create('grading_scales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $t->decimal('min_score', 5, 2);
            $t->decimal('max_score', 5, 2);
            $t->string('grade', 3);
            $t->decimal('grade_point', 3, 1);
        });

        Schema::create('class_bands', function (Blueprint $t) {
            $t->id();
            $t->string('label');
            $t->decimal('min_cgpa', 4, 2);
            $t->decimal('max_cgpa', 4, 2);
        });

        Schema::create('special_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('label');
            $t->string('counts_as')->default('zero'); // zero (counts as F), exclude (left out until resolved)
        });

        Schema::create('students', function (Blueprint $t) {
            $t->id();
            $t->string('reg_no')->unique();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('programme_id')->constrained();
            $t->foreignId('entry_session_id')->constrained('academic_sessions');
            $t->unsignedTinyInteger('current_level')->default(1);
            $t->string('surname');
            $t->string('other_names');
            $t->string('sex', 1)->nullable();
            $t->date('dob')->nullable();
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->string('state')->nullable();
            $t->string('lga')->nullable();
            $t->string('status')->default('active'); // active, spillover, graduated, withdrawn, deferred
            $t->string('final_class')->nullable();
            $t->decimal('final_cgpa', 4, 2)->nullable();
            $t->timestamps();
            $t->index(['surname', 'other_names', 'dob']);
        });

        Schema::create('enrollments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('academic_session_id')->constrained();
            $t->unsignedTinyInteger('level');
            $t->timestamps();
            $t->unique(['student_id', 'academic_session_id']);
        });

        Schema::create('course_registrations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('course_id')->constrained();
            $t->foreignId('academic_session_id')->constrained();
            $t->unsignedTinyInteger('semester');
            $t->boolean('is_carry_over')->default(false);
            $t->timestamps();
            $t->unique(['student_id', 'course_id', 'academic_session_id'], 'reg_student_course_session');
            $t->index(['academic_session_id', 'semester']);
        });

        Schema::create('scores', function (Blueprint $t) {
            $t->id();
            $t->foreignId('course_registration_id')->unique()->constrained()->cascadeOnDelete();
            $t->decimal('ca', 5, 2)->nullable();
            $t->decimal('exam', 5, 2)->nullable();
            $t->decimal('total', 5, 2)->nullable();
            $t->string('grade', 3)->nullable();
            $t->decimal('grade_point', 3, 1)->nullable();
            $t->string('special_code', 10)->nullable();
            $t->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('double_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('course_registration_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('round'); // 1 or 2
            $t->decimal('ca', 5, 2)->nullable();
            $t->decimal('exam', 5, 2)->nullable();
            $t->decimal('total', 5, 2)->nullable();
            $t->string('special_code', 10)->nullable();
            $t->foreignId('entered_by')->constrained('users');
            $t->timestamps();
            $t->unique(['course_registration_id', 'round']);
        });

        Schema::create('result_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('programme_id')->constrained();
            $t->foreignId('academic_session_id')->constrained();
            $t->unsignedTinyInteger('level');
            $t->unsignedTinyInteger('semester');
            $t->string('status')->default('draft'); // draft, submitted, returned, approved
            $t->text('comment')->nullable();
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['school_id', 'programme_id', 'academic_session_id', 'level', 'semester'], 'batch_unique');
        });

        Schema::create('semester_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('academic_session_id')->constrained();
            $t->unsignedTinyInteger('level');
            $t->unsignedTinyInteger('semester');
            $t->unsignedSmallInteger('tcr')->default(0);
            $t->unsignedSmallInteger('tce')->default(0);
            $t->decimal('twp', 7, 2)->default(0);
            $t->decimal('gpa', 4, 2)->default(0);
            $t->unsignedSmallInteger('ctcr')->default(0);
            $t->unsignedSmallInteger('ctce')->default(0);
            $t->decimal('ctwp', 8, 2)->default(0);
            $t->decimal('cgpa', 4, 2)->default(0);
            $t->string('remark')->nullable();
            $t->json('outstanding')->nullable();
            $t->timestamps();
            $t->unique(['student_id', 'academic_session_id', 'semester'], 'semres_unique');
        });

        Schema::create('signatories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('title');
            $t->string('signature_path')->nullable();
            $t->string('position')->default('left'); // left, center, right
            $t->unsignedTinyInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('score_amendments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('score_id')->constrained()->cascadeOnDelete();
            $t->json('old_values');
            $t->json('new_values');
            $t->text('reason');
            $t->string('status')->default('pending'); // pending, approved, rejected
            $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });

        Schema::create('upload_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('school_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type'); // students, scores_course, scores_semester
            $t->string('original_name')->nullable();
            $t->string('file_path')->nullable();
            $t->unsignedInteger('rows_ok')->default(0);
            $t->unsignedInteger('rows_changed')->default(0);
            $t->unsignedInteger('rows_failed')->default(0);
            $t->json('errors')->nullable();
            $t->json('payload')->nullable();
            $t->json('context')->nullable();
            $t->string('status')->default('preview'); // preview, committed, discarded
            $t->timestamps();
        });

        Schema::create('result_prints', function (Blueprint $t) {
            $t->id();
            $t->string('reference_no')->unique();
            $t->string('qr_token', 64)->unique();
            $t->string('view');
            $t->json('params');
            $t->string('summary')->nullable();
            $t->boolean('is_draft')->default(false);
            $t->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action');
            $t->string('entity');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->text('reason')->nullable();
            $t->timestamps();
            $t->index(['entity', 'entity_id']);
        });

        Schema::create('officer_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('course_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['officer_assignments', 'audit_logs', 'result_prints', 'upload_batches', 'score_amendments', 'signatories', 'semester_results', 'result_batches', 'double_entries', 'scores', 'course_registrations', 'enrollments', 'students', 'special_codes', 'class_bands', 'grading_scales', 'elective_rules', 'courses', 'semester_windows', 'academic_sessions', 'programme_school', 'programmes', 'schools', 'settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
