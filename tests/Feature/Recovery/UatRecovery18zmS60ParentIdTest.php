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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zm — OWN-2026-024 S0.60: the parent of a task.
 *
 * Contract: no answer gives the id of a parent task the user may not see, whichever address returns the child; such a parent reads
 * as none, a parent the user may see stays, and what is stored never changes.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zmS60ParentIdTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $pm;

    private User $helper;

    /** @var array<string, string> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        // The gates are not what is tested here: both roles get every right, so that each address answers.
        foreach (DB::table('roles')->whereIn('name', ['Project Manager', 'site_engineer'])->pluck('id') as $role) {
            foreach (DB::table('permissions')->pluck('id') as $permission) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->a = Tenant::factory()->create();
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->helper = $this->persona($this->a, ['site_engineer']); // takes no part in the project, only has a task in it
        $project = $this->makeProject($this->a, 'Nhà phố ZM', ['pm_id' => (string) $this->pm->id]);
        $this->addParticipant($project, $this->pm);
        $closed = $this->makeProject($this->a, 'Dự án kín ZM');
        $hidden = $this->task($closed, 'Việc kín');
        $seen = $this->task($project, 'Phần thô');
        $wall = $this->task($project, 'Xây tường', $hidden, $this->pm);
        $this->ids = [
            'project' => (string) $project->id, 'user' => (string) $this->pm->id, 'hidden' => $hidden, 'seen' => $seen,
            'wall' => $wall, 'wallAssignment' => $this->assignment($wall), 'roof' => $roof = $this->task($project, 'Lợp mái', $seen, $this->pm), 'roofAssignment' => $this->assignment($roof),
            'helpers' => $this->task($project, 'Trát tường', $seen, $this->helper),
        ];
    }

    private function task(Project $project, string $name, ?string $parent = null, ?User $assignee = null): string
    {
        $assignee = $assignee === null ? null : (string) $assignee->id;

        return (string) Task::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $project->id, 'name' => $name, 'title' => $name, 'parent_id' => $parent,
            'status' => 'in_progress', 'progress_percent' => 10, 'assigned_to' => $assignee, 'assignee_id' => $assignee,
        ])->id;
    }

    private function assignment(string $task): string
    {
        return (string) TaskAssignment::query()->create([
            'task_id' => $task, 'tenant_id' => (string) $this->a->id, 'user_id' => (string) $this->pm->id, 'role' => 'assignee', 'split_percent' => 40, 'assigned_at' => now(),
        ])->getKey();
    }

    /** @return array<string, array{0: string, 1: string, 2?: array<string, mixed>}> */
    public static function answers(): array
    {
        $cases = [];
        foreach ([
            '/api/projects', '/api/projects/{project}', '/api/projects/{project}/tasks', '/api/tasks', '/api/tasks/{task}', '/api/task-assignments', '/api/task-assignments/{assignment}',
            '/api/dashboard/users/{user}/assignments', '/api/v1/dashboard/users/{user}/assignments', '/api/zena/projects', '/api/zena/projects/{project}', '/api/zena/tasks', '/api/zena/tasks/{task}',
        ] as $address) {
            $cases["GET $address"] = ['GET', $address];
        }

        return $cases + [
            'edit' => ['PUT', '/api/zena/tasks/{task}', ['name' => 'Tên mới']],
            'status' => ['PATCH', '/api/zena/tasks/{task}/status', ['status' => 'in_progress']],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('answers')]
    public function test_no_answer_names_a_hidden_parent(string $method, string $address, array $body = []): void
    {
        $content = '';
        foreach (['wall', 'roof'] as $task) { // a hidden parent, and one the user may see
            $ids = $this->ids + ['task' => $this->ids[$task], 'assignment' => $this->ids[$task . 'Assignment']];
            $url = preg_replace_callback('/\{(\w+)\}/', static fn (array $found): string => $ids[$found[1]], $address);
            $content .= $this->callAs($this->pm, $method, $url, $body)->assertSuccessful()->getContent();
        }
        $this->assertStringNotContainsString($this->ids['hidden'], $content);
        $this->assertStringContainsString('"parent_id":"' . $this->ids['seen'] . '"', $content);
        $this->assertStringContainsString('"parent_id":null', $content);
        // Only the answer leaves it out.
        $this->assertDatabaseHas('tasks', ['id' => $this->ids['wall'], 'parent_id' => $this->ids['hidden']]);
        $this->assertDatabaseHas('tasks', ['id' => $this->ids['roof'], 'parent_id' => $this->ids['seen']]);
    }

    public function test_a_person_who_only_has_the_child_task_is_not_told_its_parent(): void
    {
        $url = '/api/zena/tasks/' . $this->ids['helpers'];
        $this->callAs($this->helper, 'GET', $url)->assertOk()->assertJsonPath('data.id', $this->ids['helpers'])->assertJsonPath('data.parent_id', null);
        $this->callAs($this->pm, 'GET', $url)->assertOk()->assertJsonPath('data.parent_id', $this->ids['seen']);

        // Sending the task back as it was shown does not take it out of its parent.
        $this->callAs($this->helper, 'PUT', $url, ['name' => 'Trát tường ngoài', 'parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null);
        $this->assertDatabaseHas('tasks', ['id' => $this->ids['helpers'], 'name' => 'Trát tường ngoài', 'parent_id' => $this->ids['seen']]);

        // The parent becomes visible with the right to see it, and work without a signed-in user is given everything.
        DB::table('tasks')->where('id', $this->ids['seen'])->update(['assigned_to' => (string) $this->helper->id]);
        $this->callAs($this->helper, 'GET', $url)->assertOk()->assertJsonPath('data.parent_id', $this->ids['seen']);
        Auth::forgetGuards();
        $this->assertSame($this->ids['hidden'], Task::query()->withoutGlobalScopes()->findOrFail($this->ids['wall'])->toArray()['parent_id']);
    }
}
