<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\School;
use App\Models\Setting;
use App\Models\Signatory;
use App\Support\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Uploaded images are served by /media, never through the public/storage symlink. */
class MediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo(); // fakes the public disk
    }

    protected function signatoryPayload(array $extra = []): array
    {
        return $extra + ['name' => 'Registrar Name', 'title' => 'Registrar', 'position' => 'center', 'sort' => 3];
    }

    /** Path of a media URL, for the test client. */
    protected function local(string $url): string
    {
        return parse_url($url, PHP_URL_PATH);
    }

    public function test_uploading_a_signature_stores_it_and_returns_a_working_media_url(): void
    {
        $s = AcademicSession::byYear(2025);
        $this->actingAs($this->admin())->post(route('admin.signatories.store', $s), $this->signatoryPayload(['signature' => UploadedFile::fake()->image('sig.png', 200, 60)]))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $sig = Signatory::where('name', 'Registrar Name')->firstOrFail();
        $this->assertStringStartsWith('signatures/', $sig->signature_path);
        Storage::disk('public')->assertExists($sig->signature_path);

        $res = $this->actingAs($this->admin())->get(route('admin.signatories.index', ['session_id' => $s->id]));
        $row = collect($res->viewData('page')['props']['signatories'])->firstWhere('id', $sig->id);
        $this->assertSame(route('media', ['path' => $sig->signature_path]), $row['signature_url']);
        $this->assertStringNotContainsString('/storage/', $row['signature_url']);
        $this->assertFalse($row['signature_missing']);

        $img = $this->get($this->local($row['signature_url']));
        $img->assertOk();
        $this->assertSame('image/png', $img->headers->get('Content-Type'));
        $this->assertStringContainsString('max-age=', $img->headers->get('Cache-Control'));
        // Images are public, like the symlinked folder was (the login page shows the logo).
        auth()->logout();
        $this->get($this->local($row['signature_url']))->assertOk();
    }

    public function test_editing_a_signatory_replaces_the_image(): void
    {
        $s = AcademicSession::byYear(2025);
        $this->actingAs($this->admin())->post(route('admin.signatories.store', $s), $this->signatoryPayload(['signature' => UploadedFile::fake()->image('old.png', 200, 60)]));
        $sig = Signatory::where('name', 'Registrar Name')->firstOrFail();
        $old = $sig->signature_path;

        $this->actingAs($this->admin())->post(route('admin.signatories.update', $sig), $this->signatoryPayload(['title' => 'Registrar (acting)', 'signature' => UploadedFile::fake()->image('new.jpg', 240, 80)]))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $sig->refresh();
        $this->assertNotSame($old, $sig->signature_path);
        $this->assertSame('Registrar (acting)', $sig->title);
        Storage::disk('public')->assertExists($sig->signature_path);
        $img = $this->get($this->local(route('media', ['path' => $sig->signature_path])));
        $img->assertOk();
        $this->assertSame('image/jpeg', $img->headers->get('Content-Type'));

        // Editing without a new file keeps the image.
        $this->actingAs($this->admin())->post(route('admin.signatories.update', $sig), $this->signatoryPayload(['name' => 'Registrar Renamed']))->assertSessionHas('success');
        $this->assertSame($sig->signature_path, $sig->fresh()->signature_path);
    }

    public function test_media_rejects_traversal_and_other_folders(): void
    {
        Storage::disk('public')->put('uploads/secret.png', 'x');
        Storage::disk('public')->put('signatures/ok.txt', 'not an image');
        foreach ([
            '/media/../.env', '/media/%2e%2e/.env', '/media/signatures/../../.env', '/media/signatures/%2e%2e/%2e%2e/.env',
            '/media/signatures/..%2F..%2F.env', '/media/.env', '/media/uploads/secret.png', '/media/storage/app/public/signatures/x.png',
            '/media/signatures', '/media/signatures/', '/media/signatures/missing.png', '/media/signatures/ok.txt',
        ] as $url) {
            $this->get($url)->assertNotFound();
        }
        // Backslashes cannot even form a URL; the path check refuses them anyway.
        foreach (['signatures\\..\\.env', '../.env', 'signatures/../.env', 'uploads/x.png', 'signatures', 'signatures//x.png', '0', ''] as $p) {
            $this->assertFalse(Media::allowed($p), $p);
        }
        $this->assertTrue(Media::allowed('signatures/abc.png'));
    }

    public function test_a_missing_signature_file_is_flagged_instead_of_blank(): void
    {
        $s = AcademicSession::byYear(2025);
        $sig = Signatory::create(['academic_session_id' => $s->id, 'name' => 'Lost File', 'title' => 'Registrar', 'position' => 'left', 'sort' => 9, 'signature_path' => 'signatures/gone.png']);
        $broken = Signatory::create(['academic_session_id' => $s->id, 'name' => 'Broken Path', 'title' => 'Registrar', 'position' => 'left', 'sort' => 10, 'signature_path' => '0']);
        $props = $this->actingAs($this->admin())->get(route('admin.signatories.index', ['session_id' => $s->id]))->viewData('page')['props']['signatories'];
        foreach ([$sig, $broken] as $x) {
            $row = collect($props)->firstWhere('id', $x->id);
            $this->assertNull($row['signature_url']);
            $this->assertTrue($row['signature_missing']);
        }
    }

    public function test_a_failed_write_is_reported_instead_of_saving_an_empty_path(): void
    {
        // Point the public disk at a folder that cannot be created (a path under a regular file).
        $blocker = tempnam(sys_get_temp_dir(), 'media');
        config(['filesystems.disks.public' => ['driver' => 'local', 'root' => $blocker.'/sub', 'throw' => false]]);
        Storage::forgetDisk('public');
        $s = AcademicSession::byYear(2025);
        $this->actingAs($this->admin())->post(route('admin.signatories.store', $s), $this->signatoryPayload(['signature' => UploadedFile::fake()->image('sig.png')]))
            ->assertSessionHasErrors('signature');
        $this->assertFalse(Signatory::where('name', 'Registrar Name')->exists());
        @unlink($blocker);
    }

    public function test_signature_appears_on_the_results_page_and_in_the_pdf(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        $res = $this->actingAs($this->admin())->get(route('results.index', $scope + ['view' => 'broadsheet']))->assertOk();
        $sigs = $res->viewData('page')['props']['result']['signatories'];
        $this->assertCount(2, $sigs);
        foreach ($sigs as $s) {
            $this->assertStringContainsString('/media/signatures/', $s['signature_url']);
            $this->assertArrayNotHasKey('signature_path', $s);
            $this->get($this->local($s['signature_url']))->assertOk()->assertHeader('Content-Type', 'image/png');
        }
        $this->actingAs($this->admin())->get(route('results.pdf', $scope + ['view' => 'broadsheet', 'download' => 1]))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_logos_use_the_media_route(): void
    {
        $base = Setting::allValues();
        $this->actingAs($this->admin())->post(route('admin.settings.update'), array_merge($base, ['double_entry_required' => false, 'school_sees_sem4_before_approval' => false, 'logo' => UploadedFile::fake()->image('logo.png')]))->assertSessionHas('success');
        $logo = $this->actingAs($this->admin())->get(route('dashboard'))->viewData('page')['props']['app']['logo'];
        $this->assertStringContainsString('/media/branding/', $logo);
        $this->get($this->local($logo))->assertOk();

        $this->actingAs($this->unity())->post(route('school.profile.update'), ['email' => 'info@unitycollege.example', 'logo' => UploadedFile::fake()->image('school.png')])->assertSessionHas('success');
        $url = $this->actingAs($this->unity())->get(route('school.profile'))->viewData('page')['props']['school']['logo_url'];
        $this->assertStringContainsString('/media/school-logos/', $url);
        $this->get($this->local($url))->assertOk();
        $this->assertNotNull(School::where('code', 'UCZ')->value('logo_path'));
    }
}
