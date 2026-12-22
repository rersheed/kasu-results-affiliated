<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** The backup zips written by spatie/laravel-backup to the `backups` disk (storage/app/backups). */
class Backups
{
    public static function disk()
    {
        return Storage::disk('backups');
    }

    /** Newest first: [path, name, size, date]. */
    public static function all(): array
    {
        $disk = static::disk();

        return collect($disk->allFiles())
            ->filter(fn ($p) => str_ends_with(strtolower($p), '.zip'))
            ->map(fn ($p) => [
                'path' => $p,
                'name' => basename($p),
                'size' => $disk->size($p),
                'date' => Carbon::createFromTimestamp($disk->lastModified($p)),
            ])
            ->sortByDesc(fn ($b) => $b['date']->getTimestamp())->values()->all();
    }

    public static function newest(): ?array
    {
        return static::all()[0] ?? null;
    }

    /** Only a path that is one of the listed backups can be downloaded. */
    public static function find(?string $path): ?array
    {
        return collect(static::all())->firstWhere('path', $path);
    }
}
