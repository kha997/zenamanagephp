<?php

namespace Tests\Feature\Api;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskDependency;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;
use Tests\Traits\AuthenticationTestTrait;
use Tests\Traits\RouteNameTrait;

class TaskDependenciesTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;
    use AuthenticationTestTrait;
    use RouteNameTrait;

    protected User $user;

    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        // OWN-2026-024 H3 fixture: the super_admin role-name bypass is gone; grant exactly the codes these routes are gated on.
        $this->apiActingAsTenantAdmin([], null, ['task.dependencies.view', 'task.dependencies.add', 'task.dependencies.remove', 'task.update-status']);
        $this->user = $this->apiFeatureUser;
        $this->project = Project::factory()->create([
            'created_by' => $this->user->id,
            'tenant_id' => $this->apiFeatureTenant->id,
        ]);
    }

    /**
     * Test adding task dependency.
     */
    public function test_can_add_task_dependency()
    {
        $task1 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task2 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $response = $this->apiPost($this->zena('tasks.add-dependency', ['id' => $task1->id]), [
            'dependency_id' => $task2->id,
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'status',
                    'data' => [
                        'id',
                        'dependencies',
                    ],
                ])
                ->assertJsonCount(1, 'data.dependencies')
                ->assertJsonPath('data.dependencies.0.id', $task2->id);

        $this->assertDatabaseHas('task_dependencies', [
            'tenant_id' => $this->project->tenant_id,
            'task_id' => $task1->id,
            'dependency_id' => $task2->id,
        ]);
    }

    /**
     * Test removing task dependency.
     */
    public function test_can_remove_task_dependency()
    {
        $task1 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task2 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $this->createTaskDependencyRecord($task1, $task2);

        $response = $this->withHeaders($this->resolveApiHeaders())
                ->deleteJson($this->zena('tasks.remove-dependency', ['id' => $task1->id, 'dependencyId' => $task2->id]), [
                    'dependency_id' => $task2->id,
                ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'status',
                    'data' => [
                        'id',
                        'dependencies',
                    ],
                ])
                ->assertJsonPath('data.dependencies', []);

        $this->assertDatabaseMissing('task_dependencies', [
            'tenant_id' => $this->project->tenant_id,
            'task_id' => $task1->id,
            'dependency_id' => $task2->id,
        ]);
    }

    /**
     * Test circular dependency prevention.
     */
    public function test_prevents_circular_dependency()
    {
        $task1 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task2 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $this->createTaskDependencyRecord($task2, $task1);

        // Try to create circular dependency: task1 -> task2 -> task1
        $response = $this->apiPost($this->zena('tasks.add-dependency', ['id' => $task1->id]), [
            'dependency_id' => $task2->id,
        ]);

        $response->assertStatus(400);

        $this->assertStringContainsString('circular dependency', strtolower($response->getContent()));
    }

    /**
     * Test self-dependency prevention.
     */
    public function test_prevents_self_dependency()
    {
        $task = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $response = $this->apiPost($this->zena('tasks.add-dependency', ['id' => $task->id]), [
            'dependency_id' => $task->id,
        ]);

        $response->assertStatus(400);

        $this->assertStringContainsString('cannot depend on itself', strtolower($response->getContent()));
    }

    /**
     * Test complex circular dependency prevention.
     */
    public function test_prevents_complex_circular_dependency()
    {
        $task1 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task2 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task3 = Task::factory()->create([
            'assignee_id' => $this->user->id, // S4b/O-10,O-13: acting user is the task's assignee (legitimate ownership relation),
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $this->createTaskDependencyRecord($task2, $task1);
        $this->createTaskDependencyRecord($task3, $task2);

        // Try to create circular dependency: task1 -> task2 -> task3 -> task1
        $response = $this->apiPost($this->zena('tasks.add-dependency', ['id' => $task3->id]), [
            'dependency_id' => $task1->id,
        ]);

        $response->assertStatus(400);

        $this->assertStringContainsString('circular dependency', strtolower($response->getContent()));
    }

    /**
     * Test task status update with dependencies.
     */
    public function test_task_status_update_with_dependencies()
    {
        $task1 = Task::factory()->create([
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'assignee_id' => $this->user->id, // S4/O-14: acting user is the task's assignee (legitimate ownership relation)
            'status' => 'todo',
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task2 = Task::factory()->create([
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'assignee_id' => $this->user->id, // S4/O-14: acting user is the task's assignee (legitimate ownership relation)
            'status' => 'todo',
            'tenant_id' => $this->project->tenant_id,
        ]);

        $this->createTaskDependencyRecord($task2, $task1);

        // Update task1 to completed
        $response = $this->apiPatch($this->zena('tasks.update-status', ['id' => $task1->id]), [
            'status' => 'done',
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('tasks', [
            'id' => $task1->id,
            'status' => 'done',
        ]);

        // Now task2 should be able to start
        $response = $this->apiPatch($this->zena('tasks.update-status', ['id' => $task2->id]), [
            'status' => 'in_progress',
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('tasks', [
            'id' => $task2->id,
            'status' => 'in_progress',
        ]);
    }

    /**
     * Test getting task dependencies.
     */
    public function test_can_get_task_dependencies()
    {
        $task1 = Task::factory()->create([
            'assignee_id' => $this->user->id, // OWN-2026-024 S0.27: only dependencies the user may see are listed
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task2 = Task::factory()->create([
            'assignee_id' => $this->user->id, // OWN-2026-024 S0.27: only dependencies the user may see are listed
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $task3 = Task::factory()->create([
            // OWN-2026-024 S0.16: a task's dependency list is now read only by someone who may see the task (VisibleTaskScope);
            // the acting user is the task's assignee, the same ownership relation the other tests here use.
            'assignee_id' => $this->user->id,
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $this->createTaskDependencyRecord($task3, $task1);
        $this->createTaskDependencyRecord($task3, $task2);

        $response = $this->apiGet($this->zena('tasks.dependencies', ['id' => $task3->id]));

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'status',
                    'data',
                ]);

        $dependencies = $response->json('data');
        $dependencyIds = array_column($dependencies, 'id');

        $this->assertCount(2, $dependencyIds);
        $this->assertContains($task1->id, $dependencyIds);
        $this->assertContains($task2->id, $dependencyIds);
    }

    /**
     * Test dependency validation.
     */
    public function test_dependency_validation()
    {
        $task = Task::factory()->create([
            // OWN-2026-024 S0.16: the task is checked before the body, so the acting user must be able to see it (its assignee).
            'assignee_id' => $this->user->id,
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        // Test with non-existent task
        $response = $this->apiPost($this->zena('tasks.add-dependency', ['id' => $task->id]), [
            'dependency_id' => 'non-existent-id',
        ]);

        $response->assertStatus(422)
                ->assertJsonValidationErrors(['dependency_id'], 'error.details.data');
    }

    /**
     * Test unauthorized access.
     */
    public function test_unauthorized_access_returns_401()
    {
        $task = Task::factory()->create([
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
        ]);

        $response = $this->postJson($this->zena('tasks.add-dependency', ['id' => $task->id]), [
            'dependency_id' => 'some-id',
        ]);

        $response->assertStatus(401);
    }

    public function test_cross_tenant_add_dependency_returns_not_found(): void
    {
        $task = Task::factory()->create([
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $dependency = Task::factory()->create([
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'tenant_id' => $this->project->tenant_id,
        ]);

        $tenantB = Tenant::factory()->create();
        $userB = $this->createTenantUser($tenantB, [], null, ['task.dependencies.add']);
        $tokenB = $this->apiLoginToken($userB, $tenantB);

        $response = $this->withHeaders($this->authHeadersForUser($userB, $tokenB))
            ->postJson($this->zena('tasks.add-dependency', ['id' => $task->id]), [
                'dependency_id' => $dependency->id,
            ]);

        $response->assertStatus(404)
            ->assertJsonFragment([
                'message' => 'Task not found',
            ]);
    }

    private function createTaskDependencyRecord(Task $task, Task $dependency): TaskDependency
    {
        return \Database\Factories\TaskDependencyFactory::new()->create([
            'tenant_id' => $this->project->tenant_id,
            'task_id' => $task->id,
            'dependency_id' => $dependency->id,
        ]);
    }
}
