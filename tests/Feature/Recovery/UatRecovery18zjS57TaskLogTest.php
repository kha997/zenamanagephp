<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zj — OWN-2026-024 S0.57: who changed or deleted a task is recorded.
 *
 * Contract: every address a person uses to do so leaves one row in audit_logs with the person, the company, the project and the
 * old and new values, the people the task is given to and the tasks it waits for included; the row and the change are stored
 * together or not at all; a refused or empty change leaves no row. Creation has been recorded since O-17.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zjS57TaskLogTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const TABLES = ['tasks', 'project_tasks', 'task_assignments', 'task_dependencies'];

    private const TEMPLATE_TASK = '/api/v1/work-template/projects/{project}/tasks/{template_task}'; // ssot-allow-hardcode (unnamed v1 compatibility route)

    private Tenant $a;

    private User $owner;

    private User $person;

    private Project $project;

    /** @var array<string, string> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        // No default role may assign through these addresses (recorded, an Owner decision); the log is what is tested here.
        DB::table('role_permissions')->insertOrIgnore([
            'role_id' => DB::table('roles')->where('name', 'super_admin')->value('id'),
            'permission_id' => DB::table('permissions')->where('name', 'task.assign')->value('id'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->person = $this->persona($this->a, ['Project Member']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZJ', ['pm_id' => (string) $this->owner->id]);
        $make = fn (string $name): string => (string) Task::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'name' => $name, 'title' => $name, 'status' => 'pending', 'progress_percent' => 0,
        ])->id;
        $this->ids = ['project' => (string) $this->project->id, 'task' => $make('Xây tường'), 'bare' => $make('Trát tường'), 'first' => $make('Đổ móng'), 'template_task' => (string) Str::ulid(), 'new_person' => (string) $this->persona($this->a, ['Project Member'])->id];
        $this->ids['assignment'] = (string) TaskAssignment::query()->create([
            'task_id' => $this->ids['task'], 'tenant_id' => (string) $this->a->id, 'user_id' => (string) $this->person->id, 'role' => 'assignee', 'split_percent' => 40, 'assigned_at' => now(),
        ])->getKey();
        DB::table('task_dependencies')->insert(['tenant_id' => (string) $this->a->id, 'task_id' => $this->ids['task'], 'dependency_id' => $this->ids['first'], 'created_at' => now(), 'updated_at' => now()]);
        $phase = (string) Str::ulid();
        DB::table('project_phases')->insert(['id' => $phase, 'project_id' => (string) $this->project->id, 'name' => 'Phần thô', 'order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('project_tasks')->insert([
            'id' => $this->ids['template_task'], 'project_id' => (string) $this->project->id, 'phase_id' => $phase, 'name' => 'Đổ sàn', 'duration_days' => 1,
            'progress_percent' => 0, 'status' => 'pending', 'conditional_tag' => 'x', 'is_hidden' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string, 4: array<string, mixed>, 5: array<string, mixed>|null, 6?: string}> */
    public static function changes(): array
    {
        $given = static fn (float $share): array => ['assignments' => [$share]];
        $task = '/api/zena/tasks/{task}';
        $v1 = '/api/v1/tasks/{task}';

        return [
            'edit' => ['PUT', $task, ['name' => 'Xây tường 2', 'status' => 'in_progress'], 'api.tasks.update', ['name' => 'Xây tường', 'status' => 'pending'], ['name' => 'Xây tường 2', 'status' => 'in_progress']],
            'edit, short address' => ['PUT', '/api/tasks/{task}', ['name' => 'Xây tường 2'], 'api.tasks.update', ['name' => 'Xây tường'], ['name' => 'Xây tường 2']],
            'status' => ['PATCH', "$task/status", ['status' => 'in_progress'], 'api.tasks.status', ['status' => 'pending'], ['status' => 'in_progress']],
            'delete' => ['DELETE', $task, [], 'api.tasks.destroy', ['name' => 'Xây tường', 'status' => 'pending'], null],
            'delete, another task waits for it' => ['DELETE', '/api/zena/tasks/{first}', [], 'api.tasks.destroy', ['name' => 'Đổ móng', 'needed_by' => ['{task}']], null, 'first'],
            'wait for a task' => ['POST', '/api/zena/tasks/{bare}/dependencies', ['dependency_id' => '{first}'], 'api.tasks.dependency.add', ['waits_for' => []], ['waits_for' => ['{first}']], 'bare'],
            'no longer wait' => ['DELETE', "$task/dependencies/{first}?dependency_id={first}", [], 'api.tasks.dependency.remove', ['waits_for' => ['{first}']], ['waits_for' => []]],
            'page: edit' => ['PUT', '/app/tasks/{task}', ['name' => 'Xây tường 2'], 'api.tasks.update', ['name' => 'Xây tường'], ['name' => 'Xây tường 2']],
            'page: block' => ['POST', '/app/tasks/{task}/block', ['blocker_note' => 'Thiếu gạch'], 'web.tasks.block', ['blocker_note' => null], ['blocker_note' => 'Thiếu gạch']],
            'schedule: edit' => ['POST', '/operator/schedule/tasks/{task}', ['project_id' => '{project}', 'progress_percent' => 30], 'api.tasks.update', ['progress_percent' => 0], ['progress_percent' => 30]],
            'schedule: delete' => ['DELETE', '/operator/schedule/tasks/{task}', ['project_id' => '{project}'], 'api.tasks.destroy', ['name' => 'Xây tường'], null],
            'many: status' => ['POST', '/api/auth/bulk/tasks/update-status', ['task_ids' => ['{task}'], 'status' => 'completed'], 'bulk.tasks.status', ['status' => 'pending'], ['status' => 'completed']],
            'v1: edit' => ['PUT', $v1, ['name' => 'Xây tường 2', 'status' => 'in_progress'], 'v1.tasks.update', ['name' => 'Xây tường', 'status' => 'pending'], ['name' => 'Xây tường 2', 'status' => 'in_progress']],
            'v1: delete' => ['DELETE', '/api/v1/tasks/{bare}', [], 'v1.tasks.destroy', ['name' => 'Trát tường'], null, 'bare'],
            'v1: delete, another task waits for it' => ['DELETE', '/api/v1/tasks/{first}', [], 'v1.tasks.destroy', ['name' => 'Đổ móng', 'needed_by' => ['{task}']], null, 'first'],
            'give to a person' => ['POST', '/api/dashboard/tasks/{bare}/assignments', ['user_id' => '{new_person}', 'role' => 'assignee', 'split_percent' => 30], 'api.task-assignments.store', ['assignments' => []], $given(30), 'bare'],
            'change a share' => ['PUT', '/api/dashboard/assignments/{assignment}', ['split_percent' => 55], 'api.task-assignments.update', $given(40), $given(55)],
            'take from a person' => ['DELETE', '/api/dashboard/assignments/{assignment}', [], 'api.task-assignments.destroy', $given(40), ['assignments' => []]],
            'v1: give to a person' => ['POST', '/api/v1/task-assignments', ['task_id' => '{bare}', 'user_id' => '{new_person}', 'role' => 'assignee', 'split_percent' => 30], 'v1.task-assignments.store', ['assignments' => []], $given(30), 'bare'],
            'v1: change a share' => ['PUT', '/api/v1/task-assignments/{assignment}', ['split_percent' => 55], 'v1.task-assignments.update', $given(40), $given(55)],
            'v1: take from a person' => ['DELETE', '/api/v1/task-assignments/{assignment}', [], 'v1.task-assignments.destroy', $given(40), ['assignments' => []]],
            'template task: edit' => ['PUT', self::TEMPLATE_TASK, ['name' => 'Đổ sàn 2'], 'v1.project-tasks.update', ['name' => 'Đổ sàn'], ['name' => 'Đổ sàn 2'], 'template_task'],
            'template task: progress' => ['PUT', self::TEMPLATE_TASK . '/progress', ['progress_percent' => 100], 'v1.project-tasks.progress', ['progress_percent' => 0, 'status' => 'pending'], ['progress_percent' => 100, 'status' => 'completed'], 'template_task'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $old
     * @param array<string, mixed>|null $new
     */
    #[DataProvider('changes')]
    public function test_a_change_is_recorded_with_the_person_and_the_values(string $method, string $address, array $body, string $source, array $old, ?array $new, string $subject = 'task'): void
    {
        $response = $this->send($method, $this->fill($address), $this->fill($body));
        $this->assertLessThan(400, $response->getStatusCode(), (string) $response->getContent());

        $row = DB::table('audit_logs')->where('entity_id', $this->ids[$subject])->where('action', 'like', 'task.%')->sole();
        $this->assertSame(
            [$new === null ? 'task.deleted' : 'task.updated', $subject === 'template_task' ? 'project_task' : 'task', (string) $this->owner->id, (string) $this->a->id, $this->ids['project'], $source],
            [$row->action, $row->entity_type, (string) $row->user_id, (string) $row->tenant_id, (string) $row->project_id, json_decode($row->meta, true)['source']]
        );
        $this->assertHolds($this->fill($old), json_decode($row->old_data, true));
        $new === null ? $this->assertNull($row->new_data) : $this->assertHolds($this->fill($new), json_decode($row->new_data, true));
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('changes')]
    public function test_nothing_changes_when_the_log_cannot_be_written(string $method, string $address, array $body): void
    {
        $before = $this->snapshotTables(...self::TABLES);
        $reached = false;
        DB::beforeExecuting(function (string $query, array $bindings) use (&$reached): void {
            if (str_contains($query, 'audit_logs') && array_intersect(['task.updated', 'task.deleted'], $bindings) !== []) {
                $reached = true;

                throw new \RuntimeException('log unavailable');
            }
        });
        $this->send($method, $this->fill($address), $this->fill($body));
        $this->assertTrue($reached, 'the change got as far as its row');
        $this->assertSame($before, $this->snapshotTables(...self::TABLES));
    }

    public function test_only_what_changed_is_in_the_row_and_the_same_values_again_leave_none(): void
    {
        $body = ['name' => 'Xây tường 2', 'start_date' => '2027-03-01', 'estimated_hours' => 8];
        $this->callAs($this->owner, 'PUT', '/api/zena/tasks/' . $this->ids['task'], $body)->assertOk();
        $row = DB::table('audit_logs')->where('action', 'task.updated')->sole();
        $this->assertEqualsCanonicalizing(array_keys($body), array_keys(json_decode($row->new_data, true)));

        $this->callAs($this->owner, 'PUT', '/api/zena/tasks/' . $this->ids['task'], $body)->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'task.updated')->count());
    }

    public function test_removing_the_block_is_recorded(): void
    {
        $this->callAs($this->owner, 'POST', "/app/tasks/{$this->ids['task']}/block", ['blocker_note' => 'Thiếu gạch'])->assertRedirect();
        DB::table('audit_logs')->delete();
        $this->callAs($this->owner, 'POST', "/app/tasks/{$this->ids['task']}/unblock")->assertRedirect();
        $row = DB::table('audit_logs')->where('action', 'task.updated')->sole();
        $this->assertSame(['Thiếu gạch', null], [json_decode($row->old_data, true)['blocker_note'], json_decode($row->new_data, true)['blocker_note']]);
    }

    public function test_a_refused_change_leaves_no_row(): void
    {
        $b = Tenant::factory()->create();
        $foreign = (string) Task::factory()->create(['tenant_id' => (string) $b->id, 'project_id' => (string) $this->makeProject($b, 'B-SECRET')->id])->id;
        foreach (['/api/zena/tasks/', '/api/v1/tasks/'] as $address) {
            $this->callAs($this->owner, 'PUT', $address . $foreign, ['name' => 'X'])->assertNotFound();
            $this->callAs($this->owner, 'DELETE', $address . $foreign)->assertNotFound();
        }
        $this->callAs($this->owner, 'POST', "/api/dashboard/tasks/{$this->ids['task']}/assignments", ['user_id' => $this->ids['new_person'], 'role' => 'assignee', 'split_percent' => 90])->assertStatus(400);
        $this->assertSame(0, DB::table('audit_logs')->whereIn('action', ['task.updated', 'task.deleted'])->count());
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $address, array $body): TestResponse
    {
        // A page sends a form, not JSON; it answers with a redirect either way.
        return str_starts_with($address, '/api/')
            ? $this->callAs($this->owner, $method, $address, $body)
            : $this->actingAs($this->owner)->call($method, $address, $body);
    }

    /**
     * @template T of string|array<string, mixed>
     *
     * @param T $value
     * @return T
     */
    private function fill(string|array $value): string|array
    {
        if (is_string($value)) {
            return preg_replace_callback('/\{(\w+)\}/', fn (array $found): string => $this->ids[$found[1]], $value);
        }

        return array_map(fn (mixed $item): mixed => is_string($item) || is_array($item) ? $this->fill($item) : $item, $value);
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $stored
     */
    private function assertHolds(array $expected, array $stored): void
    {
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $stored);
            $actual = $key === 'assignments' ? array_column($stored[$key], 'split_percent') : $stored[$key];
            is_string($value) || $value === null ? $this->assertSame($value, $actual, $key) : $this->assertEquals($value, $actual, $key);
        }
    }
}
