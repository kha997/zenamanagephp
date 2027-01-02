<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\CoreProject\Events\ProjectUpdated;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\JoinsProjects;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09b — OWN-2026-024 PRJ-1 (Owner approved the repair after the CMP-1 independent review): tenant isolation of
 * the v1 project API (`api/v1/projects`, Src ProjectController).
 *
 * Before the repair the list returned EVERY company's projects with their components to any `project.view` holder (seeded
 * Project Member), and update / delete worked on another company's project by id (the seeded Project Manager could rewrite it).
 *
 * Contract: the actor's tenant bounds list, read, update and delete; a foreign id is a 404 identical to a missing one, before
 * validation; nothing is written and no event fires. Components are embedded in project responses only for `component.read`
 * holders and only inside the component tenant boundary (same project as the parent).
 */
#[Group('uat-recovery-09')]
class UatRecovery09bPrj1ProjectTenantIsolationTest extends TestCase
{
    use JoinsProjects;
    use RefreshDatabase;
    use TenantUserFactoryTrait;

    private Tenant $a;

    private Tenant $b;

    private User $pmA;

    private User $memberA;

    private User $managerA;

    private Project $pA;

    private Project $pB;

    private Project $emptyB;

    private string $cA;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pmA = $this->persona('Project Manager');
        $this->memberA = $this->persona('Project Member');
        // A tenant-A actor holding every project write code, so only the tenant boundary can refuse it.
        $this->managerA = $this->persona(null);
        $this->grantThroughTestRole($this->managerA, ['project.view', 'project.update', 'project.delete'], 's09b-project-admin');
        $this->managerA = $this->managerA->fresh();
        $this->pA = Project::factory()->create(['tenant_id' => $this->a->id, 'pm_id' => $this->pmA->id, 'name' => 'A-OWN-PROJECT', 'status' => 'active', 'progress' => 10]);
        $this->pB = Project::factory()->create(['tenant_id' => $this->b->id, 'name' => 'B-SECRET-PROJECT', 'description' => 'B-SECRET-DESCRIPTION', 'status' => 'active', 'progress' => 10]);
        $this->emptyB = Project::factory()->create(['tenant_id' => $this->b->id, 'name' => 'B-EMPTY-PROJECT']);
        $this->takesPartInA($this->memberA);
        $this->joinProject($this->pA, $this->managerA); // OWN-2026-024 S0.29: a project is changed by who may see it
        $this->cA = $this->makeComponent($this->pA, 'A-ROOT-COMPONENT');
        $this->makeComponent($this->pB, 'B-SECRET-COMPONENT');
    }

    /** OWN-2026-024 S0.27: the list holds the projects the reader takes part in, so the readers take part in project A. */
    private function takesPartInA(User $user): void
    {
        DB::table('project_user_roles')->insert([
            'id' => (string) Str::ulid(), 'project_id' => (string) $this->pA->id, 'user_id' => (string) $user->id,
            'role_id' => (string) DB::table('user_roles')->where('user_id', $user->id)->value('role_id'), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_project_list_returns_only_the_actors_company(): void
    {
        foreach (['', '?search=B-SECRET', '?search=SECRET&per_page=100', '?status=active'] as $query) {
            $res = $this->call_($this->memberA, 'GET', '/api/v1/projects' . $query);
            $this->assertSame(200, $res->getStatusCode(), $res->getContent());
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent(), $query);
            $this->assertStringNotContainsString('B-EMPTY', (string) $res->getContent(), $query);
        }
        $res = $this->call_($this->memberA, 'GET', '/api/v1/projects?per_page=100');
        $this->assertSame(1, $res->json('data.pagination.total'), 'the total counts only own projects');
        $this->assertStringContainsString('A-OWN-PROJECT', (string) $res->getContent());
        $this->assertStringContainsString('A-ROOT-COMPONENT', (string) $res->getContent(), 'a component.read holder still sees own components');
    }

    public function test_a_foreign_project_cannot_be_read_updated_or_deleted_and_looks_missing(): void
    {
        Event::fake([ProjectUpdated::class]);
        $before = $this->snapshot();
        $missing = (string) Str::ulid();
        $cases = [
            ['GET', $this->pB, []],
            ['PATCH', $this->pB, ['description' => 'written by tenant A']],
            ['PUT', $this->pB, ['name' => 'renamed by tenant A', 'status' => 'active', 'progress' => 50]],
            ['PATCH', $this->pB, ['name' => 'A-OWN-PROJECT', 'status' => 'not-a-status']],
            ['DELETE', $this->emptyB, []],
            ['DELETE', $this->pB, []],
        ];
        foreach ($cases as [$m, $project, $body]) {
            $foreign = $this->call_($this->managerA, $m, "/api/v1/projects/{$project->id}", $body);
            $absent = $this->call_($this->managerA, $m, "/api/v1/projects/{$missing}", $body);
            $this->assertSame(404, $foreign->getStatusCode(), "{$m}: " . $foreign->getContent());
            $this->assertSame($this->shape($absent), $this->shape($foreign), "{$m}: a foreign id must look exactly like a missing one");
            $this->assertStringNotContainsString('B-SECRET', (string) $foreign->getContent());
        }
        $this->assertSame(404, $this->call_($this->pmA, 'PATCH', "/api/v1/projects/{$this->pB->id}", ['description' => 'by the seeded PM'])->getStatusCode());
        $this->assertSame($before, $this->snapshot(), 'nothing written or deleted');
        Event::assertNotDispatched(ProjectUpdated::class);
    }

    public function test_same_tenant_holders_keep_updating_and_deleting_and_unauthorised_users_are_denied(): void
    {
        $res = $this->call_($this->managerA, 'PATCH', "/api/v1/projects/{$this->pA->id}", ['description' => 'updated by A']);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame('updated by A', DB::table('projects')->where('id', $this->pA->id)->value('description'));

        $empty = Project::factory()->create(['tenant_id' => $this->a->id, 'name' => 'A-EMPTY']);
        $this->joinProject($empty, $this->managerA, $this->memberA);
        $this->assertSame(403, $this->call_($this->memberA, 'PATCH', "/api/v1/projects/{$empty->id}", ['description' => 'x'])->getStatusCode());
        $this->assertSame(403, $this->call_($this->memberA, 'DELETE', "/api/v1/projects/{$empty->id}")->getStatusCode());
        $res = $this->call_($this->managerA, 'DELETE', "/api/v1/projects/{$empty->id}");
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSoftDeleted('projects', ['id' => $empty->id]); // hidden, no longer removed: S0.52, Owner decision
    }

    public function test_components_are_embedded_only_for_component_readers_and_only_inside_the_boundary(): void
    {
        // Rows a past exploit could have left behind: a foreign child under A's component, a same-tenant child of ANOTHER A
        // project under it, and a row in A's project stamped with tenant B.
        $otherA = Project::factory()->create(['tenant_id' => $this->a->id, 'name' => 'A-OTHER']);
        $this->makeComponent($this->pB, 'B-PLANTED-CHILD', $this->cA);
        $this->makeComponent($otherA, 'A-CROSS-PROJECT-CHILD', $this->cA);
        $this->makeComponent($this->pA, 'A-OWN-CHILD', $this->cA);
        $stamped = $this->makeComponent($this->pA, 'STAMPED-B-ROOT');
        DB::table('components')->where('id', $stamped)->update(['tenant_id' => $this->b->id]);

        $show = (string) $this->call_($this->memberA, 'GET', "/api/v1/projects/{$this->pA->id}")->getContent();
        $this->assertStringContainsString('A-ROOT-COMPONENT', $show);
        $this->assertStringContainsString('A-OWN-CHILD', $show);
        foreach (['B-PLANTED-CHILD', 'A-CROSS-PROJECT-CHILD', 'STAMPED-B-ROOT'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $show, 'show');
        }
        $list = (string) $this->call_($this->memberA, 'GET', '/api/v1/projects?per_page=100')->getContent();
        $this->assertStringNotContainsString('STAMPED-B-ROOT', $list);

        // project.view / project.update without component.read: the project is returned, no component is.
        $viewer = $this->persona(null);
        $this->grantThroughTestRole($viewer, ['project.view', 'project.update'], 's09b-viewer');
        $viewer = $viewer->fresh();
        $this->takesPartInA($viewer);
        foreach ([['GET', '/api/v1/projects', []], ['GET', "/api/v1/projects/{$this->pA->id}", []], ['PATCH', "/api/v1/projects/{$this->pA->id}", ['description' => 'by viewer']]] as [$m, $uri, $body]) {
            $res = $this->call_($viewer, $m, $uri, $body);
            $this->assertSame(200, $res->getStatusCode(), "{$m} {$uri}: " . $res->getContent());
            $this->assertStringContainsString('A-OWN-PROJECT', (string) $res->getContent());
            $this->assertStringNotContainsString('A-ROOT-COMPONENT', (string) $res->getContent(), "{$m} {$uri}");
        }
    }

    public function test_the_unscoped_recalculate_actions_stay_unrouted(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            $this->assertStringStartsNotWith('Src\\CoreProject\\Controllers\\ProjectController@recalculate', (string) $route->getActionName(), $route->uri());
        }
    }

    // ------------------------------------------------------------------ helpers

    private function persona(?string $role): User
    {
        $u = User::factory()->create(['tenant_id' => $this->a->id, 'is_active' => true]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => (string) $u->id, 'role_id' => (string) Role::query()->where('name', $role)->firstOrFail()->id]);
        }

        return $u->fresh();
    }

    private function makeComponent(Project $p, string $name, ?string $parent = null): string
    {
        $id = (string) Str::ulid();
        DB::table('components')->insert([
            'id' => $id, 'tenant_id' => $p->tenant_id, 'project_id' => $p->id, 'parent_component_id' => $parent, 'name' => $name,
            'type' => 'component', 'status' => 'active', 'priority' => 'medium', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function snapshot(): string
    {
        return json_encode(DB::table('projects')->orderBy('id')->get(['id', 'tenant_id', 'name', 'description', 'status', 'progress', 'updated_at'])) ?: '';
    }

    private function shape(TestResponse $r): string
    {
        return $r->getStatusCode() . ':' . preg_replace('/[0-9A-HJKMNP-TV-Z]{26}|req_[a-z0-9]+/i', 'X', (string) $r->getContent());
    }

    /** @param array<string, mixed> $d */
    private function call_(User $u, string $m, string $uri, array $d = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->json($m, $uri, $d);
    }
}
