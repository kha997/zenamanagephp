<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProjectPmAssignment;
use App\Support\Rbac\RbacProtection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 review follow-up F-3 (Low): ProjectPmAssignment compared the requested PM id with the actor's id by exact,
 * case-sensitive PHP string comparison, but looked the requested PM up in SQL. On MySQL the users.id collation
 * (utf8mb4_unicode_ci) is case-insensitive, so a case-changed copy of a real id passes the lookup while failing every PHP
 * equality check. Contract under test, on every PM write path (API PUT, web edit form, bulk `pm_id`, bulk `manager_id`):
 *  - a case-changed copy of the actor's OWN id is still self-appointment (O-16a) and is refused;
 *  - a case-changed copy of ANOTHER user's id is refused too: only the stored, canonical id names a PM, so pm_id can never
 *    hold a variant that strict id comparisons elsewhere (TaskPolicy, canChange's hand-over check) would not recognise;
 *  - a refusal changes nothing and audits nothing.
 * The same assertions hold on SQLite (where the lookup is case-sensitive) and MySQL (where it is not).
 * Grants are the canonical production set (`production:rbac`, test database only); nothing is granted here.
 */
#[Group('uat-recovery-10')]
class UatRecovery10dF3PmIdCaseTest extends TestCase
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

    private function onMysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    /** The same id with its letter case flipped: a different PHP string, the same row under a case-insensitive collation. */
    private static function caseVariant(string $id): string
    {
        $variant = strtoupper($id) !== $id ? strtoupper($id) : strtolower($id);
        self::assertNotSame($id, $variant, 'the id has letters, so it has a case variant');

        return $variant;
    }

    private function pmOf(Project $project): ?string
    {
        $pm = DB::table('projects')->where('id', $project->id)->value('pm_id');

        return $pm === null ? null : (string) $pm;
    }

    private function audits(Project $project): int
    {
        return DB::table('audit_logs')->where('action', ProjectPmAssignment::AUDIT_ACTION)->where('entity_id', $project->id)->count();
    }

    private function projectRow(Project $project): string
    {
        return (string) json_encode(DB::table('projects')->where('id', $project->id)->first());
    }

    /**
     * Sends one PM change through the named write path. Every path must leave the project untouched for a refused change.
     *
     * @return string the response body, for failure messages
     */
    private function attempt(string $path, User $actor, Project $project, string $pmId): string
    {
        switch ($path) {
            case 'api':
                $res = $this->callAs($actor, 'PUT', "/api/zena/projects/{$project->id}", [
                    'name' => (string) $project->name, 'start_date' => '2026-12-01', 'end_date' => '2027-02-01', 'pm_id' => $pmId,
                ]);
                $this->assertContains($res->getStatusCode(), [403, 422], "{$path}: refused, " . $res->getContent());
                if ($this->onMysql()) {
                    // On MySQL the exists rule accepts the variant, so the refusal must come from allows() (F-3), not from a
                    // validation rule (F-3b review R-1). SQLite's case-sensitive rule refuses it earlier with 422.
                    $this->assertSame(403, $res->getStatusCode(), "{$path}: refused by allows(), " . $res->getContent());
                }

                return (string) $res->getContent();
            case 'web':
                $this->flushHeaders();
                $this->app['auth']->forgetGuards();
                // CSRF is enforced in tests (VerifyCsrfToken::runningUnitTests), so the form carries the session's token.
                session()->forget(['errors', 'error']); // a stale flash from an earlier path must not satisfy the checks below
                $res = $this->actingAs($actor)->withSession(['_token' => 'f3-csrf'])->from("/app/projects/{$project->id}/edit")->put("/app/projects/{$project->id}", [
                    '_token' => 'f3-csrf', 'name' => (string) $project->name, 'pm_id' => $pmId, 'status' => 'active',
                    'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
                ]);
                $res->assertRedirect("/app/projects/{$project->id}/edit");
                if ($this->onMysql()) {
                    $this->assertEmpty(session('errors')?->getBag('default')->get('pm_id'), "{$path}: no pm_id validation error on MySQL");
                    $this->assertStringContainsString('not allowed to change the project manager', (string) session('error'), "{$path}: refused by allows()");
                }

                return (string) json_encode(session()->all());
            case 'bulk-pm_id':
            case 'bulk-manager_id':
                $key = $path === 'bulk-pm_id' ? 'pm_id' : 'manager_id';
                $res = $this->callAs($actor, 'POST', '/api/auth/bulk/projects/update', [
                    'updates' => [['id' => (string) $project->id, 'data' => ['name' => 'renamed', $key => $pmId]]],
                ]);
                $this->assertSame(200, $res->getStatusCode(), "{$path}: " . $res->getContent());
                $this->assertSame([0, 1], [$res->json('data.success'), $res->json('data.failed')], "{$path}: row refused, " . $res->getContent());

                return (string) $res->getContent();
        }

        $this->fail("unknown path {$path}");
    }

    /** @param list<string> $paths */
    private function assertRefusedOnEveryPath(User $actor, Project $project, string $pmId, string $context, array $paths = ['api', 'web', 'bulk-pm_id', 'bulk-manager_id']): void
    {
        foreach ($paths as $path) {
            $before = $this->projectRow($project);
            $body = $this->attempt($path, $actor, $project, $pmId);
            $this->assertSame($before, $this->projectRow($project), "{$context} via {$path}: the project row is unchanged. {$body}");
            $this->assertSame(0, $this->audits($project), "{$context} via {$path}: no PM audit for a refused change");
        }
    }

    public function test_the_owner_cannot_appoint_themself_with_a_case_changed_copy_of_their_own_id_O16a(): void
    {
        $this->assertTrue(RbacProtection::hasOwnerAuthority($this->owner));
        $self = self::caseVariant((string) $this->owner->id);

        foreach ([null, (string) $this->pm1->id] as $current) {
            $project = $this->makeProject($this->a, 'Self ' . ($current ?? 'none'), ['pm_id' => $current]);
            $this->assertRefusedOnEveryPath($this->owner, $project, $self, 'Owner self-appointment, case-changed (current=' . ($current ?? 'none') . ')');
            $this->assertSame($current, $this->pmOf($project));
        }
    }

    public function test_the_current_pm_cannot_hand_over_to_a_case_changed_id(): void
    {
        $project = $this->makeProject($this->a, 'Hand-over', ['pm_id' => (string) $this->pm1->id]);
        $this->assertTrue(ProjectPmAssignment::canChange($this->pm1, $project), 'the current PM may hand over');

        // Another user's id with its case changed: refused, so pm_id never stores a non-canonical copy.
        $this->assertRefusedOnEveryPath($this->pm1, $project, self::caseVariant((string) $this->pm2->id), 'hand-over to case-changed other id', ['api', 'web']);
        // Their own id with its case changed: not "unchanged" and not a hand-over; refused.
        $this->assertRefusedOnEveryPath($this->pm1, $project, self::caseVariant((string) $this->pm1->id), 'current PM re-appoints a case-changed self', ['api', 'web']);
        $this->assertSame((string) $this->pm1->id, $this->pmOf($project));
    }

    public function test_a_current_pm_with_bulk_access_cannot_hand_over_to_a_case_changed_id_in_bulk(): void
    {
        // The Project Manager role has no auth.bulk.manage (the bulk route answers 403 before the PM rule runs), so the bulk
        // hand-over is exercised with the Owner as the project's current PM: the row must reach the PM rule and be refused.
        $project = $this->makeProject($this->a, 'Bulk hand-over', ['pm_id' => (string) $this->owner->id]);
        $paths = ['bulk-pm_id', 'bulk-manager_id'];
        $this->assertRefusedOnEveryPath($this->owner, $project, self::caseVariant((string) $this->pm2->id), 'bulk hand-over to case-changed other id', $paths);
        $this->assertRefusedOnEveryPath($this->owner, $project, self::caseVariant((string) $this->owner->id), 'bulk re-appointment of a case-changed self', $paths);
        $this->assertSame((string) $this->owner->id, $this->pmOf($project));
    }

    public function test_the_owner_cannot_appoint_a_case_changed_copy_of_another_users_id(): void
    {
        $project = $this->makeProject($this->a, 'Variant', ['pm_id' => (string) $this->pm1->id]);
        $this->assertRefusedOnEveryPath($this->owner, $project, self::caseVariant((string) $this->pm2->id), 'Owner appoints case-changed other id');
        $this->assertSame((string) $this->pm1->id, $this->pmOf($project));
    }

    public function test_the_canonical_id_still_works_on_every_path(): void
    {
        // Guards against a fix that refuses everything: the exact stored id of another user is still a valid appointment.
        $project = $this->makeProject($this->a, 'Canonical', ['pm_id' => (string) $this->pm1->id]);
        $this->assertTrue(ProjectPmAssignment::allows($this->owner, $project, (string) $this->pm2->id));
        $this->assertFalse(ProjectPmAssignment::allows($this->owner, $project, self::caseVariant((string) $this->pm2->id)));
        $this->assertFalse(ProjectPmAssignment::allows($this->owner, $project, self::caseVariant((string) $this->owner->id)));
    }
}
