<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TaskAssignmentShares;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\Feature\Api\Concerns\InteractsWithWorkTemplateV2;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 — Owner Gate 3 decisions, 2026-12-04 ("OWNER GATE 3 DECISION IMPLEMENTATION").
 *
 *  - M4-a: a template's primary assignees share 100 % equally, the rounding remainder deterministically on the lowest user id
 *    (whatever order the database returns them in); reviewer and watcher rows record an explicit 0 %; nothing is NULL.
 *  - O-17j: creating a task that names assignees (or writes assignment rows) needs the canonical, unrevoked `task.assign`
 *    on top of the O-17 creation authority, on every creation path. No role-name and no Owner exception.
 *  - O-17k: creating a project gives its creator no task-creation authority; only PM status or active participation does.
 *
 * Grants are the canonical production set (`production:rbac`, test database only). The Owner role (`super_admin`) holds
 * `task.create` but not `task.assign`, which is the real-world case O-17j closes.
 */
#[Group('uat-recovery-10')]
class UatRecovery10Gate3EssentialAuthTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use InteractsWithWorkTemplateV2;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm;

    private User $staff;

    private Project $project;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->setUpWorkTemplateV2Routes();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->staff = $this->persona($this->a, ['Project Member']);
        $this->project = $this->makeProject($this->a, 'Gate3 project', ['pm_id' => (string) $this->pm->id]);
        $this->addParticipant($this->project, $this->staff);
    }

    // ------------------------------------------------------------------------------------------------------------- helpers

    /** @return array<string, int> */
    private function counts(): array
    {
        $c = [];
        foreach (['tasks', 'task_assignments', 'audit_logs', 'task_watchers', 'work_instances'] as $t) {
            $c[$t] = Schema::hasTable($t) ? DB::table($t)->count() : 0;
        }

        return $c;
    }

    private function payload(array $extra = []): array
    {
        $this->n++;

        return ['project_id' => (string) $this->project->id, 'name' => "gate3 task {$this->n}", 'start_date' => '2026-12-01', 'end_date' => '2026-12-05'] + $extra;
    }

    private function send(User $u, string $kind, string $uri, array $data): TestResponse
    {
        $this->app['auth']->forgetGuards();
        if ($kind === 'web') {
            return $this->actingAs($u)->post($uri, $data, ['Accept' => 'text/html']);
        }
        if ($kind === 'v1') {
            $this->actingAs($u, 'api');
        }
        Sanctum::actingAs($u);

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->postJson($uri, $data);
    }

    /** Every direct creation route, with the field it uses to name an assignee. */
    private function namingRoutes(User $assignee): array
    {
        $id = (string) $assignee->id;

        return [
            ['api', '/api/zena/tasks', ['assignee_id' => $id]],
            ['api', '/api/tasks', ['assignee_id' => $id]],
            ['v1', '/api/v1/tasks', ['assignments' => [['user_id' => $id, 'role' => 'assignee', 'split_percent' => 100]]]],
        ];
    }

    /** The web create forms (`app/tasks`, `operator/schedule/tasks`) do not accept an assignee at all (see the pin test). */
    private function webCreateRoutes(): array
    {
        return [['web', '/app/tasks'], ['web', '/operator/schedule/tasks']];
    }

    private function assertRefusedAndNothingWritten(TestResponse $res, string $kind, array $before, string $context): void
    {
        if ($kind === 'web') {
            $this->assertContains($res->getStatusCode(), [302, 403], $context);
            $res->assertSessionMissing('success');
        } else {
            $this->assertSame(403, $res->getStatusCode(), "{$context}: " . $res->getContent());
        }
        $this->assertSame($before, $this->counts(), "{$context}: a refused creation writes no task, assignment, audit or watcher");
    }

    private function assertCreated(TestResponse $res, string $kind, string $context): void
    {
        if ($kind === 'web') {
            $res->assertStatus(302);
            $res->assertSessionHas('success');
        } else {
            $this->assertSame(201, $res->getStatusCode(), "{$context}: " . $res->getContent());
        }
    }

    private function revoke(string $roleName, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', $roleName)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('code', $code)->value('id'),
            'permission_code' => $code,
            'tenant_id' => null,
            'revoked_by_actor' => 'test',
            'reason' => 'UAT 10 revoked-permission case',
            'revoked_at' => now(),
        ]);
        Cache::flush();
    }

    private function publishedTemplate(array $assigneeRule): string
    {
        [$template] = $this->seedV2Template($this->a, $this->pm, 'WT-G3-' . Str::random(4));
        $versionIds = DB::table('work_template_versions')->where('work_template_id', $template->id)->pluck('id');
        DB::table('work_template_versions')->whereIn('id', $versionIds)->update(['published_at' => now(), 'is_immutable' => true, 'published_by' => $this->pm->id]);
        DB::table('work_template_steps')->whereIn('work_template_version_id', $versionIds)->update(['assignee_rule_json' => json_encode($assigneeRule)]);

        return (string) $template->id;
    }

    // ------------------------------------------------------------------------------------------------------------- M4-a

    public function test_M4a_the_even_split_order_is_the_lowest_user_id_first_whatever_the_input_order(): void
    {
        $this->assertSame(['a1', 'b2', 'c3'], TaskAssignmentShares::orderedPrimaryAssignees(['c3', 'a1', 'b2', 'a1']));
        $this->assertSame([33.34, 33.33, 33.33], TaskAssignmentShares::evenSplit(3));
        $this->assertSame([], TaskAssignmentShares::orderedPrimaryAssignees([]));
    }

    public function test_M4a_template_primary_assignees_split_100_deterministically_and_secondary_rows_are_explicit_zero(): void
    {
        // Three participants, made participants in DESCENDING id order, so a query without ORDER BY returns the highest id first.
        $people = [$this->persona($this->a, ['Project Member']), $this->persona($this->a, ['Project Member']), $this->persona($this->a, ['Project Member'])];
        $ids = array_map(static fn (User $u): string => (string) $u->id, $people);
        sort($ids, SORT_STRING);
        DB::table('project_user_roles')->where('project_id', $this->project->id)->delete();
        foreach (array_reverse($ids) as $id) {
            $this->addParticipant($this->project, User::query()->findOrFail($id));
        }
        $template = $this->publishedTemplate(['project_role' => 'Project Member']);
        $versionIds = DB::table('work_template_versions')->where('work_template_id', $template)->pluck('id');
        foreach (DB::table('work_template_steps')->whereIn('work_template_version_id', $versionIds)->get() as $step) {
            $config = json_decode((string) ($step->config_json ?? '{}'), true) ?: [];
            $config['assignment_rules'] = ['reviewers' => [['role' => 'project_manager']], 'watchers' => []];
            DB::table('work_template_steps')->where('id', $step->id)->update(['config_json' => json_encode($config)]);
        }

        $res = $this->send($this->pm, 'api', "/api/zena/projects/{$this->project->id}/apply-template", ['work_template_id' => $template]);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());

        $tasks = DB::table('tasks')->where('project_id', $this->project->id)->whereNotNull('work_instance_id')->get();
        $this->assertGreaterThan(0, $tasks->count());
        foreach ($tasks as $task) {
            $rows = DB::table('task_assignments')->where('task_id', $task->id)->get(['user_id', 'role', 'split_percent']);
            $this->assertCount(0, $rows->whereNull('split_percent'), 'no row is ever written without a recorded share (NULL is never zero)');
            $primary = $rows->where('role', 'assignee')->mapWithKeys(fn ($r) => [(string) $r->user_id => (float) $r->split_percent])->all();
            $this->assertEqualsWithDelta([$ids[0] => 33.34, $ids[1] => 33.33, $ids[2] => 33.33], $primary, 0.001, 'remainder on the lowest user id');
            $this->assertEqualsWithDelta(100.0, array_sum($primary), 0.001);
            $this->assertSame($ids[0], (string) $task->assigned_to, 'the task-level assignee is the same first primary assignee');
            $reviewers = $rows->where('role', 'reviewer');
            $this->assertCount(1, $reviewers);
            $this->assertSame(0.0, (float) $reviewers->first()->split_percent, 'reviewer: explicit 0 %');
        }
    }

    // ------------------------------------------------------------------------------------------------------------- O-17j

    public function test_O17j_naming_an_assignee_without_task_assign_is_refused_on_every_creation_route_and_writes_nothing(): void
    {
        // The Owner holds task.create (not task.assign); as an active participant the Owner has O-17 creation authority.
        $this->addParticipant($this->project, $this->owner);
        $this->assertTrue($this->owner->hasPermission('task.create'));
        $this->assertFalse($this->owner->hasPermission('task.assign'));

        foreach ($this->namingRoutes($this->staff) as [$kind, $uri, $naming]) {
            $before = $this->counts();
            $res = $this->send($this->owner, $kind, $uri, $this->payload($naming));
            $this->assertRefusedAndNothingWritten($res, $kind, $before, "Owner names an assignee on {$uri}");
        }

        // The same actor still creates an unassigned task everywhere: O-17j adds a condition, it does not remove creation.
        foreach ($this->namingRoutes($this->staff) as [$kind, $uri]) {
            $this->assertCreated($this->send($this->owner, $kind, $uri, $this->payload()), $kind, "Owner creates unassigned on {$uri}");
        }
    }

    public function test_O17j_a_holder_of_task_assign_names_an_eligible_assignee_on_every_creation_route(): void
    {
        foreach ($this->namingRoutes($this->staff) as [$kind, $uri, $naming]) {
            $data = $this->payload($naming);
            if ($uri === '/api/tasks') {
                // O-8 (open, phased plan): this route sits behind the parameterless role-name gate, which does not know the
                // canonical role name "Project Manager". Pinned here so the O-8 migration of this group is visible when it lands.
                $res = $this->send($this->pm, $kind, $uri, $data);
                $this->assertSame(403, $res->getStatusCode());
                $this->assertSame('RBAC_ACCESS_DENIED', $res->json('error.code'), 'refused by the O-8 role-name gate, not by O-17j');
                continue;
            }
            $this->assertCreated($this->send($this->pm, $kind, $uri, $data), $kind, "PM names staff on {$uri}");
            $task = DB::table('tasks')->where('name', $data['name'])->first();
            $this->assertNotNull($task, $uri);
            $assigned = (string) ($task->assigned_to ?? '') === (string) $this->staff->id
                || DB::table('task_assignments')->where('task_id', $task->id)->where('user_id', $this->staff->id)->exists();
            $this->assertTrue($assigned, "{$uri}: the named staff member is recorded on the task");
        }
    }

    public function test_O17j_the_web_create_forms_never_assign_whatever_is_submitted(): void
    {
        // Pin (UAT finding, not changed here): the web create forms drop an assignee field, so creating through them assigns
        // nobody and O-17j has nothing to decide there. Assignment over the web is a separate step (task edit / assignment API).
        $this->addParticipant($this->project, $this->owner);
        foreach ($this->webCreateRoutes() as [$kind, $uri]) {
            foreach ([$this->owner, $this->pm] as $actor) {
                $data = $this->payload(['assignee_id' => (string) $this->staff->id, 'assigned_to' => (string) $this->staff->id]);
                $this->assertCreated($this->send($actor, $kind, $uri, $data), $kind, "{$uri} as {$actor->id}");
                $task = DB::table('tasks')->where('name', $data['name'])->first();
                $this->assertNotNull($task);
                $this->assertNull($task->assigned_to, "{$uri}: the submitted assignee is not recorded");
                $this->assertSame(0, DB::table('task_assignments')->where('task_id', $task->id)->count());
            }
        }
    }

    public function test_O17j_a_revoked_task_assign_grant_is_refused_and_writes_nothing(): void
    {
        $this->revoke('Project Manager', 'task.assign');
        $pm = $this->pm->fresh();
        $this->assertFalse($pm->hasPermission('task.assign'));
        $this->assertTrue($pm->hasPermission('task.create'));

        foreach ($this->namingRoutes($this->staff) as [$kind, $uri, $naming]) {
            $before = $this->counts();
            $this->assertRefusedAndNothingWritten($this->send($pm, $kind, $uri, $this->payload($naming)), $kind, $before, "revoked task.assign on {$uri}");
        }
    }

    public function test_O17j_a_role_merely_named_like_an_assigner_gets_no_exception(): void
    {
        // A legacy users.role value and a role literally named `super_admin` (the Owner role) give no task.assign.
        $legacy = $this->persona($this->a, ['super_admin'], 'project_manager');
        $this->addParticipant($this->project, $legacy);
        foreach ($this->namingRoutes($this->staff) as [$kind, $uri, $naming]) {
            $before = $this->counts();
            $this->assertRefusedAndNothingWritten($this->send($legacy, $kind, $uri, $this->payload($naming)), $kind, $before, "role-name actor on {$uri}");
        }
    }

    public function test_O17j_bulk_creation_naming_assignees_needs_task_assign(): void
    {
        // auth.bulk.manage is outside the canonical tenant set: an explicit test fixture role, not a seed grant.
        $bulk = $this->persona($this->a, ['super_admin']);
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'G3 Bulk Fixture', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('code', ['auth.bulk.manage'])->pluck('id') as $pid) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $pid, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('user_roles')->insert(['user_id' => $bulk->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        $this->addParticipant($this->project, $bulk);
        $bulk = $bulk->fresh();
        $this->assertTrue($bulk->hasPermission('auth.bulk.manage'));
        $this->assertFalse($bulk->hasPermission('task.assign'));

        $named = ['project_id' => (string) $this->project->id, 'tasks' => [['title' => 'bulk named', 'description' => 'x', 'assignee_id' => (string) $this->staff->id]]];
        $before = $this->counts();
        $res = $this->send($bulk, 'api', '/api/auth/bulk/tasks/create', $named);
        $this->assertSame(403, $res->getStatusCode(), $res->getContent());
        $this->assertSame($before, $this->counts(), 'bulk rows naming an assignee are refused without task.assign');

        $res = $this->send($bulk, 'api', '/api/auth/bulk/tasks/create', ['project_id' => (string) $this->project->id, 'tasks' => [['title' => 'bulk plain', 'description' => 'x']]]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame(1, DB::table('tasks')->where('name', 'bulk plain')->count(), 'unassigned bulk creation still works');
    }

    public function test_O17j_the_bulk_service_itself_refuses_assignee_rows_without_task_assign(): void
    {
        // Defence in depth for every caller of the service (bulk create, import): decided per row inside the service.
        $this->addParticipant($this->project, $this->owner);
        $this->actingAs($this->owner);
        $before = $this->counts();
        $result = app(\App\Services\BulkOperationsService::class)->bulkCreateTasks(
            [['title' => 'svc named', 'description' => 'x', 'assignee_id' => (string) $this->staff->id], ['title' => 'svc plain', 'description' => 'x']],
            (string) $this->project->id
        );
        $this->assertSame(1, $result['success'], json_encode($result));
        $this->assertSame(0, DB::table('tasks')->where('name', 'svc named')->count(), 'the row naming an assignee is refused');
        $this->assertSame(1, DB::table('tasks')->where('name', 'svc plain')->count(), 'the unassigned row is created');
        $this->assertSame($before['task_assignments'], $this->counts()['task_assignments']);
    }

    public function test_O17j_template_application_that_writes_assignments_needs_task_assign(): void
    {
        $this->addParticipant($this->project, $this->owner);
        $this->assertTrue($this->owner->hasPermission('template.apply'));
        $template = $this->publishedTemplate(['role' => 'project_manager']);

        foreach (["/api/zena/projects/{$this->project->id}/apply-template", "/app/projects/{$this->project->id}/work-templates/apply"] as $uri) {
            $before = $this->counts();
            $res = $this->send($this->owner, 'api', $uri, ['work_template_id' => $template]);
            $this->assertSame(403, $res->getStatusCode(), "{$uri}: " . $res->getContent());
            $this->assertSame($before, $this->counts(), "{$uri}: nothing written");
        }

        // A dry run writes nothing and assigns nobody: it stays available to the same actor (and still writes nothing).
        $before = $this->counts();
        $res = $this->send($this->owner, 'api', "/api/zena/projects/{$this->project->id}/apply-template", ['work_template_id' => $template, 'dry_run' => true]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame($before, $this->counts(), 'a dry run by an actor without task.assign writes nothing');

        $res = $this->send($this->pm, 'api', "/api/zena/projects/{$this->project->id}/apply-template", ['work_template_id' => $template]);
        $this->assertSame(201, $res->getStatusCode(), 'PM (task.assign) applies: ' . $res->getContent());
    }

    public function test_O17j_the_core_template_default_assignee_needs_task_assign(): void
    {
        // api/work-templates/{id}/apply (CWT, parameterless gate): the authority is decided before the template is looked up,
        // so a refusal shows the same 403 whatever the id. Without an assignee the same actor passes authority (then: 404).
        $this->addParticipant($this->project, $this->owner);
        $uri = '/api/work-templates/' . Str::ulid() . '/apply';
        $before = $this->counts();
        $res = $this->send($this->owner, 'api', $uri, ['project_id' => (string) $this->project->id, 'default_assignee_id' => (string) $this->staff->id]);
        $this->assertSame(403, $res->getStatusCode(), $res->getContent());
        $this->assertSame($before, $this->counts());

        $res = $this->send($this->owner, 'api', $uri, ['project_id' => (string) $this->project->id]);
        $this->assertSame(404, $res->getStatusCode(), 'past the authority check, the unknown template is missing: ' . $res->getContent());
    }

    // ------------------------------------------------------------------------------------------------------------- O-17k

    public function test_O17k_creating_a_project_gives_its_creator_no_task_creation_authority(): void
    {
        $this->assertTrue($this->owner->hasPermission('project.create'));
        $this->assertTrue($this->owner->hasPermission('task.create'));
        $res = $this->send($this->owner, 'api', '/api/zena/projects', [
            'name' => 'Owner-created project', 'code' => 'G3-' . Str::upper(Str::random(5)), 'pm_id' => (string) $this->pm->id,
            'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'status' => 'active',
        ]);
        $this->assertContains($res->getStatusCode(), [200, 201], $res->getContent());
        $created = Project::query()->where('tenant_id', $this->a->id)->where('name', 'Owner-created project')->firstOrFail();
        $this->assertSame((string) $this->pm->id, (string) $created->pm_id, 'the creator named another PM');

        $data = ['project_id' => (string) $created->id, 'name' => 'creator task', 'start_date' => '2026-12-01', 'end_date' => '2026-12-05'];
        foreach ([['api', '/api/zena/tasks'], ['v1', '/api/v1/tasks'], ['web', '/app/tasks']] as [$kind, $uri]) {
            $before = $this->counts();
            $this->assertRefusedAndNothingWritten($this->send($this->owner, $kind, $uri, $data), $kind, $before, "creator, not PM/participant, on {$uri}");
        }

        // Authority comes only from the existing O-17 relationships: an active participation, then it works.
        $this->addParticipant($created, $this->owner);
        $this->assertCreated($this->send($this->owner, 'api', '/api/zena/tasks', $data), 'api', 'creator after becoming participant');
        // And the named PM creates without any participation row.
        $this->assertCreated($this->send($this->pm, 'api', '/api/zena/tasks', ['name' => 'pm task'] + $data), 'api', 'named PM');
    }

    // ------------------------------------------------------------------------------------------------------------- isolation

    public function test_another_company_cannot_create_or_assign_in_this_project(): void
    {
        $pmB = $this->persona($this->b, ['Project Manager']);
        foreach ($this->namingRoutes($this->staff) as [$kind, $uri, $naming]) {
            $before = $this->counts();
            $res = $this->send($pmB, $kind, $uri, $this->payload($naming));
            if ($kind === 'web') {
                $this->assertContains($res->getStatusCode(), [302, 403, 404], $uri);
                $res->assertSessionMissing('success');
            } else {
                $this->assertContains($res->getStatusCode(), [403, 404, 422], "{$uri}: " . $res->getContent());
            }
            $this->assertSame($before, $this->counts(), "company B on {$uri}: nothing written");
        }
    }
}
