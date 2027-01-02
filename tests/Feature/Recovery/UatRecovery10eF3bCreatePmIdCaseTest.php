<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Tenant;
use App\Models\User;
use App\Services\ProjectService;
use App\Support\ProjectPmAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 F-3b (follow-up to F-3; Owner decision: a new project may not be created with a pm_id whose letter case
 * differs from the stored id).
 *
 * On MySQL the users.id collation is case-insensitive, so the project form's `exists:users,id` rule and ProjectService's
 * same-tenant lookup both accepted a case-changed copy of a real id, and creation STORED that raw variant as pm_id. Every
 * strict PHP id comparison (TaskPolicy, ProjectPmAssignment's hand-over and O-16a checks, "my work" filters) then failed to
 * recognise the PM.
 *
 * Contract under test, on every creation path that takes pm_id from input (API POST /api/zena/projects, the web create form,
 * and ProjectService::createProject itself for any non-form caller):
 *  - a case-changed copy of a same-tenant user's id is refused, on every engine; nothing is created and nothing is audited;
 *  - the exact stored id keeps working, and a project can still be created with no PM (null or '');
 *  - review R-1: the check is creation-only. An edit is judged by ProjectPmAssignment::allows (F-3) alone: a case-changed id
 *    on an edit is a 403 from allows(), and a project that already stores a variant can still be renamed.
 * CRM conversion (pm_id from the opportunity's owners) is covered by F-2, not here. Bulk create and the legacy CoreProject
 * create do not accept pm_id.
 * Grants are the canonical production set (`production:rbac`, test database only); nothing is granted here.
 */
#[Group('uat-recovery-10')]
class UatRecovery10eF3bCreatePmIdCaseTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm1;

    private User $pm2;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm1 = $this->persona($this->a, ['Project Manager']);
        $this->pm2 = $this->persona($this->a, ['Project Manager']);
    }

    /** The same id with its letter case flipped: a different PHP string, the same row under a case-insensitive collation. */
    private static function caseVariant(string $id): string
    {
        $variant = strtoupper($id) !== $id ? strtoupper($id) : strtolower($id);
        self::assertNotSame($id, $variant, 'the id has letters, so it has a case variant');

        return $variant;
    }

    private function onMysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    private function projectNamed(string $name): ?object
    {
        return DB::table('projects')->where('tenant_id', (string) $this->a->id)->where('name', $name)->first();
    }

    private function pmAudits(): int
    {
        return DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->count();
    }

    /** Sends a create through the named path and returns a description of the response, for failure messages. */
    private function create(string $path, string $name, ?string $pmId): string
    {
        if ($path === 'api') {
            $res = $this->callAs($this->owner, 'POST', '/api/zena/projects', [
                'name' => $name, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01', 'pm_id' => $pmId,
            ]);

            return $res->getStatusCode() . ' ' . $res->getContent();
        }

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        // CSRF is enforced in tests (VerifyCsrfToken::runningUnitTests), so the form carries the session's token.
        $res = $this->actingAs($this->owner)->withSession(['_token' => 'f3b-csrf'])->from('/app/projects/create')->post('/app/projects', [
            '_token' => 'f3b-csrf', 'name' => $name, 'pm_id' => $pmId, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ]);

        return $res->getStatusCode() . ' ' . json_encode(session('errors')?->getBag('default')->toArray());
    }

    /** @return array<string, array{string}> */
    public static function createPaths(): array
    {
        return ['api POST /api/zena/projects' => ['api'], 'web create form' => ['web']];
    }

    #[DataProvider('createPaths')]
    public function test_a_case_changed_pm_id_is_refused_at_project_creation(string $path): void
    {
        $projectsBefore = DB::table('projects')->count();

        $body = $this->create($path, "F-3b {$path}", self::caseVariant((string) $this->pm1->id));

        $this->assertNull($this->projectNamed("F-3b {$path}"), "{$path}: no project is created with a case-changed pm_id. {$body}");
        $this->assertSame($projectsBefore, DB::table('projects')->count(), "{$path}: no project row at all. {$body}");
        $this->assertSame(0, $this->pmAudits(), "{$path}: no first-PM audit");
        if ($path === 'api') {
            $this->assertStringStartsWith('422 ', $body, 'api: refused as a validation error');
        } else {
            $this->assertStringContainsString('pm_id', $body, 'web: the form shows a pm_id error');
        }
    }

    public function test_the_service_refuses_a_case_changed_pm_id_for_any_caller(): void
    {
        // Guards callers that bypass the form request: the service itself must not store a variant.
        $this->actingAs($this->owner);

        try {
            app(ProjectService::class)->createProject(
                ['name' => 'F-3b service', 'pm_id' => self::caseVariant((string) $this->pm1->id)],
                (string) $this->owner->id,
                (string) $this->a->id,
            );
            $this->fail('the service created a project with a case-changed pm_id');
        } catch (\InvalidArgumentException) {
            // refused
        }
        $this->assertNull($this->projectNamed('F-3b service'));
        $this->assertSame(0, $this->pmAudits());
    }

    #[DataProvider('createPaths')]
    public function test_the_exact_stored_id_still_names_the_first_pm(string $path): void
    {
        $body = $this->create($path, "F-3b canonical {$path}", (string) $this->pm1->id);

        $row = $this->projectNamed("F-3b canonical {$path}");
        $this->assertNotNull($row, "{$path}: created. {$body}");
        $this->assertSame((string) $this->pm1->id, (string) $row->pm_id);
        $audit = DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->where('entity_id', $row->id)->get();
        $this->assertCount(1, $audit);
        $this->assertSame(['pm_id' => (string) $this->pm1->id], json_decode((string) $audit[0]->new_data, true));
    }

    /** @return array<string, array{?string}> */
    public static function emptyPmIds(): array
    {
        return ['null' => [null], 'empty string' => ['']];
    }

    #[DataProvider('emptyPmIds')]
    public function test_a_project_can_still_be_created_without_a_pm(?string $pmId): void
    {
        foreach (['api', 'web'] as $path) {
            $name = "F-3b no PM {$path} " . ($pmId === null ? 'null' : 'empty');
            $body = $this->create($path, $name, $pmId);
            $row = $this->projectNamed($name);
            $this->assertNotNull($row, "{$path}: created without a PM. {$body}");
            $this->assertNull($row->pm_id, "{$path}: no PM stored");
        }
        $this->assertSame(0, $this->pmAudits(), 'no PM named, no first-PM audit');
    }

    /*
     * F-3b review R-1: the creation check must not run on EDITS. An edit is judged by ProjectPmAssignment::allows (F-3) alone,
     * so a refused PM change is a 403 from allows(), not a 422 from the create rule, and an edit that resubmits the stored
     * pm_id unchanged is never blocked by its letter case.
     */

    /** @return array<string, array{string}> */
    public static function editPaths(): array
    {
        return ['api PUT /api/zena/projects/{id}' => ['api'], 'web edit form' => ['web']];
    }

    /** Sends an edit through the named path; returns [HTTP status or redirect, pm_id validation errors, flash error]. */
    private function edit(string $path, \App\Models\Project $project, string $name, ?string $pmId): array
    {
        if ($path === 'api') {
            $res = $this->callAs($this->owner, 'PUT', "/api/zena/projects/{$project->id}", [
                'name' => $name, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01', 'pm_id' => $pmId,
            ]);

            return [$res->getStatusCode(), $res->json('error.details.validation.pm_id') ?? $res->json('errors.pm_id'), (string) $res->getContent()];
        }

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        session()->forget(['errors', 'error']);
        $res = $this->actingAs($this->owner)->withSession(['_token' => 'f3b-csrf'])->from("/app/projects/{$project->id}/edit")->put("/app/projects/{$project->id}", [
            '_token' => 'f3b-csrf', 'name' => $name, 'pm_id' => $pmId, 'status' => 'active', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ]);

        return [$res->getStatusCode() . ' ' . $res->headers->get('Location'), session('errors')?->getBag('default')->get('pm_id'), (string) session('error')];
    }

    #[DataProvider('editPaths')]
    public function test_an_edit_with_a_case_changed_pm_id_is_refused_by_allows_not_by_the_create_rule(string $path): void
    {
        $project = $this->makeProject($this->a, 'F-3b edit', ['pm_id' => (string) $this->pm1->id]);
        $before = (string) json_encode(DB::table('projects')->where('id', $project->id)->first());

        [$status, $pmErrors, $detail] = $this->edit($path, $project, 'F-3b edit renamed', self::caseVariant((string) $this->pm2->id));

        $this->assertSame($before, (string) json_encode(DB::table('projects')->where('id', $project->id)->first()), "{$path}: nothing changed. {$detail}");
        $this->assertSame(0, $this->pmAudits(), "{$path}: no PM audit");
        if (!$this->onMysql()) {
            return; // SQLite's case-sensitive exists rule refuses the variant before allows(); the MySQL run is the evidence.
        }
        if ($path === 'api') {
            $this->assertSame(403, $status, "api: refused by allows() (403), not by a validation rule. {$detail}");
        } else {
            $this->assertEmpty($pmErrors, "web: no pm_id validation error; the refusal comes from allows(). {$detail}");
            $this->assertStringContainsString('not allowed to change the project manager', $detail, 'web: the allows() refusal is shown');
        }
    }

    #[DataProvider('editPaths')]
    public function test_a_project_already_storing_a_case_changed_pm_id_can_still_be_renamed(string $path): void
    {
        if (!$this->onMysql()) {
            // Only MySQL can hold such a row (legacy data from before F-3/F-3b/F-2); SQLite's lookups are case-sensitive.
            $this->assertNotSame('mysql', DB::connection()->getDriverName());

            return;
        }
        $variant = self::caseVariant((string) $this->pm1->id);
        $project = $this->makeProject($this->a, 'F-3b legacy', ['pm_id' => (string) $this->pm1->id]);
        DB::table('projects')->where('id', $project->id)->update(['pm_id' => $variant]);

        [$status, $pmErrors, $detail] = $this->edit($path, $project, "F-3b legacy renamed {$path}", $variant);

        $row = DB::table('projects')->where('id', $project->id)->first();
        $this->assertSame("F-3b legacy renamed {$path}", (string) $row->name, "{$path}: the rename went through. {$detail}");
        $this->assertSame($variant, (string) $row->pm_id, "{$path}: the PM is untouched");
        $this->assertEmpty($pmErrors, "{$path}: no pm_id validation error");
        $this->assertSame(0, $this->pmAudits(), "{$path}: an unchanged PM is not audited");
        if ($path === 'api') {
            $this->assertSame(200, $status, $detail);
        }
    }
}
