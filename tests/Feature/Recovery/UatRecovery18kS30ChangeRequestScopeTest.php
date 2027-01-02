<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\ChangeRequest;
use App\Models\Document;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Permission;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.30 (Owner decision 2026-12-25, "Giới hạn"): a change request is read, created, changed and decided only by
 * who may see its project (DashboardProjectScope), with the permission as before. Anyone else is answered exactly as for a
 * change request that does not exist. No grant.
 */
#[Group('uat-recovery-18')]
class UatRecovery18kS30ChangeRequestScopeTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const API = '/api/zena/change-requests';

    private const BODY = [
        'title' => 'Zk mới', 'description' => 'd', 'change_type' => 'cost', 'impact_analysis' => 'i', 'priority' => 'low', 'justification' => 'j',
    ];

    private const APPROVE = ['approval_comments' => 'ok', 'approved_cost' => 500, 'approved_schedule_days' => 3];

    private Tenant $company;

    private User $owner;

    private User $pm;

    private User $member;

    private User $outsider;

    private Project $project;

    private Project $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->company = Tenant::factory()->create();
        // Every change-request code, so a refusal below is the project rule and never a missing permission.
        $all = Role::query()->create(['name' => 'zk-all-cr', 'scope' => 'system', 'is_active' => true]);
        foreach (['view', 'create', 'update', 'delete', 'submit', 'approve', 'reject', 'apply'] as $action) {
            $code = "change-request.$action";
            $permission = Permission::query()->where('name', $code)->orWhere('code', $code)->first()
                ?? Permission::query()->create(['name' => $code, 'code' => $code, 'module' => 'change-request', 'action' => $action]);
            $all->permissions()->attach($permission->id);
        }
        $this->owner = $this->persona($this->company, ['super_admin']);
        $this->pm = $this->persona($this->company, ['Project Manager', 'zk-all-cr']);
        $this->member = $this->persona($this->company, ['Project Member', 'zk-all-cr']);
        $this->outsider = $this->persona($this->company, ['Project Manager', 'zk-all-cr']);
        $this->project = $this->makeProject($this->company, 'ZKIN dự án', ['pm_id' => (string) $this->pm->id, 'code' => 'ZK-1', 'budget_total' => 1000]);
        $other = Tenant::factory()->create();
        $this->foreign = $this->makeProject($other, 'ZKIN công ty khác', ['code' => 'ZK-2']);
        $this->addParticipant($this->project, $this->member);
        $this->makeProject($this->company, 'Dự án khác Zk', ['pm_id' => (string) $this->outsider->id, 'code' => 'ZK-3']);
    }

    private function cr(string $status = 'draft', ?Project $project = null, ?User $by = null): ChangeRequest
    {
        $project ??= $this->project;

        return ChangeRequest::query()->create([
            'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'change_number' => 'ZKIN-' . Str::random(12),
            'title' => 'ZKIN tiêu đề', 'description' => 'ZKIN mô tả', 'change_type' => 'cost', 'impact_analysis' => 'ZKIN', 'cost_impact' => 777,
            'priority' => 'low', 'justification' => 'ZKIN', 'status' => $status, 'requested_at' => now(), 'requested_by' => (string) ($by ?? $this->pm)->id,
        ]);
    }

    private function web(User $user, string $method, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);
        $this->app['session']->flush();
        $this->withSession(['_token' => 'zk']);

        return $this->flushHeaders()->call($method, $path, $body, [], [], $this->transformHeadersToServerVars(['Referer' => url('/operator/change-requests'), 'X-CSRF-TOKEN' => 'zk']));
    }

    /** Status, address, message to the user and body, without the id asked for and what changes on every request. */
    private function answer(TestResponse $res, string $id): array
    {
        $body = (string) preg_replace(
            ['/name="(_token|csrf-token)"[^>]*>/', '/nonce="[^"]*"/', '/req_[A-Za-z0-9]+/', '/"(timestamp|request_id|trace_id)":"[^"]*"/', '/[A-Za-z0-9]{40}/'],
            '*',
            (string) $res->getContent()
        );

        $session = $res->baseResponse instanceof \Illuminate\Http\RedirectResponse ? $this->app['session']->all() : [];

        return [
            $res->getStatusCode(), $res->headers->get('Location'), $session['error'] ?? null,
            isset($session['errors']) ? $session['errors']->getMessages() : null, str_replace($id, '{ID}', $body),
        ];
    }

    /** @param callable(string): TestResponse $call */
    private function assertHiddenLikeMissing(string $label, callable $call, string $hidden, string $foreign, int $status): void
    {
        $answers = [];
        foreach (['missing' => (string) Str::ulid(), 'hidden' => $hidden, 'foreign' => $foreign] as $kind => $id) {
            $answers[$kind] = $this->answer($call($id), $id);
            $this->assertStringNotContainsString('ZKIN', (string) json_encode($answers[$kind], JSON_UNESCAPED_UNICODE), "$label $kind");
        }
        $this->assertSame($status, $answers['missing'][0], $label . ' ' . $answers['missing'][4]);
        $this->assertSame($answers['missing'], $answers['hidden'], "$label: hidden like missing");
        $this->assertSame($answers['missing'], $answers['foreign'], "$label: another company's like missing");
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: string}> method, path, body, status the change request needs */
    private function apiActions(): array
    {
        return [
            ['GET', '/%s', [], 'draft'],
            ['GET', '/%s/timeline', [], 'draft'],
            ['PUT', '/%s', ['title' => 'Zk sửa'], 'draft'],
            ['POST', '/%s/submit', [], 'draft'],
            ['POST', '/%s/approve', self::APPROVE, 'submitted'],
            ['POST', '/%s/reject', ['rejection_reason' => 'r'], 'submitted'],
            ['POST', '/%s/apply', [], 'approved'],
            ['DELETE', '/%s', [], 'draft'],
        ];
    }

    public function test_the_table_below_covers_every_api_route_of_one_change_request(): void
    {
        $covered = array_map(static fn (array $a): array => [$a[0], 'api/zena/change-requests' . str_replace('%s', '{id}', $a[1])], $this->apiActions());
        $covered = [...$covered, ['GET', 'api/zena/change-requests'], ['POST', 'api/zena/change-requests'], ['POST', 'api/zena/change-requests/{id}/links'], ['DELETE', 'api/zena/change-requests/{id}/links']];
        $this->assertSame($this->routedActions(\App\Http\Controllers\Api\ChangeRequestController::class), $this->coveredActions($covered));
        $this->assertSame(['POST api/v1/change-requests'], $this->routedActions(\Src\ChangeRequest\Controllers\ChangeRequestController::class));
    }

    public function test_the_api_answers_an_outsider_as_for_a_missing_change_request_and_changes_nothing(): void
    {
        $this->app['config']->set('app.debug', false);
        foreach ($this->apiActions() as [$method, $path, $body, $status]) {
            $hidden = (string) $this->cr($status)->id;
            $foreign = (string) $this->cr($status, $this->foreign)->id;
            $before = $this->snapshotTables('change_requests', 'projects', 'tasks', 'notifications', 'baselines', 'cr_links');
            $this->assertHiddenLikeMissing("$method $path", fn (string $id) => $this->callAs($this->outsider, $method, self::API . sprintf($path, $id), $body), $hidden, $foreign, 404);
            // The wrong body or state tells no more than the right one.
            $this->assertHiddenLikeMissing("$method $path, empty", fn (string $id) => $this->callAs($this->outsider, $method, self::API . sprintf($path, $id), ['title' => ['x'], 'approved_cost' => 'x']), $hidden, $foreign, 404);
            $this->assertSame($before, $this->snapshotTables('change_requests', 'projects', 'tasks', 'notifications', 'baselines', 'cr_links'), "$method $path");
        }
    }

    public function test_the_owner_the_pm_and_a_participant_keep_every_action(): void
    {
        foreach (['owner' => $this->owner, 'pm' => $this->pm, 'member' => $this->member] as $who => $user) {
            foreach ($this->apiActions() as [$method, $path, $body, $status]) {
                // Applying also creates a task, which keeps its own rule (O-17i: the PM or a participant with task.create).
                if ($path === '/%s/apply' && $who !== 'pm') {
                    continue;
                }
                $res = $this->callAs($user, $method, self::API . sprintf($path, $this->cr($status)->id), $body);
                $this->assertSame(200, $res->getStatusCode(), "$who $method $path " . $res->getContent());
            }
        }
    }

    /** O-17i stays: applying creates a task, so also the Owner, who sees every change request, must take part in the project. */
    public function test_the_owner_outside_the_project_sees_but_cannot_apply(): void
    {
        $cr = (string) $this->cr('approved')->id;
        $before = $this->snapshotTables('change_requests', 'projects', 'tasks', 'notifications', 'baselines', 'cr_links');
        $this->callAs($this->owner, 'GET', self::API . "/$cr")->assertOk();
        $this->callAs($this->owner, 'POST', self::API . "/$cr/apply")->assertForbidden();
        $this->assertSame($before, $this->snapshotTables('change_requests', 'projects', 'tasks', 'notifications', 'baselines', 'cr_links'));
        $this->addParticipant($this->project, $this->owner);
        $this->callAs($this->owner, 'POST', self::API . "/$cr/apply")->assertOk();
        $this->assertSame('implemented', DB::table('change_requests')->where('id', $cr)->value('status'));
    }

    public function test_links_of_a_hidden_change_request_follow(): void
    {
        $task = \App\Models\Task::factory()->create(['tenant_id' => (string) $this->company->id, 'project_id' => (string) $this->project->id, 'name' => 'ZKIN việc', 'title' => 'ZKIN việc']);
        $body = ['linked_type' => 'task', 'linked_id' => (string) $task->id];
        $cr = (string) $this->cr()->id;
        $foreign = (string) $this->cr('draft', $this->foreign)->id;
        $attach = fn (User $user, string $id, string $method) => $this->callAsWithBody($user, $method, self::API . "/$id/links", $body);

        $this->assertHiddenLikeMissing('attach', fn (string $id) => $attach($this->outsider, $id, 'POST'), $cr, $foreign, 404);
        $this->assertSame(0, DB::table('cr_links')->where('change_request_id', $cr)->count());
        $attach($this->member, $cr, 'POST')->assertOk();
        $this->assertHiddenLikeMissing('detach', fn (string $id) => $attach($this->outsider, $id, 'DELETE'), $cr, $foreign, 404);
        $this->assertSame(1, DB::table('cr_links')->where('change_request_id', $cr)->count());
        $attach($this->member, $cr, 'DELETE')->assertOk();
    }

    private function callAsWithBody(User $user, string $method, string $uri, array $body): TestResponse
    {
        $this->callAs($user, 'GET', '/api/zena/change-requests?per_page=1');

        return $this->json($method, $uri, $body);
    }

    public function test_the_lists_hold_only_change_requests_of_visible_projects(): void
    {
        $this->cr('submitted');
        $this->cr('submitted', $this->foreign);
        foreach ([self::API, self::API . '?search=ZKIN', self::API . '?status=submitted', self::API . "?project_id={$this->project->id}"] as $url) {
            $this->assertStringNotContainsString('ZKIN tiêu đề', $this->json_($this->callAs($this->outsider, 'GET', $url)), $url);
            foreach ([$this->owner, $this->pm, $this->member] as $user) {
                $this->assertSame(1, substr_count($this->json_($this->callAs($user, 'GET', $url)), 'ZKIN tiêu đề'), $url);
            }
        }
        foreach (['', '?search=ZKIN', '?status=submitted'] as $query) {
            $this->web($this->outsider, 'GET', "/operator/change-requests$query")->assertOk()->assertDontSee('ZKIN tiêu đề')->assertDontSee('ZKIN dự án');
            foreach ([$this->owner, $this->pm, $this->member] as $user) {
                $this->web($user, 'GET', "/operator/change-requests$query")->assertOk()->assertSee('ZKIN tiêu đề')->assertSee('ZKIN dự án');
            }
        }
        // The number on the operator page is the number its own link opens.
        $this->web($this->outsider, 'GET', '/operator')->assertOk()->assertSee('0 thay đổi');
        $this->web($this->pm, 'GET', '/operator')->assertOk()->assertSee('1 thay đổi');
        $this->web($this->owner, 'GET', '/operator')->assertOk()->assertSee('1 thay đổi');
    }

    private function json_(TestResponse $res): string
    {
        $res->assertOk();

        return (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE);
    }

    public function test_the_web_pages_follow_and_a_decision_from_outside_changes_nothing(): void
    {
        foreach (['GET|' => 'submitted', 'POST|/submit' => 'draft', 'POST|/approve' => 'submitted', 'POST|/reject' => 'submitted'] as $action => $status) {
            [$method, $path] = explode('|', $action);
            $hidden = (string) $this->cr($status)->id;
            $foreign = (string) $this->cr($status, $this->foreign)->id;
            $before = $this->snapshotTables('change_requests', 'projects', 'notifications');
            $this->assertHiddenLikeMissing("$method web$path", fn (string $id) => $this->web($this->outsider, $method, "/operator/change-requests/$id$path", ['rejection_reason' => 'r']), $hidden, $foreign, $method === 'GET' ? 404 : 302);
            $this->assertSame($before, $this->snapshotTables('change_requests', 'projects', 'notifications'), $action);
            foreach ([$this->owner, $this->pm, $this->member] as $user) {
                $own = (string) $this->cr($status)->id;
                $res = $this->web($user, $method, "/operator/change-requests/$own$path", ['rejection_reason' => 'r']);
                if ($method === 'GET') {
                    $res->assertOk()->assertSee('ZKIN tiêu đề');
                } else {
                    $res->assertRedirect("/operator/change-requests/$own")->assertSessionHas('success');
                    $this->web($user, 'GET', "/operator/change-requests/$own")->assertOk();
                }
            }
        }
    }

    public function test_a_change_request_is_created_only_in_a_visible_project(): void
    {
        $v1 = ['title' => 't', 'description' => 'd', 'priority' => 'low', 'visibility' => 'internal'];
        // The v1 gate also asks for the older code change_request.create, which Project Member holds.
        $member = $this->persona($this->company, ['Project Member', 'zk-all-cr'], 'admin');
        $before = $this->snapshotTables('change_requests');
        $create = [
            'zena' => fn (User $user, string $id) => $this->callAs($user, 'POST', self::API, ['project_id' => $id] + self::BODY),
            'v1' => fn (User $user, string $id) => $this->callAs($user, 'POST', '/api/v1/change-requests', ['project_id' => $id] + $v1),
            'web' => fn (User $user, string $id) => $this->web($user, 'POST', '/operator/change-requests', ['project_id' => $id] + self::BODY),
        ];
        foreach ($create as $label => $call) {
            $this->assertHiddenLikeMissing("create $label", fn (string $id) => $call($label === 'v1' ? $member : $this->outsider, $id), (string) $this->project->id, (string) $this->foreign->id, $label === 'web' ? 302 : 422);
        }
        $this->assertSame($before, $this->snapshotTables('change_requests'));

        $this->addParticipant($this->project, $member);
        $create['v1']($member, (string) $this->project->id)->assertCreated();
        foreach ([$this->owner, $this->pm, $this->member] as $user) {
            // The running number is read from the newest request, to the second.
            $this->travel(2)->seconds();
            $create['zena']($user, (string) $this->project->id)->assertCreated();
            $this->travel(2)->seconds();
            $create['web']($user, (string) $this->project->id)->assertSessionHas('success');
        }
    }

    public function test_joining_opens_and_leaving_closes_also_for_the_person_who_asked(): void
    {
        $cr = (string) $this->cr('submitted', null, $this->outsider)->id;
        // Asked for by the outsider and waiting for their decision: neither opens it.
        DB::table('change_requests')->where('id', $cr)->update(['assigned_to' => (string) $this->outsider->id]);
        $this->callAs($this->outsider, 'GET', self::API . "/$cr")->assertNotFound();
        $this->addParticipant($this->project, $this->outsider);
        $this->callAs($this->outsider, 'GET', self::API . "/$cr")->assertOk();
        DB::table('project_user_roles')->where('user_id', $this->outsider->id)->update(['deleted_at' => now()]);
        $this->callAs($this->outsider, 'POST', self::API . "/$cr/approve", self::APPROVE)->assertNotFound();
        $this->web($this->outsider, 'GET', "/operator/change-requests/$cr")->assertNotFound();
        $this->assertSame('submitted', DB::table('change_requests')->where('id', $cr)->value('status'));
    }

    public function test_the_permission_is_still_needed_and_the_owner_keeps_requests_of_a_deleted_project(): void
    {
        $plain = $this->persona($this->company, ['Project Member']);
        $this->addParticipant($this->project, $plain);
        $cr = (string) $this->cr('submitted')->id;
        $this->callAs($plain, 'GET', self::API . "/$cr")->assertForbidden();
        $this->callAs($plain, 'POST', self::API . "/$cr/approve", self::APPROVE)->assertForbidden();

        DB::table('projects')->where('id', $this->project->id)->update(['deleted_at' => now()]);
        $this->callAs($this->owner, 'GET', self::API . "/$cr")->assertOk();
        $this->web($this->owner, 'GET', "/operator/change-requests/$cr")->assertOk();
        $this->callAs($this->pm, 'GET', self::API . "/$cr")->assertNotFound();
    }

    public function test_an_uploader_outside_the_project_cannot_probe_a_change_request_by_linking_a_document(): void
    {
        $this->app['config']->set('app.debug', false);
        $user = $this->persona($this->company, ['Project Manager']);
        $document = Document::factory()->create(['tenant_id' => (string) $this->company->id, 'project_id' => (string) $this->project->id, 'uploaded_by' => (string) $user->id, 'created_by' => (string) $user->id]);
        $cr = (string) $this->cr()->id;
        $link = fn (User $by, string $id) => $this->callAs($by, 'POST', "/api/zena/documents/{$document->id}/link", ['linked_entity_type' => 'cr', 'linked_entity_id' => $id]);
        if ($link($user, (string) Str::ulid())->getStatusCode() === 403) {
            $role = Role::query()->create(['name' => 'zk-docs', 'scope' => 'system', 'is_active' => true]);
            foreach (['document.view', 'document.update'] as $code) {
                $role->permissions()->attach(Permission::query()->where('name', $code)->orWhere('code', $code)->firstOrFail()->id);
            }
            \App\Models\UserRole::query()->create(['user_id' => (string) $user->id, 'role_id' => (string) $role->id]);
            Cache::flush();
            $user = $user->fresh();
        }
        $this->assertHiddenLikeMissing('link document', fn (string $id) => $link($user, $id), $cr, (string) $this->cr('draft', $this->foreign)->id, 404);
        $this->assertNull(DB::table('documents')->where('id', $document->id)->value('linked_entity_id'));
        $this->addParticipant($this->project, $user);
        $link($user, $cr)->assertOk();
    }
}
