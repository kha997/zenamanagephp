<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * OWN-2026-024 backlog S0.7 (S0.5 review D-2).
 *
 * POST api/v1/tasks accepts `assignments.*.role` as optional (StoreTaskRequest: nullable, in assignee/reviewer/watcher).
 * Before the fix Src\CoreProject\Services\TaskService::createTaskAssignments wrote `role => null` when the request left it out.
 * The column is NOT NULL with default 'assignee' (both task_assignments migrations, and TaskAssignment::$attributes), and an
 * explicit null overrides that default, so the insert failed and the whole creation rolled back. The fix stores 'assignee',
 * the same default as the column and every other writer. An explicit role is kept as sent.
 */
#[Group('uat-recovery-17')]
class UatRecovery17iS07AssignmentRoleDefaultTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Project $project;

    private User $pm;

    private User $memberA;

    private User $memberB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->pm = $this->actor('Project Manager', 'project_manager');
        $this->memberA = $this->actor('Project Member', 'team_member');
        $this->memberB = $this->actor('Project Member', 'team_member');
        $this->project = Project::factory()->create(['tenant_id' => $this->tenant->id, 'pm_id' => $this->pm->id]);
        $participant = $this->participantRole();
        foreach ([$this->memberA, $this->memberB] as $u) {
            DB::table('project_user_roles')->insert([
                'id' => (string) Str::ulid(), 'project_id' => $this->project->id, 'user_id' => $u->id, 'role_id' => $participant,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_an_assignment_without_role_is_stored_as_assignee(): void
    {
        $res = $this->createTask('no role', [['user_id' => (string) $this->memberA->id, 'split_percent' => 100]]);

        $this->assertSame(201, $res->getStatusCode(), (string) $res->getContent());
        $taskId = (string) DB::table('tasks')->where('name', 'S07 no role')->value('id');
        $rows = DB::table('task_assignments')->where('task_id', $taskId)->get(['user_id', 'role', 'tenant_id']);
        $this->assertCount(1, $rows);
        $this->assertSame((string) $this->memberA->id, (string) $rows[0]->user_id);
        $this->assertSame('assignee', $rows[0]->role);
        $this->assertSame((string) $this->tenant->id, (string) $rows[0]->tenant_id);
    }

    public function test_an_explicit_null_role_is_stored_as_assignee(): void
    {
        $res = $this->createTask('null role', [['user_id' => (string) $this->memberA->id, 'role' => null, 'split_percent' => 100]]);

        $this->assertSame(201, $res->getStatusCode(), (string) $res->getContent());
        $taskId = (string) DB::table('tasks')->where('name', 'S07 null role')->value('id');
        $this->assertSame(['assignee'], DB::table('task_assignments')->where('task_id', $taskId)->pluck('role')->all());
    }

    public function test_an_explicit_role_is_kept(): void
    {
        $res = $this->createTask('mixed', [
            ['user_id' => (string) $this->memberA->id, 'split_percent' => 60],
            ['user_id' => (string) $this->memberB->id, 'role' => 'reviewer', 'split_percent' => 40],
        ]);

        $this->assertSame(201, $res->getStatusCode(), (string) $res->getContent());
        $taskId = (string) DB::table('tasks')->where('name', 'S07 mixed')->value('id');
        $roles = DB::table('task_assignments')->where('task_id', $taskId)->pluck('role', 'user_id')->mapWithKeys(
            fn ($role, $userId) => [(string) $userId => $role]
        )->all();
        $this->assertSame([(string) $this->memberA->id => 'assignee', (string) $this->memberB->id => 'reviewer'], $roles);
    }

    public function test_an_unknown_role_is_still_refused_and_nothing_is_persisted(): void
    {
        $tasks = DB::table('tasks')->count();
        $rows = DB::table('task_assignments')->count();

        $res = $this->createTask('bad role', [['user_id' => (string) $this->memberA->id, 'role' => 'owner', 'split_percent' => 100]]);

        $this->assertSame(422, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame($tasks, DB::table('tasks')->count());
        $this->assertSame($rows, DB::table('task_assignments')->count());
    }

    /** @param list<array<string, mixed>> $assignments */
    private function createTask(string $label, array $assignments): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->pm);
        $this->actingAs($this->pm, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $this->pm->tenant_id])->json('POST', '/api/v1/tasks', [
            'project_id' => (string) $this->project->id, 'name' => "S07 {$label}",
            'start_date' => '2026-12-01', 'end_date' => '2026-12-05', 'assignments' => $assignments,
        ]);
    }

    private function actor(string $seededRole, string $legacy): User
    {
        $u = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $u->forceFill(['role' => $legacy])->save();
        DB::table('user_roles')->insert([
            'user_id' => $u->id, 'role_id' => DB::table('roles')->where('name', $seededRole)->value('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $u;
    }

    /** A project-scope participant role with no permissions (participation only), as in UatRecovery08. */
    private function participantRole(): string
    {
        $id = (string) Str::ulid();
        $row = ['id' => $id, 'name' => 'S07 Participant', 'scope' => 'project', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()];
        if (Schema::hasColumn('roles', 'tenant_id')) {
            $row['tenant_id'] = (string) $this->tenant->id;
        }
        DB::table('roles')->insert($row);

        return $id;
    }
}
