<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\Notification\Listeners\NotificationEventListener;
use Src\Notification\Requests\StoreNotificationRuleRequest;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.41 (Owner decision 2026-12-27, typed: "Sửa 6, bỏ còn lại") — six addresses that always failed now answer, each
 * within what the caller could already see. The other failing addresses were removed.
 */
#[Group('uat-recovery-18')]
class UatRecovery18uS41RepairedAddressesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const KEPT_BROKEN = [
        'DELETE api/integrations/storage/gcs/{path}',
        'DELETE api/integrations/storage/s3/{path}',
        'DELETE api/performance/cache/key/{key}',
        'DELETE api/v1/dashboard/users-v2/{id}',
        'GET api/analytics/dashboard',
        'GET api/integrations/storage/gcs/url/{path}',
        'GET api/integrations/storage/s3/url/{path}',
        'GET api/performance/cdn/url/{path}',
        'GET api/projects/{projectId}/interaction-logs/client-visible',
        'GET api/tasks/{taskId}/interaction-logs',
        'GET api/v1/dashboard/simple/users',
        'GET api/v1/dashboard/users-v2',
        'GET api/v1/dashboard/users-v2/profile',
        'GET api/v1/dashboard/users-v2/{id}',
        'GET api/v1/interaction-logs/export',
        'GET api/v1/rbac/assignments/users/{user}/roles',
        'GET api/v1/work-template/search/tasks',
        'GET api/v1/work-template/search/templates',
        'GET api/v1/work-template/system/statistics',
        'GET api/v1/work-template/templates/meta/categories',
        'GET api/v1/work-template/templates/meta/conditional-tags',
        'GET api/v1/work-template/templates/meta/statistics',
        'GET api/v1/work-template/templates/{templateId}/export',
        'GET api/v1/work-template/templates/{templateId}/versions',
        'GET api/v1/work-template/templates/{templateId}/versions/{versionId}',
        'PATCH api/v1/interaction-logs/{id}/approve',
        'POST api/integrations/storage/upload/multiple',
        'POST api/integrations/storage/upload/s3',
        'POST api/templates',
        'POST api/templates/apply',
        'POST api/v1/dashboard/simple/users',
        'POST api/v1/dashboard/users-v2',
        'POST api/v1/work-template/templates/import',
        'POST api/v1/work-template/templates/{templateId}/apply',
        'POST api/v1/work-template/templates/{templateId}/duplicate',
        'POST api/v1/work-template/templates/{templateId}/preview',
        'POST api/v1/work-template/templates/{templateId}/validate',
        'POST api/v1/work-template/templates/{templateId}/versions',
        'PUT api/templates/{template}',
        'PUT api/v1/dashboard/users-v2/{id}',
        'PUT api/v1/work-template/templates/{templateId}/versions/{versionId}/activate',
    ];

    private User $owner;

    private User $pm;

    private User $engineer;

    private User $finance;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($a, ['super_admin']);
        $this->pm = $this->persona($a, ['Project Manager']);
        $this->engineer = $this->persona($a, ['site_engineer']);
        $this->finance = $this->persona($a, ['Finance']);
        $this->projects['chung'] = $this->makeProject($a, 'Zt Chung', ['pm_id' => (string) $this->pm->id, 'progress' => 35, 'budget_total' => 900]);
        $this->projects['riêng'] = $this->makeProject($a, 'Zt Riêng');
        $this->projects['công ty B'] = $this->makeProject($b, 'Zt công ty B');
        $this->addParticipant($this->projects['chung'], $this->engineer);

        // The standard roles do not hold these codes: a test role does, as a company may set up for its engineers.
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'zt_site', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['site-engineer.dashboard', 'site-engineer.tasks', 'interaction_log.read', 'notification.read', 'user.view', 'user.update', 'user.delete'] as $code) {
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            if ($permissionId === null) {
                $permissionId = (string) Str::ulid();
                DB::table('permissions')->insert(['id' => $permissionId, 'code' => $code, 'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1], 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('user_roles')->insert(['user_id' => (string) $this->engineer->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
    }

    private function read(User $user, string $uri): TestResponse
    {
        return $this->callAs($user->fresh(), 'GET', $uri);
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $project, string $name, array $attributes = []): Task
    {
        return Task::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$project]->tenant_id, 'project_id' => (string) $this->projects[$project]->id,
            'name' => $name, 'title' => $name, 'status' => 'pending', 'priority' => 'medium', 'assigned_to' => (string) $this->engineer->id,
            'assignee_id' => null, 'end_date' => null,
        ]);
    }

    public function test_the_site_engineer_overview_and_task_list(): void
    {
        $this->task('chung', 'Zt sau', ['end_date' => '2026-11-20', 'status' => 'completed']);
        $this->task('chung', 'Zt trước', ['end_date' => '2026-11-10']);
        $this->task('chung', 'Zt của người khác', ['assigned_to' => (string) $this->pm->id]);
        $this->task('công ty B', 'Zt công ty khác');

        $overview = $this->read($this->engineer, '/api/zena/site-engineer/dashboard')->assertOk();
        $this->assertSame([[(string) $this->projects['chung']->id, 35, 2]], array_map(
            static fn (array $project): array => [$project['id'], (int) $project['progress'], $project['site_tasks']],
            $overview->json('data.projects')
        ));
        $this->assertSame([1, 2, 1], [$overview->json('data.summary.assigned_projects'), $overview->json('data.summary.site_tasks'), $overview->json('data.summary.completed_site_tasks')]);
        $this->assertSame([[], []], [$overview->json('data.recent_activities'), $overview->json('data.site_conditions')], 'nothing invented');

        $tasks = $this->read($this->engineer, '/api/zena/site-engineer/tasks')->assertOk()->json('data');
        $this->assertSame(['Zt trước', 'Zt sau'], array_column($tasks, 'title'));
        $this->assertStringStartsWith('2026-11-10', $tasks[0]['due_date']);
        $this->assertSame((string) $this->engineer->id, $tasks[0]['assigned_user']['id']);
        $filtered = $this->read($this->engineer, '/api/zena/site-engineer/tasks?status=completed')->assertOk()->json('data');
        $this->assertSame(['Zt sau'], array_column($filtered, 'title'));
    }

    public function test_the_other_ways_to_be_assigned_count_and_a_deleted_project_does_not(): void
    {
        // The model writes `assignee_id` into `assigned_to`, so the column itself is set here.
        $main = $this->task('chung', 'Zt giao chính', ['end_date' => '2026-11-01']);
        DB::table('tasks')->where('id', (string) $main->id)->update(['assigned_to' => null, 'assignee_id' => (string) $this->engineer->id]);
        $row = ['tenant_id' => (string) $this->engineer->tenant_id, 'user_id' => (string) $this->engineer->id, 'created_at' => now(), 'updated_at' => now()];
        foreach (['assignee' => 'Zt phân công', 'reviewer' => 'Zt chỉ xem lại'] as $role => $name) {
            $task = $this->task('chung', $name, ['assigned_to' => null, 'end_date' => '2026-11-02', 'status' => 'completed']);
            DB::table('task_assignments')->insert($row + ['id' => (string) Str::ulid(), 'task_id' => (string) $task->id, 'role' => $role, 'assigned_at' => now()]);
        }
        $this->task('riêng', 'Zt dự án đã xóa');
        $this->projects['riêng']->delete();

        $tasks = $this->read($this->engineer, '/api/zena/site-engineer/tasks')->assertOk()->json('data');
        $this->assertSame(['Zt giao chính', 'Zt phân công'], array_column($tasks, 'title'));
        $overview = $this->read($this->engineer, '/api/zena/site-engineer/dashboard')->assertOk();
        $this->assertSame([2, 1, 2], [$overview->json('data.summary.site_tasks'), $overview->json('data.summary.completed_site_tasks'), $overview->json('data.projects.0.site_tasks')]);
    }

    public function test_the_overview_drops_a_project_the_user_left(): void
    {
        DB::table('project_user_roles')->where('user_id', (string) $this->engineer->id)->update(['deleted_at' => now()]);
        Cache::flush();
        $this->read($this->engineer, '/api/zena/site-engineer/dashboard')->assertOk()
            ->assertJsonPath('data.projects', [])->assertJsonPath('data.summary.assigned_projects', 0);
    }

    public function test_the_default_menu_of_a_role_still_answers(): void
    {
        $this->read($this->owner, '/api/admin/sidebar-configs/default/project_manager')->assertOk();
    }

    public function test_the_projects_of_the_role_dashboard(): void
    {
        // The gate of this address only knows role names; a test role with such a name and no permission lets the PM past it.
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'team_member', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => (string) $this->pm->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();

        $names = fn (User $user): array => array_column($this->read($user, '/api/v1/dashboard/role-based/projects')->assertOk()->json('data.projects'), 'name');
        $this->assertSame(['Zt Chung', 'Zt Riêng'], $names($this->owner));
        $this->assertSame(['Zt Chung'], $names($this->pm));
        foreach ([null => null, 'zt_unknown' => null, 'project_manager' => 'assigned'] as $role => $access) {
            DB::table('users')->where('id', $this->pm->id)->update(['role' => $role === '' ? null : $role]);
            $this->read($this->pm, '/api/v1/dashboard/role-based/projects')->assertOk()->assertJsonPath('data.total_count', 1)->assertJsonPath('data.role_access', $access);
        }
        $first = $this->read($this->pm, '/api/v1/dashboard/role-based/projects')->json('data.projects.0');
        $this->assertSame([35, 900], [(int) $first['progress'], (int) $first['budget_total']]);
    }

    public function test_the_interaction_logs_of_a_project(): void
    {
        foreach (['chung' => 'internal', 'riêng' => 'internal', 'công ty B' => 'internal'] as $project => $visibility) {
            DB::table('interaction_logs')->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->projects[$project]->tenant_id, 'project_id' => (string) $this->projects[$project]->id,
                'type' => 'note', 'description' => "Zt nhật ký $project", 'visibility' => $visibility, 'client_approved' => false,
                'created_by' => (string) $this->owner->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $logs = $this->read($this->engineer, '/api/projects/' . $this->projects['chung']->id . '/interaction-logs')->assertOk();
        $this->assertSame(['Zt nhật ký chung'], array_column($logs->json('data.data'), 'description'));
        $this->assertSame(
            $this->read($this->engineer, '/api/v1/interaction-logs?project_id=' . $this->projects['chung']->id)->assertOk()->json('data.data'),
            $logs->json('data.data')
        );
        // As the list this mirrors: `interaction_log.read` opens every project of the company, not only the user's own.
        $this->read($this->engineer, '/api/projects/' . $this->projects['riêng']->id . '/interaction-logs')->assertOk()->assertJsonCount(1, 'data.data');
        $this->read($this->engineer, '/api/projects/' . $this->projects['công ty B']->id . '/interaction-logs')->assertNotFound();
        $this->read($this->finance, '/api/projects/' . $this->projects['chung']->id . '/interaction-logs')->assertForbidden();
    }

    public function test_the_statistics_count_only_the_users_own_notifications(): void
    {
        foreach ([[$this->engineer, 'critical', null], [$this->engineer, 'normal', now()], [$this->owner, 'low', null]] as [$user, $priority, $readAt]) {
            DB::table('notifications')->insert([
                'id' => (string) Str::ulid(), 'user_id' => (string) $user->id, 'tenant_id' => (string) $user->tenant_id, 'type' => 'system',
                'priority' => $priority, 'title' => 'Zt', 'channel' => 'inapp', 'read_at' => $readAt, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->read($this->engineer, '/api/v1/notifications/statistics')->assertOk()->assertJsonPath(
            'data',
            ['total' => 2, 'read' => 1, 'unread' => 1, 'by_priority' => ['critical' => 1, 'normal' => 1, 'low' => 0]]
        );
    }

    public function test_every_offered_event_is_declared_by_the_listener_and_makes_a_valid_rule(): void
    {
        $events = $this->read($this->owner, '/api/v1/notification-rules/available-events')->assertOk()->json('data.events');
        $dispatcher = new Dispatcher();
        app(NotificationEventListener::class)->subscribe($dispatcher);
        $listened = array_keys($dispatcher->getRawListeners());
        $this->assertNotEmpty($listened);
        $this->assertEqualsCanonicalizing($listened, array_column($events, 'event_key'));

        foreach ($events as $event) {
            $this->assertNotSame('', $event['label']);
            $data = ['event_key' => $event['event_key'], 'min_priority' => 'normal', 'channels' => ['inapp']];
            $request = StoreNotificationRuleRequest::create('/', 'POST', $data);
            $validator = Validator::make($data, ['event_key' => 'required|string|max:100']);
            $request->withValidator($validator);
            $this->assertTrue($validator->passes(), $event['event_key']);
        }
    }

    /**
     * An address whose guard, controller function or request type does not exist can only fail. The ones left are named by older
     * tests, mostly security ones, so they stay as they are; no other may appear.
     */
    public function test_no_other_address_points_at_something_missing(): void
    {
        $aliases = app('router')->getMiddleware();
        $groups = app('router')->getMiddlewareGroups();
        $broken = [];
        foreach (Route::getRoutes() as $route) {
            $missing = false;
            foreach ($route->gatherMiddleware() as $middleware) {
                $name = is_string($middleware) ? explode(':', $middleware, 2)[0] : null;
                $class = $name === null || isset($groups[$name]) ? null : ($aliases[$name] ?? $name);
                $missing = $missing || (is_string($class) && !class_exists($class));
            }
            $action = $route->getActionName();
            if ($action !== 'Closure') {
                [$class, $method] = str_contains($action, '@') ? explode('@', $action) : [$action, '__invoke'];
                $missing = $missing || !method_exists($class, $method);
                foreach ($missing ? [] : (new \ReflectionMethod($class, $method))->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $missing = $missing || ($type instanceof \ReflectionNamedType && !$type->isBuiltin() && !class_exists($type->getName()) && !interface_exists($type->getName()));
                }
            }
            if ($missing) {
                $broken[] = implode('|', array_diff($route->methods(), ['HEAD'])) . ' ' . $route->uri();
            }
        }
        $this->assertEqualsCanonicalizing(self::KEPT_BROKEN, $broken);
    }

    public function test_a_user_that_does_not_exist_or_belongs_elsewhere_is_not_found(): void
    {
        $roleId = DB::table('roles')->where('name', 'zt_site')->value('id');
        DB::table('user_roles')->insert(['user_id' => (string) $this->owner->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        $foreign = User::factory()->create(['tenant_id' => (string) $this->projects['công ty B']->tenant_id, 'name' => 'Zt B']);

        // `profile` used to have its own address, which never worked.
        foreach (['profile', (string) $foreign->id] as $id) {
            $this->callAs($this->owner->fresh(), 'GET', "/api/users/{$id}")->assertNotFound();
            $this->callAs($this->owner->fresh(), 'PUT', "/api/users/{$id}", ['name' => 'Zt'])->assertNotFound();
            $this->callAs($this->owner->fresh(), 'DELETE', "/api/users/{$id}")->assertNotFound();
        }
        $this->assertDatabaseHas('users', ['id' => (string) $foreign->id, 'name' => 'Zt B', 'deleted_at' => null]);
        $this->read($this->owner, "/api/users/{$this->pm->id}")->assertOk()->assertJsonPath('data.user.id', (string) $this->pm->id);
    }
}
