<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\ChangeRequest as AppChangeRequest;
use App\Models\Contract;
use App\Models\Project;
use App\Models\ProjectPhase as AppProjectPhase;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SiteTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\ChangeRequest\Models\ChangeRequest;
use Src\RBAC\Models\Permission;
use Src\RBAC\Models\Role;
use Src\WorkTemplate\Models\ProjectPhase;
use Src\WorkTemplate\Models\ProjectTask;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.26 (Owner instruction 2026-12-24, typed: "Làm tiếp việc còn mở"; register Part 23 and Part 18 "found, not
 * changed").
 *
 * Three faults that hit everybody concerned: a signed-in account that may not open the start page was sent in a circle; on
 * MySQL every task of a phase answered 500; five filters of the API task lists answered 500. No grant; the filters only
 * narrow the tasks the user already sees (S0.20).
 */
#[Group('uat-recovery-18')]
class UatRecovery18hS26BrokenForEverybodyTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $company;

    private User $owner;

    private User $pm;

    private User $member;

    private Project $project;

    private Project $hidden;

    /** @var array<string, string> name => task id */
    private array $tasks = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->company = Tenant::factory()->create();
        $this->owner = $this->persona($this->company, ['super_admin']);
        $this->pm = $this->persona($this->company, ['Project Manager']);
        $this->member = $this->persona($this->company, ['Project Member']);
        $this->project = $this->makeProject($this->company, 'Dự án Zs', ['pm_id' => (string) $this->pm->id, 'code' => 'ZS-1']);
        $this->hidden = $this->makeProject($this->company, 'Dự án kín Zs', ['code' => 'ZS-2']);
        $this->addParticipant($this->project, $this->member);
    }

    // --- the circle ---------------------------------------------------------------------------------------------------

    /**
     * Opens $path as a browser does: follows redirects and keeps the Referer of the page the user came from.
     *
     * @return array{0: TestResponse, 1: int} the page shown and the number of redirects
     */
    private function browse(User $user, string $path, ?string $referer): array
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);
        for ($hops = 0; $hops <= 10; $hops++) {
            $res = $this->get($path, $referer === null ? [] : ['Referer' => url($referer)]);
            if (!$res->isRedirect()) {
                return [$res, $hops];
            }
            $path = (string) $res->headers->get('Location');
        }
        $this->fail("sent in a circle, last to $path");
    }

    public function test_an_account_without_a_role_gets_a_page_and_not_a_circle(): void
    {
        $nobody = $this->persona($this->company);
        foreach (['/', '/login', '/app/today', '/app/projects', '/app/tasks', '/app/projects?a=1', '/projects', '/tasks', '/dashboard'] as $path) {
            foreach (['/login', '/app/today', '/app/projects', '/app/tasks?b=2', null] as $referer) {
                $this->flushSession();
                [$page] = $this->browse($nobody, $path, $referer);
                if ($path === '/dashboard') {
                    $page->assertOk(); // The dashboard asks for no permission.
                    continue;
                }
                $page->assertForbidden();
                $page->assertSee('Chưa có quyền truy cập');
                $page->assertSee('action="' . route('logout.post') . '"', false);
                $page->assertDontSee((string) $nobody->email);
            }
        }
    }

    public function test_the_sign_in_form_leads_an_account_without_a_role_to_that_page_and_it_can_sign_out(): void
    {
        $nobody = $this->persona($this->company, [], null, ['password' => bcrypt('Zs-mat-khau-1')]);
        $this->get('/login')->assertOk();
        $this->post('/login', ['_token' => session()->token(), 'email' => $nobody->email, 'password' => 'Zs-mat-khau-1'])->assertRedirect('/app/today');
        $this->assertAuthenticatedAs($nobody);
        $this->get('/app/today', ['Referer' => url('/login')])->assertRedirect(route('app.no-access'));
        $this->get('/app/no-access')->assertForbidden()->assertSee('Đăng xuất');

        $this->post('/logout', ['_token' => session()->token()])->assertRedirect('/login');
        $this->assertGuest();
        $this->get('/login')->assertOk();
    }

    public function test_a_role_taken_away_while_working_ends_in_the_page_too(): void
    {
        $this->browse($this->member, '/app/projects', '/app/today')[0]->assertOk();
        DB::table('user_roles')->where('user_id', (string) $this->member->id)->delete();
        Cache::flush();
        // The page the user stands on is now closed as well: with and without a Referer.
        $this->browse($this->member->fresh(), '/app/tasks', '/app/projects')[0]->assertForbidden();
        $this->flushSession();
        $this->browse($this->member->fresh(), '/app/projects', null)[0]->assertForbidden();
    }

    public function test_a_user_with_a_role_is_still_sent_back_with_the_message(): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->member);
        for ($i = 0; $i < 2; $i++) {
            $this->get('/app/projects')->assertOk();
            $denied = $this->get(route('app.admin.users'), ['Referer' => url('/app/projects')]);
            $denied->assertRedirect(url('/app/projects'));
            $denied->assertSessionHas('error', 'Bạn không có quyền thực hiện thao tác này.');
            $this->get('/app/projects')->assertOk();
        }
        // Two closed pages in a row, without opening a page in between: each one sends back, the first a second time does not.
        foreach (['app.admin.users', 'app.admin.roles'] as $name) {
            $this->get(route($name), ['Referer' => url('/app/projects')])->assertRedirect(url('/app/projects'));
        }
        $this->get(route('app.admin.users'), ['Referer' => url('/app/projects')])->assertRedirect(route('app.no-access'));
        $this->get(route('app.admin.users'), ['Referer' => url('/app/projects')])->assertRedirect(url('/app/projects'));
        $this->getJson(route('app.admin.users'))->assertForbidden()->assertJsonPath('error.code', 'E403.AUTHORIZATION');
        $this->get('/app/today')->assertOk();
    }

    // --- phases on MySQL ----------------------------------------------------------------------------------------------

    public function test_tasks_of_a_phase_can_be_listed_opened_and_changed(): void
    {
        $phase = ProjectPhase::factory()->create(['project_id' => (string) $this->project->id]);
        $ids = [];
        foreach ([3, 4] as $days) {
            $ids[] = (string) ProjectTask::factory()->create([
                'project_id' => (string) $this->project->id, 'phase_id' => (string) $phase->id, 'name' => "Zs $days ngày",
                'conditional_tag' => 'zs_tag', 'is_hidden' => false, 'duration_days' => $days, 'progress_percent' => 0,
            ])->id;
        }
        $base = "/api/v1/work-template/projects/{$this->project->id}/tasks";
        foreach ([$base, "$base/conditional", "$base/{$ids[0]}"] as $url) {
            foreach ([$this->owner, $this->pm, $this->member] as $user) {
                $res = $this->callAs($user, 'GET', $url);
                $this->assertSame(200, $res->getStatusCode(), $url . ': ' . substr((string) $res->getContent(), 0, 300));
                $this->assertStringContainsString('"estimated_duration":7', (string) $res->getContent(), "$url: the days of the phase, as a number");
            }
        }
        $res = $this->callAs($this->owner, 'PUT', "$base/{$ids[0]}/progress", ['progress_percent' => 40]);
        $this->assertSame(200, $res->getStatusCode(), substr((string) $res->getContent(), 0, 300));
        $this->assertEquals(40, DB::table('project_tasks')->where('id', $ids[0])->value('progress_percent'));

        $empty = ProjectPhase::factory()->create(['project_id' => (string) $this->project->id]);
        $this->assertSame(0, $empty->estimated_duration);
        $this->assertSame(7, AppProjectPhase::query()->findOrFail($phase->id)->estimated_duration);
    }

    public function test_the_sums_over_approved_change_requests_are_numbers(): void
    {
        $id = (string) $this->project->id;
        foreach ([ChangeRequest::class, AppChangeRequest::class] as $model) {
            $this->assertSame(0, $model::getTotalApprovedImpactDays($id));
            $this->assertSame(0.0, $model::getTotalApprovedImpactCost($id));
        }
        foreach ([['approved', 3, 10.5], ['approved', 4, 20], ['draft', 50, 500]] as [$status, $days, $cost]) {
            $row = (string) AppChangeRequest::factory()->create(['tenant_id' => (string) $this->company->id, 'project_id' => $id])->id;
            DB::table('change_requests')->where('id', $row)->update(['status' => $status, 'impact_days' => $days, 'impact_cost' => $cost]);
        }
        foreach ([ChangeRequest::class, AppChangeRequest::class] as $model) {
            $this->assertSame(7, $model::getTotalApprovedImpactDays($id));
            $this->assertSame(30.5, $model::getTotalApprovedImpactCost($id));
        }
    }

    public function test_the_page_of_a_construction_contract_opens_and_counts_the_inspections_of_its_project(): void
    {
        foreach ([[$this->project, 2], [$this->hidden, 3]] as [$project, $inspections]) {
            $plan = QcPlan::factory()->create(['tenant_id' => (string) $this->company->id, 'project_id' => (string) $project->id]);
            QcInspection::factory()->count($inspections)->create(['tenant_id' => (string) $this->company->id, 'qc_plan_id' => (string) $plan->id]);
        }
        $contract = Contract::query()->create([
            'tenant_id' => (string) $this->company->id, 'project_id' => (string) $this->project->id, 'code' => 'ZS-CT',
            'title' => 'Hợp đồng Zs', 'contract_type' => Contract::TYPE_CONSTRUCTION, 'created_by' => (string) $this->owner->id,
        ]);
        // Of the seeded roles only the Owner reads contracts; a company may make a role that does.
        $reader = Role::query()->create(['name' => 'Zs contract reader', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $reader->permissions()->sync(Permission::query()->whereIn('code', ['contract.view', 'project.view'])->pluck('id')->all());
        $insider = $this->persona($this->company, ['Zs contract reader']);
        DB::table('projects')->where('id', $this->project->id)->update(['pm_id' => (string) $insider->id]);
        // A reader who does not take part in the project counts none of its inspections.
        $outsider = $this->persona($this->company, ['Zs contract reader']);
        foreach ([[$this->owner, 2], [$insider, 2], [$outsider, 0]] as [$user, $count]) {
            [$res] = $this->browse($user, route('operator.contracts.show', $contract->id, false), null);
            $res->assertOk()->assertSee('Tiến độ thi công')->assertSee("Nghiệm thu: {$count}</span>", false);
        }
    }

    // --- the filters --------------------------------------------------------------------------------------------------

    private function task(string $key, array $attributes = [], ?Project $project = null): void
    {
        $project ??= $this->project;
        $this->tasks[$key] = (string) Task::factory()->create($attributes + [
            'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'name' => "Zs $key", 'title' => "Zs $key",
            'description' => 'không có gì', 'status' => 'pending', 'priority' => 'medium', 'progress_percent' => 0,
            'assigned_to' => null, 'start_date' => null, 'end_date' => null,
        ])->id;
    }

    /** @return list<string> */
    private function filtered(User $user, string $url, array $query): array
    {
        $res = $this->callAs($user, 'GET', $url . '?' . http_build_query($query));
        $this->assertSame(200, $res->getStatusCode(), $url . json_encode($query) . ': ' . substr((string) $res->getContent(), 0, 300));
        $names = array_map(fn (string $id): string => (string) array_search($id, $this->tasks, true), array_column((array) $res->json('data'), 'id'));
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function urls(): array
    {
        return ['/api/tasks', '/api/zena/tasks', "/api/projects/{$this->project->id}/tasks"];
    }

    public function test_assignee_and_watcher_filters(): void
    {
        $who = (string) $this->member->id;
        $this->task('cột mới', ['assigned_to' => $who]);
        $this->task('cột cũ');
        DB::table('tasks')->where('id', $this->tasks['cột cũ'])->update(['assignee_id' => $who]);
        $this->task('bảng giao');
        $this->task('chỉ review');
        $this->task('bảng giao người khác');
        foreach ([['bảng giao', 'assignee', $who], ['chỉ review', 'reviewer', $who], ['bảng giao người khác', 'assignee', (string) $this->pm->id]] as [$key, $role, $assignee]) {
            DB::table('task_assignments')->insert(['id' => (string) Str::ulid(), 'tenant_id' => (string) $this->company->id, 'task_id' => $this->tasks[$key], 'user_id' => $assignee, 'role' => $role, 'status' => 'assigned', 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->task('của người khác', ['assigned_to' => (string) $this->pm->id]);
        $this->task('theo dõi');
        DB::table('task_watchers')->insert(['id' => (string) Str::ulid(), 'task_id' => $this->tasks['theo dõi'], 'user_id' => $who, 'created_at' => now(), 'updated_at' => now()]);
        // Assigned and watched in a project the PM takes no part in: the Owner finds it, the PM does not.
        $this->task('kín', ['assigned_to' => $who], $this->hidden);
        DB::table('task_watchers')->insert(['id' => (string) Str::ulid(), 'task_id' => $this->tasks['kín'], 'user_id' => $who, 'created_at' => now(), 'updated_at' => now()]);

        foreach ($this->urls() as $url) {
            $extra = str_contains($url, 'projects') ? [] : ['kín'];
            $expected = ['bảng giao', 'cột cũ', 'cột mới'];
            $this->assertSame($expected, $this->filtered($this->pm, $url, ['assignee_id' => $who]), $url);
            $all = array_merge($expected, $extra);
            sort($all);
            $this->assertSame($all, $this->filtered($this->owner, $url, ['assignee_id' => $who]), "$url: the Owner");
            $this->assertSame(['theo dõi'], $this->filtered($this->pm, $url, ['watcher_id' => $who]), $url);
            $watched = array_merge(['theo dõi'], $extra);
            sort($watched);
            $this->assertSame($watched, $this->filtered($this->owner, $url, ['watcher_id' => $who]), "$url: the Owner");
            $this->assertSame([], $this->filtered($this->pm, $url, ['watcher_id' => (string) $this->pm->id]), $url);
            $this->assertSame([], $this->filtered($this->pm, $url, ['assignee_id' => $who, 'status' => 'completed']), "$url: with another filter");
        }
    }

    public function test_a_task_can_be_created_with_watchers(): void
    {
        $body = ['project_id' => (string) $this->project->id, 'name' => 'Zs có người theo dõi', 'status' => 'pending', 'priority' => 'medium'];
        $outsider = $this->persona($this->company, ['Project Member']);
        $this->assertSame(422, $this->callAs($this->pm, 'POST', '/api/zena/tasks', $body + ['watchers' => [(string) $outsider->id]])->getStatusCode(), 'not in the project');
        $this->assertSame(0, DB::table('tasks')->count());

        $who = (string) $this->member->id;
        $res = $this->callAs($this->pm, 'POST', '/api/zena/tasks', $body + ['watchers' => [$who, $who]]);
        $this->assertSame(201, $res->getStatusCode(), substr((string) $res->getContent(), 0, 300));
        $this->tasks['mới'] = (string) DB::table('tasks')->value('id');
        $this->assertSame([$who], DB::table('task_watchers')->where('task_id', $this->tasks['mới'])->pluck('user_id')->all());
        $this->assertSame(['mới'], $this->filtered($this->pm, '/api/tasks', ['watcher_id' => $who]));

        // Watching gives no view: removed from the project, the watcher no longer sees the task.
        DB::table('project_user_roles')->where('user_id', $who)->update(['deleted_at' => now()]);
        $this->assertSame([], $this->filtered($this->member, '/api/tasks', ['watcher_id' => $who]));
        $this->assertSame(404, $this->callAs($this->member, 'GET', '/api/tasks/' . $this->tasks['mới'])->getStatusCode());
    }

    public function test_overdue_and_due_soon_filters(): void
    {
        $day = static fn (int $days): string => SiteTime::today()->addDays($days)->toDateString();
        $this->task('hôm qua', ['end_date' => $day(-1)]);
        $this->task('hôm qua, tạm dừng', ['end_date' => $day(-1), 'status' => 'on_hold']);
        $this->task('hôm qua, xong', ['end_date' => $day(-1), 'status' => 'completed']);
        $this->task('hôm qua, hủy', ['end_date' => $day(-1), 'status' => 'cancelled']);
        $this->task('hôm nay', ['end_date' => $day(0)]);
        $this->task('hôm nay, xong', ['end_date' => $day(0), 'status' => 'completed']);
        $this->task('ba ngày', ['end_date' => $day(3), 'status' => 'in_progress']);
        $this->task('bốn ngày', ['end_date' => $day(4)]);
        $this->task('không hạn');
        $this->task('kín', ['end_date' => $day(-1)], $this->hidden);

        foreach ($this->urls() as $url) {
            $this->assertSame(['hôm qua', 'hôm qua, tạm dừng'], $this->filtered($this->pm, $url, ['overdue' => 1]), $url);
            $this->assertSame(['ba ngày', 'hôm nay'], $this->filtered($this->pm, $url, ['due_soon' => 'true']), $url);
            $this->assertSame(['hôm nay'], $this->filtered($this->pm, $url, ['due_soon' => 1, 'due_soon_days' => 0]), $url);
            $this->assertSame(['ba ngày', 'bốn ngày', 'hôm nay'], $this->filtered($this->pm, $url, ['due_soon' => 1, 'due_soon_days' => 4]), $url);
            $this->assertCount(9, $this->filtered($this->pm, $url, ['overdue' => 0, 'due_soon' => 'false']), "$url: switched off");
        }
    }

    public function test_search_filter_and_refused_values(): void
    {
        $this->task('móng nhà');
        $this->task('mái', ['description' => 'phần trên móng nhà']);
        $this->task('đạt 50% khối lượng');
        $this->task('mã a_b!c');
        $this->task('mã axb');
        $this->task('kín', ['description' => 'móng nhà'], $this->hidden);

        // api/zena refuses these characters before they reach the list (InputSanitizationMiddleware, existed before).
        $this->assertSame(['mã a_b!c'], $this->filtered($this->pm, '/api/tasks', ['search' => 'b!c']), '! is a character');
        $this->assertSame([], $this->filtered($this->pm, '/api/tasks', ['search' => "x' OR '1'='1"]));
        foreach ($this->urls() as $url) {
            $this->assertSame(['mái', 'móng nhà'], $this->filtered($this->pm, $url, ['search' => 'móng nhà']), $url);
            $this->assertSame(['đạt 50% khối lượng'], $this->filtered($this->pm, $url, ['search' => '%']), "$url: % is a character");
            $this->assertSame(['mã a_b!c'], $this->filtered($this->pm, $url, ['search' => 'a_b']), "$url: _ is a character");
            $this->assertSame([], $this->filtered($this->pm, $url, ['search' => 'móng nhà', 'status' => 'completed']), "$url: with another filter");
            foreach ([['search' => ['x']], ['assignee_id' => ['x']], ['watcher_id' => ['x']], ['due_soon' => 1, 'due_soon_days' => 'x'], ['overdue' => 'abc'], ['overdue' => [1]], ['due_soon' => 'abc'], ['due_soon' => 1, 'due_soon_days' => 9999999]] as $bad) {
                $this->assertSame(422, $this->callAs($this->pm, 'GET', $url . '?' . http_build_query($bad))->getStatusCode(), $url . json_encode($bad));
            }
        }
    }
}
