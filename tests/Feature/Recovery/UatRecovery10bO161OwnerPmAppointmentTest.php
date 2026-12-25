<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProjectPmAssignment;
use App\Support\Rbac\RbacProtection;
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
 * OWN-2026-024 O16-1 — Owner design approval 2026-12-04: the tenant Owner may appoint or replace the PM of a project of their
 * own tenant. Prepared as a separate change. Contract under test:
 *  - authority = canonical Owner authority (active, Owner role AND the real, unrevoked `admin.company.manage`) + `project.update`
 *    + same tenant; never a role name or `users.role` alone;
 *  - O-16a: nobody, the Owner included, appoints themself;
 *  - O-16 unchanged: no canonical role except System Admin holds `project.assign_manager`; this change grants nothing;
 *  - every change is audited (`project.manager.changed`, before/after); a refusal changes and audits nothing.
 * Grants are the canonical production set (`production:rbac`, test database only).
 */
#[Group('uat-recovery-10')]
class UatRecovery10bO161OwnerPmAppointmentTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm1;

    private User $pm2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm1 = $this->persona($this->a, ['Project Manager']);
        $this->pm2 = $this->persona($this->a, ['Project Manager']);
    }

    private function setPm(User $actor, Project $project, ?string $pmId): TestResponse
    {
        return $this->callAs($actor, 'PUT', "/api/zena/projects/{$project->id}", ['name' => (string) $project->name, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01', 'pm_id' => $pmId]);
    }

    private function pmOf(Project $project): ?string
    {
        $pm = DB::table('projects')->where('id', $project->id)->value('pm_id');

        return $pm === null ? null : (string) $pm;
    }

    private function audits(Project $project): int
    {
        return DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->where('entity_id', $project->id)->count();
    }

    private function assertRefusedUnchanged(TestResponse $res, Project $project, ?string $expectedPm, int $auditsBefore, string $context): void
    {
        // 403/404: refused by authority or tenant; 422: a named PM outside the caller's tenant fails validation first.
        $this->assertContains($res->getStatusCode(), [403, 404, 422], "{$context}: " . $res->getContent());
        $this->assertSame($expectedPm, $this->pmOf($project), "{$context}: PM unchanged");
        $this->assertSame($auditsBefore, $this->audits($project), "{$context}: no audit row for a refused change");
    }

    private function revoke(string $roleName, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', $roleName)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', $code)->value('id'),
            'permission_code' => $code,
            'tenant_id' => null,
            'revoked_by_actor' => 'test',
            'reason' => 'UAT 10b revoked-permission case',
            'revoked_at' => now(),
        ]);
        Cache::flush();
    }

    public function test_the_owner_appoints_a_pm_for_a_project_without_one_and_it_is_audited(): void
    {
        $this->assertTrue(RbacProtection::hasOwnerAuthority($this->owner));
        $this->assertFalse($this->owner->hasPermission(ProjectPmAssignment::PERMISSION), 'the Owner is NOT given project.assign_manager');
        $project = $this->makeProject($this->a, 'PM-less', ['pm_id' => null]);

        $res = $this->setPm($this->owner, $project, (string) $this->pm1->id);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame((string) $this->pm1->id, $this->pmOf($project));

        $audit = DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->where('entity_id', $project->id)->sole();
        $this->assertSame((string) $this->owner->id, (string) $audit->user_id);
        $this->assertSame((string) $this->a->id, (string) $audit->tenant_id);
        $this->assertSame(['pm_id' => null], json_decode((string) $audit->old_data, true));
        $this->assertSame(['pm_id' => (string) $this->pm1->id], json_decode((string) $audit->new_data, true));
    }

    public function test_the_owner_replaces_the_current_pm_and_the_old_pm_loses_pm_authority(): void
    {
        $project = $this->makeProject($this->a, 'Managed', ['pm_id' => (string) $this->pm1->id]);
        $res = $this->setPm($this->owner, $project, (string) $this->pm2->id);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame((string) $this->pm2->id, $this->pmOf($project));
        $this->assertSame(1, $this->audits($project));

        // The replaced PM can no longer change the PM (hand-over belongs to the current PM only).
        $before = $this->audits($project);
        $this->assertRefusedUnchanged($this->setPm($this->pm1->fresh(), $project->fresh(), (string) $this->pm1->id), $project, (string) $this->pm2->id, $before, 'former PM reclaims');
    }

    public function test_the_owner_cannot_appoint_themself_O16a(): void
    {
        foreach ([null, (string) $this->pm1->id] as $current) {
            $project = $this->makeProject($this->a, 'Self ' . ($current ?? 'none'), ['pm_id' => $current]);
            $this->assertRefusedUnchanged($this->setPm($this->owner, $project, (string) $this->owner->id), $project, $current, 0, "Owner self-appointment (current={$current})");
        }
    }

    public function test_the_owner_acts_only_inside_their_own_tenant(): void
    {
        $pmB = $this->persona($this->b, ['Project Manager']);
        $projectB = $this->makeProject($this->b, 'Foreign', ['pm_id' => (string) $pmB->id]);
        $this->assertRefusedUnchanged($this->setPm($this->owner, $projectB, (string) $this->pm1->id), $projectB, (string) $pmB->id, 0, 'Owner A on a project of B');

        $projectA = $this->makeProject($this->a, 'Own', ['pm_id' => (string) $this->pm1->id]);
        $res = $this->setPm($this->owner, $projectA, (string) $pmB->id);
        $this->assertSame((string) $this->pm1->id, $this->pmOf($projectA), 'a user of another tenant is never appointed: ' . $res->getContent());
        $this->assertSame(0, $this->audits($projectA));
        $this->assertNotSame(200, $res->getStatusCode());

        $ownerB = $this->persona($this->b, ['super_admin']);
        $this->assertRefusedUnchanged($this->setPm($ownerB, $projectA, (string) $this->pm2->id), $projectA, (string) $this->pm1->id, 0, 'Owner B on a project of A');
    }

    public function test_revoking_the_owner_authority_or_project_update_or_deactivating_withdraws_it(): void
    {
        $project = $this->makeProject($this->a, 'Revocable', ['pm_id' => (string) $this->pm1->id]);

        $this->revoke('super_admin', RbacProtection::OWNER_AUTHORITY_CODE);
        $this->assertFalse(RbacProtection::hasOwnerAuthority($this->owner->fresh()));
        $this->assertRefusedUnchanged($this->setPm($this->owner->fresh(), $project, (string) $this->pm2->id), $project, (string) $this->pm1->id, 0, 'admin.company.manage revoked');

        DB::table('role_permission_revocations')->delete();
        Cache::flush();
        $this->revoke('super_admin', 'project.update');
        $this->assertRefusedUnchanged($this->setPm($this->owner->fresh(), $project, (string) $this->pm2->id), $project, (string) $this->pm1->id, 0, 'project.update revoked');

        // The rule itself, without the route's middleware: project.update is still required of the Owner.
        $this->assertFalse(ProjectPmAssignment::allows($this->owner->fresh(), $project, (string) $this->pm2->id), 'project.update revoked (direct)');

        DB::table('role_permission_revocations')->delete();
        Cache::flush();
        $inactive = $this->persona($this->a, ['super_admin'], null, ['is_active' => false]);
        $this->assertFalse(RbacProtection::hasOwnerAuthority($inactive));
        $this->assertFalse(ProjectPmAssignment::allows($inactive, $project, (string) $this->pm2->id), 'an inactive Owner has no authority');
    }

    public function test_a_role_name_or_legacy_users_role_alone_gives_no_appointment_authority(): void
    {
        $project = $this->makeProject($this->a, 'Names', ['pm_id' => (string) $this->pm1->id]);

        // Only the legacy users.role text, no canonical role at all.
        $named = $this->persona($this->a, [], 'super_admin');
        $this->assertFalse(RbacProtection::hasOwnerAuthority($named));
        $this->assertFalse(ProjectPmAssignment::allows($named, $project, (string) $this->pm2->id));

        // A PM (project.update) whose legacy users.role says super_admin / admin.
        foreach (['super_admin', 'admin'] as $legacy) {
            $u = $this->persona($this->a, ['Project Manager'], $legacy);
            $this->assertRefusedUnchanged($this->setPm($u, $project, (string) $this->pm2->id), $project, (string) $this->pm1->id, 0, "users.role={$legacy}");
        }
    }

    public function test_O16_is_unchanged_no_canonical_role_is_granted_project_assign_manager(): void
    {
        $holders = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->where('permissions.code', ProjectPmAssignment::PERMISSION)
            ->pluck('roles.name')
            ->all();
        $this->assertSame([], array_values(array_diff($holders, ['System Admin'])), 'project.assign_manager stays System Admin only (O-16)');
        $this->assertNotContains('super_admin', $holders);

        // Re-running production:rbac grants nothing new for this change.
        $before = DB::table('role_permissions')->count();
        Artisan::call('production:rbac');
        $this->assertSame($before, DB::table('role_permissions')->count());
    }

    public function test_the_web_edit_page_offers_the_pm_field_to_the_owner_only(): void
    {
        $project = $this->makeProject($this->a, 'Web edit', ['pm_id' => (string) $this->pm1->id]);
        $member = $this->persona($this->a, ['Project Member']);
        // OWN-2026-024 S0.29: the edit page opens for who takes part.
        $this->addParticipant($project, $this->pm2);
        $this->addParticipant($project, $member);

        $this->actingAs($this->owner)->get("/app/projects/{$project->id}/edit")->assertOk()->assertSee('id="pm_id"', false);
        $this->actingAs($this->pm2)->get("/app/projects/{$project->id}/edit")->assertOk()->assertDontSee('id="pm_id"', false);
        $res = $this->actingAs($member)->get("/app/projects/{$project->id}/edit");
        $this->assertStringNotContainsString('id="pm_id"', (string) $res->getContent());

        $this->actingAs($this->owner)->put("/app/projects/{$project->id}", [
            'name' => 'Web edit', 'pm_id' => (string) $this->pm2->id, 'status' => 'active',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ])->assertRedirect();
        $this->assertSame((string) $this->pm2->id, $this->pmOf($project), 'the Owner replaces the PM through the web form');
        $this->assertSame(1, $this->audits($project));
    }
}
