<?php

namespace App\Http\Controllers;

use App\Support\Media;
use Illuminate\Support\Facades\Storage;

/** Streams uploaded images from the public disk (see App\Support\Media). */
class MediaController extends Controller
{
    public function __invoke(string $path)
    {
        abort_unless(Media::exists($path), 404);
        $disk = Storage::disk('public');
        $mime = $disk->mimeType($path) ?: 'application/octet-stream';
        abort_unless(str_starts_with($mime, 'image/'), 404);

        return $disk->response($path, basename($path), [
            'Content-Type' => $mime,
            // Uploads get a new random name each time, so a stored file never changes.
            'Cache-Control' => 'public, max-age=604800, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
