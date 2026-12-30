<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Contract;
use App\Models\ContractPayment;
use App\Models\Notification;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\Rfi;
use App\Models\SiteDiary;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\Treasury\TreasuryPaymentRoute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zb — OWN-2026-024 S0.48: the people of a construction project are told in the app when something waits for them.
 *
 * Contract: one notice per event to the person concerned, never to the one who acted, never to someone who could not open the
 * record, and its link opens that record's page. A failing notice never fails the action. The API keeps an instalment the
 * treasury follows, as the page does.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zbS48SiteWorkNoticesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    private User $engineer;

    private User $member;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->engineer = $this->persona($this->a, ['site_engineer']);
        $this->member = $this->persona($this->a, ['Project Member']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZB', ['pm_id' => (string) $this->pm->id]);
        $this->addParticipant($this->project, $this->engineer);
        $this->addParticipant($this->project, $this->member);
    }

    /** @param array<string, mixed> $body */
    private function send(User $as, string $uri, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($as)->withSession(['_token' => 'zb'])->post($uri, $body + ['_token' => 'zb']);
    }

    /** @return list<Notification> those of $key (an event key, or the type where the notice has none) */
    private function noticesOf(User $user, ?string $key = null): array
    {
        return Notification::query()->withoutGlobalScopes()->where('user_id', (string) $user->id)
            ->when($key !== null, static fn ($query) => $query->where(static fn ($q) => $q->where('event_key', $key)->orWhere('type', $key)))->orderBy('created_at')->get()->all();
    }

    /** The one notice of $key, which $user can follow to a page that opens and shows $text. */
    private function assertNoticeOpens(User $user, string $key, string $text): Notification
    {
        $notices = $this->noticesOf($user, $key);
        $this->assertCount(1, $notices, $key);
        // Without a link the notice opens the list, which shows the same title: name the destination itself.
        $this->assertNotNull($notices[0]->link_url, $key);
        $this->app['auth']->forgetGuards();
        $location = (string) $this->actingAs($user)->get(route('app.notifications.open', $notices[0]->id))->assertRedirect()->headers->get('Location');
        $this->assertStringEndsWith($notices[0]->link_url, $location);
        $this->assertStringNotContainsString('/api/', $location);
        $this->actingAs($user)->get($location)->assertOk()->assertSee($text);

        return $notices[0];
    }

    private function task(string $name = 'Đổ bê tông'): Task
    {
        return Task::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'name' => $name, 'title' => $name,
            'status' => 'in_progress', 'created_by' => (string) $this->pm->id, 'assigned_to' => null, 'is_hidden' => false,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function diary(User $author, array $attributes = []): SiteDiary
    {
        return SiteDiary::query()->create($attributes + [
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'diary_number' => 'NK-ZB-1',
            'diary_date' => '2026-12-28', 'weather' => 'sunny', 'work_performed' => 'Xây tường', 'status' => SiteDiary::STATUS_DRAFT,
            'created_by' => (string) $author->id,
        ]);
    }

    public function test_the_assignee_is_told_once_and_can_open_the_task(): void
    {
        $task = $this->task();
        $uri = "/app/tasks/{$task->id}/assignee";
        $this->send($this->pm, $uri, ['assignee_id' => (string) $this->engineer->id])->assertSessionHasNoErrors();
        $this->assertNoticeOpens($this->engineer, 'task.assigned', 'Đổ bê tông');

        // The same person again changes nothing; the manager taking the task needs no notice.
        $this->send($this->pm, $uri, ['assignee_id' => (string) $this->engineer->id])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->noticesOf($this->engineer));
        $this->send($this->pm, $uri, ['assignee_id' => (string) $this->pm->id])->assertSessionHasNoErrors();
        $this->assertSame([], $this->noticesOf($this->pm));
        // A refused assignment tells nobody.
        $this->send($this->engineer, $uri, ['assignee_id' => (string) $this->member->id]);
        $this->assertSame([], $this->noticesOf($this->member));
    }

    public function test_the_api_assignment_tells_the_assignee_too(): void
    {
        $task = $this->task();
        $this->callAs($this->pm, 'POST', "/api/v1/dashboard/tasks/{$task->id}/assignments", [
            'user_id' => (string) $this->engineer->id, 'role' => 'assignee', 'split_percent' => 50,
        ])->assertCreated();
        $this->assertNoticeOpens($this->engineer, 'task.assigned', 'Đổ bê tông');

        // Someone who only watches the task was not given it.
        $this->callAs($this->pm, 'POST', "/api/v1/dashboard/tasks/{$task->id}/assignments", [
            'user_id' => (string) $this->member->id, 'role' => 'reviewer', 'split_percent' => 10,
        ])->assertCreated();
        $this->assertSame([], $this->noticesOf($this->member));
    }

    public function test_the_manager_is_told_that_a_task_is_blocked_and_why(): void
    {
        // Who may mark a task: its assignee holding task.update (here another project manager), or the project's manager.
        $assignee = $this->persona($this->a, ['Project Manager']);
        $this->addParticipant($this->project, $assignee);
        $task = $this->task();
        $task->forceFill(['assigned_to' => (string) $assignee->id])->save();
        $this->send($assignee, "/app/tasks/{$task->id}/block", ['blocker_note' => 'CHUA-CO-THEP'])->assertSessionHas('success');
        $notice = $this->assertNoticeOpens($this->pm, 'task.blocked', 'Đổ bê tông');
        $this->assertStringContainsString('CHUA-CO-THEP', $notice->body);

        // Only the note changed: the task was blocked already. The manager's own mark needs no notice.
        $this->send($assignee, "/app/tasks/{$task->id}/block", ['blocker_note' => 'x'])->assertSessionHas('success');
        $this->send($this->pm, '/app/tasks/' . $this->task('Khác')->id . '/block', ['blocker_note' => 'y']);
        $this->assertCount(1, $this->noticesOf($this->pm));
    }

    public function test_a_submitted_diary_reaches_the_manager_and_the_answer_its_author(): void
    {
        $diary = $this->diary($this->engineer);
        $uri = "/operator/site-diaries/{$diary->id}";
        $this->send($this->engineer, "{$uri}/submit")->assertSessionHasNoErrors();
        $this->assertSame('Nhật ký chờ duyệt: ngày 28/12/2026 – Nhà phố ZB', $this->assertNoticeOpens($this->pm, 'site_diary.submitted', 'NK-ZB-1')->title);
        $this->assertSame([], $this->noticesOf($this->owner), 'the Owner is told only when no manager can decide');

        $this->send($this->pm, "{$uri}/return", ['reason' => 'THIEU-ANH-ZB'])->assertSessionHasNoErrors();
        $notice = $this->assertNoticeOpens($this->engineer, 'site_diary.returned', 'THIEU-ANH-ZB');
        $this->assertStringContainsString('THIEU-ANH-ZB', $notice->body);

        $this->send($this->engineer, "{$uri}/submit");
        $this->send($this->pm, "{$uri}/approve")->assertSessionHasNoErrors();
        $this->assertNoticeOpens($this->engineer, 'site_diary.approved', 'NK-ZB-1');
        $this->assertSame([], $this->noticesOf($this->member));
    }

    public function test_the_owner_is_told_of_a_diary_the_manager_wrote(): void
    {
        $other = $this->persona(Tenant::factory()->create(), ['super_admin']);
        $diary = $this->diary($this->pm);
        $this->send($this->pm, "/operator/site-diaries/{$diary->id}/submit")->assertSessionHasNoErrors();
        $this->assertNoticeOpens($this->owner, 'site_diary.submitted', 'NK-ZB-1');
        $this->assertSame([], $this->noticesOf($this->pm));
        $this->assertSame([], $this->noticesOf($other));
    }

    public function test_the_inspector_is_told_of_an_inspection_and_of_its_new_day(): void
    {
        $plan = QcPlan::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'title' => 'KH', 'description' => 'd',
            'status' => 'active', 'start_date' => '2026-12-01', 'end_date' => '2027-01-31', 'created_by' => (string) $this->pm->id,
        ]);
        $body = ['qc_plan_id' => (string) $plan->id, 'title' => 'KIEM-TRA-MONG', 'description' => 'd', 'inspection_date' => '2027-01-05', 'inspector_id' => (string) $this->engineer->id];
        $this->callAs($this->pm, 'POST', '/api/zena/inspections', $body)->assertCreated();
        $notice = $this->assertNoticeOpens($this->engineer, 'inspection.assigned', 'KIEM-TRA-MONG');
        $this->assertStringContainsString('05/01/2027', $notice->body);

        $id = (string) QcInspection::query()->withoutGlobalScopes()->value('id');
        $this->callAs($this->pm, 'PUT', "/api/zena/inspections/{$id}", ['title' => 'KIEM-TRA-MONG 2'])->assertOk();
        $this->assertCount(1, $this->noticesOf($this->engineer), 'a new title is no news');
        $this->callAs($this->pm, 'POST', "/api/zena/inspections/{$id}/schedule", ['inspection_date' => '2027-01-09'])->assertOk();
        $this->assertStringContainsString('09/01/2027', $this->assertNoticeOpens($this->engineer, 'inspection.rescheduled', 'KIEM-TRA-MONG 2')->body);
        $this->callAs($this->pm, 'PUT', "/api/zena/inspections/{$id}", ['inspector_id' => (string) $this->member->id])->assertOk();
        $this->assertNoticeOpens($this->member, 'inspection.assigned', 'KIEM-TRA-MONG 2');
        $this->assertCount(2, $this->noticesOf($this->engineer));

        // A finished inspection waits for nobody.
        QcInspection::query()->withoutGlobalScopes()->whereKey($id)->update(['status' => 'completed']);
        $this->callAs($this->pm, 'PUT', "/api/zena/inspections/{$id}", ['inspector_id' => (string) $this->engineer->id])->assertOk();
        $this->assertCount(2, $this->noticesOf($this->engineer));
    }

    public function test_an_rfi_reaches_an_assignee_who_can_open_it_and_the_answer_who_asked(): void
    {
        $body = ['project_id' => (string) $this->project->id, 'title' => 'HOI-COT-ZB', 'subject' => 'HOI-COT-ZB', 'question' => 'q', 'description' => 'd', 'priority' => 'medium'];
        $this->callAs($this->owner, 'POST', '/api/zena/rfis', $body + ['assigned_to' => (string) $this->pm->id])->assertCreated();
        $this->assertNoticeOpens($this->pm, 'rfi.assigned', 'HOI-COT-ZB');
        $id = (string) Rfi::query()->withoutGlobalScopes()->value('id');

        // By default a site engineer may not open an RFI: a notice would lead to a refusal.
        $this->callAs($this->owner, 'POST', "/api/zena/rfis/{$id}/assign", ['assigned_to' => (string) $this->engineer->id])->assertOk();
        $this->assertSame([], $this->noticesOf($this->engineer));
        $this->callAs($this->owner, 'PUT', "/api/zena/rfis/{$id}", ['assigned_to' => (string) $this->pm->id])->assertOk();
        $this->callAs($this->owner, 'PUT', "/api/zena/rfis/{$id}", ['priority' => 'high'])->assertOk();
        $this->assertCount(2, $this->noticesOf($this->pm, 'rfi.assigned'));

        $this->callAs($this->pm, 'POST', '/api/zena/rfis', ['title' => 'HOI-DAM-ZB', 'subject' => 'HOI-DAM-ZB'] + $body)->assertCreated();
        $mine = (string) Rfi::query()->withoutGlobalScopes()->where('created_by', (string) $this->pm->id)->value('id');
        $this->callAs($this->owner, 'POST', "/api/zena/rfis/{$mine}/respond", ['response' => 'r', 'status' => 'answered'])->assertOk();
        $this->assertNoticeOpens($this->pm, 'rfi.answered', 'HOI-DAM-ZB');
    }

    public function test_people_who_left_are_not_told_and_a_failing_notice_does_not_fail_the_action(): void
    {
        $diary = $this->diary($this->engineer, ['status' => SiteDiary::STATUS_SUBMITTED]);
        \Illuminate\Support\Facades\DB::table('project_user_roles')->where('user_id', (string) $this->engineer->id)->update(['deleted_at' => now()]);
        $this->send($this->pm, "/operator/site-diaries/{$diary->id}/return", ['reason' => 'r'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->noticesOf($this->engineer));

        $this->member->forceFill(['is_active' => false])->save();
        $second = $this->diary($this->member, ['status' => SiteDiary::STATUS_SUBMITTED, 'diary_number' => 'NK-ZB-2', 'diary_date' => '2026-12-27']);
        $this->send($this->pm, "/operator/site-diaries/{$second->id}/approve")->assertSessionHasNoErrors();
        $this->assertSame([], $this->noticesOf($this->member));

        Notification::creating(static function (): void {
            throw new \RuntimeException('no notices today');
        });
        $third = $this->diary($this->pm, ['status' => SiteDiary::STATUS_SUBMITTED, 'diary_number' => 'NK-ZB-3', 'diary_date' => '2026-12-26']);
        $this->send($this->owner, "/operator/site-diaries/{$third->id}/approve")->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(SiteDiary::STATUS_APPROVED, $third->refresh()->status);
    }

    public function test_the_notices_that_existed_open_the_record(): void
    {
        $this->callAs($this->pm, 'POST', '/api/zena/tasks', [
            'project_id' => (string) $this->project->id, 'name' => 'VIEC-ZB', 'title' => 'VIEC-ZB', 'status' => 'pending', 'priority' => 'medium',
            'assignee_id' => (string) $this->engineer->id,
        ])->assertCreated();
        $this->assertNoticeOpens($this->engineer, 'zena.task.created', 'VIEC-ZB');
        $late = $this->task('VIEC-TRE-ZB');
        $late->forceFill(['assigned_to' => (string) $this->engineer->id, 'end_date' => now()->subDays(3), 'tags' => ['inspection-ncr-capa']])->save();
        $this->callAs($this->owner, 'POST', "/api/zena/tasks/{$late->id}/escalate-overdue")->assertOk();
        $this->assertNoticeOpens($this->engineer, 'zena.task.overdue_escalated', 'VIEC-TRE-ZB');

        $submittal = ['project_id' => (string) $this->project->id, 'title' => 'TRINH-ZB', 'description' => 'd', 'submittal_type' => 'shop_drawing'];
        $submittalId = (string) $this->callAs($this->owner, 'POST', '/api/zena/submittals', $submittal)->assertCreated()->json('data.id');
        $this->callAs($this->owner, 'POST', "/api/zena/submittals/{$submittalId}/submit")->assertOk();
        $this->assertNoticeOpens($this->pm, 'submittal_submitted', 'TRINH-ZB');

        $plan = QcPlan::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'title' => 'KH', 'description' => 'd',
            'status' => 'active', 'start_date' => '2026-12-01', 'end_date' => '2027-01-31', 'created_by' => (string) $this->pm->id,
        ]);
        $inspection = QcInspection::query()->create([
            'tenant_id' => (string) $this->a->id, 'qc_plan_id' => (string) $plan->id, 'title' => 'KT', 'description' => 'd', 'status' => 'in_progress',
            'inspection_date' => '2026-12-28', 'inspector_id' => (string) $this->pm->id,
        ]);
        $this->callAs($this->pm, 'POST', "/api/zena/inspections/{$inspection->id}/ncrs", ['title' => 'LOI-ZB', 'description' => 'd', 'assigned_to' => (string) $this->member->id])->assertCreated();
        $this->assertNoticeOpens($this->member, 'ncr.assigned', 'LOI-ZB');

        $change = \App\Models\ChangeRequest::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'title' => 'DOI-ZB', 'status' => 'draft',
            'impact_analysis' => 'Chậm hai ngày', // text, as the form stores it; the factory makes a list
            'requested_by' => (string) $this->pm->id, 'assigned_to' => (string) $this->pm->id,
        ]);
        $this->callAs($this->owner, 'POST', "/api/zena/change-requests/{$change->id}/submit")->assertOk();
        $this->assertNoticeOpens($this->pm, 'change_request.submitted', 'DOI-ZB');

        // An RFI escalated to a person who may open it, and to one who may not: the second notice has no destination.
        $this->addParticipant($this->project, $this->pm);
        $rfi = Rfi::factory()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'title' => 'RFI-ZB', 'status' => 'open', 'created_by' => (string) $this->owner->id]);
        $this->callAs($this->owner, 'POST', "/api/zena/rfis/{$rfi->id}/escalate", ['escalation_reason' => 'x', 'escalated_to' => (string) $this->pm->id])->assertOk();
        $this->assertSame("/operator/rfis/{$rfi->id}", Notification::query()->withoutGlobalScopes()->where('type', 'rfi_escalated')->value('link_url'));
        $this->assertNull(\App\Services\SiteWorkNotices::linkFor($this->engineer, $rfi));
    }

    public function test_the_api_keeps_an_instalment_the_treasury_follows(): void
    {
        $contract = Contract::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'code' => 'HD-ZB', 'title' => 'HĐ',
            'contract_type' => Contract::TYPE_CONSTRUCTION, 'currency' => 'VND', 'total_value' => 1000000,
        ]);
        $payment = ContractPayment::query()->create([
            'tenant_id' => (string) $this->a->id, 'contract_id' => (string) $contract->id, 'name' => 'Đợt 1', 'amount' => 1000,
            'status' => ContractPayment::STATUS_PAID, 'paid_at' => '2026-12-20',
        ]);
        $wallet = \App\Models\Treasury\TreasuryWallet::factory()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id]);
        $route = TreasuryPaymentRoute::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'total_allocated_amount' => 1000,
            'status' => TreasuryPaymentRoute::STATUS_PLANNED, 'linked_contract_payment_id' => (string) $payment->id, 'expected_destination_wallet_id' => (string) $wallet->id,
        ]);
        $uri = "/api/v1/contracts/{$contract->id}/payments/{$payment->id}";

        foreach ([['status' => 'planned'], ['amount' => 500], ['paid_at' => null]] as $change) {
            $this->callAs($this->owner, 'PUT', $uri, $change)->assertStatus(422);
        }
        $this->callAs($this->owner, 'DELETE', $uri)->assertStatus(422);
        $this->assertDatabaseHas('contract_payments', ['id' => (string) $payment->id, 'status' => 'paid', 'amount' => 1000]);
        $this->assertNotNull($payment->refresh()->paid_at);
        // What does not touch the money may still change, and so may everything once the route is cancelled.
        $this->callAs($this->owner, 'PUT', $uri, ['note' => 'GHI-CHU', 'status' => 'paid', 'amount' => 1000])->assertOk();
        $route->update(['status' => TreasuryPaymentRoute::STATUS_CANCELLED]);
        $this->callAs($this->owner, 'PUT', $uri, ['status' => 'planned', 'paid_at' => null])->assertOk();
        // Its cancelled route still refers to it; an instalment without one may go.
        $this->callAs($this->owner, 'DELETE', $uri)->assertStatus(422);
        $route->delete();
        $this->callAs($this->owner, 'DELETE', $uri)->assertOk();
    }
}
