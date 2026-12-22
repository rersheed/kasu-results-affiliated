<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Signatory;
use App\Support\Media;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SignatoryController extends Controller
{
    public function index(Request $request)
    {
        $session = $request->integer('session_id') ? AcademicSession::findOrFail($request->integer('session_id')) : AcademicSession::current();

        return Inertia::render('Admin/Signatories/Index', [
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name']),
            'session' => $session,
            'signatories' => $session ? $session->signatories()->get()->map(fn ($s) => array_merge($s->toArray(), [
                'signature_url' => Media::exists($s->signature_path) ? Media::url($s->signature_path) : null,
                // A path was saved but the file is not there (or the upload never reached the disk).
                'signature_missing' => filled($s->signature_path) && ! Media::exists($s->signature_path),
            ])) : [],
        ]);
    }

    protected function rules(): array
    {
        return [
            'name' => 'required|string|max:150', 'title' => 'required|string|max:200',
            'position' => 'required|in:left,center,right', 'sort' => 'nullable|integer|min:0|max:20',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg|max:1024',
        ];
    }

    public function store(Request $request, AcademicSession $session)
    {
        $data = $request->validate($this->rules());
        $path = $request->hasFile('signature') ? Media::store($request->file('signature'), 'signatures', 'signature') : null;
        $s = Signatory::create(['academic_session_id' => $session->id, 'name' => $data['name'], 'title' => $data['title'], 'position' => $data['position'], 'sort' => $data['sort'] ?? 0, 'signature_path' => $path]);
        AuditLog::record('signatory.created', 'signatory', $s->id, null, $s->toArray());

        return back()->with('success', 'Signatory added for '.$session->name.'.');
    }

    public function update(Request $request, Signatory $signatory)
    {
        $data = $request->validate($this->rules());
        $before = $signatory->toArray();
        $upd = ['name' => $data['name'], 'title' => $data['title'], 'position' => $data['position'], 'sort' => $data['sort'] ?? 0];
        if ($request->hasFile('signature')) {
            $upd['signature_path'] = Media::store($request->file('signature'), 'signatures', 'signature');
        }
        $signatory->update($upd);
        AuditLog::record('signatory.updated', 'signatory', $signatory->id, $before, $signatory->fresh()->toArray());

        return back()->with('success', 'Signatory updated.');
    }

    public function destroy(Signatory $signatory)
    {
        AuditLog::record('signatory.deleted', 'signatory', $signatory->id, $signatory->toArray());
        $signatory->delete();

        return back()->with('success', 'Signatory removed.');
    }

    public function copy(AcademicSession $session)
    {
        $prev = AcademicSession::where('start_year', '<', $session->start_year)->orderByDesc('start_year')->first();
        if (! $prev || $prev->signatories()->count() === 0) {
            return back()->with('error', 'There are no signatories in an earlier session to copy.');
        }
        foreach ($prev->signatories as $sig) {
            Signatory::create(array_merge($sig->only(['name', 'title', 'signature_path', 'position', 'sort']), ['academic_session_id' => $session->id]));
        }

        return back()->with('success', 'Copied the signatories of '.$prev->name.'.');
    }
}
