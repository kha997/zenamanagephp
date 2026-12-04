<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Opportunity;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProjectPmAssignment;
use App\Support\ServiceLine;
use App\Support\ServiceLineProvenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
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
 *  - WHO becomes the first PM is unchanged. When the converting user owns the opportunity they still become PM at creation
 *    (current behaviour, pinned below; whether O-16a should cover conversion is an open Owner policy question, not decided here).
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

    /**
     * Pinned CURRENT behaviour, not an endorsement: the converting user who owns the opportunity becomes the first PM. Whether
     * O-16a (no self-appointment) should also cover conversion is an open Owner decision (F-2 report). Until it is decided, the
     * appointment is at least visible: the audit row names the same user as actor and as new PM.
     */
    public function test_converter_who_owns_the_opportunity_becomes_first_pm_and_it_is_audited(): void
    {
        $opportunity = $this->wonOpportunity(['technical_owner_id' => (string) $this->owner->id]);

        $this->callAs($this->owner, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/convert")->assertStatus(201);

        $projectId = (string) $opportunity->fresh()?->converted_project_id;
        $this->assertSame((string) $this->owner->id, (string) DB::table('projects')->where('id', $projectId)->value('pm_id'));
        $this->assertFirstPmAudit($projectId, $this->owner, (string) $this->owner->id, 'crm.opportunity.convert');
    }
}
