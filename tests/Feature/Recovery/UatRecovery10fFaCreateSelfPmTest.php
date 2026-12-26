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
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 F-A (Owner decision 2026-12-04, fix before Gate 3): nobody appoints themself as PM through manual project
 * creation. Until now the creator could name themself as the first PM on every manual create path, which was inconsistent
 * with O-16a (no self-appointment on change) and F-2 Option B (no self-appointment through CRM conversion).
 *
 * Contract under test, on every manual create path that takes pm_id from input (API POST /api/zena/projects and
 * /api/projects, the web create form /app/projects) and on ProjectService::createProject for any non-form caller:
 *  - naming yourself as PM is refused, also with a case-changed copy of your own id (the F-3/F-3b exact stored-id check);
 *    the refusal creates no project and writes no PM audit;
 *  - an authorised creator still names ANOTHER user of the same tenant, and that appointment is audited once with the right
 *    actor, tenant and before/after;
 *  - a user of another tenant is never named; a revoked project.create creates nothing.
 * Grants are the canonical production set (`production:rbac`, test database only); nothing is granted here.
 */
#[Group('uat-recovery-10')]
class UatRecovery10fFaCreateSelfPmTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm1;

    private User $pm2;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm1 = $this->persona($this->a, ['Project Manager']);
        $this->pm2 = $this->persona($this->a, ['Project Manager']);
    }

    private static function caseVariant(string $id): string
    {
        $variant = strtoupper($id) !== $id ? strtoupper($id) : strtolower($id);
        self::assertNotSame($id, $variant, 'the id has letters, so it has a case variant');

        return $variant;
    }

    private function projectNamed(string $name): ?object
    {
        return DB::table('projects')->where('name', $name)->first();
    }

    private function pmAudits(): int
    {
        return DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->count();
    }

    /** Sends a manual create as $actor through the named path; returns "status detail" for failure messages. */
    private function create(string $path, User $actor, string $name, ?string $pmId): string
    {
        $payload = ['name' => $name, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01', 'pm_id' => $pmId];
        if ($path !== 'web') {
            $res = $this->callAs($actor, 'POST', $path === 'api-zena' ? '/api/zena/projects' : '/api/projects', $payload);

            return $res->getStatusCode() . ' ' . $res->getContent();
        }

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        session()->forget(['errors', 'error']);
        $res = $this->actingAs($actor)->withSession(['_token' => 'fa-csrf'])->from('/app/projects/create')
            ->post('/app/projects', ['_token' => 'fa-csrf'] + $payload);

        return $res->getStatusCode() . ' ' . json_encode(session('errors')?->getBag('default')->toArray()) . ' ' . (string) session('error');
    }

    /** @return array<string, array{string}> */
    public static function createPaths(): array
    {
        return [
            'api POST /api/zena/projects' => ['api-zena'],
            'api POST /api/projects' => ['api-legacy'],
            'web create form /app/projects' => ['web'],
        ];
    }

    private function assertRefusedNothingWritten(string $path, string $name, string $body, int $projectsBefore): void
    {
        $this->assertNull($this->projectNamed($name), "{$path}: no project is created. {$body}");
        $this->assertSame($projectsBefore, DB::table('projects')->count(), "{$path}: no project row at all. {$body}");
        $this->assertSame(0, $this->pmAudits(), "{$path}: no PM appointment audit. {$body}");
    }

    #[DataProvider('createPaths')]
    public function test_a_creator_cannot_name_themself_as_pm(string $path): void
    {
        foreach (['Project Manager' => $this->pm1, 'Owner' => $this->owner] as $who => $actor) {
            $before = DB::table('projects')->count();
            $name = "F-A self {$path} {$who}";
            $body = $this->create($path, $actor, $name, (string) $actor->id);
            $this->assertRefusedNothingWritten("{$path} ({$who})", $name, $body, $before);
            if ($path === 'web') {
                $this->assertStringContainsString('pm_id', $body, 'web: the form shows a pm_id error');
            } else {
                $this->assertStringStartsWith('422 ', $body, "{$path}: refused as a validation error");
            }
        }
    }

    #[DataProvider('createPaths')]
    public function test_a_case_changed_copy_of_your_own_id_is_refused_too(string $path): void
    {
        $before = DB::table('projects')->count();
        $name = "F-A self variant {$path}";
        $body = $this->create($path, $this->pm1, $name, self::caseVariant((string) $this->pm1->id));
        $this->assertRefusedNothingWritten($path, $name, $body, $before);
    }

    #[DataProvider('createPaths')]
    public function test_an_authorised_creator_still_names_another_pm_of_the_same_tenant_and_it_is_audited(string $path): void
    {
        $name = "F-A other {$path}";
        $body = $this->create($path, $this->pm1, $name, (string) $this->pm2->id);

        $row = $this->projectNamed($name);
        $this->assertNotNull($row, "{$path}: created. {$body}");
        $this->assertSame((string) $this->pm2->id, (string) $row->pm_id);
        $audit = DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->where('entity_id', $row->id)->sole();
        $this->assertSame((string) $this->pm1->id, (string) $audit->user_id, 'the creator is the recorded actor');
        $this->assertSame((string) $this->a->id, (string) $audit->tenant_id);
        $this->assertSame(['pm_id' => null], json_decode((string) $audit->old_data, true));
        $this->assertSame(['pm_id' => (string) $this->pm2->id], json_decode((string) $audit->new_data, true));
    }

    #[DataProvider('createPaths')]
    public function test_a_user_of_another_tenant_is_never_named(string $path): void
    {
        $foreign = $this->persona($this->b, ['Project Manager']);
        $before = DB::table('projects')->count();
        $name = "F-A foreign {$path}";
        $body = $this->create($path, $this->pm1, $name, (string) $foreign->id);
        $this->assertRefusedNothingWritten($path, $name, $body, $before);
    }

    #[DataProvider('createPaths')]
    public function test_a_revoked_project_create_creates_nothing(string $path): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'Project Manager')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', 'project.create')->value('id'),
            'permission_code' => 'project.create',
            'tenant_id' => null,
            'revoked_by_actor' => 'test',
            'reason' => 'UAT 10f revoked-permission case',
            'revoked_at' => now(),
        ]);
        Cache::flush();

        $before = DB::table('projects')->count();
        $name = "F-A revoked {$path}";
        $body = $this->create($path, $this->pm1->fresh(), $name, (string) $this->pm2->id);
        $this->assertRefusedNothingWritten($path, $name, $body, $before);
    }

    public function test_the_service_refuses_self_appointment_for_any_caller(): void
    {
        // Guards callers that bypass the form request: the service itself must not appoint the creator.
        $this->actingAs($this->pm1);
        foreach ([(string) $this->pm1->id, self::caseVariant((string) $this->pm1->id)] as $pmId) {
            try {
                app(ProjectService::class)->createProject(
                    ['name' => 'F-A service', 'pm_id' => $pmId, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01'],
                    (string) $this->pm1->id,
                    (string) $this->a->id,
                );
                $this->fail("the service created a project naming its creator as PM ({$pmId})");
            } catch (\InvalidArgumentException) {
                // refused
            }
        }
        $this->assertNull($this->projectNamed('F-A service'));
        $this->assertSame(0, $this->pmAudits());
    }

    /** Review F-A L-2: the creator side is compared as a resolved stored id too (only MySQL resolves a case-changed copy). */
    public function test_the_service_refuses_self_appointment_when_the_creator_id_is_passed_case_changed(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            // On SQLite a case-changed id is not the same user, so there is no self-appointment to refuse; the MySQL run is the evidence.
            $this->assertNotSame('mysql', DB::connection()->getDriverName());

            return;
        }
        $this->actingAs($this->pm1);

        try {
            app(ProjectService::class)->createProject(
                ['name' => 'F-A service creator variant', 'pm_id' => (string) $this->pm1->id, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01'],
                self::caseVariant((string) $this->pm1->id),
                (string) $this->a->id,
            );
            $this->fail('the service created a project whose PM is its creator, passed with a case-changed id');
        } catch (\InvalidArgumentException) {
            // refused
        }
        $this->assertNull($this->projectNamed('F-A service creator variant'));
        $this->assertSame(0, $this->pmAudits());
    }

    /** @return array<string, array{string}> */
    public static function editPaths(): array
    {
        return ['api PUT /api/zena/projects/{id}' => ['api'], 'web edit form' => ['web']];
    }

    /**
     * Review F-A L-1: the check is creation-only. The current PM editing their own project and resubmitting their own,
     * unchanged pm_id is not a self-appointment and must still go through.
     */
    #[DataProvider('editPaths')]
    public function test_the_current_pm_resubmitting_their_own_unchanged_pm_id_on_an_edit_is_not_blocked(string $path): void
    {
        $project = $this->makeProject($this->a, 'F-A edit', ['pm_id' => (string) $this->pm1->id]);
        $renamed = "F-A edit renamed {$path}";

        if ($path === 'api') {
            $res = $this->callAs($this->pm1, 'PUT', "/api/zena/projects/{$project->id}", [
                'name' => $renamed, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01', 'pm_id' => (string) $this->pm1->id,
            ]);
            $detail = $res->getStatusCode() . ' ' . $res->getContent();
            $this->assertSame(200, $res->getStatusCode(), $detail);
        } else {
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            session()->forget(['errors', 'error']);
            $res = $this->actingAs($this->pm1)->withSession(['_token' => 'fa-csrf'])->from("/app/projects/{$project->id}/edit")->put("/app/projects/{$project->id}", [
                '_token' => 'fa-csrf', 'name' => $renamed, 'pm_id' => (string) $this->pm1->id, 'status' => 'active', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            ]);
            $detail = $res->getStatusCode() . ' ' . json_encode(session('errors')?->getBag('default')->toArray()) . ' ' . (string) session('error');
            $this->assertEmpty(session('errors')?->getBag('default')->get('pm_id'), "web: no pm_id error. {$detail}");
        }

        $row = DB::table('projects')->where('id', $project->id)->first();
        $this->assertSame($renamed, (string) $row->name, "{$path}: the edit went through. {$detail}");
        $this->assertSame((string) $this->pm1->id, (string) $row->pm_id, "{$path}: the PM is unchanged");
        $this->assertSame(0, $this->pmAudits(), "{$path}: an unchanged PM is not audited");
    }
}
