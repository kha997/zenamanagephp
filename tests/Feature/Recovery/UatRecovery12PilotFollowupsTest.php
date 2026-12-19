<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Controllers\Web\ProjectBulkController;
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
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 Design Pilot v0.1 follow-ups (owner: "làm tiếp các việc còn mở").
 *  - R-L1: re-aligning tasks.assigned_to with an existing assignment row is audited.
 *  - R-L2: the review mutations that survived are now caught (a reviewer cannot be made assignee; a refused member removal is
 *    reported as a failure). The third (an extra assertFits that could never fail) was removed from the code instead.
 *  - F-1: the unrouted ProjectBulkController::bulkAssign, which wrote pm_id without any PM rule, is gone.
 *  - F-4: a bulk project edit needs the same canonical, revocable project.update as the single project edit.
 *  - UX (report 115 §4): the create form no longer offers the creator as PM; the default project role shows by its label.
 * Grants are the canonical production set (`production:rbac`, test database only); nothing is granted here.
 */
#[Group('uat-recovery-12')]
class UatRecovery12PilotFollowupsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm;

    private User $staff;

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
        $this->project = $this->makeProject($this->a, 'Biệt thự Thảo Điền', ['pm_id' => (string) $this->pm->id]);
    }

    private function web(User $actor, string $method, string $uri, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        session()->forget(['errors', 'status']);

        return $this->actingAs($actor)->from('/app/projects/' . $this->project->id)->call($method, $uri, $body);
    }

    private function errors(): string
    {
        return (string) json_encode(session('errors')?->getBag('default')->toArray(), JSON_UNESCAPED_UNICODE);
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

    private function insertAssignment(string $task, User $user, string $role, float $share): void
    {
        DB::table('task_assignments')->insert([
            'id' => (string) Str::ulid(), 'task_id' => $task, 'tenant_id' => (string) $this->a->id, 'user_id' => (string) $user->id,
            'assignment_type' => 'user', 'role' => $role, 'split_percent' => $share, 'status' => 'assigned',
            'assigned_hours' => 0, 'actual_hours' => 0, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function addStaff(User $who): void
    {
        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members", ['user_id' => (string) $who->id]);
        $this->assertTrue(DB::table('project_user_roles')->where('user_id', (string) $who->id)->whereNull('deleted_at')->exists(), $this->errors());
    }

    public function test_RL1_realigning_assigned_to_with_the_existing_assignment_is_audited(): void
    {
        $this->addStaff($this->staff);
        $task = $this->makeTask('Hồ sơ thiết kế cơ sở');
        $this->insertAssignment($task, $this->staff, 'assignee', 100.0); // assigned_to left empty: out of step

        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id]);

        $this->assertSame((string) $this->staff->id, (string) DB::table('tasks')->where('id', $task)->value('assigned_to'), $this->errors());
        $audit = DB::table('audit_logs')->where('action', TaskAssigneeController::AUDIT_ACTION)->sole();
        $this->assertSame((string) $this->pm->id, (string) $audit->user_id);
        $this->assertNull(json_decode((string) $audit->old_data, true)['assigned_to']);
        $this->assertSame((string) $this->staff->id, json_decode((string) $audit->new_data, true)['assigned_to']);
        $this->assertSame(1, DB::table('task_assignments')->where('task_id', $task)->count(), 'the assignment row is untouched');

        // Resubmitting the same, already aligned assignee changes nothing and writes no further audit row.
        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', TaskAssigneeController::AUDIT_ACTION)->count());
    }

    public function test_RL2_a_reviewer_of_the_task_cannot_be_made_its_assignee(): void
    {
        $this->addStaff($this->staff);
        $task = $this->makeTask('Thẩm tra bản vẽ');
        $this->insertAssignment($task, $this->staff, 'reviewer', 20.0);
        $before = (string) json_encode(DB::table('task_assignments')->where('task_id', $task)->get());

        $this->web($this->pm, 'POST', "/app/tasks/{$task}/assignee", ['assignee_id' => (string) $this->staff->id]);

        $this->assertSame($before, (string) json_encode(DB::table('task_assignments')->where('task_id', $task)->get()));
        $this->assertNull(DB::table('tasks')->where('id', $task)->value('assigned_to'));
        $this->assertStringContainsString('người duyệt hoặc theo dõi', $this->errors());
        $this->assertSame(0, DB::table('audit_logs')->where('action', TaskAssigneeController::AUDIT_ACTION)->count());
    }

    public function test_RL2_a_refused_member_removal_is_reported_as_a_failure_not_a_success(): void
    {
        // A membership row whose role belongs to another tenant: RBACManager::revokeRole refuses it (tenant check).
        $foreignRole = Role::query()->create(['name' => 'Foreign project role ' . Str::random(6), 'scope' => Role::SCOPE_PROJECT,
            'allow_override' => false, 'tenant_id' => (string) $this->b->id, 'is_active' => true]);
        DB::table('project_user_roles')->insert(['id' => (string) Str::ulid(), 'user_id' => (string) $this->staff->id,
            'role_id' => (string) $foreignRole->id, 'project_id' => (string) $this->project->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->web($this->owner, 'POST', "/app/projects/{$this->project->id}/members/{$this->staff->id}/remove");

        $this->assertNull(session('status'), 'no success message');
        $this->assertStringContainsString('Không gỡ được', $this->errors());
        $this->assertSame(0, DB::table('audit_logs')->where('action', ProjectMemberController::AUDIT_REMOVED)->count());
    }

    public function test_F1_no_code_path_writes_a_pm_through_the_old_bulk_assign(): void
    {
        $this->assertFalse(method_exists(ProjectBulkController::class, 'bulkAssign'), 'bulkAssign is removed');
        $routed = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains((string) $r->getActionName(), 'ProjectBulkController'));
        $this->assertCount(0, $routed, 'ProjectBulkController is not routed');
    }

    private function bulkUpdate(User $actor, array $data): TestResponse
    {
        return $this->callAs($actor, 'POST', '/api/auth/bulk/projects/update', ['updates' => [['id' => (string) $this->project->id, 'data' => $data]]]);
    }

    public function test_F4_a_bulk_project_edit_needs_project_update_too(): void
    {
        $ok = $this->bulkUpdate($this->owner, ['name' => 'Đổi tên hợp lệ']);
        $this->assertSame('Đổi tên hợp lệ', (string) DB::table('projects')->where('id', $this->project->id)->value('name'), $ok->getContent());

        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', 'project.update')->value('id'),
            'permission_code' => 'project.update', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 12 F-4', 'revoked_at' => now(),
        ]);
        Cache::flush();

        $this->bulkUpdate($this->owner->fresh(), ['name' => 'Không được đổi']);
        $this->assertSame('Đổi tên hợp lệ', (string) DB::table('projects')->where('id', $this->project->id)->value('name'), 'auth.bulk.manage alone edits nothing');
    }

    public function test_UX_the_create_form_does_not_offer_the_creator_as_pm(): void
    {
        $page = $this->web($this->pm, 'GET', '/app/projects/create')->assertOk();
        $html = (string) $page->getContent();
        preg_match('#<select id="pm_id".*?</select>#s', $html, $m);
        $this->assertNotEmpty($m, 'the PM select is on the page');
        $this->assertStringNotContainsString('value="' . $this->pm->id . '"', $m[0], 'the creator is not offered as PM');
        $this->assertStringContainsString('value="' . $this->staff->id . '"', $m[0], 'colleagues still are');
    }

    public function test_UX_the_default_project_role_shows_by_its_label_without_the_tenant_suffix(): void
    {
        $this->addStaff($this->staff);
        $page = (string) $this->web($this->owner, 'GET', "/app/projects/{$this->project->id}")->assertOk()->getContent();
        $name = (string) Role::query()->where('tenant_id', (string) $this->a->id)->where('description', 'pilot-default-project-member')->value('name');
        $this->assertStringContainsString(' · ', $name, 'the stored name keeps its unique suffix');
        $this->assertStringNotContainsString(e($name), $page, 'the suffix is not shown');
        $this->assertStringContainsString(ProjectMemberController::DEFAULT_ROLE_LABEL, $page);
    }
}
