<?php

namespace App\Console\Commands;

use App\Models\UploadBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Uploaded Excel files (stored outside public/) are deleted 30 days after upload. Runs daily. */
class PruneUploads extends Command
{
    protected $signature = 'uploads:prune {--days=30}';

    protected $description = 'Delete uploaded Excel files older than 30 days';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days)->getTimestamp();
        $disk = Storage::disk('local');
        $deleted = 0;
        foreach ($disk->allFiles('uploads') as $path) {
            if ($disk->lastModified($path) < $cutoff) {
                $disk->delete($path);
                $deleted++;
            }
        }
        // The batch rows stay (they are the upload history); only the file reference goes.
        UploadBatch::whereNotNull('file_path')->where('created_at', '<', now()->subDays($days))->update(['file_path' => null]);
        $this->info("Deleted $deleted uploaded file(s) older than $days days.");

        return self::SUCCESS;
    }
}
