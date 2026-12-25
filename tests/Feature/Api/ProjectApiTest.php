<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Component;
use App\Models\Project;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;
use Tests\Traits\AuthenticationTrait;
use Tests\Traits\DatabaseTrait;
use Tests\Traits\JoinsProjects;

/**
 * Feature tests cho Project API endpoints.
 */
class ProjectApiTest extends TestCase
{
    use JoinsProjects;
    use DatabaseTrait;
    use AuthenticationTrait;
    use WithFaker;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->user = $this->createTenantUser($this->tenant, [], null, [
            'project.view', 'project.create', 'project.update', 'project.delete',
        ]);
        $this->apiAs($this->user, $this->tenant);
    }

    /**
     * Test get projects list.
     */
    public function test_can_get_projects_list(): void
    {
        $user = $this->user;

        // Tạo test projects cho tenant của user
        // OWN-2026-024 S0.4: the list shows only projects the user belongs to, so the user leads them.
        Project::factory()->count(3)->create([
            'tenant_id' => $user->tenant_id,
            'pm_id' => $user->id,
        ]);

        // Tạo projects cho tenant khác (không được trả về)
        Project::factory()->count(2)->create();

        $response = $this->getJson('/api/projects');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'status',
                    'data' => [
                        '*' => [
                            'id',
                            'name',
                            'description',
                            'start_date',
                            'end_date',
                            'status',
            'progress',
            'budget_actual',
                        ],
                    ],
                ])
                ->assertJson([
                    'status' => 'success',
                ]);

        // Verify chỉ trả về projects của tenant hiện tại
        $this->assertCount(3, $response->json('data'));
    }

    /**
     * Test create new project.
     */
    public function test_can_create_new_project(): void
    {
        $user = $this->user;

        $projectData = [
            'name' => 'New Test Project',
            'description' => 'Test project description',
            'start_date' => now()->format('Y-m-d'),
            'end_date' => now()->addMonths(6)->format('Y-m-d'),
            'status' => 'planning',
        ];

        $response = $this->postJson('/api/projects', $projectData);

        $response->assertStatus(201)
                ->assertJsonStructure([
                    'status',
                    'data' => [
                        'id',
                        'name',
                        'description',
                        'tenant_id',
                        'status',
                    ],
                ])
                ->assertJson([
                    'status' => 'success',
                    'data' => [
                        'name' => 'New Test Project',
                        'tenant_id' => $user->tenant_id,
                        'status' => 'planning',
                    ],
                ]);

        // Verify project được tạo trong database
        $this->assertDatabaseHas('projects', [
            'name' => 'New Test Project',
            'tenant_id' => $user->tenant_id,
        ]);
    }

    /**
     * Test create project với invalid data.
     */
    public function test_cannot_create_project_with_invalid_data(): void
    {
        $invalidData = [
            'name' => '', // Required field empty
            'start_date' => 'invalid-date',
            'status' => 'invalid-status',
        ];

        $response = $this->postJson('/api/projects', $invalidData);

        $response->assertStatus(422)
                ->assertJsonStructure([
                    'error' => [
                        'id',
                        'code',
                        'message',
                        'details',
                    ],
                ])
                ->assertJson([
                    'error' => [
                        'code' => 'E422.VALIDATION',
                    ],
                ]);
    }

    /**
     * Test get specific project.
     */
    public function test_can_get_specific_project(): void
    {
        $user = $this->user;

        $project = Project::factory()->create([
            'tenant_id' => $user->tenant_id,
            'name' => 'Specific Test Project',
        ]);
        $this->joinProject($project, $user);

        $response = $this->getJson("/api/projects/{$project->id}");

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'status',
                    'data' => [
                        'project' => [
                            'id',
                            'name',
                            'tenant_id',
                        ],
                        'metrics' => [
                            'project_id',
                            'progress',
                            'tasks' => [
                                'total',
                                'completed',
                                'pending',
                            ],
                            'status',
                        ],
                    ],
                ])
                ->assertJsonPath('data.project.id', $project->id)
                ->assertJsonPath('data.project.name', 'Specific Test Project')
                ->assertJsonPath('data.project.tenant_id', $user->tenant_id);
    }

    /**
     * Test cannot access project from different tenant.
     */
    public function test_cannot_access_project_from_different_tenant(): void
    {
        // Tạo project cho tenant khác
        $otherProject = Project::factory()->create();

        $response = $this->getJson("/api/projects/{$otherProject->id}");

        $response->assertStatus(404)
                ->assertJsonStructure([
                    'error' => [
                        'id',
                        'code',
                        'message',
                        'details',
                    ],
                ])
                ->assertJsonPath('error.message', 'Project not found');
    }

    /**
     * Test update project.
     */
    public function test_can_update_project(): void
    {
        $user = $this->user;

        $project = Project::factory()->create([
            'tenant_id' => $user->tenant_id,
            'name' => 'Original Name',
        ]);
        $this->joinProject($project, $this->user); // OWN-2026-024 S0.29: a project is changed by who takes part in it

        $updateData = [
            'name' => 'Updated Project Name',
            'status' => 'active',
            'start_date' => $project->start_date->format('Y-m-d'),
            'end_date' => $project->end_date->format('Y-m-d'),
        ];

        $response = $this->putJson("/api/projects/{$project->id}", $updateData);

        $response->assertStatus(200)
                ->assertJson([
                    'status' => 'success',
                    'data' => [
                        'id' => $project->id,
                        'name' => 'Updated Project Name',
                        'status' => 'active',
                    ],
                ]);

        // Verify database được update
        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'name' => 'Updated Project Name',
            'status' => 'active',
        ]);
    }

    /**
     * Test delete project.
     */
    public function test_can_delete_project(): void
    {
        $user = $this->user;

        $project = Project::factory()->create([
            'tenant_id' => $user->tenant_id,
        ]);
        $this->joinProject($project, $this->user); // OWN-2026-024 S0.29: a project is changed by who takes part in it

        $response = $this->deleteJson("/api/projects/{$project->id}");

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'status',
                    'message',
                    'data',
                ])
                ->assertJson([
                    'status' => 'success',
                    'message' => 'Project deleted successfully',
                    'data' => [],
                ]);

        // Verify project soft deleted
        $this->assertSoftDeleted('projects', ['id' => $project->id]);
    }

    public function test_can_update_project_status(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'status' => Project::STATUS_PLANNING,
        ]);
        $this->joinProject($project, $this->user); // OWN-2026-024 S0.29: a project is changed by who takes part in it

        $response = $this->postJson("/api/projects/{$project->id}/status", [
            'status' => Project::STATUS_ACTIVE,
            'reason' => 'Mobilization approved',
        ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'message' => 'Project status updated successfully',
                'data' => [
                    'id' => $project->id,
                    'status' => Project::STATUS_ACTIVE,
                ],
            ]);

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'status' => Project::STATUS_ACTIVE,
        ]);
    }

    public function test_update_project_status_rejects_invalid_status(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'status' => Project::STATUS_PLANNING,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/status", [
            'status' => 'invalid-status',
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'error' => [
                    'id',
                    'code',
                    'message',
                    'details',
                ],
            ])
            ->assertJsonPath('error.code', 'E422.VALIDATION');

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'status' => Project::STATUS_PLANNING,
        ]);
    }

    public function test_update_project_status_rejects_tenant_mismatch(): void
    {
        $otherTenant = Tenant::factory()->create();
        $project = Project::factory()->create([
            'tenant_id' => $otherTenant->id,
            'status' => Project::STATUS_PLANNING,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/status", [
            'status' => Project::STATUS_ACTIVE,
        ]);

        $response->assertNotFound()
            ->assertJsonPath('error.code', 'E404.NOT_FOUND')
            ->assertJsonPath('error.message', 'Project not found');

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'status' => Project::STATUS_PLANNING,
        ]);
    }

    public function test_update_project_status_rejects_missing_permission(): void
    {
        $userWithoutWritePermission = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $role = Role::firstOrCreate(
            ['name' => 'project-status-readonly'],
            [
                'scope' => Role::SCOPE_SYSTEM,
                'description' => 'Readonly project status test role',
                'is_active' => true,
            ]
        );

        $userWithoutWritePermission->roles()->syncWithoutDetaching([$role->id]);
        $userWithoutWritePermission->systemRoles()->syncWithoutDetaching([$role->id]);

        $this->apiAs($userWithoutWritePermission, $this->tenant);

        $project = Project::factory()->create([
            'tenant_id' => $this->tenant->id,
            'status' => Project::STATUS_PLANNING,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/status", [
            'status' => Project::STATUS_ACTIVE,
        ]);

        $response->assertForbidden()
            // O-9 (UAT-RECOVERY-03b): denial now comes from the route's own rbac:project.update gate.
            ->assertJsonPath('error.code', 'E403.AUTHORIZATION')
            ->assertJsonPath('error.message', 'You do not have permission to access this resource');

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'status' => Project::STATUS_PLANNING,
        ]);
    }

    public function test_recalculate_project_progress_success(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenant->id,
            'progress' => 5.0,
        ]);
        $this->joinProject($project, $this->user); // OWN-2026-024 S0.29: a project is changed by who takes part in it

        $this->createRootComponent($project, [
            'planned_cost' => 100.0,
            'progress_percent' => 25.0,
        ]);
        $this->createRootComponent($project, [
            'planned_cost' => 300.0,
            'progress_percent' => 50.0,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/recalculate-progress");

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'message' => 'Project progress recalculated successfully',
                'data' => [
                    'old_progress' => 5.0,
                ],
            ])
            ->assertJsonPath('data.new_progress', 43.75);

        $this->assertEqualsWithDelta(43.75, (float) $project->fresh()->getAttribute('progress'), 0.001);
    }

    public function test_recalculate_project_progress_rejects_tenant_mismatch(): void
    {
        $otherTenant = Tenant::factory()->create();
        $project = Project::factory()->create([
            'tenant_id' => $otherTenant->id,
            'progress' => 12.0,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/recalculate-progress");

        $response->assertNotFound()
            ->assertJsonPath('error.code', 'E404.NOT_FOUND')
            ->assertJsonPath('error.message', 'Project not found');

        $this->assertSame(12.0, (float) $project->fresh()->getAttribute('progress'));
    }

    public function test_recalculate_project_progress_rejects_missing_permission(): void
    {
        $userWithoutWritePermission = $this->createReadonlyProjectUser();
        $this->apiAs($userWithoutWritePermission, $this->tenant);

        $project = Project::factory()->create([
            'tenant_id' => $this->tenant->id,
            'progress' => 15.0,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/recalculate-progress");

        $response->assertForbidden()
            // O-9 (UAT-RECOVERY-03b): denial now comes from the route's own rbac:project.update gate.
            ->assertJsonPath('error.code', 'E403.AUTHORIZATION')
            ->assertJsonPath('error.message', 'You do not have permission to access this resource');

        $this->assertSame(15.0, (float) $project->fresh()->getAttribute('progress'));
    }

    public function test_recalculate_project_actual_cost_success(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenant->id,
            'budget_actual' => 50.0,
            'actual_cost' => 50.0,
        ]);
        $this->joinProject($project, $this->user); // OWN-2026-024 S0.29: a project is changed by who takes part in it

        $this->createRootComponent($project, [
            'actual_cost' => 125.5,
        ]);
        $this->createRootComponent($project, [
            'actual_cost' => 74.5,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/recalculate-actual-cost");

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'message' => 'Project actual cost recalculated successfully',
                'data' => [
                    'old_actual_cost' => 50.0,
                ],
            ]);

        $this->assertEqualsWithDelta(200.0, (float) $response->json('data.new_actual_cost'), 0.001);

        $freshProject = $project->fresh();
        $this->assertEqualsWithDelta(200.0, (float) $freshProject->getAttribute('budget_actual'), 0.001);
        $this->assertEqualsWithDelta(200.0, (float) $freshProject->getAttribute('actual_cost'), 0.001);
    }

    public function test_recalculate_project_actual_cost_rejects_tenant_mismatch(): void
    {
        $otherTenant = Tenant::factory()->create();
        $project = Project::factory()->create([
            'tenant_id' => $otherTenant->id,
            'budget_actual' => 90.0,
            'actual_cost' => 90.0,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/recalculate-actual-cost");

        $response->assertNotFound()
            ->assertJsonPath('error.code', 'E404.NOT_FOUND')
            ->assertJsonPath('error.message', 'Project not found');

        $this->assertSame(90.0, (float) $project->fresh()->getAttribute('budget_actual'));
    }

    public function test_recalculate_project_actual_cost_rejects_missing_permission(): void
    {
        $userWithoutWritePermission = $this->createReadonlyProjectUser();
        $this->apiAs($userWithoutWritePermission, $this->tenant);

        $project = Project::factory()->create([
            'tenant_id' => $this->tenant->id,
            'budget_actual' => 75.0,
            'actual_cost' => 75.0,
        ]);

        $response = $this->postJson("/api/projects/{$project->id}/recalculate-actual-cost");

        $response->assertForbidden()
            // O-9 (UAT-RECOVERY-03b): denial now comes from the route's own rbac:project.update gate.
            ->assertJsonPath('error.code', 'E403.AUTHORIZATION')
            ->assertJsonPath('error.message', 'You do not have permission to access this resource');

        $this->assertSame(75.0, (float) $project->fresh()->getAttribute('budget_actual'));
    }

    private function createRootComponent(Project $project, array $attributes = []): Component
    {
        return Component::factory()->create(array_merge([
            'project_id' => $project->id,
            'parent_component_id' => null,
            'planned_cost' => 100.0,
            'progress_percent' => 0.0,
            'actual_cost' => 0.0,
        ], $attributes));
    }

    private function createReadonlyProjectUser(): User
    {
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $role = Role::firstOrCreate(
            ['name' => 'project-status-readonly'],
            [
                'scope' => Role::SCOPE_SYSTEM,
                'description' => 'Readonly project status test role',
                'is_active' => true,
            ]
        );

        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->systemRoles()->syncWithoutDetaching([$role->id]);

        return $user;
    }
}
