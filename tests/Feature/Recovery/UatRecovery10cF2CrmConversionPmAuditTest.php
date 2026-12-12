<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProjectPmAssignment;
use App\Support\ServiceLine;
use App\Support\ServiceLineProvenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 review follow-up F-2 (Low, pre-existing): CRM opportunity → project conversion names the project's first PM
 * (`technical_owner_id ?? sales_owner_id`) and, before this fix, wrote no `project.manager.changed` audit row.
 *
 * Contract under test:
 *  - both conversion paths (POST /convert and POST /create-contract without a prior conversion) record the first PM as an
 *    auditable appointment: before = null, after = the PM id, written in the same transaction as the project;
 *  - a conversion that fails after the project row was written leaves no project and no audit row;
 *  - no PM named → no audit row;
 *  - Owner decision F-2 Option B (2026-12-04): the converting user is never made PM by their own conversion (O-16a also covers
 *    conversion). The project is then created without a PM and no PM audit row is written; the conversion itself still succeeds.
 *    Identity is the resolved user's stored id (as in F-3), so a case-changed ULID gives no bypass on MySQL or SQLite, and only a
 *    same-tenant user's canonical id ever becomes PM. The converter may still be appointed later by another authorised user.
 *  - The conversion permission (crm.convert) is unchanged and no grant is added; revoking it refuses with no writes.
 * Grants are the canonical production set (`production:rbac`, test database only).
 */
#[Group('uat-recovery-10')]
class UatRecovery10cF2CrmConversionPmAuditTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm1 = $this->persona($this->a, ['Project Manager']);
    }

    /** @param array<string, mixed> $attributes */
    private function wonOpportunity(array $attributes = []): Opportunity
    {
        $account = Account::query()->create([
            'tenant_id' => (string) $this->a->id,
            'account_type' => Account::TYPE_INDIVIDUAL,
            'display_name' => 'F-2 account',
            'status' => Account::STATUS_ACTIVE,
        ]);

        $opportunity = Opportunity::query()->create($attributes + [
            'tenant_id' => (string) $this->a->id,
            'account_id' => (string) $account->id,
            'opportunity_name' => 'F-2 opportunity',
            'service_category' => 'architecture',
            'pipeline_stage' => Opportunity::STAGE_WON,
            'created_by' => (string) $this->owner->id,
        ]);
        $opportunity->serviceLines()->create([
            'service_line' => ServiceLine::DESIGN,
            'provenance' => ServiceLineProvenance::CONFIRMED,
        ]);

        return $opportunity;
    }

    /** @return list<object> */
    private function pmAudits(?string $projectId = null): array
    {
        $query = DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION);
        if ($projectId !== null) {
            $query->where('entity_id', $projectId);
        }

        return $query->get()->all();
    }

    private function assertFirstPmAudit(string $projectId, User $actor, string $pmId, string $source): void
    {
        $rows = $this->pmAudits($projectId);
        $this->assertCount(1, $rows, 'naming the first PM at conversion must write exactly one project.manager.changed row');
        $row = $rows[0];
        $this->assertSame((string) $actor->id, (string) $row->user_id);
        $this->assertSame((string) $this->a->id, (string) $row->tenant_id);
        $this->assertSame(['pm_id' => null], json_decode((string) $row->old_data, true));
        $this->assertSame(['pm_id' => $pmId], json_decode((string) $row->new_data, true));
        $this->assertSame(['source' => $source, 'actor_id' => (string) $actor->id], json_decode((string) $row->meta, true));
    }

    public function test_convert_audits_the_first_pm_taken_from_the_opportunity(): void
    {
        $opportunity = $this->wonOpportunity(['technical_owner_id' => (string) $this->pm1->id, 'sales_owner_id' => (string) $this->owner->id]);

        $res = $this->callAs($this->owner, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/convert", ['project_name' => 'F-2 project']);

        $res->assertStatus(201);
        $projectId = (string) $opportunity->fresh()?->converted_project_id;
        $this->assertSame((string) $this->pm1->id, (string) DB::table('projects')->where('id', $projectId)->value('pm_id'));
        $this->assertFirstPmAudit($projectId, $this->owner, (string) $this->pm1->id, 'crm.opportunity.convert');
    }

    public function test_create_contract_without_prior_conversion_audits_the_first_pm(): void
    {
        $opportunity = $this->wonOpportunity([
            'sales_owner_id' => (string) $this->pm1->id,
            'external_quote_snapshot' => ['status' => 'ACCEPTED', 'revision' => 1, 'total' => 1000],
        ]);

        $res = $this->callAs($this->owner, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/create-contract");

        $res->assertStatus(201);
        $projectId = (string) $res->json('data.project_id');
        $this->assertSame((string) $this->pm1->id, (string) DB::table('projects')->where('id', $projectId)->value('pm_id'));
        $this->assertFirstPmAudit($projectId, $this->owner, (string) $this->pm1->id, 'crm.opportunity.create-contract');
    }

    public function test_a_conversion_that_fails_after_the_project_write_leaves_no_project_and_no_audit(): void
    {
        $opportunity = $this->wonOpportunity([
            'technical_owner_id' => (string) $this->pm1->id,
            'external_quote_snapshot' => ['status' => 'ACCEPTED', 'revision' => 1, 'total' => 1000],
        ]);
        $projectsBefore = DB::table('projects')->count();
        Contract::creating(static function (): void {
            throw new \RuntimeException('F-2 forced failure after the project and PM audit were written');
        });

        $res = $this->callAs($this->owner, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/create-contract");

        $this->assertSame(500, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame($projectsBefore, DB::table('projects')->count(), 'the project write must roll back');
        $this->assertNull($opportunity->fresh()?->converted_project_id);
        $this->assertSame([], $this->pmAudits(), 'a failed conversion must leave no PM audit row');
    }

    public function test_no_pm_named_writes_no_audit(): void
    {
        $opportunity = $this->wonOpportunity();

        $this->callAs($this->owner, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/convert")->assertStatus(201);

        $projectId = (string) $opportunity->fresh()?->converted_project_id;
        $this->assertNull(DB::table('projects')->where('id', $projectId)->value('pm_id'));
        $this->assertSame([], $this->pmAudits());
    }

    /** The same id with its letter case flipped: a different PHP string, the same row under MySQL's case-insensitive collation. */
    private static function caseVariant(string $id): string
    {
        $variant = strtoupper($id) !== $id ? strtoupper($id) : strtolower($id);
        self::assertNotSame($id, $variant, 'the id must contain letters for this test to mean anything');

        return $variant;
    }

    /**
     * Stores a raw owner id directly. On MySQL a case-changed id already satisfies the case-insensitive users FK, so this is a
     * state production can hold. SQLite's FK is case-sensitive and would refuse it; there the check is deferred to a commit
     * that RefreshDatabase never makes, so both engines exercise the same controller rule.
     */
    private function storeTechnicalOwner(Opportunity $opportunity, string $rawId): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        DB::table('opportunities')->where('id', $opportunity->id)->update(['technical_owner_id' => $rawId]);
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
            'reason' => 'UAT 10c revoked-permission case',
            'revoked_at' => now(),
        ]);
        Cache::flush();
    }

    private function convertVia(string $path, User $actor, Opportunity $opportunity): TestResponse
    {
        return $path === 'convert'
            ? $this->callAs($actor, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/convert", ['project_name' => 'F-2 project'])
            : $this->callAs($actor, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/create-contract");
    }

    /** Converts successfully and returns the new project's stored pm_id. */
    private function convertedPm(string $path, User $actor, Opportunity $opportunity): ?string
    {
        $res = $this->convertVia($path, $actor, $opportunity);
        $this->assertSame(201, $res->getStatusCode(), "{$path}: the rest of the conversion must still succeed: " . $res->getContent());
        $projectId = (string) $opportunity->fresh()?->converted_project_id;
        $this->assertNotSame('', $projectId, "{$path}: opportunity must be marked converted");
        $pm = DB::table('projects')->where('id', $projectId)->value('pm_id');

        return $pm === null ? null : (string) $pm;
    }

    /** @return array<string, array{0: string}> */
    public static function paths(): array
    {
        return ['convert' => ['convert'], 'create-contract' => ['create-contract']];
    }

    /** @param array<string, mixed> $owners */
    private function opportunityFor(string $path, array $owners): Opportunity
    {
        return $this->wonOpportunity($owners + ($path === 'create-contract'
            ? ['external_quote_snapshot' => ['status' => 'ACCEPTED', 'revision' => 1, 'total' => 1000]]
            : []));
    }

    /**
     * Owner decision F-2 Option B (2026-12-04), item 1: the converting user never becomes PM through the conversion itself,
     * whether they are the technical owner or (with no technical owner) the sales owner. The project is created without a PM
     * and no PM audit row is written.
     */
    #[DataProvider('paths')]
    public function test_converter_is_never_made_first_pm_by_their_own_conversion(string $path): void
    {
        $asTechnical = $this->opportunityFor($path, ['technical_owner_id' => (string) $this->owner->id, 'sales_owner_id' => (string) $this->pm1->id]);
        $this->assertNull($this->convertedPm($path, $this->owner, $asTechnical), "{$path}: converter as technical owner");

        $asSales = $this->opportunityFor($path, ['sales_owner_id' => (string) $this->owner->id]);
        $this->assertNull($this->convertedPm($path, $this->owner, $asSales), "{$path}: converter as sales owner");

        $this->assertSame([], $this->pmAudits(), "{$path}: a withheld self-appointment writes no PM audit row");
    }

    /** Item 4: identity is the resolved user's stored id, so a case-changed copy of the converter's ULID is still the converter. */
    #[DataProvider('paths')]
    public function test_a_case_changed_copy_of_the_converters_id_is_still_self_appointment(string $path): void
    {
        $opportunity = $this->opportunityFor($path, []);
        $this->storeTechnicalOwner($opportunity, self::caseVariant((string) $this->owner->id));

        $this->assertNull($this->convertedPm($path, $this->owner, $opportunity->fresh() ?? $opportunity));
        $this->assertSame([], $this->pmAudits());
    }

    /** Only a stored, canonical id of a same-tenant user names a PM: a case variant of another user's id names nobody, on every engine. */
    #[DataProvider('paths')]
    public function test_a_case_changed_copy_of_another_users_id_names_no_pm(string $path): void
    {
        $opportunity = $this->opportunityFor($path, []);
        $this->storeTechnicalOwner($opportunity, self::caseVariant((string) $this->pm1->id));

        $this->assertNull($this->convertedPm($path, $this->owner, $opportunity->fresh() ?? $opportunity));
        $this->assertSame([], $this->pmAudits());
    }

    /** Tenant isolation: a candidate from another tenant is never made PM, and a user of another tenant cannot convert at all. */
    #[DataProvider('paths')]
    public function test_tenant_isolation_of_the_first_pm_and_of_the_conversion(string $path): void
    {
        $b = Tenant::factory()->create();
        $foreignPm = $this->persona($b, ['Project Manager']);
        $opportunity = $this->opportunityFor($path, []);
        $this->storeTechnicalOwner($opportunity, (string) $foreignPm->id);
        $this->assertNull($this->convertedPm($path, $this->owner, $opportunity->fresh() ?? $opportunity), 'a user of tenant B is never PM of a project of A');
        $this->assertSame([], $this->pmAudits());

        $ownerB = $this->persona($b, ['super_admin']);
        $untouched = $this->opportunityFor($path, ['technical_owner_id' => (string) $this->pm1->id]);
        $before = $this->snapshotTables('projects', 'opportunities', 'audit_logs', 'contracts');
        $res = $this->convertVia($path, $ownerB, $untouched);
        $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame($before, $this->snapshotTables('projects', 'opportunities', 'audit_logs', 'contracts'), 'a foreign conversion writes nothing');
    }

    /** Item 3/5: the conversion permission is unchanged; revoking it refuses the conversion with no writes. */
    #[DataProvider('paths')]
    public function test_a_revoked_conversion_permission_refuses_with_no_writes(string $path): void
    {
        $opportunity = $this->opportunityFor($path, ['technical_owner_id' => (string) $this->pm1->id]);
        $this->revoke('super_admin', 'crm.convert');
        $before = $this->snapshotTables('projects', 'opportunities', 'audit_logs', 'contracts');

        $res = $this->convertVia($path, $this->owner->fresh() ?? $this->owner, $opportunity);

        $this->assertSame(403, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame($before, $this->snapshotTables('projects', 'opportunities', 'audit_logs', 'contracts'), 'a refused conversion writes nothing');
    }

    /**
     * Item 2: the converter is not barred from being PM — another Owner (O16-1) may appoint them afterwards through the normal
     * rule, audited; the converter still cannot appoint themself afterwards (O-16a).
     */
    public function test_the_converter_may_be_appointed_pm_later_by_another_authorised_user(): void
    {
        $opportunity = $this->wonOpportunity(['technical_owner_id' => (string) $this->owner->id]);
        $this->assertNull($this->convertedPm('convert', $this->owner, $opportunity));
        $project = Project::query()->findOrFail((string) $opportunity->fresh()?->converted_project_id);
        $body = ['name' => (string) $project->name, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01', 'pm_id' => (string) $this->owner->id];

        $self = $this->callAs($this->owner, 'PUT', "/api/zena/projects/{$project->id}", $body);
        $this->assertContains($self->getStatusCode(), [403, 422], 'O-16a: no self-appointment afterwards either: ' . $self->getContent());
        $this->assertNull(DB::table('projects')->where('id', $project->id)->value('pm_id'));
        $this->assertSame([], $this->pmAudits());

        $secondOwner = $this->persona($this->a, ['super_admin']);
        $this->callAs($secondOwner, 'PUT', "/api/zena/projects/{$project->id}", $body)->assertOk();
        $this->assertSame((string) $this->owner->id, (string) DB::table('projects')->where('id', $project->id)->value('pm_id'));
        $rows = $this->pmAudits((string) $project->id);
        $this->assertCount(1, $rows);
        $this->assertSame((string) $secondOwner->id, (string) $rows[0]->user_id);
        $this->assertSame(['pm_id' => null], json_decode((string) $rows[0]->old_data, true));
        $this->assertSame(['pm_id' => (string) $this->owner->id], json_decode((string) $rows[0]->new_data, true));
    }
}
