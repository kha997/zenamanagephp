<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\DashboardWidget;
use App\Models\Project;
use App\Models\Rfi;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\RoleBasedWidgetDataCalculator;
use App\Services\DashboardRoleBasedService;
use App\Support\DashboardProjectScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09i — OWN-2026-024 DASH-1: which projects a role dashboard may show.
 *
 * Before the repair `users.role` (a legacy free-text column) opened projects: "system_admin" saw every project of the company,
 * four role names could switch into any project, the project context answered any project with its budget, and the task and
 * RFI figures of several roles covered the whole company.
 *
 * Contract: canonical `project.view` AND (current PM or active participant); the company Owner (canonical authority) sees the
 * whole company. `users.role` only chooses which widgets are drawn.
 */
#[Group('uat-recovery-09')]
class UatRecovery09iDash1DashboardProjectAccessTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private const BASE = '/api/v1/dashboard/role-based';

    private const LEGACY_ROLES = ['system_admin', 'project_manager', 'design_lead', 'site_engineer', 'qc_inspector', 'client_rep', 'subcontractor_lead'];

    private Tenant $a;

    private Tenant $b;

    private Project $mine;

    private Project $other;

    private Project $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->mine = $this->makeProject($this->a, 'A-MINE', ['budget_total' => 100]);
        $this->other = $this->makeProject($this->a, 'A-HIDDEN', ['budget_total' => 555000]);
        $this->foreign = $this->makeProject($this->b, 'B-SECRET', ['budget_total' => 987654]);
        foreach ([$this->mine, $this->other, $this->foreign] as $project) {
            $this->addWork($project);
        }
    }

    public function test_no_legacy_role_value_opens_a_project_the_user_does_not_take_part_in(): void
    {
        $service = app(DashboardRoleBasedService::class);
        $calculator = app(RoleBasedWidgetDataCalculator::class);
        foreach (self::LEGACY_ROLES as $legacyRole) {
            $user = $this->persona($this->a, ['site_engineer'], $legacyRole);
            $this->addParticipant($this->mine, $user);
            // The site-engineer filter looks at the assignee: name this user on every task, hidden and foreign ones included.
            DB::table('tasks')->update(['assigned_to' => $user->id]);
            foreach ([$service, $calculator] as $source) {
                // Pre-existing: task progress filters two legacy values on a `category` column and RFI status two on a `discipline`
                // column; neither column exists (an error on MySQL, always empty on SQLite), so there is nothing to observe.
                $tasksWork = !in_array($legacyRole, ['design_lead', 'qc_inspector'], true);
                $rfisWork = !in_array($legacyRole, ['design_lead', 'site_engineer'], true);
                // Matching rows exist, so an empty result would be a vacuous pass.
                if ($tasksWork) {
                    $this->assertNotEmpty(($source === $service ? $service->getTaskProgressData($user) : $calculator->taskProgress($user))['recent_tasks'], "{$legacyRole} " . $source::class);
                }
                if ($rfisWork) {
                    $this->assertNotEmpty(($source === $service ? $service->getRFIStatusData($user) : $calculator->rfiStatus($user))['recent_rfis'], "{$legacyRole} " . $source::class);
                }
                // Pre-existing: the service's own overview crashes for two legacy values (it names a model that does not exist;
                // the API uses the calculator), and the project-manager overview counts overdue tasks by a `due_date` column
                // that does not exist (an error on MySQL).
                $overviewWorks = $legacyRole !== 'project_manager' && !($source === $service && in_array($legacyRole, ['site_engineer', 'qc_inspector'], true));
                $overviewOf = fn (?string $id = null): array => $source === $service ? $service->getProjectOverviewData($user, $id) : $calculator->projectOverview($user, $id);
                $budget = $source === $service ? $service->getBudgetTrackingData($user) : $calculator->budgetTracking($user);
                if ($overviewWorks) {
                    $this->assertSame(1, $overviewOf()['total_projects'], "{$legacyRole} overview " . $source::class);
                }
                $this->assertEquals(100, $budget['total_budget'], "{$legacyRole} budget " . $source::class);
                foreach ([null, (string) $this->other->id, (string) $this->foreign->id] as $projectId) {
                    $tasks = !$tasksWork ? ['recent_tasks' => []] : ($source === $service ? $service->getTaskProgressData($user, $projectId) : $calculator->taskProgress($user, $projectId));
                    $rfis = !$rfisWork ? ['recent_rfis' => []] : ($source === $service ? $service->getRFIStatusData($user, $projectId) : $calculator->rfiStatus($user, $projectId));
                    foreach ([...$tasks['recent_tasks'], ...$rfis['recent_rfis']] as $item) {
                        $this->assertStringContainsString('A-MINE', (string) ($item['title'] ?? $item['subject']), "{$legacyRole} " . $source::class);
                    }
                    if ($overviewWorks) {
                        $this->assertSame($projectId === null ? 1 : 0, $overviewOf($projectId)['total_projects'], "{$legacyRole} named " . $source::class);
                    }
                    $money = $source === $service ? $service->getBudgetTrackingData($user, $projectId) : $calculator->budgetTracking($user, $projectId);
                    $this->assertEquals($projectId === null ? 100 : 0, $money['total_budget'], "{$legacyRole} named budget " . $source::class);
                }
            }
        }
    }

    public function test_the_api_hides_a_project_the_user_does_not_take_part_in(): void
    {
        $this->addWidgets();
        foreach (self::LEGACY_ROLES as $legacyRole) {
            $user = $this->persona($this->a, ['site_engineer'], $legacyRole);
            $this->addParticipant($this->mine, $user);

            $this->assertProjectList($user, [(string) $this->mine->id], $legacyRole);

            $switch = $this->callAs($user, 'POST', self::BASE . '/switch-project', ['project_id' => (string) $this->other->id]);
            $this->assertSame(403, $switch->getStatusCode(), "{$legacyRole}: " . $switch->getContent());

            $context = $this->callAs($user, 'GET', self::BASE . "/project-context?project_id={$this->other->id}");
            $this->assertSame(200, $context->getStatusCode(), (string) $context->getContent());
            $this->assertNull($context->json('data.current_project'), $legacyRole);

            if ($legacyRole === 'project_manager') {
                $widgets = $this->callAs($user, 'GET', self::BASE . '/widgets?include_data=1');
                $this->assertSame(200, $widgets->getStatusCode(), (string) $widgets->getContent());
                $this->assertStringContainsString('A-MINE', (string) $widgets->getContent(), 'the widgets carry data, so hiding is observable');
                $this->assertStringNotContainsString('A-HIDDEN', (string) $widgets->getContent());
                $this->assertStringNotContainsString('555000', (string) $widgets->getContent());
                $named = (string) $this->callAs($user, 'GET', self::BASE . "/widgets?include_data=1&project_id={$this->other->id}")->getContent();
                $this->assertStringNotContainsString('A-HIDDEN', $named);
            }
            // Alerts are the user's own notifications and are not filtered by project (report 110 section 6).
            foreach (['', '/widgets', '/summary', '/metrics'] as $path) {
                $res = $this->callAs($user, 'GET', self::BASE . $path . "?project_id={$this->other->id}");
                $this->assertStringNotContainsString('A-HIDDEN', (string) $res->getContent(), "{$legacyRole} {$path}");
                $this->assertStringNotContainsString('555000', (string) $res->getContent(), "{$legacyRole} {$path}");
            }
            $this->assertSame(403, $this->callAs($user, 'GET', self::BASE . "?project_id={$this->other->id}")->getStatusCode(), $legacyRole);
            $own = $this->callAs($user, 'GET', self::BASE . "/project-context?project_id={$this->mine->id}");
            $this->assertSame('A-MINE', $own->json('data.current_project.name'), (string) $own->getContent());
            $this->assertSame([(string) $this->mine->id], array_column($own->json('data.available_projects'), 'id'));
        }
    }

    /** Status codes for a foreign id are the ones GAP-052 and the integration suite already pin; no data crosses. */
    public function test_a_foreign_project_gives_no_data_even_to_the_owner(): void
    {
        $owner = $this->persona($this->a, ['super_admin'], 'system_admin');
        $expected = ['' => 403, '/widgets' => 403, '/project-context' => 200];
        foreach (['', '/widgets', '/summary', '/metrics', '/alerts', '/project-context'] as $path) {
            $res = $this->callAs($owner, 'GET', self::BASE . $path . "?project_id={$this->foreign->id}");
            if (isset($expected[$path])) {
                $this->assertSame($expected[$path], $res->getStatusCode(), "{$path}: " . $res->getContent());
            }
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent(), $path);
            $this->assertStringNotContainsString('987654', (string) $res->getContent(), $path);
        }
        $this->assertNull($this->callAs($owner, 'GET', self::BASE . "/project-context?project_id={$this->foreign->id}")->json('data.current_project'));
        $this->assertSame(404, $this->callAs($owner, 'POST', self::BASE . '/switch-project', ['project_id' => (string) $this->foreign->id])->getStatusCode());
    }

    public function test_pm_participant_and_owner_see_their_projects_and_removal_ends_it(): void
    {
        $service = app(DashboardRoleBasedService::class);
        $pm = $this->persona($this->a, ['Project Manager', 'site_engineer'], 'client_rep');
        DB::table('projects')->where('id', $this->mine->id)->update(['pm_id' => $pm->id]);
        $removed = $this->persona($this->a, ['site_engineer'], 'client_rep');
        $this->addParticipant($this->mine, $removed, true);
        $owner = $this->persona($this->a, ['super_admin'], 'client_rep');

        $this->assertSame(1, $service->getProjectOverviewData($pm)['total_projects']);
        $this->assertSame(0, $service->getProjectOverviewData($removed)['total_projects']);
        $this->assertSame(2, $service->getProjectOverviewData($owner)['total_projects']);
        $this->assertSame(200, $this->callAs($owner, 'GET', self::BASE . "?project_id={$this->other->id}")->getStatusCode());
        $switch = $this->callAs($pm, 'POST', self::BASE . '/switch-project', ['project_id' => (string) $this->mine->id]);
        $this->assertSame(200, $switch->getStatusCode(), (string) $switch->getContent());
        $this->assertProjectList($owner, [(string) $this->mine->id, (string) $this->other->id], 'owner');
    }

    public function test_participation_without_project_view_or_in_a_deleted_project_shows_nothing(): void
    {
        $service = app(DashboardRoleBasedService::class);
        // 'admin' passes the parameterless gate, so the 403 below comes from the project scope.
        $noPermission = $this->persona($this->a, [], 'admin');
        $this->addParticipant($this->mine, $noPermission);
        $this->assertSame(0, $service->getProjectOverviewData($noPermission)['total_projects']);
        $this->assertSame(403, $this->callAs($noPermission, 'POST', self::BASE . '/switch-project', ['project_id' => (string) $this->mine->id])->getStatusCode());

        $owner = $this->persona($this->a, ['super_admin'], 'system_admin');
        DB::table('projects')->where('id', $this->other->id)->update(['deleted_at' => now()]);
        $this->assertSame(1, $service->getProjectOverviewData($owner)['total_projects']);
        $this->assertSame(0, $service->getTaskProgressData($owner, (string) $this->other->id)['total_tasks']);
    }

    public function test_the_project_scope_itself_never_leaves_the_company(): void
    {
        $owner = $this->persona($this->a, ['super_admin']);
        $this->assertTrue(DashboardProjectScope::allows($owner, (string) $this->other->id));
        $this->assertFalse(DashboardProjectScope::allows($owner, (string) $this->foreign->id));
        // A foreign PM assignment or participation row opens nothing either.
        $member = $this->persona($this->a, ['site_engineer']);
        DB::table('projects')->where('id', $this->foreign->id)->update(['pm_id' => $member->id]);
        $this->addParticipant($this->foreign, $member);
        $this->assertFalse(DashboardProjectScope::allows($member, (string) $this->foreign->id));
    }

    /**
     * The project list selects two columns that do not exist (`progress_percentage`, `budget`): SQLite reads them as text,
     * MySQL fails the request for everybody, before and after this repair. Either way no other project may appear.
     *
     * @param list<string> $expected
     */
    private function assertProjectList(User $user, array $expected, string $label): void
    {
        $list = $this->callAs($user, 'GET', self::BASE . '/projects');
        if (DB::getDriverName() === 'sqlite') {
            $this->assertSame(200, $list->getStatusCode(), (string) $list->getContent());
            $this->assertEqualsCanonicalizing($expected, array_column($list->json('data.projects'), 'id'), $label);

            return;
        }
        $this->assertSame(500, $list->getStatusCode(), "{$label}: the list works on this driver now; assert its contents");
        $this->assertStringNotContainsString('A-HIDDEN', (string) $list->getContent(), $label);
    }

    private function addWidgets(): void
    {
        foreach (['project_overview', 'task_progress', 'budget_tracking', 'rfi_status'] as $code) {
            DashboardWidget::create([
                'name' => $code, 'code' => $code, 'type' => 'card', 'category' => 'overview', 'description' => $code,
                'config' => json_encode([]), 'permissions' => json_encode(self::LEGACY_ROLES), 'is_active' => true, 'tenant_id' => $this->a->id,
            ]);
        }
    }

    private function addWork(Project $project): void
    {
        $user = User::factory()->create(['tenant_id' => $project->tenant_id]);
        for ($row = 0; $row < 2; $row++) {
            $task = Task::factory()->create(['project_id' => $project->id, 'tenant_id' => $project->tenant_id]);
            DB::table('tasks')->where('id', $task->id)->update(['title' => $project->name . '-TASK', 'name' => $project->name . '-TASK']);
            Rfi::query()->create([
                'title' => $project->name . '-RFI', 'subject' => $project->name . '-RFI', 'description' => 'd', 'question' => 'q', 'status' => 'open', 'priority' => 'high',
                'rfi_number' => 'RFI-' . Str::ulid(), 'created_by' => $user->id, 'asked_by' => $user->id, 'due_date' => now()->addDay(),
                'project_id' => $project->id, 'tenant_id' => $project->tenant_id,
            ]);
        }
    }
}
