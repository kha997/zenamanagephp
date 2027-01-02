<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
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
 * OWN-2026-024 O-8, Owner decision QĐ-O8-1c "Chọn B1" (2026-12-11).
 *
 * The four routes O-8 phase 1b held back move from the parameterless role-name `rbac` gate to canonical, revocable codes:
 * - `GET api/projects` and `GET api/projects/{project}` need `project.view`. Finance is granted `project.view` (the only grant
 *   in B1), so it keeps reading projects; site_engineer, Project Manager and Project Member already hold it.
 * - `POST api/tasks/bulk/export` and `POST api/projects/bulk/export` need `work.export`, held by the Owner (super_admin) and
 *   Project Manager. Finance and site_engineer, who exported by role name before, lose export on purpose. Nothing else is
 *   granted.
 */
#[Group('uat-recovery-17')]
class UatRecovery17eO8B1ProjectReadExportGatesTest extends TestCase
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
        $this->project = $this->makeProject($this->a, 'Dự án B1', ['pm_id' => (string) $this->people['Project Manager']->id]);
        // Every persona is a team member: `ProjectController@show` separately limits one project to its team (unchanged by B1).
        foreach (self::ROLES as $role) {
            $this->addParticipant($this->project, $this->people[$role]);
        }
        Task::factory()->create([
            'tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'name' => 'Việc B1', 'title' => 'Việc B1',
            'created_by' => $this->people['Project Manager']->id,
        ]);
    }

    private function hit(User $u, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->json($method, $uri, $data);
    }

    /** Response body as readable text: JSON is decoded so Vietnamese names are not hidden behind \\u escapes. */
    private function text(TestResponse $res): string
    {
        $decoded = json_decode((string) $res->getContent(), true);

        return $decoded === null ? (string) $res->getContent() : (string) json_encode($decoded, JSON_UNESCAPED_UNICODE);
    }

    private function revoke(string $role, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', $role)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
            'permission_code' => $code, 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17e revocation case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
    }

    public function test_finance_is_granted_project_view_and_nothing_else_new(): void
    {
        $codes = DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.name', 'Finance')->pluck('permissions.name')->all();
        $this->assertContains('project.view', $codes);
        $this->assertNotContains('work.export', $codes);
        $this->assertNotContains('work.export', DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.name', 'site_engineer')->pluck('permissions.name')->all());
    }

    public function test_every_canonical_role_reads_the_project_list_and_the_project(): void
    {
        foreach (self::ROLES as $role) {
            foreach (['/api/projects', "/api/projects/{$this->project->id}"] as $uri) {
                $res = $this->hit($this->people[$role], 'GET', $uri);
                $this->assertSame(200, $res->getStatusCode(), "$role GET $uri " . $res->getContent());
            }
        }
    }

    public function test_only_work_export_holders_export_and_finance_and_site_engineer_are_refused(): void
    {
        foreach (['super_admin', 'Project Manager'] as $role) {
            foreach (['/api/tasks/bulk/export', '/api/projects/bulk/export'] as $uri) {
                $res = $this->hit($this->people[$role], 'POST', $uri, ['format' => 'json']);
                $this->assertSame(200, $res->getStatusCode(), "$role POST $uri " . $res->getContent());
            }
        }
        foreach (['Finance', 'site_engineer', 'Project Member'] as $role) {
            foreach (['/api/tasks/bulk/export', '/api/projects/bulk/export'] as $uri) {
                $res = $this->hit($this->people[$role], 'POST', $uri, ['format' => 'json']);
                $this->assertSame(403, $res->getStatusCode(), "$role POST $uri " . $res->getContent());
                $this->assertStringNotContainsString('Dự án B1', $this->text($res), "$role $uri");
                $this->assertStringNotContainsString('Việc B1', $this->text($res), "$role $uri");
            }
        }
    }

    public function test_the_other_export_path_stays_closed_to_finance_and_site_engineer(): void
    {
        // `api/auth/bulk/export/*` also needs auth.bulk.manage, which neither role holds: B1 leaves no export path open to them.
        foreach (['Finance', 'site_engineer', 'Project Member'] as $role) {
            foreach (['/api/auth/bulk/export/projects', '/api/auth/bulk/export/tasks'] as $uri) {
                $res = $this->hit($this->people[$role], 'GET', $uri . '?format=csv');
                $this->assertSame(403, $res->getStatusCode(), "$role GET $uri " . $res->getContent());
            }
        }
    }

    public function test_a_legacy_users_role_value_alone_no_longer_opens_these_routes(): void
    {
        $legacy = $this->people['legacy users.role admin'];
        foreach ([['GET', '/api/projects'], ['GET', "/api/projects/{$this->project->id}"], ['POST', '/api/tasks/bulk/export'], ['POST', '/api/projects/bulk/export']] as [$m, $uri]) {
            $this->assertSame(403, $this->hit($legacy, $m, $uri, ['format' => 'json'])->getStatusCode(), "$m $uri");
        }
    }

    public function test_revoked_codes_are_refused(): void
    {
        $this->revoke('Finance', 'project.view');
        $this->assertSame(403, $this->hit($this->people['Finance'], 'GET', '/api/projects')->getStatusCode());
        $this->assertSame(403, $this->hit($this->people['Finance'], 'GET', "/api/projects/{$this->project->id}")->getStatusCode());
        $this->revoke('Project Manager', 'work.export');
        $this->assertSame(403, $this->hit($this->people['Project Manager'], 'POST', '/api/projects/bulk/export', ['format' => 'json'])->getStatusCode());
        $this->assertSame(403, $this->hit($this->people['Project Manager'], 'POST', '/api/tasks/bulk/export', ['format' => 'json'])->getStatusCode());
    }

    public function test_another_company_sees_and_exports_nothing_of_company_a(): void
    {
        $pmB = $this->persona($this->b, ['Project Manager']);
        $this->assertContains($this->hit($pmB, 'GET', "/api/projects/{$this->project->id}")->getStatusCode(), [403, 404]);
        // Control: the check can see the name when it is there (company A's own PM).
        $this->assertStringContainsString('Dự án B1', $this->text($this->hit($this->people['Project Manager'], 'GET', '/api/projects')));
        $this->assertStringNotContainsString('Dự án B1', $this->text($this->hit($pmB, 'GET', '/api/projects')));
        $this->assertStringNotContainsString('Dự án B1', $this->text($this->hit($pmB, 'POST', '/api/projects/bulk/export', ['format' => 'json'])));
        $this->assertStringNotContainsString('Việc B1', $this->text($this->hit($pmB, 'POST', '/api/tasks/bulk/export', ['format' => 'json'])));
    }

    public function test_the_routes_carry_a_permission_code_and_not_the_parameterless_gate(): void
    {
        $expected = [
            'GET api/projects' => 'project.view',
            'GET api/projects/{project}' => 'project.view',
            'POST api/tasks/bulk/export' => 'work.export',
            'POST api/projects/bulk/export' => 'work.export',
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
        $this->assertTrue(Route::has('projects.index'));
        $this->assertTrue(Route::has('projects.show'));
    }
}
