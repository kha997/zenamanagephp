<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Controllers\Web\ProjectMemberController;
use App\Http\Controllers\Web\TaskAssigneeController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 Design Pilot v0.1 — UAT steps 3 and 5 in the UI, and "Việc của tôi".
 *
 * Step 3: the Owner adds staff to a project from the project page (existing `role.assign` code, the same RBACManager rule as
 * the API). The tenant's first default project role carries no permission. Every addition / removal is audited.
 * Step 5: the project's PM (existing `task.assign` code AND PM of the project, as the API) gives a task to the PM or an active
 * project member; tasks.assigned_to follows, so the task appears in the assignee's "Việc của tôi". Audited before/after.
 * F-A consequence: a creator who is not the project's PM cannot assign work in it. Grants are the canonical production set
 * (`production:rbac`, test database only); nothing is granted here.
 */
#[Group('uat-recovery-11')]
class UatRecovery11PilotMembersAndAssignmentTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm;

    private User $staff;

    private User $outsider;

    private User $ownerB;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->staff = $this->persona($this->a, ['Project Member']);
        $this->outsider = $this->persona($this->a, ['Project Member']);
        $this->ownerB = $this->persona($this->b, ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Nhà phố Q7', ['pm_id' => (string) $this->pm->id]);
    }

    private function web(User $actor, string $method, string $uri, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        session()->forget(['errors', 'status']);

        return $this->actingAs($actor)->from('/app/projects/' . $this->project->id)->call($method, $uri, $body);
    }

    /** The rbac gate refuses a browser request with a redirect and a flash message (JSON callers get 403). */
    private function assertDenied(TestResponse $res): void
    {
        $this->assertContains($res->getStatusCode(), [302, 403], 'refused');
        if ($res->getStatusCode() === 302) {
            $this->assertNotEmpty(session('error'), 'refused by the rbac gate with a message');
        }
    }

    private function errors(): string
    {
        return (string) json_encode(session('errors')?->getBag('default')->toArray(), JSON_UNESCAPED_UNICODE);
    }

    private function isMember(User $user, ?Project $project = null): bool
    {
        return DB::table('project_user_roles')->where('project_id', (string) ($project ?? $this->project)->id)
            ->where('user_id', (string) $user->id)->whereNull('deleted_at')->exists();
    }

    private function audits(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    private function addStaff(User $who): void
    {
        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $who->id]);
        $this->assertTrue($this->isMember($who), 'member added: ' . $this->errors());
    }

    private function makeTask(string $name): string
    {
        $id = (string) Str::ulid();
        DB::table('tasks')->insert([
            'id' => $id, 'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id,
            'name' => $name, 'title' => $name, 'status' => 'pending', 'priority' => 'medium', 'progress_percent' => 0,
            'created_by' => (string) $this->pm->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    // ---------------------------------------------------------------- step 3: members

    public function test_the_owner_adds_staff_from_the_project_page_with_a_permissionless_default_role_and_it_is_audited(): void
    {
        $page = $this->web($this->owner, 'GET', "/app/projects/{$this->project->id}");
        $page->assertOk()->assertSee('Thành viên dự án', false)->assertSee('data-project-member-form', false);

        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->staff->id])->assertRedirect();

        $this->assertTrue($this->isMember($this->staff), $this->errors());
        $roleId = (string) DB::table('project_user_roles')->where('user_id', (string) $this->staff->id)->value('role_id');
        $role = Role::query()->findOrFail($roleId);
        $this->assertSame(Role::SCOPE_PROJECT, $role->scope);
        $this->assertSame((string) $this->a->id, (string) $role->tenant_id);
        $this->assertSame(0, DB::table('role_permissions')->where('role_id', $roleId)->count(), 'the default project role grants nothing');
        $audit = DB::table('audit_logs')->where('action', ProjectMemberController::AUDIT_ADDED)->sole();
        $this->assertSame((string) $this->owner->id, (string) $audit->user_id);
        $this->assertSame((string) $this->a->id, (string) $audit->tenant_id);
        $this->assertSame((string) $this->staff->id, json_decode((string) $audit->new_data, true)['user_id']);

        $this->web($this->owner, 'GET', "/app/projects/{$this->project->id}")->assertSee($this->staff->name);
        // Adding again changes nothing and is not audited twice.
        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->staff->id, 'role_id' => $roleId]);
        $this->assertSame(1, $this->audits(ProjectMemberController::AUDIT_ADDED));
    }

    public function test_only_holders_of_role_assign_can_add_members_and_the_pm_sees_the_list_without_the_form(): void
    {
        $this->addStaff($this->staff);
        $before = DB::table('project_user_roles')->count();

        $this->assertDenied($this->web($this->pm, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->outsider->id]));
        $this->assertDenied($this->web($this->staff, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->outsider->id]));
        $this->assertSame($before, DB::table('project_user_roles')->count());

        $this->web($this->pm, 'GET', "/app/projects/{$this->project->id}")->assertOk()->assertSee($this->staff->name)->assertDontSee('data-project-member-form', false);
    }

    public function test_members_never_cross_tenants(): void
    {
        $foreign = $this->persona($this->b, ['Project Member']);
        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $foreign->id]);
        $this->assertFalse($this->isMember($foreign), 'a user of another tenant is never added');

        $res = $this->web($this->ownerB, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->staff->id]);
        $this->assertContains($res->getStatusCode(), [403, 404], 'Owner B cannot touch a project of A');
        $this->assertFalse($this->isMember($this->staff));
        $this->assertSame(0, $this->audits(ProjectMemberController::AUDIT_ADDED));
    }

    public function test_a_revoked_role_assign_adds_nothing(): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', 'role.assign')->value('id'),
            'permission_code' => 'role.assign', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 11 revoked-permission case', 'revoked_at' => now(),
        ]);
        Cache::flush();

        $this->assertDenied($this->web($this->owner->fresh(), 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->staff->id]));
        $this->assertFalse($this->isMember($this->staff));
    }

    public function test_the_owner_removes_a_member_and_it_is_audited(): void
    {
        $this->addStaff($this->staff);
        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members/{$this->staff->id}/remove")->assertRedirect();
        $this->assertFalse($this->isMember($this->staff));
        $this->assertSame(1, $this->audits(ProjectMemberController::AUDIT_REMOVED));
    }

    // ---------------------------------------------------------------- step 5: assignment and "Việc của tôi"

    public function test_the_pm_assigns_a_task_to_a_member_and_it_shows_in_their_my_work(): void
    {
        $this->addStaff($this->staff);
        $task = $this->makeTask('Vẽ mặt bằng tầng 1');

        $this->web($this->pm, 'GET', "/app/tasks/{$task}")->assertOk()->assertSee('data-task-assign-form', false)->assertSee($this->staff->name);
        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id])->assertRedirect();

        $this->assertSame((string) $this->staff->id, (string) DB::table('tasks')->where('id', $task)->value('assigned_to'), $this->errors());
        $row = DB::table('task_assignments')->where('task_id', $task)->sole();
        $this->assertSame((string) $this->staff->id, (string) $row->user_id);
        $this->assertEqualsWithDelta(100.0, (float) $row->split_percent, 0.001);
        $this->assertSame((string) $this->pm->id, (string) $row->assigned_by);
        $audit = DB::table('audit_logs')->where('action', TaskAssigneeController::AUDIT_ACTION)->sole();
        $this->assertSame((string) $this->pm->id, (string) $audit->user_id);
        $this->assertSame(['assigned_to' => null, 'replaced_assignment' => null], json_decode((string) $audit->old_data, true));

        $this->web($this->staff, 'GET', '/app/my-work')->assertOk()->assertSee('Vẽ mặt bằng tầng 1');
        $this->web($this->outsider, 'GET', '/app/my-work')->assertOk()->assertDontSee('Vẽ mặt bằng tầng 1');
    }

    public function test_reassigning_replaces_the_assignee_and_audits_before_and_after(): void
    {
        $this->addStaff($this->staff);
        $this->addStaff($this->outsider);
        $task = $this->makeTask('Bản vẽ mặt đứng');
        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id]);
        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->outsider->id]);

        $this->assertSame((string) $this->outsider->id, (string) DB::table('tasks')->where('id', $task)->value('assigned_to'));
        $rows = DB::table('task_assignments')->where('task_id', $task)->get();
        $this->assertCount(1, $rows);
        $this->assertSame((string) $this->outsider->id, (string) $rows[0]->user_id);
        $last = DB::table('audit_logs')->where('action', TaskAssigneeController::AUDIT_ACTION)->orderByDesc('id')->first();
        $this->assertSame((string) $this->staff->id, json_decode((string) $last->old_data, true)['assigned_to']);
        $this->assertSame((string) $this->staff->id, json_decode((string) $last->old_data, true)['replaced_assignment']['user_id']);
        $this->assertSame(2, $this->audits(TaskAssigneeController::AUDIT_ACTION));
    }

    public function test_work_is_given_only_to_the_pm_or_project_members_and_only_by_the_project_pm(): void
    {
        $task = $this->makeTask('Dự toán');
        $foreign = $this->persona($this->b, ['Project Member']);
        $otherPm = $this->persona($this->a, ['Project Manager']);

        // not a member of the project / another tenant / case-changed id
        foreach ([(string) $this->outsider->id, (string) $foreign->id, strtolower((string) $this->pm->id) === (string) $this->pm->id ? strtoupper((string) $this->pm->id) : strtolower((string) $this->pm->id)] as $id) {
            $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => $id]);
        }
        // a PM of another project (holds task.assign), the Owner (no task.assign), staff, Owner B
        $this->web($otherPm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->pm->id]);
        $this->assertDenied($this->web($this->owner, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->pm->id]));
        $this->assertDenied($this->web($this->staff, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id]));
        $resB = $this->web($this->ownerB, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->ownerB->id]);
        $this->assertContains($resB->getStatusCode(), [302, 403, 404], 'Owner B (no task.assign) is refused');

        $this->assertNull(DB::table('tasks')->where('id', $task)->value('assigned_to'));
        $this->assertSame(0, DB::table('task_assignments')->where('task_id', $task)->count());
        $this->assertSame(0, $this->audits(TaskAssigneeController::AUDIT_ACTION));

        // the PM may take the task themself (they are the project's PM, an eligible assignee under O-17)
        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->pm->id]);
        $this->assertSame((string) $this->pm->id, (string) DB::table('tasks')->where('id', $task)->value('assigned_to'));
    }

    public function test_F_A_a_project_creator_who_is_not_its_pm_cannot_assign_work_in_it(): void
    {
        // The Owner-approved F-A rule: a PM creating a project cannot name themself PM; they name a colleague. They are then
        // neither PM nor member of that project, so they cannot assign its work until someone appoints or adds them.
        $creator = $this->persona($this->a, ['Project Manager']);
        $this->addStaff($this->staff);
        $task = $this->makeTask('Hồ sơ xin phép');
        // OWN-2026-024 S0.27: a task the user may not see is answered 404 first. A secondary assignment lets the creator see
        // this one while still being neither PM nor member, so the PM rule itself is what refuses here.
        \App\Models\TaskAssignment::factory()->create(['task_id' => $task, 'tenant_id' => (string) $this->a->id, 'user_id' => (string) $creator->id, 'role' => 'assignee', 'split_percent' => 10]);
        $this->web($creator, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id]);
        $this->assertNull(DB::table('tasks')->where('id', $task)->value('assigned_to'));
        $this->assertStringContainsString('Chỉ PM của dự án', $this->errors());
    }

    // ---------------------------------------------------------------- review fixes (H-1, M-1, L-2)

    private function insertAssignment(string $task, User $user, string $role, ?float $share): void
    {
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'task_id' => $task, 'tenant_id' => (string) $this->a->id, 'user_id' => (string) $user->id,
            'assignment_type' => 'user', 'role' => $role, 'split_percent' => $share, 'status' => 'assigned',
            'assigned_hours' => 0, 'actual_hours' => 3.5, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function total(string $task): float
    {
        return round((float) DB::table('task_assignments')->where('task_id', $task)->sum('split_percent'), 2);
    }

    public function test_H1_reassigning_hands_over_the_share_and_keeps_reviewer_rows_so_the_total_stays_100(): void
    {
        $this->addStaff($this->staff);
        $this->addStaff($this->outsider);
        $task = $this->makeTask('Thuyết minh');
        $this->insertAssignment($task, $this->staff, 'assignee', 70.0);
        $this->insertAssignment($task, $this->pm, 'reviewer', 30.0);
        DB::table('tasks')->where('id', $task)->update(['assigned_to' => (string) $this->staff->id]);

        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->outsider->id]);

        $this->assertSame((string) $this->outsider->id, (string) DB::table('tasks')->where('id', $task)->value('assigned_to'), $this->errors());
        $this->assertEqualsWithDelta(100.0, $this->total($task), 0.001, 'the total stays 100 %');
        $this->assertEqualsWithDelta(70.0, (float) DB::table('task_assignments')->where('task_id', $task)->where('user_id', (string) $this->outsider->id)->value('split_percent'), 0.001);
        $this->assertTrue(DB::table('task_assignments')->where('task_id', $task)->where('role', 'reviewer')->exists(), 'the reviewer row is kept');
        $old = json_decode((string) DB::table('audit_logs')->where('action', TaskAssigneeController::AUDIT_ACTION)->value('old_data'), true);
        $this->assertSame((string) $this->staff->id, $old['replaced_assignment']['user_id']);
        $this->assertEquals(3.5, $old['replaced_assignment']['actual_hours'], 'the replaced row\'s recorded hours are kept in the audit');
    }

    public function test_H1_a_new_assignee_gets_only_the_share_still_free_on_the_task(): void
    {
        $this->addStaff($this->staff);
        $task = $this->makeTask('Phối cảnh');
        $this->insertAssignment($task, $this->pm, 'reviewer', 30.0);

        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id]);

        $this->assertEqualsWithDelta(70.0, (float) DB::table('task_assignments')->where('task_id', $task)->where('user_id', (string) $this->staff->id)->value('split_percent'), 0.001, $this->errors());
        $this->assertEqualsWithDelta(100.0, $this->total($task), 0.001);
    }

    public function test_H1_legacy_unrecorded_shares_co_assignees_and_a_full_task_are_refused_and_nothing_changes(): void
    {
        $this->addStaff($this->staff);
        $this->addStaff($this->outsider);
        $cases = [
            'legacy NULL share' => fn (string $t) => $this->insertAssignment($t, $this->staff, 'assignee', null),
            'two co-assignees' => function (string $t): void {
                $this->insertAssignment($t, $this->staff, 'assignee', 50.0);
                $this->insertAssignment($t, $this->pm, 'assignee', 50.0);
            },
            'no share left' => fn (string $t) => $this->insertAssignment($t, $this->pm, 'reviewer', 100.0),
        ];
        foreach ($cases as $label => $setup) {
            $task = $this->makeTask("H1 {$label}");
            $setup($task);
            $before = (string) json_encode(DB::table('task_assignments')->where('task_id', $task)->orderBy('id')->get());

            $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->outsider->id]);

            $this->assertSame($before, (string) json_encode(DB::table('task_assignments')->where('task_id', $task)->orderBy('id')->get()), "{$label}: assignments unchanged");
            $this->assertNull(DB::table('tasks')->where('id', $task)->value('assigned_to'), "{$label}: assigned_to unchanged");
            $this->assertNotSame('[]', $this->errors(), "{$label}: the PM is told why");
        }
        $this->assertSame(0, $this->audits(TaskAssigneeController::AUDIT_ACTION));
    }

    public function test_M1_a_role_of_another_tenant_holding_the_default_name_never_breaks_adding_members(): void
    {
        Role::query()->create(['name' => ProjectMemberController::DEFAULT_ROLE_LABEL . ' · ' . substr((string) $this->a->id, -6),
            'scope' => Role::SCOPE_PROJECT, 'allow_override' => false, 'tenant_id' => (string) $this->b->id, 'is_active' => true]);

        $res = $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->staff->id]);

        $this->assertNotSame(500, $res->getStatusCode());
        $this->assertTrue($this->isMember($this->staff), $this->errors());
        $roleId = (string) DB::table('project_user_roles')->where('user_id', (string) $this->staff->id)->value('role_id');
        $this->assertSame((string) $this->a->id, (string) Role::query()->whereKey($roleId)->value('tenant_id'), 'never the other tenant\'s role');
    }

    public function test_L2_an_inactive_user_is_never_added(): void
    {
        $inactive = $this->persona($this->a, ['Project Member'], null, ['is_active' => false]);
        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $inactive->id]);
        $this->assertFalse($this->isMember($inactive));
    }

    public function test_L2_without_role_create_the_default_role_is_not_created(): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', 'role.create')->value('id'),
            'permission_code' => 'role.create', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 11 revoked role.create', 'revoked_at' => now(),
        ]);
        Cache::flush();
        $rolesBefore = Role::query()->count();

        $this->web($this->owner->fresh(), 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->staff->id]);

        $this->assertFalse($this->isMember($this->staff));
        $this->assertSame($rolesBefore, Role::query()->count(), 'no role is created without role.create');
        $this->assertStringContainsString('role_id', $this->errors());
    }
}
