<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;

/**
 * UAT RECOVERY 08c — OWN-2026-024 Owner decision M4: NULL assignment share = UNRECORDED, never zero.
 *
 *  1. Allocation on a task that still has an unrecorded share fails closed (409) on every routed write path — including the
 *     v1 task update that would replace (and so silently delete) the assignment set. Nothing is written or rewritten.
 *  2. Removing an assignment is not an allocation and stays possible; once no unrecorded share is left, allocation works.
 *  3. No new row can be created without a recorded share (both models); omitting it keeps the approved 100 % default.
 *  4. The only reconciliation path is `task-assignments:shares`: read-only aggregate report; `set` is a dry run unless
 *     --apply, needs a reason and an approving Owner of the task's company, never exceeds 100 %, never touches a recorded
 *     share, and writes a strict audit row in the same transaction. No automatic or bulk backfill exists.
 *  5. The split_percent migration rollback refuses while any share is recorded (no silent data loss).
 *  6. The legacy (unlocked) assignment writers stay unrouted.
 */
#[Group('uat-recovery-08')]
class UatRecovery08cNullShareSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    private Project $project;

    private User $pm;

    private User $memberA;

    private User $memberB;

    private User $ownerA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pm = $this->actor($this->a, 'Project Manager', 'project_manager');
        $this->memberA = $this->actor($this->a, 'Project Member', 'team_member');
        $this->memberB = $this->actor($this->a, 'Project Member', 'team_member');
        $this->ownerA = $this->actor($this->a, 'super_admin', null);
        $this->ownerB = $this->actor($this->b, 'super_admin', null);
        $this->project = Project::factory()->create(['tenant_id' => $this->a->id, 'pm_id' => $this->pm->id]);
        $participant = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $participant, 'name' => 'S08c Participant', 'scope' => 'project', 'is_active' => true, 'tenant_id' => $this->a->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$this->memberA, $this->memberB] as $u) {
            DB::table('project_user_roles')->insert(['id' => (string) Str::ulid(), 'project_id' => $this->project->id, 'user_id' => $u->id, 'role_id' => $participant, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    // ------------------------------------------------------------------ 1. fail closed

    public function test_every_allocation_path_fails_closed_while_a_share_is_unrecorded(): void
    {
        $t = $this->task();
        $recorded = $this->row($t, $this->memberB, 40.0);
        $legacy = $this->row($t, $this->memberA, null);
        $before = $this->snapshot($t);

        $attempts = [
            'dashboard store' => ['POST', "/api/dashboard/tasks/{$t->id}/assignments", ['user_id' => $this->pm->id, 'role' => 'reviewer', 'split_percent' => 10]],
            'v1 store' => ['POST', '/api/v1/task-assignments', ['task_id' => $t->id, 'user_id' => $this->pm->id, 'role' => 'reviewer', 'split_percent' => 10]],
            'dashboard update of a recorded share' => ['PUT', "/api/dashboard/assignments/{$recorded}", ['split_percent' => 20]],
            'v1 update of a recorded share' => ['PUT', "/api/v1/task-assignments/{$recorded}", ['split_percent' => 20]],
            'dashboard update of the unrecorded share itself' => ['PUT', "/api/dashboard/assignments/{$legacy}", ['split_percent' => 60]],
        ];
        foreach ($attempts as $label => [$method, $uri, $body]) {
            $res = $this->api($this->pm, $method, $uri, $body);
            $this->assertSame(409, $res->getStatusCode(), "{$label}: " . $res->getContent());
            $this->assertSame($before, $this->snapshot($t), "{$label}: nothing written or rewritten");
        }

        // The v1 task update request does not accept `assignments` (UpdateTaskRequest has no rule for it), so over HTTP the
        // assignment set is left untouched ...
        $res = $this->api($this->pm, 'PUT', "/api/v1/tasks/{$t->id}", ['assignments' => [['user_id' => (string) $this->memberA->id, 'role' => 'assignee', 'split_percent' => 100]]]);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame($before, $this->snapshot($t), 'v1 task update never replaces assignments');

        // ... and the service-level replacement, which would delete the unrecorded row, fails closed and rolls back.
        try {
            app(\Src\CoreProject\Services\TaskService::class)->updateTask((string) $t->id, ['assignments' => [['user_id' => (string) $this->memberA->id, 'role' => 'assignee', 'split_percent' => 100]]]);
            $this->fail('the assignment set of a task with an unrecorded share was replaced');
        } catch (\App\Services\TaskAssignmentShareException $e) {
            $this->assertSame(409, $e->httpStatus());
        }
        $this->assertSame($before, $this->snapshot($t), 'service replacement wrote nothing');
    }

    public function test_unassigning_is_allowed_and_frees_the_task_once_no_unrecorded_share_is_left(): void
    {
        $t = $this->task();
        $legacy = $this->row($t, $this->memberA, null);

        $this->assertSame(200, $this->api($this->pm, 'DELETE', "/api/dashboard/assignments/{$legacy}")->getStatusCode());
        $res = $this->api($this->pm, 'POST', "/api/dashboard/tasks/{$t->id}/assignments", ['user_id' => $this->memberA->id, 'role' => 'assignee', 'split_percent' => 100]);
        $this->assertSame(201, $res->getStatusCode(), (string) $res->getContent());
    }

    // ------------------------------------------------------------------ 3. no new unrecorded share

    public function test_no_model_can_create_a_row_without_a_recorded_share(): void
    {
        $t = $this->task();
        foreach ([\App\Models\TaskAssignment::class, \Src\CoreProject\Models\TaskAssignment::class] as $model) {
            try {
                $model::query()->create(['task_id' => $t->id, 'user_id' => $this->memberA->id, 'tenant_id' => $this->a->id, 'role' => 'assignee', 'split_percent' => null, 'assigned_at' => now()]);
                $this->fail("{$model} created a row with an explicit NULL share");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('M4', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('task_assignments')->where('task_id', $t->id)->count());

        // Omitting the share keeps the approved single-assignee default (v1 model).
        $row = \Src\CoreProject\Models\TaskAssignment::query()->create(['task_id' => $t->id, 'user_id' => $this->memberA->id, 'tenant_id' => $this->a->id, 'role' => 'assignee', 'assigned_at' => now()]);
        $this->assertEqualsWithDelta(100.0, (float) DB::table('task_assignments')->where('id', $row->id)->value('split_percent'), 0.001);
    }

    public function test_a_recorded_share_can_never_be_erased_and_readers_never_infer_zero(): void
    {
        $t = $this->task();
        $recorded = $this->row($t, $this->memberA, 40.0);
        $legacy = $this->row($t, $this->memberB, null);

        foreach ([\App\Models\TaskAssignment::class, \Src\CoreProject\Models\TaskAssignment::class] as $model) {
            try {
                $model::query()->withoutGlobalScopes()->findOrFail($recorded)->update(['split_percent' => null]);
                $this->fail("{$model} erased a recorded share");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('M4', $e->getMessage());
            }
            // Other fields of an unrecorded (legacy) row can still change; its share stays NULL.
            $model::query()->withoutGlobalScopes()->findOrFail($legacy)->update(['status' => 'accepted']);
            $this->assertNull(DB::table('task_assignments')->where('id', $legacy)->value('split_percent'));
        }
        $this->assertEqualsWithDelta(40.0, (float) DB::table('task_assignments')->where('id', $recorded)->value('split_percent'), 0.001);

        // Compensation never derives a 0 % value from an unrecorded share.
        $this->assertNull(\Src\CoreProject\Models\TaskAssignment::query()->findOrFail($legacy)->calculateCompensationValue());
        // (The Compensation resource itself cannot render in any environment: no migration creates `tasks_compensation`.)
        // The v1 assignment resource reports unknown hours for an unrecorded share, not 0.
        $t->forceFill(['estimated_hours' => 10, 'actual_hours' => 4])->save();
        $v1 = (new \Src\CoreProject\Resources\TaskAssignmentResource(\Src\CoreProject\Models\TaskAssignment::query()->with('task')->findOrFail($legacy)))->toArray(request());
        $this->assertNull($v1['split_percent']);
        $this->assertNull($v1['estimated_hours']);
        $this->assertNull($v1['actual_hours']);
        $rec = (new \Src\CoreProject\Resources\TaskAssignmentResource(\Src\CoreProject\Models\TaskAssignment::query()->with('task')->findOrFail($recorded)))->toArray(request());
        $this->assertEqualsWithDelta(4.0, (float) $rec['estimated_hours'], 0.001, '40 % of 10 h');
    }

    // ------------------------------------------------------------------ 4. audited reconciliation

    public function test_report_is_aggregate_and_read_only(): void
    {
        $t = $this->task();
        $this->row($t, $this->memberA, null);
        $this->row($t, $this->memberB, 30.0);
        $before = $this->snapshot($t);
        $audits = DB::table('audit_logs')->count();

        $this->artisan('task-assignments:shares', ['action' => 'report'])
            ->expectsTable(['Measure', 'Count'], [
                ['assignments', 2],
                ['assignments with an unrecorded share', 1],
                ['tasks blocked by unrecorded shares', 1],
                ['tasks with recorded shares above 100 %', 0],
                ['(task, user) pairs assigned more than once', 0],
            ])
            ->assertExitCode(0);
        $this->assertSame($before, $this->snapshot($t));
        $this->assertSame($audits, DB::table('audit_logs')->count());
    }

    public function test_set_is_a_dry_run_without_apply_and_refuses_every_unsafe_request(): void
    {
        $t = $this->task();
        $legacy = $this->row($t, $this->memberA, null);
        $recorded = $this->row($t, $this->memberB, 70.0);
        $before = $this->snapshot($t);
        $audits = DB::table('audit_logs')->count();
        $base = ['action' => 'set', '--assignment' => $legacy, '--percent' => '30', '--reason' => 'confirmed with the PM', '--approval' => 'OWN-2026-024 M4', '--approved-by' => $this->ownerA->email, '--yes' => true];

        $this->artisan('task-assignments:shares', $base)->assertExitCode(0); // dry run
        $refused = [
            'no reason' => ['--reason' => ''],
            'non-numeric share' => ['--percent' => 'all'],
            'share above 100' => ['--percent' => '101'],
            'approver without Owner authority' => ['--approved-by' => $this->pm->email],
            'Owner of another company' => ['--approved-by' => $this->ownerB->email],
            'already recorded share' => ['--assignment' => $recorded],
            'total would exceed 100 %' => ['--percent' => '30.01'],
        ];
        foreach ($refused as $label => $override) {
            $this->artisan('task-assignments:shares', array_merge($base, $override, ['--apply' => true]))->assertExitCode(1);
            $this->assertSame($before, $this->snapshot($t), "{$label}: nothing written");
        }
        $this->assertSame($audits, DB::table('audit_logs')->count(), 'refusals and dry runs write no audit row');
    }

    public function test_set_records_one_share_with_a_strict_audit_row_and_unblocks_the_task(): void
    {
        $t = $this->task();
        $legacy = $this->row($t, $this->memberA, null);
        $this->row($t, $this->memberB, 70.0);

        $this->artisan('task-assignments:shares', [
            'action' => 'set', '--assignment' => $legacy, '--percent' => '30', '--reason' => 'confirmed with the PM',
            '--approval' => 'OWN-2026-024 M4', '--approved-by' => $this->ownerA->email, '--apply' => true, '--yes' => true,
        ])->assertExitCode(0);

        $this->assertEqualsWithDelta(30.0, (float) DB::table('task_assignments')->where('id', $legacy)->value('split_percent'), 0.001);
        $audit = DB::table('audit_logs')->where('action', 'task_assignment.share_reconciled')->where('entity_id', $legacy)->first();
        $this->assertNotNull($audit);
        $this->assertSame((string) $this->ownerA->id, (string) $audit->user_id);
        $this->assertSame((string) $this->a->id, (string) $audit->tenant_id);
        $this->assertSame(['split_percent' => null], json_decode((string) $audit->old_data, true));
        $new = json_decode((string) $audit->new_data, true);
        $this->assertSame(30.0, (float) $new['split_percent']);
        $this->assertSame('confirmed with the PM', $new['reason']);
        $this->assertStringContainsString('approved-by:' . $this->ownerA->id, (string) $new['actor']);

        // The task now has no unrecorded share; it is fully allocated (100 %), so a further share is rejected on the 100 % rule.
        $res = $this->api($this->pm, 'POST', "/api/dashboard/tasks/{$t->id}/assignments", ['user_id' => $this->pm->id, 'role' => 'reviewer', 'split_percent' => 1]);
        $this->assertSame(400, $res->getStatusCode(), (string) $res->getContent());
    }

    // ------------------------------------------------------------------ 5. rollback safety

    public function test_split_percent_migration_rollback_refuses_while_shares_are_recorded(): void
    {
        $t = $this->task();
        $this->row($t, $this->memberA, 50.0);
        $migration = require base_path('database/migrations/2026_11_26_100000_add_split_percent_to_task_assignments.php');

        try {
            $migration->down();
            $this->fail('rollback dropped recorded shares');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to drop task_assignments.split_percent', $e->getMessage());
        }
        $this->assertEqualsWithDelta(50.0, (float) DB::table('task_assignments')->where('task_id', $t->id)->value('split_percent'), 0.001);
    }

    // ------------------------------------------------------------------ 6. unrouted legacy writers

    public function test_legacy_unlocked_assignment_writers_are_not_routed(): void
    {
        $legacy = [
            'App\\Http\\Controllers\\TaskAssignmentController@',
            'App\\Http\\Controllers\\TaskController@assign',
            'App\\Http\\Controllers\\Api\\TaskController@assignTeam',
            'Src\\CoreProject\\Controllers\\TaskController@assignUser',
        ];
        foreach (app('router')->getRoutes() as $route) {
            $action = (string) $route->getActionName();
            foreach ($legacy as $prefix) {
                $this->assertStringStartsNotWith($prefix, $action, "legacy assignment writer routed at {$route->uri()} — route it through TaskAssignmentShares first");
            }
        }
        $users = [];
        foreach (['app', 'src', 'routes'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = (string) $file;
                if (str_ends_with($path, '.php') && !str_ends_with($path, 'TaskAssignmentService.php')
                    && preg_match('/\\bTaskAssignmentService\\b/', (string) file_get_contents($path)) === 1) {
                    $users[] = substr($path, strlen(base_path()) + 1);
                }
            }
        }
        $this->assertSame([], $users, 'TaskAssignmentService (unlocked) must stay unused');
    }

    // ------------------------------------------------------------------ helpers

    private function actor(Tenant $tenant, string $role, ?string $legacy): User
    {
        $u = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        if ($legacy !== null) {
            $u->forceFill(['role' => $legacy])->save();
        }
        UserRole::query()->create(['user_id' => (string) $u->id, 'role_id' => (string) Role::query()->where('name', $role)->firstOrFail()->id]);

        return $u->fresh();
    }

    private function task(): Task
    {
        return Task::factory()->create([
            'tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'assignee_id' => null,
            'status' => 'pending', 'name' => 'S08c ' . bin2hex(random_bytes(2)), 'progress_percent' => 0,
        ]);
    }

    /** A row written directly (as historical rows were), with the given share — NULL = unrecorded. */
    private function row(Task $t, User $u, ?float $share): string
    {
        $id = (string) Str::ulid();
        DB::table('task_assignments')->insert([
            'id' => $id, 'task_id' => $t->id, 'user_id' => $u->id, 'tenant_id' => $t->tenant_id, 'role' => 'assignee',
            'split_percent' => $share, 'status' => 'pending', 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function snapshot(Task $t): string
    {
        return json_encode(DB::table('task_assignments')->where('task_id', $t->id)->orderBy('id')->get(['id', 'user_id', 'role', 'split_percent'])) ?: '';
    }

    /** @param array<string, mixed> $d */
    private function api(User $u, string $m, string $uri, array $d = []): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        if (str_contains($uri, '/v1/')) {
            $this->actingAs($u, 'api');
        }

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id])->json($m, $uri, $d);
    }
}
