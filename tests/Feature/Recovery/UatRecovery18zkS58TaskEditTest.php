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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Src\Foundation\EventBus;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zk — OWN-2026-024 S0.58: an edit of a task is really stored.
 *
 * Contract: the progress sent to /api/v1/tasks is stored (it answered 500); the list of tasks a task waits for is stored by the
 * general edit, in both places the application reads it from (it answered 500), without a loop and without touching a link the
 * user may not see; the bulk status change works on what is stored now, not on a copy up to five minutes old.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zkS58TaskEditTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const BULK_STATUS = '/api/auth/bulk/tasks/update-status';

    private Tenant $a;

    private User $owner;

    private User $pm;

    private Project $project;

    private Project $closed;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZK', ['pm_id' => (string) $this->pm->id]);
        $this->closed = $this->makeProject($this->a, 'Dự án kín ZK', ['pm_id' => (string) $this->persona($this->a, ['Project Manager'])->id]);
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $name, array $attributes = [], ?Project $project = null): string
    {
        return (string) Task::factory()->create($attributes + [
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) ($project ?? $this->project)->id, 'name' => $name, 'title' => $name,
            'status' => 'pending', 'progress_percent' => 0, 'dependencies_json' => null, 'assigned_to' => null, 'assignee_id' => null,
        ])->id;
    }

    /** A link as creating a task (without the company) or the dependency address (with it) stores it. */
    private function link(string $task, string $waitsFor, bool $withCompany = true): void
    {
        DB::table('task_dependencies')->insert(['tenant_id' => $withCompany ? (string) $this->a->id : null, 'task_id' => $task, 'dependency_id' => $waitsFor, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param list<string> $expected */
    private function assertWaitsFor(array $expected, string $task): void
    {
        $this->assertEqualsCanonicalizing($expected, DB::table('task_dependencies')->where('task_id', $task)->pluck('dependency_id')->all());
        $this->assertEqualsCanonicalizing($expected, Task::query()->findOrFail($task)->dependencies_json ?? []);
    }

    public function test_v1_progress_is_stored_with_its_log_and_event(): void
    {
        $id = $this->task('Xây tường');
        $events = [];
        EventBus::subscribe('Task.Progress.Updated', function (array $payload) use (&$events): void {
            $events[] = $payload;
        });
        foreach ([['status' => 'in_progress', 'progress_percent' => 40], ['progress_percent' => 60], ['status' => 'completed', 'progress_percent' => 100]] as $body) {
            $this->callAs($this->pm, 'PUT', "/api/v1/tasks/$id", $body)->assertOk()->assertJsonPath('data.task.progress_percent', $body['progress_percent']);
            $this->assertDatabaseHas('tasks', ['id' => $id] + $body);
        }
        $this->assertSame(3, DB::table('audit_logs')->where('entity_id', $id)->where('action', 'task.updated')->count());

        $this->assertEquals([[0, 40], [40, 60], [60, 100]], array_map(static fn (array $e): array => [$e['old_progress'], $e['new_progress']], $events));
        foreach ($events as $event) {
            $this->assertSame([$id, $id, (string) $this->project->id, (string) $this->pm->id], [$event['entityId'], $event['task_id'], $event['projectId'], $event['actorId']]);
        }
    }

    public function test_v1_progress_sent_as_text_is_stored(): void
    {
        $id = $this->task('Xây tường', ['status' => 'in_progress']);
        $this->callAs($this->pm, 'PUT', "/api/v1/tasks/$id", ['progress_percent' => '40'])->assertOk();
        $this->assertDatabaseHas('tasks', ['id' => $id, 'progress_percent' => 40, 'status' => 'in_progress']);
    }

    public function test_v1_a_cancelled_task_at_100_percent_stays_cancelled(): void
    {
        $cancelledNow = $this->task('Xây tường', ['status' => 'in_progress']);
        $cancelledBefore = $this->task('Đổ móng', ['status' => 'cancelled', 'progress_percent' => 50]);
        $this->callAs($this->pm, 'PUT', "/api/v1/tasks/$cancelledNow", ['status' => 'cancelled', 'progress_percent' => 100])->assertOk();
        $this->callAs($this->pm, 'PUT', "/api/v1/tasks/$cancelledBefore", ['progress_percent' => 100])->assertOk();
        foreach ([$cancelledNow, $cancelledBefore] as $id) {
            $this->assertDatabaseHas('tasks', ['id' => $id, 'progress_percent' => 100, 'status' => 'cancelled']);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function editAddresses(): array
    {
        return ['zena' => ['/api/zena/tasks/'], 'short' => ['/api/tasks/']];
    }

    /** @param array<string, mixed> $body */
    private function edit(string $address, string $task, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->callAs($this->pm, 'PUT', $address . $task, $body);
    }

    #[DataProvider('editAddresses')]
    public function test_the_tasks_a_task_waits_for_are_stored(string $address): void
    {
        [$wall, $base, $steel, $permit] = [$this->task('Xây tường'), $this->task('Đổ móng'), $this->task('Cốt thép'), $this->task('Giấy phép')];
        $this->link($wall, $permit, false);
        // Waiting for a task and for a task that one waits for is not a loop.
        $this->link($base, $steel);

        foreach ([[$base, $steel], [$base, $steel], [$steel]] as $list) {
            $this->edit($address, $wall, ['dependencies' => $list])->assertOk();
            $this->assertWaitsFor($list, $wall);
        }
        $this->assertSame(0, DB::table('task_dependencies')->whereNull('tenant_id')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('entity_id', $wall)->where('action', 'task.updated')->count(), 'the same list again is no change');

        $this->edit($address, $wall, ['name' => 'Xây tường 2'])->assertOk();
        $this->assertWaitsFor([$steel], $wall);
    }

    public function test_an_empty_list_ends_the_waiting_in_both_places(): void
    {
        foreach ([[], null] as $empty) {
            $base = $this->task('Đổ móng');
            $wall = $this->task('Xây tường', ['dependencies_json' => [$base]]);
            $this->link($wall, $base);
            $this->edit('/api/zena/tasks/', $wall, ['dependencies' => $empty])->assertOk();
            $this->assertWaitsFor([], $wall);
        }
    }

    public function test_a_loop_and_a_wrong_list_are_refused_and_store_nothing(): void
    {
        $wall = $this->task('Xây tường');
        $linked = $this->task('Trát tường');
        $this->link($linked, $wall, false);
        $listed = $this->task('Sơn tường', ['dependencies_json' => [$linked]]);
        $before = $this->snapshotTables('tasks', 'task_dependencies', 'audit_logs');
        foreach ([$wall, $linked, $listed] as $loop) {
            $this->edit('/api/zena/tasks/', $wall, ['name' => 'X', 'dependencies' => [$loop]])->assertStatus(400);
        }
        foreach (['x', [['x']], [12], ['01MISSING0000000000000000X']] as $wrong) {
            $this->edit('/api/zena/tasks/', $wall, ['name' => 'X', 'dependencies' => $wrong])->assertStatus(422);
        }
        $this->assertSame($before, $this->snapshotTables('tasks', 'task_dependencies', 'audit_logs'));
    }

    public function test_a_link_the_user_may_not_see_is_kept_and_not_named(): void
    {
        $hidden = $this->task('Việc kín', [], $this->closed);
        [$wall, $base] = [$this->task('Xây tường'), $this->task('Đổ móng')];
        $this->link($wall, $hidden);
        // A loop through the hidden task is not reported: the answer would tell that it exists (S0.39).
        $this->link($base, $hidden);
        $this->link($hidden, $wall);
        foreach ([[$base], []] as $list) {
            $answer = $this->edit('/api/zena/tasks/', $wall, ['dependencies' => $list])->assertOk();
            $this->assertStringNotContainsString($hidden, (string) $answer->getContent());
            $this->assertEqualsCanonicalizing([$hidden, ...$list], DB::table('task_dependencies')->where('task_id', $wall)->pluck('dependency_id')->all());
        }
        $this->edit('/api/zena/tasks/', $wall, ['dependencies' => [$hidden]])->assertStatus(422);
    }

    public function test_the_list_is_not_stored_when_the_log_cannot_be_written(): void
    {
        [$wall, $base] = [$this->task('Xây tường'), $this->task('Đổ móng')];
        $before = $this->snapshotTables('tasks', 'task_dependencies');
        $reached = false;
        DB::beforeExecuting(static function (string $query, array $bindings) use (&$reached): void {
            if (str_contains($query, 'audit_logs') && in_array('task.updated', $bindings, true)) {
                $reached = true;

                throw new \RuntimeException('log unavailable');
            }
        });
        $this->edit('/api/zena/tasks/', $wall, ['dependencies' => [$base]])->assertStatus(500);
        $this->assertTrue($reached, 'the change got as far as its row');
        $this->assertSame($before, $this->snapshotTables('tasks', 'task_dependencies'));
    }

    public function test_a_bulk_status_change_back_to_an_earlier_status_is_stored(): void
    {
        $mine = ['assigned_to' => (string) $this->owner->id, 'assignee_id' => (string) $this->owner->id];
        $ids = [$this->task('Xây tường', $mine), $this->task('Đổ móng', $mine)];
        // The test store hands back the very same object; every real store hands back a copy, as this setting does.
        config(['cache.stores.array.serialize' => true]);
        Cache::forgetDriver('array');
        foreach (['completed', 'pending', 'completed'] as $status) {
            $answer = $this->callAs($this->owner, 'POST', self::BULK_STATUS, ['task_ids' => $ids, 'status' => $status])->assertOk();
            $this->assertSame([2, 0], [$answer->json('data.success'), $answer->json('data.failed')]);
            $this->assertSame([$status, $status], DB::table('tasks')->whereIn('id', $ids)->pluck('status')->all());
        }
    }

    public function test_a_bulk_status_change_uses_who_the_task_belongs_to_now(): void
    {
        $id = $this->task('Xây tường', ['assigned_to' => (string) $this->owner->id, 'assignee_id' => (string) $this->owner->id]);
        $body = ['task_ids' => [$id], 'status' => 'in_progress'];
        $this->assertSame(1, $this->callAs($this->owner, 'POST', self::BULK_STATUS, $body)->assertOk()->json('data.success'));

        DB::table('tasks')->where('id', $id)->update(['assignee_id' => null, 'assigned_to' => null]);
        $answer = $this->callAs($this->owner, 'POST', self::BULK_STATUS, ['status' => 'completed'] + $body)->assertOk();
        $this->assertSame([0, 1], [$answer->json('data.success'), $answer->json('data.failed')]);
        $this->assertDatabaseHas('tasks', ['id' => $id, 'status' => 'in_progress']);
    }
}
