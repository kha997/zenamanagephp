<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\SiteDiary;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.18 (Owner decision 2026-12-19, typed: "Đồng ý bảng quyền trên").
 *
 * Site diaries, only inside a project the user takes part in: the site engineer, the project member and the project manager
 * write and submit them; that project's manager or the company Owner approves or returns them; nobody approves a diary it
 * wrote. Everything runs on the canonical grants of production:rbac, with no test-owned role.
 */
#[Group('uat-recovery-18')]
class UatRecovery18aS18SiteDiaryRolesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    private User $otherPm;

    private User $engineer;

    private User $member;

    private User $finance;

    private Project $project;

    private Project $hidden;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->otherPm = $this->persona($this->a, ['Project Manager']);
        $this->engineer = $this->persona($this->a, ['site_engineer']);
        $this->member = $this->persona($this->a, ['Project Member']);
        $this->finance = $this->persona($this->a, ['Finance']);
        $this->project = $this->makeProject($this->a, 'Nhà phố Zs', ['pm_id' => (string) $this->pm->id, 'code' => 'ZS-1']);
        $this->hidden = $this->makeProject($this->a, 'Biệt thự Zs', ['code' => 'ZS-2']);
        foreach ([$this->otherPm, $this->engineer, $this->member, $this->finance] as $user) {
            $this->addParticipant($this->project, $user);
        }
    }

    private function diary(User $author, string $status = 'draft', ?Project $project = null, string $date = '2026-03-01'): SiteDiary
    {
        return SiteDiary::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) ($project ?? $this->project)->id, 'diary_number' => 'ZS-' . uniqid('', true),
            'diary_date' => $date, 'work_performed' => 'Zs đổ bê tông', 'status' => $status, 'created_by' => (string) $author->id,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function api(User $user, string $method, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id])->json($method, '/api/zena/site-diaries' . $path, $body);
    }

    private function web(User $user): self
    {
        $this->app['auth']->forgetGuards();

        // CSRF is enforced in tests too: without the token a refusal could be a 419 and prove nothing about the rule.
        return $this->actingAs($user)->withSession(['_token' => 'zs-token'])
            ->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'X-CSRF-TOKEN' => 'zs-token']);
    }

    /** @return array<string, mixed> */
    private function row(SiteDiary $diary): array
    {
        return (array) DB::table('site_diaries')->where('id', $diary->id)->first();
    }

    public function test_only_the_approved_codes_are_granted(): void
    {
        $holders = fn (string $code): array => DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->where('permissions.code', $code)
            ->orderBy('roles.name')->pluck('roles.name')->all();
        $this->assertEqualsCanonicalizing(['Project Manager', 'Project Member', 'site_engineer', 'super_admin'], $holders('site_diary.view'));
        $this->assertEqualsCanonicalizing(['Project Manager', 'Project Member', 'site_engineer', 'super_admin'], $holders('site_diary.create'));
        $this->assertEqualsCanonicalizing(['Project Manager', 'super_admin'], $holders('site_diary.approve'));
    }

    public function test_site_staff_write_edit_and_submit_diaries_of_their_project_only(): void
    {
        $day = 1;
        foreach (['engineer' => $this->engineer, 'member' => $this->member, 'PM' => $this->pm] as $who => $user) {
            $this->web($user)->get('/operator/site-diaries/create')->assertOk()->assertSee('Nhà phố Zs')->assertDontSee('Biệt thự Zs');
            $date = sprintf('2026-04-%02d', $day++);
            $this->web($user)->post('/operator/site-diaries', ['project_id' => (string) $this->project->id, 'diary_date' => $date, 'work_performed' => 'Zs mới'])
                ->assertSessionHasNoErrors()->assertRedirect(route('operator.site-diaries.index'));
            $diary = SiteDiary::query()->whereDate('diary_date', $date)->sole();
            $this->assertSame((string) $user->id, (string) $diary->created_by, $who);

            $this->web($user)->get("/operator/site-diaries/{$diary->id}/edit")->assertOk()->assertSee('Zs mới')
                ->assertSee('name="weather"', false)->assertSee('name="temperature"', false)->assertSee('name="delays_issues"', false);
            $this->web($user)->put("/operator/site-diaries/{$diary->id}", ['work_performed' => 'Zs đã sửa', 'manpower_count' => '', 'weather' => ''])
                ->assertSessionHasNoErrors()->assertRedirect(route('operator.site-diaries.show', $diary->id));
            $this->assertSame(['Zs đã sửa', 0], [$diary->fresh()->work_performed, $diary->fresh()->manpower_count], $who);

            $this->web($user)->post("/operator/site-diaries/{$diary->id}/submit")->assertRedirect(route('operator.site-diaries.index'));
            $this->assertSame('submitted', $diary->fresh()->status, $who);

            $hidden = $this->diary($this->owner, 'draft', $this->hidden, $date);
            $before = $this->row($hidden);
            $this->assertSame(422, $this->api($user, 'POST', '', ['project_id' => (string) $this->hidden->id, 'diary_date' => '2026-05-01', 'work_performed' => 'x'])->getStatusCode(), $who);
            $this->assertSame(404, $this->api($user, 'PUT', "/{$hidden->id}", ['work_performed' => 'x'])->getStatusCode(), $who);
            $this->assertSame(404, $this->api($user, 'POST', "/{$hidden->id}/submit")->getStatusCode(), $who);
            $this->web($user)->get("/operator/site-diaries/{$hidden->id}/edit")->assertNotFound();
            $this->web($user)->put("/operator/site-diaries/{$hidden->id}", ['work_performed' => 'x'])->assertRedirect();
            $this->assertSame($before, $this->row($hidden), "$who: a hidden project's diary is not changed");
        }
        $this->assertSame(403, $this->api($this->finance, 'POST', '', ['project_id' => (string) $this->project->id, 'diary_date' => '2026-05-02', 'work_performed' => 'x'])->getStatusCode(), 'Finance gets nothing');
    }

    public function test_the_projects_manager_or_the_owner_approves_or_returns(): void
    {
        foreach (['PM' => $this->pm, 'Owner' => $this->owner] as $who => $reviewer) {
            $date = $who === 'PM' ? 1 : 2;
            $approve = $this->diary($this->engineer, 'submitted', null, "2026-06-0$date");
            $this->assertSame(200, $this->api($reviewer, 'POST', "/{$approve->id}/approve")->getStatusCode(), $who);
            $this->assertSame(['approved', (string) $reviewer->id], [$approve->fresh()->status, (string) $approve->fresh()->approved_by]);

            $return = $this->diary($this->engineer, 'submitted', null, "2026-07-0$date");
            $this->assertSame(422, $this->api($reviewer, 'POST', "/{$return->id}/return", ['reason' => '  '])->getStatusCode(), "$who: a reason is needed");
            $this->assertSame('submitted', $return->fresh()->status);
            $this->assertSame(200, $this->api($reviewer, 'POST', "/{$return->id}/return", ['reason' => 'Thiếu số người'])->getStatusCode(), $who);
            $this->assertSame(['draft', 'Thiếu số người', (string) $reviewer->id], [$return->fresh()->status, $return->fresh()->return_reason, (string) $return->fresh()->returned_by]);
        }
    }

    public function test_nobody_else_approves_or_returns(): void
    {
        $diary = $this->diary($this->owner, 'submitted');
        $hidden = $this->diary($this->engineer, 'submitted', $this->hidden);
        $before = [$this->row($diary), $this->row($hidden)];
        foreach (['another PM taking part' => $this->otherPm, 'engineer' => $this->engineer, 'member' => $this->member, 'Finance' => $this->finance] as $who => $user) {
            foreach (['approve', 'return'] as $act) {
                $this->assertSame(403, $this->api($user, 'POST', "/{$diary->id}/$act", ['reason' => 'x'])->getStatusCode(), "$who $act");
                $this->assertContains($this->web($user)->post("/operator/site-diaries/{$diary->id}/$act", ['reason' => 'x'])->getStatusCode(), [302, 403], "$who $act on the web");
            }
        }
        foreach (['approve', 'return'] as $act) {
            $this->assertSame(404, $this->api($this->pm, 'POST', "/{$hidden->id}/$act", ['reason' => 'x'])->getStatusCode(), "PM $act, hidden project");
        }
        $this->assertSame($before, [$this->row($diary), $this->row($hidden)]);

        // The rule itself keeps to the company, whatever project the diary names.
        $foreignOwner = $this->persona(Tenant::factory()->create(), ['super_admin']);
        $this->assertFalse(Gate::forUser($foreignOwner)->allows('approve', $diary->fresh()), 'another company\'s Owner');
        $this->assertFalse(Gate::forUser($foreignOwner)->allows('return', $diary->fresh()), 'another company\'s Owner');

        // Being named manager of a project is not enough without site_diary.approve (the rule itself, behind the route gate).
        $this->project->update(['pm_id' => (string) $this->member->id]);
        foreach (['approve', 'return'] as $act) {
            $this->assertFalse(Gate::forUser($this->member)->allows($act, $diary->fresh()), "$act without the code");
            $this->assertTrue(Gate::forUser($this->owner)->allows('return', $diary->fresh()), 'control');
        }
    }

    public function test_nobody_approves_a_diary_it_wrote(): void
    {
        foreach (['PM' => [$this->pm, $this->owner], 'Owner' => [$this->owner, $this->pm]] as $who => [$author, $other]) {
            $diary = $this->diary($author, 'submitted', null, $who === 'PM' ? '2026-08-01' : '2026-08-02');
            $this->assertSame(403, $this->api($author, 'POST', "/{$diary->id}/approve")->getStatusCode(), "$who cannot approve its own");
            $this->assertSame('submitted', $diary->fresh()->status);
            $this->web($author)->get("/operator/site-diaries/{$diary->id}")->assertOk()->assertDontSee('Phê duyệt</button>', false);
            $this->assertSame(200, $this->api($other, 'POST', "/{$diary->id}/approve")->getStatusCode(), "$who: the other reviewer does");
        }
    }

    public function test_nobody_approves_content_it_wrote_into_someone_elses_diary(): void
    {
        $diary = $this->diary($this->engineer);
        $this->assertSame(200, $this->api($this->pm, 'PUT', "/{$diary->id}", ['work_performed' => 'Zs do PM viết lại'])->getStatusCode());
        // Later edits, by the author or by a third person, do not make the manager's own text someone else's.
        $this->assertSame(200, $this->api($this->engineer, 'PUT', "/{$diary->id}", ['weather' => 'Mưa'])->getStatusCode());
        $this->assertSame(200, $this->api($this->member, 'PUT', "/{$diary->id}", ['weather' => 'Nắng'])->getStatusCode());
        $this->assertSame([(string) $this->pm->id, (string) $this->member->id], $diary->fresh()->edited_by);
        $this->api($this->engineer, 'POST', "/{$diary->id}/submit")->assertOk();
        $this->assertSame(403, $this->api($this->pm, 'POST', "/{$diary->id}/approve")->getStatusCode(), 'the manager wrote part of it');
        $this->web($this->pm)->get("/operator/site-diaries/{$diary->id}")->assertOk()
            ->assertDontSee('Phê duyệt</button>', false)->assertSee('cần người khác phê duyệt');
        $this->web($this->pm)->get('/operator/site-diaries')->assertOk()->assertDontSee('Phê duyệt</button>', false);
        $this->assertSame('submitted', $diary->fresh()->status);
        $this->assertSame(200, $this->api($this->owner, 'POST', "/{$diary->id}/approve")->getStatusCode(), 'the Owner wrote none of it');

        // Saving the form without changing anything is not writing.
        $other = $this->diary($this->engineer, 'draft', null, '2026-03-09');
        $this->assertSame(200, $this->api($this->pm, 'PUT', "/{$other->id}", ['work_performed' => 'Zs đổ bê tông'])->getStatusCode());
        $this->api($this->engineer, 'POST', "/{$other->id}/submit")->assertOk();
        $this->assertSame(200, $this->api($this->pm, 'POST', "/{$other->id}/approve")->getStatusCode());
    }

    public function test_the_author_is_recognised_whatever_the_letter_case_and_cannot_be_changed(): void
    {
        $diary = $this->diary($this->pm, 'submitted');
        foreach ([strtolower((string) $this->pm->id), strtoupper((string) $this->pm->id)] as $stored) {
            $this->assertFalse(Gate::forUser($this->pm)->allows('approve', $diary->fresh()->setAttribute('created_by', $stored)), $stored);
            $this->assertFalse(Gate::forUser($this->pm)->allows('approve', $diary->fresh()->setAttribute('created_by', (string) $this->engineer->id)->setAttribute('edited_by', [$stored])), "$stored as editor");
        }
        $draft = $this->diary($this->engineer, 'draft', null, '2026-03-08');
        $forbidden = ['created_by' => (string) $this->pm->id, 'status' => 'approved', 'approved_by' => (string) $this->pm->id, 'edited_by' => [], 'project_id' => (string) $this->hidden->id, 'diary_date' => '2020-01-01'];
        $before = $this->row($draft);
        $this->assertSame(200, $this->api($this->engineer, 'PUT', "/{$draft->id}", $forbidden + ['weather' => 'Mưa'])->getStatusCode());
        $after = $this->row($draft);
        $this->assertSame('Mưa', $after['weather']);
        foreach (array_diff(array_keys($forbidden), ['edited_by']) as $column) {
            $this->assertSame($before[$column], $after[$column], "$column is not editable");
        }
    }

    public function test_messages_are_vietnamese_and_the_reason_is_plain_text(): void
    {
        $diary = $this->diary($this->engineer, 'submitted');
        $this->assertSame(422, $this->api($this->pm, 'POST', "/{$diary->id}/return", ['reason' => ['a', 'b']])->getStatusCode(), 'a list is not a reason');
        $this->assertSame('submitted', $diary->fresh()->status);
        $this->web($this->pm)->post("/operator/site-diaries/{$diary->id}/return", ['reason' => '<script>alert(1)</script>'])->assertSessionHasNoErrors();
        foreach (['', '/edit'] as $page) {
            $this->web($this->engineer)->get("/operator/site-diaries/{$diary->id}$page")->assertOk()
                ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        }
        $this->web($this->engineer)->from('/operator/site-diaries/create')->post('/operator/site-diaries', ['project_id' => (string) $this->project->id, 'diary_date' => '2026-03-20', 'work_performed' => ''])
            ->assertSessionHasErrors(['work_performed' => 'Cần nhập công việc thực hiện.']);
        $this->web($this->engineer)->from("/operator/site-diaries/{$diary->id}/edit")->put("/operator/site-diaries/{$diary->id}", ['work_performed' => '', 'manpower_count' => '-1'])
            ->assertSessionHasErrors(['work_performed' => 'Cần nhập công việc thực hiện.', 'manpower_count' => 'Số nhân lực không được nhỏ hơn 0.']);
        $this->web($this->engineer)->post('/operator/site-diaries/01ARZ3NDEKTSV4RRFFQ69G5FAV/submit')->assertSessionHas('error', 'Không tìm thấy nhật ký.');
    }

    public function test_the_list_does_not_query_once_per_diary(): void
    {
        $count = function (): int {
            $n = 0;
            $on = true;
            DB::listen(static function () use (&$n, &$on): void {
                $n += $on ? 1 : 0;
            });
            $this->web($this->pm)->get('/operator/site-diaries')->assertOk();
            $on = false;

            return $n;
        };
        foreach (['draft', 'submitted'] as $i => $status) {
            $this->diary($this->engineer, $status, null, '2026-01-0' . ($i + 1));
        }
        $count();
        $few = $count();
        foreach (range(1, 20) as $i) {
            $this->diary($this->engineer, $i % 2 === 0 ? 'draft' : 'submitted', null, sprintf('2026-02-%02d', $i));
        }
        $this->assertSame($few, $count());
    }

    public function test_a_returned_diary_is_corrected_and_approved_on_the_web(): void
    {
        $diary = $this->diary($this->engineer, 'submitted');
        $url = "/operator/site-diaries/{$diary->id}";
        $this->web($this->pm)->post("$url/return", ['reason' => 'Ghi rõ khối lượng'])->assertSessionHasNoErrors()->assertRedirect(route('operator.site-diaries.index'));
        $this->web($this->engineer)->get($url)->assertOk()->assertSee('Ghi rõ khối lượng')->assertSee("$url/edit", false);
        $this->web($this->engineer)->put($url, ['work_performed' => 'Đổ 18 m3'])->assertSessionHasNoErrors();
        $this->web($this->engineer)->post("$url/submit")->assertSessionHasNoErrors();
        $this->assertSame(['submitted', null, null], [$diary->fresh()->status, $diary->fresh()->return_reason, $diary->fresh()->returned_by]);
        $this->web($this->engineer)->get("$url/edit")->assertRedirect(route('operator.site-diaries.show', $diary->id));
        $this->web($this->pm)->post("$url/approve")->assertSessionHasNoErrors();
        $this->assertSame('approved', $diary->fresh()->status);

        foreach (['PUT' => '', 'POST submit' => '/submit', 'POST return' => '/return', 'POST approve' => '/approve'] as $label => $path) {
            $before = $this->row($diary);
            $this->assertSame(422, $this->api($this->owner, explode(' ', $label)[0], "/{$diary->id}$path", ['reason' => 'x', 'work_performed' => 'x'])->getStatusCode(), "$label on an approved diary");
            $this->assertSame($before, $this->row($diary), "$label changes nothing");
        }
        $this->assertSame(
            ['site_diary.return', 'site_diary.update', 'site_diary.submit', 'site_diary.approve'],
            DB::table('audit_logs')->where('entity_type', 'site_diary')->where('entity_id', (string) $diary->id)->orderBy('created_at')->orderBy('id')->pluck('action')->all()
        );
        $meta = json_decode((string) DB::table('audit_logs')->where('action', 'site_diary.return')->value('meta'), true);
        $this->assertSame('Ghi rõ khối lượng', $meta['return_reason'] ?? null, 'the reason stays in the audit');
    }

    public function test_a_decision_made_meanwhile_is_not_overwritten(): void
    {
        $diary = $this->diary($this->engineer, 'draft');
        // Someone else changes the status after this request read the diary and checked the permission.
        $meanwhile = null;
        Gate::after(static function () use (&$meanwhile, $diary): void {
            if ($meanwhile !== null) {
                DB::table('site_diaries')->where('id', $diary->id)->update(['status' => $meanwhile]);
            }
        });
        $cases = [
            ['draft', 'approved', $this->engineer, 'PUT', ''],
            ['draft', 'approved', $this->engineer, 'POST', '/submit'],
            ['submitted', 'draft', $this->pm, 'POST', '/approve'],
            ['submitted', 'approved', $this->pm, 'POST', '/return'],
        ];
        $locks = 0;
        DB::listen(static function ($query) use (&$locks): void {
            $locks += str_contains(strtolower($query->sql), 'site_diaries') && str_contains(strtolower($query->sql), 'for update') ? 1 : 0;
        });
        foreach ($cases as [$from, $to, $user, $method, $path]) {
            DB::table('site_diaries')->where('id', $diary->id)->update(['status' => $from]);
            $expected = ['status' => $to] + $this->row($diary);
            $meanwhile = $to;
            $res = $this->api($user, $method, "/{$diary->id}$path", ['work_performed' => 'Zs ghi đè', 'reason' => 'x']);
            $meanwhile = null;
            $this->assertSame(422, $res->getStatusCode(), "$method$path: " . substr((string) $res->getContent(), 0, 200));
            $this->assertEquals($expected, $this->row($diary), "$method$path writes nothing");
        }
        // SQLite has no row locks; MySQL must take one each time.
        $this->assertSame(DB::getDriverName() === 'mysql' ? count($cases) : 0, $locks);
    }

    public function test_an_approval_under_way_does_not_cover_text_the_approver_writes_meanwhile(): void
    {
        $diary = $this->diary($this->engineer, 'submitted');
        // Between the permission check and the write: returned, rewritten by the same manager and submitted again.
        $armed = true;
        Gate::after(function () use (&$armed, $diary): void {
            if ($armed) {
                DB::table('site_diaries')->where('id', $diary->id)->update(['edited_by' => json_encode([(string) $this->pm->id])]);
            }
        });
        $this->assertSame(403, $this->api($this->pm, 'POST', "/{$diary->id}/approve")->getStatusCode());
        $armed = false;
        $this->assertSame(['submitted', null], [$diary->fresh()->status, $diary->fresh()->approved_by]);
    }

    public function test_the_buttons_shown_are_the_ones_that_work(): void
    {
        $submitted = $this->diary($this->engineer, 'submitted', null, '2026-03-02');
        $draft = $this->diary($this->engineer, 'draft', null, '2026-03-03');
        foreach (['/operator/site-diaries', "/operator/site-diaries/{$submitted->id}"] as $url) {
            $this->web($this->pm)->get($url)->assertOk()->assertSee('Phê duyệt</button>', false);
            $this->web($this->member)->get($url)->assertOk()->assertDontSee('Phê duyệt</button>', false);
            $this->web($this->otherPm)->get($url)->assertOk()->assertDontSee('Phê duyệt</button>', false);
        }
        $this->web($this->pm)->get("/operator/site-diaries/{$submitted->id}")->assertSee('Trả lại</button>', false);
        $this->web($this->member)->get("/operator/site-diaries/{$submitted->id}")->assertDontSee('Trả lại</button>', false);
        $this->web($this->member)->get("/operator/site-diaries/{$draft->id}")->assertSee('Gửi duyệt</button>', false);
    }

    public function test_a_diary_is_not_dated_in_the_future_and_a_second_one_is_refused_in_vietnamese(): void
    {
        $body = ['project_id' => (string) $this->project->id, 'work_performed' => 'x'];
        // 06:30 on 20/12 in Vietnam is still 19/12 in UTC: the site's day decides.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 06:30', 'Asia/Ho_Chi_Minh'));
        $this->web($this->engineer)->get('/operator/site-diaries/create')->assertSee('value="2026-12-20"', false);
        $this->assertSame(422, $this->api($this->engineer, 'POST', '', $body + ['diary_date' => '2026-12-21'])->getStatusCode());
        $this->assertSame(0, SiteDiary::query()->count());
        $this->assertSame(201, $this->api($this->engineer, 'POST', '', $body + ['diary_date' => '2026-12-20'])->getStatusCode());
        $again = $this->web($this->engineer)->from('/operator/site-diaries/create')->post('/operator/site-diaries', $body + ['diary_date' => '2026-12-20']);
        $again->assertSessionHasErrors(['diary_date' => 'Dự án này đã có nhật ký cho ngày đã chọn.']);
        $this->assertSame(1, SiteDiary::query()->count());
    }
}
