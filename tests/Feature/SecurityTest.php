<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Mail\AccountLocked;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use App\Services\ExcelService;
use App\Services\TwoFactor;
use App\Support\Media;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    /** Signed in with the password only: no two-step code yet, no recent password confirmation. */
    protected function passwordOnly(User $user): static
    {
        return $this->actingAsFresh($user);
    }

    /** Signed in and past two-step login, but the password was not confirmed recently. */
    protected function unconfirmed(User $user, int $confirmedSecondsAgo = 100000): static
    {
        $this->actingAsFresh($user);

        return $this->withSession([TwoFactorController::SESSION_KEY => true, 'auth.password_confirmed_at' => time() - $confirmedSecondsAgo]);
    }

    protected function enable2fa(User $user): array
    {
        $secret = TwoFactor::newSecret();
        $codes = TwoFactor::enable($user, $secret);
        // enable() marks the setup code's time step as used; pretend setup was a few minutes ago.
        $user->forceFill(['two_factor_last_timestep' => (new Google2FA)->getTimestamp() - 10])->save();

        return [$secret, $codes];
    }

    protected function insertSessions(User $user, int $count): void
    {
        foreach (range(1, $count) as $i) {
            DB::table('sessions')->insert(['id' => "sess-{$user->id}-$i", 'user_id' => $user->id, 'ip_address' => '10.0.0.'.$i, 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120', 'payload' => '', 'last_activity' => time()]);
        }
    }

    // ---- 1. Two-step login -------------------------------------------------------------------

    public function test_kasu_admin_must_set_up_two_step_login_before_any_page(): void
    {
        $admin = $this->admin();
        $this->passwordOnly($admin)->get(route('dashboard'))->assertRedirect(route('two-factor.setup'));
        $this->get(route('students.index'))->assertRedirect(route('two-factor.setup'));

        $page = $this->get(route('two-factor.setup'))->assertOk()->viewData('page');
        $this->assertSame('Auth/TwoFactorSetup', $page['component']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $page['props']['qr']);

        // A wrong code does not turn it on; the right one does and gives 8 recovery codes.
        $this->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $secret = session('two_factor_setup_secret');
        $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertRedirect(route('two-factor.recovery'));
        $admin->refresh();
        $this->assertTrue($admin->hasTwoFactor());
        $this->assertCount(8, $admin->two_factor_recovery_codes);
        $codes = $this->get(route('two-factor.recovery'))->assertOk()->viewData('page')['props']['codes'];
        $this->assertCount(8, $codes);
        // Stored hashed, and the secret encrypted (never the plain value in the database).
        $this->assertTrue(Hash::check($codes[0], $admin->two_factor_recovery_codes[0]));
        $this->assertStringNotContainsString($secret, (string) DB::table('users')->where('id', $admin->id)->value('two_factor_secret'));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_two_step_code_is_asked_after_the_password_and_blocks_pages_until_entered(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable2fa($admin);
        $this->passwordOnly($admin)->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
        $this->get(route('results.index'))->assertRedirect(route('two-factor.challenge'));
        $this->get(route('two-factor.challenge'))->assertOk();

        $this->post(route('two-factor.verify'), ['code' => '123456'])->assertSessionHasErrors('code');
        $res = $this->post(route('two-factor.verify'), ['code' => (new Google2FA)->getCurrentOtp($secret)]);
        $res->assertSessionHasNoErrors();
        // A code works only once: the same code again (a replay) is refused.
        $this->flushSession();
        $this->passwordOnly($admin)->post(route('two-factor.verify'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertSessionHasErrors('code');
        $this->withSession([TwoFactorController::SESSION_KEY => true]);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_school_admin_does_not_need_two_step_login_but_may_turn_it_on(): void
    {
        $this->passwordOnly($this->unity())->get(route('dashboard'))->assertOk();
        $this->get(route('two-factor.setup'))->assertOk();
    }

    public function test_recovery_code_works_once(): void
    {
        $admin = $this->admin();
        [, $codes] = $this->enable2fa($admin);
        $this->passwordOnly($admin)->post(route('two-factor.verify'), ['recovery_code' => $codes[3]])->assertRedirect();
        $this->get(route('dashboard'))->assertOk();
        $this->assertCount(7, $admin->refresh()->two_factor_recovery_codes);

        // Same code again, in a new login: refused.
        $this->flushSession();
        $this->passwordOnly($admin)->post(route('two-factor.verify'), ['recovery_code' => $codes[3]])->assertSessionHasErrors('recovery_code');
        $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
        $this->assertTrue(AuditLog::where('action', 'user.2fa_recovery_used')->exists());
    }

    public function test_two_step_codes_are_throttled_to_five_a_minute(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable2fa($admin);
        $this->passwordOnly($admin);
        foreach (range(1, 5) as $i) {
            $this->post(route('two-factor.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        }
        // Even the right code is refused once the limit is reached.
        $this->post(route('two-factor.verify'), ['code' => (new Google2FA)->getCurrentOtp($secret)]);
        $this->assertStringContainsString('Too many attempts', session('errors')->first('code'));
        $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
    }

    public function test_super_admin_can_reset_another_users_two_step_login(): void
    {
        $admin = $this->admin();
        $this->enable2fa($admin);
        $this->insertSessions($admin, 2);
        $this->actingAs($this->admin2())->post(route('admin.users.reset-2fa', $admin))->assertForbidden();

        $this->actingAs($this->super())->post(route('admin.users.reset-2fa', $admin))->assertRedirect();
        $this->assertFalse($admin->refresh()->hasTwoFactor());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
        $log = AuditLog::where('action', 'user.2fa_reset')->where('entity_id', $admin->id)->first();
        $this->assertNotNull($log);
        $this->assertSame($this->super()->id, $log->user_id);
    }

    public function test_required_roles_cannot_turn_two_step_login_off(): void
    {
        $admin = $this->admin();
        $this->enable2fa($admin);
        $this->actingAs($admin)->delete(route('two-factor.disable'))->assertSessionHas('error');
        $this->assertTrue($admin->refresh()->hasTwoFactor());

        $school = $this->unity();
        $this->enable2fa($school);
        $this->actingAs($school)->delete(route('two-factor.disable'));
        $this->assertFalse($school->refresh()->hasTwoFactor());
    }

    public function test_two_factor_secrets_are_not_sent_to_the_users_page(): void
    {
        $this->enable2fa($this->admin());
        $users = $this->actingAs($this->super())->get(route('admin.users.index'))->assertOk()->viewData('page')['props']['users'];
        $row = collect($users)->firstWhere('email', 'admin@kasu.edu.ng');
        $this->assertArrayNotHasKey('two_factor_secret', $row);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $row);
        $this->assertNotNull($row['two_factor_confirmed_at']);
    }

    // ---- 2. Sessions --------------------------------------------------------------------------

    public function test_log_out_other_devices_needs_the_password_and_removes_their_sessions(): void
    {
        $user = $this->unity();
        $this->insertSessions($user, 3);
        $this->insertSessions($this->crescent(), 1);

        $this->actingAs($user)->post(route('profile.logout-others'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertSame(3, DB::table('sessions')->where('user_id', $user->id)->count());

        $this->post(route('profile.logout-others'), ['password' => 'password'])->assertSessionHas('success');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $this->crescent()->id)->count());
        $this->assertTrue(AuditLog::where('action', 'user.logout_other_devices')->exists());
    }

    public function test_deactivated_users_sessions_are_removed(): void
    {
        $officer = $this->user('officer@kasu.edu.ng');
        $this->insertSessions($officer, 2);
        $this->actingAs($this->super())->put(route('admin.users.update', $officer), [
            'name' => $officer->name, 'email' => $officer->email, 'role' => 'kasu_officer', 'is_active' => false,
        ])->assertSessionHasNoErrors();
        $this->assertFalse($officer->refresh()->is_active);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $officer->id)->count());

        // And an already signed-in deactivated user is logged out on the next request.
        $this->actingAs($officer)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_admin_password_reset_removes_sessions(): void
    {
        $officer = $this->user('officer@kasu.edu.ng');
        $this->insertSessions($officer, 2);
        $this->actingAs($this->super())->post(route('admin.users.reset', $officer))->assertSessionHas('credentials');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $officer->id)->count());

        $school = $this->unity();
        $this->insertSessions($school, 1);
        $this->actingAs($this->admin())->post(route('admin.schools.reset', $school->school_id));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $school->id)->count());
    }

    public function test_account_page_lists_two_factor_status_and_sessions(): void
    {
        $props = $this->actingAs($this->unity())->get(route('profile.edit'))->assertOk()->viewData('page')['props'];
        $this->assertFalse($props['twoFactor']['enabled']);
        $this->assertFalse($props['twoFactor']['required']);
        $this->assertIsArray($props['sessions']);
        $this->assertSame('Chrome on Windows', \App\Http\Controllers\ProfileController::device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36'));
    }

    // ---- 3. Password confirmation -------------------------------------------------------------

    public function test_password_confirmation_is_required_for_approve_amend_and_settings(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        $requests = [
            ['post', route('approvals.approve'), $scope],
            ['post', route('approvals.return'), $scope + ['reason' => 'x']],
            ['post', route('amendments.store'), ['reason' => 'x']],
            ['post', route('admin.settings.update'), ['university' => 'x']],
            ['put', route('admin.grading.classes'), []],
        ];

        $admin = $this->admin();
        foreach ($requests as [$method, $url, $data]) {
            $this->unconfirmed($admin)->$method($url, $data, ['X-Inertia' => 'true'])
                ->assertStatus(303)->assertSessionHasErrors('confirm_password');
        }
        $this->assertFalse(AuditLog::where('action', 'like', 'batch.%')->exists());

        // After confirming (the layout's modal sends JSON), the same action goes through.
        $this->postJson(route('password.confirm'), ['password' => 'password'])->assertOk()->assertJson(['confirmed' => true]);
        $this->post(route('admin.settings.update'), ['university' => 'Kaduna State University'], ['X-Inertia' => 'true'])
            ->assertSessionDoesntHaveErrors('confirm_password');

        // The window is 15 minutes.
        $this->unconfirmed($admin, 901)->post(route('approvals.approve'), $scope)->assertSessionHasErrors('confirm_password');
        $this->unconfirmed($admin, 600)->post(route('approvals.approve'), $scope)->assertSessionDoesntHaveErrors('confirm_password');
    }

    public function test_wrong_password_does_not_confirm(): void
    {
        $this->unconfirmed($this->admin())->postJson(route('password.confirm'), ['password' => 'nope'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->post(route('approvals.approve'), $this->scope('UCZ', 2025, 2, 2))->assertSessionHasErrors('confirm_password');
    }

    public function test_sensitive_user_and_curriculum_changes_need_confirmation(): void
    {
        $super = $this->super();
        $this->unconfirmed($super)->post(route('admin.users.store'), ['name' => 'X', 'email' => 'x@kasu.edu.ng', 'role' => 'kasu_officer'])->assertSessionHasErrors('confirm_password');
        $this->assertFalse(User::where('email', 'x@kasu.edu.ng')->exists());
        $c = $this->curriculum('DPE 2024 Curriculum');
        $this->unconfirmed($this->admin())->post(route('admin.curricula.copy', $c), ['name' => 'Copy'])->assertSessionHasErrors('confirm_password');
        $this->unconfirmed($this->admin())->post(route('scores.double.resolve'), [])->assertSessionHasErrors('confirm_password');
    }

    public function test_full_page_confirmation_returns_to_the_intended_page(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put('kasu-results/2026-12-21-01-30-00.zip', 'PK-zip');
        $file = 'kasu-results/2026-12-21-01-30-00.zip';
        $url = route('admin.backups.download', ['file' => $file]);

        $this->unconfirmed($this->super())->get($url)->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm'), ['password' => 'password'])->assertRedirect($url);
        $res = $this->get($url)->assertOk();
        $this->assertSame('application/zip', $res->headers->get('Content-Type'));
        $this->assertTrue(AuditLog::where('action', 'backup.downloaded')->exists());
    }

    // ---- 4. Passwords and accounts ------------------------------------------------------------

    public function test_password_rules_apply_to_the_forced_change(): void
    {
        $u = $this->unity();
        $u->forceFill(['must_change_password' => true])->save();
        foreach (['short1', 'onlyletterspassword', '1234567890123'] as $bad) {
            $this->actingAs($u)->put(route('password.force.update'), ['password' => $bad, 'password_confirmation' => $bad])->assertSessionHasErrors('password');
        }
        $this->put(route('password.force.update'), ['password' => 'Kaduna2026x', 'password_confirmation' => 'Kaduna2026x'])->assertRedirect(route('dashboard'));
        $this->assertFalse($u->refresh()->must_change_password);
    }

    public function test_seeded_super_admin_must_change_password(): void
    {
        $this->assertTrue(User::where('email', 'superadmin@kasu.edu.ng')->value('must_change_password'));
    }

    public function test_reset_link_message_does_not_reveal_whether_the_email_exists(): void
    {
        $known = $this->post(route('password.email'), ['email' => 'school@unitycollege.example']);
        $unknown = $this->post(route('password.email'), ['email' => 'nobody@nowhere.example']);
        $known->assertSessionHas('status', PasswordResetLinkController::MESSAGE)->assertSessionHasNoErrors();
        $unknown->assertSessionHas('status', PasswordResetLinkController::MESSAGE)->assertSessionHasNoErrors();
    }

    public function test_login_failure_message_is_the_same_for_unknown_email_and_wrong_password(): void
    {
        $a = $this->post('/login', ['email' => 'school@unitycollege.example', 'password' => 'wrong-one'])->assertSessionHasErrors('email');
        $msgA = session('errors')->first('email');
        $this->post('/login', ['email' => 'nobody@nowhere.example', 'password' => 'wrong-one'])->assertSessionHasErrors('email');
        $this->assertSame($msgA, session('errors')->first('email'));
    }

    public function test_demo_seeder_refuses_to_run_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->app->make(DemoSeeder::class)->setContainer($this->app)->run();
            $this->fail('DemoSeeder ran in production.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        }
    }

    // ---- 5. Failed logins and alerts ----------------------------------------------------------

    public function test_logins_and_failures_are_audit_logged_without_the_password(): void
    {
        $this->post('/login', ['email' => 'school@unitycollege.example', 'password' => 'Secret-Wrong-123'], ['User-Agent' => 'TestBrowser/1.0']);
        $fail = AuditLog::where('action', 'auth.failed')->latest('id')->first();
        $this->assertSame('school@unitycollege.example', $fail->after['email']);
        $this->assertSame('127.0.0.1', $fail->after['ip']);
        $this->assertSame('TestBrowser/1.0', $fail->after['user_agent']);
        $this->assertStringNotContainsString('Secret-Wrong-123', json_encode(AuditLog::all()->toArray()));

        $this->post('/login', ['email' => 'school@unitycollege.example', 'password' => 'password'], ['User-Agent' => 'TestBrowser/1.0']);
        $this->assertAuthenticated();
        $ok = AuditLog::where('action', 'auth.login')->latest('id')->first();
        $this->assertSame($this->unity()->id, $ok->user_id);
        $this->assertSame('TestBrowser/1.0', $ok->after['user_agent']);
    }

    public function test_account_locks_after_ten_failures_and_alerts_super_admins_once(): void
    {
        Mail::fake();
        $u = $this->unity();
        $key = 'user:'.$u->id.'|127.0.0.1';
        foreach (range(1, 10) as $i) {
            RateLimiter::clear($key); // past Laravel's own 5-a-minute limit, to reach 10
            $this->post('/login', ['email' => $u->email, 'password' => 'wrong-'.$i]);
        }
        $this->assertTrue($u->refresh()->isLocked());
        $this->assertSame('Too many attempts. Try again later.', session('errors')->first('email'));
        Mail::assertSent(AccountLocked::class, 1);
        Mail::assertSent(AccountLocked::class, fn ($m) => $m->hasTo('superadmin@kasu.edu.ng'));

        // Even the right password is refused while locked; more failures send no more mail.
        RateLimiter::clear($key);
        $this->post('/login', ['email' => $u->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        RateLimiter::clear($key);
        $this->post('/login', ['email' => $u->email, 'password' => 'wrong-again']);
        Mail::assertSent(AccountLocked::class, 1);
        $this->assertTrue(AuditLog::where('action', 'auth.account_locked')->where('entity_id', $u->id)->exists());

        // After 30 minutes the account works again.
        $this->travel(31)->minutes();
        RateLimiter::clear($key);
        $this->post('/login', ['email' => $u->email, 'password' => 'password']);
        $this->assertAuthenticated();
    }

    public function test_lockout_event_is_audit_logged(): void
    {
        foreach (range(1, 6) as $i) {
            $this->post('/login', ['email' => 'school@crescent.example', 'password' => 'wrong-'.$i]);
        }
        $this->assertTrue(AuditLog::where('action', 'auth.lockout')->exists());
    }

    // ---- 6. Security headers ------------------------------------------------------------------

    public function test_security_headers_and_csp_nonce_are_present(): void
    {
        $res = $this->get('/login')->assertOk();
        $res->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeaderMissing('Strict-Transport-Security');
        $csp = $res->headers->get('Content-Security-Policy');
        foreach (["default-src 'self'", "img-src 'self' data: blob:", "style-src 'self' 'unsafe-inline'", "connect-src 'self'", "frame-ancestors 'none'", "form-action 'self'", "base-uri 'self'"] as $part) {
            $this->assertStringContainsString($part, $csp);
        }
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9+\/=_-]+)'/", $csp);
        preg_match("/'nonce-([^']+)'/", $csp, $m);
        // The Ziggy routes script carries the same nonce; no inline script without it.
        $this->assertStringContainsString('nonce="'.$m[1].'"', $res->getContent());
        $this->assertSame(substr_count($res->getContent(), '<script'), substr_count($res->getContent(), 'nonce="'.$m[1].'"'));
        $this->assertStringNotContainsString('localhost:5173', $csp); // testing, not local

        // A new nonce on every request.
        preg_match("/'nonce-([^']+)'/", $this->get('/login')->headers->get('Content-Security-Policy'), $m2);
        $this->assertNotSame($m[1], $m2[1]);
    }

    public function test_hsts_in_production_and_vite_dev_server_only_when_local(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->get('/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        $this->app->detectEnvironment(fn () => 'local');
        $csp = $this->get('/login')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('http://localhost:5173', $csp);
        $this->assertStringContainsString('ws://localhost:5173', $csp);
    }

    // ---- 7. Uploads and downloads -------------------------------------------------------------

    public function test_uploaded_images_are_re_encoded(): void
    {
        // A real PNG with a script appended: the stored file is a clean re-encoded PNG.
        $tmp = tempnam(sys_get_temp_dir(), 'img');
        $img = imagecreatetruecolor(40, 20);
        imagepng($img, $tmp);
        file_put_contents($tmp, '<?php echo "pwned"; ?><script>alert(1)</script>', FILE_APPEND);
        $file = new UploadedFile($tmp, 'sig.png', 'image/png', null, true);
        [$bytes, $ext] = Media::reencode($file, 'signature');
        $this->assertSame('png', $ext);
        $this->assertStringNotContainsString('<?php', $bytes);
        $this->assertStringNotContainsString('<script>', $bytes);
        $this->assertNotFalse(imagecreatefromstring($bytes));

        // Not an image at all: refused.
        $fake = UploadedFile::fake()->createWithContent('x.png', '<html><script>alert(1)</script></html>');
        $this->expectException(ValidationException::class);
        Media::reencode($fake, 'signature');
    }

    public function test_media_responses_send_nosniff_and_reject_traversal(): void
    {
        $img = UploadedFile::fake()->image('a.png');
        Storage::disk('public')->put('signatures/a.png', file_get_contents($img->getRealPath()));
        $this->get('/media/signatures/a.png')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/media/../.env')->assertNotFound();
        $this->get('/media/signatures/../../.env')->assertNotFound();
        $this->get('/media/uploads/x.xlsx')->assertNotFound();
    }

    public function test_old_uploaded_excel_files_are_deleted_after_30_days(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/old.xlsx', 'x');
        Storage::disk('local')->put('uploads/new.xlsx', 'x');
        touch(Storage::disk('local')->path('uploads/old.xlsx'), now()->subDays(31)->getTimestamp());
        $this->artisan('uploads:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing('uploads/old.xlsx');
        Storage::disk('local')->assertExists('uploads/new.xlsx');
    }

    public function test_excel_formula_cells_are_neutralised(): void
    {
        $book = ExcelService::table(['Name', 'Score', 'Phone', 'Note'], [
            ['=HYPERLINK("http://x","y")', 75, '08031234567', '+1 call'],
            ['@SUM(A1)', '12.5', '-3', "\tTabbed"],
        ]);
        $sheet = $book->getActiveSheet();
        $this->assertSame('\'=HYPERLINK("http://x","y")', $sheet->getCell('A2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
        $this->assertSame(75, $sheet->getCell('B2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('B2')->getDataType());
        $this->assertSame('08031234567', $sheet->getCell('C2')->getValue());
        $this->assertSame("'+1 call", $sheet->getCell('D2')->getValue());
        $this->assertSame("'@SUM(A1)", $sheet->getCell('A3')->getValue());
        $this->assertSame(12.5, $sheet->getCell('B3')->getValue());
        $this->assertSame(-3, $sheet->getCell('C3')->getValue()); // a number stays a number
        $this->assertSame("'\tTabbed", $sheet->getCell('D3')->getValue());
    }

    public function test_student_named_like_a_formula_is_text_in_the_downloaded_sheet(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        $student = Student::where('school_id', $scope['school_id'])->where('programme_id', $scope['programme_id'])
            ->whereHas('registrations', fn ($q) => $q->where('academic_session_id', $scope['session_id'])->where('semester', 2))->firstOrFail();
        $student->update(['surname' => '=HYPERLINK("http://x","y")']);

        $res = $this->actingAs($this->admin())->get(route('scores.template', ['type' => 'semester'] + $scope))->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        file_put_contents($tmp, $res->streamedContent());
        $sheet = IOFactory::load($tmp)->getActiveSheet();
        $found = false;
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $v = (string) $cell->getValue();
                $this->assertFalse($cell->isFormula(), 'No cell may be a formula: '.$v);
                if (str_contains($v, 'HYPERLINK')) {
                    $this->assertStringStartsWith("'=", $v);
                    $found = true;
                }
            }
        }
        @unlink($tmp);
        $this->assertTrue($found);
    }

    // ---- 8. Rate limits -----------------------------------------------------------------------

    public function test_verify_is_limited_to_30_a_minute(): void
    {
        foreach (range(1, 30) as $i) {
            $this->assertNotSame(429, $this->get('/verify/not-a-real-token')->status());
        }
        $this->get('/verify/not-a-real-token')->assertStatus(429);
    }

    public function test_score_saves_are_limited_per_user(): void
    {
        $route = collect(app('router')->getRoutes())->first(fn ($r) => $r->getName() === 'scores.save');
        $this->assertContains('throttle:uploads', $route->middleware());
        $media = collect(app('router')->getRoutes())->first(fn ($r) => $r->getName() === 'media');
        $this->assertContains('throttle:media', $media->middleware());
    }

    // ---- 9. Audit log cannot be changed -------------------------------------------------------

    public function test_audit_log_entries_cannot_be_updated_or_deleted(): void
    {
        $log = AuditLog::record('test.entry', 'test', 1);
        try {
            $log->update(['action' => 'changed']);
            $this->fail('Update was allowed.');
        } catch (\LogicException $e) {
        }
        try {
            $log->delete();
            $this->fail('Delete was allowed.');
        } catch (\LogicException $e) {
        }
        $this->assertSame('test.entry', AuditLog::find($log->id)->action);
    }

    // ---- 10. Backups --------------------------------------------------------------------------

    public function test_backups_page_is_for_the_super_admin_only(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put('kasu-results/2026-12-21-01-30-00.zip', 'PK');
        $props = $this->actingAs($this->super())->get(route('admin.backups.index'))->assertOk()->viewData('page')['props'];
        $this->assertCount(1, $props['backups']);
        $this->actingAs($this->admin())->get(route('admin.backups.index'))->assertForbidden();
        $this->actingAs($this->super())->get(route('admin.backups.download', ['file' => '../../.env']))->assertNotFound();
    }

    public function test_backup_is_scheduled_daily_at_0130_to_the_backups_disk(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $backup = $events->first(fn ($e) => str_contains($e->command, 'backup:run'));
        $this->assertNotNull($backup);
        $this->assertSame('30 1 * * *', $backup->expression);
        $this->assertTrue($events->contains(fn ($e) => str_contains($e->command, 'uploads:prune')));
        $this->assertSame(['backups'], config('backup.backup.destination.disks'));
        $this->assertSame(storage_path('app/backups'), config('filesystems.disks.backups.root'));
        $this->assertSame(14, config('backup.cleanup.default_strategy.keep_daily_backups_for_days'));
        $this->assertSame(8, config('backup.cleanup.default_strategy.keep_weekly_backups_for_weeks'));
    }

    public function test_failed_backup_emails_the_super_admins(): void
    {
        Mail::fake();
        event(new \Spatie\Backup\Events\BackupHasFailed(new \Exception('disk full')));
        Mail::assertSent(\App\Mail\BackupFailed::class, fn ($m) => $m->hasTo('superadmin@kasu.edu.ng'));
    }

    // ---- 11. Production check -----------------------------------------------------------------

    public function test_security_check_reports_failures_in_a_test_environment(): void
    {
        Http::fake(['*' => Http::response('Not found', 404)]);
        Process::fake(['*' => Process::result('No security vulnerability advisories found.')]);
        $this->artisan('app:security-check')
            ->expectsOutputToContain('FAIL  APP_ENV is production')
            ->expectsOutputToContain('PASS  APP_KEY is set')
            ->expectsOutputToContain('PASS  public/ is the document root')
            ->expectsOutputToContain('FAIL  Demo users absent')
            ->expectsOutputToContain('FAIL  Super admin has two-step login')
            ->expectsOutputToContain('PASS  composer audit is clean')
            ->assertFailed();
    }

    public function test_security_check_detects_an_exposed_env_file(): void
    {
        Http::fake(['*/.env' => Http::response("APP_KEY=base64:abc\n", 200), '*' => Http::response('', 404)]);
        $this->artisan('app:security-check', ['--skip-composer' => true])
            ->expectsOutputToContain('FAIL  public/ is the document root')
            ->assertFailed();
    }

    public function test_security_check_passes_a_hardened_install(): void
    {
        config(['app.debug' => false, 'app.url' => 'https://results.kasu.edu.ng', 'session.secure' => true]);
        $this->app->detectEnvironment(fn () => 'production');
        User::whereIn('email', \App\Console\Commands\SecurityCheck::DEMO_EMAILS)->get()->each(fn ($u) => DB::table('users')->where('id', $u->id)->delete());
        $super = User::where('email', 'superadmin@kasu.edu.ng')->first();
        $super->forceFill(['password' => 'Strong-Pass-2026'])->save();
        $this->enable2fa($super);
        Storage::fake('backups');
        Storage::disk('backups')->put('kasu-results/latest.zip', 'PK');
        Http::fake(['*' => Http::response('', 404)]);
        Process::fake(['*' => Process::result('No security vulnerability advisories found.')]);

        $this->artisan('app:security-check')->expectsOutputToContain('All checks passed.')->assertSuccessful();
    }

    // ---- Ownership (existing protection still holds) ------------------------------------------

    public function test_school_cannot_open_another_schools_student_results_or_scores(): void
    {
        $crescentStudent = Student::where('school_id', $this->crescent()->school_id)->firstOrFail();
        $this->actingAs($this->unity())->get(route('students.show', $crescentStudent))->assertForbidden();
        // A school's own school_id is forced on every class query: asking for another school's class
        // shows nothing of that school.
        $scope = $this->scope('CCK', 2025, 1, 1);
        foreach (['results.index', 'scores.broadsheet'] as $r) {
            $html = $this->actingAs($this->unity())->get(route($r, $scope))->getContent();
            $this->assertStringNotContainsString($crescentStudent->reg_no, $html);
        }
    }
}
