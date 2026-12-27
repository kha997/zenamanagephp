<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\EventRecord;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskRepository;
use App\Services\Dashboard\RoleBasedWidgetDataCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\Notification\Models\NotificationRule;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.39 (Owner instruction 2026-12-27, typed: "Đồng ý sửa") — the remaining errors a user can meet: changing a
 * task's dependencies or its actual hours, the notification rules of a project, a project's activity feed, the two-factor button
 * that did nothing, cancelled work counted as overdue, and "due soon" filters that used the UTC day. Nobody gains any access.
 */
#[Group('uat-recovery-18')]
class UatRecovery18sS39RemainingUserErrorsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const MISSING = '01JZZZZZZZZZZZZZZZZZZZZZZZ';

    private User $owner;

    private User $pm;

    private User $member;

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
        $this->member = $this->persona($a, ['Project Member']);
        $this->projects['chung'] = $this->makeProject($a, 'Dự án Chung Zt', ['pm_id' => (string) $this->pm->id, 'code' => 'ZT-CHUNG']);
        $this->projects['riêng'] = $this->makeProject($a, 'Dự án Riêng Zt', ['code' => 'ZT-RIENG']);
        $this->projects['công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zt', ['code' => 'ZT-B']);
        // The gate of these addresses only knows role names; a test role with such a name lets the PM and the member past it, so that
        // a refusal shows the project rule. It holds no permission.
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'team_member', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$this->pm, $this->member] as $user) {
            DB::table('user_roles')->insert(['user_id' => (string) $user->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        }
        Cache::flush();
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $project, array $attributes = []): Task
    {
        $name = 'Zt việc ' . Str::random(8);

        return Task::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$project]->tenant_id, 'project_id' => (string) $this->projects[$project]->id,
            'name' => $name, 'title' => $name, 'status' => 'pending', 'priority' => 'medium', 'progress_percent' => 0,
            'assigned_to' => null, 'assignee_id' => null, 'estimated_hours' => 0, 'actual_hours' => 0, 'dependencies_json' => null,
            'start_date' => null, 'end_date' => null,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function api(User $user, string $method, string $uri, array $data = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($user->fresh(), ['*']);
        $this->actingAs($user->fresh(), 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'Accept' => 'application/json'])->json($method, $uri, $data);
    }

    public function test_the_dependencies_of_a_task_are_saved(): void
    {
        $task = $this->task('chung');
        $first = (string) $this->task('chung')->id;
        $second = (string) $this->task('chung')->id;
        $uri = '/api/v1/tasks/' . $task->id;

        $this->api($this->pm, 'PUT', $uri, ['dependencies' => [$first, $second]])->assertOk()->assertJsonPath('data.task.dependencies', [$first, $second]);
        $this->assertSame([$first, $second], $task->fresh()->dependencies_json);

        // Another change leaves them alone; an empty list removes them.
        $this->api($this->pm, 'PUT', $uri, ['description' => 'Zt mô tả'])->assertOk();
        $this->assertSame([$first, $second], $task->fresh()->dependencies_json);
        $this->api($this->pm, 'PUT', $uri, ['dependencies' => []])->assertOk();
        $this->assertSame([], $task->fresh()->dependencies_json ?? []);

        // The same list on a new task.
        $new = $this->api($this->pm, 'POST', '/api/v1/tasks', ['project_id' => (string) $this->projects['chung']->id, 'name' => 'Zt việc mới', 'dependencies' => [$first]]);
        $new->assertCreated()->assertJsonPath('data.task.dependencies', [$first]);
        $this->assertSame([$first], Task::query()->where('name', 'Zt việc mới')->firstOrFail()->dependencies_json);
    }

    public function test_a_wrong_dependency_is_refused_and_a_hidden_task_reads_like_a_missing_one(): void
    {
        $task = $this->task('chung');
        $id = (string) $task->id;
        $uri = '/api/v1/tasks/' . $id;
        $middle = (string) $this->task('chung', ['dependencies_json' => [$id]])->id;
        $far = (string) $this->task('chung', ['dependencies_json' => [$middle]])->id;

        $other = (string) $this->task('chung')->id;
        foreach ([[$id], [$middle], [$far], 'không phải danh sách', [['x']], [12], [$other, $other], ['a' => $other]] as $dependencies) {
            $this->api($this->pm, 'PUT', $uri, ['dependencies' => $dependencies])->assertStatus(422);
        }

        // A hidden task that would even close a loop answers exactly like a missing one.
        $answers = [];
        foreach ([$this->task('riêng', ['dependencies_json' => [$id]])->id, $this->task('công ty B', ['dependencies_json' => [$id]])->id, self::MISSING] as $hidden) {
            $answer = $this->api($this->pm, 'PUT', $uri, ['dependencies' => [(string) $hidden]])->assertStatus(422)->json();
            unset($answer['error']['id'], $answer['request_id'], $answer['timestamp']);
            $answers[] = json_encode($answer, JSON_THROW_ON_ERROR);
        }
        $this->assertCount(1, array_unique($answers), implode("\n", $answers));
        $this->assertNull($task->fresh()->dependencies_json);

        // A loop never tells a hidden task from a missing one: not the task being changed, and not one in the middle.
        $target = $this->task('riêng');
        $own = $this->task('riêng', ['assigned_to' => (string) $this->member->id, 'dependencies_json' => [(string) $target->id]]);
        foreach ([(string) $target->id, self::MISSING] as $changed) {
            $this->api($this->member, 'PUT', '/api/v1/tasks/' . $changed, ['dependencies' => [(string) $own->id]])->assertNotFound();
        }
        $between = $this->task('riêng', ['dependencies_json' => [$id]]);
        foreach ([(string) $between->id, self::MISSING] as $middle) {
            $near = $this->task('chung', ['dependencies_json' => [$middle]]);
            $this->api($this->pm, 'PUT', $uri, ['dependencies' => [(string) $near->id]])->assertOk();
        }
    }

    public function test_actual_hours_can_be_sent_without_estimated_hours(): void
    {
        foreach ([0, 4] as $estimated) {
            $task = $this->task('chung', ['estimated_hours' => $estimated]);
            $this->api($this->pm, 'PUT', '/api/v1/tasks/' . $task->id, ['actual_hours' => 12.5])->assertOk();
            $this->assertEqualsWithDelta(12.5, (float) $task->fresh()->actual_hours, 0.001);
            $this->assertEqualsWithDelta($estimated, (float) $task->fresh()->estimated_hours, 0.001);
        }
        foreach (['abc', ['x']] as $estimated) {
            $this->api($this->pm, 'PUT', '/api/v1/tasks/' . $this->task('chung')->id, ['actual_hours' => 3, 'estimated_hours' => $estimated])->assertStatus(422);
        }
        $this->api($this->pm, 'PUT', '/api/v1/tasks/' . self::MISSING, ['actual_hours' => 12.5])->assertNotFound();
        $this->api($this->pm, 'PUT', '/api/v1/tasks/' . $this->task('riêng')->id, ['actual_hours' => 12.5])->assertNotFound();
    }

    private function rule(User $user, ?string $project, string $event): string
    {
        return (string) NotificationRule::query()->create([
            'user_id' => (string) $user->id, 'tenant_id' => (string) $user->tenant_id, 'project_id' => $project === null ? null : (string) $this->projects[$project]->id,
            'event_key' => $event, 'min_priority' => 'normal', 'channels' => ['inapp'], 'is_enabled' => true,
        ])->id;
    }

    public function test_the_notification_rules_of_a_project_are_the_users_own(): void
    {
        $own = $this->rule($this->pm, 'chung', 'task.assigned');
        $global = $this->rule($this->pm, null, 'task.overdue');
        $this->rule($this->member, 'chung', 'task.completed');
        $ofProject = '/api/v1/notification-rules/project/' . $this->projects['chung']->id;

        $answer = $this->api($this->pm, 'GET', $ofProject)->assertOk();
        $this->assertSame([$own], array_column($answer->json('data.data'), 'id'));
        foreach ([(string) $this->projects['riêng']->id, self::MISSING] as $other) {
            $this->assertSame([], $this->api($this->pm, 'GET', '/api/v1/notification-rules/project/' . $other)->assertOk()->json('data.data'));
        }

        $all = $this->api($this->pm, 'GET', '/api/v1/notification-rules')->assertOk();
        $this->assertEqualsCanonicalizing([$own, $global], array_column($all->json('data.data'), 'id'));
        $filtered = $this->api($this->pm, 'GET', '/api/v1/notification-rules?project_id=' . $this->projects['chung']->id)->assertOk();
        $this->assertSame([$own], array_column($filtered->json('data.data'), 'id'));
        $this->assertStringNotContainsString('Dự án', json_encode([$answer->json(), $all->json()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function test_the_activity_feed_shows_what_really_happened_in_a_project_the_user_may_see(): void
    {
        foreach (['chung' => 3, 'riêng' => 1] as $project => $count) {
            for ($i = 1; $i <= $count; $i++) {
                EventRecord::query()->create([
                    'tenant_id' => (string) $this->owner->tenant_id, 'project_id' => (string) $this->projects[$project]->id, 'aggregate_type' => 'task',
                    'aggregate_id' => (string) Str::ulid(), 'event_key' => "zt.$project.$i", 'actor_user_id' => (string) $this->owner->id,
                    'payload' => ['kín' => 'nội dung kín'], 'occurred_at' => now()->subHours($i),
                ]);
            }
        }
        $this->task('chung', ['status' => 'cancelled', 'end_date' => '2020-01-01']);
        $this->task('chung', ['status' => 'pending', 'end_date' => '2020-01-01']);
        $feed = fn (User $user, string $id, string $query = '') => $this->api($user, 'GET', "/api/realtime/projects/{$id}/activity-feed" . $query);
        $chung = (string) $this->projects['chung']->id;

        $answer = $feed($this->pm, $chung)->assertOk();
        $this->assertSame(['zt.chung.1', 'zt.chung.2', 'zt.chung.3'], array_column($answer->json('data.activities'), 'type'));
        $this->assertSame((string) $this->owner->name, $answer->json('data.activities.0.user'));
        $this->assertFalse($answer->json('data.has_more'));
        $body = json_encode($answer->json(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('nội dung kín', $body);
        $this->assertStringNotContainsString('John Doe', $body);

        $page = $feed($this->pm, $chung, '?limit=2')->assertOk();
        $this->assertCount(2, $page->json('data.activities'));
        $this->assertTrue($page->json('data.has_more'));
        $this->assertSame(['zt.chung.3'], array_column($feed($this->pm, $chung, '?limit=2&offset=2')->json('data.activities'), 'type'));
        $feed($this->pm, $chung, '?limit=abc&offset=-4')->assertOk();

        $statistics = $this->api($this->pm, 'GET', "/api/realtime/projects/{$chung}/activity-statistics")->assertOk();
        $this->assertSame(1, $statistics->json('data.overdue_tasks'));
        $this->assertSame(3, $statistics->json('data.recent_activities'));

        foreach ([
            static fn (string $id): string => "/api/realtime/projects/{$id}/activity-feed",
            static fn (string $id): string => "/api/realtime/projects/{$id}/activity-statistics",
        ] as $page) {
            $answers = [];
            foreach ([(string) $this->projects['riêng']->id, (string) $this->projects['công ty B']->id, self::MISSING] as $hidden) {
                $answers[] = $this->api($this->pm, 'GET', $page($hidden))->assertNotFound()->json('message');
            }
            $this->assertCount(1, array_unique($answers));
            $this->api($this->member, 'GET', $page($chung))->assertNotFound();
            $this->api($this->owner, 'GET', $page((string) $this->projects['riêng']->id))->assertOk();
        }
    }

    public function test_without_the_log_permission_the_feed_stops_where_the_overview_does(): void
    {
        $engineer = $this->persona(Tenant::query()->findOrFail($this->owner->tenant_id), ['site_engineer']);
        $this->addParticipant($this->projects['chung'], $engineer);
        Cache::flush();
        $this->assertFalse($engineer->fresh()->hasPermission('event-record.view'));
        $this->assertTrue($this->owner->fresh()->hasPermission('event-record.view'));
        $chung = (string) $this->projects['chung']->id;
        for ($i = 1; $i <= 12; $i++) {
            EventRecord::query()->create([
                'tenant_id' => (string) $this->owner->tenant_id, 'project_id' => $chung, 'aggregate_type' => 'task', 'aggregate_id' => (string) Str::ulid(),
                'event_key' => "zt.$i", 'actor_user_id' => (string) $this->owner->id, 'payload' => [], 'occurred_at' => now()->subMinutes($i),
            ]);
        }
        $feed = fn (User $user, string $query): array => $this->api($user, 'GET', "/api/realtime/projects/{$chung}/activity-feed" . $query)->assertOk()->json('data');

        $latest = $feed($engineer, '?limit=100');
        $this->assertSame(array_map(static fn (int $i): string => "zt.$i", range(1, 8)), array_column($latest['activities'], 'type'));
        $this->assertFalse($latest['has_more']);
        $this->assertSame(['zt.7', 'zt.8'], array_column($feed($engineer, '?limit=5&offset=6')['activities'], 'type'));
        $this->assertSame([], $feed($engineer, '?offset=8')['activities']);
        $this->assertCount(12, $feed($this->owner, '?limit=100')['activities']);

        DB::table('notifications')->insert(array_map(fn (User $user): array => [
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $user->tenant_id, 'user_id' => (string) $user->id, 'project_id' => $chung,
            'type' => 'zt', 'title' => 'Zt', 'created_at' => now(), 'updated_at' => now(),
        ], [$engineer, $this->pm, $this->owner]));
        foreach ([[$engineer, 8], [$this->owner, 12]] as [$user, $events]) {
            $statistics = $this->api($user, 'GET', "/api/realtime/projects/{$chung}/activity-statistics")->assertOk();
            $this->assertSame([$events, 1], [$statistics->json('data.recent_activities'), $statistics->json('data.notifications_sent')]);
        }
    }

    public function test_repairing_the_feed_does_not_open_the_other_realtime_addresses(): void
    {
        $open = [];
        foreach ((new \ReflectionClass(\App\Http\Controllers\Api\RealTimeController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $type = ($method->getParameters()[0] ?? null)?->getType();
            if ($method->class === \App\Http\Controllers\Api\RealTimeController::class && $type instanceof \ReflectionNamedType && class_exists($type->getName())) {
                $open[] = $method->getName();
            }
        }
        $this->assertEqualsCanonicalizing(['getProjectActivityFeed', 'getActivityStatistics'], $open, 'another address was opened: it needs its own access rule');
        // S0.41 removed the other addresses (they answered 500 before).
        $addresses = array_filter(
            array_map(static fn ($route): string => $route->uri(), app('router')->getRoutes()->getRoutes()),
            static fn (string $uri): bool => in_array('realtime', explode('/', $uri), true)
        );
        $this->assertEqualsCanonicalizing(['api/realtime/projects/{project}/activity-feed', 'api/realtime/projects/{project}/activity-statistics'], $addresses);
    }

    public function test_cancelled_work_is_not_overdue_or_due_soon(): void
    {
        $chung = (string) $this->projects['chung']->id;
        foreach (['pending', 'cancelled', 'completed'] as $status) {
            $this->task('chung', ['status' => $status, 'end_date' => now()->subDays(20)->toDateString()]);
            $this->task('chung', ['status' => $status, 'end_date' => now()->addDays(2)->toDateString()]);
        }
        $pm = $this->pm->fresh();
        $pm->forceFill(['role' => 'project_manager'])->save();
        Cache::flush();

        $this->assertSame(1, app(RoleBasedWidgetDataCalculator::class)->taskProgress($pm)['overdue_tasks']);
        $this->assertSame(1, app(TaskRepository::class)->getOverdue()->count());
        $this->assertSame(1, app(TaskRepository::class)->getDueSoon()->count());
        $this->assertSame(1, $this->api($this->owner, 'GET', '/api/dashboard/stats')->assertOk()->json('data.tasks.overdue'));

        Project::query()->whereKey($chung)->update(['end_date' => now()->subDays(20)->toDateString(), 'status' => 'cancelled']);
        Project::query()->whereKeyNot($chung)->update(['end_date' => null]);
        $this->assertSame(0, app(ProjectRepository::class)->getOverdue()->count());
    }

    public function test_every_overdue_count_leaves_out_cancelled_work(): void
    {
        $found = [];
        foreach ([app_path(), base_path('src')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                // Statements that compare an end date with today at the site, then only leave out what is completed.
                foreach (preg_split('/;|=>\s*(?=\$|\\\\)/', $code) ?: [] as $statement) {
                    if (preg_match('/end_date/', $statement) && preg_match('/SiteTime::(today|isPastDue)/', $statement)
                        && preg_match("/'status', '!=', 'completed'|'status', \['completed'\]|status !== 'completed'/", $statement)) {
                        $found[] = $file->getPathname();
                    }
                }
            }
        }
        $this->assertSame([], $found);
    }

    public function test_no_page_offers_two_factor_sign_in_that_does_not_exist(): void
    {
        $this->assertFalse(class_exists('PragmaRX\\Google2FA\\Google2FA'), 'two-factor sign-in was built: this test no longer applies');
        foreach (['profile/index' => '2FA', 'emails/welcome' => 'two-factor'] as $view => $words) {
            $this->assertFalse(str_contains((string) file_get_contents(resource_path("views/$view.blade.php")), $words), $view);
        }
    }

    public function test_due_filters_of_the_old_pages_use_the_day_at_the_site(): void
    {
        foreach (['app/projects-content', 'admin/tasks-content', 'app/tasks-content'] as $view) {
            $code = (string) file_get_contents(resource_path("views/$view.blade.php"));
            $this->assertSame(0, preg_match('/dueDate <= new Date\(/', $code), "$view: due within some days");
            $this->assertSame(0, preg_match('/isDueToday\(dueDate\) \{\s*const today = new Date\(\)\.toISOString/', $code), "$view: due today");
        }
    }
}
