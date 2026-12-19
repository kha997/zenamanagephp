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
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 O-8 phase 1 (owner direction B, 2026-12-04; owner 2026-12-09: "Làm tiếp").
 *
 * The dashboard task-assignment routes (`api/dashboard/...` and `api/v1/dashboard/...`: task assignments, assignment
 * update/delete, a user's assignments and stats) were behind the parameterless `rbac` gate, i.e. one of 12 role NAMES or the
 * legacy `users.role` text. The canonical Project Manager and Project Member were refused by name; a legacy `users.role` value
 * alone was let in. They now need canonical, revocable codes: reads `task.view`, writes `task.assign` (the controller still
 * also requires the project PM through TaskPolicy::assign). No grant is added: every canonical role that passed before
 * (Owner, site_engineer) holds `task.view`, and none of them held a working write before (TaskPolicy::assign).
 */
#[Group('uat-recovery-17')]
class UatRecovery17bO8Phase1DashboardAssignmentGatesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const READS = ['dashboard tasks.assignments.index', 'dashboard users.assignments.index', 'dashboard users.assignments.stats'];

    private Tenant $a;

    private Tenant $b;

    /** @var array<string, User> */
    private array $people = [];

    private Project $project;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        foreach (['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->people[$role] = $this->persona($this->a, [$role]);
        }
        $this->people['legacy users.role admin'] = $this->persona($this->a, [], 'admin');
        $this->people['legacy users.role project_manager'] = $this->persona($this->a, [], 'project_manager');
        $this->project = $this->makeProject($this->a, 'Dự án O-8', ['pm_id' => (string) $this->people['Project Manager']->id]);
        $this->addParticipant($this->project, $this->people['Project Member']);
        $this->task = Task::factory()->create([
            'tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'name' => 'Vẽ chi tiết cầu thang',
            'title' => 'Vẽ chi tiết cầu thang', 'status' => 'pending', 'created_by' => $this->people['Project Manager']->id,
        ]);
    }

    private function hit(User $u, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->json($method, $uri, $data);
    }

    /** @return array<string, string> */
    private function readUris(string $prefix): array
    {
        $member = (string) $this->people['Project Member']->id;

        // Literal paths (no interpolated prefix) so the SSOT orphan-route lint can resolve each one.
        return $prefix === 'dashboard' ? [
            'tasks.assignments.index' => "/api/dashboard/tasks/{$this->task->id}/assignments",
            'users.assignments.index' => "/api/dashboard/users/{$member}/assignments",
            'users.assignments.stats' => "/api/dashboard/users/{$member}/assignments/stats",
        ] : [
            'tasks.assignments.index' => "/api/v1/dashboard/tasks/{$this->task->id}/assignments",
            'users.assignments.index' => "/api/v1/dashboard/users/{$member}/assignments",
            'users.assignments.stats' => "/api/v1/dashboard/users/{$member}/assignments/stats",
        ];
    }

    private function revoke(string $role, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', $role)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
            'permission_code' => $code, 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17b revocation case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
    }

    public function test_every_canonical_role_holding_task_view_reads_and_nobody_who_could_read_before_loses_it(): void
    {
        // OWN-2026-024 S0.16: a task's assignees follow the rule for seeing the task (VisibleTaskScope), so this gate test puts
        // the staff roles that do not lead the project on it, and checks first that each may see the task. Who may not see a
        // task is covered by UatRecovery17qS16TaskAssignmentsDependenciesTest.
        foreach (['Finance', 'site_engineer'] as $role) {
            $this->addParticipant($this->project, $this->people[$role]);
        }
        foreach (['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->assertTrue(\App\Support\VisibleTaskScope::allowsFor($this->people[$role], (string) $this->task->id), "$role may see the task");
        }
        foreach (['dashboard', 'v1/dashboard'] as $prefix) {
            foreach ($this->readUris($prefix) as $label => $uri) {
                foreach (['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
                    $res = $this->hit($this->people[$role], 'GET', $uri);
                    $this->assertSame(200, $res->getStatusCode(), "$role $prefix $label " . $res->getContent());
                }
            }
        }
    }

    public function test_a_legacy_users_role_value_alone_no_longer_opens_these_routes(): void
    {
        foreach (['legacy users.role admin', 'legacy users.role project_manager'] as $who) {
            foreach (['dashboard', 'v1/dashboard'] as $prefix) {
                foreach ($this->readUris($prefix) as $label => $uri) {
                    $this->assertSame(403, $this->hit($this->people[$who], 'GET', $uri)->getStatusCode(), "$who $prefix $label");
                }
            }
        }
    }

    public function test_a_revoked_task_view_is_refused(): void
    {
        $this->revoke('Project Member', 'task.view');
        foreach ($this->readUris('dashboard') as $label => $uri) {
            $this->assertSame(403, $this->hit($this->people['Project Member'], 'GET', $uri)->getStatusCode(), $label);
        }
    }

    public function test_the_pm_assigns_through_the_dashboard_and_the_owner_still_cannot(): void
    {
        $lan = (string) $this->people['Project Member']->id;
        $uri = "/api/dashboard/tasks/{$this->task->id}/assignments";

        $owner = $this->hit($this->people['super_admin'], 'POST', $uri, ['user_id' => $lan, 'role' => 'assignee', 'split_percent' => 100]);
        $this->assertSame(403, $owner->getStatusCode(), (string) $owner->getContent());
        $this->assertSame(0, DB::table('task_assignments')->where('task_id', $this->task->id)->count());

        $pm = $this->hit($this->people['Project Manager'], 'POST', $uri, ['user_id' => $lan, 'role' => 'assignee', 'split_percent' => 100]);
        $this->assertContains($pm->getStatusCode(), [200, 201], (string) $pm->getContent());
        $this->assertSame(1, DB::table('task_assignments')->where('task_id', $this->task->id)->where('user_id', $lan)->count());

        $this->revoke('Project Manager', 'task.assign');
        $id = (string) DB::table('task_assignments')->where('task_id', $this->task->id)->value('id');
        $this->assertSame(403, $this->hit($this->people['Project Manager'], 'DELETE', "/api/dashboard/assignments/{$id}")->getStatusCode());
        $this->assertSame(1, DB::table('task_assignments')->where('task_id', $this->task->id)->count());
    }

    public function test_another_company_reads_nothing(): void
    {
        $ownerB = $this->persona($this->b, ['super_admin']);
        $res = $this->hit($ownerB, 'GET', "/api/dashboard/tasks/{$this->task->id}/assignments");
        $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
        $member = (string) $this->people['Project Member']->id;
        $res = $this->hit($ownerB, 'GET', "/api/dashboard/users/{$member}/assignments");
        $this->assertSame([], $res->json('data'));
    }

    public function test_the_twelve_routes_carry_a_permission_code_and_not_the_parameterless_gate(): void
    {
        $expected = [];
        foreach (['api/dashboard', 'api/v1/dashboard'] as $p) {
            $expected["GET {$p}/tasks/{taskId}/assignments"] = 'rbac:task.view';
            $expected["GET {$p}/users/{userId}/assignments"] = 'rbac:task.view';
            $expected["GET {$p}/users/{userId}/assignments/stats"] = 'rbac:task.view';
            $expected["POST {$p}/tasks/{taskId}/assignments"] = 'rbac:task.assign';
            $expected["PUT {$p}/assignments/{assignmentId}"] = 'rbac:task.assign';
            $expected["DELETE {$p}/assignments/{assignmentId}"] = 'rbac:task.assign';
        }
        $found = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $m) {
                $key = "$m " . $route->uri();
                if (!isset($expected[$key])) {
                    continue;
                }
                $mw = app('router')->gatherRouteMiddleware($route);
                $found[$key] = true;
                $this->assertContains(\App\Http\Middleware\RoleBasedAccessControlMiddleware::class . ':' . substr($expected[$key], 5), $mw, $key);
                $this->assertNotContains(\App\Http\Middleware\RoleBasedAccessControlMiddleware::class, $mw, "$key still has the parameterless gate");
            }
        }
        $this->assertCount(12, $found);
    }
}
