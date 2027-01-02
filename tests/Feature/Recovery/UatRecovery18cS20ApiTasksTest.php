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
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\WorkTemplate\Models\ProjectTask;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.20 (Owner instruction 2026-12-22, typed: "Làm tiếp việc còn mở"; register Part 15 "recommended as the next
 * slice").
 *
 * The API task lists and opening one task follow the rule the task page already follows (S0.5 "Chọn W1" and "Chọn T1",
 * VisibleTaskScope): tasks of a project the user leads or takes part in, plus a task really assigned to the user (assigned_to,
 * assignee_id or an assignment with role assignee; not reviewer or observer). The company Owner (canonical Owner authority) sees
 * every task of its company, never another company's. A task the user may not see answers exactly like a missing one. The
 * work-template project task API follows the project rule (DashboardProjectScope): a project the user may not see answers
 * like a missing project. No grant; nobody gains a view.
 */
#[Group('uat-recovery-18')]
class UatRecovery18cS20ApiTasksTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const MISSING = '01JZZZZZZZZZZZZZZZZZZZZZZZ';

    private User $owner;

    private User $pm;

    private User $member;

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
        $this->member = $this->persona($a, ['Project Member']);
        $this->outsider = $this->persona($a, ['Project Member']);
        $this->projects['Chung'] = $this->makeProject($a, 'Dự án Chung Zt', ['pm_id' => (string) $this->pm->id, 'code' => 'ZT-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($a, 'Dự án Riêng Zt', ['code' => 'ZT-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zt', ['code' => 'ZT-B']);
        $this->addParticipant($this->projects['Chung'], $this->member);
        // The outsider took part in "Riêng" once and was removed: that grants nothing.
        $this->addParticipant($this->projects['Riêng'], $this->outsider, removed: true);

        $this->tasks['chung'] = $this->task('Chung', 'Zt việc chung');
        $this->tasks['riêng'] = $this->task('Riêng', 'Zt việc riêng kín');
        $this->tasks['giao assigned_to'] = $this->task('Riêng', 'Zt giao assigned_to', ['assigned_to' => (string) $this->outsider->id]);
        $this->tasks['giao assignee_id'] = $this->task('Riêng', 'Zt giao assignee_id');
        // The model maps assignee_id onto assigned_to; the column itself is written directly, as older code paths do.
        DB::table('tasks')->where('id', $this->tasks['giao assignee_id'])->update(['assignee_id' => (string) $this->outsider->id]);
        $this->tasks['giao assignment'] = $this->task('Riêng', 'Zt giao assignment');
        $this->assignment($this->tasks['giao assignment'], $this->outsider, 'assignee');
        $this->tasks['chỉ review'] = $this->task('Riêng', 'Zt chỉ review kín');
        $this->assignment($this->tasks['chỉ review'], $this->outsider, 'reviewer');
        $this->assignment($this->tasks['chỉ review'], $this->outsider, 'observer');
        $this->tasks['công ty B'] = $this->task('Công ty B', 'Zt việc công ty B kín');
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $key, string $name, array $attributes = []): string
    {
        $project = $this->projects[$key];

        return (string) Task::factory()->create($attributes + [
            'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'name' => $name, 'title' => $name,
            'status' => 'pending', 'priority' => 'medium', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDays(5)->toDateString(),
        ])->id;
    }

    private function assignment(string $taskId, User $user, string $role): void
    {
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $user->tenant_id, 'task_id' => $taskId, 'user_id' => (string) $user->id,
            'role' => $role, 'status' => 'assigned', 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function as(User $user, string $url): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        // api/v1 authenticates with the 'api' guard, the others with sanctum.
        $this->actingAs($user, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'Accept' => 'application/json'])->getJson($url);
    }

    /**
     * The names of the fixture tasks $user is given by $url (found anywhere in the answer, so nested copies count too).
     *
     * @return list<string>
     */
    private function listed(User $user, string $url): array
    {
        $res = $this->as($user, $url);
        $this->assertSame(200, $res->getStatusCode(), "$url: " . substr((string) $res->getContent(), 0, 300));
        $body = (string) $res->getContent();
        $names = array_keys(array_filter($this->tasks, static fn (string $id): bool => str_contains($body, $id)));
        sort($names);

        return $names;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /** @return array<mixed> the answer without its per-request id */
    private static function withoutRequestId(TestResponse $res): array
    {
        $json = (array) $res->json();
        unset($json['error']['id'], $json['request_id'], $json['meta']['request_id']);

        return $json;
    }

    /** @return array<string, string> label => list url */
    private function lists(?string $projectKey = null): array
    {
        if ($projectKey !== null) {
            $id = (string) $this->projects[$projectKey]->id;

            return [
                'api/tasks?project_id' => "/api/tasks?project_id=$id",
                'api/zena/tasks?project_id' => "/api/zena/tasks?project_id=$id",
                'api/projects/{id}/tasks' => "/api/projects/$id/tasks",
            ];
        }

        return ['api/tasks' => '/api/tasks', 'api/zena/tasks' => '/api/zena/tasks', 'api/v1/tasks' => '/api/v1/tasks'];
    }

    /** @return array<string, string> label => url pattern with {id} */
    private static function opens(): array
    {
        return ['api/tasks/{task}' => '/api/tasks/{id}', 'api/zena/tasks/{id}' => '/api/zena/tasks/{id}', 'api/v1/tasks/{task}' => '/api/v1/tasks/{id}'];
    }

    public function test_task_lists_show_only_projects_taken_part_in_and_own_assignments(): void
    {
        $assigned = ['giao assigned_to', 'giao assignee_id', 'giao assignment'];
        foreach ($this->lists() as $label => $url) {
            $this->assertSame(['chung'], $this->listed($this->pm, $url), "$label: the PM, its own project only");
            $this->assertSame(['chung'], $this->listed($this->member, $url), "$label: a participant, its project only");
            $this->assertSame(self::sorted($assigned), $this->listed($this->outsider, $url), "$label: in no project, only tasks really assigned to it");
            $this->assertSame(
                self::sorted(array_values(array_diff(array_keys($this->tasks), ['công ty B']))),
                $this->listed($this->owner, $url),
                "$label: the Owner, its whole company, never another",
            );
        }
    }

    public function test_filters_and_project_lists_cannot_bring_a_hidden_task_back(): void
    {
        foreach ($this->lists('Riêng') as $label => $url) {
            $this->assertSame([], $this->listed($this->pm, $url), "$label: a hidden project lists nothing");
            $this->assertSame([], $this->listed($this->member, (str_contains($url, '?') ? "$url&" : "$url?") . 'status=pending&priority=medium'), "$label with filters: nothing");
            $this->assertSame(['giao assigned_to', 'giao assignee_id', 'giao assignment'], $this->listed($this->outsider, $url), "$label: only its assignments");
            $this->assertContains('riêng', $this->listed($this->owner, $url), "$label: the Owner");
        }
        foreach ($this->lists('Công ty B') as $label => $url) {
            $this->assertSame([], $this->listed($this->owner, $url), "$label: never another company");
        }
        foreach (['/api/tasks', '/api/zena/tasks'] as $url) {
            $res = $this->as($this->pm, $url);
            $this->assertSame(1, (int) $res->json('meta.pagination.total'), "$url: the total counts only visible tasks");
            $this->assertStringNotContainsString('kín', (string) $res->getContent(), "$url: no hidden task name");
        }
        $res = $this->as($this->pm, '/api/v1/tasks');
        $this->assertSame(1, (int) $res->json('data.pagination.total'), 'v1 task list: the total counts only visible tasks');
        $this->assertStringNotContainsString('kín', (string) $res->getContent(), 'v1 task list: no hidden task name');
    }

    public function test_opening_a_task_follows_the_same_rule_and_a_hidden_one_looks_missing(): void
    {
        foreach (self::opens() as $label => $pattern) {
            $open = fn (User $user, string $key): TestResponse => $this->as($user, str_replace('{id}', $this->tasks[$key] ?? $key, $pattern));
            $missing = $open($this->pm, self::MISSING);
            $this->assertSame(404, $missing->getStatusCode(), "$label: a missing task");

            foreach (['riêng', 'chỉ review', 'công ty B'] as $key) {
                $res = $open($this->pm, $key);
                $this->assertSame(404, $res->getStatusCode(), "$label: the PM opening '$key'");
                $this->assertSame(self::withoutRequestId($missing), self::withoutRequestId($res), "$label: '$key' answers exactly like a missing task");
            }
            $this->assertSame(200, $open($this->pm, 'chung')->getStatusCode(), "$label: the PM, its project");
            $this->assertSame(200, $open($this->member, 'chung')->getStatusCode(), "$label: a participant");
            $this->assertSame(404, $open($this->member, 'riêng')->getStatusCode(), "$label: a participant of another project");
            foreach (['giao assigned_to', 'giao assignee_id', 'giao assignment'] as $key) {
                $this->assertSame(200, $open($this->outsider, $key)->getStatusCode(), "$label: '$key' is really assigned to it");
            }
            foreach (['riêng', 'chỉ review', 'chung'] as $key) {
                $this->assertSame(404, $open($this->outsider, $key)->getStatusCode(), "$label: the outsider opening '$key' (reviewer or observer is not enough)");
            }
            $this->assertSame(200, $open($this->owner, 'riêng')->getStatusCode(), "$label: the Owner, any task of its company");
            $this->assertSame(404, $open($this->owner, 'công ty B')->getStatusCode(), "$label: never another company");
            $body = (string) $open($this->outsider, 'giao assigned_to')->getContent();
            $this->assertStringNotContainsString($this->tasks['riêng'], $body, "$label: an assigned task shows no other hidden task");
        }
    }

    public function test_work_template_project_tasks_follow_the_project_rule(): void
    {
        $tasks = [];
        foreach (['Chung', 'Riêng'] as $key) {
            $tasks[$key] = (string) ProjectTask::factory()->create([
                'project_id' => (string) $this->projects[$key]->id, 'name' => "Zt mẫu $key", 'conditional_tag' => 'zt_tag',
                'is_hidden' => false, 'progress_percent' => 10,
                // No phase: on MySQL a phase's estimated_duration accessor crashes (SUM returns a string; pre-existing, register
                // Part 18 "found"). This test is about who may see the project, not about phases.
                'phase_id' => null,
            ])->id;
        }
        $urls = fn (string $key): array => [
            'index' => "/api/v1/work-template/projects/{$this->projects[$key]->id}/tasks",
            'conditional' => "/api/v1/work-template/projects/{$this->projects[$key]->id}/tasks/conditional",
            'show' => "/api/v1/work-template/projects/{$this->projects[$key]->id}/tasks/{$tasks[$key]}",
        ];
        $missingId = self::MISSING;
        $missingProject = "/api/v1/work-template/projects/{$missingId}/tasks";
        $missing = $this->as($this->pm, $missingProject);
        $this->assertSame(404, $missing->getStatusCode(), 'a missing project');

        foreach ($urls('Riêng') as $label => $url) {
            foreach (['PM' => $this->pm, 'member' => $this->member, 'outsider' => $this->outsider] as $who => $user) {
                $res = $this->as($user, $url);
                $this->assertSame(404, $res->getStatusCode(), "$label, $who: a project it does not take part in");
                $this->assertStringNotContainsString('Zt mẫu Riêng', (string) $res->getContent());
            }
            $this->assertSame(200, $this->as($this->owner, $url)->getStatusCode(), "$label: the Owner");
        }
        $hidden = $this->as($this->pm, $urls('Riêng')['index']);
        $this->assertSame(
            str_replace(self::MISSING, '{id}', (string) json_encode(self::withoutRequestId($missing))),
            str_replace((string) $this->projects['Riêng']->id, '{id}', (string) json_encode(self::withoutRequestId($hidden))),
            'a hidden project answers exactly like a missing one',
        );
        foreach ($urls('Chung') as $label => $url) {
            $this->assertSame(200, $this->as($this->pm, $url)->getStatusCode(), "$label: the PM, its project");
            $this->assertSame(200, $this->as($this->member, $url)->getStatusCode(), "$label: a participant");
        }
    }

    public function test_work_template_project_task_changes_follow_the_project_rule(): void
    {
        $taskId = (string) ProjectTask::factory()->create([
            'project_id' => (string) $this->projects['Riêng']->id, 'name' => 'Zt mẫu Riêng', 'conditional_tag' => 'zt_tag',
            'is_hidden' => false, 'progress_percent' => 10,
        ])->id;
        // A test role adding task.update to the PM, so the refusal shows the project rule and not a missing permission.
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'zt_task_updater', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => (string) DB::table('permissions')->where('name', 'task.update')->value('id'), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => (string) $this->pm->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        $this->assertTrue($this->pm->fresh()->hasPermission('task.update'), 'fixture: the PM holds task.update');

        $base = "/api/v1/work-template/projects/{$this->projects['Riêng']->id}/tasks/{$taskId}";
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->pm);
        $this->actingAs($this->pm, 'api');
        $headers = ['X-Tenant-ID' => (string) $this->pm->tenant_id, 'Accept' => 'application/json'];
        $this->withHeaders($headers)->putJson("$base/progress", ['progress_percent' => 90])->assertStatus(404);
        $this->withHeaders($headers)->putJson($base, ['name' => 'Zt đổi tên'])->assertStatus(404);
        $this->withHeaders($headers)->postJson("$base/toggle-conditional", ['is_visible' => false])->assertStatus(404);
        $row = DB::table('project_tasks')->where('id', $taskId)->first();
        $this->assertSame('Zt mẫu Riêng', (string) $row->name);
        $this->assertEquals(10, (float) $row->progress_percent);
        $this->assertSame(0, (int) $row->is_hidden);
    }
}
