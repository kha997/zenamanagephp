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
 *  - the exact stored id keeps working.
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

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm1 = $this->persona($this->a, ['Project Manager']);
    }

    /** The same id with its letter case flipped: a different PHP string, the same row under a case-insensitive collation. */
    private static function caseVariant(string $id): string
    {
        $variant = strtoupper($id) !== $id ? strtoupper($id) : strtolower($id);
        self::assertNotSame($id, $variant, 'the id has letters, so it has a case variant');

        return $variant;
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
    private function create(string $path, string $name, string $pmId): string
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
}
