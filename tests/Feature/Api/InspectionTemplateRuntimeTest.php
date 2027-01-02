<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Http\Middleware\RoleBasedAccessControlMiddleware;
use App\Models\Permission;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkInstanceFieldValue;
use App\Models\WorkInstanceStep;
use App\Models\WorkTemplate;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InspectionTemplateRuntimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['router']->aliasMiddleware('rbac', RoleBasedAccessControlMiddleware::class);
    }

    public function test_inspection_runtime_can_link_and_sync_generated_checklist_instance(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tenant = Tenant::query()->orderBy('created_at')->firstOrFail();
        $actor = $this->createActorWithPermissions($tenant, [
            'template.view',
            'template.apply', 'task.create' /* O-17 fixture: applying creates tasks */, 'task.assign' /* O-17j fixture: applying writes assignment rows */,
            'inspection.create',
            'inspection.view',
            'inspection.conduct',
            'inspection.complete',
        ]);

        $project = Project::factory()->create([
            'tenant_id' => (string) $tenant->id,
            'created_by' => (string) $actor->id,
            'pm_id' => (string) $actor->id,
        ]);

        $plan = QcPlan::factory()->create([
            'tenant_id' => (string) $tenant->id,
            'project_id' => (string) $project->id,
            'created_by' => (string) $actor->id,
            'checklist_items' => [],
        ]);

        $template = WorkTemplate::query()
            ->where('tenant_id', (string) $tenant->id)
            ->where('code', 'WT-BL-INSPECTION')
            ->firstOrFail();

        $apply = $this->postJson($this->projectApplyTemplateRoute((string) $project->id), [
            'work_template_id' => (string) $template->id,
        ], $this->authHeaders($actor))->assertCreated();

        $instanceId = (string) $apply->json('data.id');
        $inspectionStep = WorkInstanceStep::query()
            ->with(['workInstance.templateVersion.template', 'values'])
            ->where('work_instance_id', $instanceId)
            ->where('step_key', 'perform-inspection')
            ->firstOrFail();

        $create = $this->postJson($this->inspectionRoute('store'), [
            'qc_plan_id' => (string) $plan->id,
            'title' => 'Template-backed inspection',
            'description' => 'Generated from work template',
            'inspection_date' => now()->addDay()->toDateString(),
            'inspector_id' => (string) $actor->id,
            'work_instance_step_id' => (string) $inspectionStep->id,
        ], $this->authHeaders($actor));

        $create->assertCreated()
            ->assertJsonPath('data.work_instance_step_id', (string) $inspectionStep->id)
            ->assertJsonPath('data.generated_checklist.work_instance_step_id', (string) $inspectionStep->id)
            ->assertJsonPath('data.generated_checklist.template_code', 'WT-BL-INSPECTION')
            ->assertJsonPath('data.generated_checklist.step_type', 'inspection')
            ->assertJsonPath('data.generated_checklist.items.0.item_key', 'capture_measurements')
            ->assertJsonPath('data.checklist_results.0.item_key', 'capture_measurements');

        $inspectionId = (string) $create->json('data.id');

        $conduct = $this->postJson($this->inspectionRoute('conduct', ['id' => $inspectionId]), [
            'findings' => 'Initial field findings',
            'checklist_results' => [
                ['item_key' => 'capture_measurements', 'result' => 'pass', 'notes' => 'Measurements recorded'],
                ['item_key' => 'record_nonconformances', 'result' => 'fail', 'notes' => 'One crack observed'],
            ],
        ], $this->authHeaders($actor));

        $conduct->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.generated_checklist.items.0.result', 'pass')
            ->assertJsonPath('data.generated_checklist.items.1.result', 'fail');

        $this->assertDatabaseHas('qc_inspections', [
            'id' => $inspectionId,
            'tenant_id' => (string) $tenant->id,
            'work_instance_step_id' => (string) $inspectionStep->id,
        ]);

        $this->assertSame(2, WorkInstanceFieldValue::query()
            ->where('tenant_id', (string) $tenant->id)
            ->where('work_instance_step_id', (string) $inspectionStep->id)
            ->count());

        $show = $this->getJson($this->inspectionRoute('show', ['id' => $inspectionId]), $this->authHeaders($actor));
        $show->assertOk()
            ->assertJsonPath('data.generated_checklist.items.0.item_key', 'capture_measurements')
            ->assertJsonPath('data.generated_checklist.items.1.result', 'fail');

        $complete = $this->postJson($this->inspectionRoute('complete', ['id' => $inspectionId]), [
            'findings' => 'Final review complete',
            'recommendations' => 'Accepted with closeout note',
            'checklist_results' => [
                ['item_key' => 'capture_measurements', 'result' => 'pass', 'notes' => 'Closed'],
                ['item_key' => 'record_nonconformances', 'result' => 'pass', 'notes' => 'Corrected'],
            ],
        ], $this->authHeaders($actor));

        $complete->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.generated_checklist.items.1.result', 'pass');

        $inspectionStep->refresh();
        $this->assertSame('completed', $inspectionStep->status);

        $inspection = QcInspection::query()->findOrFail($inspectionId);
        $this->assertSame((string) $inspectionStep->id, (string) $inspection->work_instance_step_id);
    }

    public function test_inspection_create_rbac_is_enforced(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tenant = Tenant::query()->orderBy('created_at')->firstOrFail();
        $actor = $this->createActorWithPermissions($tenant, ['inspection.view']);
        $project = Project::factory()->create([
            'tenant_id' => (string) $tenant->id,
            'created_by' => (string) $actor->id,
            'pm_id' => (string) $actor->id,
        ]);
        $plan = QcPlan::factory()->create([
            'tenant_id' => (string) $tenant->id,
            'project_id' => (string) $project->id,
            'created_by' => (string) $actor->id,
            'checklist_items' => [],
        ]);

        $this->postJson($this->inspectionRoute('store'), [
            'qc_plan_id' => (string) $plan->id,
            'title' => 'Forbidden inspection',
            'inspection_date' => now()->addDay()->toDateString(),
            'inspector_id' => (string) $actor->id,
        ], $this->authHeaders($actor))->assertStatus(403);
    }

    public function test_inspection_create_rejects_foreign_tenant_generated_checklist_step(): void
    {
        // GAP-051 (classification B — pre-existing false-green exposed by GAP-051):
        // this test issues two sequential real Bearer requests (actorB via applyB, then
        // actorA for the inspection-store call) using hand-rolled per-call tokens, with no
        // guard reset between them. At Gate-2 base, Laravel's sanctum guard instance cached
        // actorB from the applyB call and was never reset before the actorA-headed request,
        // so the "actorA" request actually executed as actorB (proven via disposable
        // diagnostic: Auth::guard('sanctum')->id() was actorB's id both before AND after the
        // inspection-store dispatch, despite carrying an actorA Bearer token/header). The
        // resulting 403 TENANT_INVALID ("X-Tenant-ID does not match authenticated user") was
        // therefore a false-green artifact of stale cached identity, not real cross-tenant
        // checklist-step rejection. GAP-051's Layer A/B force genuine per-request
        // authentication, so this request now genuinely executes as actorA (confirmed:
        // candidate reaches tenant-scoped QC-plan/step validation instead of bouncing off
        // TenantIsolationMiddleware, which would only 403 on a real tenant mismatch — actorA's
        // own tenant matches the X-Tenant-ID header here). The real production contract for a
        // foreign-tenant work_instance_step_id is a 422 validation rejection at the QC-plan/
        // step compatibility boundary, not a 403 — proven below.
        $this->seed(DatabaseSeeder::class);

        $tenantA = Tenant::query()->orderBy('created_at')->firstOrFail();
        $tenantB = Tenant::query()->orderBy('created_at')->skip(1)->firstOrFail();

        $actorA = $this->createActorWithPermissions($tenantA, [
            'template.view',
            'template.apply', 'task.create' /* O-17 fixture: applying creates tasks */, 'task.assign' /* O-17j fixture: applying writes assignment rows */,
            'inspection.create',
            'inspection.view',
            'inspection.conduct',
            'inspection.complete',
        ]);
        $actorB = $this->createActorWithPermissions($tenantB, ['template.view', 'template.apply', 'task.create' /* O-17 fixture: applying creates tasks */, 'task.assign' /* O-17j fixture: applying writes assignment rows */]);

        $projectA = Project::factory()->create([
            'tenant_id' => (string) $tenantA->id,
            'created_by' => (string) $actorA->id,
            'pm_id' => (string) $actorA->id,
        ]);
        $planA = QcPlan::factory()->create([
            'tenant_id' => (string) $tenantA->id,
            'project_id' => (string) $projectA->id,
            'created_by' => (string) $actorA->id,
            'checklist_items' => [],
        ]);

        $projectB = Project::factory()->create([
            'tenant_id' => (string) $tenantB->id,
            'created_by' => (string) $actorB->id,
            'pm_id' => (string) $actorB->id,
        ]);

        $templateB = WorkTemplate::query()
            ->where('tenant_id', (string) $tenantB->id)
            ->where('code', 'WT-BL-INSPECTION')
            ->firstOrFail();

        $applyB = $this->postJson($this->projectApplyTemplateRoute((string) $projectB->id), [
            'work_template_id' => (string) $templateB->id,
        ], $this->authHeaders($actorB))->assertCreated();

        $foreignStep = WorkInstanceStep::query()
            ->where('work_instance_id', (string) $applyB->json('data.id'))
            ->where('step_key', 'perform-inspection')
            ->firstOrFail();

        $response = $this->postJson($this->inspectionRoute('store'), [
            'qc_plan_id' => (string) $planA->id,
            'title' => 'Foreign linked inspection',
            'inspection_date' => now()->addDay()->toDateString(),
            'inspector_id' => (string) $actorA->id,
            'work_instance_step_id' => (string) $foreignStep->id,
        ], $this->authHeaders($actorA));

        // Real production contract: genuine actorA authentication reaches the QC-plan/step
        // compatibility boundary, which rejects the foreign-tenant checklist step as a
        // validation error (the step belongs to tenant B's work instance, not tenant A's QC
        // plan) rather than a 403 tenant-identity mismatch.
        $response->assertStatus(422);
        $response->assertJsonPath('error.code', 'E422.VALIDATION');
        $response->assertJsonPath('error.message', 'Inspection checklist instance not available for this QC plan');

        $this->assertDatabaseMissing('qc_inspections', [
            'tenant_id' => (string) $tenantA->id,
            'title' => 'Foreign linked inspection',
        ]);
    }

    private function authHeaders(User $user): array
    {
        $token = $user->createToken('inspection-template-runtime')->plainTextToken;

        return [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-Tenant-ID' => (string) $user->tenant_id,
            'Authorization' => 'Bearer ' . $token,
        ];
    }

    /**
     * @param array<int, string> $permissions
     */
    private function createActorWithPermissions(Tenant $tenant, array $permissions): User
    {
        $user = User::factory()->create([
            'tenant_id' => (string) $tenant->id,
            'is_active' => true,
        ]);

        $role = Role::query()->create([
            'name' => 'inspection-template-runtime-' . Str::lower(Str::random(8)),
            'scope' => Role::SCOPE_SYSTEM,
            'description' => 'Inspection template runtime test role',
            'allow_override' => false,
            'is_active' => true,
        ]);

        $permissionIds = Permission::query()
            ->whereIn('code', $permissions)
            ->orWhereIn('name', $permissions)
            ->pluck('id')
            ->values()
            ->all();

        $this->assertCount(count($permissions), $permissionIds, 'Expected canonical permissions to exist after DatabaseSeeder.');

        $role->permissions()->sync($permissionIds);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    private function projectApplyTemplateRoute(string $projectId): string
    {
        return route('api.zena.projects.apply-template', ['id' => $projectId], false);
    }

    private function inspectionRoute(string $name, array $parameters = []): string
    {
        return route('api.zena.inspections.' . $name, $parameters, false);
    }
}
