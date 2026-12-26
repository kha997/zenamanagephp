<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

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
use Tests\Traits\JoinsProjects;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 review finding B-1 (Medium, pre-existing): the bulk project update wrote a project's PM through the Project
 * model's `manager_id` alias (setManagerIdAttribute writes pm_id) without the PM rules of ProjectPmAssignment, which only
 * guarded the literal `pm_id` key. Contract under test, on POST /api/auth/bulk/projects/update:
 *  - `manager_id` is the same PM change as `pm_id`: same authority (current PM hand-over, project.assign_manager, or the
 *    canonical Owner authority), same tenant, project.update, and O-16a (nobody appoints themself);
 *  - `pm_id` and `manager_id` naming different people in one row is refused;
 *  - an accepted change writes exactly one `project.manager.changed` audit row with before/after;
 *  - a refused row changes nothing (no field of the row) and audits nothing.
 * Grants are the canonical production set (`production:rbac`, test database only); nothing is granted here.
 */
#[Group('uat-recovery-10')]
class UatRecovery10cB1BulkPmAliasTest extends TestCase
{
    use JoinsProjects;
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const URL = '/api/auth/bulk/projects/update';

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm1;

    private User $pm2;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm1 = $this->persona($this->a, ['Project Manager']);
        $this->pm2 = $this->persona($this->a, ['Project Manager']);
    }

    private function bulk(User $actor, Project $project, array $data): TestResponse
    {
        return $this->callAs($actor, 'POST', self::URL, ['updates' => [['id' => (string) $project->id, 'data' => $data]]]);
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

    /** The request was processed and the row was refused: the project row is byte-identical and no PM audit was written. */
    private function assertRowRefused(TestResponse $res, Project $project, string $before, string $context): void
    {
        $this->assertSame(200, $res->getStatusCode(), "{$context}: " . $res->getContent());
        $this->assertSame([0, 1], [$res->json('data.success'), $res->json('data.failed')], "{$context}: " . $res->getContent());
        $this->assertSame($before, $this->projectRow($project), "{$context}: the project row is unchanged");
        $this->assertSame(0, $this->audits($project), "{$context}: no audit row for a refused change");
    }

    private function projectRow(Project $project): string
    {
        return (string) json_encode(DB::table('projects')->where('id', $project->id)->first());
    }

    public function test_the_owner_cannot_appoint_themself_through_the_manager_id_alias_O16a(): void
    {
        $this->assertTrue(RbacProtection::hasOwnerAuthority($this->owner));
        foreach ([null, (string) $this->pm1->id] as $current) {
            $project = $this->makeProject($this->a, 'Self ' . ($current ?? 'none'), ['pm_id' => $current]);
            $before = $this->projectRow($project);
            $res = $this->bulk($this->owner, $project, ['name' => 'renamed', 'manager_id' => (string) $this->owner->id]);
            $this->assertRowRefused($res, $project, $before, "Owner self-appointment via manager_id (current={$current})");
        }
    }

    public function test_the_manager_id_alias_never_appoints_a_user_of_another_tenant(): void
    {
        $foreign = $this->persona($this->b, ['Project Manager']);
        $project = $this->makeProject($this->a, 'Own', ['pm_id' => (string) $this->pm1->id]);
        $before = $this->projectRow($project);
        $this->assertRowRefused($this->bulk($this->owner, $project, ['manager_id' => (string) $foreign->id]), $project, $before, 'foreign PM via manager_id');
    }

    public function test_without_pm_authority_the_manager_id_alias_is_refused(): void
    {
        // The Owner keeps auth.bulk.manage and project.update but loses the canonical Owner authority (admin.company.manage):
        // they are neither the current PM nor a project.assign_manager holder, so they may not change the PM by any key.
        $project = $this->makeProject($this->a, 'Managed', ['pm_id' => (string) $this->pm1->id]);
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', RbacProtection::OWNER_AUTHORITY_CODE)->value('id'),
            'permission_code' => RbacProtection::OWNER_AUTHORITY_CODE,
            'tenant_id' => null,
            'revoked_by_actor' => 'test',
            'reason' => 'UAT 10c B-1 no-PM-authority case',
            'revoked_at' => now(),
        ]);
        Cache::flush();
        $actor = $this->owner->fresh();
        $this->assertFalse(RbacProtection::hasOwnerAuthority($actor));
        $this->assertFalse(ProjectPmAssignment::canChange($actor, $project));

        $this->joinProject($project, $actor); // OWN-2026-024 S0.29: without the Owner authority it changes only projects it takes part in

        // The row is processed (not a route-level 403), so the refusal below is the PM rule, not the bulk gate.
        $ok = $this->bulk($actor, $project, ['name' => 'still editable']);
        $this->assertSame(1, (int) $ok->json('data.success'), (string) $ok->getContent());

        $before = $this->projectRow($project);
        $this->assertRowRefused($this->bulk($actor, $project, ['manager_id' => (string) $this->pm2->id]), $project, $before, 'manager_id without PM authority');
        $this->assertRowRefused($this->bulk($actor, $project, ['manager_id' => null]), $project, $before, 'clearing via manager_id without PM authority');
    }

    public function test_pm_id_and_manager_id_naming_different_people_in_one_row_is_refused(): void
    {
        // pm_id alone would be "unchanged" (always allowed); manager_id would then overwrite it. Both keys must agree.
        $project = $this->makeProject($this->a, 'Both', ['pm_id' => (string) $this->pm1->id]);
        $before = $this->projectRow($project);
        $res = $this->bulk($this->owner, $project, ['pm_id' => (string) $this->pm1->id, 'manager_id' => (string) $this->owner->id]);
        $this->assertRowRefused($res, $project, $before, 'pm_id unchanged + manager_id self');

        $res = $this->bulk($this->owner, $project, ['manager_id' => (string) $this->owner->id, 'pm_id' => (string) $this->pm1->id]);
        $this->assertRowRefused($res, $project, $before, 'manager_id self + pm_id unchanged (key order reversed)');

        $res = $this->bulk($this->owner, $project, ['pm_id' => (string) $this->pm2->id, 'manager_id' => null]);
        $this->assertRowRefused($res, $project, $before, 'pm_id and manager_id disagree');
    }

    public function test_if_the_pm_audit_cannot_be_written_the_rows_change_is_undone_L1(): void
    {
        // Review finding L-1: the per-row savepoint must undo an allowed PM change whose audit insert fails, so a PM change is
        // never saved without its `project.manager.changed` row. The failure is forced just before that one insert runs.
        $project = $this->makeProject($this->a, 'Audit fails', ['pm_id' => (string) $this->pm1->id]);
        $before = $this->projectRow($project);
        $forced = 0;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$forced): void {
            if (str_contains(strtolower($query), 'insert into') && str_contains($query, 'audit_logs') && in_array(ProjectPmAssignment::AUDIT_ACTION, $bindings, true)) {
                $forced++;

                throw new \RuntimeException('forced audit failure (L-1 test)');
            }
        });

        $res = $this->bulk($this->owner, $project, ['name' => 'renamed', 'manager_id' => (string) $this->pm2->id]);

        $this->assertSame(1, $forced, 'the PM audit insert was attempted exactly once: ' . $res->getContent());
        $this->assertStringContainsString('forced audit failure', (string) $res->json('data.errors.0.error'), (string) $res->getContent());
        $this->assertRowRefused($res, $project, $before, 'PM audit insert failed');
        $this->assertSame((string) $this->pm1->id, $this->pmOf($project));
    }

    public function test_an_allowed_change_through_manager_id_is_applied_and_audited_with_before_and_after(): void
    {
        $project = $this->makeProject($this->a, 'Replace', ['pm_id' => (string) $this->pm1->id]);
        $res = $this->bulk($this->owner, $project, ['manager_id' => (string) $this->pm2->id]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
        $this->assertSame((string) $this->pm2->id, $this->pmOf($project));

        $audit = DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->where('entity_id', $project->id)->sole();
        $this->assertSame((string) $this->owner->id, (string) $audit->user_id);
        $this->assertSame((string) $this->a->id, (string) $audit->tenant_id);
        $this->assertSame(['pm_id' => (string) $this->pm1->id], json_decode((string) $audit->old_data, true));
        $this->assertSame(['pm_id' => (string) $this->pm2->id], json_decode((string) $audit->new_data, true));
        $this->assertSame('bulk.project.update', json_decode((string) $audit->meta, true)['source'] ?? null);

        // Both keys naming the same person is one change, audited once.
        $res = $this->bulk($this->owner, $project->fresh(), ['pm_id' => (string) $this->pm1->id, 'manager_id' => (string) $this->pm1->id]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
        $this->assertSame((string) $this->pm1->id, $this->pmOf($project));
        $this->assertSame(2, $this->audits($project));

        // A row that leaves the PM as it is (via the alias) writes no PM audit row.
        $res = $this->bulk($this->owner, $project->fresh(), ['name' => 'Renamed', 'manager_id' => (string) $this->pm1->id]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
        $this->assertSame(2, $this->audits($project));
    }
}
