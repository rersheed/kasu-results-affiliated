<?php

namespace App\Exceptions;

use App\Models\Curriculum;
use App\Models\Programme;
use App\Models\AcademicSession;
use Illuminate\Http\Request;
use RuntimeException;

/** A student cannot be registered because their intake has no curriculum yet. */
class NoCurriculumException extends RuntimeException
{
    public static function for(Programme $programme, AcademicSession $entry): self
    {
        return new self(Curriculum::noneMessage($programme, $entry));
    }

    public function render(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], 422);
        }

        return back()->with('error', $this->getMessage());
    }
}
