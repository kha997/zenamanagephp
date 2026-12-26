<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Ncr;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\SiteDiary;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SiteTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.34: the pages show the moments the system recorded in the time of the sites (UTC+7), not in the UTC of
 * the database. What somebody typed is shown as typed.
 */
#[Group('uat-recovery-18')]
class UatRecovery18oS34SiteTimeTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    /** Columns filled by the system, never typed. */
    private const RECORDED = 'created_at|updated_at|createdAt|approved_at|rejected_at|returned_at|responded_at|resolved_at|blocked_at|decision_at|decided_at|sent_at|published_at|requested_at|last_used_at|last_delivered_at|last_activity_at|expires_at|generated_at|joined_at|event->occurred_at';

    private Tenant $a;

    private User $pm;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->project = $this->makeProject($this->a, 'Nhà phố Zt', ['pm_id' => (string) $this->pm->id, 'code' => 'ZT-1']);
    }

    private function web(?User $user = null): self
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user ?? $this->pm)->withSession(['_token' => 'zt-token'])->withHeaders(['X-Tenant-ID' => (string) $this->a->id, 'X-CSRF-TOKEN' => 'zt-token']);
    }

    public function test_a_recorded_moment_is_formatted_in_site_time_and_not_changed(): void
    {
        $moment = Carbon::parse('2026-05-31 18:30:00', 'UTC');
        $this->assertSame('01/06/2026 01:30', SiteTime::format($moment));
        $this->assertSame('01/06/2026', SiteTime::format($moment, 'd/m/Y'));
        $this->assertSame('2026-05-31 18:30:00 UTC', $moment->format('Y-m-d H:i:s e'), 'the model keeps its own value');
        $this->assertSame('01/06/2026 01:30', SiteTime::format('2026-05-31 18:30:00'));
        $this->assertSame('01/06/2026 01:30', SiteTime::format('2026-05-31T18:30:00+00:00'));
        $this->assertSame('01/06/2026 01:30', SiteTime::format(Carbon::parse('2026-06-01 01:30', SiteTime::ZONE)));
        $this->assertNull(SiteTime::format(null));
        $this->assertNull(SiteTime::format(''));
    }

    public function test_the_pages_show_site_time(): void
    {
        $diary = SiteDiary::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'diary_number' => 'ZT-1', 'diary_date' => '2026-05-31',
            'work_performed' => 'Zt', 'status' => 'approved', 'created_by' => (string) $this->pm->id, 'approved_at' => '2026-05-31 18:30:00',
        ]);
        $this->web()->get("/operator/site-diaries/{$diary->id}")->assertOk()->assertSee('01/06/2026 01:30')->assertDontSee('31/05/2026 18:30')
            ->assertSee('Nhật ký ngày 31/05/2026'); // typed: stays as typed

        $plan = QcPlan::query()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'title' => 'Zt', 'status' => 'active', 'created_by' => (string) $this->pm->id]);
        $inspection = QcInspection::query()->create(['tenant_id' => (string) $this->a->id, 'qc_plan_id' => (string) $plan->id, 'title' => 'Zt', 'inspection_date' => '2026-05-31', 'inspector_id' => (string) $this->pm->id, 'status' => 'scheduled']);
        $ncr = Ncr::query()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'inspection_id' => (string) $inspection->id, 'ncr_number' => 'NCR-ZT', 'title' => 'Zt', 'description' => 'Zt', 'status' => 'open', 'severity' => 'low', 'created_by' => (string) $this->pm->id]);
        DB::table('qc_inspections')->where('id', $inspection->id)->update(['created_at' => '2026-05-31 18:31:00']);
        DB::table('ncrs')->where('id', $ncr->id)->update(['created_at' => '2026-05-31 18:32:00']);
        $this->web()->get("/operator/inspections/{$inspection->id}")->assertOk()->assertSee('01/06/2026 01:31')->assertSee('31/05/2026');
        $this->web()->get("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}")->assertOk()->assertSee('01/06/2026 01:32');
        $owner = $this->persona($this->a, ['super_admin']);
        $csv = $this->web($owner)->post('/operator/reports/export', ['dataset' => 'ncrs'])->assertOk()->streamedContent();
        $this->assertStringContainsString('"2026-06-01 01:32"', $csv);
        $this->web()->get('/app/profile')->assertOk()->assertSee((string) SiteTime::format($this->pm->created_at, 'd/m/Y'));
    }

    public function test_no_page_prints_a_recorded_moment_without_site_time(): void
    {
        $raw = [];
        foreach ([...File::allFiles(resource_path('views')), ...File::allFiles(app_path('Mail')), ...File::allFiles(app_path('Notifications'))] as $file) {
            foreach (explode("\n", $file->getContents()) as $number => $line) {
                if (preg_match('/(' . self::RECORDED . ")('\])?\)?\??->(format|toDateTimeString|toDateString|timezone|isoFormat|translatedFormat)\(/", $line) === 1) {
                    $raw[] = $file->getRelativePathname() . ':' . ($number + 1);
                }
            }
        }
        $this->assertSame([], $raw, 'print these with App\Support\SiteTime::format()');
    }
}
