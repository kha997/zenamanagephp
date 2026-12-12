<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 backlog S0.5, Owner decision 2026-12-12 "Chọn W1": the app's Projects page (`/app/projects`) and Tasks page
 * (`/app/tasks`) show only the projects a user leads or takes part in, and only tasks of those projects. The company Owner
 * (canonical Owner authority) sees every project and task of its company. Both pages need `project.view`. No grant.
 * Same rule as S0.4 (the project list API) and the dashboards: `DashboardProjectScope`.
 */
#[Group('uat-recovery-17')]
class UatRecovery17gS05AppProjectsTasksPagesScopeTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const ROLES = ['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'];

    private Tenant $a;

    private Tenant $b;

    /** @var array<string, User> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        foreach (self::ROLES as $role) {
            $this->people[$role] = $this->persona($this->a, [$role]);
        }
        $pm = $this->people['Project Manager'];
        $projects = [];
        $projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung', ['pm_id' => (string) $pm->id]);
        foreach (['Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->addParticipant($projects['Chung'], $this->people[$role]);
        }
        $projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng');
        $projects['Đã rời'] = $this->makeProject($this->a, 'Dự án Đã rời');
        $this->addParticipant($projects['Đã rời'], $this->people['Finance'], true);
        $projects['Kế toán'] = $this->makeProject($this->a, 'Dự án Kế toán');
        $this->addParticipant($projects['Kế toán'], $this->people['Finance']);
        $projects['Công ty B'] = $this->makeProject($this->b, 'Dự án Công ty B');
        foreach ($projects as $key => $project) {
            Task::factory()->create([
                'tenant_id' => $project->tenant_id, 'project_id' => $project->id,
                'name' => "Việc của $key", 'title' => "Việc của $key", 'status' => 'pending', 'progress_percent' => 0,
            ]);
        }
    }

    private function page(User $u, string $uri): TestResponse
    {
        return $this->actingAs($u)->get($uri);
    }

    /** Which of the given names appear on the page, sorted. */
    private function shown(User $u, string $uri, array $names): array
    {
        $res = $this->page($u, $uri);
        $this->assertSame(200, $res->getStatusCode(), "$uri " . substr((string) $res->getContent(), 0, 300));
        $html = (string) $res->getContent();
        $seen = array_values(array_filter($names, fn ($n) => str_contains($html, $n)));
        sort($seen);

        return $seen;
    }

    private const PROJECTS = ['Dự án Chung', 'Dự án Riêng', 'Dự án Đã rời', 'Dự án Kế toán', 'Dự án Công ty B'];

    private const TASKS = ['Việc của Chung', 'Việc của Riêng', 'Việc của Đã rời', 'Việc của Kế toán', 'Việc của Công ty B'];

    public function test_the_owner_sees_every_project_and_task_of_its_company_only(): void
    {
        $owner = $this->people['super_admin'];
        $this->assertSame(['Dự án Chung', 'Dự án Kế toán', 'Dự án Riêng', 'Dự án Đã rời'], $this->shown($owner, '/app/projects', self::PROJECTS));
        $this->assertSame(['Việc của Chung', 'Việc của Kế toán', 'Việc của Riêng', 'Việc của Đã rời'], $this->shown($owner, '/app/tasks', self::TASKS));
    }

    public function test_every_other_role_sees_only_its_own_projects_on_the_projects_page(): void
    {
        foreach (['Project Manager', 'Project Member', 'site_engineer'] as $role) {
            $this->assertSame(['Dự án Chung'], $this->shown($this->people[$role], '/app/projects', self::PROJECTS), $role);
        }
        $this->assertSame(['Dự án Chung', 'Dự án Kế toán'], $this->shown($this->people['Finance'], '/app/projects', self::PROJECTS), 'Finance: own projects; a removed participation does not count');
    }

    public function test_every_other_role_sees_only_tasks_of_its_own_projects_on_the_tasks_page(): void
    {
        foreach (['Project Manager', 'Project Member', 'site_engineer'] as $role) {
            $this->assertSame(['Việc của Chung'], $this->shown($this->people[$role], '/app/tasks', self::TASKS), $role);
        }
        $this->assertSame(['Việc của Chung', 'Việc của Kế toán'], $this->shown($this->people['Finance'], '/app/tasks', self::TASKS));
        // The tasks page also names each task's project: no other project's name appears.
        $html = (string) $this->page($this->people['Project Member'], '/app/tasks')->getContent();
        foreach (['Dự án Riêng', 'Dự án Đã rời', 'Dự án Kế toán', 'Dự án Công ty B'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html, $hidden);
        }
    }

    /**
     * Owner decision 2026-12-12 "Chọn T1": the Tasks page also lists any task assigned to the user (assigned_to, assignee_id
     * or a secondary task_assignments row), even in a project the user no longer leads or takes part in. Only that task: the
     * project's other tasks stay hidden.
     */
    public function test_t1_a_task_assigned_to_the_user_stays_on_the_tasks_page_and_nothing_else_of_that_project(): void
    {
        $riêng = Project::query()->where('name', 'Dự án Riêng')->firstOrFail();
        $formerPm = $this->persona($this->a, ['Project Manager']);
        $byColumn = $this->persona($this->a, ['site_engineer']);
        $secondary = $this->persona($this->a, ['Project Member']);
        Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $riêng->id, 'name' => 'Việc PM cũ', 'title' => 'Việc PM cũ',
            'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => (string) $formerPm->id]);
        $main = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $riêng->id, 'name' => 'Việc giao chính', 'title' => 'Việc giao chính',
            'status' => 'pending', 'progress_percent' => 0]);
        // Raw write: the model copies assignee_id into assigned_to on save, which would hide a missing assignee_id branch.
        DB::table('tasks')->where('id', $main->id)->update(['assignee_id' => (string) $byColumn->id, 'assigned_to' => null]);
        $sec = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $riêng->id, 'name' => 'Việc giao phụ', 'title' => 'Việc giao phụ',
            'status' => 'pending', 'progress_percent' => 0]);
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'task_id' => (string) $sec->id,
            'user_id' => (string) $secondary->id, 'role' => 'assignee', 'split_percent' => 100, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $observer = $this->persona($this->a, ['Project Member']);
        $watched = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $riêng->id, 'name' => 'Việc theo dõi', 'title' => 'Việc theo dõi',
            'status' => 'pending', 'progress_percent' => 0]);
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'task_id' => (string) $watched->id,
            'user_id' => (string) $observer->id, 'role' => 'observer', 'split_percent' => 0, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $all = array_merge(self::TASKS, ['Việc PM cũ', 'Việc giao chính', 'Việc giao phụ', 'Việc theo dõi']);

        $this->assertSame(['Việc PM cũ'], $this->shown($formerPm, '/app/tasks', $all), 'former PM still assigned');
        $this->assertSame(['Việc giao chính'], $this->shown($byColumn, '/app/tasks', $all), 'assignee_id');
        $this->assertSame(['Việc giao phụ'], $this->shown($secondary, '/app/tasks', $all), 'secondary assignee in no project');
        $this->assertSame([], $this->shown($observer, '/app/tasks', $all), 'an observer row is not an assignment');
        // The Projects page is not widened by T1: none of them leads or takes part in a project.
        foreach ([$formerPm, $byColumn, $secondary] as $u) {
            $this->assertSame([], $this->shown($u, '/app/projects', self::PROJECTS));
        }
        // The Owner still sees every task.
        $owner = $this->shown($this->people['super_admin'], '/app/tasks', $all);
        $this->assertContains('Việc giao phụ', $owner);
        $this->assertNotContains('Việc của Công ty B', $owner);
    }

    public function test_t1_never_lists_another_companys_task_even_if_it_names_the_user(): void
    {
        $user = $this->persona($this->a, ['Project Member']);
        $foreign = Project::query()->where('name', 'Dự án Công ty B')->firstOrFail();
        $t1 = Task::factory()->create(['tenant_id' => $this->b->id, 'project_id' => $foreign->id, 'name' => 'Việc B giao A', 'title' => 'Việc B giao A',
            'status' => 'pending', 'progress_percent' => 0]);
        DB::table('tasks')->where('id', $t1->id)->update(['assigned_to' => (string) $user->id, 'assignee_id' => (string) $user->id]);
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->b->id, 'task_id' => (string) $t1->id,
            'user_id' => (string) $user->id, 'role' => 'assignee', 'split_percent' => 100, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame([], $this->shown($user, '/app/tasks', ['Việc B giao A', 'Việc của Công ty B', 'Dự án Công ty B']));
    }

    public function test_a_user_in_no_project_sees_empty_pages(): void
    {
        $loner = $this->persona($this->a, ['Project Member']);
        $this->assertSame([], $this->shown($loner, '/app/projects', self::PROJECTS));
        $this->assertSame([], $this->shown($loner, '/app/tasks', self::TASKS));
    }

    public function test_both_pages_need_project_view_and_a_role_name_alone_is_not_the_owner(): void
    {
        $legacy = $this->persona($this->a, [], 'admin');
        // The web gate refuses a browser visit with a redirect back and an error flash (not the page).
        foreach (['/app/projects', '/app/tasks'] as $uri) {
            $res = $this->page($legacy, $uri);
            $this->assertSame(302, $res->getStatusCode(), "legacy users.role alone: $uri");
            $res->assertSessionHas('error');
            $this->assertStringNotContainsString('Dự án Chung', (string) $res->getContent(), $uri);
        }

        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', 'admin.company.manage')->value('id'),
            'permission_code' => 'admin.company.manage', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17g owner authority case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
        $this->assertSame([], $this->shown($this->people['super_admin'], '/app/projects', self::PROJECTS), 'super_admin without admin.company.manage is not the Owner');
    }

    public function test_the_pages_carry_the_project_view_gate(): void
    {
        $gate = \App\Http\Middleware\RoleBasedAccessControlMiddleware::class;
        foreach (['app.projects', 'app.tasks'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains($gate . ':project.view', app('router')->gatherRouteMiddleware($route), $name);
        }
    }
}
