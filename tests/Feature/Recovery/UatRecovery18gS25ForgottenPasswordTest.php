<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Mail\PasswordResetEmail;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Admin\StaffAccountService;
use App\Services\Auth\PasswordResetService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * OWN-2026-024 S0.25 (Owner "Sửa tiếp", 2026-12-24, relayed) — a user who forgot the password can set a new one.
 */
#[Group('uat-recovery-18')]
final class UatRecovery18gS25ForgottenPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'Old-pass-11!';

    private const NEW = 'New-pass-22!';

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $e): void {
            $context = array_map(fn ($v) => $v instanceof Throwable ? $v->getMessage() : $v, $e->context);
            $this->logged[] = $e->message . ' ' . json_encode($context);
        });
    }

    public function test_the_whole_way_through_the_web_pages(): void
    {
        $user = $this->user('an@example.com');

        $this->get('/login')->assertOk()->assertSee(route('password.reset'), false);
        $this->get('/password/reset')->assertOk()->assertSee('Send Password Reset Link');
        $this->submit('/password/reset', ['email' => 'an@example.com'])->assertRedirect(route('password.reset'))->assertSessionHas('success');

        [$token, $email, $url] = $this->mailedLink($user);
        $this->assertSame('an@example.com', $email);
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/') . '/password/reset/new#', $url, 'What follows the # reaches no server.');

        $this->get('/password/reset/new')->assertOk()->assertSee('Choose a new password');
        $this->submit('/password/reset/new', $this->form($email, $token))->assertRedirect(route('login'))->assertSessionHas('success');

        $this->assertGuest();
        $this->submit('/login', ['email' => $email, 'password' => self::OLD])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->submit('/login', ['email' => $email, 'password' => self::NEW])->assertRedirect('/app/today');
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_whole_way_through_the_api(): void
    {
        $user = $this->user('an@example.com');
        $this->postJson('/api/auth/password/reset', ['email' => $user->email])->assertOk();
        [$token] = $this->mailedLink($user);

        $this->postJson('/api/auth/password/reset/check-token', ['email' => $user->email, 'token' => $token])->assertOk()->assertJsonPath('valid', true);
        $this->postJson('/api/auth/password/reset/confirm', $this->form($user->email, $token))->assertOk()->assertJsonPath('status', 'success');
        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::NEW])->assertOk();
    }

    public function test_every_address_gets_the_same_answer(): void
    {
        $known = $this->user('an@example.com');
        $this->user('off@example.com', active: false);
        $this->user('gone@example.com')->delete();
        $addresses = ['an@example.com', 'none@example.com', 'off@example.com', 'gone@example.com'];

        $api = $web = $check = $confirm = $webConfirm = [];
        foreach ($addresses as $email) {
            $api[] = $this->seen($this->postJson('/api/auth/password/reset', ['email' => $email]));
            $web[] = $this->seen($this->submit('/password/reset', ['email' => $email]));
        }
        foreach ($addresses as $email) {
            $check[] = $this->seen($this->postJson('/api/auth/password/reset/check-token', ['email' => $email, 'token' => 'guess']));
            $confirm[] = $this->seen($this->postJson('/api/auth/password/reset/confirm', $this->form($email, 'guess')));
            $webConfirm[] = $this->seen($this->submit('/password/reset/new', $this->form($email, 'guess')));
        }

        $this->assertStringStartsWith('200 ', $api[0]);
        $this->assertStringStartsWith('302 ', $web[0]);
        $this->assertStringStartsWith('200 ', $check[0]);
        $this->assertStringStartsWith('400 ', $confirm[0]);
        foreach ([$api, $web, $check, $confirm, $webConfirm] as $answers) {
            $this->assertCount(1, array_unique($answers), implode("\n", $answers));
        }

        // Only the active account was written to (the second request within a minute sends nothing more).
        Mail::assertSentCount(1);
        Mail::assertSent(PasswordResetEmail::class, fn ($m) => $m->hasTo($known->email));
        $this->assertSame(['an@example.com'], DB::table('password_reset_tokens')->pluck('email')->all());
    }

    public function test_the_answer_is_ready_before_anything_is_looked_up_or_sent(): void
    {
        $this->user('an@example.com');
        $kernel = $this->app->make(Kernel::class);
        $request = Request::create('/api/auth/password/reset', 'POST', ['email' => 'an@example.com']);

        $response = $kernel->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        Mail::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);

        $kernel->terminate($request, $response);
        Mail::assertSentCount(1);
    }

    public function test_made_up_links_never_wait_on_the_account(): void
    {
        $user = $this->user('an@example.com');
        Password::createToken($user);
        $transactions = 0;
        Event::listen(TransactionBeginning::class, function () use (&$transactions): void {
            $transactions++;
        });

        $this->assertFalse(app(PasswordResetService::class)->reset($user->email, 'made-up', self::NEW, request()));
        $this->assertSame(0, $transactions, 'A lock on an existing account makes parallel guesses queue, which tells it apart (review F1).');
        $this->assertTrue(app(PasswordResetService::class)->reset($user->email, Password::createToken($user), self::NEW, request()));
        $this->assertSame(1, $transactions);
    }

    public function test_a_database_fault_looks_the_same_for_every_address(): void
    {
        $this->user('an@example.com');
        config(['auth.passwords.users.table' => 'no_such_table']);
        foreach (['an@example.com', 'none@example.com'] as $email) {
            $this->postJson('/api/auth/password/reset/check-token', ['email' => $email, 'token' => 'x'])->assertOk()->assertJsonPath('valid', false);
            $this->postJson('/api/auth/password/reset/confirm', $this->form($email, 'x'))->assertStatus(400);
        }
        $this->assertStringContainsString('could not be checked', implode("\n", $this->logged));
        $this->assertStringNotContainsString('an@example.com', implode("\n", $this->logged));
    }

    public function test_a_guess_takes_as_long_for_an_unknown_address(): void
    {
        $service = app(PasswordResetService::class);
        foreach ([fn () => $service->linkIsValid('none@example.com', 'x'), fn () => $service->reset('none@example.com', 'x', self::NEW, request())] as $call) {
            $start = microtime(true);
            $this->assertFalse($call());
            $this->assertGreaterThan(0.55, microtime(true) - $start);
        }
    }

    public function test_a_failing_mail_server_does_not_show_in_the_answer_or_leak_into_the_log(): void
    {
        $this->user('an@example.com');
        Mail::shouldReceive('to')->andThrow(new RuntimeException('refused for an@example.com SECRET-LINK'));

        $this->postJson('/api/auth/password/reset', ['email' => 'an@example.com'])->assertOk()->assertJsonPath('status', 'success');
        $this->assertStringContainsString('Password reset link could not be sent', implode("\n", $this->logged));
        $this->assertStringNotContainsString('SECRET-LINK', implode("\n", $this->logged));
        $this->assertStringNotContainsString('an@example.com', implode("\n", $this->logged));
    }

    public function test_a_link_works_once_expires_and_is_replaced_by_a_newer_one(): void
    {
        $user = $this->user('an@example.com');

        $used = Password::createToken($user);
        $this->confirm($user, $used)->assertOk();
        $this->confirm($user, $used, 'Third-pass-33!')->assertStatus(400);
        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));

        $late = Password::createToken($user);
        $this->travel(61)->minutes();
        $this->postJson('/api/auth/password/reset/check-token', ['email' => $user->email, 'token' => $late])->assertJsonPath('valid', false);
        $this->confirm($user, $late, 'Third-pass-33!')->assertStatus(400);

        $first = Password::createToken($user);
        $second = Password::createToken($user);
        $this->travel(59)->minutes();
        $this->confirm($user, $first, 'Third-pass-33!')->assertStatus(400);
        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
        $this->confirm($user, $second, 'Third-pass-33!')->assertOk();
        $this->assertTrue(Hash::check('Third-pass-33!', $user->fresh()->password));
    }

    public function test_a_link_changes_only_the_account_it_was_sent_to(): void
    {
        $a = $this->user('an@example.com');
        $b = $this->user('binh@example.com');
        $this->assertNotSame($a->tenant_id, $b->tenant_id);
        $token = Password::createToken($a);
        Password::createToken($b);

        $this->confirm($b, $token)->assertStatus(400);
        $this->assertTrue(Hash::check(self::OLD, $b->fresh()->password));

        $keep = $b->createToken('b')->accessToken;
        $before = $b->fresh()->getAttributes();
        $this->confirm($a, $token)->assertOk();
        $this->assertSame($before, $b->fresh()->getAttributes());
        $this->assertNotNull($keep->fresh());
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $b->email)->count());
        $this->assertSame((string) $a->tenant_id, (string) $a->fresh()->tenant_id);
    }

    public function test_an_account_deactivated_after_the_link_was_sent_stays_closed(): void
    {
        $user = $this->user('an@example.com');
        $token = Password::createToken($user);
        $user->forceFill(['is_active' => false])->save();

        $this->confirm($user, $token)->assertStatus(400);
        $this->submit('/password/reset/new', $this->form($user->email, $token))->assertRedirect(route('password.reset.new'))->assertSessionHasErrors('token');
        $this->assertTrue(Hash::check(self::OLD, $user->fresh()->password));
        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_an_account_deactivated_while_the_link_is_being_used_stays_closed(): void
    {
        $user = $this->user('an@example.com');
        $token = Password::createToken($user);
        Event::listen(TransactionBeginning::class, fn () => DB::table('users')->where('id', $user->id)->update(['is_active' => false]));

        $this->assertFalse(app(PasswordResetService::class)->reset($user->email, $token, self::NEW, request()));
        $this->assertTrue(Hash::check(self::OLD, $user->fresh()->password));
    }

    public function test_the_password_rules_apply_and_a_refused_password_leaves_the_link_usable(): void
    {
        $user = $this->user('an@example.com');
        $token = Password::createToken($user);

        foreach (['Ab1!', 'lowercase-11!', 'UPPERCASE-11!', 'No-numbers-here!', 'NoSymbols11'] as $weak) {
            $this->confirm($user, $token, $weak)->assertStatus(422);
        }
        $this->postJson('/api/auth/password/reset/confirm', ['password_confirmation' => 'Other-pass-1!'] + $this->form($user->email, $token))->assertStatus(422);
        $this->submit('/password/reset/new', $this->form($user->email, $token, 'weak'))
            ->assertRedirect('/password/reset/new')->assertSessionHasErrors('password');
        $this->assertStringNotContainsString($token, json_encode(session()->all()), 'The link must not be kept in the session.');
        $this->assertTrue(Hash::check(self::OLD, $user->fresh()->password));

        $this->confirm($user, $token)->assertOk();
    }

    public function test_a_password_known_from_a_leak_is_refused(): void
    {
        $user = $this->user('an@example.com');
        Http::swap(new HttpFactory());
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr(strtoupper(sha1(self::NEW)), 5) . ':42')]);

        $this->confirm($user, Password::createToken($user))->assertStatus(422);
        $this->assertTrue(Hash::check(self::OLD, $user->fresh()->password));
    }

    public function test_requests_are_throttled(): void
    {
        $user = $this->user('an@example.com');

        // One link a minute for an account, whatever the number of requests; then a new one.
        for ($i = 0; $i < 5; $i++) {
            $this->submit('/password/reset', ['email' => $user->email])->assertRedirect();
        }
        Mail::assertSentCount(1);
        $this->submit('/password/reset', ['email' => 'other@example.com'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->submit('/password/reset', ['email' => $user->email])->assertRedirect();
        Mail::assertSentCount(2);

        for ($i = 0; $i < 10; $i++) {
            $this->submit('/password/reset/new', ['email' => 'x'])->assertRedirect();
        }
        $this->submit('/password/reset/new', ['email' => 'x'])->assertStatus(429);

        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/auth/password/reset/confirm', [])->assertStatus(422);
        }
        $this->postJson('/api/auth/password/reset/confirm', [])->assertStatus(429);
    }

    public function test_a_reset_ends_every_session_and_token_of_the_user(): void
    {
        $user = $this->user('an@example.com');
        $user->forceFill(['remember_token' => 'remembered'])->save();
        $user->createToken('phone');
        $this->signIn($user->email, self::OLD);
        $this->assertStillSignedIn($user);

        $this->assertTrue(app(PasswordResetService::class)->reset($user->email, Password::createToken($user), self::NEW, request()));

        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotSame('remembered', $user->fresh()->remember_token);
        $this->nextRequest();
        $this->get('/password/reset')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest('web');

        $this->signIn($user->email, self::NEW);
        $this->assertStillSignedIn($user);
    }

    public function test_a_session_from_before_this_change_ends_too(): void
    {
        $user = $this->user('an@example.com');
        $this->signIn($user->email, self::OLD);
        $forget = fn () => session()->forget(['password_hash_web', 'password_hash_web_user']);

        $forget();
        $this->assertStillSignedIn($user);

        app(PasswordResetService::class)->reset($user->email, Password::createToken($user), self::NEW, request());
        $forget();
        $this->nextRequest();
        $this->get('/password/reset')->assertRedirect('/login');
        $this->assertGuest('web');
    }

    public function test_another_user_in_the_same_session_is_not_signed_out(): void
    {
        $this->signIn($this->user('an@example.com')->email, self::OLD);
        $this->get('/password/reset')->assertOk();
        $this->actingAs($this->user('binh@example.com'))->get('/password/reset')->assertOk();
    }

    public function test_an_open_page_asking_for_data_gets_401_after_a_reset(): void
    {
        $user = $this->user('an@example.com');
        $this->signIn($user->email, self::OLD);
        app(PasswordResetService::class)->reset($user->email, Password::createToken($user), self::NEW, request());
        $this->nextRequest();
        $this->getJson('/password/reset')->assertStatus(401);
        $this->assertGuest('web');
    }

    public function test_the_admin_reset_still_works_and_shows_the_admins_own_new_password(): void
    {
        $this->artisan('production:rbac')->assertExitCode(0);
        $this->artisan('production:bootstrap', ['--tenant-name' => 'Zena Build', '--tenant-slug' => 'zena-build', '--admin-email' => 'owner@example.com'])->assertExitCode(0);
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $accounts = app(StaffAccountService::class);
        [$staff, $first] = $accounts->create($owner->tenant, 'pm@example.com', 'PM', 'Project Manager', null, 'test');

        // Another user's password: that user's open session ends.
        $this->signIn($staff->email, $first);
        $second = $accounts->resetPassword($staff->fresh(), null, 'test');
        $this->get('/password/reset')->assertRedirect('/login');
        $this->nextRequest();
        $this->signIn($staff->email, $second);
        $this->assertStillSignedIn($staff);

        // The own password, on the page: it is shown once and the session goes on.
        $this->signIn($owner->email, $accounts->resetPassword($owner->fresh(), null, 'test'));
        $this->submit(route('app.admin.users.reset-password', $owner), [])->assertRedirect(route('app.admin.users'));
        $shown = session('one_time_password.password');
        $this->assertTrue(Hash::check($shown, $owner->fresh()->password));
        $this->nextRequest();
        $this->get(route('app.admin.users'))->assertOk()->assertSee(e($shown), false);
    }

    public function test_the_link_ignores_a_forged_host(): void
    {
        $user = $this->user('an@example.com');
        $this->submit('http://evil.example/password/reset', ['email' => $user->email]);
        [, , $url] = $this->mailedLink($user);
        $this->assertStringNotContainsString('evil.example', $url);
    }

    public function test_no_link_or_password_in_answers_logs_audit_or_queue(): void
    {
        $user = $this->user('an@example.com');
        $answers = [];
        $answers[] = $this->postJson('/api/auth/password/reset', ['email' => $user->email])->content();
        [$token] = $this->mailedLink($user);
        $answers[] = $this->postJson('/api/auth/password/reset/check-token', ['email' => $user->email, 'token' => $token])->content();
        $answers[] = $this->confirm($user, $token, 'weak')->content();
        $answers[] = $this->confirm($user, $token)->content();
        $answers[] = $this->confirm($user, $token)->content();

        $audit = AuditLog::query()->where('action', 'auth.password.reset')->get();
        $this->assertCount(1, $audit);
        $this->assertSame((string) $user->tenant_id, (string) $audit[0]->tenant_id);
        $this->assertSame((string) $user->id, (string) $audit[0]->entity_id);

        $haystack = implode("\n", [...$answers, ...$this->logged, AuditLog::query()->get()->toJson(), DB::table('jobs')->get()->toJson(), DB::table('password_reset_tokens')->get()->toJson()]);
        foreach ([$token, self::NEW, (string) $user->fresh()->password] as $secret) {
            $this->assertStringNotContainsString($secret, $haystack);
        }
        $this->assertNotInstanceOf(ShouldQueue::class, new PasswordResetEmail('a@example.com', 't'), 'A queued message would store the link.');
    }

    private function user(string $email, bool $active = true): User
    {
        return User::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id,
            'email' => $email,
            'password' => Hash::make(self::OLD),
            'is_active' => $active,
        ]);
    }

    /** @return array<string, string> */
    private function form(string $email, string $token, string $password = self::NEW): array
    {
        return ['email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password];
    }

    private function confirm(User $user, string $token, string $password = self::NEW): TestResponse
    {
        return $this->postJson('/api/auth/password/reset/confirm', $this->form($user->email, $token, $password));
    }

    /** @return array{0: string, 1: string, 2: string} token, address and whole link */
    private function mailedLink(User $user): array
    {
        $sent = Mail::sent(PasswordResetEmail::class, fn (PasswordResetEmail $m) => $m->hasTo($user->email));
        $this->assertCount(1, $sent);
        $url = $sent->first()->resetUrl;
        $this->assertStringContainsString(e($url), $sent->first()->render());
        parse_str((string) parse_url($url, PHP_URL_FRAGMENT), $values);

        return [$values['token'], $values['email'], $url];
    }

    /** Status, target and everything shown, without the per-request id. */
    private function seen(TestResponse $response): string
    {
        $shown = $response->isRedirect()
            ? $response->headers->get('Location') . json_encode([session('success'), session('errors')?->all()])
            : preg_replace('/req_\w+/', 'req', (string) $response->content());

        return $response->status() . ' ' . $shown;
    }

    /** Sends a form after opening a page, as a browser does (the form token is checked in tests too). */
    private function submit(string $uri, array $data): TestResponse
    {
        $this->get('/password/reset/new');

        return $this->post($uri, $data);
    }

    private function signIn(string $email, string $password): void
    {
        $this->submit('/login', ['email' => $email, 'password' => $password])->assertRedirect('/app/today');
        $this->nextRequest();
    }

    private function assertStillSignedIn(User $user): void
    {
        $this->get('/password/reset')->assertOk();
        $this->assertAuthenticatedAs($user, 'web');
        $this->nextRequest();
    }

    /** The next request reads the user from the session and the database again, as in a new PHP process. */
    private function nextRequest(): void
    {
        Auth::forgetGuards();
    }
}
