<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Controllers\Web\ContractPageController;
use App\Models\Contract;
use App\Models\ContractPayment;
use App\Models\MaterialRequest;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\Rfi;
use App\Models\Submittal;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkInstance;
use App\Models\WorkInstanceStep;
use App\Services\BusinessKpiService;
use App\Services\Dashboard\RoleBasedWidgetDataCalculator;
use App\Support\Dashboard\Availability;
use App\Support\Dashboard\Freshness;
use App\Support\Dashboard\MetricResult;
use App\Support\Dashboard\Reliability;
use App\Support\SiteTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * OWN-2026-024 S0.38 — something is overdue from the day after its deadline, everywhere. On the day itself there is still
 * time. The day is the one at the site (S0.36).
 */
class UatRecovery18rS38OverdueDayTest extends TestCase
{
    use RefreshDatabase;
    use TenantUserFactoryTrait;

    /** 1 November at the site: just after midnight, 06:30, noon and just before midnight. */
    private const ON_THE_DAY = ['2026-10-31 17:00:00', '2026-10-31 23:30:00', '2026-11-01 05:00:00', '2026-11-01 16:59:59'];

    private const THE_DAY_AFTER = '2026-11-01 17:00:00';

    private const DUE = '2026-11-01';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::ON_THE_DAY[1]);
        $this->tenant = Tenant::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_deadline_passes_when_its_day_ends_at_the_site(): void
    {
        foreach (self::ON_THE_DAY as $now) {
            Carbon::setTestNow($now);
            foreach ([self::DUE, self::DUE . ' 08:00:00', Carbon::parse(self::DUE), Carbon::parse(self::DUE . ' 08:00:00'), '2026-11-02', null, ''] as $deadline) {
                $this->assertFalse(SiteTime::isPastDue($deadline), $now . ' ' . $deadline);
            }
            $this->assertTrue(SiteTime::isPastDue('2026-10-31'), $now);
            $this->assertTrue(SiteTime::isPastDue(Carbon::parse('2026-10-31 23:59:00')), $now);
        }
        Carbon::setTestNow(self::THE_DAY_AFTER);
        $this->assertTrue(SiteTime::isPastDue(self::DUE));
        $this->assertTrue(SiteTime::isPastDue(Carbon::parse(self::DUE . ' 08:00:00')));
    }

    public function test_records_and_their_lists_are_overdue_from_the_day_after(): void
    {
        $project = $this->project();
        $common = ['tenant_id' => (string) $this->tenant->id, 'project_id' => (string) $project->id];
        $rfi = Rfi::factory()->create($common + ['due_date' => self::DUE, 'status' => 'pending']);
        $submittal = Submittal::factory()->create($common + ['due_date' => self::DUE, 'status' => 'submitted']);
        $inspection = QcInspection::factory()->create(['tenant_id' => (string) $this->tenant->id, 'inspection_date' => self::DUE, 'status' => 'scheduled']);
        $material = (new MaterialRequest())->forceFill(['required_date' => self::DUE, 'status' => 'pending']);
        $ticket = (new SupportTicket())->forceFill(['due_date' => self::DUE . ' 09:00:00', 'status' => 'open']);

        $overdue = static fn (): array => [
            (bool) $rfi->is_overdue, (bool) $submittal->is_overdue, (bool) $inspection->is_overdue, (bool) $material->is_overdue, (bool) $ticket->is_overdue,
            Rfi::query()->overdue()->exists(), Submittal::query()->overdue()->exists(), QcInspection::query()->overdue()->exists(),
        ];
        foreach (self::ON_THE_DAY as $now) {
            Carbon::setTestNow($now);
            $this->assertSame(array_fill(0, 8, false), $overdue(), $now);
            $this->assertSame(0, $rfi->days_until_due, $now);
            $this->assertSame('warning', $ticket->sla_status, $now);
            $this->assertStringContainsString("< '2026-11-01'", MaterialRequest::query()->overdue()->toRawSql());
            $this->assertStringContainsString("< '2026-11-01'", SupportTicket::query()->overdue()->toRawSql());
        }
        Carbon::setTestNow(self::THE_DAY_AFTER);
        $this->assertSame(array_fill(0, 8, true), $overdue());
        $this->assertSame(-1, $rfi->days_until_due);
        $this->assertSame('breach', $ticket->sla_status);
    }

    public function test_an_unpaid_instalment_is_overdue_from_the_day_after(): void
    {
        $user = $this->createTenantUser($this->tenant, [], ['admin'], ['contract.view', 'project.view']);
        $project = $this->project($user);
        $contract = Contract::factory()->create(['tenant_id' => (string) $this->tenant->id, 'project_id' => (string) $project->id]);
        foreach ([['Đợt 1', self::DUE, 100], ['Không hạn', null, 7]] as [$name, $due, $amount]) {
            ContractPayment::factory()->create([
                'tenant_id' => (string) $this->tenant->id, 'contract_id' => (string) $contract->id, 'name' => $name, 'due_date' => $due,
                'amount' => $amount, 'status' => ContractPayment::STATUS_PLANNED,
            ]);
        }
        $debt = function (): array {
            Cache::flush();
            $result = app(BusinessKpiService::class)->outstandingDebt((string) $this->tenant->id);

            return [$result['total'], $result['overdue_total'], $result['overdue_count'], $result['aging']['not_due'], $result['aging']['due_1_30'], $result['aging']['due_31_60']];
        };
        $page = fn (): int => $this->actingAs($user)->get(action([ContractPageController::class, 'show'], [(string) $contract->id]))->assertOk()->viewData('finance')['overdue_count'];
        $portal = fn (): string => view('portal.dashboard', $this->portalData($project, $contract))->render();

        foreach (self::ON_THE_DAY as $now) {
            Carbon::setTestNow($now);
            $this->assertSame([107.0, 0.0, 0, 107.0, 0.0, 0.0], $debt(), $now);
            $this->assertSame(0, $page(), $now);
            $this->assertStringNotContainsString('Quá hạn', $portal(), $now);
        }
        Carbon::setTestNow(self::THE_DAY_AFTER);
        $this->assertSame([107.0, 100.0, 1, 7.0, 100.0, 0.0], $debt());
        $this->assertSame(1, $page());
        $this->assertSame(1, substr_count($portal(), 'Quá hạn'));

        // The groups of the report change on a whole day: 30 days late, then 31.
        Carbon::setTestNow('2026-12-01 16:59:59');
        $this->assertSame(100.0, $debt()[4]);
        Carbon::setTestNow('2026-12-01 17:00:00');
        $this->assertSame(100.0, $debt()[5]);
    }

    public function test_dashboards_count_a_task_and_a_project_from_the_day_after(): void
    {
        $pm = $this->createTenantUser($this->tenant, ['role' => 'project_manager'], ['project_manager'], ['project.view', 'task.view', 'dashboard.view']);
        $project = $this->project($pm, ['end_date' => self::DUE, 'status' => 'active']);
        $task = fn (?string $end) => Task::factory()->create(['tenant_id' => (string) $this->tenant->id, 'project_id' => (string) $project->id, 'status' => 'in_progress', 'end_date' => $end]);
        $task(self::DUE);
        $task(null); // no deadline: never overdue
        $widgets = app(RoleBasedWidgetDataCalculator::class);
        $counts = function () use ($pm, $project, $widgets): array {
            $this->actingAs($pm);
            $stats = app(\App\Http\Controllers\Api\ProjectManagerController::class)->getStats()->getData(true)['data'];

            return [
                $widgets->taskProgress($pm, (string) $project->id)['overdue_tasks'],
                $widgets->projectOverview($pm, (string) $project->id)['overdue_tasks'],
                $stats['overdueProjects'], $stats['overdueTasks'],
                Task::query()->overdue()->count(),
            ];
        };
        foreach (self::ON_THE_DAY as $now) {
            Carbon::setTestNow($now);
            $this->assertSame([0, 0, 0, 0, 0], $counts(), $now);
        }
        Carbon::setTestNow(self::THE_DAY_AFTER);
        $this->assertSame([1, 1, 1, 1, 1], $counts());
    }

    public function test_a_step_with_a_typed_hour_is_overdue_from_the_day_after(): void
    {
        $user = $this->createTenantUser($this->tenant, [], ['admin'], ['work.view', 'project.view']);
        $instance = WorkInstance::factory()->create(['tenant_id' => (string) $this->tenant->id]);
        WorkInstanceStep::factory()->create(['tenant_id' => (string) $this->tenant->id, 'work_instance_id' => (string) $instance->id, 'status' => 'pending', 'deadline_at' => self::DUE . ' 08:00:00']);
        $headers = fn (): array => ['X-Tenant-ID' => (string) $this->tenant->id, 'Authorization' => 'Bearer ' . $user->createToken('s38')->plainTextToken];
        $count = fn () => $this->withHeaders($headers())->getJson(route('api.zena.work-instances.metrics', [], false))->assertOk()->json('data.metrics.overdue_steps');
        Carbon::setTestNow(self::ON_THE_DAY[2]);
        $this->assertSame(0, $count());
        Carbon::setTestNow(self::THE_DAY_AFTER);
        $this->assertSame(1, $count());
    }

    /** A new list must not compare a deadline with the clock. It finds the usual ways to write it. */
    public function test_no_code_compares_a_deadline_with_the_clock(): void
    {
        $deadline = '(?:due_?date|end_?date|deadline(?:_at)?|target_date|inspection_date|required_date)';
        $clock = '\\\\?(?:Carbon\\\\)*(?:Carbon(?:Immutable)?::)?(?:now|today)\(\)';
        $patterns = [
            "/'(?:\\w+\\.)?{$deadline}',\\s*(?:'[<>]=?',\\s*|\\[){$clock}/i",
            "/{$deadline}\\)?\\??->(?:isPast|isFuture|isToday)\\(/i",
            "/{$deadline}\\)?\\s*(?:[<>]=?\\s*|->(?:lt|lte|gt|gte|isBefore|isAfter|lessThan|greaterThan)\\(){$clock}/i",
            "/(?:{$clock}|\\\$now)->(?:lt|lte|gt|gte|isBefore|isAfter|lessThan|greaterThan|diffInDays|diffInHours)\\([^)]*{$deadline}/i",
            '/new Date\([\w.]+\)\s*<\s*new Date\(\)/',
        ];
        $found = [];
        foreach (['app', 'src', 'resources/views', 'resources/js', 'routes'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                /** @var SplFileInfo $file */
                $path = ltrim(substr($file->getPathname(), strlen(base_path())), '/');
                // The end of a contract's term, not a deadline that somebody has to meet.
                if (!in_array($file->getExtension(), ['php', 'js'], true) || $path === 'src/Compensation/Resources/ContractResource.php') {
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    foreach ($patterns as $pattern) {
                        if (preg_match($pattern, str_replace('SiteTime::today()', '', $line)) === 1) {
                            $found[] = $path . ':' . ($number + 1);
                        }
                    }
                }
            }
        }
        $this->assertSame([], array_values(array_unique($found)));
    }

    /** @param array<string, mixed> $with */
    private function project(?User $pm = null, array $with = []): Project
    {
        return Project::factory()->create($with + ['tenant_id' => (string) $this->tenant->id] + ($pm !== null ? ['pm_id' => (string) $pm->id] : []));
    }

    /** @return array<string, mixed> what the customer portal's controller hands to its page */
    private function portalData(Project $project, Contract $contract): array
    {
        return [
            'tenant' => $this->tenant, 'projects' => Project::query()->whereKey($project->id)->get(), 'designItems' => collect(), 'documents' => collect(),
            'contracts' => Contract::query()->whereKey($contract->id)->get(), 'outstandingBalance' => 0.0,
            'outstandingBalanceMetric' => new MetricResult(
                value: 0.0,
                availability: Availability::AVAILABLE,
                reliability: Reliability::LIMITED,
                freshness: Freshness::UNKNOWN,
                asOf: Carbon::now(),
                label: 'Còn lại',
                explanation: null,
            ),
            'paymentSchedule' => ContractPayment::query()->where('contract_id', $contract->id)->orderBy('due_date')->get(), 'quotes' => collect(),
        ];
    }
}
