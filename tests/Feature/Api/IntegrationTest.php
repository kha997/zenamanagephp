<?php

namespace Tests\Feature\Api;

use App\Models\ChangeRequest;
use App\Models\Notification;
use App\Models\Project;
use App\Models\Rfi;
use App\Models\Submittal;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tests\Traits\AuthenticationTestTrait;
use Tests\Traits\RouteNameTrait;

class IntegrationTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;
    use AuthenticationTestTrait;
    use RouteNameTrait;

    protected User $user;

    protected Project $project;

    protected Project $appProject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->apiActingAsTenantAdmin([], null, ['task.create', 'change-request.apply', 'rfi.create', 'rfi.assign', 'submittal.review', 'change-request.submit', 'task.dependencies.add', 'document.create', 'notification.read', 'change-request.create', 'change-request.approve', 'rfi.respond', 'task.update-status', 'document.update', 'notification.stats', 'notification.create', 'rfi.close', 'document.view']); // OWN-2026-024 H3 fixture: explicit route codes instead of the removed super_admin bypass // O-17/CB-4 fixture (UAT-RECOVERY 06): canonical change-request.apply; S4c fixture: task creation requires the canonical task.create permission (the route gate is stubbed in this suite)
        $this->user = $this->apiFeatureUser;
        $this->grantAdditionalPermissions($this->user, [
            'submittal.create', 'submittal.view', 'submittal.submit', 'submittal.approve', 'submittal.reject',
            // OWN-2026-024 S0.42 fixture: the company Owner, who sees every project of the company.
            \App\Support\Rbac\RbacProtection::OWNER_AUTHORITY_CODE,
        ]);
        $this->project = Project::factory()->create([
            'created_by' => $this->user->id,
            'tenant_id' => $this->user->tenant_id,
        ]);

        $this->appProject = Project::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'created_by' => $this->user->id,
        ]);

        Storage::fake('local');
    }

    /**
     * Test complete project workflow.
     */
    public function test_complete_project_workflow()
    {
        // 1. Create project
        $projectData = [
            'name' => 'Integration Test Project',
            'description' => 'Test project for integration testing',
            'status' => 'planning',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
            'budget' => 1000000,
            'client_name' => 'Test Client',
            'location' => 'Test Location',
        ];

        $response = $this->apiPost($this->zena('projects.store'), $projectData);

        $response->assertStatus(201);
        $project = $response->json('data');
        // O-17 fixture (UAT-RECOVERY 06): creating tasks needs PM or participation; the creator becomes the project's PM.
        \Illuminate\Support\Facades\DB::table('projects')->where('id', $project['id'])->update(['pm_id' => $this->user->id]);

        // 2. Create tasks
        $taskData = [
            'project_id' => $project['id'],
            'name' => 'Integration Test Task',
            'title' => 'Integration Test Task',
            'description' => 'Test task for integration testing',
            'status' => 'pending',
            'priority' => 'high',
            'start_date' => '2024-01-01',
            'end_date' => '2024-01-31',
        ];

        $response = $this->apiPost($this->zena('tasks.store'), $taskData);

        $response->assertStatus(201);
        $task = $response->json('data');

        // 3. Create RFI
        $rfiData = [
            'project_id' => $project['id'],
            'title' => 'Integration Test RFI',
            'description' => 'Test RFI for integration testing',
            'rfi_number' => 'RFI-001',
            'priority' => 'medium',
            'location' => 'Building A',
        ];

        $response = $this->apiPost($this->zena('rfis.store'), $rfiData);

        $response->assertStatus(201);
        $rfi = $response->json('data');

        // 4. Create Submittal
        $submittalData = [
            'project_id' => $project['id'],
            'title' => 'Integration Test Submittal',
            'description' => 'Test submittal for integration testing',
            'submittal_number' => 'SUB-001',
            'submittal_type' => 'shop_drawing',
            'specification_section' => 'Section 1',
        ];

        $response = $this->apiPost($this->zena('submittals.store'), $submittalData);

        $response->assertStatus(201);
        $submittal = $response->json('data');

        // 5. Create Change Request
        $changeRequestData = [
            'project_id' => $project['id'],
            'title' => 'Integration Test Change Request',
            'description' => 'Test change request for integration testing',
            'change_number' => 'CR-001',
            'change_type' => 'scope',
            'impact_analysis' => 'Integration workflow requires this change to proceed',
            'justification' => 'Required for project success',
            'cost_impact' => 50000,
            'schedule_impact_days' => 10,
            'priority' => 'high',
        ];

        $response = $this->apiPost($this->zena('change-requests.store'), $changeRequestData);

        $response->assertStatus(201);
        $changeRequest = $response->json('data');

        // 6. Upload Document
        $file = UploadedFile::fake()->createWithContent(
            'integration-test.pdf',
            "%PDF-1.4\n%âãÏÓ\nIntegration test document for workflow Phoenix.\n"
        );
        $documentData = [
            'project_id' => $this->appProject->id,
            'title' => 'Integration Test Document',
            'description' => 'Test document for integration testing',
            'document_type' => 'drawing',
            'file' => $file,
        ];

        $response = $this->apiPost($this->zena('documents.store'), $documentData);

        $response->assertStatus(201);
        $document = $response->json('data');

        // 7. Create Notification
        $notificationData = [
            'user_id' => $this->user->id,
            'type' => 'task_assigned',
            'title' => 'Integration Test Notification',
            'message' => 'Test notification for integration testing',
            'priority' => 'normal',
        ];

        $response = $this->apiPost($this->zena('notifications.store'), $notificationData);

        $response->assertStatus(201);
        $notification = $response->json('data');

        // Verify all entities were created
        $this->assertDatabaseHas('projects', ['id' => $project['id']]);
        $this->assertDatabaseHas('tasks', ['id' => $task['id']]);
        $this->assertDatabaseHas('rfis', ['id' => $rfi['id']]);
        $this->assertDatabaseHas('submittals', ['id' => $submittal['id']]);
        $this->assertDatabaseHas('change_requests', ['id' => $changeRequest['id']]);
        $this->assertDatabaseHas('documents', ['id' => $document['id']]);
        $this->assertDatabaseHas('notifications', ['id' => $notification['id']]);
    }

    /**
     * Test RFI workflow integration.
     */
    public function test_rfi_workflow_integration()
    {
        // Create RFI
        $rfi = Rfi::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'status' => 'pending',
        ]);

        // Assign RFI
        $response = $this->apiPost($this->zena('rfis.assign', ['id' => $rfi->id]), [
            'assigned_to' => $this->user->id,
            'assignment_notes' => 'Please review this RFI',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('rfis', [
            'id' => $rfi->id,
            'status' => 'in_progress',
        ]);

        // Respond to RFI
        $response = $this->apiPost($this->zena('rfis.respond', ['id' => $rfi->id]), [
            'response' => 'This is the response to the RFI',
            'response_notes' => 'Additional notes',
            'status' => 'answered',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('rfis', [
            'id' => $rfi->id,
            'status' => 'answered',
        ]);

        // Close RFI
        $response = $this->apiPost($this->zena('rfis.close', ['id' => $rfi->id]));

        $response->assertStatus(200);
        $this->assertDatabaseHas('rfis', [
            'id' => $rfi->id,
            'status' => 'closed',
        ]);
    }

    /**
     * Test Submittal workflow integration.
     */
    public function test_submittal_workflow_integration()
    {
        // Create Submittal
        $submittal = Submittal::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'status' => 'draft',
        ]);

        // Submit Submittal
        $response = $this->apiPost($this->zena('submittals.submit', ['id' => $submittal->id]));

        $response->assertStatus(200);
        $this->assertDatabaseHas('submittals', [
            'id' => $submittal->id,
            'status' => 'submitted',
        ]);

        // Review Submittal
        $response = $this->apiPost($this->zena('submittals.review', ['id' => $submittal->id]), [
            'review_notes' => 'This submittal looks good',
            'status' => 'approved',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('submittals', [
            'id' => $submittal->id,
            'status' => 'approved',
        ]);
    }

    /**
     * Test Change Request workflow integration.
     */
    public function test_change_request_workflow_integration()
    {
        // O-17i fixture (UAT-RECOVERY 06): apply creates a task, so the applier must be the project's PM or a participant.
        $this->project->forceFill(['pm_id' => $this->user->id])->save();

        // Create Change Request
        $changeRequest = ChangeRequest::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'project_id' => $this->project->id,
            'requested_by' => $this->user->id,
            'status' => 'draft',
        ]);

        // Submit Change Request
        $response = $this->apiPost($this->zena('change-requests.submit', ['id' => $changeRequest->id]));

        $response->assertStatus(200);
        $this->assertDatabaseHas('change_requests', [
            'id' => $changeRequest->id,
            'status' => 'submitted',
        ]);

        // Approve Change Request
        $response = $this->apiPost($this->zena('change-requests.approve', ['id' => $changeRequest->id]), [
            'approved_cost' => 75000,
            'approved_schedule_days' => 0,
            'approval_comments' => 'Approved with modifications',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('change_requests', [
            'id' => $changeRequest->id,
            'status' => 'approved',
        ]);

        // Implement Change Request
        $response = $this->apiPost($this->zena('change-requests.apply', ['id' => $changeRequest->id]), [
            'implementation_notes' => 'Change has been implemented successfully',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('change_requests', [
            'id' => $changeRequest->id,
            'status' => 'implemented',
        ]);
    }

    /**
     * Test Task Dependencies integration.
     */
    public function test_task_dependencies_integration()
    {
        // Create tasks
        $task1 = Task::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'assignee_id' => $this->user->id, // S4/O-14: acting user is the task's assignee (legitimate ownership relation)
            'status' => 'pending',
        ]);

        $task2 = Task::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
            'assignee_id' => $this->user->id, // S4/O-14: acting user is the task's assignee (legitimate ownership relation)
            'status' => 'pending',
        ]);

        // Add dependency
        $response = $this->apiPost($this->zena('tasks.add-dependency', ['id' => $task2->id]), [
            'dependency_id' => $task1->id,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('task_dependencies', [
            'task_id' => $task2->id,
            'dependency_id' => $task1->id,
            'tenant_id' => $this->user->tenant_id,
        ]);

        // Complete task1
        $response = $this->apiPatch($this->zena('tasks.update-status', ['id' => $task1->id]), [
            'status' => 'done',
        ]);

        $response->assertStatus(200);

        // Start task2
        $response = $this->apiPatch($this->zena('tasks.update-status', ['id' => $task2->id]), [
            'status' => 'in_progress',
        ]);

        $response->assertStatus(200);
    }

    /**
     * Test Document Versioning integration.
     */
    public function test_document_versioning_integration()
    {
        // Create document
        $file = UploadedFile::fake()->createWithContent(
            'original-document.pdf',
            "%PDF-1.4\n%Original integration test document.\n"
        );
        $documentData = [
            'project_id' => $this->appProject->id,
            'title' => 'Original Document',
            'description' => 'Original document description',
            'document_type' => 'drawing',
            'file' => $file,
        ];

        $response = $this->apiPost($this->zena('documents.store'), $documentData);

        $response->assertStatus(201);
        $document = $response->json('data');

        // Create version
        $newFile = UploadedFile::fake()->createWithContent(
            'updated-document.pdf',
            "%PDF-1.4\n%Updated version content for integration test.\n"
        );
        $response = $this->apiPost($this->namedRoute('v1.documents.versions.store', ['id' => $document['id']]), [
            'file' => $newFile,
            'version' => 2,
            'change_notes' => 'Updated with new specifications',
        ]);

        $response->assertStatus(201);
        $version = $response->json('data');

        // Get versions
        $response = $this->apiGet($this->namedRoute('v1.documents.versions.index', ['id' => $document['id']]));

        $response->assertStatus(200);
        $versions = $response->json('data');
        $this->assertCount(2, $versions);
    }

    /**
     * Test Notification integration.
     */
    public function test_notification_integration()
    {
        // Create notification
        $notification = Notification::factory()->create([
            'user_id' => $this->user->id,
            'tenant_id' => $this->user->tenant_id,
        ]);

        // Mark as read
        $response = $this->apiPut($this->zena('notifications.mark-read', ['id' => $notification->id]));

        $response->assertStatus(200);
        $notification->refresh();
        $this->assertNotNull($notification->read_at);

        // Get unread count
        $response = $this->apiGet($this->zena('notifications.unread-count'));

        $response->assertStatus(200);
        $this->assertEquals(0, $response->json('data.count'));
    }

    /**
     * Test cross-module data consistency.
     */
    public function test_cross_module_data_consistency()
    {
        // Create project
        $project = Project::factory()->create([
            'created_by' => $this->user->id,
            'tenant_id' => $this->user->tenant_id,
        ]);

        // Create related entities
        $task = Task::factory()->create([
            'project_id' => $project->id,
            'tenant_id' => $this->user->tenant_id,
            'created_by' => $this->user->id,
        ]);

        $rfi = Rfi::factory()->create([
            'project_id' => $project->id,
            'tenant_id' => $this->user->tenant_id,
            'created_by' => $this->user->id,
        ]);

        $submittal = Submittal::factory()->create([
            'project_id' => $project->id,
            'tenant_id' => $this->user->tenant_id,
            'created_by' => $this->user->id,
        ]);

        $changeRequest = ChangeRequest::factory()->create([
            'project_id' => $project->id,
            'tenant_id' => $this->user->tenant_id,
            'requested_by' => $this->user->id,
        ]);

        // Verify all entities reference the same project
        $this->assertEquals($project->id, $task->project_id);
        $this->assertEquals($project->id, $rfi->project_id);
        $this->assertEquals($project->id, $submittal->project_id);
        $this->assertEquals($project->id, $changeRequest->project_id);

        // Verify all entities reference the same user
        $this->assertEquals($this->user->id, $task->created_by);
        $this->assertEquals($this->user->id, $rfi->created_by);
        $this->assertEquals($this->user->id, $submittal->created_by);
        $this->assertEquals($this->user->id, $changeRequest->requested_by);
    }

    /**
     * @param list<string> $permissionNames
     */
    private function grantAdditionalPermissions(User $user, array $permissionNames): void
    {
        foreach ($user->roles as $role) {
            foreach ($permissionNames as $permissionName) {
                $parts = explode('.', $permissionName);
                $permission = \App\Models\Permission::firstOrCreate(
                    ['name' => $permissionName],
                    [
                        'code' => $permissionName,
                        'module' => $parts[0] ?? $permissionName,
                        'action' => $parts[1] ?? '*',
                        'description' => ucfirst(str_replace('.', ' ', $permissionName)),
                    ]
                );

                $role->permissions()->syncWithoutDetaching($permission->id);
            }
        }
    }
}
