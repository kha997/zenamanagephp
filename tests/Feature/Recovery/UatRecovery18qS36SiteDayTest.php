<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Account;
use App\Models\EventRecord;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Quote;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\Treasury\TreasuryFinancialParty;
use App\Models\Treasury\TreasuryLedgerEntry;
use App\Models\Treasury\TreasuryWallet;
use App\Models\User;
use App\Services\BusinessKpiService;
use App\Services\ProjectMilestoneService;
use App\Services\Treasury\TreasuryPeriodLockService;
use App\Services\Treasury\TreasuryPostingService;
use App\Services\Treasury\TreasuryReconciliationService;
use App\Services\Treasury\TreasuryRuleViolation;
use App\Support\SiteTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Feature\Treasury\TreasuryAccessTestHelpers;
use Tests\TestCase;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * OWN-2026-024 S0.36 — "today" is the day at the site. Before 7 a.m. the UTC day is still the day before.
 */
class UatRecovery18qS36SiteDayTest extends TestCase
{
    use RefreshDatabase;
    use TenantUserFactoryTrait;
    use TreasuryAccessTestHelpers;

    private const EARLY = '2026-10-31 23:30:00'; // Sunday 1 November, 06:30 at the site

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::EARLY);
        $this->tenant = Tenant::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_day_changes_at_midnight_at_the_site(): void
    {
        $this->assertSame('2026-11-01 00:00:00', SiteTime::today()->toDateTimeString());
        Carbon::setTestNow('2026-10-31 16:59:59');
        $this->assertSame('2026-10-31', SiteTime::today()->toDateString());
        Carbon::setTestNow('2026-10-31 17:00:00');
        $this->assertSame('2026-11-01', SiteTime::today()->toDateString());

        [$from, $to] = SiteTime::dayBounds(SiteTime::today());
        $this->assertSame(['2026-10-31 17:00:00', '2026-11-01 16:59:59'], [$from->toDateTimeString(), $to->toDateTimeString()]);
        $this->assertSame('UTC', $from->getTimezone()->getName());
    }

    public function test_treasury_accepts_today_and_refuses_tomorrow(): void
    {
        $this->seedTreasuryPermissions();
        $project = $this->projectFor($this->tenant);
        $owner = $this->userWithRole($this->tenant, 'Admin');
        $bank = TreasuryWallet::factory()->create(['project_id' => $project->id, 'name' => 'Bank']);
        $investor = TreasuryFinancialParty::factory()->create(['tenant_id' => $this->tenant->id, 'party_type' => 'investor']);
        app(TreasuryPostingService::class)->declareFunding($project, $owner, [
            'document_type' => 'funding', 'source_party_id' => (string) $investor->id, 'destination_wallet_id' => (string) $bank->id,
            'amount' => '500', 'transaction_date' => '2026-10-30', 'reference' => 'F-1',
        ]);
        $entry = TreasuryLedgerEntry::query()->where('wallet_id', $bank->id)->sole();
        $reconcile = static fn (string $day) => app(TreasuryReconciliationService::class)->reconcile($project, $owner, $bank, [
            'reconciliation_type' => 'bank_statement', 'external_reference' => 'SK-01', 'reconciled_at' => $day, 'ledger_entry_ids' => [(string) $entry->id],
        ]);

        $this->assertRefused(fn () => $reconcile('2026-11-02'));
        $this->assertSame('2026-11-01', substr((string) $reconcile('2026-11-01')->reconciled_at, 0, 10));

        $page = $this->actingAs($owner)->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])->get(route('operator.treasury.projects.show', (string) $project->id));
        $page->assertOk()->assertSee('max="2026-11-01"', false)->assertDontSee('2026-10-31');

        $locks = app(TreasuryPeriodLockService::class);
        $this->assertRefused(fn () => $locks->lock($project, $owner, '2026-11-02', 'Chốt'));
        $locks->lock($project, $owner, '2026-11-01', 'Chốt');
        $this->assertRefused(fn () => $locks->requireOpen($project, SiteTime::today()));
    }

    public function test_a_milestone_is_late_and_done_on_the_day_at_the_site(): void
    {
        $pm = $this->createTenantUser($this->tenant, [], ['s36_pm'], ['project.view', 'project.update']);
        $project = Project::factory()->create(['tenant_id' => (string) $this->tenant->id, 'status' => 'active', 'pm_id' => (string) $pm->id]);
        $new = fn (string $name, string $target): ProjectMilestone => ProjectMilestone::query()->create([
            'project_id' => (string) $project->id, 'name' => $name, 'target_date' => $target, 'status' => ProjectMilestone::STATUS_PENDING,
        ]);
        $yesterday = $new('Hôm qua', '2026-10-31');
        $today = $new('Hôm nay', '2026-11-01');
        $this->assertTrue($yesterday->isOverdue());
        $this->assertFalse($today->isOverdue());
        $this->assertSame(['Hôm qua'], ProjectMilestone::query()->overdue()->pluck('name')->all());

        $service = app(ProjectMilestoneService::class);

        try {
            $service->complete($project, $pm, (string) $today->id, '2026-11-02');
            $this->fail('tomorrow was accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('completed_date', $e->errors());
        }
        $service->complete($project, $pm, (string) $today->id, '2026-11-01');
        $service->complete($project, $pm, (string) $yesterday->id, null);
        $this->assertSame('2026-11-01', $today->refresh()->completed_date->toDateString());
        $this->assertSame('2026-11-01', $yesterday->refresh()->completed_date->toDateString());
    }

    public function test_evidence_of_a_price_may_be_dated_today(): void
    {
        $user = $this->createTenantUser($this->tenant, [], ['admin'], ['crm.view', 'crm.manage']);
        $quote = $this->quote($user);
        $save = fn (?string $day) => $this->actingAs($user)->post(route('operator.crm.quotes.lines.save', $quote->id), ['lines' => [array_filter([
            'name' => 'Bê tông móng', 'unit' => 'm3', 'quantity' => 20, 'unit_price' => 1750000, 'code' => 'BT-MONG',
            'benchmark_type' => 'vendor_quote', 'evidence_date' => $day,
        ])]]);

        $this->actingAs($user)->get(route('operator.crm.quotes.show', $quote->id))->assertOk();
        $save('2026-11-02')->assertSessionHasErrors('lines.0.evidence_date');
        $save('2026-11-01')->assertSessionHasNoErrors();
        $save(null)->assertSessionHasNoErrors();
        $days = \Illuminate\Support\Facades\DB::table('price_reference_entries')->pluck('evidenced_at')->map(static fn ($day) => substr((string) $day, 0, 10))->all();
        $this->assertSame(['2026-11-01', '2026-11-01'], $days);
        $this->actingAs($user)->get(route('operator.crm.quotes.show', $quote->id))->assertOk()->assertSee('max="2026-11-01"', false)->assertDontSee('toISOString', false);
    }

    public function test_done_today_counts_the_day_at_the_site(): void
    {
        $user = $this->createTenantUser($this->tenant, [], ['admin'], ['project.view', 'task.view']);
        $project = Project::factory()->create(['tenant_id' => (string) $this->tenant->id, 'pm_id' => (string) $user->id]);
        foreach (['2026-10-31 16:59:00', '2026-10-31 17:01:00', '2026-10-31 23:00:00'] as $moment) { // 23:59, then 00:01 and 06:00 today
            Carbon::setTestNow($moment);
            Task::factory()->create(['tenant_id' => (string) $this->tenant->id, 'project_id' => (string) $project->id, 'status' => 'done']);
        }

        foreach ([self::EARLY => 2, '2026-11-01 09:00:00' => 2, '2026-11-01 17:30:00' => 0] as $now => $count) {
            Carbon::setTestNow($now);
            $stats = $this->actingAs($user)->get('/app/dashboard')->assertOk()->viewData('dashboardStats');
            $this->assertSame($count, $stats['completedToday'], $now);
        }
    }

    public function test_reports_open_on_the_month_at_the_site(): void
    {
        $user = $this->createTenantUser($this->tenant, [], ['admin'], ['report.view']);
        $page = $this->actingAs($user)->get(route('operator.reports.cashflow'))->assertOk();
        $this->assertSame('2026-11', $page->viewData('currentMonth'));
    }

    public function test_recorded_moments_are_filtered_and_grouped_by_the_day_at_the_site(): void
    {
        $user = $this->createTenantUser($this->tenant, [], ['admin'], ['event-record.view', 'crm.view']);
        foreach (['2026-10-31 16:59:59' => 'toi.qua', '2026-10-31 17:00:00' => 'nua.dem', self::EARLY => 'sang.nay', '2026-11-01 17:00:00' => 'ngay.mai'] as $moment => $key) {
            EventRecord::query()->create(['tenant_id' => (string) $this->tenant->id, 'aggregate_type' => 'task', 'aggregate_id' => $key, 'event_key' => $key, 'payload' => [], 'occurred_at' => $moment]);
        }
        $keys = fn (array $filter): array => $this->actingAs($user)->get(route('operator.activity-feed.index', $filter))->assertOk()
            ->viewData('events')->pluck('event_key')->sort()->values()->all();
        $this->assertSame(['nua.dem', 'sang.nay'], $keys(['date_from' => '2026-11-01', 'date_to' => '2026-11-01']));
        $this->assertSame(['toi.qua'], $keys(['date_to' => '2026-10-31']));
        $this->assertCount(4, $keys(['date_from' => 'abc', 'date_to' => '']));

        $this->quote($user);
        Opportunity::query()->update(['pipeline_stage' => Opportunity::STAGE_WON, 'estimated_fee' => 100]);
        $this->assertSame(['2026-11' => 100.0], app(BusinessKpiService::class)->monthlyRevenue((string) $this->tenant->id));
    }

    /**
     * A new page must not go back to the UTC day. Only the files below may, each for its reason. It finds the usual ways to
     * write "today"; it cannot see a recorded moment that is filtered or grouped by its UTC day.
     */
    public function test_no_other_code_takes_the_day_from_the_utc_clock(): void
    {
        $allowed = [
            // Days of recorded moments kept and compared in UTC, or technical records.
            'app/Http/Controllers/Api/DashboardController.php', // a fixed answer in the test environment
            'app/Repositories/NotificationRepository.php', 'app/Http/Controllers/Web/AnalyticsController.php',
            'app/Services/AuditService.php', 'app/Services/PerformanceMetricsService.php', 'app/Services/LegacyRouteMonitoringService.php',
            'app/Http/Middleware/LegacyRouteMiddleware.php', 'app/Http/Middleware/LegacyRedirectMiddleware.php', 'app/Http/Middleware/LegacyGoneMiddleware.php',
            'app/Services/RateLimitService.php',
            // Not reachable from any page or API (mock answers, unused helpers).
            'app/Http/Controllers/Api/App/CalendarController.php', 'app/Models/CalendarEvent.php', 'app/Services/ProjectSearchService.php', 'app/Services/DashboardDataAggregationService.php',
            'app/Services/ThirdPartyIntegrationService.php',
        ];
        $clock = '(?:now\(\)|\btoday\(\)|Carbon(?:Immutable)?::(?:now|today)\(\))';
        $pattern = '/\bdate\(\'(?:Y|Ym|Ymd|Y-m|Y-m-d)\'\)|\'(?:due|start|end|target|completed)_date\'\s*=>\s*' . $clock . '|(?:after|before)(?:_or_equal)?:today|\btoday\(\)|' . $clock
            . '(?:->(?:add|sub)(?:Day|Week|Month)s?(?:NoOverflow)?\([^;]*?\))*->(?:toDateString\(\)|startOfDay\(\)|(?:start|end)Of(?:Week|Month|Year)\(|format\(\'(?:Y-m-d|Y-m|Ymd|Y)\'\))/';
        $found = [];
        foreach (['app', 'src', 'resources/views', 'routes'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                /** @var SplFileInfo $file */
                $path = ltrim(substr($file->getPathname(), strlen(base_path())), '/');
                if ($file->getExtension() !== 'php' || in_array($path, $allowed, true) || str_starts_with($path, 'app/Console/Commands/') || str_starts_with($path, 'resources/views/emails/')) {
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (preg_match($pattern, str_replace('SiteTime::today()', '', $line)) === 1 && !str_contains($line, 'function today(')) {
                        $found[] = $path . ':' . ($number + 1);
                    }
                }
            }
        }
        $this->assertSame([], $found);
    }

    private function quote(User $user): Quote
    {
        $account = Account::query()->create(['tenant_id' => (string) $this->tenant->id, 'display_name' => 'Khách A']);
        $opportunity = Opportunity::query()->create([
            'tenant_id' => (string) $this->tenant->id, 'account_id' => (string) $account->id, 'opportunity_name' => 'Nhà phố',
            'pipeline_stage' => Opportunity::STAGE_NEW_LEAD, 'sales_owner_id' => (string) $user->id, 'created_by' => (string) $user->id,
        ]);

        return Quote::query()->create([
            'tenant_id' => (string) $this->tenant->id, 'opportunity_id' => (string) $opportunity->id, 'quote_number' => Quote::nextNumber((string) $this->tenant->id),
            'revision_no' => Quote::nextRevision((string) $opportunity->id), 'status' => Quote::STATUS_DRAFT, 'created_by' => (string) $user->id,
        ]);
    }

    private function assertRefused(callable $call): void
    {
        try {
            $call();
        } catch (TreasuryRuleViolation) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('the rule did not refuse it');
    }
}
