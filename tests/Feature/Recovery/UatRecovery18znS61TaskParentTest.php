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
 * UAT RECOVERY 18zn — OWN-2026-024 S0.61: a task is created below another.
 *
 * Contract: creating a task stores the parent, the order and the spent hours that were sent and checked; an edit leaves the parent as
 * it is; deleting a parent keeps its subtasks, without a parent, and the log of the deletion names them.
 */
#[Group('uat-recovery-18')]
class UatRecovery18znS61TaskParentTest extends TestCase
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
        $this->project = $this->makeProject($this->a, 'Nhà phố ZN', ['pm_id' => (string) $this->pm->id]);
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

    /** @return array<string, array{0: string}> */
    public static function creations(): array
    {
        return ['zena' => ['/api/zena/tasks'], 'api' => ['/api/tasks']];
    }

    #[DataProvider('creations')]
    public function test_creating_a_task_stores_what_was_sent(string $address): void
    {
        $parent = $this->task('Phần thô');
        $sent = ['project_id' => (string) $this->project->id, 'name' => 'Xây tường', 'parent_id' => $parent, 'order' => 3, 'spent_hours' => 2.5];
        $id = $this->callAs($this->pm, 'POST', $address, $sent)->assertCreated()->assertJsonPath('data.parent_id', $parent)->assertJsonPath('data.order', 3)->json('data.id');
        $this->assertDatabaseHas('tasks', ['id' => $id, 'parent_id' => $parent, 'order' => 3, 'spent_hours' => 2.5, 'created_by' => (string) $this->pm->id, 'updated_by' => (string) $this->pm->id]);

        // Without them, and with each sent empty, the task has none.
        foreach ([[], ['parent_id' => null, 'order' => null, 'spent_hours' => null]] as $none) {
            $id = $this->callAs($this->pm, 'POST', $address, $none + ['project_id' => (string) $this->project->id, 'name' => 'Lợp mái'])->assertCreated()->json('data.id');
            $this->assertDatabaseHas('tasks', ['id' => $id, 'parent_id' => null, 'order' => 0, 'spent_hours' => null]);
        }
    }

    #[DataProvider('creations')]
    public function test_a_parent_or_number_that_cannot_be_stored_is_refused(string $address): void
    {
        $parent = $this->task('Phần thô');
        $elsewhere = $this->task('Việc dự án khác', [], $this->makeProject($this->a, 'Dự án khác ZN'));
        $before = DB::table('tasks')->count();
        foreach ([['parent_id' => $elsewhere], ['parent_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], ['order' => 2147483648], ['spent_hours' => 1000000]] as $wrong) {
            $this->callAs($this->pm, 'POST', $address, $wrong + ['project_id' => (string) $this->project->id, 'name' => 'Xây tường'])->assertStatus(422);
        }
        $this->callAs($this->pm, 'POST', $address, ['project_id' => (string) $this->project->id, 'name' => 'Xây tường', 'parent_id' => $parent, 'dependencies' => [$parent]])->assertStatus(400);
        $this->assertSame($before, DB::table('tasks')->count());
    }

    /** @return array<string, array{0: string}> */
    public static function tasks(): array
    {
        return ['zena' => ['/api/zena/tasks/'], 'api' => ['/api/tasks/'], 'v1' => ['/api/v1/tasks/']];
    }

    #[DataProvider('tasks')]
    public function test_an_edit_leaves_the_parent_as_it_is(string $address): void
    {
        $child = $this->task('Xây tường', ['parent_id' => $parent = $this->task('Phần thô')]);
        foreach ([[], ['parent_id' => null], ['parent_id' => $this->task('Hoàn thiện')]] as $i => $sent) {
            $this->callAs($this->pm, 'PUT', $address . $child, $sent + ['name' => "Xây tường $i"])->assertOk();
            $this->assertDatabaseHas('tasks', ['id' => $child, 'name' => "Xây tường $i", 'parent_id' => $parent]);
        }
    }

    #[DataProvider('tasks')]
    public function test_deleting_a_parent_keeps_its_subtasks_and_names_them_in_the_log(string $address): void
    {
        $top = $this->task('Công trình');
        $parent = $this->task('Phần thô', ['parent_id' => $top]);
        $children = [$this->task('Xây tường', ['parent_id' => $parent]), $this->task('Lợp mái', ['parent_id' => $parent])];
        $grandchild = $this->task('Trát tường', ['parent_id' => $children[0]]);

        $this->callAs($this->pm, 'DELETE', $address . $parent)->assertSuccessful();

        $this->assertDatabaseMissing('tasks', ['id' => $parent]);
        foreach ($children as $child) {
            $this->assertDatabaseHas('tasks', ['id' => $child, 'parent_id' => null, 'deleted_at' => null]);
        }
        $this->assertDatabaseHas('tasks', ['id' => $grandchild, 'parent_id' => $children[0]]);
        $this->assertDatabaseHas('tasks', ['id' => $top]);
        $row = DB::table('audit_logs')->where('action', 'task.deleted')->where('entity_id', $parent)->sole();
        $logged = json_decode((string) $row->old_data, true);
        $this->assertSame($top, $logged['parent_id']);
        $this->assertEqualsCanonicalizing($children, $logged['subtasks']);
    }
}
