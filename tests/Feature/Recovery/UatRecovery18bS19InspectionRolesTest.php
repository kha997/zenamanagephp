<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Ncr;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.19 (Owner decision 2026-12-19, typed: "Đồng ý bảng quyền trên", table lines 3 to 6).
 *
 * Inside a project the person takes part in:
 * - plan and create an inspection: the project's manager or the company Owner;
 * - carry out an inspection and record a defect (NCR): the assigned inspector or the project's manager;
 * - update a defect: its assignee;
 * - close a defect: the project's manager or the Owner.
 * An inspection is seen by the project's people, its inspector and the assignee of one of its defects; anyone else gets
 * the answer for a missing one. Everything runs on the canonical grants of production:rbac, with no test-owned role.
 */
#[Group('uat-recovery-18')]
class UatRecovery18bS19InspectionRolesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    private User $otherPm;

    private User $engineer;

    private User $member;

    private User $outsider;

    private Project $project;

    private Project $hidden;

    private QcPlan $plan;

    private QcPlan $hiddenPlan;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->otherPm = $this->persona($this->a, ['Project Manager']);
        $this->engineer = $this->persona($this->a, ['site_engineer'], null, ['name' => 'Kỹ sư Zq']);
        $this->member = $this->persona($this->a, ['Project Member'], null, ['name' => 'Tổ trưởng Zq']);
        $this->outsider = $this->persona($this->a, ['site_engineer'], null, ['name' => 'Người ngoài Zq']);
        $this->project = $this->makeProject($this->a, 'Nhà phố Zq', ['pm_id' => (string) $this->pm->id, 'code' => 'ZQ-1']);
        $this->hidden = $this->makeProject($this->a, 'Biệt thự Zq', ['pm_id' => (string) $this->otherPm->id, 'code' => 'ZQ-2']);
        foreach ([$this->otherPm, $this->engineer, $this->member] as $user) {
            $this->addParticipant($this->project, $user);
        }
        $this->plan = $this->plan($this->project, 'Kế hoạch Zq');
        $this->hiddenPlan = $this->plan($this->hidden, 'Kế hoạch ẩn Zq');
    }

    private function plan(Project $project, string $title): QcPlan
    {
        return QcPlan::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $project->id, 'title' => $title,
            'status' => 'active', 'created_by' => (string) $this->owner->id,
        ]);
    }

    private function inspection(?User $inspector = null, string $status = 'scheduled', ?QcPlan $plan = null, string $title = 'Kiểm định Zq'): QcInspection
    {
        return QcInspection::query()->create([
            'tenant_id' => (string) $this->a->id, 'qc_plan_id' => (string) ($plan ?? $this->plan)->id, 'title' => $title,
            'inspection_date' => '2026-06-01', 'inspector_id' => (string) ($inspector ?? $this->engineer)->id, 'status' => $status,
            'findings' => 'Phát hiện cũ Zq',
        ]);
    }

    private function ncr(QcInspection $inspection, ?User $assignee, string $status = 'open'): Ncr
    {
        return Ncr::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $inspection->qcPlan->project_id, 'inspection_id' => (string) $inspection->id,
            'ncr_number' => 'NCR-ZQ-' . uniqid('', true), 'title' => 'Lỗi Zq', 'description' => 'Nứt tường Zq', 'status' => $status,
            'severity' => 'medium', 'created_by' => (string) $this->pm->id, 'assigned_to' => $assignee?->id,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function api(User $user, string $method, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id])->json($method, '/api/zena' . $path, $body);
    }

    private function web(User $user): self
    {
        $this->app['auth']->forgetGuards();

        // CSRF is enforced in tests too: without the token a refusal could be a 419 and prove nothing about the rule.
        return $this->actingAs($user)->withSession(['_token' => 'zq-token'])
            ->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'X-CSRF-TOKEN' => 'zq-token']);
    }

    /** @return array<string, mixed> */
    private function row(string $table, string $id): array
    {
        return (array) DB::table($table)->where('id', $id)->first();
    }

    public function test_only_the_approved_codes_are_granted(): void
    {
        $holders = fn (string $code): array => DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->where('permissions.code', $code)
            ->orderBy('roles.name')->pluck('roles.name')->all();
        $site = ['Project Manager', 'Project Member', 'site_engineer', 'super_admin'];
        $this->assertEqualsCanonicalizing($site, $holders('inspection.view'));
        $this->assertEqualsCanonicalizing($site, $holders('inspection.conduct'));
        $this->assertEqualsCanonicalizing($site, $holders('inspection.complete'));
        foreach (['inspection.create', 'inspection.edit', 'inspection.schedule'] as $code) {
            $this->assertEqualsCanonicalizing(['Project Manager', 'super_admin'], $holders($code), $code);
        }
        $this->assertEqualsCanonicalizing(['super_admin'], $holders('inspection.delete'));
    }

    public function test_an_inspection_is_seen_only_by_the_people_of_its_project(): void
    {
        $seen = $this->inspection(null, 'scheduled', null, 'Thấy được Zq');
        $hidden = $this->inspection($this->otherPm, 'scheduled', $this->hiddenPlan, 'Ẩn Zq');
        // Named inspector or defect assignee in a project they do not take part in: that gives them nothing (review F1).
        $inspected = $this->inspection($this->outsider, 'scheduled', $this->hiddenPlan, 'Kiểm bởi người ngoài Zq');
        $assignedHidden = $this->inspection($this->otherPm, 'in_progress', $this->hiddenPlan, 'Giao lỗi Zq');
        $ncr = $this->ncr($assignedHidden, $this->member);

        $cases = [
            'owner' => [$this->owner, [$seen, $hidden, $inspected, $assignedHidden], []],
            'pm' => [$this->pm, [$seen], [$hidden, $inspected, $assignedHidden]],
            'engineer' => [$this->engineer, [$seen], [$hidden, $inspected, $assignedHidden]],
            'member' => [$this->member, [$seen], [$hidden, $inspected, $assignedHidden]],
            'outsider' => [$this->outsider, [], [$seen, $hidden, $inspected, $assignedHidden]],
        ];
        foreach ($cases as $who => [$user, $visible, $invisible]) {
            $listed = collect($this->api($user, 'GET', '/inspections?per_page=50')->assertOk()->json('data'))->pluck('id')->all();
            $this->assertEqualsCanonicalizing(array_map(fn (QcInspection $i): string => (string) $i->id, $visible), $listed, $who);
            $page = $this->web($user)->get('/operator/inspections')->assertOk();
            foreach ($visible as $inspection) {
                $page->assertSee($inspection->title);
                $this->api($user, 'GET', "/inspections/{$inspection->id}")->assertOk();
                $this->web($user)->get("/operator/inspections/{$inspection->id}")->assertOk();
            }
            foreach ($invisible as $inspection) {
                $page->assertDontSee($inspection->title);
                $this->assertSame(404, $this->api($user, 'GET', "/inspections/{$inspection->id}")->getStatusCode(), $who);
                $this->assertSame(404, $this->api($user, 'GET', "/inspections/{$inspection->id}/ncrs")->getStatusCode(), $who);
                $this->web($user)->get("/operator/inspections/{$inspection->id}")->assertNotFound();
            }
        }
        $this->assertSame(404, $this->api($this->member, 'GET', "/inspections/{$assignedHidden->id}/ncrs/{$ncr->id}")->getStatusCode());
        $this->web($this->member)->get("/operator/inspections/{$assignedHidden->id}/ncrs/{$ncr->id}")->assertNotFound();
        $this->assertSame(404, $this->api($this->member, 'PATCH', "/inspections/{$assignedHidden->id}/ncrs/{$ncr->id}/status", ['status' => 'in_progress'])->getStatusCode());
        $this->assertSame(404, $this->api($this->outsider, 'POST', "/inspections/{$inspected->id}/conduct", ['findings' => 'x'])->getStatusCode());
        $this->assertSame(['open', 'scheduled'], [$ncr->fresh()->status, $inspected->fresh()->status]);
    }

    public function test_a_person_removed_from_the_project_keeps_nothing_as_inspector_or_assignee(): void
    {
        $inspection = $this->inspection($this->engineer, 'scheduled');
        $ncr = $this->ncr($inspection, $this->member);
        DB::table('project_user_roles')->where('project_id', (string) $this->project->id)->whereIn('user_id', [(string) $this->engineer->id, (string) $this->member->id])
            ->update(['deleted_at' => now()]);

        foreach (['inspector' => $this->engineer, 'assignee' => $this->member] as $who => $user) {
            $this->assertSame([], $this->api($user, 'GET', '/inspections')->assertOk()->json('data'), $who);
            $this->assertSame(404, $this->api($user, 'GET', "/inspections/{$inspection->id}")->getStatusCode(), $who);
            $this->web($user)->get("/operator/inspections/{$inspection->id}")->assertNotFound();
        }
        $this->assertSame(404, $this->api($this->engineer, 'POST', "/inspections/{$inspection->id}/conduct", ['findings' => 'x'])->getStatusCode());
        $this->assertSame(404, $this->api($this->engineer, 'POST', "/inspections/{$inspection->id}/ncrs", ['title' => 'x', 'description' => 'd'])->getStatusCode());
        $this->assertSame(404, $this->api($this->member, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'in_progress'])->getStatusCode());
        $this->assertSame(['scheduled', 'open', 1], [$inspection->fresh()->status, $ncr->fresh()->status, Ncr::query()->count()]);

        // The manager reassigns the work to someone who still takes part, and it goes on.
        $this->addParticipant($this->project, $this->outsider);
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['inspector_id' => (string) $this->outsider->id])->assertOk();
        $this->api($this->pm, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/assignee", ['assigned_to' => (string) $this->outsider->id])->assertOk();
        $this->api($this->outsider, 'POST', "/inspections/{$inspection->id}/conduct", ['findings' => 'Tiếp tục Zq'])->assertOk();
        $this->api($this->outsider, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'in_progress'])->assertOk();
    }

    public function test_an_inspection_with_defects_stays_in_its_project(): void
    {
        // The PM also manages the second project, so only the defects stop the move (review F2).
        $this->hidden->update(['pm_id' => (string) $this->pm->id]);
        $inspection = $this->inspection(null, 'in_progress');
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['qc_plan_id' => (string) $this->hiddenPlan->id, 'inspector_id' => (string) $this->pm->id])->assertOk();
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['qc_plan_id' => (string) $this->plan->id, 'inspector_id' => (string) $this->engineer->id])->assertOk();
        $this->ncr($inspection->fresh(), $this->member);
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['qc_plan_id' => (string) $this->hiddenPlan->id, 'inspector_id' => (string) $this->pm->id])
            ->assertStatus(422)->assertJsonPath('error.details.data.qc_plan_id.0', 'Phiên kiểm định đã có NCR nên không chuyển sang kế hoạch của dự án khác.');
        $this->assertSame((string) $this->plan->id, (string) $inspection->fresh()->qc_plan_id);
    }

    public function test_a_refusal_because_of_the_status_is_shown_in_vietnamese_on_the_page(): void
    {
        $inspection = $this->inspection(null, 'completed');
        $this->web($this->engineer)->from("/operator/inspections/{$inspection->id}")->post("/operator/inspections/{$inspection->id}/conduct", ['findings' => 'x'])
            ->assertRedirect("/operator/inspections/{$inspection->id}")->assertSessionHas('error', 'Phiên kiểm định không ở trạng thái cho phép thao tác này.')
            ->assertSessionHasNoErrors();
        $ncr = $this->ncr($inspection, $this->member, 'open');
        $this->web($this->member)->post("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'resolved'])
            ->assertSessionHas('error', 'NCR không ở trạng thái cho phép thao tác này.')->assertSessionHasNoErrors();
    }

    public function test_the_project_manager_and_the_owner_plan_and_create_inspections(): void
    {
        foreach (['pm' => $this->pm, 'owner' => $this->owner] as $who => $user) {
            $title = "Kế hoạch mới {$who} Zq";
            $this->api($user, 'POST', '/qc-plans', ['project_id' => (string) $this->project->id, 'title' => $title])->assertCreated();
            $plan = QcPlan::query()->where('title', $title)->sole();
            $this->assertSame([(string) $this->project->id, (string) $user->id, 'active'], [(string) $plan->project_id, (string) $plan->created_by, (string) $plan->status], $who);

            $this->web($user)->get('/operator/qc-plans/create')->assertOk()->assertSee('Nhà phố Zq');
            $this->web($user)->post('/operator/qc-plans', ['project_id' => (string) $this->project->id, 'title' => "Web {$title}"])
                ->assertSessionHasNoErrors()->assertRedirect(route('operator.inspections.create'));
            $this->assertTrue(QcPlan::query()->where('title', "Web {$title}")->exists(), $who);

            $this->web($user)->get('/operator/inspections/create')->assertOk()->assertSee('Kế hoạch Zq')->assertSee('Kỹ sư Zq')->assertDontSee('Người ngoài Zq');
            $this->api($user, 'POST', '/inspections', [
                'qc_plan_id' => (string) $this->plan->id, 'title' => "API {$who} Zq", 'inspection_date' => '2026-06-02', 'inspector_id' => (string) $this->engineer->id,
            ])->assertCreated();
            $this->web($user)->post('/operator/inspections', [
                'qc_plan_id' => (string) $this->plan->id, 'title' => "Web {$who} Zq", 'inspection_date' => '2026-06-03', 'inspector_id' => (string) $this->member->id,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame((string) $this->member->id, (string) QcInspection::query()->where('title', "Web {$who} Zq")->sole()->inspector_id, $who);
        }
        $this->web($this->pm)->get('/operator/qc-plans/create')->assertDontSee('Biệt thự Zq');
        $this->web($this->pm)->get('/operator/inspections/create')->assertDontSee('Kế hoạch ẩn Zq');
        $this->web($this->owner)->get('/operator/inspections/create')->assertSee('Kế hoạch ẩn Zq');
    }

    public function test_nobody_else_plans_or_creates_and_the_inspector_must_take_part_in_the_project(): void
    {
        $plans = QcPlan::query()->count();
        $inspections = QcInspection::query()->count();
        // A manager of another project who takes part in this one is not this project's manager.
        $this->api($this->otherPm, 'POST', '/qc-plans', ['project_id' => (string) $this->project->id, 'title' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('project_id', 'error.details.data');
        $this->api($this->pm, 'POST', '/qc-plans', ['project_id' => (string) $this->hidden->id, 'title' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('project_id', 'error.details.data');
        $this->api($this->otherPm, 'POST', '/inspections', [
            'qc_plan_id' => (string) $this->plan->id, 'title' => 'x', 'inspection_date' => '2026-06-02', 'inspector_id' => (string) $this->engineer->id,
        ])->assertStatus(422)->assertJsonValidationErrors('qc_plan_id', 'error.details.data');
        foreach ([$this->engineer, $this->member] as $user) {
            $this->assertSame(403, $this->api($user, 'POST', '/qc-plans', ['project_id' => (string) $this->project->id, 'title' => 'x'])->getStatusCode());
            $this->assertSame(403, $this->api($user, 'POST', '/inspections', ['qc_plan_id' => (string) $this->plan->id])->getStatusCode());
            // The web permission gate turns a refusal into a redirect away from the form.
            $this->web($user)->get('/operator/qc-plans/create')->assertRedirect();
            $this->web($user)->post('/operator/qc-plans', ['project_id' => (string) $this->project->id, 'title' => 'x'])->assertRedirect();
            $this->web($user)->get('/operator/inspections')->assertOk()->assertDontSee('Tạo phiên kiểm định');
        }
        foreach ([(string) $this->outsider->id, (string) $this->persona(Tenant::factory()->create(), ['site_engineer'])->id, 'missing-id'] as $inspector) {
            $this->api($this->pm, 'POST', '/inspections', [
                'qc_plan_id' => (string) $this->plan->id, 'title' => 'x', 'inspection_date' => '2026-06-02', 'inspector_id' => $inspector,
            ])->assertStatus(422)->assertJsonValidationErrors('inspector_id', 'error.details.data')
                ->assertJsonPath('error.details.data.inspector_id.0', 'Người kiểm định phải là quản lý hoặc thành viên của dự án.');
        }
        $this->web($this->pm)->post('/operator/inspections', [
            'qc_plan_id' => (string) $this->plan->id, 'title' => 'x', 'inspection_date' => '2026-06-02', 'inspector_id' => (string) $this->outsider->id,
        ])->assertSessionHasErrors(['inspector_id' => 'Người kiểm định phải là quản lý hoặc thành viên của dự án.']);
        $this->web($this->pm)->post('/operator/qc-plans', ['project_id' => (string) $this->project->id])
            ->assertSessionHasErrors(['title' => 'Vui lòng nhập tiêu đề.']);
        $this->assertSame([$plans, $inspections], [QcPlan::query()->count(), QcInspection::query()->count()]);
    }

    public function test_only_the_manager_reschedules_edits_and_the_owner_deletes(): void
    {
        $inspection = $this->inspection();
        foreach ([$this->otherPm, $this->engineer, $this->member] as $user) {
            $before = $this->row('qc_inspections', (string) $inspection->id);
            $this->assertSame(403, $this->api($user, 'POST', "/inspections/{$inspection->id}/schedule", ['inspection_date' => '2026-07-01'])->getStatusCode());
            $this->assertSame(403, $this->api($user, 'PUT', "/inspections/{$inspection->id}", ['title' => 'đổi'])->getStatusCode());
            $this->assertSame(403, $this->api($user, 'DELETE', "/inspections/{$inspection->id}")->getStatusCode());
            $this->assertSame($before, $this->row('qc_inspections', (string) $inspection->id));
        }
        $this->api($this->pm, 'POST', "/inspections/{$inspection->id}/schedule", ['inspection_date' => '2026-07-01'])->assertOk();
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['title' => 'Đã đổi Zq', 'inspector_id' => (string) $this->member->id])->assertOk();
        // The status moves only through conduct and complete.
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['status' => 'completed'])->assertStatus(422)->assertJsonValidationErrors('status', 'error.details.data');
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['inspector_id' => (string) $this->outsider->id])->assertStatus(422)->assertJsonValidationErrors('inspector_id', 'error.details.data');
        $this->assertSame(['Đã đổi Zq', (string) $this->member->id, 'scheduled'], [$inspection->fresh()->title, (string) $inspection->fresh()->inspector_id, $inspection->fresh()->status]);
        // The plan cannot be moved to a project the user does not manage.
        $this->api($this->pm, 'PUT', "/inspections/{$inspection->id}", ['qc_plan_id' => (string) $this->hiddenPlan->id])->assertStatus(422)->assertJsonValidationErrors('qc_plan_id', 'error.details.data');

        // inspection.delete is the Owner's only; the delete used to answer 500 after deleting.
        $this->assertSame(403, $this->api($this->pm, 'DELETE', "/inspections/{$inspection->id}")->getStatusCode());
        $this->api($this->owner, 'DELETE', "/inspections/{$inspection->id}")->assertOk();
        $this->assertSoftDeleted('qc_inspections', ['id' => (string) $inspection->id]);
    }

    public function test_the_inspector_or_the_manager_carries_out_an_inspection_in_order(): void
    {
        foreach (['inspector' => $this->engineer, 'pm' => $this->pm] as $who => $user) {
            $inspection = $this->inspection();
            $this->api($user, 'POST', "/inspections/{$inspection->id}/complete", ['findings' => 'x'])->assertStatus(422);
            $this->api($user, 'POST', "/inspections/{$inspection->id}/conduct", ['findings' => 'Phát hiện mới Zq'])->assertOk();
            // An empty form keeps what was written before.
            $this->web($user)->post("/operator/inspections/{$inspection->id}/conduct", [])->assertRedirect(route('operator.inspections.show', $inspection->id));
            $this->assertSame(['in_progress', 'Phát hiện mới Zq'], [$inspection->fresh()->status, $inspection->fresh()->findings], $who);
            $this->web($user)->post("/operator/inspections/{$inspection->id}/complete", ['recommendations' => 'Đề xuất Zq'])
                ->assertRedirect(route('operator.inspections.show', $inspection->id));
            $this->assertSame(['completed', 'Phát hiện mới Zq', 'Đề xuất Zq'], [$inspection->fresh()->status, $inspection->fresh()->findings, $inspection->fresh()->recommendations], $who);
            // A completed inspection is not reopened or completed again.
            $this->api($user, 'POST', "/inspections/{$inspection->id}/conduct", ['findings' => 'mở lại'])->assertStatus(422);
            $this->api($user, 'POST', "/inspections/{$inspection->id}/complete", ['findings' => 'lần hai'])->assertStatus(422);
            $this->assertSame(['completed', 'Phát hiện mới Zq'], [$inspection->fresh()->status, $inspection->fresh()->findings], $who);
        }

        $inspection = $this->inspection();
        // Neither a site colleague who is not the inspector, nor a manager of another project, nor the Owner (not in the table).
        foreach (['member' => $this->member, 'other pm' => $this->otherPm, 'owner' => $this->owner] as $who => $user) {
            $this->assertSame(403, $this->api($user, 'POST', "/inspections/{$inspection->id}/conduct", ['findings' => 'x'])->getStatusCode(), $who);
            $this->assertSame(403, $this->api($user, 'POST', "/inspections/{$inspection->id}/complete", ['findings' => 'x'])->getStatusCode(), $who);
        }
        $this->assertSame(['scheduled', 'Phát hiện cũ Zq'], [$inspection->fresh()->status, $inspection->fresh()->findings]);
        $this->web($this->member)->get("/operator/inspections/{$inspection->id}")->assertOk()->assertDontSee('name="findings"', false)->assertDontSee('Ghi nhận NCR');
        $this->web($this->engineer)->get("/operator/inspections/{$inspection->id}")->assertOk()->assertSee('name="findings"', false)->assertSee('Ghi nhận NCR');
    }

    public function test_the_inspector_or_the_manager_records_a_defect_for_a_project_participant(): void
    {
        $inspection = $this->inspection(null, 'in_progress');
        $this->api($this->engineer, 'POST', "/inspections/{$inspection->id}/ncrs", ['title' => 'Lỗi A Zq', 'description' => 'd', 'assigned_to' => (string) $this->member->id])->assertCreated();
        $this->web($this->pm)->post("/operator/inspections/{$inspection->id}/ncrs", ['title' => 'Lỗi B Zq', 'description' => 'd', 'assigned_to' => (string) $this->engineer->id])
            ->assertSessionHasNoErrors()->assertRedirect(route('operator.inspections.show', $inspection->id));
        $this->assertSame(2, Ncr::query()->where('inspection_id', $inspection->id)->count());

        foreach ([$this->member, $this->otherPm, $this->owner] as $user) {
            $this->assertSame(403, $this->api($user, 'POST', "/inspections/{$inspection->id}/ncrs", ['title' => 'x', 'description' => 'd'])->getStatusCode());
        }
        $this->api($this->pm, 'POST', "/inspections/{$inspection->id}/ncrs", ['title' => 'x', 'description' => 'd', 'assigned_to' => (string) $this->outsider->id])
            ->assertStatus(422)->assertJsonValidationErrors('assigned_to', 'error.details.data')
            ->assertJsonPath('error.details.data.assigned_to.0', 'Người xử lý phải là quản lý hoặc thành viên của dự án.');
        $this->assertSame(2, Ncr::query()->where('inspection_id', $inspection->id)->count());
    }

    public function test_the_assignee_updates_a_defect_and_the_manager_or_owner_closes_it(): void
    {
        $inspection = $this->inspection(null, 'completed');
        $ncr = $this->ncr($inspection, $this->member);
        foreach ([$this->pm, $this->engineer, $this->owner] as $user) {
            $this->assertSame(403, $this->api($user, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'in_progress'])->getStatusCode());
        }
        $this->api($this->member, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'in_progress'])->assertOk();
        $this->web($this->member)->post("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'resolved', 'resolution' => 'Đã sửa Zq'])
            ->assertRedirect(route('operator.inspections.ncrs.show', ['inspection' => $inspection->id, 'ncr' => $ncr->id]));
        $this->assertSame(['resolved', 'Đã sửa Zq'], [$ncr->fresh()->status, $ncr->fresh()->resolution]);

        $this->web($this->member)->get("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}")->assertOk()->assertDontSee('Đóng NCR');
        $this->web($this->pm)->get("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}")->assertOk()->assertSee('Đóng NCR');
        foreach ([$this->member, $this->engineer, $this->otherPm] as $user) {
            $this->assertSame(403, $this->api($user, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'closed'])->getStatusCode());
        }
        $this->assertSame('resolved', $ncr->fresh()->status);
        $this->api($this->pm, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'closed'])->assertOk();
        $this->assertSame('closed', $ncr->fresh()->status);

        $second = $this->ncr($inspection, $this->member, 'resolved');
        $this->api($this->owner, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$second->id}/status", ['status' => 'closed'])->assertOk();
    }

    public function test_the_manager_names_or_changes_the_assignee_so_a_defect_is_never_stuck(): void
    {
        $inspection = $this->inspection(null, 'completed');
        $ncr = $this->ncr($inspection, null);
        foreach ([$this->member, $this->engineer, $this->otherPm] as $user) {
            $this->assertSame(403, $this->api($user, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/assignee", ['assigned_to' => (string) $user->id])->getStatusCode());
        }
        $this->api($this->pm, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/assignee", ['assigned_to' => (string) $this->outsider->id])
            ->assertStatus(422)->assertJsonValidationErrors('assigned_to', 'error.details.data');
        $this->web($this->pm)->post("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}/assignee", ['assigned_to' => (string) $this->engineer->id])
            ->assertRedirect(route('operator.inspections.ncrs.show', ['inspection' => $inspection->id, 'ncr' => $ncr->id]));
        $this->assertSame((string) $this->engineer->id, (string) $ncr->fresh()->assigned_to);
        $this->api($this->engineer, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'in_progress'])->assertOk();
        $this->api($this->owner, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/assignee", ['assigned_to' => (string) $this->member->id])->assertOk();
        $this->assertSame((string) $this->member->id, (string) $ncr->fresh()->assigned_to);
    }

    public function test_only_the_manager_opens_a_corrective_task(): void
    {
        $inspection = $this->inspection(null, 'completed');
        $ncr = $this->ncr($inspection, $this->member);
        $tasks = DB::table('tasks')->count();
        foreach ([$this->member, $this->engineer, $this->otherPm] as $user) {
            $this->assertSame(403, $this->api($user, 'POST', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/capa-tasks")->getStatusCode());
        }
        $this->assertSame($tasks, DB::table('tasks')->count());
        $this->web($this->member)->get("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}")->assertOk()->assertDontSee('Tạo task CAPA');
        $this->web($this->pm)->get("/operator/inspections/{$inspection->id}/ncrs/{$ncr->id}")->assertOk()->assertSee('Tạo task CAPA');
        $this->api($this->pm, 'POST', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/capa-tasks")->assertCreated();
        $this->assertSame($tasks + 1, DB::table('tasks')->count());
    }

    /**
     * A step decided meanwhile wins: the status is read again on the locked row, so a completed inspection or a closed
     * defect is not moved back by a request that passed its checks before. The change is made just before that read.
     */
    public function test_a_change_made_meanwhile_is_read_again_under_the_lock(): void
    {
        $inspection = $this->inspection(null, 'in_progress');
        $this->meanwhile('qc_inspections', (string) $inspection->id, ['status' => 'completed', 'findings' => 'Đã chốt Zq']);
        $this->api($this->engineer, 'POST', "/inspections/{$inspection->id}/conduct", ['findings' => 'muộn'])->assertStatus(422);
        $this->assertSame(['completed', 'Đã chốt Zq'], [$inspection->fresh()->status, $inspection->fresh()->findings]);

        $scheduled = $this->inspection();
        $this->meanwhile('qc_inspections', (string) $scheduled->id, ['status' => 'in_progress']);
        $this->api($this->pm, 'POST', "/inspections/{$scheduled->id}/schedule", ['inspection_date' => '2026-08-01'])->assertStatus(422);
        $this->assertSame(['in_progress', '2026-06-01'], [$scheduled->fresh()->status, $scheduled->fresh()->inspection_date->toDateString()]);

        // Review F3: the inspector changed meanwhile; the previous inspector's request no longer applies.
        $changed = $this->inspection(null, 'scheduled');
        $this->meanwhile('qc_inspections', (string) $changed->id, ['inspector_id' => (string) $this->member->id]);
        $this->api($this->engineer, 'POST', "/inspections/{$changed->id}/conduct", ['findings' => 'muộn'])->assertForbidden();
        $this->assertSame(['scheduled', 'Phát hiện cũ Zq'], [$changed->fresh()->status, $changed->fresh()->findings]);

        $reassigned = $this->ncr($inspection, $this->member, 'open');
        $this->meanwhile('ncrs', (string) $reassigned->id, ['assigned_to' => (string) $this->engineer->id]);
        $this->api($this->member, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$reassigned->id}/status", ['status' => 'in_progress'])->assertForbidden();
        $this->assertSame('open', $reassigned->fresh()->status);

        $closing = $this->ncr($inspection, $this->member, 'resolved');
        $this->meanwhile('ncrs', (string) $closing->id, ['status' => 'closed']);
        $this->api($this->pm, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$closing->id}/assignee", ['assigned_to' => (string) $this->engineer->id])
            ->assertStatus(422);
        $this->assertSame((string) $this->member->id, (string) $closing->fresh()->assigned_to);

        $ncr = $this->ncr($inspection, $this->member, 'open');
        $this->meanwhile('ncrs', (string) $ncr->id, ['status' => 'closed']);
        $this->api($this->member, 'PATCH', "/inspections/{$inspection->id}/ncrs/{$ncr->id}/status", ['status' => 'in_progress'])->assertStatus(422);
        $this->assertSame('closed', $ncr->fresh()->status);
    }

    /**
     * Writes $changes to the row once, right before the first read of it inside a transaction (the locked read).
     *
     * @param array<string, mixed> $changes
     */
    private function meanwhile(string $table, string $id, array $changes): void
    {
        $done = false;
        // The test itself runs inside a transaction; the locked read is one level deeper.
        $outer = DB::transactionLevel();
        DB::connection()->beforeExecuting(function (string $sql) use (&$done, $outer, $table, $id, $changes): void {
            if ($done || DB::transactionLevel() <= $outer || !str_starts_with(strtolower(ltrim($sql)), 'select') || !str_contains($sql, $table)) {
                return;
            }
            $done = true;
            DB::table($table)->where('id', $id)->update($changes);
        });
    }
}
