<?php

namespace Tests\Feature\Dashboard;

use App\Contracts\Dashboard\WidgetDataResolver;
use App\Models\DashboardAlert;
use App\Models\DashboardMetric;
use App\Models\DashboardWidget;
use App\Models\Project;
use App\Models\Rfi;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;
use Tests\Traits\AuthenticationTrait;

class DashboardApiTest extends TestCase
{
    use RefreshDatabase;
    use AuthenticationTrait;

    protected $user;

    protected $project;

    protected $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        // Create test tenant
        $this->tenant = \App\Models\Tenant::factory()->create([
            'name' => 'Test Tenant',
            'domain' => 'test.com',
            'is_active' => true,
        ]);

        // Create test user
        $this->user = $this->createTenantUser($this->tenant, [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'role' => 'project_manager',
        ], null, ['project.view']); // OWN-2026-024 DASH-1: project data needs the canonical permission, not users.role

        // Create test project
        $this->project = Project::factory()->create([
            'name' => 'Test Project',
            'description' => 'Test project description',
            'status' => 'active',
            'budget' => 100000,
            'start_date' => now(),
            'end_date' => now()->addMonths(6),
            'tenant_id' => $this->tenant->id,
            'pm_id' => $this->user->id,
        ]);

        // Create test widgets
        $this->createTestWidgets();

        // Create test metrics
        $this->createTestMetrics();

        // Create test data
        $this->createTestData();

        // Authenticate user
        $this->apiAs($this->user, $this->tenant);
    }

    protected function createTestWidgets(): void
    {
        DashboardWidget::create([
            'name' => 'Project Overview',
            'code' => 'project_overview',
            'type' => 'card',
            'category' => 'overview',
            'description' => 'Project overview widget',
            'config' => json_encode(['default_size' => 'large']),
            'permissions' => json_encode(['project_manager', 'site_engineer']),
            'is_active' => true,
            'tenant_id' => $this->tenant->id,
        ]);

        DashboardWidget::create([
            'name' => 'Task Progress',
            'code' => 'task_progress',
            'type' => 'chart',
            'category' => 'tasks',
            'description' => 'Task progress widget',
            'config' => json_encode(['default_size' => 'medium']),
            'permissions' => json_encode(['project_manager', 'site_engineer']),
            'is_active' => true,
            'tenant_id' => $this->tenant->id,
        ]);

        DashboardWidget::create([
            'name' => 'RFI Status',
            'code' => 'rfi_status',
            'type' => 'table',
            'category' => 'communication',
            'description' => 'RFI status widget',
            'config' => json_encode(['default_size' => 'medium']),
            'permissions' => json_encode(['project_manager', 'design_lead']),
            'is_active' => true,
            'tenant_id' => $this->tenant->id,
        ]);
    }

    protected function createTestMetrics(): void
    {
        DashboardMetric::create([
            'name' => 'Project Progress',
            'code' => 'project_progress',
            'description' => 'Overall project progress percentage',
            'unit' => '%',
            'type' => 'gauge',
            'is_active' => true,
            'permissions' => json_encode(['project_manager', 'site_engineer', 'client_rep']),
            'tenant_id' => $this->tenant->id,
        ]);

        DashboardMetric::create([
            'name' => 'Budget Utilization',
            'code' => 'budget_utilization',
            'description' => 'Budget utilization percentage',
            'unit' => '%',
            'type' => 'gauge',
            'is_active' => true,
            'permissions' => json_encode(['project_manager', 'client_rep']),
            'tenant_id' => $this->tenant->id,
        ]);
    }

    protected function createTestData(): void
    {
        // Create test tasks
        Task::create([
            'title' => 'Test Task 1',
            'description' => 'Test task description',
            'status' => 'in_progress',
            'priority' => 'high',
            'due_date' => now()->addDays(7),
            'assigned_to' => $this->user->id,
            'project_id' => $this->project->id,
            'tenant_id' => $this->tenant->id,
        ]);

        Task::create([
            'title' => 'Test Task 2',
            'description' => 'Test task description',
            'status' => 'completed',
            'priority' => 'medium',
            'due_date' => now()->subDays(1),
            'assigned_to' => $this->user->id,
            'project_id' => $this->project->id,
            'tenant_id' => $this->tenant->id,
        ]);

        // Create test RFIs
        RFI::create([
            'title' => 'Test RFI 1',
            'subject' => 'Test RFI 1',
            'description' => 'Test RFI description',
            'status' => 'open',
            'priority' => 'high',
            'question' => 'Test RFI question',
            'rfi_number' => 'RFI-TEST-001',
            'created_by' => $this->user->id,
            'asked_by' => $this->user->id,
            'due_date' => now()->addDays(3),
            'discipline' => 'construction',
            'project_id' => $this->project->id,
            'tenant_id' => $this->tenant->id,
        ]);

        // Create test alerts
        DashboardAlert::create([
            'user_id' => $this->user->id,
            'tenant_id' => $this->tenant->id,
            'message' => 'Test Alert 1',
            'type' => 'info',
            'severity' => 'low',
            'is_read' => false,
            'triggered_at' => now(),
            'context' => json_encode(['project_id' => $this->project->id]),
        ]);
    }

    /** @test */
    public function it_can_get_user_dashboard()
    {
        $response = $this->getJson('/api/v1/dashboard');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'id',
                        'name',
                        'layout',
                        'preferences',
                        'is_default',
                        'created_at',
                        'updated_at',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_available_widgets()
    {
        $response = $this->getJson('/api/v1/dashboard/widgets');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        '*' => [
                            'id',
                            'name',
                            'type',
                            'category',
                            'description',
                            'config',
                            'permissions',
                            'is_active',
                        ],
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_widget_data()
    {
        $widget = DashboardWidget::where('code', 'project_overview')->first();

        $response = $this->getJson("/api/v1/dashboard/widgets/{$widget->id}/data");

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data',
                ]);
    }

    /** @test */
    public function it_can_add_widget_to_dashboard()
    {
        $widget = DashboardWidget::where('code', 'project_overview')->first();

        $response = $this->postJson('/api/v1/dashboard/widgets', [
            'widget_id' => $widget->id,
            'config' => [
                'title' => 'Custom Project Overview',
                'size' => 'large',
            ],
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'widget_instance' => [
                        'id',
                        'widget_id',
                        'type',
                        'title',
                        'size',
                        'position',
                        'config',
                        'is_customizable',
                        'created_at',
                    ],
                ]);
    }

    /** @test */
    public function it_can_remove_widget_from_dashboard()
    {
        // First add a widget
        $widget = DashboardWidget::where('code', 'project_overview')->first();
        $addResponse = $this->postJson('/api/v1/dashboard/widgets', [
            'widget_id' => $widget->id,
        ]);

        $widgetInstanceId = $addResponse->json('data.widget_instance.id');

        // Then remove it
        $response = $this->deleteJson("/api/v1/dashboard/widgets/{$widgetInstanceId}");

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_update_widget_configuration()
    {
        // First add a widget
        $widget = DashboardWidget::where('code', 'project_overview')->first();
        $addResponse = $this->postJson('/api/v1/dashboard/widgets', [
            'widget_id' => $widget->id,
        ]);

        $widgetInstanceId = $addResponse->json('data.widget_instance.id');

        // Update configuration
        $response = $this->putJson("/api/v1/dashboard/widgets/{$widgetInstanceId}/config", [
            'config' => [
                'title' => 'Updated Title',
                'size' => 'extra-large',
            ],
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_update_dashboard_layout()
    {
        // Add multiple widgets first
        $widget1 = DashboardWidget::where('code', 'project_overview')->first();
        $widget2 = DashboardWidget::where('code', 'task_progress')->first();

        $this->postJson('/api/v1/dashboard/widgets', ['widget_id' => $widget1->id]);
        $this->postJson('/api/v1/dashboard/widgets', ['widget_id' => $widget2->id]);

        // Get current dashboard
        $dashboardResponse = $this->getJson('/api/v1/dashboard');
        $layout = $dashboardResponse->json('data.layout');

        // Update layout positions
        $layout[0]['position'] = ['x' => 0, 'y' => 0];
        $layout[1]['position'] = ['x' => 6, 'y' => 0];

        $response = $this->putJson('/api/v1/dashboard/layout', [
            'layout' => $layout,
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_get_user_alerts()
    {
        $response = $this->getJson('/api/v1/dashboard/alerts');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        '*' => [
                            'id',
                            'type',
                            'severity',
                            'message',
                            'is_read',
                            'triggered_at',
                            'context',
                        ],
                    ],
                ]);
    }

    /** @test */
    public function it_can_mark_alert_as_read()
    {
        $alert = DashboardAlert::where('user_id', $this->user->id)->first();

        $response = $this->putJson("/api/v1/dashboard/alerts/{$alert->id}/read");

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_mark_all_alerts_as_read()
    {
        $response = $this->putJson('/api/v1/dashboard/alerts/read-all');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_get_dashboard_metrics()
    {
        $response = $this->getJson('/api/v1/dashboard/metrics');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        '*' => [
                            'id',
                            'code',
                            'name',
                            'category',
                            'unit',
                            'value',
                            'display_config',
                            'recorded_at',
                        ],
                    ],
                ]);
    }

    /** @test */
    public function it_can_save_user_preferences()
    {
        $preferences = [
            'theme' => 'dark',
            'refresh_interval' => 60,
            'compact_mode' => true,
            'show_widget_borders' => false,
        ];

        $response = $this->postJson('/api/v1/dashboard/preferences', [
            'preferences' => $preferences,
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_reset_dashboard_to_default()
    {
        // Add custom widgets first
        $widget = DashboardWidget::where('code', 'project_overview')->first();
        $this->postJson('/api/v1/dashboard/widgets', ['widget_id' => $widget->id]);

        $response = $this->postJson('/api/v1/dashboard/reset');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_get_role_based_dashboard()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'dashboard',
                        'widgets',
                        'metrics',
                        'alerts',
                        'permissions',
                        'role_config',
                        'project_context',
                    ],
                    'meta' => [
                        'user_role',
                        'project_context',
                        'generated_at',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_role_specific_widgets()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based/widgets');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'widgets',
                        'role_config',
                        'total_count',
                    ],
                ]);
    }

    /** @test */
    public function metadata_only_widgets_do_not_resolve_a_provider(): void
    {
        $widget = DashboardWidget::create([
            'name' => 'Change Requests',
            'code' => 'change_requests',
            'type' => 'table',
            'category' => 'communication',
            'description' => 'Unsupported GAP-052 catalog entry',
            'config' => json_encode([]),
            'permissions' => json_encode([]),
            'is_active' => true,
            'tenant_id' => $this->tenant->id,
        ]);

        $resolver = Mockery::mock(WidgetDataResolver::class);
        $resolver->shouldReceive('resolve')->never();
        $this->app->instance(WidgetDataResolver::class, $resolver);

        $response = $this->getJson('/api/v1/dashboard/role-based/widgets?include_data=0');

        $response->assertOk();
        $entry = collect($response->json('data.widgets'))->firstWhere('widget.id', $widget->id);
        self::assertNotNull($entry);
        self::assertArrayNotHasKey('data', $entry);
    }

    /** @test */
    public function unsupported_widget_degrades_without_failing_the_widgets_request(): void
    {
        $widget = DashboardWidget::create([
            'name' => 'Change Requests',
            'code' => 'change_requests',
            'type' => 'table',
            'category' => 'communication',
            'description' => 'Unsupported GAP-052 catalog entry',
            'config' => json_encode([]),
            'permissions' => json_encode([]),
            'is_active' => true,
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->getJson('/api/v1/dashboard/role-based/widgets?include_data=1');

        $response->assertOk();
        $entry = collect($response->json('data.widgets'))->firstWhere('widget.id', $widget->id);
        self::assertSame('degraded', $entry['state']);
        self::assertNull($entry['data']);
        self::assertSame('DASHBOARD.WIDGET_UNSUPPORTED', $entry['error']['code']);
    }

    /** @test */
    public function unsupported_dashboard_role_is_rejected_before_catalog_execution(): void
    {
        $projectManagerRole = Role::firstOrCreate(['name' => 'admin'], [
            'scope' => Role::SCOPE_SYSTEM,
            'allow_override' => true,
            'is_active' => true,
        ]);
        $this->user->roles()->syncWithoutDetaching([$projectManagerRole->id]);
        $this->user->systemRoles()->syncWithoutDetaching([$projectManagerRole->id]);
        $this->user->forceFill(['role' => 'unknown_role'])->save();
        $this->apiAs($this->user->fresh(), $this->tenant);

        foreach (['/api/v1/dashboard/role-based', '/api/v1/dashboard/role-based/widgets'] as $endpoint) {
            $response = $this->getJson($endpoint);

            $response->assertStatus(403)
                ->assertJsonPath('error.code', 'DASHBOARD.ROLE_UNSUPPORTED');
        }
    }

    /** @test */
    public function all_seven_approved_roles_have_explicit_provider_or_degraded_results(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin'], [
            'scope' => Role::SCOPE_SYSTEM,
            'allow_override' => true,
            'is_active' => true,
        ]);
        $this->user->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->user->systemRoles()->syncWithoutDetaching([$adminRole->id]);

        $roleCodes = [
            'system_admin' => 'system_health',
            'project_manager' => 'project_overview',
            'design_lead' => 'design_progress',
            'site_engineer' => 'daily_tasks',
            'qc_inspector' => 'inspection_schedule',
            'client_rep' => 'project_summary',
            'subcontractor_lead' => 'subcontractor_progress',
        ];
        $supported = ['system_health', 'project_overview', 'inspection_schedule'];

        foreach ($roleCodes as $role => $code) {
            DashboardWidget::firstOrCreate([
                'tenant_id' => $this->tenant->id,
                'code' => $code,
            ], [
                'name' => $code,
                'type' => 'card',
                'category' => 'gap052',
                'description' => 'GAP-052 role capability fixture',
                'config' => json_encode([]),
                'permissions' => json_encode([]),
                'is_active' => true,
            ]);

            $this->user->forceFill(['role' => $role])->save();
            $this->apiAs($this->user->fresh(), $this->tenant);
            $response = $this->getJson('/api/v1/dashboard/role-based/widgets?include_data=1');
            $response->assertOk();

            $entry = collect($response->json('data.widgets'))->firstWhere('widget.code', $code);
            self::assertNotNull($entry, $role);
            self::assertSame(in_array($code, $supported, true) ? 'ready' : 'degraded', $entry['state'], $role);
            if (!in_array($code, $supported, true)) {
                self::assertSame('DASHBOARD.WIDGET_UNSUPPORTED', $entry['error']['code'], $role);
            }
        }
    }

    /** @test */
    public function provider_data_cannot_be_read_for_an_unassigned_project(): void
    {
        $foreignProject = Project::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Unassigned Project',
            'status' => 'active',
        ]);

        $resolver = Mockery::mock(WidgetDataResolver::class);
        $resolver->shouldReceive('resolve')->never();
        $this->app->instance(WidgetDataResolver::class, $resolver);

        $response = $this->getJson('/api/v1/dashboard/role-based/widgets?include_data=1&project_id=' . $foreignProject->id);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'DASHBOARD.PROJECT_FORBIDDEN');
    }

    /** @test */
    public function widget_catalog_does_not_cross_tenant_boundaries(): void
    {
        $foreignTenant = \App\Models\Tenant::factory()->create([
            'name' => 'Foreign Tenant',
            'domain' => 'foreign.example.test',
            'is_active' => true,
        ]);
        $foreignWidget = DashboardWidget::create([
            'name' => 'Foreign Project Overview',
            'code' => 'project_overview',
            'type' => 'card',
            'category' => 'overview',
            'description' => 'Foreign tenant fixture',
            'config' => json_encode([]),
            'permissions' => json_encode([]),
            'is_active' => true,
            'tenant_id' => $foreignTenant->id,
        ]);

        $response = $this->getJson('/api/v1/dashboard/role-based/widgets');

        $response->assertOk();
        self::assertNotContains($foreignWidget->id, collect($response->json('data.widgets'))->pluck('widget.id')->all());
    }

    /** @test */
    public function it_can_get_role_specific_metrics()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based/metrics');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'metrics',
                        'time_range',
                        'total_count',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_role_specific_alerts()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based/alerts');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'alerts',
                        'total_count',
                        'filters',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_role_permissions()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based/permissions');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'permissions',
                        'user_role',
                        'role_name',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_role_configuration()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based/role-config');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'role_config',
                        'user_role',
                        'tenant_id',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_available_projects()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based/projects');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'projects',
                        'total_count',
                        'role_access',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_dashboard_summary()
    {
        $response = $this->getJson('/api/v1/dashboard/role-based/summary');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'user_info',
                        'project_context',
                        'generated_at',
                    ],
                ]);
    }

    /** @test */
    public function it_can_switch_project_context()
    {
        $response = $this->postJson('/api/v1/dashboard/role-based/switch-project', [
            'project_id' => $this->project->id,
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'dashboard',
                        'project_context',
                        'switched_at',
                    ],
                    'message',
                ]);
    }

    /** @test */
    public function it_can_get_customizable_dashboard()
    {
        $response = $this->getJson('/api/v1/dashboard/customization/');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'dashboard',
                        'available_widgets',
                        'widget_categories',
                        'layout_templates',
                        'customization_options',
                        'permissions',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_available_widgets_for_customization()
    {
        $response = $this->getJson('/api/v1/dashboard/customization/widgets');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'widgets',
                        'categories',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_layout_templates()
    {
        $response = $this->getJson('/api/v1/dashboard/customization/templates');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'templates',
                        'permissions',
                    ],
                ]);
    }

    /** @test */
    public function it_can_get_customization_options()
    {
        $response = $this->getJson('/api/v1/dashboard/customization/options');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'widget_sizes',
                        'layout_grid',
                        'themes',
                        'refresh_intervals',
                        'permissions',
                    ],
                ]);
    }

    /** @test */
    public function it_can_add_widget_via_customization()
    {
        $widget = DashboardWidget::where('code', 'project_overview')->first();

        $response = $this->postJson('/api/v1/dashboard/customization/widgets', [
            'widget_id' => $widget->id,
            'config' => [
                'title' => 'Custom Project Overview',
                'size' => 'large',
            ],
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'widget_instance',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_remove_widget_via_customization()
    {
        // First add a widget
        $widget = DashboardWidget::where('code', 'project_overview')->first();
        $addResponse = $this->postJson('/api/v1/dashboard/customization/widgets', [
            'widget_id' => $widget->id,
        ]);

        $widgetInstanceId = $addResponse->json('widget_instance.id');

        // Then remove it
        $response = $this->deleteJson("/api/v1/dashboard/customization/widgets/{$widgetInstanceId}");

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_update_widget_config_via_customization()
    {
        // First add a widget
        $widget = DashboardWidget::where('code', 'project_overview')->first();
        $addResponse = $this->postJson('/api/v1/dashboard/customization/widgets', [
            'widget_id' => $widget->id,
        ]);

        $widgetInstanceId = $addResponse->json('widget_instance.id');

        // Update configuration
        $response = $this->putJson("/api/v1/dashboard/customization/widgets/{$widgetInstanceId}/config", [
            'config' => [
                'title' => 'Updated Title',
                'size' => 'extra-large',
            ],
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_update_layout_via_customization()
    {
        // Add multiple widgets first
        $widget1 = DashboardWidget::where('code', 'project_overview')->first();
        $widget2 = DashboardWidget::where('code', 'task_progress')->first();

        $this->postJson('/api/v1/dashboard/customization/widgets', ['widget_id' => $widget1->id]);
        $this->postJson('/api/v1/dashboard/customization/widgets', ['widget_id' => $widget2->id]);

        // Get current dashboard
        $dashboardResponse = $this->getJson('/api/v1/dashboard/customization/');
        $layout = $dashboardResponse->json('data.dashboard.layout');

        // Update layout positions
        $layout[0]['position'] = ['x' => 0, 'y' => 0];
        $layout[1]['position'] = ['x' => 6, 'y' => 0];

        $response = $this->putJson('/api/v1/dashboard/customization/layout', [
            'layout' => $layout,
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'layout',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_apply_layout_template()
    {
        $response = $this->postJson('/api/v1/dashboard/customization/apply-template', [
            'template_id' => 'project_manager',
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'layout',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_save_preferences_via_customization()
    {
        $preferences = [
            'theme' => 'dark',
            'refresh_interval' => 60,
            'compact_mode' => true,
            'show_widget_borders' => false,
        ];

        $response = $this->postJson('/api/v1/dashboard/customization/preferences', [
            'preferences' => $preferences,
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'preferences',
                    'message',
                ]);
    }

    /** @test */
    public function it_can_export_dashboard()
    {
        $response = $this->getJson('/api/v1/dashboard/customization/export');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'version',
                        'exported_at',
                        'user_role',
                        'dashboard',
                        'widgets',
                    ],
                ]);
    }

    /** @test */
    public function it_can_import_dashboard()
    {
        $dashboardConfig = [
            'version' => '1.0',
            'exported_at' => now()->toISOString(),
            'user_role' => 'project_manager',
            'dashboard' => [
                'name' => 'Imported Dashboard',
                'layout' => [],
                'preferences' => ['theme' => 'dark'],
            ],
            'widgets' => [],
        ];

        $response = $this->postJson('/api/v1/dashboard/customization/import', [
            'dashboard_config' => $dashboardConfig,
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'data',
                ]);
    }

    /** @test */
    public function it_can_reset_dashboard_via_customization()
    {
        // Add custom widgets first
        $widget = DashboardWidget::where('code', 'project_overview')->first();
        $this->postJson('/api/v1/dashboard/customization/widgets', ['widget_id' => $widget->id]);

        $response = $this->postJson('/api/v1/dashboard/customization/reset');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'layout',
                    'message',
                ]);
    }

    /** @test */
    public function it_validates_widget_permissions()
    {
        // Create QC Inspector user
        $qcUser = User::factory()->create([
            'name' => 'QC Inspector',
            'email' => 'qc@example.com',
            'password' => Hash::make('password'),
            'role' => 'qc_inspector',
            'tenant_id' => $this->tenant->id,
        ]);

        $this->apiAs($qcUser, $this->tenant);

        $widget = DashboardWidget::where('code', 'project_overview')->first();

        $response = $this->postJson('/api/v1/dashboard/customization/widgets', [
            'widget_id' => $widget->id,
        ]);
        $response->assertStatus(404)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_handles_invalid_project_context()
    {
        $response = $this->postJson('/api/v1/dashboard/role-based/switch-project', [
            'project_id' => 'invalid-project-id',
        ]);

        $response->assertStatus(422)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'errors',
                ]);
    }

    /** @test */
    public function it_handles_unauthorized_access()
    {
        // Create user without project access
        $unauthorizedUser = User::factory()->create([
            'name' => 'Unauthorized User',
            'email' => 'unauthorized@example.com',
            'password' => Hash::make('password'),
            'role' => 'client_rep',
            'tenant_id' => $this->tenant->id,
        ]);

        $this->apiAs($unauthorizedUser, $this->tenant);

        $response = $this->postJson('/api/v1/dashboard/role-based/switch-project', [
            'project_id' => $this->project->id,
        ]);

        $response->assertStatus(403)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_handles_missing_widget()
    {
        $response = $this->postJson('/api/v1/dashboard/customization/widgets', [
            'widget_id' => 'non-existent-widget-id',
        ]);

        $response->assertStatus(422)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'errors',
                ]);
    }

    /** @test */
    public function it_handles_invalid_layout_template()
    {
        $response = $this->postJson('/api/v1/dashboard/customization/apply-template', [
            'template_id' => 'non-existent-template',
        ]);

        $response->assertStatus(500)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }

    /** @test */
    public function it_handles_invalid_import_data()
    {
        $response = $this->postJson('/api/v1/dashboard/customization/import', [
            'dashboard_config' => [
                'version' => 'invalid-version',
            ],
        ]);

        $response->assertStatus(422)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'errors',
                ]);
    }

    /** @test */
    public function it_requires_authentication()
    {
        // Clear authentication
        $this->flushHeaders();
        $this->withHeaders($this->apiHeadersForTenant((string) $this->tenant->id));

        $response = $this->getJson('/api/v1/dashboard');

        $response->assertStatus(401);
    }

    /** @test */
    public function it_handles_database_errors_gracefully()
    {
        // Mock database error
        \DB::shouldReceive('beginTransaction')->andThrow(new \Exception('Database error'));
        // GAP-127: Laravel 12.73 teardown calls getConnections() on the mocked DB manager.
        \DB::shouldReceive('getConnections')->andReturn([]);

        $widget = DashboardWidget::where('code', 'project_overview')->first();

        $response = $this->postJson('/api/v1/dashboard/customization/widgets', [
            'widget_id' => $widget->id,
        ]);

        $response->assertStatus(500)
                ->assertJsonStructure([
                    'success',
                    'message',
                ]);
    }
}
