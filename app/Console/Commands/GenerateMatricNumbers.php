<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\MatricNumbers;
use Illuminate\Console\Command;

class GenerateMatricNumbers extends Command
{
    protected $signature = 'students:generate-matric';

    protected $description = 'Give a matric number to every student who has none, in the order they were added. Students with a number are not changed.';

    public function handle(): int
    {
        $r = MatricNumbers::generateMissing();
        AuditLog::record('students.matric_generated', 'students', null, null, $r + ['by' => 'artisan']);
        $this->info($r['generated'].' matric number(s) generated.');
        if ($r['skipped']) {
            $this->warn($r['skipped'].' student(s) skipped: their programme or college has no code.');
        }

        return self::SUCCESS;
    }
}
