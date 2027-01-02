<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Account;
use App\Models\Boq;
use App\Models\BoqLineItem;
use App\Models\Contract;
use App\Models\Opportunity;
use App\Models\PaymentCertificate;
use App\Models\PaymentCertificateLine;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ServiceLine;
use App\Support\ServiceLineProvenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Src\CoreProject\Events\ProjectUpdated;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zf — OWN-2026-024 S0.52: deleting a project hides it and keeps its records (Owner decision, 2026-12-31).
 *
 * Contract: both addresses of the API leave the row and everything under it, and the project is no longer shown.
 * The addresses below do not record a new task, bill of quantities, material request, material receipt or CRM contract on it.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zfS52ProjectDeletionKeepsRecordsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const RECORDS = ['contracts', 'boqs', 'boq_line_items', 'payment_certificates', 'payment_certificate_lines', 'project_user_roles'];

    private Tenant $a;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZF');
        $this->addParticipant($this->project, $this->owner);
        $tenant = ['tenant_id' => (string) $this->a->id];
        $in = $tenant + ['project_id' => (string) $this->project->id];
        $contract = Contract::query()->create($in + ['code' => 'HD-ZF', 'title' => 'HD-ZF', 'contract_type' => Contract::TYPE_CONSTRUCTION, 'currency' => 'VND', 'total_value' => 2000]);
        $boq = Boq::query()->create($in + ['contract_id' => (string) $contract->id, 'code' => 'BOQ-ZF', 'name' => 'BOQ']);
        $line = BoqLineItem::query()->create($tenant + ['boq_id' => (string) $boq->id, 'unit' => 'm3', 'quantity' => 10, 'unit_price' => 100, 'code' => 'A1', 'name' => 'Móng']);
        $certificate = PaymentCertificate::factory()->create($tenant + ['contract_id' => (string) $contract->id, 'status' => PaymentCertificate::STATUS_APPROVED]);
        PaymentCertificateLine::query()->create($tenant + [
            'payment_certificate_id' => (string) $certificate->id, 'boq_line_item_id' => (string) $line->id, 'qty_this_period' => 2, 'unit_price_snapshot' => 100, 'amount_this_period' => 200,
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function addresses(): array
    {
        return ['v1' => ['/api/v1/projects/'], 'zena' => ['/api/zena/projects/']]; // ssot-allow-hardcode (unnamed v1 compatibility route)
    }

    #[DataProvider('addresses')]
    public function test_a_deleted_project_is_hidden_and_keeps_its_records(string $address): void
    {
        $other = $this->makeProject($this->a, 'Nhà phố ZF 2');
        $before = $this->snapshotTables(...self::RECORDS);

        $this->callAs($this->owner, 'DELETE', $address . $this->project->id)->assertOk();

        $this->assertSoftDeleted('projects', ['id' => (string) $this->project->id, 'name' => 'Nhà phố ZF']);
        $this->assertSame($before, $this->snapshotTables(...self::RECORDS));
        $this->callAs($this->owner, 'GET', $address . $this->project->id)->assertNotFound();
        $list = (string) $this->callAs($this->owner, 'GET', rtrim($address, '/'))->assertOk()->getContent();
        $this->assertStringContainsString((string) $other->id, $list);
        $this->assertStringNotContainsString((string) $this->project->id, $list);
        // A second deletion finds nothing.
        $this->callAs($this->owner, 'DELETE', $address . $this->project->id)->assertNotFound();
    }

    public function test_the_old_address_still_refuses_a_project_with_tasks(): void
    {
        Task::factory()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id]);

        $this->callAs($this->owner, 'DELETE', '/api/v1/projects/' . $this->project->id)->assertStatus(400); // ssot-allow-hardcode (unnamed v1 compatibility route)
        $this->assertNotSoftDeleted('projects', ['id' => (string) $this->project->id]);
    }

    public function test_the_old_address_still_refuses_a_project_with_components(): void
    {
        DB::table('components')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'name' => 'Phần móng', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->callAs($this->owner, 'DELETE', '/api/v1/projects/' . $this->project->id)->assertStatus(400); // ssot-allow-hardcode (unnamed v1 compatibility route)
        $this->assertNotSoftDeleted('projects', ['id' => (string) $this->project->id]);
    }

    public function test_the_old_address_still_announces_the_change(): void
    {
        Event::fake([ProjectUpdated::class]);

        $this->callAs($this->owner, 'DELETE', '/api/v1/projects/' . $this->project->id)->assertOk(); // ssot-allow-hardcode (unnamed v1 compatibility route)

        Event::assertDispatchedTimes(ProjectUpdated::class, 1);
        Event::assertDispatched(ProjectUpdated::class, fn (ProjectUpdated $event): bool => (string) $event->project->id === (string) $this->project->id);
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, string>}> */
    public static function newRecords(): array
    {
        return [
            'task' => ['/api/v1/tasks', 'tasks', ['name' => 'Đổ móng', 'start_date' => '2026-01-01', 'end_date' => '2026-02-01']], // ssot-allow-hardcode (unnamed v1 compatibility route)
            'bill of quantities' => ['/api/zena/boqs', 'boqs', ['code' => 'BOQ-NEW', 'name' => 'BOQ mới']],
            'material request' => ['/api/zena/material-requests', 'zena_material_requests', ['description' => 'Thép']],
            'material receipt' => ['/api/zena/material-receipts', 'material_receipts', ['receipt_number' => 'PN-1', 'receipt_date' => '2026-01-01', 'status' => 'draft']],
        ];
    }

    /** @param array<string, string> $body */
    #[DataProvider('newRecords')]
    public function test_nothing_new_is_recorded_on_a_hidden_project(string $address, string $table, array $body): void
    {
        $body += ['project_id' => (string) $this->project->id];
        $this->project->delete();
        $before = $this->snapshotTables($table);

        $res = $this->callAs($this->owner, 'POST', $address, $body)->assertStatus(422);

        $this->assertStringContainsString('project_id', (string) $res->getContent());
        $this->assertSame($before, $this->snapshotTables($table));

        Project::withTrashed()->findOrFail($this->project->id)->restore();
        $this->callAs($this->owner, 'POST', $address, $body)->assertCreated();
    }

    public function test_a_bill_of_quantities_is_not_moved_to_a_hidden_project(): void
    {
        $live = $this->makeProject($this->a, 'Nhà phố ZF 3');
        $this->addParticipant($live, $this->owner);
        $boq = Boq::query()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $live->id, 'code' => 'BOQ-LIVE', 'name' => 'BOQ']);
        $this->project->delete();

        $this->callAs($this->owner, 'PUT', '/api/zena/boqs/' . $boq->id, ['project_id' => (string) $this->project->id])->assertStatus(422);
        $this->assertSame((string) $live->id, (string) $boq->refresh()->project_id);
    }

    /** @return array<string, array{0: bool}> */
    public static function projectStates(): array
    {
        return ['live' => [false], 'hidden' => [true]];
    }

    #[DataProvider('projectStates')]
    public function test_a_won_opportunity_does_not_put_its_contract_in_a_hidden_project(bool $hidden): void
    {
        $tenant = ['tenant_id' => (string) $this->a->id];
        $account = Account::query()->create($tenant + ['account_type' => Account::TYPE_INDIVIDUAL, 'display_name' => 'Khách ZF', 'status' => Account::STATUS_ACTIVE]);
        $opportunity = Opportunity::query()->create($tenant + [
            'account_id' => (string) $account->id, 'opportunity_name' => 'Cơ hội ZF', 'service_category' => 'architecture', 'pipeline_stage' => Opportunity::STAGE_WON,
            'created_by' => (string) $this->owner->id, 'converted_project_id' => (string) $this->project->id, 'external_quote_snapshot' => ['status' => 'ACCEPTED', 'revision' => 1, 'total' => 1000],
        ]);
        $opportunity->serviceLines()->create(['service_line' => ServiceLine::DESIGN, 'provenance' => ServiceLineProvenance::CONFIRMED]);
        if ($hidden) {
            $this->project->delete();
        }
        $onProject = Contract::query()->where('project_id', (string) $this->project->id)->count();

        $projectId = (string) $this->callAs($this->owner, 'POST', "/api/zena/crm/opportunities/{$opportunity->id}/create-contract")->assertCreated()->json('data.project_id');

        $this->assertSame($hidden, $projectId !== (string) $this->project->id);
        $this->assertNotNull(Project::query()->find($projectId));
        $this->assertSame($projectId, (string) $opportunity->refresh()->converted_project_id);
        $this->assertSame($onProject + ($hidden ? 0 : 1), Contract::query()->where('project_id', (string) $this->project->id)->count());
    }
}
