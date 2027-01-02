<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\ChangeRequest;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.31 (Owner "Đồng ý sửa", 2026-12-25): a change request can be created in every project, whatever its name.
 * The number is the project's own code and a running number; numbers given before stay as they are.
 */
#[Group('uat-recovery-18')]
class UatRecovery18lS31ChangeRequestNumberTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $company;

    private User $pm;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->company = Tenant::factory()->create();
        $this->pm = $this->persona($this->company, ['Project Manager']);
    }

    private function project(string $name, string $code, ?User $pm = null): Project
    {
        $pm ??= $this->pm;
        $company = Tenant::query()->findOrFail($pm->tenant_id);

        return $this->makeProject($company, $name, ['pm_id' => (string) $pm->id, 'code' => $code]);
    }

    private function create(Project $project, string $path = '/api/zena/change-requests', ?User $by = null): TestResponse
    {
        return $this->callAs($by ?? $this->pm, 'POST', $path, [
            'project_id' => (string) $project->id, 'title' => 'Đổi cửa', 'description' => 'd', 'change_type' => 'cost',
            'impact_analysis' => 'i', 'priority' => 'low', 'justification' => 'j',
        ]);
    }

    private function existing(Project $project, string $number, string $createdAt): void
    {
        $row = ChangeRequest::query()->create([
            'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'change_number' => $number,
            'title' => 't', 'description' => 'd', 'change_type' => 'cost', 'impact_analysis' => 'i', 'priority' => 'low',
            'justification' => 'j', 'status' => 'draft', 'requested_at' => now(), 'requested_by' => (string) $this->pm->id,
        ]);
        DB::table('change_requests')->where('id', $row->id)->update(['created_at' => $createdAt]);
    }

    /** @return list<string> */
    private function numbers(Project $project): array
    {
        return DB::table('change_requests')->where('project_id', $project->id)->orderBy('change_number')->pluck('change_number')->all();
    }

    public function test_every_vietnamese_project_name_works(): void
    {
        foreach (['Dự án A', 'Nhà B', 'Đà Nẵng', 'Tòa nhà C', 'Ấp Bắc', 'X', '桥'] as $i => $name) {
            $project = $this->project($name, "VN-$i");
            $this->assertSame("VN-$i-CR-0001", $this->create($project)->assertStatus(201)->json('data.change_number'), $name);
            $this->assertSame(["VN-$i-CR-0001"], $this->numbers($project), $name);
        }
    }

    public function test_projects_whose_names_start_alike_each_count_from_one(): void
    {
        $otherPm = $this->persona(Tenant::factory()->create(), ['Project Manager']);
        $a = $this->project('Villa A', 'VA');
        $b = $this->project('Villa B', 'VB');
        $c = $this->project('Villa A', 'VC', $otherPm);
        foreach ([[$a, 'VA', $this->pm], [$b, 'VB', $this->pm], [$c, 'VC', $otherPm]] as [$project, $code, $by]) {
            $this->create($project, by: $by)->assertStatus(201);
            $this->create($project, by: $by)->assertStatus(201);
            $this->assertSame(["$code-CR-0001", "$code-CR-0002"], $this->numbers($project));
        }
    }

    public function test_the_number_follows_the_highest_one_and_old_numbers_stay(): void
    {
        $project = $this->project('Villa cũ', 'OLD');
        $this->existing($project, 'VIL-CR-0007', '2026-01-01 00:00:00');
        DB::table('change_requests')->where('change_number', 'VIL-CR-0007')->update(['deleted_at' => now()]); // defensive: the app removes the row instead, but the unique index would still hold this one
        $this->existing($project, 'VIL-CR-0003', '2026-02-01 00:00:00');
        $this->existing($project, 'CR-005', '2026-03-01 00:00:00');
        $this->existing($project, 'HAND-9999', '2026-04-01 00:00:00');
        $this->assertSame('OLD-CR-0008', $this->create($project)->assertStatus(201)->json('data.change_number'));
        $this->assertSame(['CR-005', 'HAND-9999', 'OLD-CR-0008', 'VIL-CR-0003', 'VIL-CR-0007'], $this->numbers($project));
        $v1 = $this->project('Villa v1', 'OLDV1');
        $this->existing($v1, 'CR-011', '2026-01-01 00:00:00');
        $this->assertSame('OLDV1-CR-0012', $this->create($v1)->assertStatus(201)->json('data.change_number'));
    }

    public function test_a_number_already_taken_elsewhere_is_skipped(): void
    {
        $else = $this->project('Khác', 'ELSE');
        $this->existing($else, 'NEW-CR-0001', '2026-01-01 00:00:00');
        $this->existing($else, 'ELSE-CR-0001', '2026-01-01 00:00:00');
        DB::table('change_requests')->where('change_number', 'ELSE-CR-0001')->update(['code' => 'NEW-CR-0002']); // `code` is unique as well
        $this->assertSame('NEW-CR-0003', $this->create($this->project('Mới', 'NEW'))->assertStatus(201)->json('data.change_number'));
    }

    public function test_the_v1_address_gives_the_same_series(): void
    {
        $a = $this->project('Dự án V', 'V1A');
        $b = $this->project('Dự án W', 'V1B');
        // The v1 address asks for the older account field and change_request.create (as in 09g).
        $creator = $this->persona($this->company, ['Project Member'], 'admin');
        foreach ([[$a, 'V1A'], [$b, 'V1B']] as [$project, $code]) {
            $this->addParticipant($project, $creator);
            $this->create($project, '/api/v1/change-requests', $creator)->assertStatus(201);
            $this->create($project)->assertStatus(201);
            $this->assertSame(["$code-CR-0001", "$code-CR-0002"], $this->numbers($project));
        }
        $this->assertSame('V1A-CR-0001', DB::table('change_requests')->where('project_id', $a->id)->whereNotNull('code')->value('code'));
    }

    public function test_the_longest_project_code_fits(): void
    {
        $code = str_repeat('Đ', 255);
        $this->assertSame(str_repeat('Đ', 200) . '-CR-0001', $this->create($this->project('Dài', $code))->assertStatus(201)->json('data.change_number'));
    }
}
