<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\HelpFaq;
use App\Models\HelpVideo;
use App\Models\HelpVideoView;
use App\Models\School;
use App\Models\Setting;
use App\Models\User;
use App\Services\ExcelService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** Help page: demo videos with viewing records, FAQ and the help contact. The super admin manages it. */
class HelpController extends Controller
{
    public const CONTACT_KEY = 'help_contact';

    public function index(Request $request)
    {
        $user = $request->user();
        $videos = HelpVideo::visibleTo($user)->where('active', true)->orderBy('sort_order')->orderBy('id')->get();
        $mine = HelpVideoView::where('user_id', $user->id)->whereIn('help_video_id', $videos->pluck('id'))->get()->keyBy('help_video_id');
        $tab = $user->isSuperAdmin() && $request->query('tab') === 'report' ? 'report' : 'help';

        return Inertia::render('Help/Index', [
            'videos' => $videos->map(fn ($v) => $v->only(['id', 'title', 'description', 'audience', 'youtube_id', 'duration']) + [
                'watched' => (bool) $mine->get($v->id)?->completed_at,
                'furthest' => (int) ($mine->get($v->id)?->furthest_second ?? 0),
            ]),
            'faqs' => HelpFaq::visibleTo($user)->where('active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'question', 'answer', 'audience']),
            'contact' => Setting::get(self::CONTACT_KEY),
            'isSuper' => $user->isSuperAdmin(),
            'tab' => $tab,
            'manage' => $user->isSuperAdmin() ? [
                'videos' => HelpVideo::orderBy('sort_order')->orderBy('id')->get(),
                'faqs' => HelpFaq::orderBy('sort_order')->orderBy('id')->get(),
                'audiences' => HelpVideo::AUDIENCES,
            ] : null,
            'report' => $tab === 'report' ? static::report() : null,
        ]);
    }

    // ---------- Viewing events (YouTube IFrame API) ----------

    /**
     * One small event from the player: play, progress (at most every 15 s while playing), pause or end.
     * Records first/last opened, plays, the furthest second reached and completion at 90%.
     */
    public function event(Request $request, HelpVideo $video)
    {
        $user = $request->user();
        abort_unless($video->active && $video->isVisibleTo($user), 404);
        $data = $request->validate([
            'event' => 'required|in:play,progress,pause,end',
            'position' => 'required|numeric|min:0|max:86400',
            'duration' => 'nullable|numeric|min:0|max:86400',
        ]);
        $view = DB::transaction(function () use ($user, $video, $data) {
            $view = HelpVideoView::lockForUpdate()->firstOrNew(['user_id' => $user->id, 'help_video_id' => $video->id]);
            $now = now();
            $duration = (int) round((float) ($data['duration'] ?? 0)) ?: $view->duration_seconds;
            $position = (int) floor((float) $data['position']);
            if ($duration) {
                $position = min($position, $duration);
                $view->duration_seconds = $duration;
            }
            if ($data['event'] === 'play') {
                $view->plays = (int) $view->plays + 1;
                $view->first_opened_at ??= $now;
                $view->last_opened_at = $now;
            }
            $view->first_opened_at ??= $now;
            $view->last_opened_at ??= $now;
            if ($data['event'] === 'end' && $duration) {
                $position = $duration;
            }
            $view->furthest_second = max((int) $view->furthest_second, $position);
            if (! $view->completed_at && $duration && $view->furthest_second >= HelpVideoView::COMPLETE_AT * $duration) {
                $view->completed_at = $now;
            }
            $view->save();

            return $view;
        });

        return response()->json(['completed' => (bool) $view->completed_at, 'furthest' => $view->furthest_second, 'plays' => $view->plays]);
    }

    // ---------- Super admin: videos, FAQ, contact ----------

    protected function videoData(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'audience' => ['required', Rule::in(array_keys(HelpVideo::AUDIENCES))],
            'url' => ['nullable', 'string', 'max:300', function ($attr, $value, $fail) {
                if (trim((string) $value) !== '' && ! HelpVideo::youtubeId($value)) {
                    $fail('Use a YouTube link: youtu.be/…, youtube.com/watch?v=… or youtube.com/shorts/…');
                }
            }],
            'duration' => 'nullable|string|max:30',
            'active' => 'boolean',
        ]);
        $data['youtube_id'] = HelpVideo::youtubeId($data['url'] ?? null);
        unset($data['url']);

        return $data;
    }

    public function storeVideo(Request $request)
    {
        $data = $this->videoData($request);
        $v = HelpVideo::create($data + ['sort_order' => (int) HelpVideo::max('sort_order') + 1]);
        AuditLog::record('help.video_created', 'help_video', $v->id, null, $v->toArray());

        return back()->with('success', 'Video added.');
    }

    public function updateVideo(Request $request, HelpVideo $video)
    {
        $data = $this->videoData($request);
        $before = $video->toArray();
        $video->update($data);
        AuditLog::record('help.video_updated', 'help_video', $video->id, $before, $video->fresh()->toArray());

        return back()->with('success', 'Video saved.');
    }

    public function reorderVideos(Request $request)
    {
        $this->reorder($request, HelpVideo::class);

        return back()->with('success', 'Order saved.');
    }

    protected function faqData(Request $request): array
    {
        return $request->validate([
            'question' => 'required|string|max:255',
            'answer' => 'required|string|max:5000',
            'audience' => ['required', Rule::in(array_keys(HelpVideo::AUDIENCES))],
            'active' => 'boolean',
        ]);
    }

    public function storeFaq(Request $request)
    {
        $f = HelpFaq::create($this->faqData($request) + ['sort_order' => (int) HelpFaq::max('sort_order') + 1]);
        AuditLog::record('help.faq_created', 'help_faq', $f->id, null, $f->toArray());

        return back()->with('success', 'Question added.');
    }

    public function updateFaq(Request $request, HelpFaq $faq)
    {
        $before = $faq->toArray();
        $faq->update($this->faqData($request));
        AuditLog::record('help.faq_updated', 'help_faq', $faq->id, $before, $faq->fresh()->toArray());

        return back()->with('success', 'Question saved.');
    }

    public function reorderFaqs(Request $request)
    {
        $this->reorder($request, HelpFaq::class);

        return back()->with('success', 'Order saved.');
    }

    protected function reorder(Request $request, string $model): void
    {
        $table = (new $model)->getTable();
        $ids = $request->validate(['ids' => 'required|array|min:1', 'ids.*' => "integer|exists:$table,id"])['ids'];
        DB::transaction(function () use ($ids, $model) {
            foreach (array_values($ids) as $i => $id) {
                $model::whereKey($id)->update(['sort_order' => $i + 1]);
            }
        });
    }

    public function updateContact(Request $request)
    {
        $data = $request->validate(['contact' => 'nullable|string|max:300']);
        $before = Setting::get(self::CONTACT_KEY);
        Setting::put(self::CONTACT_KEY, trim((string) ($data['contact'] ?? '')) ?: null);
        AuditLog::record('settings.updated', 'settings', null, [self::CONTACT_KEY => $before], [self::CONTACT_KEY => Setting::get(self::CONTACT_KEY)]);

        return back()->with('success', 'Help contact saved.');
    }

    // ---------- Super admin: viewing report ----------

    /** Per video: people who played it, completed it and total plays, by role and (school videos) by school, plus who has not watched yet. */
    public static function report(): array
    {
        $roles = User::ROLES;
        $schools = School::orderBy('name')->get(['id', 'name', 'code'])->keyBy('id');

        return HelpVideo::orderBy('sort_order')->orderBy('id')->get()->map(function ($v) use ($roles, $schools) {
            $views = HelpVideoView::with('user:id,name,email,role,school_id')->where('help_video_id', $v->id)->get()->filter(fn ($x) => $x->user);
            $played = $views->where('plays', '>', 0);
            $byRole = collect($roles)->map(fn ($label, $role) => [
                'role' => $label,
                'played' => $played->where('user.role', $role)->count(),
                'completed' => $views->whereNotNull('completed_at')->where('user.role', $role)->count(),
                'plays' => (int) $views->where('user.role', $role)->sum('plays'),
            ])->filter(fn ($r) => $r['played'] || $r['completed'])->values();
            $bySchool = in_array($v->audience, ['school', 'all'], true)
                ? $schools->map(function ($s) use ($views, $played) {
                    $users = User::where('school_id', $s->id)->whereIn('role', User::SCHOOL_ROLES)->count();

                    return [
                        'school' => $s->name, 'code' => $s->code, 'users' => $users,
                        'played' => $played->where('user.school_id', $s->id)->count(),
                        'completed' => $views->whereNotNull('completed_at')->where('user.school_id', $s->id)->count(),
                        'plays' => (int) $views->where('user.school_id', $s->id)->sum('plays'),
                    ];
                })->values()
                : collect();
            $watchedIds = $played->pluck('user_id');
            $notWatched = $v->audienceUsers()->whereNotIn('id', $watchedIds)->with('school:id,name')->orderBy('role')->orderBy('name')->get()
                ->map(fn ($u) => ['name' => $u->name, 'email' => $u->email, 'role' => $roles[$u->role] ?? $u->role, 'school' => $u->school?->name]);

            return [
                'id' => $v->id, 'title' => $v->title, 'audience' => HelpVideo::AUDIENCES[$v->audience] ?? $v->audience, 'active' => $v->active,
                'played' => $played->count(), 'completed' => $views->whereNotNull('completed_at')->count(), 'plays' => (int) $views->sum('plays'),
                'audience_size' => $v->audienceUsers()->count(),
                'by_role' => $byRole, 'by_school' => $bySchool, 'not_watched' => $notWatched,
            ];
        })->all();
    }

    public function export()
    {
        $report = static::report();
        $book = new Spreadsheet;
        $sheets = [
            'Summary' => [['Video', 'Audience', 'People in audience', 'Played', 'Completed (90%)', 'Total plays'], array_map(fn ($r) => [$r['title'], $r['audience'], $r['audience_size'], $r['played'], $r['completed'], $r['plays']], $report)],
            'By role' => [['Video', 'Role', 'Played', 'Completed', 'Plays'], collect($report)->flatMap(fn ($r) => collect($r['by_role'])->map(fn ($x) => [$r['title'], $x['role'], $x['played'], $x['completed'], $x['plays']]))->all()],
            'By college' => [['Video', 'College', 'Code', 'College admins', 'Played', 'Completed', 'Plays'], collect($report)->flatMap(fn ($r) => collect($r['by_school'])->map(fn ($x) => [$r['title'], $x['school'], $x['code'], $x['users'], $x['played'], $x['completed'], $x['plays']]))->all()],
            'Not watched yet' => [['Video', 'Name', 'Email', 'Role', 'College'], collect($report)->flatMap(fn ($r) => collect($r['not_watched'])->map(fn ($x) => [$r['title'], $x['name'], $x['email'], $x['role'], $x['school']]))->all()],
        ];
        $book->removeSheetByIndex(0);
        foreach ($sheets as $title => [$headers, $rows]) {
            $one = ExcelService::table($headers, $rows, $title, [config('app.name').': help video viewing report, '.now()->format('j M Y H:i')]);
            $book->addExternalSheet($one->getActiveSheet());
        }
        $book->setActiveSheetIndex(0);

        return ExcelService::download($book, 'help_video_report_'.now()->format('Y-m-d').'.xlsx');
    }
}
