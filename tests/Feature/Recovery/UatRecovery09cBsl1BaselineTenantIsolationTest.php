<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRole;
use App\Support\BaselineTenantBoundary;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\CoreProject\Services\BaselineService;
use Src\RBAC\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\Traits\JoinsProjects;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09c — OWN-2026-024 BSL-1: tenant isolation of baselines (`api/v1/baselines/*`, `api/v1/projects/{p}/baselines*`,
 * variance, and the legacy `api/baselines*` / `api/projects/{p}/baselines*` surface).
 *
 * Before the repair every lookup was unscoped and the controller's permission check always answered "yes": a tenant-A Project
 * Manager changed and deleted tenant B's baselines, the report and variance reads returned B's figures, and on the legacy
 * surface a user holding only a legacy role name (no baseline permission) did the same.
 *
 * Contract: a baseline belongs to a tenant THROUGH ITS LIVE PROJECT; every action needs the canonical baseline.* permission;
 * a foreign id is a 404 identical to a missing one, before validation, with nothing written.
 *
 * Several baseline actions were already broken for the owning tenant before this repair (they answer 500). Repairing them is
 * not part of this change; the same-tenant test pins only what worked.
 */
#[Group('uat-recovery-09')]
class UatRecovery09cBsl1BaselineTenantIsolationTest extends TestCase
{
    use JoinsProjects;
    use RefreshDatabase;
    use TenantUserFactoryTrait;

    private const BY_ID = [
        ['GET', 'api/v1/baselines/{x}', 'baseline.view'],
        ['GET', 'api/v1/baselines/{x}/history', 'baseline.view'],
        ['GET', 'api/v1/baselines/{x}/compare/{y}', 'baseline.view'],
        ['PATCH', 'api/v1/baselines/{x}', 'baseline.edit'],
        ['PUT', 'api/v1/baselines/{x}', 'baseline.edit'],
        ['POST', 'api/v1/baselines/{x}/rebaseline', 'baseline.edit'],
        ['DELETE', 'api/v1/baselines/{x}', 'baseline.delete'],
    ];

    private const BY_PROJECT = [
        ['GET', 'api/v1/projects/{p}/baselines', 'baseline.view'],
        ['POST', 'api/v1/projects/{p}/baselines', 'baseline.create'],
        ['POST', 'api/v1/projects/{p}/baselines/from-current', 'baseline.create'],
        ['GET', 'api/v1/projects/{p}/baselines/report', 'baseline.view'],
        ['GET', 'api/v1/projects/{p}/baselines/current', 'baseline.view'],
        ['GET', 'api/v1/projects/{p}/variance', 'baseline.view'],
    ];

    /** Legacy surface. In the nested {baseline} routes the controller receives the FIRST segment as its id. */
    private const LEGACY = [
        ['GET', 'api/baselines/{x}', 'baseline.view'],
        ['GET', 'api/baselines/{x}/compare/{y}', 'baseline.view'],
        ['PATCH', 'api/baselines/{x}', 'baseline.edit'],
        ['PUT', 'api/baselines/{x}', 'baseline.edit'],
        ['DELETE', 'api/baselines/{x}', 'baseline.delete'],
        ['GET', 'api/projects/{p}/baselines', 'baseline.view'],
        ['POST', 'api/projects/{p}/baselines', 'baseline.create'],
        ['POST', 'api/projects/{p}/baselines/from-current', 'baseline.create'],
        ['GET', 'api/projects/{p}/baselines/report', 'baseline.view'],
        ['GET', 'api/projects/{x}/baselines/{y}', 'baseline.view'],
        ['PATCH', 'api/projects/{x}/baselines/{y}', 'baseline.edit'],
        ['PUT', 'api/projects/{x}/baselines/{y}', 'baseline.edit'],
        ['DELETE', 'api/projects/{x}/baselines/{y}', 'baseline.delete'],
    ];

    private const BODY = ['type' => 'execution', 'start_date' => '2026-02-01', 'end_date' => '2026-03-01', 'cost' => 5, 'note' => 'written by tenant A'];

    private Tenant $a;

    private Tenant $b;

    private User $pmA;

    private Project $pA;

    private Project $pB;

    /** @var array{x: string, y: string} */
    private array $ownA;

    /** @var array{x: string, y: string} */
    private array $ofB;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pmA = $this->persona('Project Manager');
        $this->pA = $this->makeProject($this->a, 'A-OWN-PROJECT');
        $this->joinProject($this->pA, $this->pmA); // OWN-2026-024 S0.29: baselines are read by who may see the project
        $this->pB = $this->makeProject($this->b, 'B-SECRET-PROJECT');
        $this->ownA = ['x' => $this->makeBaseline($this->pA, 'contract', 1, 'A-OWN-NOTE', 1111), 'y' => $this->makeBaseline($this->pA, 'contract', 2, 'A-OWN-NOTE-2', 2222)];
        // Contract baselines only: the report then needs no comparison; unrepaired, it answered 200 with B's figures (and the
        // default variance, which looks for an execution baseline, answered 200 with B's project dates and progress).
        $this->ofB = ['x' => $this->makeBaseline($this->pB, 'contract', 1, 'B-SECRET-NOTE', 987654), 'y' => $this->makeBaseline($this->pB, 'contract', 2, 'B-SECRET-NOTE-2', 987654)];
        DB::table('baseline_history')->insert([
            'baseline_id' => $this->ofB['x'], 'from_version' => 0, 'to_version' => 1, 'note' => 'B-SECRET-HISTORY',
            'created_by' => User::factory()->create(['tenant_id' => $this->b->id])->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_every_routed_baseline_action_is_covered_here(): void
    {
        $routed = [];
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with((string) $route->getActionName(), 'Src\\CoreProject\\Controllers\\BaselineController@')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $routed[] = $method . ' ' . $this->normalise($route->uri());
                }
            }
        }
        $covered = array_map(fn (array $c): string => $c[0] . ' ' . $this->normalise($c[1]), [...self::BY_ID, ...self::BY_PROJECT, ...self::LEGACY]);
        sort($routed);
        sort($covered);
        $this->assertSame($covered, $routed, 'a new baseline route must join the isolation tables');
    }

    public function test_foreign_baselines_cannot_be_read_changed_or_deleted_and_look_missing(): void
    {
        $before = $this->snapshot();
        foreach (self::BY_ID as [$m, $template]) {
            $body = in_array($m, ['GET', 'DELETE'], true) ? [] : self::BODY;
            $this->assertForeignLooksMissing($this->pmA, $m, $this->uri($template, $this->ofB), $this->uri($template, $this->missing()), $body);
        }
        $this->assertSame($before, $this->snapshot(), 'nothing written or deleted');
    }

    public function test_compare_needs_both_baselines_inside_the_tenant(): void
    {
        $missing = (string) Str::ulid();
        foreach ([[$this->ownA['x'], $this->ofB['x']], [$this->ofB['x'], $this->ownA['x']]] as [$left, $right]) {
            $res = $this->call_($this->pmA, 'GET', "/api/v1/baselines/{$left}/compare/{$right}");
            $this->assertSame(404, $res->getStatusCode(), $res->getContent());
            $this->assertStringNotContainsString('987654', (string) $res->getContent());
        }
        $this->assertSame(404, $this->call_($this->pmA, 'GET', "/api/v1/baselines/{$this->ownA['x']}/compare/{$missing}")->getStatusCode());
    }

    public function test_a_foreign_project_gives_no_baseline_list_report_current_variance_or_new_baseline(): void
    {
        $emptyB = $this->makeProject($this->b, 'B-SECRET-EMPTY');
        // `current` looks for an execution baseline, so one foreign project must have it.
        $executionB = $this->makeProject($this->b, 'B-SECRET-EXECUTION');
        $this->makeBaseline($executionB, 'execution', 1, 'B-SECRET-NOTE', 987654);
        $before = $this->snapshot();
        foreach ([$this->pB, $emptyB, $executionB] as $foreignProject) {
            foreach (self::BY_PROJECT as [$m, $template]) {
                $bodies = $m === 'GET' ? [[]] : [self::BODY, ['type' => 'not-a-type']];
                foreach ($bodies as $body) {
                    $this->assertForeignLooksMissing(
                        $this->pmA,
                        $m,
                        $this->uri($template, ['p' => (string) $foreignProject->id]),
                        $this->uri($template, ['p' => (string) Str::ulid()]),
                        $body
                    );
                }
            }
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_another_companys_member_cannot_read_report_or_variance(): void
    {
        $member = $this->persona('Project Member');
        $reads = ["/api/v1/projects/{$this->pB->id}/baselines/report", "/api/v1/projects/{$this->pB->id}/variance"];
        foreach ($reads as $read) {
            $res = $this->call_($member, 'GET', $read);
            $this->assertSame(404, $res->getStatusCode(), "{$read}: " . $res->getContent());
            $this->assertStringNotContainsString('987654', (string) $res->getContent());
            $this->assertStringNotContainsString('2026-12-31', (string) $res->getContent());
        }
    }

    public function test_the_legacy_surface_gives_a_legacy_role_name_nothing(): void
    {
        $legacy = $this->persona(null, 'admin');
        $before = $this->snapshot();
        foreach ([[$this->pA, $this->ownA], [$this->pB, $this->ofB]] as [$project, $ids]) {
            foreach (self::LEGACY as [$m, $template]) {
                $res = $this->call_($legacy, $m, $this->uri($template, $ids + ['p' => (string) $project->id]), self::BODY);
                $this->assertSame(403, $res->getStatusCode(), "{$m} {$template}: " . $res->getContent());
                $this->assertStringNotContainsString('SECRET', (string) $res->getContent());
            }
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_legacy_surface_stays_inside_the_tenant_for_real_permission_holders(): void
    {
        $holder = $this->persona(null, 'admin');
        $this->grantThroughTestRole($holder, ['project.view', 'baseline.view', 'baseline.create', 'baseline.edit', 'baseline.delete'], 's09c-legacy-holder');
        $this->joinProject($this->pA, $holder); // OWN-2026-024 S0.29
        $holder = $holder->fresh();
        $before = $this->snapshot();
        foreach (self::LEGACY as [$m, $template]) {
            $res = $this->call_($holder, $m, $this->uri($template, $this->ofB + ['p' => (string) $this->pB->id]), self::BODY);
            $this->assertSame(404, $res->getStatusCode(), "{$m} {$template}: " . $res->getContent());
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        }
        $this->assertSame($before, $this->snapshot());

        $res = $this->call_($holder, 'DELETE', "/api/baselines/{$this->ownA['y']}");
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertNull(DB::table('baselines')->where('id', $this->ownA['y'])->first());
    }

    public function test_each_action_needs_its_own_permission(): void
    {
        $codes = ['baseline.view', 'baseline.create', 'baseline.edit', 'baseline.delete'];
        $before = $this->snapshot();
        foreach ($codes as $i => $missingCode) {
            // Holds every other baseline code, and a legacy role name so the parameterless legacy gate lets the request in.
            $actor = $this->persona(null, 'admin');
            $this->grantThroughTestRole($actor, array_values(array_diff($codes, [$missingCode])), 's09c-without-' . $i);
            $actor = $actor->fresh();
            foreach ([...self::BY_ID, ...self::BY_PROJECT, ...self::LEGACY] as [$m, $template, $needs]) {
                if ($needs !== $missingCode) {
                    continue;
                }
                $res = $this->call_($actor, $m, $this->uri($template, $this->ownA + ['p' => (string) $this->pA->id]), self::BODY);
                $this->assertSame(403, $res->getStatusCode(), "without {$missingCode}: {$m} {$template}: " . $res->getContent());
            }
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_controller_itself_checks_the_permission_without_the_route_gate(): void
    {
        // The v1 routes also gate on a permission; the controller must not depend on that.
        $this->withoutMiddleware(\App\Http\Middleware\RoleBasedAccessControlMiddleware::class);
        $codes = ['baseline.view', 'baseline.create', 'baseline.edit', 'baseline.delete'];
        $before = $this->snapshot();
        foreach ($codes as $i => $missingCode) {
            $actor = $this->persona(null);
            $this->grantThroughTestRole($actor, array_values(array_diff($codes, [$missingCode])), 's09c-controller-' . $i);
            $actor = $actor->fresh();
            foreach ([...self::BY_ID, ...self::BY_PROJECT] as [$m, $template, $needs]) {
                if ($needs !== $missingCode) {
                    continue;
                }
                $res = $this->call_($actor, $m, $this->uri($template, $this->ownA + ['p' => (string) $this->pA->id]), self::BODY);
                $this->assertSame(403, $res->getStatusCode(), "without {$missingCode}: {$m} {$template}: " . $res->getContent());
            }
        }
        $this->assertSame($before, $this->snapshot());

        // Positive control: with the code, the controller does not refuse the same reads.
        $reader = $this->persona(null);
        $this->grantThroughTestRole($reader, ['baseline.view'], 's09c-controller-reader');
        $reader = $reader->fresh();
        foreach ([...self::BY_ID, ...self::BY_PROJECT] as [$m, $template]) {
            if ($m === 'GET') {
                $res = $this->call_($reader, $m, $this->uri($template, $this->ownA + ['p' => (string) $this->pA->id]));
                $this->assertNotSame(403, $res->getStatusCode(), "{$template}: " . $res->getContent());
            }
        }
    }

    public function test_revoking_the_grant_takes_effect_and_a_user_without_a_company_gets_nothing(): void
    {
        $actor = $this->persona(null, 'admin');
        $this->grantThroughTestRole($actor, ['project.view', 'baseline.delete'], 's09c-revocable');
        $this->joinProject($this->pA, $actor); // OWN-2026-024 S0.29
        $actor = $actor->fresh();
        $this->assertSame(200, $this->call_($actor, 'DELETE', "/api/baselines/{$this->ownA['y']}")->getStatusCode());
        UserRole::query()->where('user_id', (string) $actor->id)->delete();
        $this->assertSame(403, $this->call_($actor->fresh(), 'DELETE', "/api/baselines/{$this->ownA['x']}")->getStatusCode());

        $homeless = $this->persona('Project Manager');
        DB::table('users')->where('id', $homeless->id)->update(['tenant_id' => null]);
        $homeless = $homeless->fresh();

        try {
            BaselineTenantBoundary::authorize($homeless, 'baseline.view');
            $this->fail('the boundary accepted a user without a company');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $before = $this->snapshot();
        foreach (self::BY_ID as [$m, $template]) {
            $res = $this->call_($homeless, $m, $this->uri($template, $this->ofB), self::BODY, (string) $this->b->id);
            $this->assertContains($res->getStatusCode(), [401, 403], "{$m} {$template}: " . $res->getContent());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_baselines_of_a_deleted_project_are_unreachable(): void
    {
        DB::table('projects')->where('id', $this->pA->id)->update(['deleted_at' => now()]);
        $before = $this->snapshot();
        foreach ([...self::BY_ID, ...self::BY_PROJECT] as [$m, $template]) {
            $res = $this->call_($this->pmA, $m, $this->uri($template, $this->ownA + ['p' => (string) $this->pA->id]), self::BODY);
            $this->assertSame(404, $res->getStatusCode(), "{$m} {$template}: " . $res->getContent());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_rebaseline_cannot_link_a_change_request_of_another_company_or_project(): void
    {
        $otherA = $this->makeProject($this->a, 'A-OTHER');
        foreach ([$this->makeChangeRequest($this->pB), $this->makeChangeRequest($otherA), (string) Str::ulid()] as $linked) {
            $res = $this->call_($this->pmA, 'POST', "/api/v1/baselines/{$this->ownA['x']}/rebaseline", ['linked_contract_id' => $linked]);
            $this->assertSame(422, $res->getStatusCode(), $res->getContent());
        }
        $res = $this->call_($this->pmA, 'POST', "/api/v1/baselines/{$this->ownA['x']}/rebaseline", ['linked_contract_id' => $this->makeChangeRequest($this->pA)]);
        $this->assertNotContains($res->getStatusCode(), [403, 404, 422], 'an own change request passes the checks: ' . $res->getContent());
    }

    public function test_the_owning_company_keeps_everything_that_worked_before(): void
    {
        $report = $this->call_($this->pmA, 'GET', "/api/v1/projects/{$this->pA->id}/baselines/report");
        $this->assertSame(200, $report->getStatusCode(), $report->getContent());
        $this->assertSame($this->ownA['y'], $report->json('data.report.contract_baseline.id'), $report->getContent());

        // Variance answers 200 only while no baseline of the requested type exists (default: execution).
        $member = $this->persona('Project Member');
        $this->joinProject($this->pA, $member);
        foreach ([$this->pmA, $member] as $reader) {
            $variance = $this->call_($reader, 'GET', "/api/v1/projects/{$this->pA->id}/variance");
            $this->assertSame(200, $variance->getStatusCode(), $variance->getContent());
            $this->assertSame((string) $this->pA->id, $variance->json('data.variance.project_id'));
        }

        $empty = $this->makeProject($this->a, 'A-EMPTY');
        $this->joinProject($empty, $this->pmA);
        $this->assertSame(200, $this->call_($this->pmA, 'GET', "/api/v1/projects/{$empty->id}/baselines")->getStatusCode());
        $this->assertSame(404, $this->call_($this->pmA, 'GET', "/api/v1/projects/{$empty->id}/baselines/current")->getStatusCode());

        // The write persists; the response of this action already failed before the repair (not asserted).
        $author = DB::table('baselines')->where('id', $this->ownA['x'])->value('created_by');
        $this->call_($this->pmA, 'PATCH', "/api/v1/baselines/{$this->ownA['x']}", [
            'note' => 'updated by A', 'project_id' => (string) $this->pB->id, 'created_by' => (string) $this->pmA->id,
            'linked_contract_id' => $this->makeChangeRequest($this->pB),
        ]);
        $row = DB::table('baselines')->where('id', $this->ownA['x'])->first();
        $this->assertSame('updated by A', $row->note);
        $this->assertSame((string) $this->pA->id, $row->project_id);
        $this->assertSame($author, $row->created_by);
        $this->assertNull($row->linked_contract_id);

        $this->assertSame(200, $this->call_($this->pmA, 'DELETE', "/api/v1/baselines/{$this->ownA['y']}")->getStatusCode());
        $this->assertNull(DB::table('baselines')->where('id', $this->ownA['y'])->first());
    }

    public function test_the_baseline_service_refuses_a_project_outside_the_given_company(): void
    {
        $service = app(BaselineService::class);
        $before = $this->snapshot();
        foreach ([(string) $this->a->id, ''] as $tenantId) {
            $calls = [
                'create' => fn () => $service->createBaselineFromProject((string) $this->pB->id, $tenantId, 'contract', (string) $this->pmA->id),
                'variance' => fn () => $service->calculateProjectVariance((string) $this->pB->id, $tenantId, 'contract'),
                'report' => fn () => $service->getProjectBaselineReport((string) $this->pB->id, $tenantId),
            ];
            foreach ($calls as $name => $call) {
                try {
                    $call();
                    $this->fail("{$name} accepted tenant '{$tenantId}' for a foreign project");
                } catch (ModelNotFoundException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        $this->assertSame($before, $this->snapshot());

        $created = $service->createBaselineFromProject((string) $this->pA->id, (string) $this->a->id, 'contract', (string) $this->pmA->id);
        $this->assertSame(3, (int) $created->version);
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<string, mixed> $body */
    private function assertForeignLooksMissing(User $actor, string $method, string $foreignUri, string $missingUri, array $body): void
    {
        $foreign = $this->call_($actor, $method, $foreignUri, $body);
        $absent = $this->call_($actor, $method, $missingUri, $body);
        $this->assertSame(404, $foreign->getStatusCode(), "{$method} {$foreignUri}: " . $foreign->getContent());
        $this->assertSame($this->shape($absent), $this->shape($foreign), "{$method} {$foreignUri}: a foreign id must look exactly like a missing one");
        $this->assertStringNotContainsString('B-SECRET', (string) $foreign->getContent());
        $this->assertStringNotContainsString('987654', (string) $foreign->getContent());
    }

    private function persona(?string $role, ?string $legacyRole = null): User
    {
        $attributes = ['tenant_id' => $this->a->id, 'is_active' => true];
        if ($legacyRole !== null) {
            $attributes['role'] = $legacyRole;
        }
        $u = User::factory()->create($attributes);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => (string) $u->id, 'role_id' => (string) Role::query()->where('name', $role)->firstOrFail()->id]);
        }

        return $u->fresh();
    }

    private function makeProject(Tenant $tenant, string $name): Project
    {
        return Project::factory()->create(['tenant_id' => $tenant->id, 'name' => $name, 'status' => 'active', 'progress' => 0, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    }

    private function makeBaseline(Project $p, string $type, int $version, string $note, int $cost): string
    {
        $id = (string) Str::ulid();
        DB::table('baselines')->insert([
            'id' => $id, 'project_id' => $p->id, 'type' => $type, 'start_date' => '2026-01-01', 'end_date' => '2026-06-30', 'cost' => $cost,
            'version' => $version, 'note' => $note, 'created_by' => User::factory()->create(['tenant_id' => $p->tenant_id])->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function makeChangeRequest(Project $p): string
    {
        return (string) \App\Models\ChangeRequest::factory()->create([
            'tenant_id' => $p->tenant_id,
            'project_id' => $p->id,
            'requested_by' => User::factory()->create(['tenant_id' => $p->tenant_id])->id,
        ])->id;
    }

    /** @return array{x: string, y: string} */
    private function missing(): array
    {
        return ['x' => (string) Str::ulid(), 'y' => (string) Str::ulid()];
    }

    /** @param array<string, string> $ids */
    private function uri(string $template, array $ids): string
    {
        $replace = [];
        foreach ($ids as $key => $value) {
            $replace['{' . $key . '}'] = $value;
        }

        return '/' . strtr($template, $replace);
    }

    private function normalise(string $uri): string
    {
        return (string) preg_replace('/\{[^}]+\}/', '{}', $uri);
    }

    private function snapshot(): string
    {
        return json_encode([
            DB::table('baselines')->orderBy('id')->get(),
            DB::table('baseline_history')->orderBy('id')->get(),
        ]) ?: '';
    }

    private function shape(TestResponse $r): string
    {
        return $r->getStatusCode() . ':' . preg_replace('/[0-9A-HJKMNP-TV-Z]{26}|req_[a-z0-9]+/i', 'X', (string) $r->getContent());
    }

    /** @param array<string, mixed> $d */
    private function call_(User $u, string $m, string $uri, array $d = [], ?string $tenantHeader = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => $tenantHeader ?? (string) $u->tenant_id, 'Accept' => 'application/json'])
            ->json($m, $uri, in_array($m, ['GET', 'DELETE'], true) ? [] : $d);
    }
}
