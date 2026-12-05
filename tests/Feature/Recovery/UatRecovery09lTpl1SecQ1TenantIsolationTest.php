<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRole;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Src\WorkTemplate\Models\Template;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 09l — OWN-2026-024 TPL-1 (work-template catalogue `templates`) and SEC-Q1 (security dashboard / report).
 *
 * Companies A and B are synthetic (example.test users, factory tenants). The test database gets the canonical roles from the
 * `production:rbac` seeding command, as 09k does; nothing here touches a real database.
 *
 * TPL-1 contract (`api/templates/{id}*`, `api/v1/work-template/templates/*`):
 *  - the owning company comes from the authenticated user, never from the request body, a query string or `X-Tenant-ID`;
 *  - a template of another company looks exactly like a missing one (read, versions, update, delete, apply) and nothing is
 *    written or applied afterwards;
 *  - every action needs the real, unrevoked `template.*` grant (no role-name shortcut);
 *  - a user without a company is refused; a template without an owning company is reachable by nobody;
 *  - the owner keeps full use of their own company's templates.
 *
 * SEC-Q1 contract (`api/auth/security/*`):
 *  - every count, rate, trend and the exported report cover only the reader's company; another company's users, events and
 *    cached figures change nothing; a `tenant_id` parameter is ignored;
 *  - missing / revoked `auth.security.read` and a user without a company are refused;
 *  - the six endpoints without a service implementation never answer 200 (no platform-wide report is opened here).
 */
#[Group('uat-recovery-09')]
class UatRecovery09lTpl1SecQ1TenantIsolationTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ==== TPL-1 ==============================================================================================================

    private function template(Tenant $tenant, string $name, array $attributes = []): Template
    {
        return Template::factory()->withComplexStructure()->create($attributes + [
            'tenant_id' => (string) $tenant->id,
            'template_name' => $name,
        ]);
    }

    private function templateBody(string $name): array
    {
        return [
            'name' => $name,
            'category' => 'design',
            'phases' => [[
                'name' => 'Phase', 'order' => 1,
                'tasks' => [['name' => 'Task', 'order' => 1, 'estimated_duration' => 3, 'dependencies' => [], 'conditional_tag' => null]],
            ]],
            'create_new_version' => true,
            'version_note' => 'changed',
        ];
    }

    private function templateState(): string
    {
        return $this->snapshotTables('templates', 'template_versions', 'project_tasks', 'project_phases');
    }

    public function test_a_foreign_template_looks_missing_on_every_route_and_nothing_is_written(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $projectA = $this->makeProject($this->a, 'A-PROJECT', ['pm_id' => (string) $ownerA->id]);
        $theirs = $this->template($this->b, 'B-SECRET-TEMPLATE');
        $absent = (string) Str::ulid();
        $before = $this->templateState();
        $events = DB::table('audit_logs')->count();

        foreach ([
            ['GET', '/api/v1/work-template/templates/%s', []],
            ['GET', '/api/templates/%s', []],
            ['GET', '/api/templates/%s/versions', []],
            ['PUT', '/api/v1/work-template/templates/%s', $this->templateBody('A-OVERWRITE')],
            ['PATCH', '/api/v1/work-template/templates/%s', $this->templateBody('A-OVERWRITE')],
            ['PUT', '/api/templates/%s', $this->templateBody('A-OVERWRITE')],
            ['PATCH', '/api/templates/%s', $this->templateBody('A-OVERWRITE')],
            ['DELETE', '/api/v1/work-template/templates/%s', []],
            ['DELETE', '/api/templates/%s', []],
            ['POST', '/api/templates/%s/apply', ['project_id' => (string) $projectA->id, 'mode' => 'full']],
        ] as [$method, $uri, $body]) {
            $this->assertForeignLooksMissing($ownerA, $method, sprintf($uri, $theirs->id), sprintf($uri, $absent), $body);
        }

        $this->assertSame($before, $this->templateState(), 'a refused foreign template must leave every template table untouched');
        $this->assertSame($events, DB::table('audit_logs')->count(), 'a refused foreign template must not record an event');
        $this->assertNull(Template::withTrashed()->findOrFail($theirs->id)->deleted_at);
        $this->assertSame('B-SECRET-TEMPLATE', Template::query()->findOrFail($theirs->id)->template_name);
    }

    public function test_the_list_shows_only_the_readers_company_whatever_the_request_says(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $this->template($this->a, 'A-OWN-TEMPLATE');
        $this->template($this->b, 'B-SECRET-TEMPLATE');
        $this->template($this->b, 'B-SECRET-INACTIVE', ['is_active' => false]);

        foreach (['', '?tenant_id=' . $this->b->id, '?search=SECRET', '?is_active=0'] as $query) {
            $res = $this->callAs($ownerA, 'GET', '/api/v1/work-template/templates' . $query);
            $this->assertSame(200, $res->getStatusCode(), $query . ' ' . $res->getContent());
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent(), $query);
        }
        $names = array_column($this->callAs($ownerA, 'GET', '/api/v1/work-template/templates')->json('data.templates.data'), 'template_name');
        $this->assertSame(['A-OWN-TEMPLATE'], $names);
    }

    public function test_a_new_template_belongs_to_the_creators_company_not_to_the_requested_one(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $body = $this->templateBody('A-NEW-TEMPLATE') + ['tenant_id' => (string) $this->b->id];
        $res = $this->callAs($ownerA, 'POST', '/api/v1/work-template/templates', $body);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $row = DB::table('templates')->where('template_name', 'A-NEW-TEMPLATE')->first();
        $this->assertNotNull($row);
        $this->assertSame((string) $this->a->id, (string) $row->tenant_id);

        $ownerB = $this->persona($this->b, ['super_admin']);
        $this->assertSame(404, $this->callAs($ownerB, 'GET', '/api/v1/work-template/templates/' . $row->id)->getStatusCode());
    }

    public function test_the_owner_keeps_full_use_of_their_own_templates(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $projectA = $this->makeProject($this->a, 'A-PROJECT', ['pm_id' => (string) $ownerA->id]);
        $mine = $this->template($this->a, 'A-OWN-TEMPLATE');

        $this->assertSame(200, $this->callAs($ownerA, 'GET', '/api/v1/work-template/templates/' . $mine->id)->getStatusCode());
        $this->assertSame(200, $this->callAs($ownerA, 'GET', '/api/templates/' . $mine->id . '/versions')->getStatusCode());

        $res = $this->callAs($ownerA, 'PUT', '/api/v1/work-template/templates/' . $mine->id, $this->templateBody('A-RENAMED'));
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame('A-RENAMED', $mine->fresh()->template_name);
        $this->assertSame((string) $this->a->id, (string) $mine->fresh()->tenant_id);

        $res = $this->callAs($ownerA, 'POST', '/api/templates/' . $mine->id . '/apply', ['project_id' => (string) $projectA->id, 'mode' => 'full']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertGreaterThan(0, DB::table('project_tasks')->where('project_id', (string) $projectA->id)->count());

        $this->assertSame(200, $this->callAs($ownerA, 'DELETE', '/api/v1/work-template/templates/' . $mine->id)->getStatusCode());
        $this->assertSoftDeleted('templates', ['id' => $mine->id]);
    }

    public function test_a_template_of_the_readers_company_cannot_be_applied_to_another_companys_project(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $mine = $this->template($this->a, 'A-OWN-TEMPLATE');
        $projectB = $this->makeProject($this->b, 'B-SECRET-PROJECT');
        $before = $this->templateState();

        $res = $this->callAs($ownerA, 'POST', '/api/templates/' . $mine->id . '/apply', ['project_id' => (string) $projectB->id, 'mode' => 'full']);
        // Refused by the company-bound `project_id` rule (422) or by the task-creation authority (403); never applied.
        $this->assertContains($res->getStatusCode(), [403, 422]);
        $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        $this->assertSame($before, $this->templateState());
    }

    public function test_missing_and_revoked_template_grants_are_refused_and_nothing_changes(): void
    {
        $mine = $this->template($this->a, 'A-OWN-TEMPLATE');
        $before = $this->templateState();
        $cases = [
            ['PUT', '/api/templates/%s', $this->templateBody('X')],
            ['PUT', '/api/v1/work-template/templates/%s', $this->templateBody('X')],
            ['DELETE', '/api/templates/%s', []],
            ['DELETE', '/api/v1/work-template/templates/%s', []],
        ];

        // Never held: a member of A without any template grant.
        $nobody = $this->persona($this->a, []);
        $this->assertFalse($nobody->hasPermission('template.edit'));
        foreach ($cases as [$method, $uri, $body]) {
            $this->assertSame(403, $this->callAs($nobody, $method, sprintf($uri, $mine->id), $body)->getStatusCode(), "{$method} {$uri}");
        }
        foreach (['/api/templates/%s', '/api/templates/%s/versions', '/api/v1/work-template/templates/%s'] as $uri) {
            $this->assertSame(403, $this->callAs($nobody, 'GET', sprintf($uri, $mine->id))->getStatusCode(), $uri);
        }

        // Held, then the role is taken away.
        $owner = $this->persona($this->a, ['super_admin']);
        $this->assertTrue($owner->hasPermission('template.edit'));
        UserRole::query()->where('user_id', (string) $owner->id)->delete();
        foreach ($cases as [$method, $uri, $body]) {
            $this->assertSame(403, $this->callAs($owner->fresh(), $method, sprintf($uri, $mine->id), $body)->getStatusCode(), "{$method} {$uri}");
        }

        // Held, then the codes are durably revoked from the role (the H2b revocation ledger).
        $owner2 = $this->persona($this->a, ['super_admin']);
        $role = Role::query()->where('name', 'super_admin')->firstOrFail();
        foreach (['template.edit', 'template.delete', 'template.view'] as $code) {
            $this->revoke($role, $code);
        }
        foreach ($cases as [$method, $uri, $body]) {
            $this->assertSame(403, $this->callAs($owner2->fresh(), $method, sprintf($uri, $mine->id), $body)->getStatusCode(), "{$method} {$uri}");
        }

        $this->assertSame($before, $this->templateState());
    }

    public function test_a_user_without_a_company_cannot_reach_any_template_through_the_header(): void
    {
        $theirs = $this->template($this->b, 'B-SECRET-TEMPLATE');
        $nobody = $this->persona($this->a, ['super_admin'], null, ['tenant_id' => null]);
        $before = $this->templateState();

        foreach ([
            ['GET', '/api/v1/work-template/templates'],
            ['GET', '/api/v1/work-template/templates/' . $theirs->id],
            ['GET', '/api/templates/' . $theirs->id],
            ['PUT', '/api/templates/' . $theirs->id],
            ['DELETE', '/api/templates/' . $theirs->id],
            ['DELETE', '/api/v1/work-template/templates/' . $theirs->id],
        ] as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            \Laravel\Sanctum\Sanctum::actingAs($nobody);
            $this->actingAs($nobody, 'api');
            $res = $this->withHeaders(['X-Tenant-ID' => (string) $this->b->id, 'Accept' => 'application/json'])
                ->json($method, $uri, $method === 'PUT' ? $this->templateBody('X') : []);
            $this->assertContains($res->getStatusCode(), [400, 401, 403, 404], "{$method} {$uri}");
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent(), "{$method} {$uri}");
        }
        $this->assertSame($before, $this->templateState());
    }

    public function test_a_template_without_an_owning_company_is_reachable_by_nobody(): void
    {
        $orphan = Template::factory()->create(['tenant_id' => null, 'template_name' => 'ORPHAN-SECRET']);
        foreach ([$this->a, $this->b] as $tenant) {
            $owner = $this->persona($tenant, ['super_admin']);
            $this->assertSame(404, $this->callAs($owner, 'GET', '/api/v1/work-template/templates/' . $orphan->id)->getStatusCode());
            $this->assertSame(404, $this->callAs($owner, 'DELETE', '/api/templates/' . $orphan->id)->getStatusCode());
            $this->assertStringNotContainsString('ORPHAN-SECRET', (string) $this->callAs($owner, 'GET', '/api/v1/work-template/templates')->getContent());
        }
        $this->assertNull(Template::withTrashed()->findOrFail($orphan->id)->deleted_at);
    }

    public function test_template_names_are_unique_inside_a_company_only(): void
    {
        // A global rule would answer "name already exists" for another company's template: an existence oracle.
        $this->template($this->b, 'SHARED-NAME');
        $ownerA = $this->persona($this->a, ['super_admin']);
        $res = $this->callAs($ownerA, 'POST', '/api/v1/work-template/templates', $this->templateBody('SHARED-NAME'));
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());

        $again = $this->callAs($ownerA, 'POST', '/api/v1/work-template/templates', $this->templateBody('SHARED-NAME'));
        $this->assertSame(422, $again->getStatusCode());
        $this->assertSame(1, DB::table('templates')->where('tenant_id', (string) $this->a->id)->where('template_name', 'SHARED-NAME')->count());
    }

    public function test_the_service_refuses_to_apply_a_template_outside_its_company(): void
    {
        $theirs = $this->template($this->b, 'B-SECRET-TEMPLATE');
        $projectA = \Src\CoreProject\Models\Project::query()->findOrFail($this->makeProject($this->a, 'A-PROJECT')->id);
        $before = $this->templateState();

        try {
            app(\Src\WorkTemplate\Services\TemplateService::class)->applyTemplate((string) $theirs->id, (string) $projectA->id);
            $this->fail('a foreign template must not be applied');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame($before, $this->templateState());
        }
        $this->expectException(\InvalidArgumentException::class);
        app(\Src\WorkTemplate\Services\TemplateService::class)->createTemplate(['name' => 'X', 'category' => 'design'], 'u', '');
    }

    public function test_template_routes_without_an_implementation_never_answer_200_nor_write(): void
    {
        // Routed in src/WorkTemplate/routes/api.php to methods TemplateController does not have, and the legacy
        // ProjectTemplateController mutations whose `Request` type is not imported. Pinned dead: they carry no company binding.
        $ownerA = $this->persona($this->a, ['super_admin']);
        $theirs = $this->template($this->b, 'B-SECRET-TEMPLATE');
        $before = $this->templateState() . $this->snapshotTables('project_templates');

        foreach ([
            ['POST', '/api/v1/work-template/templates/%s/duplicate'],
            ['GET', '/api/v1/work-template/templates/%s/export'],
            ['POST', '/api/v1/work-template/templates/%s/versions'],
            ['PUT', '/api/v1/work-template/templates/%s/versions/' . Str::ulid() . '/activate'],
            ['POST', '/api/v1/work-template/templates/%s/apply'],
            ['GET', '/api/v1/work-template/search/templates?q=%s'],
            ['GET', '/api/v1/work-template/system/statistics?x=%s'],
            ['POST', '/api/templates?x=%s'],
            ['POST', '/api/templates/apply?x=%s'],
        ] as [$method, $uri]) {
            $res = $this->callAs($ownerA, $method, sprintf($uri, $theirs->id), ['name' => 'X', 'template_id' => (string) $theirs->id]);
            $this->assertGreaterThanOrEqual(400, $res->getStatusCode(), "{$method} {$uri}");
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent(), "{$method} {$uri}");
        }
        $this->assertSame($before, $this->templateState() . $this->snapshotTables('project_templates'));
    }

    // ==== SEC-Q1 =============================================================================================================

    private const SECURITY_REPORT_ROUTES = [
        '/api/auth/security/overview',
        '/api/auth/security/metrics?period=7d',
        '/api/auth/security/export-report?period=7d',
    ];

    private function event(Tenant $tenant, User $user, string $action, int $times = 1, ?Carbon $at = null): void
    {
        $at ??= Carbon::now()->subHours(2);
        for ($i = 0; $i < $times; $i++) {
            DB::table('audit_logs')->insert([
                'user_id' => (string) $user->id,
                'action' => $action,
                'entity_type' => 'Authentication',
                'entity_id' => (string) $user->id,
                'tenant_id' => (string) $tenant->id,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }

    /** Company A: 2 users (1 with MFA), 1 failed and 3 successful logins, 1 suspicious request, 2 uploads, 1 admin action. */
    private function seedCompanyA(): User
    {
        $reader = $this->persona($this->a, ['super_admin'], null, ['last_login_at' => Carbon::now()->subDay(), 'mfa_enabled' => true]);
        $this->persona($this->a, [], null, ['last_login_at' => Carbon::now()->subDays(60)]);
        $this->event($this->a, $reader, 'login_failure');
        $this->event($this->a, $reader, 'login_failed');
        $this->event($this->a, $reader, 'login_success', 3);
        $this->event($this->a, $reader, 'suspicious_request');
        $this->event($this->a, $reader, 'file_upload_success', 2);
        $this->event($this->a, $reader, 'admin_role_change');

        return $reader;
    }

    /** Company B: many users and a flood of events that would turn every A figure if counted. */
    private function seedCompanyB(): User
    {
        $readerB = $this->persona($this->b, ['super_admin'], null, ['last_login_at' => Carbon::now()->subHour(), 'mfa_enabled' => true]);
        for ($i = 0; $i < 5; $i++) {
            $this->persona($this->b, [], null, ['last_login_at' => Carbon::now()->subHour(), 'mfa_enabled' => true]);
        }
        foreach (['login_failure', 'login_failed', 'suspicious_request', 'unusual_login', 'file_upload_failed', 'admin_delete_user', 'login_success'] as $action) {
            $this->event($this->b, $readerB, $action, 120);
        }

        return $readerB;
    }

    /** @return array<string, mixed> the figures of the three report endpoints, without per-request timestamps */
    private function figures(User $reader, string $suffix = ''): array
    {
        $out = [];
        foreach (self::SECURITY_REPORT_ROUTES as $uri) {
            $res = $this->callAs($reader, 'GET', $uri . ($suffix === '' ? '' : (str_contains($uri, '?') ? '&' : '?') . $suffix));
            $this->assertSame(200, $res->getStatusCode(), $uri . ' ' . $res->getContent());
            $data = $res->json('data');
            unset($data['generated_at'], $data['report']['period']);
            $out[$uri] = $data;
        }

        return $out;
    }

    public function test_the_security_report_counts_only_the_readers_company(): void
    {
        $readerA = $this->seedCompanyA();
        $alone = $this->figures($readerA);

        $overview = $alone['/api/auth/security/overview'];
        $this->assertSame(2, $overview['total_users']);
        $this->assertSame(1, $overview['active_users']);
        $this->assertSame(1, $overview['failed_logins_24h']);
        $this->assertSame(1, $overview['suspicious_activities_24h']);
        $this->assertSame(1, $overview['mfa_enabled_users']);
        $summary = $alone['/api/auth/security/export-report?period=7d']['report']['summary'];
        $this->assertSame(['failed_logins' => 1, 'suspicious_requests' => 1, 'file_upload_attempts' => 2, 'admin_actions' => 1], $summary);
        $metrics = $alone['/api/auth/security/metrics?period=7d'];
        $this->assertEquals(75, $metrics['login_success_rate']);
        $this->assertEquals(50, $metrics['mfa_adoption_rate']);
        $this->assertSame('Minimal', $metrics['threat_level']);

        // B's flood, B reading first (warming any cache), and a request naming B: A's figures do not move.
        Cache::flush();
        $readerB = $this->seedCompanyB();
        $this->figures($readerB);
        $this->assertSame($alone, $this->figures($readerA));
        $this->assertSame($alone, $this->figures($readerA, 'tenant_id=' . $this->b->id));

        // And B sees B's, not A's nor a sum.
        $b = $this->figures($readerB);
        $this->assertSame(6, $b['/api/auth/security/overview']['total_users']);
        $this->assertSame(120, $b['/api/auth/security/export-report?period=7d']['report']['summary']['suspicious_requests']);
        $this->assertSame('Critical', $b['/api/auth/security/metrics?period=7d']['threat_level']);
    }

    public function test_events_without_a_company_are_not_counted_for_any_company(): void
    {
        $readerA = $this->seedCompanyA();
        $alone = $this->figures($readerA);
        Cache::flush();
        DB::table('audit_logs')->insert(array_fill(0, 40, [
            'user_id' => (string) $readerA->id, 'action' => 'suspicious_request', 'entity_type' => 'System', 'tenant_id' => null,
            'created_at' => Carbon::now()->subHour(), 'updated_at' => Carbon::now()->subHour(),
        ]));
        $this->assertSame($alone, $this->figures($readerA));
    }

    public function test_missing_and_revoked_security_grants_and_users_without_a_company_are_refused(): void
    {
        $this->seedCompanyA();
        $this->seedCompanyB();

        $member = $this->persona($this->a, ['Project Member']);
        $this->assertFalse($member->hasPermission('auth.security.read'));
        foreach (self::SECURITY_REPORT_ROUTES as $uri) {
            $this->assertSame(403, $this->callAs($member, 'GET', $uri)->getStatusCode(), $uri);
        }

        $owner = $this->persona($this->a, ['super_admin']);
        $this->assertTrue($owner->hasPermission('auth.security.read'));
        UserRole::query()->where('user_id', (string) $owner->id)->delete();
        foreach (self::SECURITY_REPORT_ROUTES as $uri) {
            $this->assertSame(403, $this->callAs($owner->fresh(), 'GET', $uri)->getStatusCode(), $uri);
        }

        $owner2 = $this->persona($this->a, ['super_admin']);
        $this->revoke(Role::query()->where('name', 'super_admin')->firstOrFail(), 'auth.security.read');
        foreach (self::SECURITY_REPORT_ROUTES as $uri) {
            $this->assertSame(403, $this->callAs($owner2->fresh(), 'GET', $uri)->getStatusCode(), $uri);
        }

        // Without a company: neither its own (none) nor B's through the header.
        $nobody = User::query()->whereKey($this->persona($this->a, [], null, ['tenant_id' => null])->id)->firstOrFail();
        UserRole::query()->create(['user_id' => (string) $nobody->id, 'role_id' => (string) Role::query()->where('name', 'Project Manager')->firstOrFail()->id]);
        foreach (self::SECURITY_REPORT_ROUTES as $uri) {
            foreach ([['X-Tenant-ID' => (string) $this->b->id], []] as $headers) {
                $this->app['auth']->forgetGuards();
                \Laravel\Sanctum\Sanctum::actingAs($nobody);
                $res = $this->withHeaders($headers + ['Accept' => 'application/json'])->getJson($uri);
                $this->assertContains($res->getStatusCode(), [400, 403], $uri);
                $this->assertStringNotContainsString('total_users', (string) $res->getContent(), $uri);
            }
        }
    }

    public function test_security_endpoints_without_an_implementation_never_answer_200(): void
    {
        $readerA = $this->seedCompanyA();
        $this->seedCompanyB();
        foreach ([
            '/api/auth/security/events/timeline', '/api/auth/security/failed-logins', '/api/auth/security/suspicious-activities',
            '/api/auth/security/user-status', '/api/auth/security/recommendations', '/api/auth/security/alerts',
        ] as $uri) {
            $res = $this->callAs($readerA, 'GET', $uri);
            $this->assertGreaterThanOrEqual(500, $res->getStatusCode(), $uri);
            $this->assertStringNotContainsString((string) $this->b->id, (string) $res->getContent(), $uri);
        }
    }

    public function test_the_controllers_hold_the_company_boundary_even_without_the_tenant_middleware(): void
    {
        // Defence in depth: the tenant middleware (TNT-HDR-1) already refuses a foreign header and a user without a company;
        // the controllers must not depend on it.
        $theirs = $this->template($this->b, 'B-SECRET-TEMPLATE');
        $this->seedCompanyB();
        $ownerA = $this->persona($this->a, ['super_admin']);
        $nobody = $this->persona($this->a, ['super_admin'], null, ['tenant_id' => null]);

        $request = \Illuminate\Http\Request::create('/api/templates/' . $theirs->id, 'GET', [], [], [], ['HTTP_X_TENANT_ID' => (string) $this->b->id]);
        $request->setUserResolver(static fn () => $ownerA);
        $res = app(\Src\WorkTemplate\Controllers\TemplateController::class)->show($request, (string) $theirs->id);
        $this->assertSame(404, $res->getStatusCode());
        $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());

        $request->attributes->set('tenant_id', (string) $this->b->id);
        $this->assertSame(403, app(\Src\WorkTemplate\Controllers\TemplateController::class)->show($request, (string) $theirs->id)->getStatusCode());

        $security = app(\App\Http\Controllers\Api\SecurityDashboardController::class);
        foreach ([$nobody, $ownerA] as $reader) {
            $request = \Illuminate\Http\Request::create('/api/auth/security/overview', 'GET', ['tenant_id' => (string) $this->b->id]);
            $request->setUserResolver(static fn () => $reader);
            if ($reader === $ownerA) {
                $request->attributes->set('tenant_id', (string) $this->b->id);
            }
            foreach ([
                $security->getSecurityOverview($request), $security->getSecurityMetrics($request), $security->exportSecurityReport($request),
                $security->getSecurityEventsTimeline($request), $security->getFailedLoginAttempts($request), $security->getSuspiciousActivities($request),
                $security->getUserSecurityStatus($request), $security->getSecurityRecommendations($request), $security->getSecurityAlerts($request),
            ] as $res) {
                $this->assertSame(403, $res->getStatusCode());
                $this->assertStringNotContainsString('total_users', (string) $res->getContent());
            }
        }
    }

    private function revoke(Role $role, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) $role->id,
            'permission_id' => (string) DB::table('permissions')->where('code', $code)->value('id'),
            'permission_code' => $code,
            'tenant_id' => null,
            'revoked_by_actor' => 'test',
            'reason' => 'UAT 09l revoked-permission case',
            'revoked_at' => now(),
        ]);
    }
}
