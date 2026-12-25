<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Rfi;
use App\Models\Submittal;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Permission;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.32 (Owner "Đồng ý sửa", 2026-12-25): an RFI and a submittal can be created in every project, whatever its
 * name, with a number made as for a change request (S0.31). Numbers given before stay as they are.
 */
#[Group('uat-recovery-18')]
class UatRecovery18mS32RfiSubmittalNumberTest extends TestCase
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
        // Of the production role set only super_admin may create these; a test role carries the two permissions.
        $creator = Role::query()->create(['name' => 'zm-creator', 'scope' => 'system', 'is_active' => true]);
        foreach (['rfi', 'submittal'] as $module) {
            $code = "$module.create";
            $permission = Permission::query()->where('name', $code)->orWhere('code', $code)->first()
                ?? Permission::query()->create(['name' => $code, 'code' => $code, 'module' => $module, 'action' => 'create']);
            $creator->permissions()->attach($permission->id);
        }
        $this->pm = $this->persona($this->company, ['Project Manager', 'zm-creator']);
    }

    /** @return array<string, array{string, string, string}> table, number column, mark in the number */
    public static function kinds(): array
    {
        return ['rfi' => ['rfis', 'rfi_number', 'RFI'], 'submittal' => ['submittals', 'submittal_number', 'SUB']];
    }

    private function project(string $name, string $code, ?User $pm = null): Project
    {
        $pm ??= $this->pm;

        return $this->makeProject(Tenant::query()->findOrFail($pm->tenant_id), $name, ['pm_id' => (string) $pm->id, 'code' => $code]);
    }

    private function create(string $table, Project $project, ?User $by = null): TestResponse
    {
        return $this->callAs($by ?? $this->pm, 'POST', $table === 'rfis' ? '/api/zena/rfis' : '/api/zena/submittals', [
            'project_id' => (string) $project->id, 'title' => 'Cửa đi', 'description' => 'd', 'priority' => 'low', 'submittal_type' => 'other',
        ]);
    }

    private function existing(string $table, Project $project, string $number, string $createdAt): void
    {
        $common = ['tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id];
        $row = $table === 'rfis'
            ? Rfi::factory()->create($common + ['rfi_number' => $number])
            : Submittal::factory()->create($common + ['submittal_number' => $number]);
        DB::table($table)->where('id', $row->id)->update(['created_at' => $createdAt]);
    }

    /** @return list<string> */
    private function numbers(string $table, string $column, Project $project): array
    {
        return DB::table($table)->where('project_id', $project->id)->orderBy($column)->pluck($column)->all();
    }

    #[DataProvider('kinds')]
    public function test_every_vietnamese_project_name_works(string $table, string $column, string $mark): void
    {
        foreach (['Dự án A', 'Nhà B', 'Đà Nẵng', 'Tòa nhà C', 'Ấp Bắc', 'X', '桥'] as $i => $name) {
            $project = $this->project($name, "VN-$i");
            $this->assertSame("VN-$i-$mark-0001", $this->create($table, $project)->assertStatus(201)->json("data.$column"), $name);
            $this->assertSame(["VN-$i-$mark-0001"], $this->numbers($table, $column, $project), $name);
        }
    }

    #[DataProvider('kinds')]
    public function test_projects_whose_names_start_alike_each_count_from_one(string $table, string $column, string $mark): void
    {
        $otherPm = $this->persona(Tenant::factory()->create(), ['Project Manager', 'zm-creator']);
        foreach ([['VA', $this->pm], ['VB', $this->pm], ['VC', $otherPm]] as [$code, $by]) {
            $project = $this->project("Villa $code", $code, $by);
            $this->create($table, $project, $by)->assertStatus(201);
            $this->create($table, $project, $by)->assertStatus(201);
            $this->assertSame(["$code-$mark-0001", "$code-$mark-0002"], $this->numbers($table, $column, $project));
        }
    }

    #[DataProvider('kinds')]
    public function test_the_number_follows_the_highest_one_and_old_numbers_stay(string $table, string $column, string $mark): void
    {
        $project = $this->project('Villa cũ', 'OLD');
        $this->existing($table, $project, "VIL-$mark-0007", '2026-01-01 00:00:00');
        $this->existing($table, $project, "VIL-$mark-0003", '2026-02-01 00:00:00');
        $this->existing($table, $project, 'HAND-9999', '2026-04-01 00:00:00');
        $this->assertSame("OLD-$mark-0008", $this->create($table, $project)->assertStatus(201)->json("data.$column"));
        $this->assertSame(['HAND-9999', "OLD-$mark-0008", "VIL-$mark-0003", "VIL-$mark-0007"], $this->numbers($table, $column, $project));

        $plain = $this->project('Villa trơn', 'PLAIN');
        $this->existing($table, $plain, "$mark-0011", '2026-01-01 00:00:00');
        $this->assertSame("PLAIN-$mark-0012", $this->create($table, $plain)->assertStatus(201)->json("data.$column"));
    }

    #[DataProvider('kinds')]
    public function test_a_number_already_taken_elsewhere_is_skipped(string $table, string $column, string $mark): void
    {
        $this->existing($table, $this->project('Khác', 'ELSE'), "NEW-$mark-0001", '2026-01-01 00:00:00');
        $this->assertSame("NEW-$mark-0002", $this->create($table, $this->project('Mới', 'NEW'))->assertStatus(201)->json("data.$column"));
    }

    public function test_the_three_kinds_count_apart(): void
    {
        $project = $this->project('Dự án chung', 'ALL');
        $body = ['project_id' => (string) $project->id, 'title' => 't', 'description' => 'd', 'change_type' => 'cost', 'impact_analysis' => 'i', 'priority' => 'low', 'justification' => 'j'];
        foreach (['0001', '0002'] as $n) {
            $this->assertSame("ALL-RFI-$n", $this->create('rfis', $project)->assertStatus(201)->json('data.rfi_number'));
            $this->assertSame("ALL-SUB-$n", $this->create('submittals', $project)->assertStatus(201)->json('data.submittal_number'));
            $this->assertSame("ALL-CR-$n", $this->callAs($this->pm, 'POST', '/api/zena/change-requests', $body)->assertStatus(201)->json('data.change_number'));
        }
    }
}
