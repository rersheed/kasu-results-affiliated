<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Matric numbers: KASU/DE/{programme}/{college}/{yy}/{serial}, one counter per programme +
 *    college + entry session (matric_sequences), never reused. Existing students keep their
 *    registration number until "Generate missing matric numbers" gives them one.
 * 2. Letters (admission, To Whom It May Concern): a per-college switch, a per-student
 *    "certificate issued" flag, and a record of every letter (reference, QR token, revoked).
 * 3. User-facing wording: "schools" are "affiliated colleges" (Help page videos and FAQs).
 */
return new class extends Migration
{
    public const FAQS = [
        ['How are matric numbers given?', "Every student gets a matric number automatically when added, one at a time or by Excel upload, for example KASU/DE/DPE/CCK/25/1001: the programme code, the college code, the entry session (2025/2026 gives 25) and a serial that starts at 1001 for each programme, college and entry session. Numbers are never reused. Leave the \"Matric number\" column of the student template blank; fill it only for a student who already has a number. Colleges cannot change a matric number: ask KASU, who can correct one with a reason."],
        ['How do I generate an admission or To Whom It May Concern letter?', "Open Students › Letters, or the student's page. KASU first enables letters for your college. The admission letter is available for any registered student. The To Whom It May Concern letter is available once all four semesters of the student are approved and no amendment is pending, and only until KASU marks the certificate as issued. Letters are PDF only; each has a reference number and a QR code that anyone can scan to check it is genuine. Downloading the same letter again gives the same reference. To get letters for a whole class in one PDF, choose the letter, programme and entry session at the top of the Letters page."],
    ];

    public function up(): void
    {
        Schema::table('students', function (Blueprint $t) {
            $t->string('matric_no', 60)->nullable()->unique()->after('reg_no');
            $t->timestamp('certificate_issued_at')->nullable();
            $t->foreignId('certificate_issued_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('matric_sequences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('last_serial')->default(1000);
            $t->timestamps();
            $t->unique(['programme_id', 'school_id', 'academic_session_id'], 'matric_sequence_unique');
        });

        Schema::table('schools', function (Blueprint $t) {
            $t->boolean('letters_enabled')->default(false);
            $t->foreignId('letters_enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('letters_enabled_at')->nullable();
        });

        Schema::create('letters', function (Blueprint $t) {
            $t->id();
            $t->string('type', 20); // admission | twc (To Whom It May Concern)
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->string('reference', 60)->nullable()->unique();
            $t->string('qr_token', 64)->unique();
            $t->json('snapshot')->nullable(); // what the letter states (CGPA, class, sessions)
            $t->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedInteger('downloads')->default(0);
            $t->timestamp('last_downloaded_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('revoke_reason', 500)->nullable();
            $t->timestamps();
            $t->index(['student_id', 'type']);
        });

        if (Schema::hasTable('help_videos')) {
            DB::table('help_videos')->where('title', 'School admin guide')->update(['title' => 'College admin guide']);
        }
        if (Schema::hasTable('help_faqs')) {
            foreach (DB::table('help_faqs')->get() as $f) {
                $q = self::reword($f->question);
                $a = self::reword($f->answer);
                if ($q !== $f->question || $a !== $f->answer) {
                    DB::table('help_faqs')->where('id', $f->id)->update(['question' => $q, 'answer' => $a]);
                }
            }
            $now = now();
            $order = (int) DB::table('help_faqs')->max('sort_order');
            foreach (self::FAQS as [$q, $a]) {
                if (! DB::table('help_faqs')->where('question', $q)->exists()) {
                    DB::table('help_faqs')->insert(['question' => $q, 'answer' => $a, 'audience' => 'all', 'sort_order' => ++$order, 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }

    /** "School" → "College" in Help text people read. */
    public static function reword(string $text): string
    {
        return strtr($text, [
            'My school' => 'My college', 'Schools' => 'Colleges', 'schools' => 'colleges',
            'School' => 'College', 'school' => 'college',
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('help_faqs')) {
            DB::table('help_faqs')->whereIn('question', array_column(self::FAQS, 0))->delete();
        }
        Schema::dropIfExists('letters');
        Schema::table('schools', function (Blueprint $t) {
            $t->dropConstrainedForeignId('letters_enabled_by');
            $t->dropColumn(['letters_enabled', 'letters_enabled_at']);
        });
        Schema::dropIfExists('matric_sequences');
        Schema::table('students', function (Blueprint $t) {
            $t->dropConstrainedForeignId('certificate_issued_by');
            $t->dropUnique(['matric_no']);
            $t->dropColumn(['matric_no', 'certificate_issued_at']);
        });
    }
};
