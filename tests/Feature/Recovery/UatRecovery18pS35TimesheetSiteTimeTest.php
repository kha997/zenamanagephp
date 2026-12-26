<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TimeTracking\TimeEntry;
use App\Models\User;
use App\Services\TimeTracking\TimeEntryService;
use App\Services\TimeTracking\TimeRuleViolation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * OWN-2026-024 S0.35 — a timesheet keeps one time: the clock at the site, for the timer as for a typed entry.
 */
class UatRecovery18pS35TimesheetSiteTimeTest extends TestCase
{
    use RefreshDatabase;
    use TenantUserFactoryTrait;

    private Tenant $tenant;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        $this->worker = $this->createTenantUser($this->tenant, ['name' => 'Kỹ sư A'], ['time_worker'], ['task.view']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_timer_is_kept_and_shown_in_the_time_at_the_site(): void
    {
        Carbon::setTestNow('2026-11-05 01:05:00'); // 08:05 at the site
        $entry = $this->service()->start($this->worker, null, TimeEntry::CATEGORY_MEETING);
        $this->page('/app/time')->assertSee('từ 08:05')->assertDontSee('01:05');
        $this->page('/app/my-work')->assertSee('từ 08:05');

        Carbon::setTestNow('2026-11-05 02:35:00');
        $this->service()->stop($this->worker);
        $this->assertSame(90, $entry->refresh()->minutes);
        $this->page('/app/time')->assertSee('08:05–09:35')->assertSee('value="08:05"', false);
    }

    public function test_timer_and_typed_entries_are_compared_in_one_time(): void
    {
        Carbon::setTestNow('2026-11-05 01:00:00'); // 08:00–09:00 at the site
        $this->service()->start($this->worker, null, TimeEntry::CATEGORY_MEETING);
        Carbon::setTestNow('2026-11-05 02:00:00');
        $this->service()->stop($this->worker);

        $this->assertSame(60, $this->typed('2026-11-05', '01:00', '02:00')->minutes, 'the UTC hours of the timer are free');
        $this->assertRule(fn () => $this->typed('2026-11-05', '08:30', '09:30'), 'chồng');

        // A running timer (09:30 to now, 10:30) is compared in the same time.
        Carbon::setTestNow('2026-11-05 02:30:00');
        $this->service()->start($this->worker, null, TimeEntry::CATEGORY_ADMIN);
        Carbon::setTestNow('2026-11-05 03:30:00');
        $this->assertRule(fn () => $this->typed('2026-11-05', '10:00', '11:00'), 'chồng');

        // And a typed entry from 11:00 clips it.
        $this->typed('2026-11-05', '11:00', '12:00');
        Carbon::setTestNow('2026-11-05 05:00:00');
        $this->assertSame(90, $this->service()->stop($this->worker)?->minutes);
    }

    public function test_before_seven_in_the_morning_the_day_is_today_at_the_site(): void
    {
        Carbon::setTestNow('2026-10-31 23:30:00'); // Sunday 1 November, 06:30 at the site
        $entry = $this->service()->start($this->worker, null, TimeEntry::CATEGORY_MEETING);
        $this->assertSame('2026-11-01', $entry->work_date->toDateString());
        $this->page('/app/time')->assertSee('name="work_date" required class="operator-input mt-1" value="2026-11-01"', false);

        // It passes midnight UTC and counts whole; work after 23:59 at the site does not.
        Carbon::setTestNow('2026-11-01 01:30:00');
        $this->assertSame(120, $this->service()->stop($this->worker)?->minutes);
        $this->assertSame(30, $this->typed('2026-11-01', '05:00', '05:30')->minutes);
        $this->assertRule(fn () => $this->typed('2026-11-02', '05:00', '05:30'), 'tương lai');

        Carbon::setTestNow('2026-11-01 15:00:00'); // 22:00
        $late = $this->service()->start($this->worker, null, TimeEntry::CATEGORY_MEETING);
        Carbon::setTestNow('2026-11-01 18:00:00'); // 01:00 the next day
        $this->assertNull($this->service()->running($this->worker));
        $this->assertSame([119, true, '2026-11-01 23:59'], [$late->refresh()->minutes, $late->auto_stopped, $late->ended_at?->format('Y-m-d H:i')]);

        // Monday 2 November, 06:30: the week of the timesheet and of the review begins with that day.
        Carbon::setTestNow('2026-11-01 23:30:00');
        $this->page('/app/time')->assertSee('02/11');
        $this->assertSame('2026-11-02', \App\Http\Controllers\Web\TimeTracking\TimesheetPageController::weekStart('')->toDateString());
    }

    public function test_a_timer_running_since_before_the_change_does_not_gain_seven_hours(): void
    {
        // Monday 2 November, 06:30 at the site, stored as the earlier version did: UTC, so on Sunday, the week before.
        $entry = $this->runningSinceBefore('2026-11-01 23:30:00');
        Carbon::setTestNow('2026-11-02 00:30:00');
        $this->page('/app/time')->assertSee('từ 06:30')->assertSee('06:30–…')->assertDontSee('23:30');
        $this->assertSame(60, $this->service()->stop($this->worker)?->minutes);
        $entry->refresh();
        $this->assertSame(['2026-11-02', '2026-11-02 06:30', '2026-11-02 07:30', false], [
            $entry->work_date->toDateString(), $entry->started_at?->format('Y-m-d H:i'), $entry->ended_at?->format('Y-m-d H:i'), $entry->auto_stopped,
        ]);
        $this->assertSame(1, AuditLog::query()->where('action', 'time.entry.site_time')->count());
    }

    public function test_a_typed_entry_is_compared_with_such_a_timer_in_the_time_at_the_site(): void
    {
        // The row was written a minute after the start was read.
        $entry = $this->runningSinceBefore('2026-11-01 23:30:00', '2026-11-01 23:31:02');
        Carbon::setTestNow('2026-11-02 01:30:00'); // 08:30
        $this->assertRule(fn () => $this->typed('2026-11-02', '07:00', '08:00'), 'chồng');
        $this->assertSame(60, $this->typed('2026-11-02', '05:00', '06:00')->minutes);
        $this->assertSame(120, $this->service()->stop($this->worker)?->minutes);
        $this->assertSame('2026-11-02 06:30', $entry->refresh()->started_at?->format('Y-m-d H:i'));
    }

    public function test_the_report_opens_on_the_month_at_the_site(): void
    {
        $manager = $this->createTenantUser($this->tenant, [], ['time_owner'], ['task.view', 'payroll.manage']);
        Carbon::setTestNow('2026-10-31 23:30:00'); // 1 November, 06:30
        $this->actingAs($manager)->get('/app/time/report', ['X-Tenant-ID' => (string) $this->tenant->id])->assertOk()
            ->assertSee('value="2026-11-01"', false)->assertSee('value="2026-11-30"', false);
    }

    /** A running timer as the version before S0.35 stored it: start and day in UTC. */
    private function runningSinceBefore(string $utc, ?string $written = null): TimeEntry
    {
        Carbon::setTestNow($utc);
        $entry = $this->service()->start($this->worker, null, TimeEntry::CATEGORY_MEETING);
        DB::table('time_entries')->where('id', $entry->id)->update(['started_at' => $utc, 'work_date' => substr($utc, 0, 10), 'created_at' => $written ?? $utc]);

        return $entry;
    }

    private function service(): TimeEntryService
    {
        return app(TimeEntryService::class);
    }

    private function typed(string $date, string $from, string $to): TimeEntry
    {
        return $this->service()->addManual($this->worker, ['category' => TimeEntry::CATEGORY_ADMIN, 'work_date' => $date, 'start_time' => $from, 'end_time' => $to, 'note' => 'Quên bấm giờ']);
    }

    private function page(string $path): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->worker)->get($path, ['X-Tenant-ID' => (string) $this->tenant->id])->assertOk();
    }

    private function assertRule(callable $action, string $message): void
    {
        try {
            $action();
        } catch (TimeRuleViolation $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail('Expected a TimeRuleViolation.');
    }
}
