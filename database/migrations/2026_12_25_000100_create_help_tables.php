<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Help page: demo videos (YouTube), FAQ and per-user viewing records.
 * The first videos and questions are added here, so existing installations get them on migrate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_videos', function (Blueprint $t) {
            $t->id();
            $t->string('title', 150);
            $t->text('description')->nullable();
            $t->string('audience', 10)->default('all'); // kasu, school, all
            $t->string('youtube_id', 20)->nullable();    // the video id from any YouTube link form
            $t->string('duration', 30)->nullable();      // shown as typed, e.g. "12 min"
            $t->unsignedInteger('sort_order')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('help_faqs', function (Blueprint $t) {
            $t->id();
            $t->string('question', 255);
            $t->text('answer');
            $t->string('audience', 10)->default('all');
            $t->unsignedInteger('sort_order')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('help_video_views', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('help_video_id')->constrained()->cascadeOnDelete();
            $t->timestamp('first_opened_at')->nullable();
            $t->timestamp('last_opened_at')->nullable();
            $t->unsignedInteger('plays')->default(0);
            $t->unsignedInteger('furthest_second')->default(0);
            $t->unsignedInteger('duration_seconds')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'help_video_id']);
        });

        $now = now();
        DB::table('help_videos')->insert([
            ['title' => 'KASU admin guide', 'description' => 'Setting up colleges, programmes, curricula and sessions; approving results; amendments and printing.', 'audience' => 'kasu', 'youtube_id' => null, 'duration' => null, 'sort_order' => 1, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['title' => 'College admin guide', 'description' => 'Registering students, course registration, entering and uploading scores, and submitting a semester.', 'audience' => 'school', 'youtube_id' => null, 'duration' => null, 'sort_order' => 2, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $faqs = [
            ['How do I upload scores from Excel?', "Go to Score entry › Excel upload and choose the class (college, programme, session, level, semester). Download the template for one course or for the whole semester, fill in the scores (CA and exam, or the total), save the file and upload it. You will see every new and changed score before anything is saved; press Save to keep them.", 'all'],
            ['Why can\'t I edit a submitted semester?', "Once a college submits a semester to KASU, its scores are locked so KASU reviews a fixed set of results. If something must change, ask KASU to return the semester to you. After KASU approves it, a change needs an amendment request, which KASU decides.", 'all'],
            ['How do I register returning students?', "Open Students, choose the new session and press \"Register returning\". Last session's Diploma 1 students move to Diploma 2, and students with carry-overs return to clear them. Their core courses and carry-overs are added automatically; electives are chosen under Course registration.", 'all'],
            ['What does the remark column mean?', "\"Pass\" means nothing is outstanding. Otherwise the remark lists the course codes the student still owes (carry-overs), and notes such as \"Probation\", a special code (e.g. ABS: EDU 111), \"No score\" for courses without a score yet, or \"Awaiting results\" when the semester has no scores.", 'all'],
            ['Who enters Diploma 2 Second Semester results?', "KASU does. Colleges enter the first three semesters of every class (Diploma 1 First and Second Semester, Diploma 2 First Semester); Diploma 2 Second Semester results are entered by KASU.", 'all'],
            ['I lost my phone with the 2FA app', "On the \"Enter the 6-digit code\" page, use one of the recovery codes you saved when you set up two-step login; each code works once. If you have none left, ask the super admin to reset your two-step login, then set it up again on your new phone.", 'all'],
        ];
        foreach ($faqs as $i => [$q, $a, $aud]) {
            DB::table('help_faqs')->insert(['question' => $q, 'answer' => $a, 'audience' => $aud, 'sort_order' => $i + 1, 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('help_video_views');
        Schema::dropIfExists('help_faqs');
        Schema::dropIfExists('help_videos');
    }
};
