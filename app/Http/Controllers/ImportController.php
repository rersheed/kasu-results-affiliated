<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\UploadBatch;
use App\Services\ExcelService;
use App\Services\Imports\Imports;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Excel imports for bulk records: template → upload → preview → save.
 * Each importer checks permissions and uses the same rules as the single "Add" form.
 */
class ImportController extends Controller
{
    public function template(Request $request, string $type)
    {
        $importer = Imports::make($type, $request->user(), $request->query());
        $importer->authorize();
        $filled = $request->boolean('filled') && $importer->currentRows() !== null;
        $name = $filled ? str_replace('_template', '_current', $importer->fileName()) : $importer->fileName();

        return ExcelService::download($importer->template($filled), $name);
    }

    public function preview(Request $request, string $type)
    {
        $importer = Imports::make($type, $request->user(), $request->except('file'));
        $importer->authorize();
        $request->validate(['file' => 'required|file|max:10240|mimes:xlsx,xls,csv,txt'], [
            'file.max' => 'The file must not be larger than 10 MB.',
            'file.mimes' => 'Upload an Excel file (.xlsx or .xls) or a .csv file.',
        ]);
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($ext, ['xlsx', 'xls', 'csv'], true), 422, 'Upload an Excel file (.xlsx or .xls) or a .csv file.');
        // Stored outside public/, deleted after 30 days by uploads:prune.
        $path = $file->storeAs('uploads', Str::random(40).'.'.$ext);
        $read = $importer->read(storage_path('app/private/'.$path));
        if ($read['error']) {
            return response()->json(['message' => $read['error']], 422);
        }
        $preview = $importer->preview($read['rows']);
        $batch = UploadBatch::create([
            'user_id' => $request->user()->id, 'school_id' => $importer->schoolId(), 'type' => 'import:'.$type,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 250), 'file_path' => $path,
            'rows_ok' => $preview['counts']['create'] + $preview['counts']['update'], 'rows_changed' => $preview['counts']['update'],
            'rows_failed' => $preview['counts']['error'],
            'errors' => collect($preview['rows'])->where('action', 'error')->map(fn ($r) => ['line' => $r['line'], 'message' => $r['message']])->values()->all(),
            'payload' => $read['rows'], 'context' => $importer->context,
        ]);

        return response()->json($preview + ['batch_id' => $batch->id, 'needs_password' => $importer->needsPasswordConfirm()]);
    }

    public function commit(Request $request, UploadBatch $batch)
    {
        abort_unless($batch->user_id === $request->user()->id, 403);
        abort_unless(str_starts_with($batch->type, 'import:') && $batch->status === 'preview', 422, 'This upload has already been saved or discarded. Upload the file again.');
        $type = substr($batch->type, 7);
        $importer = Imports::make($type, $request->user(), $batch->context ?? []);
        $importer->authorize();
        // The single form asks for the password again; so does saving its import.
        if ($importer->needsPasswordConfirm() && time() - $request->session()->get('auth.password_confirmed_at', 0) > (int) config('auth.password_timeout', 900)) {
            return response()->json(['message' => 'Password confirmation required.', 'confirm_password' => true], 423);
        }
        $result = $importer->commit($batch->payload ?? []);
        $c = $result['counts'];
        $batch->update([
            'status' => 'committed', 'rows_ok' => $c['create'] + $c['update'], 'rows_changed' => $c['update'], 'rows_failed' => $c['error'],
        ]);
        AuditLog::record('import.'.$type, 'upload_batch', $batch->id, null, [
            'file' => $batch->original_name, 'created' => $c['create'], 'updated' => $c['update'], 'unchanged' => $c['skip'], 'errors' => $c['error'],
            'context' => $batch->context, 'notes' => $result['notes'],
        ]);
        $logins = $result['logins'];
        $message = $c['create'].' created, '.$c['update'].' updated, '.$c['skip'].' unchanged'.($c['error'] ? ', '.$c['error'].' skipped because of errors' : '').'.';

        return response()->json([
            'message' => trim($message.' '.implode(' ', $result['notes'])),
            'counts' => $c,
            'logins' => $logins,
            'logins_url' => ($token = Imports::rememberLogins($request->user(), $logins)) ? route('imports.logins', $token) : null,
            'logins_minutes' => Imports::LOGINS_TTL,
        ]);
    }

    public function discard(Request $request, UploadBatch $batch)
    {
        abort_unless($batch->user_id === $request->user()->id && str_starts_with($batch->type, 'import:'), 403);
        if ($batch->status === 'preview') {
            $batch->update(['status' => 'discarded']);
        }

        return response()->json(['ok' => true]);
    }

    /** One-time download of the logins an import created. Expires after 10 minutes or the first download. */
    public function logins(Request $request, string $token)
    {
        $logins = Imports::takeLogins($request->user(), $token);
        abort_if($logins === null, 404, 'This download has expired or was already used.');
        AuditLog::record('import.logins_downloaded', 'user', $request->user()->id, null, ['count' => count($logins)]);
        $book = ExcelService::table(['Name', 'Email', 'Temporary password', 'For'], array_map(fn ($l) => [$l['name'], $l['email'], $l['password'], $l['for']], $logins), 'Logins', [
            config('app.name').': new logins',
            'Give each person their own password privately. They must change it at first login. Delete this file once the logins are handed over.',
        ]);
        $response = ExcelService::download($book, 'new_logins_'.now()->format('Y-m-d_His').'.xlsx');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
