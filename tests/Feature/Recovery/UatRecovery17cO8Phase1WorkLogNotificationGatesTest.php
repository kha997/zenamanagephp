<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 O-8 phase 1, work logs and notifications (owner decision 2026-12-10: "Chọn A"; ILOG-Q1 = A).
 *
 * Before: the interaction-log routes and the `api/v1/notifications` inbox (plus `api/dashboard/notifications`) were behind
 * the parameterless `rbac` gate — one of 12 role NAMES or the legacy `users.role` text. The canonical Project Manager and
 * Project Member were refused by name although they hold the codes; the Owner and site_engineer were let in by name.
 *
 * Decision A: grant first (Owner: interaction_log.read + interaction_log.approve; site_engineer: interaction_log.read +
 * interaction_log.create + notification.read), then gate every route by a canonical, revocable code. Nothing else is granted.

Finance (owner decision 2026-12-10: "Đồng ý A1"): on MySQL the bare gate's role-name check is case-insensitive, so the canonical
`Finance` role used to pass it as `finance`. A1 grants Finance only `notification.read` (its own inbox keeps working) and NO
interaction_log code: Finance loses the work logs on purpose.
 *
 * Pre-existing and out of scope (unchanged here): `GET/PUT/DELETE api/v1/notifications/{id}` and `.../statistics` call service
 * methods that do not exist or with the wrong arguments, so they answer 500 to anybody past the gate; the tests below only
 * pin their gate. The inbox list, unread count and mark-read actions work and are pinned end to end.
 */
#[Group('uat-recovery-17')]
class UatRecovery17cO8Phase1WorkLogNotificationGatesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const ROLES = ['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'];

    private Tenant $a;

    private Tenant $b;

    /** @var array<string, User> */
    private array $people = [];

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        foreach (self::ROLES as $role) {
            $this->people[$role] = $this->persona($this->a, [$role]);
        }
        $this->people['legacy users.role admin'] = $this->persona($this->a, [], 'admin');
        $this->people['legacy users.role site_engineer'] = $this->persona($this->a, [], 'site_engineer');
        $this->project = $this->makeProject($this->a, 'Dự án nhật ký', ['pm_id' => (string) $this->people['Project Manager']->id]);
    }

    private function hit(User $u, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->json($method, $uri, $data);
    }

    private function revoke(string $role, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', $role)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
            'permission_code' => $code, 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17c revocation case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
    }

    private function makeLog(User $author, string $text): string
    {
        $id = (string) Str::ulid();
        DB::table('interaction_logs')->insert([
            'id' => $id, 'tenant_id' => (string) $this->project->tenant_id, 'project_id' => (string) $this->project->id, 'type' => 'note',
            'description' => $text, 'visibility' => 'internal', 'client_approved' => false, 'created_by' => (string) $author->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function makeNotification(User $owner, string $title): string
    {
        $id = (string) Str::ulid();
        DB::table('notifications')->insert([
            'id' => $id, 'tenant_id' => (string) $owner->tenant_id, 'user_id' => (string) $owner->id, 'type' => 'system',
            'priority' => 'normal', 'title' => $title, 'body' => $title, 'channel' => 'inapp', 'read_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return list<string> */
    private function codes(string $role): array
    {
        return DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', (string) Role::query()->where('name', $role)->value('id'))
            ->where(static fn ($q) => $q->where('permissions.name', 'like', 'interaction_log.%')->orWhere('permissions.name', 'notification.read'))
            ->orderBy('permissions.name')->pluck('permissions.name')->map(static fn ($c): string => (string) $c)->values()->all();
    }

    public function test_production_rbac_grants_exactly_decision_a(): void
    {
        $this->assertSame(['interaction_log.approve', 'interaction_log.read', 'notification.read'], $this->codes('super_admin'));
        $this->assertSame(['interaction_log.create', 'interaction_log.read', 'notification.read'], $this->codes('site_engineer'));
        $this->assertSame(['interaction_log.approve', 'interaction_log.create', 'interaction_log.read', 'notification.read'], $this->codes('Project Manager'));
        $this->assertSame(['interaction_log.create', 'interaction_log.read', 'notification.read'], $this->codes('Project Member'));
        $this->assertSame(['notification.read'], $this->codes('Finance'));

        // Re-running is additive and stable, and never restores a deliberate revocation.
        $this->revoke('site_engineer', 'interaction_log.create');
        Artisan::call('production:rbac');
        Cache::flush();
        $this->assertFalse($this->people['site_engineer']->fresh()->hasPermission('interaction_log.create'));
        $this->assertTrue($this->people['site_engineer']->fresh()->hasPermission('interaction_log.read'));
    }

    public function test_every_canonical_role_holding_interaction_log_read_reads_and_finance_deliberately_does_not(): void
    {
        $log = $this->makeLog($this->people['Project Member'], 'Đổ bê tông sàn tầng 2');
        foreach (self::ROLES as $role) {
            $expected = $role === 'Finance' ? 403 : 200;
            $list = $this->hit($this->people[$role], 'GET', "/api/v1/interaction-logs?project_id={$this->project->id}");
            $this->assertSame($expected, $list->getStatusCode(), "$role list " . $list->getContent());
            $one = $this->hit($this->people[$role], 'GET', "/api/v1/interaction-logs/{$log}");
            $this->assertSame($expected, $one->getStatusCode(), "$role show " . $one->getContent());
        }
    }

    public function test_writers_create_and_the_owner_reads_and_approves_but_does_not_write_new_logs(): void
    {
        $body = ['project_id' => (string) $this->project->id, 'type' => 'note', 'visibility' => 'internal'];
        foreach (['Project Manager' => 201, 'Project Member' => 201, 'site_engineer' => 201, 'super_admin' => 403, 'Finance' => 403] as $role => $expected) {
            $res = $this->hit($this->people[$role], 'POST', '/api/v1/interaction-logs', $body + ['description' => "ghi bởi $role"]);
            $this->assertSame($expected, $res->getStatusCode(), "$role " . $res->getContent());
            $this->assertSame($expected === 201 ? 1 : 0, DB::table('interaction_logs')->where('description', "ghi bởi $role")->count(), $role);
        }
    }

    public function test_the_owner_as_approver_changes_any_log_and_a_writer_only_their_own(): void
    {
        $memberLog = $this->makeLog($this->people['Project Member'], 'của nhân viên');
        $engineerLog = $this->makeLog($this->people['site_engineer'], 'của kỹ sư');

        $this->assertSame(403, $this->hit($this->people['site_engineer'], 'PUT', "/api/v1/interaction-logs/{$memberLog}", ['description' => 'không phải của tôi'])->getStatusCode());
        $this->assertSame(403, $this->hit($this->people['site_engineer'], 'DELETE', "/api/v1/interaction-logs/{$memberLog}")->getStatusCode());
        $this->assertSame('của nhân viên', DB::table('interaction_logs')->where('id', $memberLog)->value('description'));

        $own = $this->hit($this->people['site_engineer'], 'PUT', "/api/v1/interaction-logs/{$engineerLog}", ['description' => 'kỹ sư sửa']);
        $this->assertSame(200, $own->getStatusCode(), (string) $own->getContent());

        $owner = $this->hit($this->people['super_admin'], 'PATCH', "/api/v1/interaction-logs/{$memberLog}", ['description' => 'chủ công ty sửa']);
        $this->assertSame(200, $owner->getStatusCode(), (string) $owner->getContent());
        $this->assertSame('chủ công ty sửa', DB::table('interaction_logs')->where('id', $memberLog)->value('description'));
        $this->assertSame(200, $this->hit($this->people['super_admin'], 'DELETE', "/api/v1/interaction-logs/{$engineerLog}")->getStatusCode());
        $this->assertSame(0, DB::table('interaction_logs')->where('id', $engineerLog)->count());
    }

    public function test_every_canonical_role_including_finance_uses_its_own_inbox(): void
    {
        foreach (self::ROLES as $role) {
            $mine = $this->makeNotification($this->people[$role], "Thông báo cho $role");
            $expected = 200;
            foreach ([
                ['GET', '/api/v1/notifications'],
                ['GET', '/api/v1/notifications/unread-count'],
                ['PUT', "/api/v1/notifications/{$mine}/read"],
                ['POST', '/api/v1/notifications/mark-all-read'],
                ['GET', '/api/dashboard/notifications'],
            ] as [$method, $uri]) {
                $res = $this->hit($this->people[$role], $method, $uri);
                $this->assertSame($expected, $res->getStatusCode(), "$role $method $uri " . $res->getContent());
            }
        }
    }

    public function test_an_inbox_stays_private_inside_the_company(): void
    {
        $pmNote = $this->makeNotification($this->people['Project Manager'], 'Riêng của PM');
        $this->hit($this->people['site_engineer'], 'PUT', "/api/v1/notifications/{$pmNote}/read");
        $this->assertNull(DB::table('notifications')->where('id', $pmNote)->value('read_at'));
        $list = $this->hit($this->people['site_engineer'], 'GET', '/api/v1/notifications');
        $this->assertStringNotContainsString('Riêng của PM', (string) $list->getContent());
    }

    public function test_only_the_owner_creates_or_deletes_notifications_for_others(): void
    {
        $body = ['user_id' => (string) $this->people['Project Member']->id, 'priority' => 'normal', 'title' => 'Giả mạo', 'body' => 'x', 'channel' => 'inapp'];
        foreach (['Project Manager', 'Project Member', 'site_engineer', 'Finance'] as $role) {
            $this->assertSame(403, $this->hit($this->people[$role], 'POST', '/api/v1/notifications', $body)->getStatusCode(), $role);
            $note = $this->makeNotification($this->people['Project Member'], "xoá thử bởi $role");
            $this->assertSame(403, $this->hit($this->people[$role], 'DELETE', "/api/v1/notifications/{$note}")->getStatusCode(), $role);
            $this->assertSame(403, $this->hit($this->people[$role], 'PUT', "/api/v1/notifications/{$note}", $body)->getStatusCode(), $role);
            $this->assertSame(1, DB::table('notifications')->where('id', $note)->count(), $role);
        }
        $this->assertSame(0, DB::table('notifications')->where('title', 'Giả mạo')->count());
    }

    public function test_a_legacy_users_role_value_alone_no_longer_opens_these_routes(): void
    {
        $log = $this->makeLog($this->people['Project Member'], 'cũ');
        foreach (['legacy users.role admin', 'legacy users.role site_engineer'] as $who) {
            foreach ([
                ['GET', "/api/v1/interaction-logs?project_id={$this->project->id}"],
                ['GET', "/api/v1/interaction-logs/{$log}"],
                ['POST', '/api/v1/interaction-logs'],
                ['GET', '/api/v1/notifications'],
                ['GET', '/api/v1/notifications/unread-count'],
                ['GET', '/api/dashboard/notifications'],
            ] as [$method, $uri]) {
                $this->assertSame(403, $this->hit($this->people[$who], $method, $uri, ['project_id' => (string) $this->project->id, 'type' => 'note', 'description' => 'x', 'visibility' => 'internal'])->getStatusCode(), "$who $method $uri");
            }
        }
        $this->assertSame(0, DB::table('interaction_logs')->where('description', 'x')->count());
    }

    public function test_revoked_codes_are_refused(): void
    {
        $log = $this->makeLog($this->people['site_engineer'], 'thu hồi');
        $this->revoke('site_engineer', 'interaction_log.read');
        $this->assertSame(403, $this->hit($this->people['site_engineer'], 'GET', "/api/v1/interaction-logs/{$log}")->getStatusCode());
        $this->revoke('site_engineer', 'notification.read');
        $this->assertSame(403, $this->hit($this->people['site_engineer'], 'GET', '/api/v1/notifications')->getStatusCode());
        $this->revoke('super_admin', 'interaction_log.approve');
        $this->assertSame(403, $this->hit($this->people['super_admin'], 'PUT', "/api/v1/interaction-logs/{$log}", ['description' => 'y'])->getStatusCode());
        $this->assertSame('thu hồi', DB::table('interaction_logs')->where('id', $log)->value('description'));

        // Finance's single A1 code is revocable too, and a re-run of production:rbac does not give it back.
        $this->revoke('Finance', 'notification.read');
        Artisan::call('production:rbac');
        Cache::flush();
        $this->assertSame(403, $this->hit($this->people['Finance'], 'GET', '/api/v1/notifications')->getStatusCode());
    }

    public function test_another_company_reads_nothing(): void
    {
        $log = $this->makeLog($this->people['Project Member'], 'bí mật A');
        $ownerB = $this->persona($this->b, ['super_admin']);
        $this->assertSame(404, $this->hit($ownerB, 'GET', "/api/v1/interaction-logs/{$log}")->getStatusCode());
        $note = $this->makeNotification($this->people['Project Member'], 'bí mật A');
        $this->hit($ownerB, 'PUT', "/api/v1/notifications/{$note}/read");
        $this->hit($ownerB, 'POST', "/api/v1/notifications/{$note}/mark-read");
        $this->assertNull(DB::table('notifications')->where('id', $note)->value('read_at'));
        $this->assertStringNotContainsString('bí mật A', (string) $this->hit($ownerB, 'GET', '/api/v1/notifications')->getContent());
    }

    public function test_the_routes_carry_a_permission_code_and_not_the_parameterless_gate(): void
    {
        $read = 'interaction_log.read';
        $expected = [
            'GET api/v1/interaction-logs' => $read,
            'POST api/v1/interaction-logs' => 'interaction_log.create',
            'GET api/v1/interaction-logs/export' => $read,
            'PATCH api/v1/interaction-logs/{id}/approve' => 'interaction_log.approve',
            'GET api/v1/interaction-logs/{interaction_log}' => $read,
            'PUT api/v1/interaction-logs/{interaction_log}' => $read,
            'PATCH api/v1/interaction-logs/{interaction_log}' => $read,
            'DELETE api/v1/interaction-logs/{interaction_log}' => $read,
            'GET api/projects/{projectId}/interaction-logs' => $read,
            'GET api/projects/{projectId}/interaction-logs/client-visible' => $read,
            'GET api/tasks/{taskId}/interaction-logs' => $read,
            'GET api/v1/notifications' => 'notification.read',
            'POST api/v1/notifications' => 'notification.create',
            'POST api/v1/notifications/mark-all-read' => 'notification.read',
            'GET api/v1/notifications/statistics' => 'notification.read',
            'GET api/v1/notifications/unread-count' => 'notification.read',
            'GET api/v1/notifications/{id}' => 'notification.read',
            'PUT api/v1/notifications/{id}' => 'notification.create',
            'DELETE api/v1/notifications/{id}' => 'notification.delete',
            'POST api/v1/notifications/{id}/mark-read' => 'notification.read',
            'PUT api/v1/notifications/{id}/read' => 'notification.read',
            'GET api/dashboard/notifications' => 'notification.read',
        ];
        $gate = \App\Http\Middleware\RoleBasedAccessControlMiddleware::class;
        $found = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $m) {
                $key = "$m " . $route->uri();
                if (!isset($expected[$key])) {
                    continue;
                }
                $mw = app('router')->gatherRouteMiddleware($route);
                $found[$key] = true;
                $this->assertContains($gate . ':' . $expected[$key], $mw, $key);
                $this->assertNotContains($gate, $mw, "$key still has the parameterless gate");
            }
        }
        $this->assertCount(count($expected), $found);
    }
}
