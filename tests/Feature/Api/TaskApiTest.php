<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Tests\TestCase;
use Tests\Traits\AuthenticationTestTrait;
use Tests\Traits\DatabaseTrait;
use Tests\Traits\RouteNameTrait;

/**
 * Feature tests cho Task API endpoints.
 */
class TaskApiTest extends TestCase
{
    use DatabaseTrait;
    use AuthenticationTestTrait;
    use RouteNameTrait;

    protected User $user;

    protected string $tenantId;

    protected function setUp(): void
    {
        parent::setUp();

        // OWN-2026-024 S0.20 fixture: the task API follows the task page (VisibleTaskScope), which needs project.view and a project the user leads or takes part in.
        $this->apiActingAsTenantAdmin([], null, ['task.create', 'task.view', 'task.update', 'project.view']); // OWN-2026-024 H3: + task.view/task.update route codes (bypass removed). S4c fixture: task creation requires the canonical task.create permission (the route gate is stubbed in this suite)
        $this->user = $this->apiFeatureUser;
        $this->tenantId = $this->apiFeatureTenant->id;
    }

    /**
     * Test get tasks for project.
     */
    public function test_can_get_tasks_for_project(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenantId,
            'pm_id' => $this->user->id, // OWN-2026-024 S0.20 fixture (see setUp)
        ]);

        // Tạo tasks cho project
        Task::factory()->count(5)->create([
            'project_id' => $project->id,
            'tenant_id' => $this->tenantId,
        ]);

        $response = $this->apiGet($this->zena('tasks.index', query: ['project_id' => $project->id]));

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'status',
                    'data' => [
                        '*' => [
                            'id',
                            'project_id',
                            'name',
                            'start_date',
                            'end_date',
                            'status',
                            'dependencies_json',
                        ],
                    ],
                ]);

        // Verify trả về tasks
        $this->assertCount(5, $response->json('data'));
    }

    /**
     * Test create task with dependencies.
     */
    public function test_can_create_task_with_dependencies(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenantId,
            'pm_id' => $this->apiFeatureUser->id, // O-17 fixture (UAT-RECOVERY 06): the creator is the project's PM
        ]);

        // Tạo prerequisite tasks
        $task1 = Task::factory()->create(['project_id' => $project->id, 'tenant_id' => $this->tenantId]);
        $task2 = Task::factory()->create(['project_id' => $project->id, 'tenant_id' => $this->tenantId]);

        $taskData = [
            'name' => 'Dependent Task',
            'title' => 'Dependent Task',
            'start_date' => now()->addDays(5)->format('Y-m-d'),
            'end_date' => now()->addDays(10)->format('Y-m-d'),
            'status' => 'pending',
            'project_id' => $project->id,
            'dependencies' => [$task1->id, $task2->id],
        ];

        $response = $this->apiPost($this->zena('tasks.store'), $taskData);

        $response->assertStatus(201)
                ->assertJson([
                    'status' => 'success',
                    'data' => [
                        'name' => 'Dependent Task',
                        'project_id' => $project->id,
                        'dependencies_json' => [$task1->id, $task2->id],
                    ],
                ]);
    }

    /**
     * Test task status update.
     */
    public function test_can_update_task_status(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenantId,
        ]);

        $task = Task::factory()->create([
            'project_id' => $project->id,
            'assignee_id' => $this->user->id, // S4/O-14: acting user is the task's assignee (legitimate ownership relation)
            'status' => 'pending',
            'tenant_id' => $this->tenantId,
        ]);

        $updateData = [
            'status' => 'in_progress',
        ];

        $response = $this->apiPut($this->zena('tasks.update', ['id' => $task->id]), $updateData);

        $response->assertStatus(200)
                ->assertJson([
                    'status' => 'success',
                    'data' => [
                        'status' => 'in_progress',
                    ],
                ]);

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'in_progress',
        ]);
    }

    public function test_cross_tenant_task_show_returns_not_found(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenantId,
        ]);

        $task = Task::factory()->create([
            'project_id' => $project->id,
            'tenant_id' => $this->tenantId,
        ]);

        $tenantB = Tenant::factory()->create();
        $userB = $this->createTenantUser($tenantB, [], null, ['task.view']);
        $tokenB = $this->apiLoginToken($userB, $tenantB);

        $response = $this->withHeaders($this->authHeadersForUser($userB, $tokenB))
            ->getJson($this->zena('tasks.show', ['id' => $task->id]));

        $response->assertStatus(404)
            ->assertJsonFragment([
                'message' => 'Task not found',
            ]);
    }

    public function test_cross_tenant_task_update_returns_not_found(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenantId,
        ]);

        $task = Task::factory()->create([
            'project_id' => $project->id,
            'tenant_id' => $this->tenantId,
        ]);

        $tenantB = Tenant::factory()->create();
        $userB = $this->createTenantUser($tenantB, [], null, ['task.update']);
        $tokenB = $this->apiLoginToken($userB, $tenantB);

        $response = $this->withHeaders($this->authHeadersForUser($userB, $tokenB))
            ->putJson($this->zena('tasks.update', ['id' => $task->id]), [
                'name' => 'Cross tenant update',
            ]);

        $response->assertStatus(404)
            ->assertJsonFragment([
                'message' => 'Task not found',
            ]);
    }

    public function test_cross_tenant_task_destroy_returns_not_found(): void
    {
        $project = Project::factory()->create([
            'tenant_id' => $this->tenantId,
        ]);

        $task = Task::factory()->create([
            'project_id' => $project->id,
            'tenant_id' => $this->tenantId,
        ]);

        $tenantB = Tenant::factory()->create();
        $userB = $this->createTenantUser($tenantB, [], null, ['task.delete']);
        $tokenB = $this->apiLoginToken($userB, $tenantB);

        $response = $this->withHeaders($this->authHeadersForUser($userB, $tokenB))
            ->deleteJson($this->zena('tasks.destroy', ['id' => $task->id]));

        $response->assertStatus(404)
            ->assertJsonFragment([
                'message' => 'Task not found',
            ]);
    }
}
