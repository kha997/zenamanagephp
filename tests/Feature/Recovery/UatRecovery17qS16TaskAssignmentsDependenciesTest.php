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
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.16 (Owner instruction 2026-12-18, relayed: "Làm tiếp việc còn mở").
 *
 * A task's assignments and dependencies follow the rule for seeing the task (VisibleTaskScope, S0.5/S0.6; acting on it,
 * S0.12/S0.13): its project is one the user leads or takes part in, or the task is really assigned to the user; the Owner
 * (canonical Owner authority) sees any task of its company. A task the user may not see is answered exactly like a missing
 * one, when opening, listing, creating or changing its assignments and when reading or adding its dependencies, and a hidden
 * task cannot be named as a dependency either. No grant.
 *
 * Every hidden-vs-missing comparison is made with APP_DEBUG off and on (CI runs with it on), with the requests made from one
 * line, so the answers can only differ in what the code does.
 */
#[Group('uat-recovery-17')]
class UatRecovery17qS16TaskAssignmentsDependenciesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm;

    private User $worker;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = $b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->worker = $this->persona($this->a, ['Project Member']);
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zq', ['pm_id' => (string) $this->pm->id, 'code' => 'ZQ-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zq', ['code' => 'ZQ-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zq', ['code' => 'ZQ-B']);
        // A test-owned role with the dependency codes, which no canonical role holds, so the test shows the visibility rule and
        // not a missing permission. No production grant is changed.
        $this->grant($this->pm, ['task.dependencies.view', 'task.dependencies.add']);
    }

    /** @param list<string> $codes */
    private function grant(User $u, array $codes): void
    {
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'S16 test dependencies ' . $roleId, 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($codes as $code) {
            $permissionId = (string) DB::table('permissions')->where('name', $code)->value('id');
            $this->assertNotSame('', $permissionId, "permission $code exists");
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('user_roles')->insert(['user_id' => (string) $u->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
    }

    private function api(User $u): self
    {
        Sanctum::actingAs($u);
        // api/v1 authenticates with the 'api' guard, the others with sanctum.
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json']);
    }

    private function task(string $key): Task
    {
        $project = $this->projects[$key];

        return Task::factory()->create([
            'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'name' => "Zq việc $key", 'title' => "Zq việc $key",
            'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
        ]);
    }

    private function assignment(Task $task, User $user, string $role = 'reviewer'): string
    {
        return (string) TaskAssignment::factory()->create([
            'task_id' => (string) $task->id, 'tenant_id' => (string) $task->tenant_id, 'user_id' => (string) $user->id,
            'assigned_by' => (string) $this->owner->id, 'role' => $role, 'split_percent' => 10, 'notes' => 'Zq ghi chú',
        ])->id;
    }

    /** Status and body, with per-request ids and the requested id itself masked, so "hidden" and "missing" can be compared. */
    private function shape(TestResponse $res, string $requestedId): array
    {
        $body = str_replace($requestedId, '{ID}', (string) $res->getContent());
        $json = json_decode($body, true);
        if (is_array($json)) {
            array_walk_recursive($json, static function (&$value, $key): void {
                if (in_array($key, ['request_id', 'trace_id', 'timestamp', 'correlation_id', 'error_id'], true)
                    || ($key === 'id' && is_string($value) && str_starts_with($value, 'req_'))) {
                    $value = '{X}';
                }
            });
            $body = $json;
        }

        return [$res->getStatusCode(), $body];
    }

    /**
     * $call(User, id) made by the PM must answer a hidden id and another company's id exactly like a missing one, with
     * APP_DEBUG off and on. All three requests are made from the same line.
     *
     * @param callable(User, string): TestResponse $call
     */
    private function assertLikeMissing(string $label, callable $call, string $hidden, string $foreign, ?int $status = 404): void
    {
        $missing = (string) Str::ulid();
        $debug = config('app.debug');
        foreach ([false, true] as $on) {
            config(['app.debug' => $on]);
            $mode = $on ? 'debug on' : 'debug off';
            $shapes = [];
            foreach (['missing' => $missing, 'hidden' => $hidden, 'foreign' => $foreign] as $which => $id) {
                $shapes[$which] = $this->shape($call($this->pm, $id), $id);
            }
            if ($status !== null) {
                $this->assertSame($status, $shapes['missing'][0], "$label ($mode): missing is $status: " . json_encode($shapes['missing']));
            }
            $this->assertSame($shapes['missing'], $shapes['hidden'], "$label ($mode): hidden answered like missing");
            $this->assertSame($shapes['missing'], $shapes['foreign'], "$label ($mode): another company answered like missing");
        }
        config(['app.debug' => $debug]);
    }

    private function row(string $table, string $id): array
    {
        return (array) DB::table($table)->where('id', $id)->first();
    }

    public function test_one_assignment_and_a_tasks_assignees_open_only_for_a_task_the_user_may_see(): void
    {
        [$visible, $hidden, $foreign] = [$this->task('Chung'), $this->task('Riêng'), $this->task('Công ty B')];
        $rows = [
            'visible' => $this->assignment($visible, $this->worker),
            'hidden' => $this->assignment($hidden, $this->worker),
            'foreign' => $this->assignment($foreign, $this->persona($this->b, ['Project Member'])),
        ];
        // The PM is really assigned to a task of the hidden project: it sees that task, as on the task list (no loss).
        $mine = $this->task('Riêng');
        $rows['mine'] = $this->assignment($mine, $this->pm, 'assignee');

        $byId = [
            'show api/task-assignments' => fn (User $u, string $id) => $this->api($u)->getJson("/api/task-assignments/$id"),
            'show api/v1/task-assignments' => fn (User $u, string $id) => $this->api($u)->getJson("/api/v1/task-assignments/$id"),
        ];
        foreach ($byId as $label => $open) {
            $this->assertTrue($open($this->pm, $rows['visible'])->isSuccessful(), "$label: PM opens its own project's assignment");
            $this->assertLikeMissing($label, $open, $rows['hidden'], $rows['foreign']);
            $this->assertTrue($open($this->pm, $rows['mine'])->isSuccessful(), "$label: the PM's own assignment, as on the task list");
            $this->assertTrue($open($this->owner, $rows['hidden'])->isSuccessful(), "$label: the Owner opens any of its company");
        }

        $byTask = [
            'api/dashboard/tasks/{id}/assignments' => fn (User $u, string $id) => $this->api($u)->getJson("/api/dashboard/tasks/$id/assignments"),
            'api/v1/dashboard/tasks/{id}/assignments' => fn (User $u, string $id) => $this->api($u)->getJson("/api/v1/dashboard/tasks/$id/assignments"),
            'api/zena/tasks/{id}/dependencies' => fn (User $u, string $id) => $this->api($u)->getJson("/api/zena/tasks/$id/dependencies"),
        ];
        foreach ($byTask as $label => $open) {
            $ok = $open($this->pm, (string) $visible->id);
            $this->assertTrue($ok->isSuccessful(), "$label: PM opens its own project's task: " . $ok->getStatusCode() . ' ' . substr((string) $ok->getContent(), 0, 300));
            $this->assertLikeMissing($label, $open, (string) $hidden->id, (string) $foreign->id);
            $this->assertTrue($open($this->pm, (string) $mine->id)->isSuccessful(), "$label: a task assigned to the PM, as on the task list");
            $this->assertTrue($open($this->owner, (string) $hidden->id)->isSuccessful(), "$label: the Owner opens any task of its company");
        }
    }

    public function test_assignment_lists_show_only_tasks_the_user_may_see(): void
    {
        [$visible, $hidden] = [$this->task('Chung'), $this->task('Riêng')];
        $rows = ['visible' => $this->assignment($visible, $this->worker), 'hidden' => $this->assignment($hidden, $this->worker)];
        $lists = [
            'api/task-assignments' => '/api/task-assignments',
            'api/task-assignments?user_id' => '/api/task-assignments?user_id=' . $this->worker->id,
            'api/dashboard/users/{id}/assignments' => "/api/dashboard/users/{$this->worker->id}/assignments",
            'api/v1/dashboard/users/{id}/assignments' => "/api/v1/dashboard/users/{$this->worker->id}/assignments",
        ];
        foreach ($lists as $label => $url) {
            $pm = $this->api($this->pm)->getJson($url);
            $pm->assertSuccessful();
            $this->assertStringContainsString($rows['visible'], (string) $pm->getContent(), "$label: PM lists its own project's assignment");
            $this->assertStringNotContainsString($rows['hidden'], (string) $pm->getContent(), "$label: not a hidden task's assignment");
            $this->assertStringNotContainsString('Zq việc Riêng', (string) $pm->getContent(), "$label: nor the hidden task");
            $owner = (string) $this->api($this->owner)->getJson($url)->assertSuccessful()->getContent();
            $this->assertStringContainsString($rows['hidden'], $owner, "$label: the Owner lists every task of its company");
        }

        // Filtered by task: a hidden task lists like a missing one (nothing).
        $byTask = [
            'api/task-assignments?task_id' => fn (User $u, string $id) => $this->api($u)->getJson("/api/task-assignments?task_id=$id"),
            'api/v1/task-assignments?task_id' => fn (User $u, string $id) => $this->api($u)->getJson("/api/v1/task-assignments?task_id=$id"),
        ];
        $foreign = $this->task('Công ty B');
        foreach ($byTask as $label => $list) {
            $this->assertStringContainsString($rows['visible'], (string) $list($this->pm, (string) $visible->id)->assertSuccessful()->getContent(), "$label: control");
            $this->assertLikeMissing($label, $list, (string) $hidden->id, (string) $foreign->id, 200);
            if ($label === 'api/v1/task-assignments?task_id') {
                // This route's gate needs task.assign, which the Owner role does not hold (before and after this change).
                $this->assertSame(403, $list($this->owner, (string) $hidden->id)->getStatusCode(), "$label: the Owner, refused by the gate");
                continue;
            }
            $this->assertStringContainsString($rows['hidden'], (string) $list($this->owner, (string) $hidden->id)->getContent(), "$label: the Owner");
        }
    }

    public function test_creating_an_assignment_on_a_hidden_task_is_answered_like_a_missing_task(): void
    {
        [$visible, $hidden, $foreign] = [$this->task('Chung'), $this->task('Riêng'), $this->task('Công ty B')];
        $body = ['user_id' => (string) $this->worker->id, 'role' => 'reviewer', 'split_percent' => 20];
        $routes = [
            'api/dashboard/tasks/{id}/assignments' => fn (User $u, string $id) => $this->api($u)->postJson("/api/dashboard/tasks/$id/assignments", $body),
            'api/v1/dashboard/tasks/{id}/assignments' => fn (User $u, string $id) => $this->api($u)->postJson("/api/v1/dashboard/tasks/$id/assignments", $body),
            'api/v1/task-assignments' => fn (User $u, string $id) => $this->api($u)->postJson('/api/v1/task-assignments', $body + ['task_id' => $id]),
        ];
        foreach ($routes as $label => $create) {
            $this->assertLikeMissing($label, $create, (string) $hidden->id, (string) $foreign->id);
            $this->assertSame(0, DB::table('task_assignments')->whereIn('task_id', [(string) $hidden->id, (string) $foreign->id])->count(), "$label: nothing written");
            $ok = $create($this->pm, (string) $visible->id);
            $this->assertSame(201, $ok->getStatusCode(), "$label: control, PM assigns on its own project: " . substr((string) $ok->getContent(), 0, 300));
            DB::table('task_assignments')->where('task_id', (string) $visible->id)->delete();
        }
    }

    public function test_changing_an_assignment_of_a_hidden_task_is_answered_like_a_missing_one(): void
    {
        [$visible, $hidden, $foreign] = [$this->task('Chung'), $this->task('Riêng'), $this->task('Công ty B')];
        $rows = [
            'visible' => $this->assignment($visible, $this->worker),
            'hidden' => $this->assignment($hidden, $this->worker),
            'foreign' => $this->assignment($foreign, $this->persona($this->b, ['Project Member'])),
        ];
        $before = [$this->row('task_assignments', $rows['hidden']), $this->row('task_assignments', $rows['foreign'])];
        $routes = [];
        foreach (['/api/dashboard/assignments/{id}', '/api/v1/dashboard/assignments/{id}', '/api/task-assignments/{id}', '/api/v1/task-assignments/{id}'] as $uri) {
            $routes["PUT $uri"] = fn (User $u, string $id) => $this->api($u)->putJson(str_replace('{id}', $id, $uri), ['split_percent' => 30]);
        }
        foreach ($routes as $label => $change) {
            $this->assertLikeMissing($label, $change, $rows['hidden'], $rows['foreign']);
            $this->assertSame($before, [$this->row('task_assignments', $rows['hidden']), $this->row('task_assignments', $rows['foreign'])], "$label: not changed");
            $ok = $change($this->pm, $rows['visible']);
            $this->assertTrue($ok->isSuccessful(), "$label: control, PM changes its own project's assignment: " . substr((string) $ok->getContent(), 0, 300));
        }
    }

    public function test_a_dependency_is_added_only_between_tasks_the_user_may_see(): void
    {
        [$visible, $other, $hidden, $foreign] = [$this->task('Chung'), $this->task('Chung'), $this->task('Riêng'), $this->task('Công ty B')];
        $add = fn (string $taskId, string $dependencyId) => $this->api($this->pm)->postJson("/api/zena/tasks/$taskId/dependencies", ['dependency_id' => $dependencyId]);

        // On a hidden task.
        $this->assertLikeMissing('hidden task', fn (User $u, string $id) => $add($id, (string) $other->id), (string) $hidden->id, (string) $foreign->id);
        // Naming a hidden task as the dependency of a task the PM may see (before: linked, and the answer showed the hidden task).
        $this->assertLikeMissing('hidden dependency', fn (User $u, string $id) => $add((string) $visible->id, $id), (string) $hidden->id, (string) $foreign->id, 422);
        $this->assertSame(0, DB::table('task_dependencies')->count(), 'no dependency written');

        $ok = $add((string) $visible->id, (string) $other->id);
        $this->assertTrue($ok->isSuccessful(), 'control, two tasks of its own project: ' . substr((string) $ok->getContent(), 0, 300));
        $this->assertTrue(DB::table('task_dependencies')->where('task_id', (string) $visible->id)->where('dependency_id', (string) $other->id)->exists());
    }

    /**
     * Seeing a task is not the authority to act on it: a user who may see the task (it takes part in the project) but is not
     * its project's PM is still refused by the permission check (403) on every create, change and add-dependency route, and
     * nothing is written. The older guard tests reach these checks with actors who may no longer see the task (they get 404
     * first), so this keeps each check pinned.
     */
    public function test_seeing_a_task_does_not_give_the_authority_to_assign_or_link(): void
    {
        $member = $this->persona($this->a, ['Project Manager']);
        $this->addParticipant($this->projects['Chung'], $member);
        $this->grant($member, ['task.dependencies.add']);
        [$task, $other] = [$this->task('Chung'), $this->task('Chung')];
        $row = $this->assignment($task, $this->worker);
        $this->assertTrue(\App\Support\VisibleTaskScope::allowsFor($member, (string) $task->id), 'precondition: it may see the task');
        $this->assertTrue($member->hasPermission('task.assign'), 'precondition: it holds task.assign, so the route gate lets it in');

        $body = ['user_id' => (string) $this->worker->id, 'role' => 'reviewer', 'split_percent' => 5];
        $calls = [
            'POST api/dashboard/tasks/{id}/assignments' => fn () => $this->api($member)->postJson("/api/dashboard/tasks/{$task->id}/assignments", $body),
            'POST api/v1/dashboard/tasks/{id}/assignments' => fn () => $this->api($member)->postJson("/api/v1/dashboard/tasks/{$task->id}/assignments", $body),
            'POST api/v1/task-assignments' => fn () => $this->api($member)->postJson('/api/v1/task-assignments', $body + ['task_id' => (string) $task->id]),
            'POST api/zena/tasks/{id}/dependencies' => fn () => $this->api($member)->postJson("/api/zena/tasks/{$task->id}/dependencies", ['dependency_id' => (string) $other->id]),
        ];
        foreach (['/api/dashboard/assignments/{id}', '/api/v1/dashboard/assignments/{id}', '/api/task-assignments/{id}', '/api/v1/task-assignments/{id}'] as $uri) {
            $calls["PUT $uri"] = fn () => $this->api($member)->putJson(str_replace('{id}', $row, $uri), ['split_percent' => 40]);
        }
        $before = [$this->row('task_assignments', $row), DB::table('task_assignments')->count(), DB::table('task_dependencies')->count()];
        foreach ($calls as $label => $call) {
            $res = $call();
            $this->assertSame(403, $res->getStatusCode(), "$label: refused by the permission check: " . substr((string) $res->getContent(), 0, 300));
            $this->assertSame($before, [$this->row('task_assignments', $row), DB::table('task_assignments')->count(), DB::table('task_dependencies')->count()], "$label: nothing written");
        }
    }
}
