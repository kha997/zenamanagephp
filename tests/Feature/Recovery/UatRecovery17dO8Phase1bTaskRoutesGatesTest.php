<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 O-8 phase 1b: the remaining everyday task routes (`api/tasks`, `api/task-assignments`,
 * `api/projects/{projectId}/tasks`) move from the parameterless role-name `rbac` gate to canonical, revocable codes.
 * Owner instruction 2026-12-10 "làm tiếp các việc còn mở"; O-8 direction (Gate 3 decision): no legacy `users.role` authority.
 *
 * No grant is added and no canonical role loses an action that works today (probed on MySQL 8.0.46, where the role-name match
 * is case-insensitive so `Finance` passes the old gate):
 * - reads need `task.view`, which all five canonical roles hold;
 * - creating a task needs `task.create`, which the controller already required;
 * - editing or deleting a task needs `task.view` at the gate, because `TaskPolicy` lets ANY assignee edit its task (a
 *   site_engineer or Finance assignee must keep that) and decides delete by PM-with-task.update or task.delete;
 * - assignment writes need `task.assign`, which `TaskPolicy::assign` already required (project PM holding task.assign).
 * Project Manager and Project Member, refused by name before although they hold these codes, now reach the routes.
 */
#[Group('uat-recovery-17')]
class UatRecovery17dO8Phase1bTaskRoutesGatesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const ROLES = ['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'];

    private Tenant $a;

    private Tenant $b;

    /** @var array<string, User> */
    private array $people = [];

    private Project $project;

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
        $this->people['legacy users.role admin'] = $this->persona($this->a, [], 'admin');
        $this->project = $this->makeProject($this->a, 'Dự án việc', ['pm_id' => (string) $this->people['Project Manager']->id]);
        foreach (['Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->addParticipant($this->project, $this->people[$role]);
        }
    }

    private function hit(User $u, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->json($method, $uri, $data);
    }

    /** Response body as readable text: JSON is decoded so Vietnamese names are not hidden behind \\u escapes. */
    private function text(TestResponse $res): string
    {
        $decoded = json_decode((string) $res->getContent(), true);

        return $decoded === null ? (string) $res->getContent() : (string) json_encode($decoded, JSON_UNESCAPED_UNICODE);
    }

    private function revoke(string $role, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', $role)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
            'permission_code' => $code, 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17d revocation case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
    }

    private function makeTask(string $name, ?User $assignee = null): Task
    {
        return Task::factory()->create([
            'tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'name' => $name, 'title' => $name,
            'created_by' => $this->people['Project Manager']->id, 'assignee_id' => $assignee?->id,
        ]);
    }

    private function makeAssignment(Task $task, User $user): string
    {
        return (string) TaskAssignment::factory()->create(['tenant_id' => $this->a->id, 'task_id' => $task->id, 'user_id' => $user->id])->id;
    }

    public function test_every_canonical_role_reads_tasks_and_assignments(): void
    {
        $task = $this->makeTask('Bản vẽ mặt bằng');
        $asg = $this->makeAssignment($task, $this->people['Project Member']);
        foreach (self::ROLES as $role) {
            foreach ([
                '/api/tasks',
                "/api/tasks?project_id={$this->project->id}",
                "/api/tasks/{$task->id}",
                "/api/projects/{$this->project->id}/tasks",
                '/api/task-assignments',
                "/api/task-assignments/{$asg}",
            ] as $uri) {
                $res = $this->hit($this->people[$role], 'GET', $uri);
                $this->assertSame(200, $res->getStatusCode(), "$role GET $uri " . $res->getContent());
            }
        }
    }

    public function test_the_project_manager_creates_a_task_and_roles_without_task_create_cannot(): void
    {
        $body = ['project_id' => (string) $this->project->id, 'status' => 'pending', 'priority' => 'medium'];
        $pm = $this->hit($this->people['Project Manager'], 'POST', '/api/tasks', $body + ['name' => 'việc của PM']);
        $this->assertSame(201, $pm->getStatusCode(), (string) $pm->getContent());
        $this->assertSame(1, DB::table('tasks')->where('name', 'việc của PM')->count());

        foreach (['Project Member', 'Finance', 'site_engineer'] as $role) {
            $res = $this->hit($this->people[$role], 'POST', '/api/tasks', $body + ['name' => "việc của $role"]);
            $this->assertSame(403, $res->getStatusCode(), "$role " . $res->getContent());
            $this->assertSame(0, DB::table('tasks')->where('name', "việc của $role")->count(), $role);
        }
    }

    public function test_any_assignee_still_edits_its_own_task_including_finance_and_site_engineer(): void
    {
        foreach (['site_engineer', 'Finance', 'Project Member'] as $role) {
            $task = $this->makeTask("việc giao $role", $this->people[$role]);
            $res = $this->hit($this->people[$role], 'PUT', "/api/tasks/{$task->id}", ['name' => "đã sửa bởi $role"]);
            $this->assertSame(200, $res->getStatusCode(), "$role " . $res->getContent());
            $this->assertSame("đã sửa bởi $role", DB::table('tasks')->where('id', $task->id)->value('name'), $role);
        }
    }

    public function test_a_non_assignee_without_authority_cannot_edit_or_delete_and_the_pm_can(): void
    {
        $task = $this->makeTask('không phải của tôi', $this->people['Project Member']);
        foreach (['site_engineer', 'Finance'] as $role) {
            $this->assertSame(403, $this->hit($this->people[$role], 'PUT', "/api/tasks/{$task->id}", ['name' => 'giả'])->getStatusCode(), $role);
            $this->assertSame(403, $this->hit($this->people[$role], 'DELETE', "/api/tasks/{$task->id}")->getStatusCode(), $role);
        }
        $this->assertSame('không phải của tôi', DB::table('tasks')->where('id', $task->id)->value('name'));

        $edit = $this->hit($this->people['Project Manager'], 'PUT', "/api/tasks/{$task->id}", ['name' => 'PM sửa']);
        $this->assertSame(200, $edit->getStatusCode(), (string) $edit->getContent());
        $this->assertSame(200, $this->hit($this->people['Project Manager'], 'DELETE', "/api/tasks/{$task->id}")->getStatusCode());
        $this->assertSame(0, DB::table('tasks')->where('id', $task->id)->whereNull('deleted_at')->count());
    }

    public function test_only_the_project_manager_changes_or_removes_assignments(): void
    {
        $task = $this->makeTask('việc phân công');
        $asg = $this->makeAssignment($task, $this->people['Project Member']);
        foreach (['super_admin', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->assertSame(403, $this->hit($this->people[$role], 'PUT', "/api/task-assignments/{$asg}", ['notes' => "sửa bởi $role"])->getStatusCode(), $role);
            $this->assertSame(403, $this->hit($this->people[$role], 'DELETE', "/api/task-assignments/{$asg}")->getStatusCode(), $role);
        }
        $this->assertSame(1, DB::table('task_assignments')->where('id', $asg)->count());
        $ok = $this->hit($this->people['Project Manager'], 'PUT', "/api/task-assignments/{$asg}", ['notes' => 'PM ghi chú']);
        $this->assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        $this->assertSame('PM ghi chú', DB::table('task_assignments')->where('id', $asg)->value('notes'));
        $this->assertSame(200, $this->hit($this->people['Project Manager'], 'DELETE', "/api/task-assignments/{$asg}")->getStatusCode());
    }

    public function test_a_legacy_users_role_value_alone_no_longer_opens_these_routes(): void
    {
        $task = $this->makeTask('cũ');
        foreach ([['GET', '/api/tasks'], ['GET', "/api/tasks/{$task->id}"], ['GET', '/api/task-assignments'], ['POST', '/api/tasks']] as [$m, $uri]) {
            $res = $this->hit($this->people['legacy users.role admin'], $m, $uri, ['project_id' => (string) $this->project->id, 'name' => 'legacy']);
            $this->assertSame(403, $res->getStatusCode(), "$m $uri");
        }
        $this->assertSame(0, DB::table('tasks')->where('name', 'legacy')->count());
    }

    public function test_revoked_codes_are_refused(): void
    {
        $task = $this->makeTask('thu hồi', $this->people['site_engineer']);
        $this->revoke('site_engineer', 'task.view');
        $this->assertSame(403, $this->hit($this->people['site_engineer'], 'GET', "/api/tasks/{$task->id}")->getStatusCode());
        $this->assertSame(403, $this->hit($this->people['site_engineer'], 'PUT', "/api/tasks/{$task->id}", ['name' => 'không được'])->getStatusCode());
        $this->assertSame('thu hồi', DB::table('tasks')->where('id', $task->id)->value('name'));
        $this->revoke('Project Manager', 'task.create');
        $this->assertSame(403, $this->hit($this->people['Project Manager'], 'POST', '/api/tasks', ['project_id' => (string) $this->project->id, 'name' => 'bị thu hồi'])->getStatusCode());
        $this->assertSame(0, DB::table('tasks')->where('name', 'bị thu hồi')->count());
    }

    public function test_another_company_reads_and_changes_nothing(): void
    {
        $task = $this->makeTask('bí mật A');
        $asg = $this->makeAssignment($task, $this->people['Project Member']);
        $pmB = $this->persona($this->b, ['Project Manager']);
        $this->assertContains($this->hit($pmB, 'GET', "/api/tasks/{$task->id}")->getStatusCode(), [403, 404]);
        // Control: the check can see the name when it is there (company A's own PM).
        $this->assertStringContainsString('bí mật A', $this->text($this->hit($this->people['Project Manager'], 'GET', '/api/tasks')));
        $this->assertStringNotContainsString('bí mật A', $this->text($this->hit($pmB, 'GET', '/api/tasks')));
        $this->assertContains($this->hit($pmB, 'GET', "/api/task-assignments/{$asg}")->getStatusCode(), [403, 404]);
        $this->hit($pmB, 'PUT', "/api/tasks/{$task->id}", ['name' => 'B sửa']);
        $this->hit($pmB, 'DELETE', "/api/task-assignments/{$asg}");
        $this->assertSame('bí mật A', DB::table('tasks')->where('id', $task->id)->value('name'));
        $this->assertSame(1, DB::table('task_assignments')->where('id', $asg)->count());
    }

    public function test_the_routes_carry_a_permission_code_and_not_the_parameterless_gate(): void
    {
        $expected = [
            'GET api/tasks' => 'task.view',
            'POST api/tasks' => 'task.create',
            'GET api/tasks/{task}' => 'task.view',
            'PUT api/tasks/{task}' => 'task.view',
            'PATCH api/tasks/{task}' => 'task.view',
            'DELETE api/tasks/{task}' => 'task.view',
            'GET api/projects/{projectId}/tasks' => 'task.view',
            'GET api/task-assignments' => 'task.view',
            'POST api/task-assignments' => 'task.assign',
            'GET api/task-assignments/{task_assignment}' => 'task.view',
            'PUT api/task-assignments/{task_assignment}' => 'task.assign',
            'PATCH api/task-assignments/{task_assignment}' => 'task.assign',
            'DELETE api/task-assignments/{task_assignment}' => 'task.assign',
        ];
        $gate = \App\Http\Middleware\RoleBasedAccessControlMiddleware::class;
        $found = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $m) {
                $key = "$m " . $route->uri();
                if (!isset($expected[$key])) {
                    continue;
                }
                $mw = app('router')->gatherRouteMiddleware($route);
                $found[$key] = true;
                $this->assertContains($gate . ':' . $expected[$key], $mw, $key);
                $this->assertNotContains($gate, $mw, "$key still has the parameterless gate");
            }
        }
        $this->assertCount(count($expected), $found);
        $names = [];
        foreach (['tasks', 'task-assignments'] as $r) {
            foreach (['index', 'store', 'show', 'update', 'destroy'] as $a) {
                $names[] = "$r.$a";
            }
        }
        foreach ($names as $n) {
            $this->assertTrue(Route::has($n), "route name $n kept");
        }
    }
}
