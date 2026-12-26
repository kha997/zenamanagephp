<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Src\WorkTemplate\Controllers\ProjectTaskController;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09e — OWN-2026-024 WTPT-1: tenant isolation of `api/v1/work-template/projects/{p}/tasks*`.
 *
 * Before the repair the tasks were filtered by the project id in the URL only: a seeded Project Manager of company A read and
 * changed company B's template tasks.
 *
 * Contract: the URL project must be a live project of the caller's company; otherwise a 404 identical to a missing project,
 * before any field validation, with nothing written. A phase set on a task must belong to the same project.
 */
#[Group('uat-recovery-09')]
class UatRecovery09eWtpt1TemplateTaskIsolationTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private const BY_PROJECT = [
        ['GET', 'api/v1/work-template/projects/{p}/tasks'],
        ['GET', 'api/v1/work-template/projects/{p}/tasks/conditional'],
        ['GET', 'api/v1/work-template/projects/{p}/tasks/{t}'],
        ['PUT', 'api/v1/work-template/projects/{p}/tasks/{t}'],
        ['PUT', 'api/v1/work-template/projects/{p}/tasks/{t}/progress'],
        ['POST', 'api/v1/work-template/projects/{p}/tasks/{t}/toggle-conditional'],
    ];

    /** Names a controller method that does not exist (500 for everyone). */
    private const BROKEN = [['GET', 'api/v1/work-template/search/tasks']];

    private Tenant $a;

    private Tenant $b;

    private User $pmA;

    private Project $pA;

    private Project $pB;

    /** @var array{phase: string, task: string} */
    private array $ownA;

    /** @var array{phase: string, task: string} */
    private array $ofB;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pmA = $this->persona($this->a, ['Project Manager']);
        // OWN-2026-024 S0.20 fixture: the task API follows the task page (VisibleTaskScope), which needs project.view and a project the user leads or takes part in.
        $this->pA = $this->makeProject($this->a, 'A-OWN-PROJECT', ['pm_id' => (string) $this->pmA->id]);
        $this->pB = $this->makeProject($this->b, 'B-SECRET-PROJECT');
        $this->ownA = $this->makeTemplateTask($this->pA, 'A-OWN');
        $this->ofB = $this->makeTemplateTask($this->pB, 'B-SECRET');
    }

    public function test_every_routed_template_task_action_is_covered_here(): void
    {
        $this->assertSame($this->coveredActions([...self::BY_PROJECT, ...self::BROKEN]), $this->routedActions(ProjectTaskController::class));
    }

    public function test_a_foreign_project_gives_nothing_and_looks_missing(): void
    {
        $before = $this->snapshotTables('project_tasks', 'project_phases');
        $owner = $this->persona($this->a, ['super_admin']);
        foreach ([$this->pmA, $owner] as $actor) {
            foreach (self::BY_PROJECT as [$method, $template]) {
                $bodies = $method === 'GET' ? [[]] : [
                    ['name' => 'written by A', 'progress_percent' => 50, 'is_visible' => false],
                    ['name' => ['not a string'], 'progress_percent' => 'x', 'is_visible' => 'x'],
                    ['phase_id' => $this->ofB['phase'], 'progress_percent' => 50],
                    ['phase_id' => (string) Str::ulid(), 'progress_percent' => 50],
                ];
                foreach ($bodies as $body) {
                    $this->assertForeignLooksMissing(
                        $actor,
                        $method,
                        $this->uri($template, (string) $this->pB->id, $this->ofB['task']),
                        $this->uri($template, (string) Str::ulid(), (string) Str::ulid()),
                        $body
                    );
                }
            }
        }
        $this->assertSame($before, $this->snapshotTables('project_tasks', 'project_phases'));
    }

    public function test_a_deleted_project_gives_nothing(): void
    {
        DB::table('projects')->where('id', $this->pA->id)->update(['deleted_at' => now()]);
        $before = $this->snapshotTables('project_tasks');
        foreach (self::BY_PROJECT as [$method, $template]) {
            $res = $this->callAs($this->pmA, $method, $this->uri($template, (string) $this->pA->id, $this->ownA['task']), ['progress_percent' => 50]);
            $this->assertSame(404, $res->getStatusCode(), "{$method} {$template}: " . $res->getContent());
        }
        $this->assertSame($before, $this->snapshotTables('project_tasks'));
    }

    public function test_a_foreign_task_under_an_own_project_stays_unreachable(): void
    {
        $before = $this->snapshotTables('project_tasks');
        foreach (self::BY_PROJECT as [$method, $template]) {
            if (!str_contains($template, '{t}')) {
                continue;
            }
            $res = $this->callAs($this->pmA, $method, $this->uri($template, (string) $this->pA->id, $this->ofB['task']), ['progress_percent' => 50]);
            $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        }
        $this->assertSame($before, $this->snapshotTables('project_tasks'));
    }

    public function test_a_phase_must_belong_to_the_same_project(): void
    {
        $other = $this->makeTemplateTask($this->makeProject($this->a, 'A-OTHER'), 'A-OTHER');
        $url = "/api/v1/work-template/projects/{$this->pA->id}/tasks/{$this->ownA['task']}";
        $before = $this->snapshotTables('project_tasks');
        $absent = $this->callAs($this->pmA, 'PUT', $url, ['phase_id' => (string) Str::ulid()]);
        $this->assertSame(422, $absent->getStatusCode(), (string) $absent->getContent());
        foreach ([$this->ofB['phase'], $other['phase']] as $phase) {
            $this->assertSame($this->responseShape($absent), $this->responseShape($this->callAs($this->pmA, 'PUT', $url, ['phase_id' => $phase])));
        }
        $this->assertSame($before, $this->snapshotTables('project_tasks'));

        // On MySQL the response of a task with a phase fails for everybody (the phase resource returns a SUM string where an
        // int is declared), before and after this repair; the write itself is what must still work.
        DB::table('project_tasks')->where('id', $this->ownA['task'])->update(['phase_id' => null]);
        $accepted = $this->callAs($this->pmA, 'PUT', $url, ['phase_id' => $this->ownA['phase']]);
        $this->assertNotContains($accepted->getStatusCode(), [403, 404, 422], (string) $accepted->getContent());
        $this->assertSame($this->ownA['phase'], DB::table('project_tasks')->where('id', $this->ownA['task'])->value('phase_id'));
    }

    public function test_the_owning_company_keeps_everything_that_worked_before(): void
    {
        $base = "/api/v1/work-template/projects/{$this->pA->id}/tasks";
        // Without a phase: on MySQL the phase part of the response is broken (see the phase test).
        DB::table('project_tasks')->where('id', $this->ownA['task'])->update(['phase_id' => null]);
        foreach ([$base, "{$base}/conditional", "{$base}/{$this->ownA['task']}"] as $url) {
            $res = $this->callAs($this->pmA, 'GET', $url);
            $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
            $this->assertStringContainsString('A-OWN-TASK', (string) $res->getContent());
        }
        $this->assertSame(200, $this->callAs($this->pmA, 'PUT', "{$base}/{$this->ownA['task']}", ['name' => 'A-RENAMED'])->getStatusCode());
        $this->assertSame(200, $this->callAs($this->pmA, 'PUT', "{$base}/{$this->ownA['task']}/progress", ['progress_percent' => 40])->getStatusCode());
        $row = DB::table('project_tasks')->where('id', $this->ownA['task'])->first();
        $this->assertSame('A-RENAMED', $row->name);
        $this->assertEquals(40, $row->progress_percent);
    }

    private function uri(string $template, string $projectId, string $taskId): string
    {
        return '/' . strtr($template, ['{p}' => $projectId, '{t}' => $taskId]);
    }

    /** @return array{phase: string, task: string} */
    private function makeTemplateTask(Project $project, string $prefix): array
    {
        $stamp = ['created_at' => now(), 'updated_at' => now()];
        $phase = (string) Str::ulid();
        DB::table('project_phases')->insert(['id' => $phase, 'project_id' => $project->id, 'name' => $prefix . '-PHASE', 'order' => 1] + $stamp);
        $task = (string) Str::ulid();
        DB::table('project_tasks')->insert([
            'id' => $task, 'project_id' => $project->id, 'phase_id' => $phase, 'name' => $prefix . '-TASK', 'duration_days' => 1,
            'progress_percent' => 0, 'status' => 'pending', 'conditional_tag' => 'x', 'is_hidden' => false,
        ] + $stamp);

        return ['phase' => $phase, 'task' => $task];
    }
}
