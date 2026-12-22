<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Courses belong to a curriculum instead of a session, and each intake (the class that entered
 * in a session) follows one curriculum for all four semesters.
 *
 * Existing data: each programme's course structure of a session becomes a curriculum named
 * "<PROG> <session> curriculum", that session's intake is mapped to it, and students get the
 * curriculum of their entry session. Course ids and registrations are not touched, so stored
 * scores and semester results stay exactly the same.
 */
return new class extends Migration
{
    /**
     * SQLite rebuilds `courses` and `students` to change their foreign keys, and Laravel switches
     * foreign-key checks off while it copies them. SQLite ignores that switch inside a transaction,
     * where dropping the old table would fail or cascade-delete enrolments and scores, so this
     * migration runs outside one. Back up the database before running it.
     */
    public $withinTransaction = false;

    /**
     * Every step checks whether it is already done, so a run that stopped half-way (MySQL cannot
     * roll back schema changes) can simply be run again.
     */
    public function up(): void
    {
        if (! Schema::hasTable('curricula')) {
            Schema::create('curricula', function (Blueprint $t) {
                $t->id();
                $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
                $t->string('name');
                $t->text('notes')->nullable();
                $t->string('status')->default('draft'); // draft, active, retired
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->unique(['programme_id', 'name']);
            });
        }
        if (! Schema::hasTable('curriculum_intakes')) {
            Schema::create('curriculum_intakes', function (Blueprint $t) {
                $t->id();
                $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
                $t->foreignId('entry_session_id')->constrained('academic_sessions')->cascadeOnDelete();
                $t->foreignId('curriculum_id')->constrained('curricula')->cascadeOnDelete();
                $t->timestamps();
                $t->unique(['programme_id', 'entry_session_id']);
            });
        }
        if (! Schema::hasColumn('courses', 'curriculum_id')) {
            Schema::table('courses', function (Blueprint $t) {
                $t->foreignId('curriculum_id')->nullable()->after('programme_id')->constrained('curricula')->cascadeOnDelete();
            });
        }
        if (! Schema::hasColumn('students', 'curriculum_id')) {
            Schema::table('students', function (Blueprint $t) {
                $t->foreignId('curriculum_id')->nullable()->after('entry_session_id')->constrained('curricula')->nullOnDelete();
            });
        }
        if (! Schema::hasColumn('users', 'can_manage_curriculum')) {
            Schema::table('users', function (Blueprint $t) {
                $t->boolean('can_manage_curriculum')->default(false);
            });
        }

        // Turn each (programme, session) course structure into a curriculum.
        if (Schema::hasColumn('courses', 'academic_session_id')) {
            $now = now();
            $programmes = DB::table('programmes')->pluck('code', 'id');
            $sessions = DB::table('academic_sessions')->pluck('name', 'id');
            $pairs = DB::table('courses')->select('programme_id', 'academic_session_id')->distinct()->get();
            foreach ($pairs as $p) {
                $name = $programmes[$p->programme_id].' '.$sessions[$p->academic_session_id].' curriculum';
                $id = DB::table('curriculum_intakes')->where(['programme_id' => $p->programme_id, 'entry_session_id' => $p->academic_session_id])->value('curriculum_id')
                    ?? DB::table('curricula')->where(['programme_id' => $p->programme_id, 'name' => $name])->value('id');
                if (! $id) {
                    $id = DB::table('curricula')->insertGetId([
                        'programme_id' => $p->programme_id, 'name' => $name,
                        'notes' => 'Created from the '.$sessions[$p->academic_session_id].' course structure when curricula were introduced.',
                        'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                DB::table('curriculum_intakes')->updateOrInsert(
                    ['programme_id' => $p->programme_id, 'entry_session_id' => $p->academic_session_id],
                    ['curriculum_id' => $id, 'created_at' => $now, 'updated_at' => $now]
                );
                DB::table('courses')->where('programme_id', $p->programme_id)->where('academic_session_id', $p->academic_session_id)
                    ->whereNull('curriculum_id')->update(['curriculum_id' => $id]);
            }
        }
        foreach (DB::table('curriculum_intakes')->get() as $m) {
            DB::table('students')->where('programme_id', $m->programme_id)->where('entry_session_id', $m->entry_session_id)
                ->whereNull('curriculum_id')->update(['curriculum_id' => $m->curriculum_id]);
        }

        if (Schema::hasColumn('courses', 'academic_session_id')) {
            // MySQL keeps the programme_id foreign key on the first index that starts with programme_id;
            // give it its own index before the session indexes go.
            if (! Schema::hasIndex('courses', ['programme_id'])) {
                Schema::table('courses', fn (Blueprint $t) => $t->index('programme_id'));
            }
            if ($this->hasForeign('courses', 'academic_session_id')) {
                Schema::table('courses', fn (Blueprint $t) => $t->dropForeign(['academic_session_id']));
            }
            // Drop every remaining index that uses the column, by its real name (MySQL names the
            // index it creates for a foreign key differently from Laravel's guess).
            foreach (Schema::getIndexes('courses') as $ix) {
                if (in_array('academic_session_id', $ix['columns'], true) && ! $ix['primary']) {
                    Schema::table('courses', fn (Blueprint $t) => $ix['unique'] ? $t->dropUnique($ix['name']) : $t->dropIndex($ix['name']));
                }
            }
            Schema::table('courses', fn (Blueprint $t) => $t->dropColumn('academic_session_id'));
        }
        $nullable = collect(Schema::getColumns('courses'))->firstWhere('name', 'curriculum_id')['nullable'] ?? false;
        if ($nullable) {
            Schema::table('courses', fn (Blueprint $t) => $t->foreignId('curriculum_id')->nullable(false)->change());
        }
        if (! Schema::hasIndex('courses', ['curriculum_id', 'code'])) {
            Schema::table('courses', fn (Blueprint $t) => $t->unique(['curriculum_id', 'code']));
        }
        if (! Schema::hasIndex('courses', ['curriculum_id', 'level', 'semester'])) {
            Schema::table('courses', fn (Blueprint $t) => $t->index(['curriculum_id', 'level', 'semester']));
        }

        // Elective rules move from the programme to each of its curricula.
        if (Schema::hasColumn('elective_rules', 'programme_id')) {
            $oldRules = DB::table('elective_rules')->get()->groupBy('programme_id');
            Schema::drop('elective_rules');
            Schema::create('elective_rules', function (Blueprint $t) {
                $t->id();
                $t->foreignId('curriculum_id')->constrained('curricula')->cascadeOnDelete();
                $t->unsignedTinyInteger('level');
                $t->unsignedTinyInteger('semester');
                $t->unsignedTinyInteger('min_units')->default(0);
                $t->unsignedTinyInteger('max_units')->nullable();
                $t->unique(['curriculum_id', 'level', 'semester']);
            });
            foreach (DB::table('curricula')->get(['id', 'programme_id']) as $c) {
                foreach ($oldRules[$c->programme_id] ?? [] as $r) {
                    DB::table('elective_rules')->insert([
                        'curriculum_id' => $c->id, 'level' => $r->level, 'semester' => $r->semester,
                        'min_units' => $r->min_units, 'max_units' => $r->max_units,
                    ]);
                }
            }
        }
    }

    protected function hasForeign(string $table, string $column): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(fn ($fk) => $fk['columns'] === [$column]);
    }

    /** Back to one course structure per session: each curriculum goes to the session of its earliest intake. */
    public function down(): void
    {
        $fallback = DB::table('academic_sessions')->orderByDesc('start_year')->value('id');
        Schema::table('courses', function (Blueprint $t) {
            $t->foreignId('academic_session_id')->nullable()->constrained();
        });
        foreach (DB::table('curricula')->get() as $c) {
            $session = DB::table('curriculum_intakes')->join('academic_sessions', 'academic_sessions.id', '=', 'curriculum_intakes.entry_session_id')
                ->where('curriculum_id', $c->id)->orderBy('start_year')->value('academic_sessions.id') ?? $fallback;
            DB::table('courses')->where('curriculum_id', $c->id)->update(['academic_session_id' => $session]);
        }
        $rules = DB::table('elective_rules')->join('curricula', 'curricula.id', '=', 'elective_rules.curriculum_id')
            ->select('curricula.programme_id', 'level', 'semester', 'min_units', 'max_units')->get()
            ->unique(fn ($r) => $r->programme_id.'-'.$r->level.'-'.$r->semester);
        Schema::drop('elective_rules');
        Schema::create('elective_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('level');
            $t->unsignedTinyInteger('semester');
            $t->unsignedTinyInteger('min_units')->default(0);
            $t->unsignedTinyInteger('max_units')->nullable();
            $t->unique(['programme_id', 'level', 'semester']);
        });
        foreach ($rules as $r) {
            DB::table('elective_rules')->insert((array) $r);
        }
        Schema::table('courses', function (Blueprint $t) {
            $t->dropForeign(['curriculum_id']);
        });
        Schema::table('courses', function (Blueprint $t) {
            $t->dropUnique(['curriculum_id', 'code']);
            $t->dropIndex(['curriculum_id', 'level', 'semester']);
        });
        Schema::table('courses', function (Blueprint $t) {
            $t->dropColumn('curriculum_id');
            $t->index(['programme_id', 'academic_session_id', 'level', 'semester']);
            $t->unique(['programme_id', 'academic_session_id', 'code']);
        });
        Schema::table('students', function (Blueprint $t) {
            $t->dropForeign(['curriculum_id']);
        });
        Schema::table('students', function (Blueprint $t) {
            $t->dropColumn('curriculum_id');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('can_manage_curriculum');
        });
        Schema::dropIfExists('curriculum_intakes');
        Schema::dropIfExists('curricula');
    }
};
