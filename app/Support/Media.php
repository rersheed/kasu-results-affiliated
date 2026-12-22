<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Uploaded images (signatures, the KASU logo, school logos) on the `public` disk.
 * They are served by the /media route, so they never depend on the public/storage symlink,
 * which breaks on Windows and Docker bind mounts. PDFs keep reading the files from disk.
 */
class Media
{
    public const FOLDERS = ['signatures', 'branding', 'school-logos'];

    /** Is this a path the media route may serve: inside an allowed folder, no "..", no odd characters? */
    public static function allowed(?string $path): bool
    {
        if (! is_string($path) || $path === '' || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }
        $parts = explode('/', $path);

        return count($parts) >= 2 && in_array($parts[0], self::FOLDERS, true) && ! in_array('', $parts, true)
            && preg_match('#^[A-Za-z0-9._/-]+$#', $path) === 1;
    }

    public static function exists(?string $path): bool
    {
        return static::allowed($path) && Storage::disk('public')->exists($path);
    }

    /** Browser URL for a stored image, or null when there is none. */
    public static function url(?string $path): ?string
    {
        return static::allowed($path) ? route('media', ['path' => $path]) : null;
    }

    /** Local file path for the PDF renderer, or null when the file is missing. */
    public static function localPath(?string $path): ?string
    {
        return static::exists($path) ? Storage::disk('public')->path($path) : null;
    }

    /** Largest image accepted, in pixels per side (stops "decompression bomb" files). */
    public const MAX_SIDE = 4000;

    /**
     * Decode the upload with GD and encode it again as PNG (keeps transparency, for signatures) or
     * JPEG. Anything GD cannot read as an image is refused, and whatever else the file carried
     * (scripts, HTML, metadata) is dropped, so a file cannot pretend to be an image.
     *
     * @return array{0: string, 1: string} [image bytes, extension]
     */
    public static function reencode(UploadedFile $file, string $field): array
    {
        $bad = fn () => ValidationException::withMessages([$field => 'This file is not a valid PNG or JPEG image.']);
        $bytes = @file_get_contents($file->getRealPath());
        $info = $bytes !== false ? @getimagesizefromstring($bytes) : false;
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            throw $bad();
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw ValidationException::withMessages([$field => 'The image is too large. Use one at most '.self::MAX_SIDE.' pixels wide and high.']);
        }
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            throw $bad();
        }
        ob_start();
        if ($info[2] === IMAGETYPE_PNG) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $ok = imagepng($img, null, 6);
            $ext = 'png';
        } else {
            $ok = imagejpeg($img, null, 90);
            $ext = 'jpg';
        }
        $out = ob_get_clean();
        imagedestroy($img);
        if (! $ok || ! $out) {
            throw $bad();
        }

        return [$out, $ext];
    }

    /**
     * Store an upload in one of the media folders, re-encoded (see reencode()). A failed write
     * (e.g. a folder the web server cannot write to) becomes a validation error on $field instead
     * of a silently empty path.
     */
    public static function store(UploadedFile $file, string $folder, string $field): string
    {
        [$bytes, $ext] = static::reencode($file, $field);
        $path = $folder.'/'.Str::random(40).'.'.$ext;
        try {
            // With 'throw' => false a failed write returns false; some failures (e.g. the disk root
            // cannot be created) still throw.
            $ok = Storage::disk('public')->put($path, $bytes) && Storage::disk('public')->exists($path);
        } catch (\Throwable $e) {
            $ok = false;
            report($e);
        }
        if (! $ok) {
            Log::error('Could not store an uploaded image.', ['folder' => $folder, 'root' => config('filesystems.disks.public.root')]);

            throw ValidationException::withMessages([
                $field => 'The image could not be saved on the server (the storage folder is not writable). Ask the system administrator to check the permissions of storage/app/public/'.$folder.'.',
            ]);
        }

        return $path;
    }
}
