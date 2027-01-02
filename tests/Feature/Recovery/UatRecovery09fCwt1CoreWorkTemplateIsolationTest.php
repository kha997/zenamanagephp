<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Src\CoreProject\Controllers\WorkTemplateController;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09f — OWN-2026-024 CWT-1: tenant isolation and permissions of the core work-template API
 * (`api/v1/work-templates*` and the legacy `api/work-templates*`).
 *
 * Before the repair every lookup was unscoped: company A renamed and hard-deleted company B's templates, an error message
 * returned B's template data, and on the legacy surface a role name alone (no template permission) was enough.
 *
 * Contract: a template is reachable only inside its own company (and not soft-deleted); every action needs the canonical
 * template.* code; a foreign id is a 404 identical to a missing one with nothing written.
 *
 * Most of these actions never worked (the table lacks the columns the code expects): list with rows, show, create and duplicate
 * answer 500, update and delete write and then answer 500. Repairing or retiring them is not part of this change.
 */
#[Group('uat-recovery-09')]
class UatRecovery09fCwt1CoreWorkTemplateIsolationTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private const BY_ID = [
        ['GET', 'api/v1/work-templates/{x}', 'template.view'],
        ['PUT', 'api/v1/work-templates/{x}', 'template.edit'],
        ['PATCH', 'api/v1/work-templates/{x}', 'template.edit'],
        ['DELETE', 'api/v1/work-templates/{x}', 'template.delete'],
        ['GET', 'api/work-templates/{x}', 'template.view'],
        ['PUT', 'api/work-templates/{x}', 'template.edit'],
        ['PATCH', 'api/work-templates/{x}', 'template.edit'],
        ['DELETE', 'api/work-templates/{x}', 'template.delete'],
        ['POST', 'api/work-templates/{x}/duplicate', 'template.create'],
    ];

    private const COLLECTION = [
        ['GET', 'api/v1/work-templates', 'template.view'],
        ['POST', 'api/v1/work-templates', 'template.create'],
        ['GET', 'api/work-templates', 'template.view'],
        ['POST', 'api/work-templates', 'template.create'],
        ['GET', 'api/work-templates/meta/categories', 'template.view'],
        ['GET', 'api/work-templates/meta/conditional-tags', 'template.view'],
    ];

    /** Has its own authority (task.create + template.apply + project relationship). */
    private const APPLY = [['POST', 'api/work-templates/{x}/apply']];

    private const BODY = ['name' => 'written by A', 'category' => 'design', 'template_data' => ['tasks' => []]];

    private Tenant $a;

    private Tenant $b;

    private User $ownerA;

    private string $ownA;

    private string $ofB;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->ownerA = $this->persona($this->a, ['super_admin']);
        $this->ownA = $this->makeTemplate($this->a, 'A-OWN-TEMPLATE');
        $this->ofB = $this->makeTemplate($this->b, 'B-SECRET-TEMPLATE');
    }

    public function test_every_routed_core_template_action_is_covered_here(): void
    {
        $this->assertSame($this->coveredActions([...self::BY_ID, ...self::COLLECTION, ...self::APPLY]), $this->routedActions(WorkTemplateController::class));
    }

    public function test_a_foreign_template_cannot_be_read_changed_deleted_or_copied_and_looks_missing(): void
    {
        $before = $this->snapshotTables('work_templates');
        foreach (self::BY_ID as [$method, $template]) {
            $this->assertForeignLooksMissing($this->ownerA, $method, $this->uri($template, $this->ofB), $this->uri($template, (string) Str::ulid()), self::BODY);
            // Validation runs first for an invalid body: it must not differ between a foreign and a missing id either.
            $invalid = ['name' => ['x'], 'category' => 'nope'];
            $foreign = $this->callAs($this->ownerA, $method, $this->uri($template, $this->ofB), $invalid);
            $absent = $this->callAs($this->ownerA, $method, $this->uri($template, (string) Str::ulid()), $invalid);
            $this->assertSame($this->responseShape($absent), $this->responseShape($foreign), "{$method} {$template}");
        }
        $this->assertSame($before, $this->snapshotTables('work_templates'));
    }

    public function test_a_foreign_template_cannot_be_applied_to_an_own_project(): void
    {
        $project = $this->makeProject($this->a, 'A-OWN-PROJECT', ['pm_id' => $this->ownerA->id]);
        $before = $this->snapshotTables('work_templates', 'tasks');
        foreach ([true, false] as $preview) {
            $this->assertForeignLooksMissing(
                $this->ownerA,
                'POST',
                "/api/work-templates/{$this->ofB}/apply",
                '/api/work-templates/' . Str::ulid() . '/apply',
                ['project_id' => (string) $project->id, 'preview_only' => $preview]
            );
        }
        $this->assertSame($before, $this->snapshotTables('work_templates', 'tasks'));
    }

    public function test_the_list_never_includes_another_company_or_a_deleted_template(): void
    {
        $empty = $this->persona(Tenant::factory()->create(), ['super_admin']);
        foreach (['/api/v1/work-templates', '/api/work-templates', '/api/v1/work-templates?search=B-SECRET'] as $url) {
            $res = $this->callAs($empty, 'GET', $url);
            $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
            $this->assertSame(0, $res->json('data.pagination.total'), (string) $res->getContent());
        }
        DB::table('work_templates')->where('id', $this->ownA)->update(['deleted_at' => now()]);
        $res = $this->callAs($this->ownerA, 'GET', '/api/v1/work-templates');
        $this->assertSame(0, $res->json('data.pagination.total'), (string) $res->getContent());
        $before = $this->snapshotTables('work_templates');
        foreach (self::BY_ID as [$method, $template]) {
            $this->assertSame(404, $this->callAs($this->ownerA, $method, $this->uri($template, $this->ownA), self::BODY)->getStatusCode(), "{$method} {$template}");
        }
        $this->assertSame($before, $this->snapshotTables('work_templates'));
    }

    public function test_a_role_name_without_the_template_permission_gets_nothing(): void
    {
        $legacy = $this->persona($this->a, [], 'admin');
        $before = $this->snapshotTables('work_templates');
        foreach ([...self::BY_ID, ...self::COLLECTION] as [$method, $template]) {
            foreach ([self::BODY, ['name' => ['x']]] as $body) {
                $res = $this->callAs($legacy, $method, $this->uri($template, $this->ownA), $body);
                $this->assertSame(403, $res->getStatusCode(), "{$method} {$template}: " . $res->getContent());
            }
        }
        $this->assertSame($before, $this->snapshotTables('work_templates'));
    }

    public function test_each_action_needs_exactly_its_own_permission(): void
    {
        $codes = ['template.view', 'template.create', 'template.edit', 'template.delete'];
        foreach ([...self::BY_ID, ...self::COLLECTION] as [$method, $template, $needed]) {
            $others = $this->persona($this->a, [], 'admin');
            $this->grantThroughTestRole($others, array_values(array_diff($codes, [$needed])), 'cwt-others-' . Str::ulid());
            $res = $this->callAs($others, $method, $this->uri($template, $this->makeTemplate($this->a, 'A-' . Str::ulid())), self::BODY);
            $this->assertSame(403, $res->getStatusCode(), "{$method} {$template} without {$needed}");

            $only = $this->persona($this->a, [], 'admin');
            $this->grantThroughTestRole($only, [$needed], 'cwt-only-' . Str::ulid());
            $res = $this->callAs($only, $method, $this->uri($template, $this->makeTemplate($this->a, 'A-' . Str::ulid())), self::BODY);
            $this->assertNotContains($res->getStatusCode(), [403, 404], "{$method} {$template} with only {$needed}: " . $res->getContent());
        }
    }

    public function test_a_template_name_used_by_another_company_is_not_revealed(): void
    {
        $other = $this->callAs($this->ownerA, 'POST', '/api/v1/work-templates', ['name' => 'B-SECRET-TEMPLATE'] + self::BODY);
        $this->assertNotSame(422, $other->getStatusCode(), (string) $other->getContent());
        $own = $this->callAs($this->ownerA, 'POST', '/api/v1/work-templates', ['name' => 'A-OWN-TEMPLATE'] + self::BODY);
        $this->assertSame(422, $own->getStatusCode(), (string) $own->getContent());
        $this->callAs($this->ownerA, 'PATCH', "/api/v1/work-templates/{$this->ownA}", ['name' => 'B-SECRET-TEMPLATE']);
        $this->assertSame('B-SECRET-TEMPLATE', DB::table('work_templates')->where('id', $this->ownA)->value('name'));
    }

    public function test_the_owning_company_keeps_the_writes_that_worked_before(): void
    {
        $this->assertSame(200, $this->callAs($this->ownerA, 'GET', '/api/work-templates/meta/categories')->getStatusCode());
        // Update and delete persist; their responses already failed before the repair (not asserted).
        $this->callAs($this->ownerA, 'PATCH', "/api/v1/work-templates/{$this->ownA}", ['name' => 'A-RENAMED', 'tenant_id' => (string) $this->b->id]);
        $row = DB::table('work_templates')->where('id', $this->ownA)->first();
        $this->assertSame('A-RENAMED', $row->name);
        $this->assertSame((string) $this->a->id, $row->tenant_id);
        $this->callAs($this->ownerA, 'DELETE', "/api/v1/work-templates/{$this->ownA}");
        $this->assertNull(DB::table('work_templates')->where('id', $this->ownA)->first());
    }

    private function uri(string $template, string $id): string
    {
        return '/' . str_replace('{x}', $id, $template);
    }

    private function makeTemplate(Tenant $tenant, string $name): string
    {
        $id = (string) Str::ulid();
        DB::table('work_templates')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'code' => $id, 'name' => $name, 'description' => $name . '-DESC', 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
