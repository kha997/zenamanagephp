<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zo — OWN-2026-024 S0.62: three rules around a task and its parent.
 *
 * Contract: a later edit cannot make a task wait for its own parent, as creation cannot; an optional field sent empty at creation is
 * as not sent; cleaning the mock data deletes no task below a test task unless it is test data itself.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zoS62SubtaskRulesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $pm;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        // Who may do this is not what is tested here: the PM role gets every right, so that each address answers.
        $role = DB::table('roles')->where('name', 'Project Manager')->value('id');
        foreach (DB::table('permissions')->pluck('id') as $permission) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->a = Tenant::factory()->create();
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZO', ['pm_id' => (string) $this->pm->id]);
        $this->addParticipant($this->project, $this->pm);
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $name, array $attributes = [], ?Project $project = null): string
    {
        return (string) Task::factory()->create($attributes + [
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) ($project ?? $this->project)->id, 'name' => $name, 'title' => $name,
            'status' => 'in_progress', 'progress_percent' => 10, 'assigned_to' => null, 'assignee_id' => null,
        ])->id;
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: int}> */
    public static function waits(): array
    {
        return [
            'zena: edit' => ['PUT', '/api/zena/tasks/{task}', 'dependencies', 400],
            'api: edit' => ['PUT', '/api/tasks/{task}', 'dependencies', 400],
            'v1: edit' => ['PUT', '/api/v1/tasks/{task}', 'dependencies', 422],
            'zena: one link' => ['POST', '/api/zena/tasks/{task}/dependencies', 'dependency_id', 400],
        ];
    }

    #[DataProvider('waits')]
    public function test_a_task_cannot_be_made_to_wait_for_its_parent(string $method, string $address, string $field, int $refused): void
    {
        $parent = $this->task('Phần thô');
        $child = $this->task('Xây tường', ['parent_id' => $parent]);
        $sibling = $this->task('Đổ móng', ['parent_id' => $parent]);
        $send = fn (string $task, string $waitsFor) => $this->callAs($this->pm, $method, str_replace('{task}', $task, $address), [$field => $field === 'dependencies' ? [$waitsFor] : $waitsFor]);

        $this->assertStringContainsString($refused === 400 ? 'parent task' : 'task cha', (string) json_encode($send($child, $parent)->assertStatus($refused)->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame([], Task::query()->findOrFail($child)->dependencies_json ?? []);
        $this->assertDatabaseMissing('task_dependencies', ['task_id' => $child]);

        // Another task below the same parent, and a parent that waits for its subtask, are as before.
        $send($child, $sibling)->assertOk();
        $send($parent, $child)->assertOk();
        $this->assertSame([$sibling], Task::query()->findOrFail($child)->dependencies_json);
        $this->assertSame([$child], Task::query()->findOrFail($parent)->dependencies_json);
    }

    #[DataProvider('waits')]
    public function test_a_hidden_parent_is_not_told(string $method, string $address, string $field): void
    {
        $hidden = $this->task('Việc kín', [], $this->makeProject($this->a, 'Dự án kín ZO'));
        $child = $this->task('Xây tường', ['parent_id' => $hidden]);
        $answers = [];
        foreach ([$hidden, '01HZZZZZZZZZZZZZZZZZZZZZZZ'] as $waitsFor) {
            $answer = $this->callAs($this->pm, $method, str_replace('{task}', $child, $address), [$field => $field === 'dependencies' ? [$waitsFor] : $waitsFor])->assertStatus(422)->json();
            unset($answer['error']['id'], $answer['error']['timestamp'], $answer['timestamp'], $answer['request_id'], $answer['trace_id']);
            $answers[] = str_replace($waitsFor, '', (string) json_encode($answer));
        }
        $this->assertSame($answers[1], $answers[0]);
    }

    /** @return array<string, array{0: string}> */
    public static function creations(): array
    {
        return ['zena' => ['/api/zena/tasks'], 'api' => ['/api/tasks']];
    }

    #[DataProvider('creations')]
    public function test_an_optional_field_sent_empty_is_as_not_sent(string $address): void
    {
        foreach ([['is_hidden' => null], ['visibility' => null], ['client_approved' => null], ['is_hidden' => '', 'visibility' => '', 'client_approved' => '']] as $empty) {
            $id = $this->callAs($this->pm, 'POST', $address, $empty + ['project_id' => (string) $this->project->id, 'name' => 'Xây tường'])->assertCreated()->json('data.id');
            $this->assertDatabaseHas('tasks', ['id' => $id, 'is_hidden' => false, 'visibility' => 'team', 'client_approved' => false]);
        }
        $id = $this->callAs($this->pm, 'POST', $address, ['project_id' => (string) $this->project->id, 'name' => 'Xây tường', 'is_hidden' => true, 'visibility' => 'private', 'client_approved' => true])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('tasks', ['id' => $id, 'is_hidden' => true, 'visibility' => 'private', 'client_approved' => true]);
    }

    public function test_cleaning_mock_data_keeps_real_tasks_below_a_test_task(): void
    {
        $plain = ['description' => null];
        $testProject = $this->makeProject($this->a, 'Mock ZO');
        $top = $this->task('Phần thô', $plain);
        $test = $this->task('Test parent', $plain + ['parent_id' => $top]);
        $kept = $this->task('Xây tường', $plain + ['parent_id' => $test]);
        $below = $this->task('Trát tường', $plain + ['parent_id' => $kept]);
        $testChild = $this->task('Test child', $plain + ['parent_id' => $test]);
        $ofTestProject = $this->task('Lợp mái', $plain, $testProject);
        $keptToo = $this->task('Sơn tường', $plain + ['parent_id' => $ofTestProject]);

        $this->artisan('mock:clean', ['--force' => true])->assertSuccessful();

        foreach ([$test, $testChild] as $gone) {
            $this->assertDatabaseMissing('tasks', ['id' => $gone]);
        }
        foreach ([[$top, null], [$kept, null], [$below, $kept], [$keptToo, null]] as [$task, $parent]) {
            $this->assertDatabaseHas('tasks', ['id' => $task, 'parent_id' => $parent]);
        }
    }
}
