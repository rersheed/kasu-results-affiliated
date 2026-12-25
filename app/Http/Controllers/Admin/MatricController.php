<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Student;
use App\Services\MatricNumbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Only KASU admins correct a matric number or fill in the missing ones. */
class MatricController extends Controller
{
    public function update(Request $request, Student $student)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $data = $request->validate([
            'matric_no' => 'required|string|max:60',
            'reason' => 'required|string|min:5|max:500',
        ]);
        $number = strtoupper(trim($data['matric_no']));
        $student->loadMissing('programme', 'school', 'entrySession');
        if ($error = MatricNumbers::check($number, $student->programme, $student->school, $student->entrySession, $student->id)) {
            return back()->withErrors(['matric_no' => $error]);
        }
        $before = $student->matric_no;
        DB::transaction(function () use ($student, $number) {
            MatricNumbers::reserve($number, $student->programme, $student->school, $student->entrySession);
            $student->update(['matric_no' => $number]);
        });
        AuditLog::record('student.matric_corrected', 'student', $student->id, ['matric_no' => $before], ['matric_no' => $number], $data['reason']);

        return back()->with('success', 'Matric number changed to '.$number.'.');
    }

    public function generateMissing(Request $request)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $r = MatricNumbers::generateMissing();
        AuditLog::record('students.matric_generated', 'students', null, null, $r);
        $msg = $r['generated'] === 1 ? '1 matric number generated.' : $r['generated'].' matric numbers generated.';
        if ($r['skipped']) {
            $msg .= ' '.$r['skipped'].' student(s) were skipped because their programme or college has no code.';
        }

        return back()->with('success', $msg);
    }
}
