<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09g — OWN-2026-024 CR-1: `POST api/v1/change-requests` accepts only a live project of the caller's company.
 *
 * Before the repair any existing project id was accepted: the change request was created against company B's project and the
 * response returned that project.
 */
#[Group('uat-recovery-09')]
class UatRecovery09gCr1ChangeRequestCreateIsolationTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private const BODY = ['title' => 't', 'description' => 'd', 'priority' => 'low', 'visibility' => 'internal'];

    public function test_a_foreign_or_deleted_project_is_refused_exactly_like_a_missing_one(): void
    {
        Artisan::call('production:rbac');
        $a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        // Passes the parameterless gate by the legacy role name and holds change_request.create through Project Member.
        $actor = $this->persona($a, ['Project Member'], 'admin');
        $own = $this->makeProject($a, 'A-OWN-PROJECT');
        $this->addParticipant($own, $actor); // S0.30: only in a project the creator may see
        $deleted = $this->makeProject($a, 'A-DELETED');
        DB::table('projects')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        $foreign = $this->makeProject($b, 'B-SECRET-PROJECT', ['description' => 'B-SECRET-DESCRIPTION']);

        $before = $this->snapshotTables('change_requests');
        $absent = $this->callAs($actor, 'POST', '/api/v1/change-requests', ['project_id' => (string) Str::ulid()] + self::BODY);
        $this->assertSame(422, $absent->getStatusCode(), (string) $absent->getContent());
        foreach ([(string) $foreign->id, (string) $deleted->id] as $projectId) {
            $res = $this->callAs($actor, 'POST', '/api/v1/change-requests', ['project_id' => $projectId, 'tenant_id' => (string) $b->id] + self::BODY);
            $this->assertSame($this->responseShape($absent), $this->responseShape($res));
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        }
        $this->assertSame($before, $this->snapshotTables('change_requests'));

        $ok = $this->callAs($actor, 'POST', '/api/v1/change-requests', ['project_id' => (string) $own->id, 'tenant_id' => (string) $b->id] + self::BODY);
        $this->assertSame(201, $ok->getStatusCode(), (string) $ok->getContent());
        $row = DB::table('change_requests')->where('project_id', $own->id)->first();
        $this->assertSame((string) $a->id, $row->tenant_id);
    }
}
