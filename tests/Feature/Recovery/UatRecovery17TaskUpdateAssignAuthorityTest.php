<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Task;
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
 * OWN-2026-024 (owner 2026-12-09: "Làm tiếp"; QĐ-1 review F5).
 *
 * O-17j (owner 2026-12-04) requires `task.assign` to name assignees when a task is created. The QĐ-1 review (F5) read the
 * v1 task update as able to replace assignment rows behind `task.update` only. Reproduction did NOT confirm it: every task
 * update route ignores assignee fields (v1 `UpdateTaskRequest` does not validate `assignments`/`assignee_id`, so
 * `TaskService::updateTask` never receives them; `api/zena/tasks` drops them; `api/tasks` refuses a Member). The dedicated
 * assignment routes require `task.assign` and the project PM (`TaskPolicy::assign`, `rbac:task.assign`). These tests pin that,
 * for a Project Member (`task.update`, no `task.assign`) and for the company Owner (`super_admin`, no `task.assign`).
 */
#[Group('uat-recovery-17')]
class UatRecovery17TaskUpdateAssignAuthorityTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $pm;

    private User $staff;

    private User $other;

    private User $owner;

    private Project $project;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->staff = $this->persona($this->a, ['Project Member']);
        $this->other = $this->persona($this->a, ['Project Member']);
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Dự án F5', ['pm_id' => (string) $this->pm->id]);
        $this->addParticipant($this->project, $this->staff);
        $this->addParticipant($this->project, $this->other);
        $this->addParticipant($this->project, $this->owner);
        $this->task = Task::factory()->create([
            'tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'name' => 'Vẽ mặt đứng', 'title' => 'Vẽ mặt đứng',
            'status' => 'in_progress', 'progress_percent' => 40, // fixed: the factory's random 0..100 hit 100 in CI (422, 100% must be completed)
            'created_by' => $this->pm->id, 'assigned_to' => $this->staff->id,
        ]);
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'task_id' => (string) $this->task->id,
            'user_id' => (string) $this->staff->id, 'role' => 'assignee', 'split_percent' => 100,
            'assigned_by' => (string) $this->pm->id, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'assigned_to' => (string) DB::table('tasks')->where('id', $this->task->id)->value('assigned_to'),
            'rows' => DB::table('task_assignments')->where('task_id', $this->task->id)->orderBy('user_id')
                ->get(['user_id', 'role', 'split_percent'])->map(fn ($r) => [(string) $r->user_id, (string) $r->role, (float) $r->split_percent])->all(),
        ];
    }

    private function actor(User $u, string $guard = 'sanctum'): self
    {
        $this->app['auth']->forgetGuards();
        if ($guard === 'api') {
            $this->actingAs($u, 'api');
        }
        Sanctum::actingAs($u);

        return $this;
    }

    private function send(string $method, string $uri, array $data): TestResponse
    {
        return $this->withHeaders(['X-Tenant-ID' => (string) $this->a->id, 'Accept' => 'application/json'])->json($method, $uri, $data);
    }

    /** @return array<int, array{string, string, string, array<string, mixed>}> */
    private function reassignAttempts(): array
    {
        $id = (string) $this->task->id;
        $other = (string) $this->other->id;

        return [
            ['api', 'PUT', '/api/v1/tasks/' . $id, ['assignments' => [['user_id' => $other, 'role' => 'assignee', 'split_percent' => 100]]]],
            ['api', 'PATCH', '/api/v1/tasks/' . $id, ['assignee_id' => $other]],
            ['sanctum', 'PUT', '/api/zena/tasks/' . $id, ['assignee_id' => $other]],
            ['sanctum', 'PUT', '/api/zena/tasks/' . $id, ['assigned_to' => $other]],
            ['sanctum', 'PUT', '/api/tasks/' . $id, ['assignee_id' => $other]],
            ['sanctum', 'PUT', '/api/tasks/' . $id, ['assigned_to' => $other]],
        ];
    }

    public function test_no_task_update_route_changes_the_assignees_for_a_member_or_the_owner(): void
    {
        $before = $this->snapshot();
        foreach ([$this->staff, $this->owner] as $actor) {
            foreach ($this->reassignAttempts() as [$guard, $method, $uri, $data]) {
                $res = $this->actor($actor, $guard)->send($method, $uri, $data + ['description' => 'thử đổi người làm']);
                $this->assertLessThan(500, $res->getStatusCode(), "$method $uri " . $res->getContent());
                $this->assertSame($before, $this->snapshot(), "$method $uri " . json_encode($data) . ' -> ' . $res->getStatusCode());
            }
        }
    }

    public function test_the_dedicated_assignment_routes_refuse_a_member_and_the_owner(): void
    {
        $before = $this->snapshot();
        $assignmentId = (string) DB::table('task_assignments')->where('task_id', $this->task->id)->value('id');
        $other = (string) $this->other->id;
        $attempts = [
            ['sanctum', 'POST', '/api/task-assignments', ['task_id' => (string) $this->task->id, 'user_id' => $other, 'role' => 'assignee']],
            ['sanctum', 'POST', "/api/dashboard/tasks/{$this->task->id}/assignments", ['user_id' => $other]],
            ['sanctum', 'PUT', '/api/task-assignments/' . $assignmentId, ['user_id' => $other]],
            ['sanctum', 'DELETE', '/api/task-assignments/' . $assignmentId, []],
            ['api', 'POST', '/api/v1/task-assignments', ['task_id' => (string) $this->task->id, 'user_id' => $other, 'split_percent' => 100]],
            ['api', 'DELETE', '/api/v1/task-assignments/' . $assignmentId, []],
        ];
        foreach ([$this->staff, $this->owner] as $actor) {
            foreach ($attempts as [$guard, $method, $uri, $data]) {
                $res = $this->actor($actor, $guard)->send($method, $uri, $data);
                // `POST api/task-assignments` is routed to store(Request, $taskId) with no {taskId} segment: whoever passes its gate
                // gets 500 (pre-existing, writes nothing). Every other route must refuse with a 4xx.
                $expected = $uri === '/api/task-assignments' ? [403, 500] : [400, 401, 403, 404, 422];
                $this->assertContains($res->getStatusCode(), $expected, "$method $uri " . $res->getContent());
                $this->assertSame($before, $this->snapshot(), "$method $uri -> " . $res->getStatusCode());
            }
        }
    }

    public function test_a_member_can_still_update_a_task_without_touching_the_assignees(): void
    {
        $before = $this->snapshot();
        $res = $this->actor($this->staff, 'api')->send('PUT', '/api/v1/tasks/' . $this->task->id, ['description' => 'Đã vẽ xong 60 %']);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame('Đã vẽ xong 60 %', (string) DB::table('tasks')->where('id', $this->task->id)->value('description'));
        $this->assertSame($before, $this->snapshot());
    }
}
