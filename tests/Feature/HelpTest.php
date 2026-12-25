<?php

namespace Tests\Feature;

use App\Models\HelpFaq;
use App\Models\HelpVideo;
use App\Models\HelpVideoView;
use App\Models\School;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class HelpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    protected function kasuVideo(): HelpVideo
    {
        return HelpVideo::where('title', 'KASU admin guide')->firstOrFail();
    }

    protected function schoolVideo(): HelpVideo
    {
        return HelpVideo::where('title', 'College admin guide')->firstOrFail();
    }

    protected function titles(User $user): array
    {
        $titles = [];
        $this->actingAs($user)->get(route('help.index'))->assertOk()
            ->assertInertia(function ($p) use (&$titles) {
                $p->component('Help/Index');
                $titles = collect($p->toArray()['props']['videos'])->pluck('title')->all();
            });

        return $titles;
    }

    public function test_seeded_videos_and_faq(): void
    {
        $this->assertSame(2, HelpVideo::count());
        $this->assertNull($this->kasuVideo()->youtube_id);
        $this->assertSame(10, HelpFaq::count());
        $this->assertTrue(HelpFaq::where('question', 'How do I add a result officer?')->exists());
        $this->assertTrue(HelpFaq::where('question', "Why can't my college enter results?")->exists());
        $this->assertTrue(HelpFaq::where('question', 'I lost my phone with the 2FA app')->exists());
    }

    public function test_videos_are_filtered_by_audience(): void
    {
        HelpVideo::create(['title' => 'For everyone', 'audience' => 'all', 'sort_order' => 3]);
        HelpVideo::create(['title' => 'Hidden one', 'audience' => 'all', 'sort_order' => 4, 'active' => false]);
        $this->assertSame(['KASU admin guide', 'For everyone'], $this->titles($this->admin()));
        $this->assertSame(['KASU admin guide', 'For everyone'], $this->titles($this->user('officer@kasu.edu.ng')));
        $this->assertSame(['College admin guide', 'For everyone'], $this->titles($this->unity()));
        $this->assertSame(['KASU admin guide', 'College admin guide', 'For everyone'], $this->titles($this->super()));
        // FAQ follows the same audience rule.
        HelpFaq::create(['question' => 'KASU only?', 'answer' => 'Yes', 'audience' => 'kasu', 'sort_order' => 9]);
        $this->actingAs($this->unity())->get(route('help.index'))->assertInertia(fn ($p) => $p->has('faqs', 10)->where('manage', null)->where('report', null));
        $this->actingAs($this->admin())->get(route('help.index'))->assertInertia(fn ($p) => $p->has('faqs', 11));
    }

    public function test_only_super_admin_manages_videos_faq_contact_and_sees_the_report(): void
    {
        $v = $this->kasuVideo();
        $payload = ['title' => 'X', 'audience' => 'all', 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'active' => true];
        foreach ([$this->admin(), $this->unity(), $this->user('officer@kasu.edu.ng')] as $u) {
            $this->actingAs($u)->post(route('help.videos.store'), $payload)->assertForbidden();
            $this->actingAs($u)->put(route('help.videos.update', $v), $payload)->assertForbidden();
            $this->actingAs($u)->post(route('help.videos.reorder'), ['ids' => [$v->id]])->assertForbidden();
            $this->actingAs($u)->post(route('help.faqs.store'), ['question' => 'Q', 'answer' => 'A', 'audience' => 'all'])->assertForbidden();
            $this->actingAs($u)->put(route('help.contact'), ['contact' => 'x'])->assertForbidden();
            $this->actingAs($u)->get(route('help.report.export'))->assertForbidden();
            $this->actingAs($u)->get(route('help.index', ['tab' => 'report']))->assertInertia(fn ($p) => $p->where('report', null)->where('tab', 'help'));
        }

        $this->actingAs($this->super())->post(route('help.videos.store'), $payload)->assertSessionHasNoErrors();
        $new = HelpVideo::where('title', 'X')->firstOrFail();
        $this->assertSame('dQw4w9WgXcQ', $new->youtube_id);
        $this->actingAs($this->super())->put(route('help.videos.update', $v), ['title' => 'KASU admin guide', 'audience' => 'kasu', 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa', 'duration' => '12 min', 'active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($v->fresh()->active);
        $this->assertSame('12 min', $v->fresh()->duration);
        $this->actingAs($this->super())->post(route('help.videos.reorder'), ['ids' => [$new->id, $this->schoolVideo()->id, $v->id]]);
        $this->assertSame(1, $new->fresh()->sort_order);
        $this->assertSame(3, $v->fresh()->sort_order);
        $this->actingAs($this->super())->put(route('help.contact'), ['contact' => 'Results desk: 0803 000 0000'])->assertSessionHasNoErrors();
        $this->assertSame('Results desk: 0803 000 0000', Setting::get('help_contact'));
        $this->actingAs($this->unity())->get(route('help.index'))->assertInertia(fn ($p) => $p->where('contact', 'Results desk: 0803 000 0000'));
        $this->actingAs($this->super())->get(route('help.index', ['tab' => 'report']))->assertInertia(fn ($p) => $p->where('tab', 'report')->has('report', 3));
    }

    public function test_youtube_links_are_parsed_and_other_sites_rejected(): void
    {
        $this->assertSame('dQw4w9WgXcQ', HelpVideo::youtubeId('https://youtu.be/dQw4w9WgXcQ'));
        $this->assertSame('dQw4w9WgXcQ', HelpVideo::youtubeId('https://youtu.be/dQw4w9WgXcQ?si=abc&t=10'));
        $this->assertSame('dQw4w9WgXcQ', HelpVideo::youtubeId('https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=x'));
        $this->assertSame('dQw4w9WgXcQ', HelpVideo::youtubeId('youtube.com/watch?feature=share&v=dQw4w9WgXcQ'));
        $this->assertSame('abc_DEF-123', HelpVideo::youtubeId('https://www.youtube.com/shorts/abc_DEF-123'));
        $this->assertSame('dQw4w9WgXcQ', HelpVideo::youtubeId('https://m.youtube.com/watch?v=dQw4w9WgXcQ'));
        foreach (['https://vimeo.com/123456789', 'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ', 'https://evil.example/youtu.be/dQw4w9WgXcQ', 'javascript:alert(1)', 'https://www.youtube.com/watch?v=short', 'https://www.youtube.com/channel/UCxyz'] as $bad) {
            $this->assertNull(HelpVideo::youtubeId($bad), $bad);
        }
        $this->actingAs($this->super())->post(route('help.videos.store'), ['title' => 'Bad', 'audience' => 'all', 'url' => 'https://vimeo.com/123456789'])
            ->assertSessionHasErrors(['url' => 'Use a YouTube link: youtu.be/…, youtube.com/watch?v=… or youtube.com/shorts/…']);
        $this->assertFalse(HelpVideo::where('title', 'Bad')->exists());
        // An empty link is allowed: the card shows "Video coming soon".
        $this->actingAs($this->super())->post(route('help.videos.store'), ['title' => 'Soon', 'audience' => 'all', 'url' => ''])->assertSessionHasNoErrors();
        $this->assertNull(HelpVideo::where('title', 'Soon')->value('youtube_id'));
    }

    public function test_view_events_update_plays_furthest_second_and_completion(): void
    {
        $v = $this->schoolVideo();
        $v->update(['youtube_id' => 'dQw4w9WgXcQ']);
        $u = $this->unity();
        $post = fn ($event, $pos, $dur = 200) => $this->actingAs($u)->postJson(route('help.event', $v), ['event' => $event, 'position' => $pos, 'duration' => $dur]);

        $post('play', 0)->assertOk()->assertJson(['plays' => 1, 'completed' => false]);
        $view = HelpVideoView::where(['user_id' => $u->id, 'help_video_id' => $v->id])->firstOrFail();
        $this->assertNotNull($view->first_opened_at);
        $firstOpened = $view->first_opened_at;
        $post('progress', 15.7)->assertJson(['furthest' => 15]);
        $post('progress', 60)->assertJson(['furthest' => 60]);
        $post('pause', 30)->assertJson(['furthest' => 60]); // seeking back does not lower the furthest point
        $this->travel(5)->minutes();
        $post('play', 30)->assertJson(['plays' => 2]);
        $view->refresh();
        $this->assertEquals($firstOpened, $view->first_opened_at);
        $this->assertTrue($view->last_opened_at->gt($firstOpened));
        $post('progress', 179)->assertJson(['completed' => false]); // 89.5%
        $post('progress', 180)->assertJson(['completed' => true, 'furthest' => 180]); // 90%
        $post('progress', 5000)->assertJson(['furthest' => 200]); // never past the end
        $this->assertSame(200, $view->fresh()->duration_seconds);

        // "end" completes a video even if the progress events were missed.
        $k = $this->schoolVideo()->replicate(['title' => 'Other'])->fill(['title' => 'Other']);
        $k->save();
        $this->actingAs($u)->postJson(route('help.event', $k), ['event' => 'end', 'position' => 3, 'duration' => 100])->assertJson(['completed' => true, 'furthest' => 100]);

        // Invalid events and other audiences are refused.
        $post('rewind', 1)->assertStatus(422);
        $this->actingAs($u)->postJson(route('help.event', $this->kasuVideo()), ['event' => 'play', 'position' => 0])->assertNotFound();
        $this->actingAs($u)->get(route('help.index'))->assertInertia(fn ($p) => $p->where('videos.0.watched', true));
    }

    public function test_view_events_are_rate_limited(): void
    {
        $v = $this->kasuVideo();
        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($this->admin())->postJson(route('help.event', $v), ['event' => 'progress', 'position' => $i])->assertOk();
        }
        $this->actingAs($this->admin())->postJson(route('help.event', $v), ['event' => 'progress', 'position' => 31])->assertStatus(429);
    }

    public function test_viewing_report_counts_by_role_and_school_and_lists_who_has_not_watched(): void
    {
        $sv = $this->schoolVideo();
        $kv = $this->kasuVideo();
        $ucz = School::where('code', 'UCZ')->first();
        $extra = User::create(['name' => 'Unity Second', 'email' => 'second@unitycollege.example', 'password' => 'Password1234', 'role' => 'school_admin', 'school_id' => $ucz->id]);
        $send = fn ($user, $video, $event, $pos) => $this->actingAs($user)->postJson(route('help.event', $video), ['event' => $event, 'position' => $pos, 'duration' => 100])->assertOk();
        $send($this->unity(), $sv, 'play', 0);
        $send($this->unity(), $sv, 'end', 100);
        $send($this->unity(), $sv, 'play', 0); // watched twice
        $send($extra, $sv, 'play', 0);
        $send($this->admin(), $kv, 'play', 0);
        $send($this->admin(), $kv, 'progress', 95);

        $report = collect(\App\Http\Controllers\HelpController::report())->keyBy('title');
        $s = $report['College admin guide'];
        $this->assertSame(['played' => 2, 'completed' => 1, 'plays' => 3], ['played' => $s['played'], 'completed' => $s['completed'], 'plays' => $s['plays']]);
        $uczRow = collect($s['by_school'])->firstWhere('code', 'UCZ');
        $this->assertSame(['users' => 2, 'played' => 2, 'completed' => 1, 'plays' => 3], collect($uczRow)->only(['users', 'played', 'completed', 'plays'])->all());
        $cckRow = collect($s['by_school'])->firstWhere('code', 'CCK');
        $this->assertSame(0, $cckRow['played']);
        $this->assertSame([['role' => 'College admin', 'played' => 2, 'completed' => 1, 'plays' => 3]], $s['by_role']->all());
        // School videos are for school admins and school result officers.
        $this->assertEqualsCanonicalizing(['school@crescent.example', 'officer@crescent.example'], collect($s['not_watched'])->pluck('email')->all());
        $this->assertSame(2, $cckRow['users']);

        $k = $report['KASU admin guide'];
        $this->assertSame([1, 1, 1], [$k['played'], $k['completed'], $k['plays']]);
        $this->assertSame([], $k['by_school']->all());
        $this->assertEqualsCanonicalizing(['admin2@kasu.edu.ng', 'officer@kasu.edu.ng'], collect($k['not_watched'])->pluck('email')->all());

        // Excel export.
        $res = $this->actingAs($this->super())->get(route('help.report.export'));
        $res->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'hr').'.xlsx';
        file_put_contents($file, $res->streamedContent());
        $book = IOFactory::load($file);
        $this->assertSame(['Summary', 'By role', 'By college', 'Not watched yet'], $book->getSheetNames());
        $this->assertStringContainsString('school@crescent.example', json_encode($book->getSheetByName('Not watched yet')->toArray()));
        unlink($file);
    }

    public function test_csp_allows_youtube_only_on_the_help_page(): void
    {
        $help = $this->actingAs($this->unity())->get(route('help.index'))->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('frame-src https://www.youtube-nocookie.com https://www.youtube.com', $help);
        $this->assertMatchesRegularExpression("#script-src 'self' 'nonce-[^']+' https://www\.youtube\.com/iframe_api https://www\.youtube\.com/s/player/#", $help);
        foreach ([route('dashboard'), route('students.index'), route('profile.edit')] as $url) {
            $csp = $this->actingAs($this->unity())->get($url)->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("frame-src 'none'", $csp, $url);
            $this->assertStringNotContainsString('youtube', $csp, $url);
        }
        $this->assertStringNotContainsString('youtube', $this->get('/login')->headers->get('Content-Security-Policy'));
    }
}
