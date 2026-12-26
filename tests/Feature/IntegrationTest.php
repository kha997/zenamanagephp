<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\SiteTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\AuthenticationTestTrait;

class IntegrationTest extends TestCase
{
    use AuthenticationTestTrait;
    use RefreshDatabase;

    protected User $user;

    protected string $tenantId;

    protected function setUp(): void
    {
        parent::setUp();

        // O-17 / CB-4 fixture (UAT-RECOVERY 06): the default persona's `super_admin` role no longer bypasses task creation;
        // grant the canonical task.create permission explicitly.
        $this->apiActingAsTenantAdmin([], null, ['task.create']);
        // OWN-2026-024 H3: the route code change_request.create (not held by the Owner role, D3) via a test-owned role.
        $this->grantThroughTestRole($this->apiFeatureUser, ['change_request.create']);
        $this->user = $this->apiFeatureUser;
        $this->tenantId = $this->apiFeatureTenant->id;
    }

    /**
     * Test complete project workflow.
     */
    public function test_complete_project_workflow(): void
    {
        // 3. Create project
        $projectResponse = $this->apiPost('/api/v1/projects', [
            'name' => 'Integration Test Project',
            'description' => 'Test project for integration testing',
            'start_date' => SiteTime::today()->format('Y-m-d'),
            'end_date' => SiteTime::today()->addMonths(6)->format('Y-m-d'),
            'status' => 'planning',
            'code' => 'PRJ-' . strtoupper(Str::random(6)),
        ]);
        $projectResponse->assertStatus(201);
        $projectId = $projectResponse->json('data.project.id');
        // O-17 fixture (UAT-RECOVERY 06): creating tasks needs PM or participation; the creator becomes the project's PM.
        \Illuminate\Support\Facades\DB::table('projects')->where('id', $projectId)->update(['pm_id' => $this->user->id]);

        // 4. Create tasks
        $taskResponse = $this->apiPost('/api/v1/tasks', [
            'name' => 'Integration Test Task',
            'description' => 'Test task for integration testing',
            'project_id' => $projectId,
            'start_date' => SiteTime::today()->format('Y-m-d'),
            'end_date' => SiteTime::today()->addWeeks(2)->format('Y-m-d'),
            'status' => 'pending',
        ]);

        $taskResponse->assertStatus(201);
        $taskId = $taskResponse->json('data.task.id');

        // 5. Create change request
        $crResponse = $this->apiPost('/api/v1/change-requests', [
            'title' => 'Integration Test CR',
            'description' => 'Test change request',
            'project_id' => $projectId,
            'impact_days' => 3,
            'impact_cost' => 10000,
        ]);

        $crResponse->assertStatus(201);

        // 6. Verify data integrity
        $this->assertDatabaseHas('projects', ['id' => $projectId]);
        $this->assertDatabaseHas('tasks', ['id' => $taskId]);
        $this->assertDatabaseHas('change_requests', ['project_id' => $projectId]);

        // 7. Test tenant isolation
        $otherTenant = Tenant::factory()->create();
        $otherUser = User::factory()->create([
            'tenant_id' => $otherTenant->id,
            'password' => Hash::make('password'),
            'is_active' => true,
            'role' => 'super_admin',
        ]);

        $robustRole = \App\Models\Role::firstOrCreate(
            ['name' => 'super_admin'],
            ['scope' => 'system', 'description' => 'Super Admin', 'is_active' => true]
        );
        $otherUser->roles()->syncWithoutDetaching($robustRole->id);
        $this->ensureRoleHasTenantPermissions('super_admin');
        $this->ensureRoleHasTenantPermissions('Admin');

        $otherLoginResponse = $this->withHeaders([
            'Accept' => 'application/json',
            'X-Tenant-ID' => (string) $otherTenant->id,
        ])->postJson('/api/auth/login', [
            'email' => $otherUser->email,
            'password' => 'password',
        ]);
        $otherLoginResponse->assertStatus(200);
        $otherToken = $this->extractLoginToken($otherLoginResponse);

        // Other user should not see the project
        $unauthorizedResponse = $this
            ->flushHeaders()
            ->flushSession()
            ->withHeaders([
                'Accept' => 'application/json',
                'X-Tenant-ID' => (string) $otherTenant->id,
                'Authorization' => 'Bearer ' . $otherToken,
            ])
            ->getJson("/api/v1/projects/{$projectId}");

        $unauthorizedResponse->assertStatus(404);
        $unauthorizedResponse->assertJsonStructure([
            'error' => ['id', 'code', 'message', 'details'],
        ]);
        $unauthorizedResponse->assertJsonPath('error.code', 'E404.NOT_FOUND');
    }

    protected function ensureRoleHasTenantPermissions(string $roleName): void
    {
        \App\Models\Role::firstOrCreate(
            ['name' => $roleName],
            [
                'scope' => 'tenant',
                'description' => ucfirst($roleName) . ' tenant role',
                'is_active' => true,
            ]
        );
    }

    protected function extractLoginToken(TestResponse $response): string
    {
        $keys = [
            'data.token',
            'data.access_token',
            'token',
            'access_token',
            'data.plainTextToken',
            'data.data.token',
        ];

        $payload = $response->json();

        foreach ($keys as $key) {
            $value = data_get($payload, $key);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        throw new RuntimeException('Unable to extract login token from response: ' . $response->getContent());
    }
}
