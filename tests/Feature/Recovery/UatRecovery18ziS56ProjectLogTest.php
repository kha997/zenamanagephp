<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Account;
use App\Models\ChangeRequest;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ProjectService;
use App\Support\ServiceLine;
use App\Support\ServiceLineProvenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zi — OWN-2026-024 S0.56: who created, changed or deleted a project is recorded.
 *
 * Contract: every address a person uses to do so leaves one row in audit_logs with the person, the company, the project and the
 * values; the row and the change are stored together or not at all; a refused or empty change leaves no row.
 */
#[Group('uat-recovery-18')]
class UatRecovery18ziS56ProjectLogTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const V1 = '/api/v1/projects'; // ssot-allow-hardcode (unnamed v1 compatibility route)

    private const ZENA = '/api/zena/projects';

    private Tenant $a;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
    }

    /** @return array<string, array{0: string}> */
    public static function addresses(): array
    {
        return ['zena' => [self::ZENA], 'v1' => [self::V1], 'legacy page' => ['/projects']];
    }

    #[DataProvider('addresses')]
    public function test_the_api_records_creation_change_and_deletion(string $address): void
    {
        $body = ['name' => 'Nhà phố ZI', 'description' => 'Ba tầng', 'start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addYear()->toDateString()];
        // Only the v1 address needs a code from the caller.
        $created = $this->ask('POST', $address, $body + ['code' => 'ZI-77']);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $project = Project::query()->where('tenant_id', $this->a->id)->sole();
        $row = $this->row($project, 'project.created');
        $this->assertNull($row->old_data);
        $this->assertSame(['Nhà phố ZI', 'planning'], [json_decode($row->new_data, true)['name'], json_decode($row->new_data, true)['status']]);

        $changed = $this->ask('PUT', "$address/{$project->id}", ['name' => 'Nhà phố ZI 2'] + $body);
        $this->assertSame(200, $changed->getStatusCode(), (string) $changed->getContent());
        $row = $this->row($project, 'project.updated');
        $this->assertSame([['name' => 'Nhà phố ZI'], ['name' => 'Nhà phố ZI 2']], [json_decode($row->old_data, true), json_decode($row->new_data, true)]);

        $this->ask('PUT', "$address/{$project->id}", ['name' => 'Nhà phố ZI 2'] + $body)->assertOk();
        $this->row($project, 'project.updated');

        $this->ask('DELETE', "$address/{$project->id}")->assertSuccessful();
        $row = $this->row($project, 'project.deleted');
        $this->assertSame('Nhà phố ZI 2', json_decode($row->old_data, true)['name']);
        $this->assertNull($row->new_data);
    }

    public function test_the_status_change_records_the_reason(): void
    {
        $project = $this->makeProject($this->a, 'Nhà phố ZI', ['status' => 'planning']);
        $this->ask('POST', "/api/projects/{$project->id}/status", ['status' => 'active', 'reason' => 'Khởi công'])->assertOk(); // ssot-allow-hardcode (unnamed compatibility route)
        $row = $this->row($project, 'project.updated');
        $this->assertSame([['status' => 'planning'], ['status' => 'active']], [json_decode($row->old_data, true), json_decode($row->new_data, true)]);
        $this->assertSame('Khởi công', json_decode($row->meta, true)['reason']);
    }

    public function test_the_pages_record_creation_and_change(): void
    {
        $form = ['name' => 'Nhà phố ZI', 'start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addYear()->toDateString()];
        $this->actingAs($this->owner, 'web')->post('/app/projects', $form)->assertRedirect();
        $project = Project::query()->where('tenant_id', $this->a->id)->sole();
        $this->row($project, 'project.created');
        $this->actingAs($this->owner, 'web')->put("/app/projects/{$project->id}", ['name' => 'Nhà phố ZI 2'] + $form)->assertRedirect();
        $this->assertSame('Nhà phố ZI 2', json_decode($this->row($project, 'project.updated')->new_data, true)['name']);
    }

    /** @return array<string, array{0: string}> */
    public static function conversions(): array
    {
        return ['convert' => ['/api/zena/crm/opportunities/{id}/convert'], 'create-contract' => ['/api/zena/crm/opportunities/{id}/create-contract']];
    }

    #[DataProvider('conversions')]
    public function test_a_project_made_from_an_opportunity_is_recorded(string $address): void
    {
        $account = Account::query()->create(['tenant_id' => (string) $this->a->id, 'account_type' => Account::TYPE_INDIVIDUAL, 'display_name' => 'Khách ZI', 'status' => Account::STATUS_ACTIVE]);
        $opportunity = Opportunity::query()->create([
            'tenant_id' => (string) $this->a->id, 'account_id' => (string) $account->id, 'opportunity_name' => 'Cơ hội ZI', 'service_category' => 'architecture',
            'pipeline_stage' => Opportunity::STAGE_WON, 'created_by' => (string) $this->owner->id, 'external_quote_snapshot' => ['status' => 'ACCEPTED', 'revision' => 1, 'total' => 1000],
        ]);
        $opportunity->serviceLines()->create(['service_line' => ServiceLine::DESIGN, 'provenance' => ServiceLineProvenance::CONFIRMED]);

        $this->ask('POST', str_replace('{id}', (string) $opportunity->id, $address))->assertCreated();
        $this->row(Project::query()->where('tenant_id', $this->a->id)->sole(), 'project.created');
    }

    public function test_bulk_creation_and_change_are_recorded(): void
    {
        $this->ask('POST', '/api/auth/bulk/projects/create', ['projects' => [['name' => 'Nhà phố ZI', 'description' => 'x', 'code' => 'ZI-1']]])->assertSuccessful();
        $project = Project::query()->where('tenant_id', $this->a->id)->sole();
        $this->row($project, 'project.created');
        $this->ask('POST', '/api/auth/bulk/projects/update', ['updates' => [['id' => (string) $project->id, 'data' => ['name' => 'Nhà phố ZI 2']]]])->assertSuccessful();
        $this->assertSame(['name' => 'Nhà phố ZI 2'], json_decode($this->row($project, 'project.updated')->new_data, true));
    }

    public function test_an_approved_change_request_records_the_new_budget_and_end_date(): void
    {
        $project = $this->makeProject($this->a, 'Nhà phố ZI', ['budget_total' => 1000, 'end_date' => '2027-06-30']);
        $request = ChangeRequest::factory()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $project->id, 'status' => ChangeRequest::STATUS_SUBMITTED, 'requested_by' => (string) $this->persona($this->a, ['site_engineer'])->id]);
        $this->ask('POST', "/api/zena/change-requests/{$request->id}/approve", ['approval_comments' => 'ok', 'approved_cost' => 500, 'approved_schedule_days' => 3])->assertOk();
        $row = $this->row($project, 'project.updated');
        $old = json_decode($row->old_data, true);
        $new = json_decode($row->new_data, true);
        $this->assertEquals([1000, 1500], [$old['budget_total'], $new['budget_total']]);
        $this->assertSame(['2027-06-30', '2027-07-03'], [substr($old['end_date'], 0, 10), substr($new['end_date'], 0, 10)]);
        $this->assertSame((string) $request->id, json_decode($row->meta, true)['change_request_id']);
    }

    public function test_an_approval_that_changes_one_value_records_only_that_one(): void
    {
        $project = $this->makeProject($this->a, 'Nhà phố ZI', ['budget_total' => 1000, 'end_date' => '2027-06-30']);
        $request = ChangeRequest::factory()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $project->id, 'status' => ChangeRequest::STATUS_SUBMITTED, 'requested_by' => (string) $this->persona($this->a, ['site_engineer'])->id]);
        $this->ask('POST', "/api/zena/change-requests/{$request->id}/approve", ['approval_comments' => 'ok', 'approved_cost' => 500, 'approved_schedule_days' => 0])->assertOk();
        $this->assertSame(['budget_total'], array_keys(json_decode($this->row($project, 'project.updated')->new_data, true)));
    }

    public function test_saving_the_same_values_again_leaves_no_row(): void
    {
        $service = app(ProjectService::class);
        $project = $this->makeProject($this->a, 'Nhà phố ZI', ['budget_total' => 10]);
        foreach ([50.0, 50.0, '50.00'] as $budget) {
            $project = $service->updateProject($project, ['budget_total' => $budget], (string) $this->owner->id);
        }
        $this->row($project, 'project.updated');
    }

    public function test_a_text_that_is_equal_only_as_a_number_is_a_change(): void
    {
        $project = $this->makeProject($this->a, 'Nhà phố ZI', ['code' => '007', 'description' => '1.0']);
        app(ProjectService::class)->updateProject($project, ['code' => '7', 'description' => '1'], (string) $this->owner->id);
        $row = $this->row($project, 'project.updated');
        [$old, $new] = [json_decode($row->old_data, true), json_decode($row->new_data, true)];
        $this->assertSame(['007', '7', '1.0', '1'], [$old['code'], $new['code'], $old['description'], $new['description']]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function writes(): array
    {
        $all = [];
        foreach (self::addresses() as $name => [$address]) {
            foreach (['POST', 'PUT', 'DELETE'] as $method) {
                $all["$method $name"] = [$method, $address];
            }
        }

        return $all;
    }

    #[DataProvider('writes')]
    public function test_nothing_changes_when_the_log_cannot_be_written(string $method, string $address): void
    {
        $project = $this->makeProject($this->a, 'Nhà phố ZI');
        $before = $this->snapshotTables('projects');
        DB::beforeExecuting(function (string $query): void {
            if (str_contains(strtolower($query), 'insert into') && str_contains($query, 'audit_logs')) {
                throw new \RuntimeException('log unavailable');
            }
        });
        $body = ['name' => 'Khác', 'description' => 'x', 'start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addYear()->toDateString(), 'code' => 'ZI-77'];
        $response = $this->ask($method, $method === 'POST' ? $address : "$address/{$project->id}", $method === 'DELETE' ? [] : $body);
        $this->assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($before, $this->snapshotTables('projects'));
    }

    public function test_a_refused_change_leaves_no_row(): void
    {
        $foreign = $this->makeProject(Tenant::factory()->create(), 'B-SECRET');
        foreach (self::addresses() as [$address]) {
            $this->ask('PUT', "$address/{$foreign->id}", ['name' => 'X', 'start_date' => '2027-01-01', 'end_date' => '2027-02-01'])->assertNotFound();
            $this->ask('DELETE', "$address/{$foreign->id}")->assertNotFound();
        }
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'project.%')->count());
    }

    /** @param array<string, mixed> $body */
    private function ask(string $method, string $uri, array $body = []): TestResponse
    {
        // In the testing environment the legacy POST /projects only redirects; the branch of a real installation is the one to test.
        $this->app['env'] = $method . $uri === 'POST/projects' ? 'production' : 'testing';

        try {
            return $this->callAs($this->owner, $method, $uri, $body);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    private function row(Project $project, string $action): object
    {
        $row = DB::table('audit_logs')->where('action', $action)->where('entity_type', 'project')->where('entity_id', (string) $project->id)->sole();
        $this->assertSame(
            [(string) $this->owner->id, (string) $this->a->id, (string) $project->id],
            [(string) $row->user_id, (string) $row->tenant_id, (string) $row->project_id]
        );
        $this->assertNotNull($row->created_at);

        return $row;
    }
}
