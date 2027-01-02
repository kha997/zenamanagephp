<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TaskDependencyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zl — OWN-2026-024 S0.59: the tasks a task waits for.
 *
 * Contract: no answer gives the id of a task the user may not see, whichever address returns the waiting task, while the ids the
 * user may see stay; a link made together with the task can be removed, is seen as present and counts for a loop; adding or
 * removing one link changes both places the application reads the list from.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zlS59DependencyIdsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $pm;

    private Project $project;

    /** @var array<string, string> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        // The gates are not what is tested here: the PM role gets every right, so that each address answers.
        $role = DB::table('roles')->where('name', 'Project Manager')->value('id');
        foreach (DB::table('permissions')->pluck('id') as $permission) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->a = Tenant::factory()->create();
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZL', ['pm_id' => (string) $this->pm->id]);
        $this->addParticipant($this->project, $this->pm);
        $closed = $this->makeProject($this->a, 'Dự án kín ZL', ['pm_id' => (string) $this->persona($this->a, ['Project Manager'])->id]);
        $hidden = $this->task('Việc kín', [], $closed);
        $seen = $this->task('Đổ móng', ['dependencies_json' => [$hidden]]);
        $wall = $this->task('Xây tường', ['dependencies_json' => [$hidden, $seen], 'assigned_to' => (string) $this->pm->id, 'assignee_id' => (string) $this->pm->id]);
        $this->link($wall, $hidden);
        $this->link($wall, $seen);
        $assignment = (string) TaskAssignment::query()->create([
            'task_id' => $wall, 'tenant_id' => (string) $this->a->id, 'user_id' => (string) $this->pm->id, 'role' => 'assignee', 'split_percent' => 40, 'assigned_at' => now(),
        ])->getKey();
        $this->ids = ['project' => (string) $this->project->id, 'user' => (string) $this->pm->id, 'assignment' => $assignment, 'hidden' => $hidden, 'seen' => $seen, 'wall' => $wall, 'free' => $this->task('Trát tường')];
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $name, array $attributes = [], ?Project $project = null): string
    {
        return (string) Task::factory()->create($attributes + [
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) ($project ?? $this->project)->id, 'name' => $name, 'title' => $name,
            'status' => 'in_progress', 'progress_percent' => 10, 'dependencies_json' => null, 'assigned_to' => null, 'assignee_id' => null,
        ])->id;
    }

    private function link(string $task, string $waitsFor, bool $withCompany = true): void
    {
        DB::table('task_dependencies')->insert(['tenant_id' => $withCompany ? (string) $this->a->id : null, 'task_id' => $task, 'dependency_id' => $waitsFor, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, array{0: string, 1: string, 2?: array<string, mixed>}> */
    public static function answers(): array
    {
        $cases = [];
        foreach ([
            '/api/projects', '/api/projects/{project}', '/api/projects/{project}/tasks', '/api/tasks', '/api/tasks/{wall}', '/api/task-assignments', '/api/task-assignments/{assignment}',
            '/api/dashboard/users/{user}/assignments', '/api/v1/dashboard/users/{user}/assignments', '/api/zena/projects', '/api/zena/projects/{project}', '/api/zena/tasks', '/api/zena/tasks/{wall}',
            '/api/zena/tasks/{wall}/dependencies', '/api/v1/projects', '/api/v1/projects/{project}', '/api/v1/tasks', '/api/v1/tasks/{wall}', '/api/v1/task-assignments/{assignment}',
        ] as $address) {
            $cases["GET $address"] = ['GET', $address];
        }

        return $cases + [
            'edit' => ['PUT', '/api/zena/tasks/{wall}', ['name' => 'Xây tường 2']],
            'status' => ['PATCH', '/api/zena/tasks/{wall}/status', ['status' => 'in_progress']],
            'wait for one more' => ['POST', '/api/zena/tasks/{wall}/dependencies', ['dependency_id' => '{free}']],
            'v1: edit' => ['PUT', '/api/v1/tasks/{wall}', ['name' => 'Xây tường 2']],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('answers')]
    public function test_no_answer_names_a_hidden_task(string $method, string $address, array $body = []): void
    {
        $fill = fn (string $text): string => preg_replace_callback('/\{(\w+)\}/', fn (array $found): string => $this->ids[$found[1]], $text);
        $content = (string) $this->callAs($this->pm, $method, $fill($address), array_map($fill, $body))->assertSuccessful()->getContent();
        $this->assertStringNotContainsString($this->ids['hidden'], $content);
        $this->assertStringContainsString($this->ids['seen'], $content);
        // Only the answer leaves it out.
        $this->assertContains($this->ids['hidden'], Task::query()->findOrFail($this->ids['wall'])->dependencies_json);
    }

    public function test_the_order_stays_and_who_may_see_every_task_still_gets_every_id(): void
    {
        $both = [$this->ids['hidden'], $this->ids['seen']];
        $owner = $this->persona($this->a, ['super_admin']);
        foreach (['/api/zena/tasks/' => 'data.dependencies_json', '/api/v1/tasks/' => 'data.task.dependencies'] as $address => $at) {
            $this->callAs($this->pm, 'GET', $address . $this->ids['wall'])->assertOk()->assertJsonPath($at, [$this->ids['seen']]);
            $this->callAs($owner, 'GET', $address . $this->ids['wall'])->assertOk()->assertJsonPath($at, $both);
        }
        // A link to a task that is gone is not given either, and a task without a list stays as it was.
        DB::table('tasks')->where('id', $this->ids['seen'])->delete();
        $this->callAs($owner, 'GET', '/api/zena/tasks/' . $this->ids['wall'])->assertOk()->assertJsonPath('data.dependencies_json', [$this->ids['hidden']]);
        $this->callAs($owner, 'GET', '/api/zena/tasks/' . $this->ids['free'])->assertOk()->assertJsonPath('data.dependencies_json', null);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function edits(): array
    {
        return ['zena' => ['/api/zena/tasks/', 'data.dependencies_json'], 'v1' => ['/api/v1/tasks/', 'data.task.dependencies']];
    }

    #[DataProvider('edits')]
    public function test_saving_the_list_as_it_was_shown_keeps_the_hidden_task(string $address, string $at): void
    {
        // Listed in the task only, as the v1 edit stores it, and in both places, as creating a task does.
        $listedOnly = $this->task('Lợp mái', ['dependencies_json' => [$this->ids['hidden'], $this->ids['seen']]]);
        foreach ([$listedOnly, $this->ids['wall']] as $task) {
            $shown = $this->callAs($this->pm, 'GET', $address . $task)->assertOk()->json($at);
            $this->assertSame([$this->ids['seen']], $shown);
            foreach ([$shown, [$this->ids['free']], [], null] as $list) {
                $this->callAs($this->pm, 'PUT', $address . $task, ['dependencies' => $list])->assertOk()->assertJsonPath($at, $list ?? []);
                $this->assertEqualsCanonicalizing([$this->ids['hidden'], ...($list ?? [])], Task::query()->findOrFail($task)->dependencies_json);
                if ($address === '/api/zena/tasks/') {
                    $this->assertDatabaseHas('task_dependencies', ['task_id' => $task, 'dependency_id' => $this->ids['hidden']]);
                }
            }
        }
    }

    public function test_a_longer_list_needs_no_more_queries_for_the_ids(): void
    {
        foreach (['/api/zena/tasks', '/api/v1/tasks', '/api/zena/projects'] as $address) {
            $counts = [];
            foreach ([0, 6] as $more) {
                for ($i = 0; $i < $more; $i++) {
                    $this->task("Việc thêm $i", ['dependencies_json' => [$this->ids['hidden'], $this->ids['seen']]]);
                }
                $this->callAs($this->pm, 'GET', $address)->assertOk();
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->callAs($this->pm, 'GET', $address)->assertOk();
                $counts[] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            $this->assertSame($counts[0], $counts[1], $address);
        }
    }

    /** @param list<string> $expected */
    private function assertWaitsFor(array $expected, string $task): void
    {
        $this->assertEqualsCanonicalizing($expected, DB::table('task_dependencies')->where('task_id', $task)->pluck('dependency_id')->all());
        $this->assertEqualsCanonicalizing($expected, Task::query()->findOrFail($task)->dependencies_json ?? []);
    }

    public function test_links_made_with_the_task_can_be_removed_one_by_one(): void
    {
        $waits = [$this->ids['free'], $this->ids['seen']];
        $id = (string) $this->callAs($this->pm, 'POST', '/api/zena/tasks', ['project_id' => $this->ids['project'], 'name' => 'Lợp mái', 'dependencies' => $waits])->assertCreated()->json('data.id');
        $this->assertWaitsFor($waits, $id);
        $this->assertSame([(string) $this->a->id], DB::table('task_dependencies')->where('task_id', $id)->distinct()->pluck('tenant_id')->all());

        $this->remove($id, $this->ids['free'])->assertOk()->assertJsonPath('data.dependencies_json', [$this->ids['seen']]);
        $this->assertWaitsFor([$this->ids['seen']], $id);
        $this->remove($id, $this->ids['seen'])->assertOk();
        $this->assertWaitsFor([], $id);
        $this->remove($id, $this->ids['seen'])->assertStatus(400);
    }

    public function test_a_link_stored_before_without_the_company_works_like_any_other(): void
    {
        [$roof, $frame] = [$this->task('Lợp mái'), $this->task('Dựng khung')];
        $this->link($roof, $frame, false);
        // It is there already, and the other way round would be a loop.
        $this->add($roof, $frame)->assertStatus(400);
        $this->add($frame, $roof)->assertStatus(400);
        $this->assertSame(1, DB::table('task_dependencies')->whereIn('task_id', [$roof, $frame])->count());
        $this->remove($roof, $frame)->assertOk();
        $this->assertWaitsFor([], $roof);

        // Such a link of another company is not reached.
        $b = Tenant::factory()->create();
        $foreign = array_map(fn (string $name): string => $this->task($name, ['tenant_id' => (string) $b->id], $this->makeProject($b, $name)), ['B một', 'B hai']);
        $this->link($foreign[0], $foreign[1], false);
        $this->assertFalse(app(TaskDependencyService::class)->removeDependency($foreign[0], $foreign[1], (string) $this->a->id)['success']);
        $this->assertDatabaseHas('task_dependencies', ['task_id' => $foreign[0], 'dependency_id' => $foreign[1]]);
    }

    public function test_one_link_is_added_and_removed_in_both_places(): void
    {
        [$roof, $frame] = [$this->task('Lợp mái'), $this->task('Dựng khung')];
        $this->add($roof, $frame)->assertOk()->assertJsonPath('data.dependencies_json', [$frame]);
        $this->assertWaitsFor([$frame], $roof);
        $this->remove($roof, $frame)->assertOk();
        $this->assertWaitsFor([], $roof);

        // The v1 edit stores the list in one place only; such a link can be removed too.
        Task::query()->findOrFail($roof)->update(['dependencies_json' => [$frame]]);
        $this->remove($roof, $frame)->assertOk();
        $this->assertWaitsFor([], $roof);

        // A hidden task in the list survives the change of another one.
        $this->remove($this->ids['wall'], $this->ids['seen'])->assertOk();
        $this->assertWaitsFor([$this->ids['hidden']], $this->ids['wall']);
    }

    private function add(string $task, string $waitsFor): \Illuminate\Testing\TestResponse
    {
        return $this->callAs($this->pm, 'POST', "/api/zena/tasks/$task/dependencies", ['dependency_id' => $waitsFor]);
    }

    private function remove(string $task, string $waitsFor): \Illuminate\Testing\TestResponse
    {
        return $this->callAs($this->pm, 'DELETE', "/api/zena/tasks/$task/dependencies/$waitsFor?dependency_id=$waitsFor");
    }
}
