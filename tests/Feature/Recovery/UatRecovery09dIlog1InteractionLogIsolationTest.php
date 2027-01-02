<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Src\InteractionLogs\Controllers\InteractionLogController;
use Src\InteractionLogs\Models\InteractionLog;
use Src\InteractionLogs\Services\InteractionLogService;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09d — OWN-2026-024 ILOG-1: tenant isolation and real authority for interaction logs.
 *
 * Before the repair a user who passed the parameterless `rbac` gate could list, add, change and delete another company's logs,
 * and the "creator or admin" and approval checks always answered "yes".
 *
 * Contract: a log belongs to a company through its live project (and a log stamped with another company is unreachable); a
 * foreign id is a 404 identical to a missing one with nothing written; changing or deleting someone else's log needs the
 * canonical `interaction_log.approve`. Who may read and create inside one company follows the route gate: since O-8 phase 1
 * (Owner decision 2026-12-10 "Chọn A") that is the canonical interaction_log.read / interaction_log.create, not role names, and
 * the Owner holds interaction_log.read + interaction_log.approve (ILOG-Q1 = A) but not interaction_log.create.
 */
#[Group('uat-recovery-09')]
class UatRecovery09dIlog1InteractionLogIsolationTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    /** Routed actions. approve, export, client-visible and the task list name methods that do not exist (500 for everyone). */
    private const ROUTES = [
        ['GET', 'api/v1/interaction-logs'],
        ['POST', 'api/v1/interaction-logs'],
        ['GET', 'api/v1/interaction-logs/export'],
        ['PATCH', 'api/v1/interaction-logs/{x}/approve'],
        ['GET', 'api/v1/interaction-logs/{x}'],
        ['PUT', 'api/v1/interaction-logs/{x}'],
        ['PATCH', 'api/v1/interaction-logs/{x}'],
        ['DELETE', 'api/v1/interaction-logs/{x}'],
        ['GET', 'api/projects/{p}/interaction-logs'],
        ['GET', 'api/projects/{p}/interaction-logs/client-visible'],
        ['GET', 'api/tasks/{t}/interaction-logs'],
    ];

    private Tenant $a;

    private Tenant $b;

    /** A writer without approval authority: canonical Project Member (interaction_log.read + interaction_log.create). */
    private User $writerA;

    /** Passes the gate and holds the canonical Project Manager grants (interaction_log.approve). */
    private User $approverA;

    private User $ownerA;

    private Project $pA;

    private Project $pB;

    private string $logA;

    private string $logB;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->writerA = $this->persona($this->a, ['Project Member']);
        $this->approverA = $this->persona($this->a, ['Project Manager'], 'admin');
        $this->ownerA = $this->persona($this->a, ['super_admin']);
        $this->pA = $this->makeProject($this->a, 'A-OWN-PROJECT');
        $this->pB = $this->makeProject($this->b, 'B-SECRET-PROJECT');
        $this->logA = $this->makeLog($this->pA, $this->writerA, 'A-OWN-LOG');
        $this->logB = $this->makeLog($this->pB, $this->persona($this->b), 'B-SECRET-LOG');
    }

    public function test_every_routed_interaction_log_action_is_known(): void
    {
        $this->assertSame($this->coveredActions(self::ROUTES), $this->routedActions(InteractionLogController::class));
    }

    public function test_a_foreign_log_cannot_be_read_changed_or_deleted_and_looks_missing(): void
    {
        $before = $this->snapshotTables('interaction_logs');
        foreach ([$this->writerA, $this->approverA, $this->ownerA] as $actor) {
            foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $this->assertForeignLooksMissing($actor, $method, "/api/v1/interaction-logs/{$this->logB}", '/api/v1/interaction-logs/' . Str::ulid(), ['description' => 'written by A', 'visibility' => 'client']);
            }
        }
        $this->assertSame($before, $this->snapshotTables('interaction_logs'));
    }

    public function test_a_foreign_project_cannot_be_listed_or_receive_a_log(): void
    {
        $deleted = $this->makeProject($this->a, 'A-DELETED');
        DB::table('projects')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        $before = $this->snapshotTables('interaction_logs');
        foreach ([(string) $this->pB->id, (string) $deleted->id] as $projectId) {
            $missing = (string) Str::ulid();
            $this->assertForeignLooksMissing($this->writerA, 'GET', "/api/v1/interaction-logs?project_id={$projectId}", "/api/v1/interaction-logs?project_id={$missing}");
            $this->assertForeignLooksMissing($this->writerA, 'GET', "/api/projects/{$projectId}/interaction-logs", "/api/projects/{$missing}/interaction-logs");
            // Valid and invalid bodies alike: the project is decided before any other field.
            foreach ([['type' => 'note', 'description' => 'planted', 'visibility' => 'client'], ['type' => 'nope']] as $body) {
                $foreign = $this->callAs($this->writerA, 'POST', '/api/v1/interaction-logs', ['project_id' => $projectId] + $body);
                $absent = $this->callAs($this->writerA, 'POST', '/api/v1/interaction-logs', ['project_id' => $missing] + $body);
                $this->assertSame(404, $foreign->getStatusCode(), (string) $foreign->getContent());
                $this->assertSame($this->responseShape($absent), $this->responseShape($foreign));
                $this->assertStringNotContainsString('B-SECRET', (string) $foreign->getContent());
            }
        }
        $this->assertSame($before, $this->snapshotTables('interaction_logs'));
    }

    public function test_the_list_needs_a_project(): void
    {
        $this->assertSame(422, $this->callAs($this->writerA, 'GET', '/api/v1/interaction-logs')->getStatusCode());
    }

    public function test_rows_that_cross_the_boundary_stay_unreachable(): void
    {
        $foreignAuthor = $this->persona($this->b);
        // Planted earlier by company B into A's project (stamped B), and a row stamped A pointing at B's project.
        $planted = $this->makeLog($this->pA, $foreignAuthor, 'B-SECRET-PLANTED', (string) $this->b->id);
        $crossed = $this->makeLog($this->pB, $this->writerA, 'B-SECRET-CROSSED', (string) $this->a->id);
        $before = $this->snapshotTables('interaction_logs');
        foreach ([$planted, $crossed] as $id) {
            foreach (['GET', 'PUT', 'DELETE'] as $method) {
                $this->assertSame(404, $this->callAs($this->approverA, $method, "/api/v1/interaction-logs/{$id}", ['description' => 'x'])->getStatusCode(), "{$method} {$id}");
            }
        }
        $list = $this->callAs($this->writerA, 'GET', "/api/v1/interaction-logs?project_id={$this->pA->id}");
        $this->assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        $this->assertStringContainsString('A-OWN-LOG', (string) $list->getContent());
        $this->assertStringNotContainsString('B-SECRET', (string) $list->getContent());
        $this->assertSame($before, $this->snapshotTables('interaction_logs'));
    }

    public function test_a_linked_task_must_belong_to_the_project_and_looks_missing_otherwise(): void
    {
        $other = $this->makeProject($this->a, 'A-OTHER');
        $body = ['project_id' => (string) $this->pA->id, 'type' => 'note', 'description' => 'x', 'visibility' => 'internal'];
        $before = $this->snapshotTables('interaction_logs');
        $absent = $this->callAs($this->writerA, 'POST', '/api/v1/interaction-logs', $body + ['linked_task_id' => (string) Str::ulid()]);
        $this->assertSame(422, $absent->getStatusCode(), (string) $absent->getContent());
        foreach ([$this->makeTask($this->pB), $this->makeTask($other)] as $taskId) {
            $res = $this->callAs($this->writerA, 'POST', '/api/v1/interaction-logs', $body + ['linked_task_id' => $taskId]);
            $this->assertSame($this->responseShape($absent), $this->responseShape($res));
        }
        $this->assertSame($before, $this->snapshotTables('interaction_logs'));

        $ok = $this->callAs($this->writerA, 'POST', '/api/v1/interaction-logs', $body + ['linked_task_id' => $this->makeTask($this->pA)]);
        $this->assertSame(201, $ok->getStatusCode(), (string) $ok->getContent());
    }

    public function test_an_update_does_not_reveal_whether_a_task_exists_elsewhere(): void
    {
        $url = "/api/v1/interaction-logs/{$this->logA}";
        $foreign = $this->callAs($this->writerA, 'PUT', $url, ['linked_task_id' => $this->makeTask($this->pB)]);
        $absent = $this->callAs($this->writerA, 'PUT', $url, ['linked_task_id' => (string) Str::ulid()]);
        $this->assertSame($absent->getStatusCode(), $foreign->getStatusCode(), (string) $foreign->getContent());
        $this->assertSame(200, $foreign->getStatusCode(), (string) $foreign->getContent());
        $this->assertNull(DB::table('interaction_logs')->where('id', $this->logA)->value('linked_task_id'));
    }

    public function test_only_the_creator_or_an_approver_changes_or_deletes_a_log(): void
    {
        $before = $this->snapshotTables('interaction_logs');
        // Bystanders past the gate but neither creator nor approver (a legacy users.role value alone no longer passes the gate).
        foreach ([$this->persona($this->a, ['Project Member']), $this->persona($this->a, ['site_engineer'])] as $bystander) {
            foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
                $res = $this->callAs($bystander, $method, "/api/v1/interaction-logs/{$this->logA}", ['description' => 'not mine']);
                $this->assertSame(403, $res->getStatusCode(), "{$method}: " . $res->getContent());
            }
        }
        $this->assertSame($before, $this->snapshotTables('interaction_logs'));

        $byCreator = $this->callAs($this->writerA, 'PUT', "/api/v1/interaction-logs/{$this->logA}", ['description' => 'by creator']);
        $this->assertSame(200, $byCreator->getStatusCode(), (string) $byCreator->getContent());
        $byApprover = $this->callAs($this->approverA, 'PATCH', "/api/v1/interaction-logs/{$this->logA}", ['description' => 'by approver']);
        $this->assertSame(200, $byApprover->getStatusCode(), (string) $byApprover->getContent());
        $this->assertSame('by approver', DB::table('interaction_logs')->where('id', $this->logA)->value('description'));
        $second = $this->makeLog($this->pA, $this->writerA, 'A-SECOND');
        $this->assertSame(200, $this->callAs($this->approverA, 'DELETE', "/api/v1/interaction-logs/{$second}")->getStatusCode());
        $this->assertSame(200, $this->callAs($this->writerA, 'DELETE', "/api/v1/interaction-logs/{$this->logA}")->getStatusCode());

        // ILOG-Q1 = A: the Owner now approves, so it may change or delete anybody's log in its own company.
        $third = $this->makeLog($this->pA, $this->writerA, 'A-THIRD');
        $this->assertSame(200, $this->callAs($this->ownerA, 'PATCH', "/api/v1/interaction-logs/{$third}", ['description' => 'by owner'])->getStatusCode());
        $this->assertSame('by owner', DB::table('interaction_logs')->where('id', $third)->value('description'));
        $this->assertSame(200, $this->callAs($this->ownerA, 'DELETE', "/api/v1/interaction-logs/{$third}")->getStatusCode());
    }

    public function test_the_owning_company_keeps_everything_that_worked_before(): void
    {
        $this->assertSame(200, $this->callAs($this->ownerA, 'GET', "/api/v1/interaction-logs?project_id={$this->pA->id}")->getStatusCode());
        $this->assertSame(200, $this->callAs($this->ownerA, 'GET', "/api/v1/interaction-logs/{$this->logA}")->getStatusCode());
        $body = ['project_id' => (string) $this->pA->id, 'tenant_id' => (string) $this->b->id, 'type' => 'note', 'description' => 'own', 'visibility' => 'client'];
        // ILOG-Q1 = A: the Owner reads and approves but does not write new logs (no interaction_log.create).
        $this->assertSame(403, $this->callAs($this->ownerA, 'POST', '/api/v1/interaction-logs', $body)->getStatusCode());
        $res = $this->callAs($this->writerA, 'POST', '/api/v1/interaction-logs', $body);
        $this->assertSame(201, $res->getStatusCode(), (string) $res->getContent());
        $row = DB::table('interaction_logs')->where('description', 'own')->first();
        $this->assertSame((string) $this->a->id, $row->tenant_id);
        $this->assertSame((string) $this->writerA->id, $row->created_by);
        $this->assertEquals(0, $row->client_approved);
    }

    public function test_logs_of_a_deleted_project_are_unreachable(): void
    {
        DB::table('projects')->where('id', $this->pA->id)->update(['deleted_at' => now()]);
        $before = $this->snapshotTables('interaction_logs');
        foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $res = $this->callAs($this->writerA, $method, "/api/v1/interaction-logs/{$this->logA}", ['description' => 'x']);
            $this->assertSame(404, $res->getStatusCode(), "{$method}: " . $res->getContent());
        }
        $this->assertSame($before, $this->snapshotTables('interaction_logs'));
    }

    public function test_the_service_itself_stays_inside_the_company(): void
    {
        $service = app(InteractionLogService::class);
        // The actor holds every authority there is inside company A, so only the boundary can refuse.
        $this->actingAs($this->approverA, 'api');
        $this->app['request']->setUserResolver(fn () => $this->approverA);

        $own = $service->createLog(['project_id' => (string) $this->pA->id, 'type' => 'note', 'description' => 'own by service', 'visibility' => 'client']);
        // Approval itself fails for everybody before and after the repair (invalid event name), so it is no positive control.
        $this->assertSame('edited by service', $service->updateLogInstance($own, ['description' => 'edited by service'])->description);

        $foreignClient = $this->makeLog($this->pB, $this->persona($this->b), 'B-SECRET-CLIENT', null, 'client');
        $before = $this->snapshotTables('interaction_logs');
        $attempts = [
            'create in a foreign project' => fn () => $service->createLog(['project_id' => (string) $this->pB->id, 'type' => 'note', 'description' => 'x', 'visibility' => 'internal']),
            'update by id' => fn () => $service->updateLog($foreignClient, ['description' => 'x']),
            'delete by id' => fn () => $service->deleteLog($foreignClient),
            'approve by id' => fn () => $service->approveForClient($foreignClient),
            'revoke by id' => fn () => $service->revokeClientApproval($foreignClient),
            'update an instance' => fn () => $service->updateLogInstance(InteractionLog::findOrFail($foreignClient), ['description' => 'x']),
            'delete an instance' => fn () => $service->deleteLogInstance(InteractionLog::findOrFail($foreignClient)),
            'approve an instance' => fn () => $service->approveForClientInstance(InteractionLog::findOrFail($foreignClient)),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail("{$name} was accepted");
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame($before, $this->snapshotTables('interaction_logs'), $name);
        }
    }

    public function test_the_service_refuses_an_approval_without_the_permission(): void
    {
        $service = app(InteractionLogService::class);
        $this->actingAs($this->writerA, 'api');
        $this->app['request']->setUserResolver(fn () => $this->writerA);
        $id = $this->makeLog($this->pA, $this->writerA, 'A-CLIENT', null, 'client');
        foreach ([fn () => $service->approveForClient($id), fn () => $service->approveForClientInstance(InteractionLog::findOrFail($id))] as $attempt) {
            try {
                $attempt();
                $this->fail('approved without the permission');
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                throw $e;
            } catch (\Exception $e) {
                // The permission refusal itself, not a later failure (e.g. the event bus) whose text happens to mention approval.
                $this->assertSame('Không có quyền approve interaction log này', $e->getMessage());
            }
        }
        $this->assertEquals(0, DB::table('interaction_logs')->where('id', $id)->value('client_approved'));
    }

    private function makeLog(Project $project, User $author, string $text, ?string $tenantId = null, string $visibility = 'internal'): string
    {
        $id = (string) Str::ulid();
        DB::table('interaction_logs')->insert([
            'id' => $id, 'tenant_id' => $tenantId ?? (string) $project->tenant_id, 'project_id' => (string) $project->id, 'type' => 'note',
            'description' => $text, 'visibility' => $visibility, 'client_approved' => false, 'created_by' => (string) $author->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function makeTask(Project $project): string
    {
        return (string) Task::factory()->create(['project_id' => $project->id, 'tenant_id' => $project->tenant_id])->id;
    }
}
