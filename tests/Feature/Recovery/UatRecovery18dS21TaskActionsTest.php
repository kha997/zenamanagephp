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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.21 (Owner instruction 2026-12-23, typed: "Làm tiếp việc còn mở"; the S0.20 independent review's F1).
 *
 * Changing a task, changing its status, escalating it as overdue and the bulk task export follow the task page's rule (S0.5
 * "Chọn W1" and "Chọn T1", VisibleTaskScope), as listing and opening already do since S0.20: a task the user may not see
 * answers exactly like a missing one and is not changed, a request cannot name a hidden task (as a dependency, or through a
 * validation message), and the export only counts and writes tasks the user may see. No grant; nobody gains anything. A test role
 * adds the route codes to the PM only so that the refusal shown is the visibility rule and not a missing permission.
 */
#[Group('uat-recovery-18')]
class UatRecovery18dS21TaskActionsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const MISSING = '01JZZZZZZZZZZZZZZZZZZZZZZZ';

    private const HIDDEN = ['riêng', 'chỉ review', 'công ty B'];

    private User $owner;

    private User $pm;

    private User $outsider;

    /** @var array<string, Project> */
    private array $projects = [];

    /** @var array<string, string> name => task id */
    private array $tasks = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($a, ['super_admin']);
        $this->pm = $this->persona($a, ['Project Manager']);
        $this->outsider = $this->persona($a, ['Project Member']);
        $this->projects['Chung'] = $this->makeProject($a, 'Dự án Chung Zt', ['pm_id' => (string) $this->pm->id, 'code' => 'ZT-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($a, 'Dự án Riêng Zt', ['code' => 'ZT-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zt', ['code' => 'ZT-B']);
        $this->addParticipant($this->projects['Riêng'], $this->outsider, removed: true);

        $this->tasks['chung'] = $this->task('Chung', 'Zt việc chung');
        $this->tasks['riêng'] = $this->task('Riêng', 'Zt việc riêng kín');
        $this->tasks['giao assigned_to'] = $this->task('Riêng', 'Zt giao assigned_to', ['assigned_to' => (string) $this->outsider->id]);
        $this->tasks['chỉ review'] = $this->task('Riêng', 'Zt chỉ review kín');
        $this->assignment($this->tasks['chỉ review'], $this->outsider, 'reviewer');
        $this->tasks['công ty B'] = $this->task('Công ty B', 'Zt việc công ty B kín');

        // A test role adding the route codes to the PM (the canonical PM holds task.update and work.export, not the other two), so a
        // refusal shows the visibility rule.
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'zt_task_actions', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['task.update', 'task.update-status', 'task.escalate-overdue', 'work.export'] as $code) {
            $permissionId = DB::table('permissions')->where('name', $code)->orWhere('code', $code)->value('id');
            if ($permissionId === null) {
                $permissionId = (string) Str::ulid();
                [$module, $action] = explode('.', $code, 2);
                DB::table('permissions')->insert(['id' => $permissionId, 'code' => $code, 'name' => $code, 'module' => $module, 'action' => $action, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => (string) $permissionId, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('user_roles')->insert(['user_id' => (string) $this->pm->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        foreach (['task.update', 'task.update-status', 'task.escalate-overdue', 'work.export'] as $code) {
            $this->assertTrue($this->pm->fresh()->hasPermission($code), "fixture: the PM holds $code");
        }
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $key, string $name, array $attributes = []): string
    {
        $project = $this->projects[$key];

        return (string) Task::factory()->create($attributes + [
            'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'name' => $name, 'title' => $name,
            'status' => 'pending', 'priority' => 'medium', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
            'start_date' => now()->subDays(10)->toDateString(), 'end_date' => now()->subDays(2)->toDateString(),
        ])->id;
    }

    private function assignment(string $taskId, User $user, string $role): void
    {
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $user->tenant_id, 'task_id' => $taskId, 'user_id' => (string) $user->id,
            'role' => $role, 'status' => 'assigned', 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $body */
    private function send(User $user, string $method, string $url, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        // api/v1 authenticates with the 'api' guard, the others with sanctum.
        $this->actingAs($user, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'Accept' => 'application/json'])->json($method, $url, $body);
    }

    /** @return array<mixed> the answer without its per-request id */
    private static function withoutRequestId(TestResponse $res): array
    {
        $json = (array) $res->json();
        unset($json['error']['id'], $json['request_id'], $json['meta']['request_id']);

        return $json;
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> label => [method, url with {id}, body] */
    private static function actions(): array
    {
        return [
            'PUT api/tasks/{task}' => ['PUT', '/api/tasks/{id}', ['name' => 'Zt đổi tên']],
            'PUT api/zena/tasks/{id}' => ['PUT', '/api/zena/tasks/{id}', ['name' => 'Zt đổi tên']],
            'PATCH api/zena/tasks/{id}/status' => ['PATCH', '/api/zena/tasks/{id}/status', ['status' => 'in_progress']],
            'PUT api/v1/tasks/{task}' => ['PUT', '/api/v1/tasks/{id}', ['name' => 'Zt đổi tên']],
            'POST api/zena/tasks/{id}/escalate-overdue' => ['POST', '/api/zena/tasks/{id}/escalate-overdue', []],
        ];
    }

    /** @return array<string, mixed> the task row, for "nothing changed" */
    private function row(string $key): array
    {
        return (array) DB::table('tasks')->where('id', $this->tasks[$key])->first();
    }

    public function test_changing_a_hidden_task_answers_like_a_missing_one_and_changes_nothing(): void
    {
        foreach (self::actions() as $label => [$method, $pattern, $body]) {
            $missing = $this->send($this->pm, $method, str_replace('{id}', self::MISSING, $pattern), $body);
            $this->assertSame(404, $missing->getStatusCode(), "$label: a missing task");
            foreach (self::HIDDEN as $key) {
                $before = $this->row($key);
                $res = $this->send($this->pm, $method, str_replace('{id}', $this->tasks[$key], $pattern), $body);
                $this->assertSame(404, $res->getStatusCode(), "$label: the PM, '$key'");
                $this->assertSame(self::withoutRequestId($missing), self::withoutRequestId($res), "$label: '$key' answers exactly like a missing task");
                $this->assertSame($before, $this->row($key), "$label: '$key' is not changed");
            }
        }
        $this->assertSame(0, DB::table('notifications')->count(), 'no escalation was sent for a hidden task');

        // The canonical Project Member reaches PUT api/tasks/{task} with task.view alone: a hidden task is missing to it too.
        $missing = $this->send($this->outsider, 'PUT', '/api/tasks/' . self::MISSING, ['name' => 'Zt đổi tên']);
        foreach (['riêng', 'chỉ review'] as $key) {
            $res = $this->send($this->outsider, 'PUT', "/api/tasks/{$this->tasks[$key]}", ['name' => 'Zt đổi tên']);
            $this->assertSame(404, $res->getStatusCode(), "the outsider, '$key' (a reviewer is not an assignee)");
            $this->assertSame(self::withoutRequestId($missing), self::withoutRequestId($res), "the outsider, '$key' answers like a missing task");
        }
    }

    public function test_who_may_change_a_task_still_may(): void
    {
        $res = $this->send($this->outsider, 'PUT', "/api/tasks/{$this->tasks['giao assigned_to']}", ['name' => 'Zt đổi bởi người được giao']);
        $this->assertSame(200, $res->getStatusCode(), 'the assignee changes its task: ' . substr((string) $res->getContent(), 0, 300));
        $this->assertSame('Zt đổi bởi người được giao', $this->row('giao assigned_to')['name']);

        foreach (self::actions() as $label => [$method, $pattern, $body]) {
            if (str_contains($label, 'escalate')) {
                continue;
            }
            $res = $this->send($this->pm, $method, str_replace('{id}', $this->tasks['chung'], $pattern), $body);
            $this->assertSame(200, $res->getStatusCode(), "$label: the PM, its own project: " . substr((string) $res->getContent(), 0, 300));
        }
        $res = $this->send($this->outsider, 'PUT', "/api/tasks/{$this->tasks['chung']}", ['name' => 'Zt']);
        $this->assertSame(404, $res->getStatusCode(), 'the outsider, a task of a project it is not in');

        // A task the user may see but not change stays a refusal (403), as before: the task policy decides, and the Owner, who sees
        // every task of its company, is not an assignee or the project's PM. Another company's task is missing to it.
        $res = $this->send($this->owner, 'PUT', "/api/zena/tasks/{$this->tasks['riêng']}", ['name' => 'Zt đổi bởi Owner']);
        $this->assertSame(403, $res->getStatusCode(), 'the Owner, a visible task the policy does not let it change');
        $this->assertSame('Zt việc riêng kín', $this->row('riêng')['name']);
        $res = $this->send($this->owner, 'PUT', "/api/zena/tasks/{$this->tasks['công ty B']}", ['name' => 'Zt đổi bởi Owner']);
        $this->assertSame(404, $res->getStatusCode(), 'the Owner, another company');
    }

    public function test_a_change_cannot_name_a_hidden_task(): void
    {
        // As a dependency of a visible task: a hidden task fails exactly like a missing one, and nothing is stored.
        $before = $this->row('chung');
        $missing = $this->send($this->pm, 'PUT', "/api/tasks/{$this->tasks['chung']}", ['dependencies' => [self::MISSING]]);
        $this->assertSame(422, $missing->getStatusCode(), 'a missing dependency');
        foreach (self::HIDDEN as $key) {
            $res = $this->send($this->pm, 'PUT', "/api/tasks/{$this->tasks['chung']}", ['dependencies' => [$this->tasks[$key]]]);
            $this->assertSame(422, $res->getStatusCode(), "dependency '$key'");
            $this->assertSame(
                str_replace(self::MISSING, '{id}', (string) json_encode(self::withoutRequestId($missing))),
                str_replace($this->tasks[$key], '{id}', (string) json_encode(self::withoutRequestId($res))),
                "dependency '$key' fails exactly like a missing task",
            );
        }
        $this->assertSame($before, $this->row('chung'), 'the visible task is not changed');

        // The same on api/v1: a hidden dependency (of another project) fails exactly like a missing one. Today any dependency there
        // answers 500 for everybody (register Part 19 "found": the cycle check takes integer ids); this pins that a hidden and a
        // missing dependency stay alike once that is fixed.
        $missing = $this->send($this->pm, 'PUT', "/api/v1/tasks/{$this->tasks['chung']}", ['dependencies' => [self::MISSING]]);
        foreach (self::HIDDEN as $key) {
            $res = $this->send($this->pm, 'PUT', "/api/v1/tasks/{$this->tasks['chung']}", ['dependencies' => [$this->tasks[$key]]]);
            $this->assertSame(
                str_replace(self::MISSING, '{id}', (string) json_encode(self::withoutRequestId($missing))),
                str_replace($this->tasks[$key], '{id}', (string) json_encode(self::withoutRequestId($res))),
                "v1 dependency '$key' fails exactly like a missing task",
            );
        }
        $this->assertSame($before, $this->row('chung'), 'the visible task is not changed');

        // Through a validation message: the name of another task in the hidden project must not be confirmed.
        $missing = $this->send($this->pm, 'PUT', '/api/v1/tasks/' . self::MISSING, ['name' => 'Zt giao assigned_to']);
        $res = $this->send($this->pm, 'PUT', "/api/v1/tasks/{$this->tasks['riêng']}", ['name' => 'Zt giao assigned_to']);
        $this->assertSame($missing->getStatusCode(), $res->getStatusCode(), 'v1: a hidden task, a name taken in its project');
        $this->assertSame(self::withoutRequestId($missing), self::withoutRequestId($res), 'v1: answers exactly like a missing task');

        // Nor through the api/v1 checks that read the task after the rules: its current status, its progress, its project's dates.
        $this->projects['Riêng']->forceFill(['start_date' => now()->subDays(5)->toDateString()])->save();
        foreach ([
            'status change' => ['status' => 'completed'],
            'progress' => ['progress_percent' => 50],
            'dates before the project' => ['start_date' => now()->subYears(5)->toDateString()],
        ] as $label => $body) {
            $missing = $this->send($this->pm, 'PUT', '/api/v1/tasks/' . self::MISSING, $body);
            foreach (self::HIDDEN as $key) {
                $res = $this->send($this->pm, 'PUT', "/api/v1/tasks/{$this->tasks[$key]}", $body);
                $this->assertSame(self::withoutRequestId($missing), self::withoutRequestId($res), "v1 $label: '$key' answers exactly like a missing task");
            }
        }
    }

    public function test_the_bulk_export_counts_and_writes_only_visible_tasks(): void
    {
        Storage::fake();
        $export = function (User $user, array $body): TestResponse {
            $res = $this->send($user, 'POST', '/api/tasks/bulk/export', $body + ['format' => 'json']);
            $this->assertSame(200, $res->getStatusCode(), substr((string) $res->getContent(), 0, 300));

            return $res;
        };
        $res = $export($this->pm, []);
        $this->assertSame(1, (int) $res->json('data.total_tasks'), 'the PM: its own project only');
        $file = (string) Storage::get('exports/' . $res->json('data.filename'));
        $this->assertStringContainsString($this->tasks['chung'], $file);
        foreach (['riêng', 'giao assigned_to', 'chỉ review', 'công ty B'] as $key) {
            $this->assertStringNotContainsString($this->tasks[$key], $file, "the PM's file has no '$key'");
        }
        $this->assertStringNotContainsString('kín', $file);

        $missing = $export($this->pm, ['task_ids' => [self::MISSING]]);
        foreach (self::HIDDEN as $key) {
            $res = $export($this->pm, ['task_ids' => [$this->tasks[$key]]]);
            $this->assertSame((int) $missing->json('data.total_tasks'), (int) $res->json('data.total_tasks'), "naming '$key' counts like a missing task");
            $this->assertSame(0, (int) $res->json('data.total_tasks'));
        }
        $res = $export($this->pm, ['filters' => ['project_id' => (string) $this->projects['Riêng']->id]]);
        $this->assertSame(0, (int) $res->json('data.total_tasks'), 'a hidden project exports nothing');

        $res = $export($this->owner, []);
        $this->assertSame(4, (int) $res->json('data.total_tasks'), 'the Owner: its whole company, never another');
    }
}
