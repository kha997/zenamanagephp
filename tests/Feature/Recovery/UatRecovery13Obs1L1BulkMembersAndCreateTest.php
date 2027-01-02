<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProjectMembership;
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
 * OWN-2026-024 OBS-1 and L-1 (owner: "sửa OBS-1 và L-1 ngay").
 *
 * OBS-1: api/auth/bulk/assign-users-to-projects stored nothing while answering success and writing an audit row. Each row now
 * really adds the user through ProjectMembership::add — the project members page rule (role.assign, same tenant, exact
 * stored ids, project-scope role of the tenant, permission-less default role, audited). A row is a success only when the
 * membership is stored; refusals write nothing and are reported.
 * L-1 (mirrors F-4): api/auth/bulk/projects/create also needs the canonical, revocable project.create.
 * Grants are the canonical production set (`production:rbac`, test database only); nothing is granted here.
 */
#[Group('uat-recovery-13')]
class UatRecovery13Obs1L1BulkMembersAndCreateTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm;

    private User $staff;

    private User $ownerB;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->staff = $this->persona($this->a, ['Project Member']);
        $this->ownerB = $this->persona($this->b, ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Nhà xưởng Bình Dương', ['pm_id' => (string) $this->pm->id]);
    }

    private function revoke(string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', $code)->value('id'),
            'permission_code' => $code, 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 13 revoked-permission case', 'revoked_at' => now(),
        ]);
        Cache::flush();
    }

    /** @param list<array<string, string>> $rows */
    private function assign(User $actor, array $rows): TestResponse
    {
        return $this->callAs($actor, 'POST', '/api/auth/bulk/assign-users-to-projects', ['assignments' => $rows]);
    }

    private function isMember(User $user, ?Project $project = null): bool
    {
        return ProjectMembership::isMember((string) $user->id, $project ?? $this->project);
    }

    private function audits(): int
    {
        return DB::table('audit_logs')->where('action', ProjectMembership::AUDIT_ADDED)->count();
    }

    // ------------------------------------------------------------------ OBS-1

    public function test_OBS1_a_bulk_assignment_really_stores_the_membership_with_a_permissionless_role_and_is_audited(): void
    {
        $res = $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id]]);

        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame('success', $res->json('status'));
        $this->assertSame(1, $res->json('data.success'));
        $this->assertTrue($this->isMember($this->staff), 'the membership is stored');
        $roleId = (string) DB::table('project_user_roles')->where('user_id', (string) $this->staff->id)->value('role_id');
        $this->assertSame(0, DB::table('role_permissions')->where('role_id', $roleId)->count(), 'the default role grants nothing');
        $audit = DB::table('audit_logs')->where('action', ProjectMembership::AUDIT_ADDED)->sole();
        $this->assertSame((string) $this->owner->id, (string) $audit->user_id);
        $this->assertSame((string) $this->a->id, (string) $audit->tenant_id);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'bulk_user_project_assignment')->count(), 'the old false audit is gone');

        // The staff member is now an O-17 participant: the PM can give them work.
        $this->assertTrue(\App\Support\TaskCreationAuthority::eligibleAssignee($this->project, (string) $this->staff->id));
    }

    public function test_OBS1_nothing_is_reported_as_done_unless_stored(): void
    {
        $foreign = $this->persona($this->b, ['Project Member']);
        $projectB = $this->makeProject($this->b, 'Dự án B', []);
        $variant = strtolower((string) $this->staff->id) !== (string) $this->staff->id ? strtolower((string) $this->staff->id) : strtoupper((string) $this->staff->id);
        $inactive = $this->persona($this->a, ['Project Member'], null, ['is_active' => false]);

        $res = $this->assign($this->owner, [
            ['user_id' => (string) $foreign->id, 'project_id' => (string) $this->project->id],      // user of another tenant
            ['user_id' => (string) $this->staff->id, 'project_id' => (string) $projectB->id],       // project of another tenant
            ['user_id' => $variant, 'project_id' => (string) $this->project->id],                   // case-changed id
            ['user_id' => (string) $inactive->id, 'project_id' => (string) $this->project->id],     // inactive user
            ['user_id' => (string) Str::ulid(), 'project_id' => (string) $this->project->id],       // unknown user
        ]);

        $this->assertSame(422, $res->getStatusCode(), $res->getContent());
        $this->assertSame('error', $res->json('status'));
        // 4xx bodies are wrapped by the API error envelope: the per-row result sits under error.details.data.
        $this->assertSame(0, $res->json('error.details.data.success'));
        $this->assertSame(5, $res->json('error.details.data.failed'));
        $this->assertSame(0, DB::table('project_user_roles')->count(), 'nothing is stored');
        $this->assertSame(0, $this->audits(), 'nothing is audited');
    }

    public function test_OBS1_a_partial_request_reports_exactly_what_was_stored(): void
    {
        $foreign = $this->persona($this->b, ['Project Member']);
        $res = $this->assign($this->owner, [
            ['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id],
            ['user_id' => (string) $foreign->id, 'project_id' => (string) $this->project->id],
        ]);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('partial', $res->json('status'));
        $this->assertSame(1, $res->json('data.success'));
        $this->assertSame(1, $res->json('data.failed'));
        $this->assertTrue($this->isMember($this->staff));
        $this->assertFalse($this->isMember($foreign));
        $this->assertSame(1, $this->audits());
    }

    public function test_OBS1_owner_b_cannot_add_anyone_to_a_project_of_a(): void
    {
        $res = $this->assign($this->ownerB, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id]]);
        $this->assertNotSame('success', $res->json('status'));
        $this->assertFalse($this->isMember($this->staff));
        $this->assertSame(0, $this->audits());
    }

    public function test_OBS1_a_revoked_role_assign_or_role_create_adds_nothing(): void
    {
        $this->revoke('role.assign');
        $res = $this->assign($this->owner->fresh(), [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id]]);
        $this->assertNotSame('success', $res->json('status'), (string) $res->getContent());
        $this->assertFalse($this->isMember($this->staff), 'role.assign revoked');

        DB::table('role_permission_revocations')->delete();
        $this->revoke('role.create');
        $rolesBefore = Role::query()->count();
        $this->assign($this->owner->fresh(), [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id]]);
        $this->assertFalse($this->isMember($this->staff), 'no role named and role.create revoked');
        $this->assertSame($rolesBefore, Role::query()->count(), 'no default role created');
    }

    public function test_OBS1_an_explicit_role_must_be_a_project_role_of_the_tenant(): void
    {
        $roleB = Role::query()->create(['name' => 'B project role ' . Str::random(5), 'scope' => Role::SCOPE_PROJECT,
            'allow_override' => false, 'tenant_id' => (string) $this->b->id, 'is_active' => true]);
        $res = $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id, 'role_id' => (string) $roleB->id]]);
        $this->assertNotSame('success', $res->json('status'));
        $this->assertFalse($this->isMember($this->staff), 'another tenant\'s role is refused');

        $superAdmin = (string) Role::query()->where('name', 'super_admin')->value('id');
        $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id, 'role_id' => $superAdmin]]);
        $this->assertFalse($this->isMember($this->staff), 'a privileged / system role is refused');
        $this->assertSame(0, $this->audits());
    }

    public function test_the_members_page_still_uses_the_same_rule(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->actingAs($this->owner)->from('/app/projects/' . $this->project->id)
            ->post("/app/projects/{$this->project->id}/members", ['user_id' => (string) $this->staff->id])->assertRedirect();
        $this->assertTrue($this->isMember($this->staff));
        $this->assertSame('web.project.members', json_decode((string) DB::table('audit_logs')->where('action', ProjectMembership::AUDIT_ADDED)->value('meta'), true)['source']);
    }

    // ------------------------------------------------------------------ L-1

    private function bulkCreate(User $actor, string $name): TestResponse
    {
        return $this->callAs($actor, 'POST', '/api/auth/bulk/projects/create', ['projects' => [['name' => $name, 'description' => 'UAT 13', 'start_date' => '2026-12-01', 'end_date' => '2027-03-01']]]);
    }

    public function test_L1_a_bulk_project_create_needs_project_create_and_a_revocation_takes_effect(): void
    {
        $ok = $this->bulkCreate($this->owner, 'Tạo hàng loạt hợp lệ');
        $this->assertTrue(DB::table('projects')->where('name', 'Tạo hàng loạt hợp lệ')->exists(), (string) $ok->getContent());

        $this->revoke('project.create');
        $this->bulkCreate($this->owner->fresh(), 'Không được tạo');
        $this->assertFalse(DB::table('projects')->where('name', 'Không được tạo')->exists(), 'auth.bulk.manage alone creates nothing');
    }

    public function test_L1_and_OBS1_change_nobodys_access_in_the_production_grant_set(): void
    {
        $holders = fn (string $code) => DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->where('permissions.code', $code)->pluck('roles.name')->sort()->values()->all();

        $bulk = $holders('auth.bulk.manage');
        $this->assertSame(['super_admin'], $bulk, 'only the Owner role opens the bulk routes');
        foreach (['project.create', 'role.assign', 'role.create'] as $code) {
            $this->assertSame([], array_values(array_diff($bulk, $holders($code))), "every bulk holder already holds {$code}");
        }
    }

    // ------------------------------------------------------------------ review fixes (F-2 .. F-8)

    /** The per-row result: under `data` on 200, under `error.details.data` when the API envelope wraps a 422. */
    private function rows(TestResponse $res): array
    {
        return (array) ($res->json('data') ?? $res->json('error.details.data'));
    }

    private function caseVariant(string $id): string
    {
        return strtolower($id) !== $id ? strtolower($id) : strtoupper($id);
    }

    public function test_F2_a_bulk_create_or_update_that_writes_nothing_is_never_reported_as_success(): void
    {
        $this->revoke('project.create');
        $create = $this->bulkCreate($this->owner->fresh(), 'Không được tạo');
        $this->assertSame(200, $create->getStatusCode(), 'the established per-row contract is kept: ' . $create->getContent());
        $this->assertSame('error', $create->json('status'), 'but the status no longer claims success');
        $this->assertSame(0, $create->json('data.success'));

        DB::table('role_permission_revocations')->delete();
        $this->revoke('project.update');
        $update = $this->callAs($this->owner->fresh(), 'POST', '/api/auth/bulk/projects/update', ['updates' => [['id' => (string) $this->project->id, 'data' => ['name' => 'X']]]]);
        $this->assertSame(200, $update->getStatusCode(), (string) $update->getContent());
        $this->assertSame('error', $update->json('status'));
        $this->assertSame(0, $update->json('data.success'));
    }

    public function test_F3_a_free_text_role_without_role_id_is_refused_and_the_applied_role_is_echoed(): void
    {
        $res = $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id, 'role' => 'project_manager']]);
        $this->assertSame('error', $res->json('status'));
        $this->assertFalse($this->isMember($this->staff), 'not silently given another role');

        $ok = $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id]]);
        $roleId = (string) DB::table('project_user_roles')->where('user_id', (string) $this->staff->id)->value('role_id');
        $this->assertSame($roleId, $ok->json('data.assignments.0.role_id'), 'the response says which role was applied');
    }

    public function test_F4_a_further_role_for_an_existing_member_is_audited(): void
    {
        $r2 = Role::query()->create(['name' => 'A reviewer role ' . Str::random(5), 'scope' => Role::SCOPE_PROJECT,
            'allow_override' => false, 'tenant_id' => (string) $this->a->id, 'is_active' => true]);
        $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id]]);
        $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id, 'role_id' => (string) $r2->id]]);

        $this->assertSame(2, DB::table('project_user_roles')->where('user_id', (string) $this->staff->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', ProjectMembership::AUDIT_ADDED)->count());
        $roleAudit = DB::table('audit_logs')->where('action', ProjectMembership::AUDIT_ROLE_ADDED)->sole();
        $this->assertSame((string) $r2->id, json_decode((string) $roleAudit->new_data, true)['role_id']);
    }

    public function test_F5_a_refused_row_creates_no_default_role(): void
    {
        $roles = Role::query()->count();
        $this->assign($this->owner, [['user_id' => (string) Str::ulid(), 'project_id' => (string) $this->project->id]]);
        $this->assertSame($roles, Role::query()->count(), 'the unknown user is refused before any role is created');
    }

    public function test_F6_F8_case_changed_role_or_project_ids_are_refused(): void
    {
        $r2 = Role::query()->create(['name' => 'A drafting role ' . Str::random(5), 'scope' => Role::SCOPE_PROJECT,
            'allow_override' => false, 'tenant_id' => (string) $this->a->id, 'is_active' => true]);
        $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id, 'role_id' => $this->caseVariant((string) $r2->id)]]);
        $this->assign($this->owner, [['user_id' => (string) $this->staff->id, 'project_id' => $this->caseVariant((string) $this->project->id)]]);

        $this->assertFalse($this->isMember($this->staff), 'a role or project named by a case-changed id is never used');
        $this->assertSame(0, $this->audits());
    }

    public function test_F7_an_existing_membership_is_reported_as_already_a_member_not_added(): void
    {
        $row = ['user_id' => (string) $this->staff->id, 'project_id' => (string) $this->project->id];
        $res = $this->assign($this->owner, [$row, $row]);

        $this->assertSame(1, $res->json('data.success'));
        $this->assertSame(1, $res->json('data.already_member'));
        $this->assertSame(0, $res->json('data.failed'));
        $this->assertSame(1, DB::table('project_user_roles')->where('user_id', (string) $this->staff->id)->count());
        $this->assertSame(1, $this->audits());
    }
}
