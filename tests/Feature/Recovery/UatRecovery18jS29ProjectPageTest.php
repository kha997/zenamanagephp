<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Account;
use App\Models\DeliverableTemplate;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\Task;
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
 * OWN-2026-024 S0.29 (Owner decision 2026-12-25, "Chọn Giới hạn"; supersedes O-3 for these pages): only the Owner, the
 * project's PM and the people who take part in it open the project page, its edit page, the one-page OPPM and the other reads
 * of one project. Anyone else is answered exactly as for a project that does not exist. No grant.
 */
#[Group('uat-recovery-18')]
class UatRecovery18jS29ProjectPageTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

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
        $this->owner = $this->persona($this->company, ['super_admin']);
        $this->pm = $this->persona($this->company, ['Project Manager']);
        $this->member = $this->persona($this->company, ['Project Member']);
        $this->outsider = $this->persona($this->company, ['Project Manager']);
        $this->project = $this->makeProject($this->company, 'ZUKIN dự án', ['pm_id' => (string) $this->pm->id, 'code' => 'ZU-1']);
        $this->foreign = $this->makeProject(Tenant::factory()->create(), 'ZUKIN công ty khác', ['code' => 'ZU-2']);
        $this->addParticipant($this->project, $this->member);
        $this->makeProject($this->company, 'Dự án khác Zu', ['pm_id' => (string) $this->outsider->id, 'code' => 'ZU-3']);
        $this->task('ZUKIN việc');
    }

    private function task(string $name, array $attributes = []): Task
    {
        return Task::factory()->create($attributes + [
            'tenant_id' => (string) $this->company->id, 'project_id' => (string) $this->project->id, 'name' => $name, 'title' => $name,
            'status' => 'pending', 'assigned_to' => null, 'assignee_id' => null,
        ]);
    }

    private function web(User $user, string $method, string $path, array $body = [], string $from = '/app/projects'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);
        $this->app['session']->flush();
        $this->withSession(['_token' => 'zu']);

        return $this->flushHeaders()->call($method, $path, $body, [], [], $this->transformHeadersToServerVars(['Referer' => url($from), 'X-CSRF-TOKEN' => 'zu']));
    }

    /** What a caller can tell apart, without the id asked for and what changes on every request. */
    private function answer(TestResponse $res, string $id): array
    {
        $body = (string) preg_replace(
            ['/name="(_token|csrf-token)"[^>]*>/', '/nonce="[^"]*"/', '/req_[A-Za-z0-9]+/', '/"(timestamp|request_id|trace_id)":"[^"]*"/', '/[A-Za-z0-9]{40}/'],
            '*',
            (string) $res->getContent()
        );

        return [$res->getStatusCode(), $res->headers->get('Location'), str_replace($id, '{ID}', $body)];
    }

    /** @param callable(User, string): TestResponse $call */
    private function assertClosedToOutsiders(string $label, callable $call, ?User $nobody = null): void
    {
        foreach (array_filter([$this->outsider, $nobody]) as $user) {
            $answers = [];
            foreach (['missing' => (string) Str::ulid(), 'hidden' => (string) $this->project->id, 'foreign' => (string) $this->foreign->id] as $kind => $id) {
                $answers[$kind] = $this->answer($call($user, $id), $id);
                $this->assertStringNotContainsString('ZUKIN', $answers[$kind][2], "$label $kind");
            }
            $this->assertSame(404, $answers['missing'][0], $label);
            $this->assertSame($answers['missing'], $answers['hidden'], "$label: hidden like missing");
            $this->assertSame($answers['missing'], $answers['foreign'], "$label: another company's like missing");
        }
    }

    public function test_the_project_pages_open_only_for_who_may_see_the_project(): void
    {
        $nobody = $this->persona($this->company);
        foreach (['' => true, '/edit' => true, '/oppm' => false, '/oppm/decisions' => false, '/oppm/snapshots' => false, '/milestones' => false] as $page => $ungated) {
            $this->assertClosedToOutsiders("GET project$page", fn (User $user, string $id) => $this->web($user, 'GET', "/app/projects/$id$page"), $ungated ? $nobody : null);
            foreach ([$this->owner, $this->pm, $this->member] as $user) {
                $this->web($user, 'GET', "/app/projects/{$this->project->id}$page")->assertOk()->assertSee('ZUKIN dự án');
            }
            // Without a role nothing of the project shows, whatever the refusal.
            $this->assertStringNotContainsString('ZUKIN', (string) $this->web($nobody, 'GET', "/app/projects/{$this->project->id}$page")->getContent());
        }
        // Taking part opens the page, leaving closes it.
        $this->addParticipant($this->project, $this->outsider);
        $this->web($this->outsider, 'GET', "/app/projects/{$this->project->id}")->assertOk();
        DB::table('project_user_roles')->where('user_id', $this->outsider->id)->update(['deleted_at' => now()]);
        $this->web($this->outsider, 'GET', "/app/projects/{$this->project->id}")->assertNotFound();
    }

    public function test_oppm_snapshots_milestone_and_document_reads_and_the_oppm_forms_follow(): void
    {
        $this->web($this->pm, 'POST', "/app/projects/{$this->project->id}/oppm/snapshots", ['period_label' => 'Kỳ Zu'])->assertSessionHasNoErrors();
        $snapshot = (string) DB::table('oppm_snapshots')->where('project_id', $this->project->id)->value('id');
        $this->assertNotSame('', $snapshot, 'the PM closed a period');
        foreach (["/oppm/snapshots/$snapshot", "/oppm/snapshots/$snapshot/compare"] as $page) {
            $this->assertClosedToOutsiders("GET project$page", fn (User $user, string $id) => $this->web($user, 'GET', "/app/projects/$id$page"));
            $this->web($this->member, 'GET', "/app/projects/{$this->project->id}$page")->assertOk();
        }
        $template = DeliverableTemplate::factory()->create(['tenant_id' => (string) $this->company->id, 'context' => 'project']);
        $version = \App\Models\DeliverableTemplateVersion::factory()->create(['tenant_id' => (string) $this->company->id, 'deliverable_template_id' => (string) $template->id, 'published_at' => now(), 'storage_path' => 'zu/t.html']);
        \Illuminate\Support\Facades\Storage::fake('local')->put('zu/t.html', '<p>x</p>');
        $this->assertNotNull($version);
        $this->mock(\App\Services\DeliverablePdfExportService::class)->shouldReceive('render')->andReturn('%PDF-zu');
        $this->assertClosedToOutsiders('GET document', fn (User $user, string $id) => $this->web($user, 'GET', "/app/projects/$id/documents/{$template->id}"));
        $this->web($this->member, 'GET', "/app/projects/{$this->project->id}/documents/{$template->id}")->assertOk();

        $before = $this->snapshotTables('oppm_snapshots', 'project_milestones');
        foreach (['/oppm/summary' => ['summary' => 'zu'], '/oppm/decisions' => ['title' => 'zu'], '/oppm/snapshots' => ['period_label' => 'Kỳ Zu'], '/milestones' => ['name' => 'zu']] as $form => $body) {
            $this->assertClosedToOutsiders("POST project$form", fn (User $user, string $id) => $this->web($user, 'POST', "/app/projects/$id$form", $body));
        }
        $this->assertSame($before, $this->snapshotTables('oppm_snapshots', 'project_milestones'));
    }

    public function test_the_other_reads_of_one_project_follow(): void
    {
        $this->app['config']->set('app.debug', false);
        foreach (['/api/projects/%s', '/api/v1/projects/%s', '/api/zena/projects/%s', '/api/v1/rbac/assignments/projects/%s/users'] as $url) {
            $this->assertClosedToOutsiders("GET $url", fn (User $user, string $id) => $this->callAs($user, 'GET', sprintf($url, $id)));
            $this->callAs($this->member, 'GET', sprintf($url, $this->project->id))->assertOk()->assertSee((string) $this->project->id);
            // api/projects/{id} and its api/zena twin keep their older, narrower check on top: the Owner and the PM are refused there, not told it is missing.
            foreach ([$this->owner, $this->pm] as $user) {
                $this->callAs($user, 'GET', sprintf($url, $this->project->id))->assertStatus(str_contains($url, '/v1/') ? 200 : 403);
            }
        }

        $this->assertClosedToOutsiders('GET legacy', fn (User $user, string $id) => $this->web($user, 'GET', "/projects/$id"));
        $this->web($this->member, 'GET', "/projects/{$this->project->id}")->assertOk()->assertSee('ZUKIN');
    }

    public function test_the_baseline_reads_of_a_project_follow(): void
    {
        $baseline = static fn (string $project, User $by): string => (string) \Src\CoreProject\Models\Baseline::query()->create([
            'project_id' => $project, 'type' => 'execution', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'cost' => 987654321, 'version' => 1, 'created_by' => (string) $by->id,
        ])->id;
        $hidden = $baseline((string) $this->project->id, $this->pm);
        $foreign = $baseline((string) $this->foreign->id, $this->pm);
        foreach (['/baselines', '/baselines/report', '/baselines/current', '/variance'] as $read) {
            $this->assertClosedToOutsiders("GET v1$read", fn (User $user, string $id) => $this->callAs($user, 'GET', "/api/v1/projects/$id$read"));
        }
        $own = $baseline((string) Project::query()->where('code', 'ZU-3')->value('id'), $this->outsider);
        foreach (['/api/v1/baselines/%s', '/api/v1/baselines/%s/history', "/api/v1/baselines/%s/compare/$own", "/api/v1/baselines/$own/compare/%s"] as $url) {
            $answers = [];
            foreach ([(string) Str::ulid(), $hidden, $foreign] as $id) {
                $answers[] = $this->answer($this->callAs($this->outsider, 'GET', sprintf($url, $id)), $id);
            }
            $this->assertSame(404, $answers[0][0], $url);
            $this->assertSame([$answers[0], $answers[0]], [$answers[1], $answers[2]], $url);
        }
        foreach ([$this->owner, $this->pm, $this->member] as $user) {
            $this->callAs($user, 'GET', "/api/v1/projects/{$this->project->id}/baselines/report")->assertOk()->assertSee('987654321');
            $this->assertNotSame(404, $this->callAs($user, 'GET', "/api/v1/baselines/$hidden")->getStatusCode());
        }
    }

    public function test_other_pages_name_the_project_without_a_dead_link(): void
    {
        $id = (string) $this->project->id;
        $codes = Role::query()->create(['name' => 'Zu pages', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $codes->permissions()->sync(Permission::query()->whereIn('code', ['crm.view', 'work.view'])->pluck('id')->all());
        DB::table('user_roles')->insert(array_map(static fn (User $user): array => ['user_id' => (string) $user->id, 'role_id' => (string) $codes->id, 'created_at' => now(), 'updated_at' => now()], [$this->outsider, $this->member]));
        Cache::flush();
        $account = Account::query()->create(['tenant_id' => (string) $this->company->id, 'account_type' => Account::TYPE_INDIVIDUAL, 'display_name' => 'Khách Zu', 'status' => Account::STATUS_ACTIVE]);
        $opportunity = Opportunity::query()->create([
            'tenant_id' => (string) $this->company->id, 'account_id' => (string) $account->id, 'opportunity_name' => 'Cơ hội Zu', 'service_category' => 'architecture',
            'pipeline_stage' => Opportunity::STAGE_WON, 'created_by' => (string) $this->owner->id,
        ]);
        $opportunity->forceFill(['converted_project_id' => $id])->save();
        $link = '/app/projects/' . $id . '"';

        foreach (["/operator/crm/opportunities/{$opportunity->id}", "/app/projects/$id/work-instances"] as $page) {
            $this->web($this->outsider, 'GET', $page)->assertOk()->assertSee('ZUKIN dự án')->assertDontSee($link, false);
            $this->web($this->member, 'GET', $page)->assertOk()->assertSee('ZUKIN dự án')->assertSee($link, false);
        }
    }

    public function test_who_holds_a_task_without_taking_part_keeps_the_task_but_gets_no_dead_link(): void
    {
        $assignee = $this->persona($this->company, ['Project Member']);
        $task = $this->task('Zu việc giao', ['assigned_to' => (string) $assignee->id]);
        $link = '/app/projects/' . $this->project->id . '"';

        $this->web($assignee, 'GET', "/app/tasks/{$task->id}")->assertOk()->assertSee('ZUKIN dự án')->assertDontSee($link, false);
        $this->web($assignee, 'GET', "/app/projects/{$this->project->id}")->assertNotFound();
        $this->web($this->member, 'GET', "/app/tasks/{$task->id}")->assertOk()->assertSee($link, false);

        // The milestones on "Hôm nay" come from the projects of one's open tasks.
        $this->task('Zu việc của thành viên', ['assigned_to' => (string) $this->member->id]);
        \App\Models\ProjectMilestone::query()->create(['project_id' => (string) $this->project->id, 'name' => 'Zu mốc', 'target_date' => now()->addDays(3)->toDateString()]);
        $this->web($assignee, 'GET', '/app/today')->assertOk()->assertSee('Zu mốc')->assertSee('ZUKIN dự án')->assertDontSee($link, false);
        $this->web($this->member, 'GET', '/app/today')->assertOk()->assertSee('Zu mốc')->assertSee('/app/projects/' . $this->project->id . '"', false);
    }

    /** What the database holds for the hidden project, to prove a refusal wrote nothing. */
    private function stored(): string
    {
        return (string) json_encode([
            DB::table('projects')->orderBy('id')->get(), DB::table('baselines')->orderBy('id')->get(), DB::table('project_user_roles')->count(),
            DB::table('audit_logs')->where('action', 'project.manager.changed')->count(),
        ]);
    }

    /** Owner decision 2026-12-25 "Giới hạn sửa": the canonical Project Manager holds project.update, but only for its own projects. */
    public function test_a_project_is_changed_only_by_who_may_see_it(): void
    {
        $this->assertTrue($this->outsider->hasPermission('project.update'), 'every canonical PM holds project.update');
        $deleter = Role::query()->create(['name' => 'Zu delete', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $deleter->permissions()->sync(Permission::query()->where('code', 'project.delete')->pluck('id')->all());
        DB::table('user_roles')->insert(['user_id' => (string) $this->outsider->id, 'role_id' => (string) $deleter->id, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        $body = ['name' => 'Zu đổi tên', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'];
        $baseline = ['type' => 'execution', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'cost' => 5];
        $before = $this->stored();

        foreach ([
            ['PUT', '/api/projects/%s', $body], ['PATCH', '/api/projects/%s', $body], ['PUT', '/api/zena/projects/%s', $body],
            ['PUT', '/api/projects/%s', $body + ['pm_id' => (string) $this->member->id]],
            ['DELETE', '/api/projects/%s', []], ['DELETE', '/api/zena/projects/%s', []], ['DELETE', '/api/v1/projects/%s', []],
            ['POST', '/api/projects/%s/status', ['status' => 'active']], ['POST', '/api/projects/%s/recalculate-progress', []], ['POST', '/api/projects/%s/recalculate-actual-cost', []],
            ['PATCH', '/api/v1/projects/%s', []], ['PATCH', '/api/v1/projects/%s', ['name' => '']], ['PUT', '/api/v1/projects/%s', $body],
            ['POST', '/api/v1/projects/%s/baselines', $baseline], ['POST', '/api/v1/projects/%s/baselines', []], ['POST', '/api/v1/projects/%s/baselines/from-current', ['type' => 'execution']],
        ] as [$method, $url, $data]) {
            $this->assertClosedToOutsiders("$method $url", fn (User $user, string $id) => $this->callAs($user, $method, sprintf($url, $id), $data));
        }
        foreach ([['PUT', '/projects/%s', $body], ['DELETE', '/projects/%s', []], ['POST', '/app/projects/%s/baseline', ['type' => 'contract']]] as [$method, $url, $data]) {
            $this->assertClosedToOutsiders("$method $url", fn (User $user, string $id) => $this->web($user, $method, sprintf($url, $id), $data));
        }
        // The edit form answers a hidden project as a missing one: back, with the same message.
        $form = fn (string $id): array => [$this->answer($this->web($this->outsider, 'PUT', "/app/projects/$id", $body), $id), session('error'), session('success')];
        $missing = $form((string) Str::ulid());
        $this->assertNull($missing[2]);
        $this->assertSame([$missing, $missing], [$form((string) $this->project->id), $form((string) $this->foreign->id)]);
        $this->assertSame($before, $this->stored(), 'nothing was written');

        // Who may see the project and holds the code changes it as before; taking part is enough.
        foreach ([$this->owner, $this->pm] as $user) {
            $this->callAs($user, 'PUT', "/api/projects/{$this->project->id}", ['name' => 'ZUKIN dự án'] + $body)->assertOk()->assertSee('ZUKIN');
            $this->callAs($user, 'PATCH', "/api/v1/projects/{$this->project->id}", ['description' => 'zu'])->assertOk()->assertSee('ZUKIN');
        }
        $this->addParticipant($this->project, $this->outsider);
        $this->callAs($this->outsider, 'POST', "/api/projects/{$this->project->id}/recalculate-progress")->assertOk();
        $this->web($this->outsider, 'POST', "/app/projects/{$this->project->id}/baseline", ['type' => 'execution'])->assertSessionHas('success');
        $this->assertSame(1, DB::table('baselines')->where('project_id', $this->project->id)->count());
    }

    public function test_the_changes_to_a_baseline_follow(): void
    {
        $make = fn (string $project): string => (string) \Src\CoreProject\Models\Baseline::query()->create([
            'project_id' => $project, 'type' => 'execution', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'cost' => 1, 'version' => 1, 'created_by' => (string) $this->pm->id,
        ])->id;
        $hidden = $make((string) $this->project->id);
        $before = $this->stored();
        foreach ([['PATCH', '', ['cost' => 9]], ['PATCH', '', ['cost' => 'x']], ['POST', '/rebaseline', []], ['DELETE', '', []]] as [$method, $tail, $data]) {
            [$missing, $answer] = array_map(fn (string $id): array => $this->answer($this->callAs($this->outsider, $method, "/api/v1/baselines/$id$tail", $data), $id), [(string) Str::ulid(), $hidden]);
            $this->assertSame(404, $missing[0], "$method $tail");
            $this->assertSame($missing, $answer, "$method $tail");
        }
        $this->assertSame($before, $this->stored());
        $this->callAs($this->pm, 'PATCH', "/api/v1/baselines/$hidden", ['cost' => 9]);
        $this->assertEquals(9, DB::table('baselines')->where('id', $hidden)->value('cost'));
    }

    /** A work group carries the progress and cost of its project, so changing one is changing the project. */
    public function test_the_changes_to_a_work_group_follow(): void
    {
        $deleter = Role::query()->create(['name' => 'Zu component', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $deleter->permissions()->sync(Permission::query()->whereIn('code', ['component.create', 'component.update', 'component.delete'])->pluck('id')->all());
        foreach ([$this->outsider, $this->pm] as $user) {
            DB::table('user_roles')->insert(['user_id' => (string) $user->id, 'role_id' => (string) $deleter->id, 'created_at' => now(), 'updated_at' => now()]);
            $user->forceFill(['role' => 'admin'])->save(); // only opens the older gate of api/components
        }
        Cache::flush();
        $make = fn (): string => (string) \Src\CoreProject\Models\Component::query()->create([
            'project_id' => (string) $this->project->id, 'tenant_id' => (string) $this->company->id, 'name' => 'ZUKIN nhóm', 'progress_percent' => 10, 'planned_cost' => 100,
        ])->id;
        $hidden = $make();
        $all = fn (): string => $this->stored() . json_encode(DB::table('components')->orderBy('id')->get());
        $before = $all();
        foreach ([['name' => 'Zu nhóm', 'planned_cost' => 5], []] as $data) {
            $this->assertClosedToOutsiders('POST components', fn (User $user, string $id) => $this->callAs($user, 'POST', "/api/v1/projects/$id/components", $data));
        }
        foreach ([['PATCH', '/api/v1/components/%s', ['progress_percent' => 90]], ['PATCH', '/api/v1/components/%s', ['progress_percent' => 'x']], ['DELETE', '/api/v1/components/%s', []], ['PUT', '/api/components/%s', []], ['DELETE', '/api/components/%s', []]] as [$method, $url, $data]) {
            [$missing, $answer] = array_map(fn (string $id): array => $this->answer($this->callAs($this->outsider, $method, sprintf($url, $id), $data), $id), [(string) Str::ulid(), $hidden]);
            $this->assertSame(404, $missing[0], "$method $url");
            $this->assertSame($missing, $answer, "$method $url");
        }
        $this->assertSame($before, $all(), 'nothing was written');

        $this->callAs($this->pm, 'POST', "/api/v1/projects/{$this->project->id}/components", ['name' => 'Zu nhóm', 'planned_cost' => 5])->assertSuccessful();
        $this->callAs($this->pm, 'PATCH', "/api/v1/components/$hidden", ['progress_percent' => 90])->assertOk();
        $this->assertEquals(90, DB::table('components')->where('id', $hidden)->value('progress_percent'));
        $this->callAs($this->pm, 'DELETE', "/api/v1/components/$hidden")->assertOk();
        $this->callAs($this->pm, 'DELETE', '/api/components/' . $make())->assertOk();
        $this->assertSame(1, DB::table('components')->where('project_id', $this->project->id)->count());
    }

    /** O-16 stays: a project.assign_manager holder outside the project appoints its PM, and only that. */
    public function test_who_appoints_managers_from_outside_changes_only_the_manager(): void
    {
        $role = Role::query()->create(['name' => 'Zu appoint', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $role->permissions()->sync(Permission::query()->whereIn('code', ['project.view', 'project.update', 'project.assign_manager', 'auth.bulk.manage'])->pluck('id')->all());
        $admin = $this->persona($this->company, ['Zu appoint']);
        $admin->forceFill(['role' => 'admin'])->save(); // only opens the older gate of the bulk routes (as in UatRecovery04d)
        $this->assertTrue($admin->hasPermission('project.assign_manager') && $admin->hasPermission('auth.bulk.manage'));
        $id = (string) $this->project->id;
        $body = ['name' => 'Zu đổi tên', 'start_date' => '2026-02-02', 'end_date' => '2026-12-31'];
        $name = fn (): string => (string) DB::table('projects')->where('id', $id)->value('name');

        $this->callAs($admin, 'PUT', "/api/projects/$id", $body)->assertNotFound();
        $res = $this->callAs($admin, 'PUT', "/api/projects/$id", $body + ['pm_id' => (string) $this->outsider->id])->assertOk();
        $this->assertStringNotContainsString('ZUKIN', (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame([(string) $this->outsider->id, 'ZUKIN dự án'], [(string) DB::table('projects')->where('id', $id)->value('pm_id'), $name()]);

        $bulk = fn (User $user, array $data): array => (array) $this->callAs($user, 'POST', '/api/auth/bulk/projects/update', ['updates' => [['id' => $id, 'data' => $data]]])->json('data');
        $done = $bulk($admin, ['name' => 'Zu đổi tên', 'pm_id' => (string) $this->pm->id]);
        $this->assertSame([1, [['id' => $id, 'pm_id' => (string) $this->pm->id]]], [$done['success'] ?? null, $done['updated_projects'] ?? null]);
        foreach ([['name' => 'Zu đổi tên'], ['tenant_id' => 'x']] as $data) {
            $refused = $bulk($admin, $data);
            $this->assertSame([0, 1], [$refused['success'] ?? null, $refused['failed'] ?? null]);
            $this->assertSame('No query results for model [App\\Models\\Project].', $refused['errors'][0]['error'] ?? null);
        }
        $this->assertSame('ZUKIN dự án', $name());

        // The screen for it: the manager and nothing else; it lands on the project list, not on a page the user may not open.
        DB::table('projects')->where('id', $id)->update(['description' => 'ZUBI mô tả', 'budget_planned' => 987654, 'start_date' => '2026-03-04', 'end_date' => '2026-11-12']);
        $page = "/app/projects/$id/edit";
        $form = $this->web($admin, 'GET', $page)->assertOk()->assertSee('Bổ nhiệm quản lý dự án')->assertSee('name="pm_id"', false);
        foreach (['ZUBI', '987654', '2026-03-04', '2026-11-12', 'name="name"', 'name="budget_planned"', 'name="client_id"', "/app/projects/$id\""] as $hidden) {
            $hidden === "/app/projects/$id\"" ? $form->assertDontSee('href="' . $hidden, false) : $form->assertDontSee($hidden, false);
        }
        $row = fn (): array => \Illuminate\Support\Arr::except((array) DB::table('projects')->where('id', $id)->first(), ['pm_id', 'updated_at']);
        $before = $row();
        $this->web($admin, 'PUT', "/app/projects/$id", ['pm_id' => (string) $this->outsider->id], $page)->assertRedirect(route('app.projects'))->assertSessionHas('success');
        $this->assertSame((string) $this->outsider->id, (string) DB::table('projects')->where('id', $id)->value('pm_id'));
        $this->web($admin, 'PUT', "/app/projects/$id", ['pm_id' => (string) $this->pm->id] + $body, $page)->assertSessionHas('success');
        $this->web($admin, 'PUT', "/app/projects/$id", ['pm_id' => ''], $page)->assertSessionHasErrors(['pm_id' => 'Hãy chọn quản lý dự án.']);
        foreach (['', (string) $admin->id] as $refused) {
            $this->web($admin, 'PUT', "/app/projects/$id", ['pm_id' => $refused], $page)->assertRedirect(url($page))->assertSessionMissing('success');
        }
        $this->assertSame([(string) $this->pm->id, $before], [(string) DB::table('projects')->where('id', $id)->value('pm_id'), $row()]);

        // The project's own manager and the Owner keep the whole form; another company's project stays missing.
        foreach ([$this->pm, $this->owner] as $user) {
            $this->web($user, 'GET', $page)->assertOk()->assertSee('name="budget_planned"', false);
        }
        $this->web($admin, 'GET', "/app/projects/{$this->foreign->id}/edit")->assertNotFound();
        // Once it takes part in the project, who may appoint managers has the whole form too.
        $this->addParticipant($this->project, $admin);
        $this->web($admin, 'GET', $page)->assertOk()->assertSee('name="budget_planned"', false);
        $this->web($admin, 'PUT', "/app/projects/$id", $body, $page)->assertRedirect(url("/app/projects/$id"));
        $this->assertSame('Zu đổi tên', $name());
    }

    public function test_the_project_export_holds_only_projects_the_user_may_see(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        foreach ([[], ['project_ids' => [(string) $this->project->id]]] as $chosen) {
            $count = fn (User $user): mixed => $this->callAs($user, 'POST', '/api/projects/bulk/export', ['format' => 'json'] + $chosen)->assertOk()->json('data.total_projects');
            $this->assertSame([$chosen === [] ? 1 : 0, 1, $chosen === [] ? 2 : 1], [$count($this->outsider), $count($this->pm), $count($this->owner)]);
        }
    }

    public function test_leaving_a_project_leads_to_the_project_list(): void
    {
        $extra = Role::query()->create(['name' => 'Zu manage', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $extra->permissions()->sync(Permission::query()->where('code', 'role.assign')->pluck('id')->all());
        $manager = $this->persona($this->company, ['Project Manager', 'Zu manage']);
        $page = "/app/projects/{$this->project->id}";
        foreach ([$manager, $this->outsider] as $user) {
            $this->web($this->owner, 'POST', "$page/members", ['user_id' => (string) $user->id], $page)->assertSessionHas('status');
        }
        $this->web($manager, 'PUT', $page, ['name' => 'ZUKIN dự án', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])->assertRedirect($page)->assertSessionHas('success');
        $this->web($manager, 'POST', "$page/baseline", ['type' => 'contract'])->assertRedirect($page)->assertSessionHas('success');
        // Someone who removes himself from the project is not sent back to a page he may no longer open.
        $this->web($manager, 'POST', "$page/members/{$manager->id}/remove", [], $page)->assertRedirect(route('app.projects'))->assertSessionHas('status');
        $this->web($this->owner, 'POST', "$page/members/{$this->outsider->id}/remove", [], $page)->assertRedirect(url($page))->assertSessionHas('status');
    }

    /** Found here: the notification listener read each participant as an array, so any change of progress in a project with participants ended in an error. */
    public function test_progress_of_a_work_group_can_change_in_a_project_with_participants(): void
    {
        $component = \App\Models\Component::factory()->create(['tenant_id' => (string) $this->company->id, 'project_id' => (string) $this->project->id, 'progress_percent' => 10]);
        $told = [];
        \Illuminate\Support\Facades\Event::listen(\Src\Notification\Events\NotificationTriggered::class, static function ($event) use (&$told): void {
            $told[] = $event->userId;
        });
        $component->update(['progress_percent' => 40]);
        $this->assertSame([], $told, 'no rule, nobody is told');

        DB::table('notification_rules')->insert([
            'id' => (string) Str::ulid(), 'user_id' => (string) $this->member->id, 'event_key' => 'component.progress.updated', 'project_id' => (string) $this->project->id,
            'is_enabled' => true, 'channels' => json_encode(['inapp']), 'min_priority' => 'normal', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Someone removed from the project, with the same rule, is not told.
        $this->addParticipant($this->project, $this->outsider, removed: true);
        DB::table('notification_rules')->insert([
            'id' => (string) Str::ulid(), 'user_id' => (string) $this->outsider->id, 'event_key' => 'component.progress.updated', 'project_id' => (string) $this->project->id,
            'is_enabled' => true, 'channels' => json_encode(['inapp']), 'min_priority' => 'normal', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $component->update(['progress_percent' => 60]);
        $this->assertSame([(string) $this->member->id], array_values(array_unique($told)));
    }
}
