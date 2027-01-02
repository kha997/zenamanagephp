<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\ChangeRequest;
use App\Models\Contract;
use App\Models\Ncr;
use App\Models\Project;
use App\Models\Rfi;
use App\Models\Submittal;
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
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 backlog S0.6, Owner instruction 2026-12-12 "Làm S0.6": the S0.5 rule on more pages: Dashboard (recent
 * projects), Calendar, Operator schedule and Operator search. The Owner sees all; everyone else only the projects it leads
 * or takes part in, plus tasks really assigned to it (T1) where tasks are listed. Another company never appears. No grant.
 * Workload by Owner decision "Chọn WL-1" (Owner and task.assign holders keep the company view). Same rule as S0.4/S0.5:
 * DashboardProjectScope (+ T1 for tasks).
 */
#[Group('uat-recovery-17')]
class UatRecovery17hS06PagesScopeTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const ROLES = ['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'];

    private Tenant $a;

    private Tenant $b;

    /** @var array<string, User> */
    private array $people = [];

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        foreach (self::ROLES as $role) {
            $this->people[$role] = $this->persona($this->a, [$role]);
        }
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zq', ['pm_id' => (string) $this->people['Project Manager']->id, 'code' => 'ZQ-CHUNG']);
        foreach (['Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->addParticipant($this->projects['Chung'], $this->people[$role]);
        }
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zq', ['code' => 'ZQ-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($this->b, 'Dự án Công ty B Zq', ['code' => 'ZQ-B']);
        foreach ($this->projects as $key => $project) {
            Task::factory()->create([
                'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'name' => "Việc lịch $key", 'title' => "Việc lịch $key",
                'status' => 'pending', 'progress_percent' => 0,
                'start_date' => now()->toDateString(), 'end_date' => now()->addDays(5)->toDateString(),
                'assigned_to' => null, 'assignee_id' => null, // the factory would assign a user of no company here
            ]);
        }
    }

    private function page(User $u, string $uri): TestResponse
    {
        $res = $this->actingAs($u)->get($uri);
        $this->assertSame(200, $res->getStatusCode(), "$uri " . substr((string) $res->getContent(), 0, 200));

        return $res;
    }

    /** @param list<string> $names */
    private function shown(User $u, string $uri, array $names): array
    {
        $html = (string) $this->page($u, $uri)->getContent();
        $seen = array_values(array_filter($names, fn ($n) => str_contains($html, $n)));
        sort($seen);

        return $seen;
    }

    private const PROJECT_NAMES = ['Dự án Chung Zq', 'Dự án Riêng Zq', 'Dự án Công ty B Zq'];

    private const CAL_TASKS = ['Việc lịch Chung', 'Việc lịch Riêng', 'Việc lịch Công ty B'];

    public function test_dashboard_recent_projects_follow_the_rule(): void
    {
        $this->assertSame(['Dự án Chung Zq', 'Dự án Riêng Zq'], $this->shown($this->people['super_admin'], '/app/dashboard', self::PROJECT_NAMES));
        foreach (['Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->assertSame(['Dự án Chung Zq'], $this->shown($this->people[$role], '/app/dashboard', self::PROJECT_NAMES), $role);
        }
    }

    public function test_calendar_follows_the_rule_plus_own_assigned_tasks(): void
    {
        $this->assertSame(['Việc lịch Chung', 'Việc lịch Riêng'], $this->shown($this->people['super_admin'], '/app/calendar', self::CAL_TASKS));
        foreach (['Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->assertSame(['Việc lịch Chung'], $this->shown($this->people[$role], '/app/calendar', self::CAL_TASKS), $role);
        }
        // T1: a task really assigned to the user, in a project it is not in, stays on its calendar; an observer row does not.
        $assignee = $this->persona($this->a, ['Project Member']);
        $observer = $this->persona($this->a, ['Project Member']);
        $mine = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $this->projects['Riêng']->id, 'name' => 'Việc lịch giao tôi', 'title' => 'Việc lịch giao tôi',
            'status' => 'pending', 'progress_percent' => 0, 'start_date' => now()->toDateString(), 'end_date' => now()->addDays(3)->toDateString()]);
        foreach ([[$assignee, 'assignee'], [$observer, 'observer']] as [$u, $role]) {
            DB::table('task_assignments')->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'task_id' => (string) $mine->id, 'user_id' => (string) $u->id,
                'role' => $role, 'split_percent' => 0, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $all = array_merge(self::CAL_TASKS, ['Việc lịch giao tôi']);
        $this->assertSame(['Việc lịch giao tôi'], $this->shown($assignee, '/app/calendar', $all));
        $this->assertSame([], $this->shown($observer, '/app/calendar', $all));
    }

    public function test_operator_schedule_lists_only_own_projects_and_never_opens_another(): void
    {
        $this->assertSame(['Dự án Chung Zq', 'Dự án Riêng Zq'], $this->shown($this->people['super_admin'], '/operator/schedule', self::PROJECT_NAMES));
        foreach (['Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->assertSame(['Dự án Chung Zq'], $this->shown($this->people[$role], '/operator/schedule', self::PROJECT_NAMES), $role);
            // Asking for another project by id shows none of its tasks.
            $html = (string) $this->page($this->people[$role], '/operator/schedule?project_id=' . $this->projects['Riêng']->id)->getContent();
            $this->assertStringNotContainsString('Việc lịch Riêng', $html, $role);
            $this->assertStringNotContainsString('Dự án Riêng Zq', $html, $role);
        }
        // Control: the Owner opening that project sees its task.
        $this->assertStringContainsString('Việc lịch Riêng', (string) $this->page($this->people['super_admin'], '/operator/schedule?project_id=' . $this->projects['Riêng']->id)->getContent());
    }

    /**
     * Owner decision "Chọn WL-1": the Owner and holders of task.assign (Project Managers) keep the whole-company Workload;
     * Member, Finance and site_engineer see only work of their own projects plus work really assigned to them.
     */
    public function test_workload_wl1_managers_see_the_company_others_only_their_own_work(): void
    {
        $mine = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $this->projects['Riêng']->id, 'name' => 'Việc lịch giao FN', 'title' => 'Việc lịch giao FN',
            'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => (string) $this->people['Finance']->id]);
        $all = array_merge(self::CAL_TASKS, ['Việc lịch giao FN']);
        $this->assertSame(['Việc lịch Chung', 'Việc lịch Riêng', 'Việc lịch giao FN'], $this->shown($this->people['super_admin'], '/app/workload', $all), 'Owner');
        $this->assertSame(['Việc lịch Chung', 'Việc lịch Riêng', 'Việc lịch giao FN'], $this->shown($this->people['Project Manager'], '/app/workload', $all), 'PM (task.assign): whole company');
        $this->assertSame(['Việc lịch Chung'], $this->shown($this->people['Project Member'], '/app/workload', $all), 'Member');
        $this->assertSame(['Việc lịch Chung'], $this->shown($this->people['site_engineer'], '/app/workload', $all), 'site_engineer');
        $this->assertSame(['Việc lịch Chung', 'Việc lịch giao FN'], $this->shown($this->people['Finance'], '/app/workload', $all), 'Finance: own project + own assigned work');
        $this->assertNotNull($mine);
    }

    public function test_dashboard_activity_feed_follows_the_rule(): void
    {
        foreach (['Chung' => 'zq.chung.event', 'Riêng' => 'zq.rieng.event'] as $key => $eventKey) {
            DB::table('event_records')->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->projects[$key]->id,
                'aggregate_type' => 'project', 'aggregate_id' => (string) $this->projects[$key]->id, 'event_key' => $eventKey,
                'payload' => '{}', 'occurred_at' => now(),
            ]);
        }
        DB::table('event_records')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'project_id' => null,
            'aggregate_type' => 'tenant', 'aggregate_id' => (string) $this->a->id, 'event_key' => 'zq.company.event',
            'payload' => '{}', 'occurred_at' => now(),
        ]);
        $keys = ['zq.chung.event', 'zq.company.event', 'zq.rieng.event'];
        $this->assertSame($keys, $this->shown($this->people['super_admin'], '/app/dashboard', $keys));
        $this->assertSame(['zq.chung.event', 'zq.company.event'], $this->shown($this->people['Project Member'], '/app/dashboard', $keys));
    }

    private function revoke(string $role, string $code): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) \Src\RBAC\Models\Role::query()->where('name', $role)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
            'permission_code' => $code, 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17h revocation case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
    }

    public function test_workload_design_items_and_revocable_manager_view(): void
    {
        foreach (['Chung', 'Riêng'] as $key) {
            DB::table('design_items')->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->projects[$key]->id,
                'name' => "Hạng mục TK $key", 'created_by' => (string) $this->people['super_admin']->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $names = array_merge(self::CAL_TASKS, ['Hạng mục TK Chung', 'Hạng mục TK Riêng']);
        // Design items follow the same rule as tasks for a non-manager.
        $this->assertSame(['Hạng mục TK Chung', 'Việc lịch Chung'], $this->shown($this->people['Project Member'], '/app/workload', $names));
        // WL-1 is revocable: a PM whose task.assign is revoked gets the limited view.
        $this->assertContains('Hạng mục TK Riêng', $this->shown($this->people['Project Manager'], '/app/workload', $names));
        $this->revoke('Project Manager', 'task.assign');
        $this->assertSame(['Hạng mục TK Chung', 'Việc lịch Chung'], $this->shown($this->people['Project Manager'], '/app/workload', $names), 'PM without task.assign');
        // The role name super_admin alone (without admin.company.manage) is not the Owner: it gets the limited view (it holds
        // no task.assign), and here it is in no project.
        $this->revoke('super_admin', 'admin.company.manage');
        $this->assertSame([], $this->shown($this->people['super_admin'], '/app/workload', $names), 'super_admin without Owner authority');
    }

    public function test_operator_search_scopes_site_diaries(): void
    {
        foreach ($this->projects as $key => $project) {
            DB::table('site_diaries')->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id,
                'diary_number' => 'ZQD-' . strtoupper(substr(md5($key), 0, 6)), 'diary_date' => now()->toDateString(),
                'work_performed' => "Zq nhật ký $key", 'created_by' => (string) $this->people['super_admin']->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $numbers = [];
        foreach (array_keys($this->projects) as $key) {
            $numbers[$key] = 'ZQD-' . strtoupper(substr(md5($key), 0, 6));
        }
        $member = $this->shown($this->people['Project Member'], '/operator/search?q=Zq', array_values($numbers));
        $this->assertSame([$numbers['Chung']], $member, 'Member: own project diary only');
        $owner = $this->shown($this->people['super_admin'], '/operator/search?q=Zq', array_values($numbers));
        $this->assertContains($numbers['Riêng'], $owner);
        $this->assertNotContains($numbers['Công ty B'], $owner);
    }

    /** @param list<string> $personas */
    private function grantAllSearchViews(array $personas): void
    {
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'S06 test search viewer', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['project.view', 'rfi.view', 'submittal.view', 'change-request.view', 'contract.view', 'inspection.view'] as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ($personas as $persona) {
            DB::table('user_roles')->insert(['user_id' => (string) $this->people[$persona]->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        }
        Cache::flush();
    }

    public function test_operator_search_finds_only_records_of_own_projects(): void
    {
        foreach ($this->projects as $key => $project) {
            $attrs = ['tenant_id' => $project->tenant_id, 'project_id' => $project->id];
            Rfi::factory()->create($attrs + ['title' => "Zq RFI $key", 'subject' => "Zq RFI $key"]);
            Submittal::factory()->create($attrs + ['title' => "Zq Submittal $key"]);
            ChangeRequest::factory()->create($attrs + ['title' => "Zq CR $key"]);
            Contract::factory()->create($attrs + ['title' => "Zq HĐ $key"]);
            Ncr::factory()->create($attrs + ['title' => "Zq NCR $key"]);
        }
        $names = [];
        foreach (['RFI', 'Submittal', 'CR', 'HĐ', 'NCR'] as $type) {
            foreach (array_keys($this->projects) as $key) {
                $names[] = "Zq $type $key";
            }
        }
        $names = array_merge($names, self::PROJECT_NAMES);
        $own = ['Dự án Chung Zq', 'Zq CR Chung', 'Zq HĐ Chung', 'Zq NCR Chung', 'Zq RFI Chung', 'Zq Submittal Chung'];
        sort($own);
        // Since S0.8 each result type also needs its page's view code. This test pins the project scope only, so the
        // personas hold every result type's code through a test-owned role; per-type checks are in UatRecovery17jS08.
        $this->grantAllSearchViews(['Project Manager', 'Project Member', 'Finance', 'site_engineer']);
        foreach (['Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->assertSame($own, $this->shown($this->people[$role], '/operator/search?q=Zq', $names), $role);
        }
        $owner = $this->shown($this->people['super_admin'], '/operator/search?q=Zq', $names);
        $this->assertContains('Zq RFI Riêng', $owner);
        $this->assertContains('Dự án Riêng Zq', $owner);
        foreach ($owner as $n) {
            $this->assertStringNotContainsString('Công ty B', $n, 'Owner never sees another company');
        }
    }
}
