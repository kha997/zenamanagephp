<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRole;
use App\Support\PlatformPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\CoreProject\Events\ComponentProgressUpdated;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\JoinsProjects;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09 — OWN-2026-024 CMP-1 (Owner: CMP1_LOCAL_REPAIR_APPROVED): component tenant isolation.
 *
 * Before the repair any holder of a component.* code (seeded Project Member: component.read; Project Manager: read/create/
 * update) could read, list, rename, delete and re-parent another company's components by id on `api/v1/…components…`, and
 * `api/components` (parameterless gate only) did the same for any legacy role name. The FormRequests also revealed foreign
 * ids and names through 422 messages before any check ran.
 *
 * Contract: the component's owning PROJECT is the tenant boundary. A cross-tenant id — project, component or parent — is
 * indistinguishable from a non-existent one (404 on the route object, the generic "invalid" 422 on a referenced id), nothing
 * is written and no event is dispatched. Every action needs the real, revocable canonical code (component.read / create /
 * update / delete) — on `api/components` too. Role names, users.role and platform-operator status grant nothing.
 */
#[Group('uat-recovery-09')]
class UatRecovery09Cmp1ComponentTenantIsolationTest extends TestCase
{
    use JoinsProjects;
    use RefreshDatabase;
    use TenantUserFactoryTrait;

    private Tenant $a;

    private Tenant $b;

    private User $pmA;

    private User $memberA;

    private User $plainA;

    private User $pmB;

    private Project $pA;

    private Project $pB;

    private string $cA;

    private string $cB;

    private string $childB;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pmA = $this->persona($this->a, 'Project Manager', 'project_manager');
        $this->memberA = $this->persona($this->a, 'Project Member', 'team_member');
        $this->plainA = $this->persona($this->a, null, 'admin'); // legacy users.role only, no canonical role
        $this->pmB = $this->persona($this->b, 'Project Manager', 'project_manager');
        $this->pA = Project::factory()->create(['tenant_id' => $this->a->id, 'pm_id' => $this->pmA->id]);
        $this->pB = Project::factory()->create(['tenant_id' => $this->b->id, 'pm_id' => $this->pmB->id]);
        $this->cA = $this->makeComponent($this->pA, 'A root');
        $this->cB = $this->makeComponent($this->pB, 'B secret');
        $this->childB = $this->makeComponent($this->pB, 'B child', $this->cB);
    }

    // ------------------------------------------------------------------ 1–4: list / read / modify / delete

    public function test_tenant_a_cannot_list_or_read_tenant_b_components_on_any_surface(): void
    {
        foreach ([
            "/api/v1/projects/{$this->pB->id}/components",
            "/api/v1/projects/{$this->pB->id}/components/tree",
            "/api/v1/components/{$this->cB}",
            "/api/components/{$this->cB}",
        ] as $uri) {
            foreach ([$this->memberA, $this->pmA] as $actor) {
                $res = $this->call_($actor, 'GET', $uri);
                $this->assertSame(404, $res->getStatusCode(), "{$uri}: " . $res->getContent());
                $this->assertStringNotContainsString('B secret', (string) $res->getContent());
            }
        }
        // The legacy tenant-wide list was never available (it crashed); it now answers 501 and carries no data at all.
        $res = $this->call_($this->pmA, 'GET', '/api/components');
        $this->assertSame(501, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringNotContainsString('B secret', (string) $res->getContent());
        $this->assertStringNotContainsString('B child', (string) $res->getContent());
    }

    public function test_tenant_a_cannot_modify_or_delete_tenant_b_components_and_nothing_changes(): void
    {
        Event::fake([ComponentProgressUpdated::class]);
        // The seeded PM has no component.delete: a delete is 403 before anything is looked up. The delete cases therefore also use
        // a tenant-A actor that does hold the code, so the tenant boundary itself is what refuses them.
        // users.role only lets it pass the unchanged parameterless `rbac` gate of the legacy surface (O-8); it grants nothing.
        $deleter = $this->persona($this->a, null, 'team_member');
        $this->grantThroughTestRole($deleter, ['component.delete'], 's09-component-deleter');
        $deleter = $deleter->fresh();
        $before = $this->snapshot();
        foreach (["/api/v1/components/{$this->childB}", "/api/components/{$this->childB}"] as $uri) {
            $this->assertSame(403, $this->call_($this->pmA, 'DELETE', $uri)->getStatusCode());
        }
        foreach ([
            [$this->pmA, 'PATCH', "/api/v1/components/{$this->cB}", ['name' => 'renamed by A', 'progress_percent' => 99]],
            [$deleter, 'DELETE', "/api/v1/components/{$this->childB}", []],
            [$this->pmA, 'PUT', "/api/components/{$this->cB}", ['name' => 'renamed by A']],
            [$deleter, 'DELETE', "/api/components/{$this->childB}", []],
        ] as [$actor, $m, $uri, $body]) {
            $res = $this->call_($actor, $m, $uri, $body);
            $this->assertSame(404, $res->getStatusCode(), "{$m} {$uri}: " . $res->getContent());
            $this->assertSame($before, $this->snapshot(), "{$m} {$uri}: nothing written");
        }
        Event::assertNotDispatched(ComponentProgressUpdated::class);
    }

    // ------------------------------------------------------------------ 5–7: create / parent / inference

    public function test_tenant_a_cannot_create_in_tenant_b_project_or_attach_a_tenant_b_parent(): void
    {
        Event::fake([ComponentProgressUpdated::class]);
        $before = $this->snapshot();

        $res = $this->call_($this->pmA, 'POST', "/api/v1/projects/{$this->pB->id}/components", ['name' => 'planted']);
        $this->assertSame(404, $res->getStatusCode(), $res->getContent());
        $res = $this->call_($this->pmA, 'POST', '/api/components', ['project_id' => $this->pB->id, 'name' => 'planted', 'type' => 'component', 'status' => 'active', 'priority' => 'medium']);
        $this->assertSame(501, $res->getStatusCode(), $res->getContent()); // never available; writes nothing

        // Foreign parent on an own-project create / update / App create.
        $res = $this->call_($this->pmA, 'POST', "/api/v1/projects/{$this->pA->id}/components", ['name' => 'child of B', 'parent_component_id' => $this->cB]);
        $this->assertSame(422, $res->getStatusCode(), $res->getContent());
        $res = $this->call_($this->pmA, 'PATCH', "/api/v1/components/{$this->cA}", ['parent_component_id' => $this->cB]);
        $this->assertSame(422, $res->getStatusCode(), $res->getContent());
        $res = $this->call_($this->pmA, 'POST', '/api/components', ['project_id' => $this->pA->id, 'parent_component_id' => $this->cB, 'name' => 'x', 'type' => 'component', 'status' => 'active', 'priority' => 'medium']);
        $this->assertSame(501, $res->getStatusCode(), $res->getContent());

        $this->assertSame($before, $this->snapshot(), 'no component planted or re-parented across tenants');
        Event::assertNotDispatched(ComponentProgressUpdated::class);

        // A body project_id can never redirect a v1 create into another project.
        $res = $this->call_($this->pmA, 'POST', "/api/v1/projects/{$this->pA->id}/components", ['name' => 'redirect', 'project_id' => $this->pB->id]);
        if ($res->getStatusCode() === 201) {
            $this->assertSame(0, DB::table('components')->where('project_id', $this->pB->id)->where('name', 'redirect')->count());
            DB::table('components')->where('project_id', $this->pA->id)->where('name', 'redirect')->delete();
        }
        $this->assertSame($before, $this->snapshot(), 'nothing reached another project');
    }

    public function test_responses_do_not_reveal_whether_a_foreign_object_exists(): void
    {
        $missing = (string) Str::ulid();
        $pairs = [
            ['GET', "/api/v1/components/{$this->cB}", "/api/v1/components/{$missing}", []],
            ['GET', "/api/v1/projects/{$this->pB->id}/components", "/api/v1/projects/{$missing}/components", []],
            ['POST', "/api/v1/projects/{$this->pB->id}/components", "/api/v1/projects/{$missing}/components", ['name' => 'x']],
            ['GET', "/api/components/{$this->cB}", "/api/components/{$missing}", []],
        ];
        foreach ($pairs as [$m, $foreign, $absent, $body]) {
            $f = $this->call_($this->pmA, $m, $foreign, $body);
            $n = $this->call_($this->pmA, $m, $absent, $body);
            $this->assertSame($n->getStatusCode(), $f->getStatusCode(), "{$m} {$foreign}");
            $this->assertSame($this->shape($n), $this->shape($f), "{$m} {$foreign}: body differs from a missing id");
        }
        // Referenced ids: a foreign parent gives the same 422 as a non-existent one.
        $f = $this->call_($this->pmA, 'POST', "/api/v1/projects/{$this->pA->id}/components", ['name' => 'p1', 'parent_component_id' => $this->cB]);
        $n = $this->call_($this->pmA, 'POST', "/api/v1/projects/{$this->pA->id}/components", ['name' => 'p1', 'parent_component_id' => $missing]);
        $this->assertSame(422, $f->getStatusCode());
        $this->assertSame($this->shape($n), $this->shape($f));
        // A foreign project's component NAME is not probed by the uniqueness rule: an own-project create with B's name works.
        $res = $this->call_($this->pmA, 'POST', "/api/v1/projects/{$this->pA->id}/components", ['name' => 'B secret', 'project_id' => $this->pB->id]);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());
    }

    // ------------------------------------------------------------------ 8: indirect services

    public function test_services_refuse_foreign_objects_outside_http(): void
    {
        Event::fake([ComponentProgressUpdated::class]);
        $before = $this->snapshot();
        $svc = new \Src\CoreProject\Services\ComponentService();
        $a = (string) $this->a->id;
        $calls = [
            fn () => $svc->updateComponent($this->cB, ['name' => 'svc rename'], $a),
            fn () => $svc->deleteComponent($this->childB, $a),
            fn () => $svc->createComponent((string) $this->pB->id, ['name' => 'svc plant'], $a),
            fn () => $svc->createComponent((string) $this->pA->id, ['name' => 'svc child', 'parent_component_id' => $this->cB], $a),
            fn () => $svc->bulkUpdateProgress([$this->cB => 50], $a),
            fn () => $svc->recalculateFromChildren($this->cB, $a),
            fn () => $svc->getComponentsList((string) $this->pB->id, [], $a),
            fn () => $svc->getComponentTree((string) $this->pB->id, $a),
            fn () => $svc->getProjectComponentStats((string) $this->pB->id, $a),
        ];
        foreach ($calls as $i => $call) {
            try {
                $out = $call();
                $leak = is_array($out) ? json_encode($out) : (is_object($out) && method_exists($out, 'toJson') ? $out->toJson() : (string) json_encode($out));
                $this->assertStringNotContainsString('B secret', (string) $leak, "service call #{$i} leaked");
                if (is_array($out) && array_key_exists('failed', $out)) {
                    $this->assertSame([], $out['updated'] ?? [], "service call #{$i} updated a foreign component");
                }
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                // expected: foreign object indistinguishable from a missing one
            }
        }
        $this->assertSame($before, $this->snapshot());
        Event::assertNotDispatched(ComponentProgressUpdated::class);
    }

    // ------------------------------------------------------------------ App surface delete, validation oracles, hierarchy

    public function test_app_delete_cannot_remove_components_by_role_name_or_across_tenants(): void
    {
        $before = $this->snapshot();
        // Legacy users.role only, same tenant and foreign tenant.
        $this->assertSame(403, $this->call_($this->plainA, 'DELETE', "/api/components/{$this->childB}")->getStatusCode());
        $this->assertSame(403, $this->call_($this->plainA, 'DELETE', "/api/components/{$this->cA}")->getStatusCode());
        // A holder of component.delete in tenant A cannot reach tenant B.
        $deleter = $this->persona($this->a, null, 'admin');
        $this->grantThroughTestRole($deleter, ['project.view', 'component.delete'], 's09-component-deleter');
        $this->joinProject($this->pA, $deleter); // OWN-2026-024 S0.29: a component is changed by who may see its project
        $this->assertSame(404, $this->call_($deleter->fresh(), 'DELETE', "/api/components/{$this->childB}")->getStatusCode());
        $this->assertSame(404, $this->call_($deleter->fresh(), 'DELETE', "/api/v1/components/{$this->childB}")->getStatusCode());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(200, $this->call_($deleter->fresh(), 'DELETE', "/api/components/{$this->cA}")->getStatusCode());
        $this->assertFalse(DB::table('components')->where('id', $this->cA)->exists());
    }

    public function test_update_validation_does_not_probe_other_companies_names_and_blocks_cycles(): void
    {
        // Another company's component name is not "taken".
        $res = $this->call_($this->pmA, 'PATCH', "/api/v1/components/{$this->cA}", ['name' => 'B secret']);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        // Same-project sibling names stay unique.
        $sibling = $this->makeComponent($this->pA, 'A sibling');
        $this->assertSame(422, $this->call_($this->pmA, 'PATCH', "/api/v1/components/{$sibling}", ['name' => 'B secret'])->getStatusCode());
        // A parent cycle and self-parenting are refused.
        $child = $this->makeComponent($this->pA, 'A child', $this->cA);
        foreach ([$child, $this->cA] as $parent) {
            $res = $this->call_($this->pmA, 'PATCH', "/api/v1/components/{$this->cA}", ['parent_component_id' => $parent]);
            $this->assertSame(422, $res->getStatusCode(), $res->getContent());
        }
        $this->assertNull(DB::table('components')->where('id', $this->cA)->value('parent_component_id'));
        // A foreign component with a foreign body reveals nothing: still 404, not a validation message.
        $this->assertSame(404, $this->call_($this->pmA, 'PATCH', "/api/v1/components/{$this->cB}", ['name' => 'B child', 'parent_component_id' => $this->childB])->getStatusCode());
    }

    public function test_task_component_reference_does_not_reveal_foreign_components(): void
    {
        $task = \App\Models\Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $this->pA->id, 'assignee_id' => null, 'status' => 'pending']);
        $missing = (string) Str::ulid();
        foreach ([['PUT', "/api/v1/tasks/{$task->id}", fn (string $id) => ['component_id' => $id]], ['GET', '/api/v1/tasks', fn (string $id) => ['component_id' => $id]]] as [$m, $uri, $body]) {
            $f = $this->call_($this->pmA, $m, $m === 'GET' ? $uri . '?component_id=' . $this->cB : $uri, $m === 'GET' ? [] : $body($this->cB));
            $n = $this->call_($this->pmA, $m, $m === 'GET' ? $uri . '?component_id=' . $missing : $uri, $m === 'GET' ? [] : $body($missing));
            $this->assertSame($this->shape($n), $this->shape($f), "{$m} {$uri} distinguishes a foreign component from a missing one");
        }
        $this->assertNull(DB::table('tasks')->where('id', $task->id)->value('component_id'));
    }

    public function test_task_creation_in_a_foreign_project_reveals_nothing_about_its_components(): void
    {
        $before = DB::table('tasks')->count();
        $payload = fn (string $component) => ['project_id' => (string) $this->pB->id, 'component_id' => $component, 'name' => 's09 foreign', 'start_date' => '2026-12-01', 'end_date' => '2026-12-05'];
        $f = $this->call_($this->pmA, 'POST', '/api/v1/tasks', $payload($this->cB));
        $n = $this->call_($this->pmA, 'POST', '/api/v1/tasks', $payload((string) Str::ulid()));
        $this->assertSame($this->shape($n), $this->shape($f), 'a foreign project + component must look like a missing component');
        $this->assertContains($f->getStatusCode(), [403, 404, 422]);
        $this->assertSame($before, DB::table('tasks')->count());
    }

    /** The unrouted legacy component code (unscoped queries) must stay unreachable until it uses the tenant boundary. */
    public function test_unscoped_legacy_component_code_stays_unreachable(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            $this->assertStringStartsNotWith('App\\Http\\Controllers\\ComponentController@', (string) $route->getActionName(), $route->uri());
            foreach ($route->gatherMiddleware() as $middleware) {
                $this->assertStringNotContainsString('component.access', (string) (is_string($middleware) ? $middleware : ''), $route->uri());
                $this->assertStringNotContainsString('ComponentAccessMiddleware', (string) (is_string($middleware) ? $middleware : ''), $route->uri());
            }
        }
        $users = [];
        foreach (['app', 'src', 'routes'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = (string) $file;
                if (!str_ends_with($path, '.php') || str_ends_with($path, 'app/Services/ComponentService.php') || str_ends_with($path, 'CustomServiceProvider.php')) {
                    continue;
                }
                if (preg_match('/\\bApp\\\\Services\\\\ComponentService\\b|app\\(\\s*[\'"]?\\\\?App\\\\Services\\\\ComponentService/', (string) file_get_contents($path)) === 1) {
                    $users[] = substr($path, strlen(base_path()) + 1);
                }
            }
        }
        $this->assertSame([], $users, 'App\\Services\\ComponentService (unscoped) must stay unused');
    }

    public function test_rows_planted_across_tenants_are_never_listed_aggregated_or_reachable(): void
    {
        // Data a past exploit could have left: a tenant-B row hanging under A's component, and a row in A's project stamped B.
        $plantedChild = $this->makeComponent($this->pB, 'B planted child', $this->cA);
        $stamped = $this->makeComponent($this->pA, 'stamped other tenant');
        DB::table('components')->where('id', $stamped)->update(['tenant_id' => $this->b->id]);
        DB::table('components')->where('id', $plantedChild)->update(['progress_percent' => 90, 'planned_cost' => 100, 'actual_cost' => 77]);

        foreach (["/api/v1/projects/{$this->pA->id}/components", "/api/v1/projects/{$this->pA->id}/components/tree", '/api/components'] as $uri) {
            $body = (string) $this->call_($this->pmA, 'GET', $uri)->getContent();
            $this->assertStringNotContainsString('B planted child', $body, $uri);
            $this->assertStringNotContainsString('stamped other tenant', $body, $uri);
        }
        $this->assertSame(404, $this->call_($this->pmA, 'GET', "/api/v1/components/{$stamped}")->getStatusCode());
        $this->assertSame(404, $this->call_($this->pmA, 'GET', "/api/v1/components/{$plantedChild}")->getStatusCode());

        (new \Src\CoreProject\Services\ComponentService())->recalculateFromChildren($this->cA, (string) $this->a->id);
        $this->assertEqualsWithDelta(0.0, (float) DB::table('components')->where('id', $this->cA)->value('actual_cost'), 0.001, 'a foreign child is never aggregated');
    }

    // ------------------------------------------------------------------ 11–15: legitimate use, grants, revocation, role names

    public function test_same_tenant_holders_of_the_canonical_codes_keep_working(): void
    {
        $this->assertSame(200, $this->call_($this->memberA, 'GET', "/api/v1/projects/{$this->pA->id}/components")->getStatusCode());
        $this->assertSame(200, $this->call_($this->memberA, 'GET', "/api/v1/components/{$this->cA}")->getStatusCode());
        $this->assertSame(200, $this->call_($this->memberA, 'GET', "/api/v1/projects/{$this->pA->id}/components/tree")->getStatusCode());
        $this->assertSame(501, $this->call_($this->memberA, 'GET', "/api/components/{$this->cA}")->getStatusCode(), 'legacy read: checks pass, still not available');

        $created = $this->call_($this->pmA, 'POST', "/api/v1/projects/{$this->pA->id}/components", ['name' => 'A child', 'parent_component_id' => $this->cA]);
        $this->assertSame(201, $created->getStatusCode(), $created->getContent());
        $childId = (string) DB::table('components')->where('project_id', $this->pA->id)->where('name', 'A child')->value('id');
        $this->assertSame((string) $this->a->id, (string) DB::table('components')->where('id', $childId)->value('tenant_id'), 'tenant recorded from the project');
        $this->assertSame($this->cA, (string) DB::table('components')->where('id', $childId)->value('parent_component_id'));

        $res = $this->call_($this->pmA, 'PATCH', "/api/v1/components/{$childId}", ['name' => 'A child renamed', 'progress_percent' => 40]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame('A child renamed', DB::table('components')->where('id', $childId)->value('name'));
        $res = $this->call_($this->pmA, 'PUT', "/api/components/{$childId}", ['name' => 'A child via app']);
        $this->assertSame(501, $res->getStatusCode(), $res->getContent());
        $this->assertSame('A child renamed', DB::table('components')->where('id', $childId)->value('name'), 'legacy write stays unavailable');
        $this->assertSame((string) $this->pA->id, (string) DB::table('components')->where('id', $childId)->value('project_id'), 'project never changes');

        // Delete needs component.delete, which the seeded PM does not hold (no new grant is made here).
        $this->assertSame(403, $this->call_($this->pmA, 'DELETE', "/api/v1/components/{$childId}")->getStatusCode());
        $deleter = $this->persona($this->a, null, null);
        $this->grantThroughTestRole($deleter, ['project.view', 'component.delete'], 's09-component-deleter');
        $this->joinProject($this->pA, $deleter); // OWN-2026-024 S0.29: a component is changed by who may see its project
        $this->assertSame(200, $this->call_($deleter->fresh(), 'DELETE', "/api/v1/components/{$childId}")->getStatusCode());
        $this->assertFalse(DB::table('components')->where('id', $childId)->exists());
    }

    public function test_without_a_grant_with_a_revoked_grant_or_with_role_names_only_nothing_is_allowed(): void
    {
        $before = $this->snapshot();
        // No canonical grant, legacy users.role = admin (passes the parameterless gate on api/components).
        foreach (['GET' => "/api/v1/components/{$this->cA}", 'GET ' => "/api/components/{$this->cA}", 'PUT' => "/api/components/{$this->cA}", 'PATCH' => "/api/v1/components/{$this->cA}"] as $m => $uri) {
            $res = $this->call_($this->plainA, trim($m), $uri, ['name' => 'by role name']);
            $this->assertSame(403, $res->getStatusCode(), "{$m} {$uri}: " . $res->getContent());
        }
        $res = $this->call_($this->plainA, 'GET', '/api/components');
        $this->assertSame(403, $res->getStatusCode(), $res->getContent());

        // A role NAMED like an admin with zero grants gives nothing.
        $named = $this->persona($this->a, null, null);
        $empty = Role::query()->create(['name' => 'admin-lookalike-s09', 'scope' => 'custom', 'is_active' => true, 'tenant_id' => (string) $this->a->id]);
        UserRole::query()->create(['user_id' => (string) $named->id, 'role_id' => (string) $empty->id]);
        $this->assertSame(403, $this->call_($named->fresh(), 'GET', "/api/v1/components/{$this->cA}")->getStatusCode());

        // A Platform Operator gets no implicit tenant component authority.
        $operator = $this->persona($this->a, null, null);
        $this->provisionTestPlatformOperator($operator, [PlatformPermissions::OPS_VIEW]);
        $this->assertSame(403, $this->call_($operator->fresh(), 'GET', "/api/v1/components/{$this->cA}")->getStatusCode());
        $this->assertSame(403, $this->call_($operator->fresh(), 'GET', "/api/components/{$this->cA}")->getStatusCode());

        // Revoking component.read from Project Member denies the member on both surfaces.
        $owner = $this->persona($this->a, 'super_admin', null);
        $this->artisan('rbac:permission', ['action' => 'revoke', '--role' => 'Project Member', '--code' => 'component.read', '--reason' => 's09 revoke', '--approval' => 'OWN-2026-024', '--approved-by' => $owner->email, '--yes' => true])->assertExitCode(0);
        $this->assertSame(403, $this->call_($this->memberA->fresh(), 'GET', "/api/v1/components/{$this->cA}")->getStatusCode());
        $this->assertSame(403, $this->call_($this->memberA->fresh(), 'GET', "/api/components/{$this->cA}")->getStatusCode());
        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------------------------------------------ helpers

    private function persona(Tenant $tenant, ?string $role, ?string $legacy): User
    {
        $u = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        if ($legacy !== null) {
            $u->forceFill(['role' => $legacy])->save();
        }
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
        return json_encode(DB::table('components')->orderBy('id')->get(['id', 'tenant_id', 'project_id', 'parent_component_id', 'name', 'progress_percent', 'actual_cost'])) ?: '';
    }

    /** Status + error shape with ids stripped, to compare a foreign id with a missing one. */
    private function shape(TestResponse $r): string
    {
        return $r->getStatusCode() . ':' . preg_replace('/[0-9A-HJKMNP-TV-Z]{26}|req_[a-z0-9]+/i', 'X', (string) $r->getContent());
    }

    /** @param array<string, mixed> $d */
    private function call_(User $u, string $m, string $uri, array $d = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        if (str_contains($uri, '/v1/')) {
            $this->actingAs($u, 'api');
        }

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->json($m, $uri, $d);
    }
}
