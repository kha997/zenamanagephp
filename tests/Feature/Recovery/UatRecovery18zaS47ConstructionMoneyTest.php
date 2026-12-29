<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Boq;
use App\Models\BoqLineItem;
use App\Models\ChangeRequest;
use App\Models\Contract;
use App\Models\ContractPayment;
use App\Models\PaymentCertificate;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\Treasury\TreasuryPaymentRoute;
use App\Models\User;
use App\Support\SiteTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 18za — OWN-2026-024 S0.47: the money of a construction project is stored as it was typed.
 *
 * Contract: a change request keeps its cost, days, reason and alternatives; the quantities of a certificate can be typed on its
 * page, sent only once saved, and approved only with an amount; a contract can be put in force and an instalment marked as
 * received from the contract page.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zaS47ConstructionMoneyTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private Tenant $a;

    private User $owner;

    private User $pm;

    private Project $project;

    private Contract $contract;

    private BoqLineItem $line;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->project = Project::factory()->create(['tenant_id' => (string) $this->a->id, 'pm_id' => (string) $this->pm->id]);
        $this->contract = $this->contractOf($this->a, $this->project, 'HD-ZA');
        $boq = Boq::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id,
            'contract_id' => (string) $this->contract->id, 'code' => 'BOQ-ZA', 'name' => 'BOQ',
        ]);
        $this->line = BoqLineItem::query()->create([
            'tenant_id' => (string) $this->a->id, 'boq_id' => (string) $boq->id, 'code' => 'M01', 'name' => 'Bê tông móng',
            'quantity' => 50, 'unit' => 'm3', 'unit_price' => 2000000,
        ]);
    }

    private function contractOf(Tenant $tenant, Project $project, string $code): Contract
    {
        return Contract::query()->create([
            'tenant_id' => (string) $tenant->id, 'project_id' => (string) $project->id, 'code' => $code, 'title' => 'HĐ',
            'contract_type' => Contract::TYPE_CONSTRUCTION, 'currency' => 'VND', 'total_value' => 1000000000,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function send(User $as, string $uri, array $body = []): TestResponse
    {
        return $this->actingAs($as)->withSession(['_token' => 'za'])->post($uri, $body + ['_token' => 'za']);
    }

    private function certificate(): PaymentCertificate
    {
        return PaymentCertificate::query()->create([
            'tenant_id' => (string) $this->a->id, 'contract_id' => (string) $this->contract->id, 'period_no' => 1,
            'period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'status' => PaymentCertificate::STATUS_DRAFT,
        ]);
    }

    private function certUri(PaymentCertificate $certificate, string $action = ''): string
    {
        return "/operator/contracts/{$this->contract->id}/certificates/{$certificate->id}" . ($action === '' ? '' : "/{$action}");
    }

    /** @return array<string, float|int|string> the fields a browser would send with the form that holds the quantities */
    private function fieldsOnPage(PaymentCertificate $certificate): array
    {
        $html = (string) $this->actingAs($this->owner)->get($this->certUri($certificate))->assertOk()->getContent();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new \DOMXPath($dom);
        $fields = [];
        foreach ($xpath->query('//form[@id="certificate-form"]//input[@name] | //input[@form="certificate-form"][@name]') ?: [] as $input) {
            if ($input instanceof \DOMElement && $input->getAttribute('name') !== '_token') {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }

        return $fields;
    }

    /** @param array<string, float|int|string> $typed */
    private function typeAndSend(PaymentCertificate $certificate, string $action, array $typed = []): TestResponse
    {
        $fields = $typed + $this->fieldsOnPage($certificate);
        parse_str(http_build_query($fields), $body);

        return $this->send($this->owner, $this->certUri($certificate, $action), $body);
    }

    private function qtyField(): string
    {
        return "lines[{$this->line->id}]";
    }

    /** @return array<string, mixed> */
    private function changeRequestBody(): array
    {
        return [
            'project_id' => (string) $this->project->id, 'title' => 'Bể nước ngầm', 'description' => 'd', 'change_type' => 'scope',
            'impact_analysis' => 'i', 'priority' => 'medium', 'cost_impact' => '80000000', 'schedule_impact_days' => '7',
            'justification' => 'LY-DO-ZA', 'alternatives_considered' => 'PHUONG-AN-ZA',
        ];
    }

    // ---- change requests

    public function test_a_change_request_keeps_what_was_typed_and_shows_it(): void
    {
        $this->send($this->pm, '/operator/change-requests', $this->changeRequestBody())->assertSessionHas('success');

        $cr = ChangeRequest::query()->firstOrFail();
        $this->assertDatabaseHas('change_requests', [
            'id' => (string) $cr->id, 'impact_cost' => 80000000, 'impact_days' => 7, 'justification' => 'LY-DO-ZA',
            'alternatives_considered' => 'PHUONG-AN-ZA',
        ]);
        $this->actingAs($this->pm)->get("/operator/change-requests/{$cr->id}")->assertOk()
            ->assertSee('80,000,000')->assertSee('7 ngày')->assertSee('LY-DO-ZA')->assertSee('PHUONG-AN-ZA');
        $this->actingAs($this->pm)->get('/operator/change-requests')->assertOk()->assertSee('80,000,000');
    }

    public function test_the_amounts_may_be_left_out_and_absurd_ones_are_refused(): void
    {
        $body = $this->changeRequestBody();
        unset($body['cost_impact'], $body['schedule_impact_days'], $body['alternatives_considered']);
        $this->send($this->pm, '/operator/change-requests', $body)->assertSessionHas('success');
        $this->assertDatabaseHas('change_requests', ['impact_cost' => 0, 'impact_days' => 0, 'alternatives_considered' => null]);

        $this->send($this->pm, '/operator/change-requests', ['cost_impact' => '1e20'] + $this->changeRequestBody())->assertSessionHasErrors('cost_impact');
        $this->send($this->pm, '/operator/change-requests', ['schedule_impact_days' => '99999999999'] + $this->changeRequestBody())
            ->assertSessionHasErrors('schedule_impact_days');
        $this->assertSame(1, ChangeRequest::query()->count());
    }

    public function test_the_api_changes_the_amounts_and_the_approval_keeps_its_figures(): void
    {
        $this->send($this->pm, '/operator/change-requests', $this->changeRequestBody())->assertSessionHas('success');
        $id = (string) ChangeRequest::query()->value('id');
        \Laravel\Sanctum\Sanctum::actingAs($this->owner);
        $headers = ['X-Tenant-ID' => (string) $this->a->id];

        $this->putJson("/api/zena/change-requests/{$id}", ['cost_impact' => 60000000, 'schedule_impact_days' => 4, 'justification' => 'MOI'], $headers)->assertOk();
        $this->assertDatabaseHas('change_requests', ['id' => $id, 'impact_cost' => 60000000, 'impact_days' => 4, 'justification' => 'MOI']);

        $this->postJson("/api/zena/change-requests/{$id}/submit", [], $headers)->assertOk();
        $this->postJson("/api/zena/change-requests/{$id}/approve", ['approved_cost' => 55000000, 'approved_schedule_days' => 3, 'approval_comments' => 'Y-KIEN-ZA'], $headers)->assertOk();
        $this->assertDatabaseHas('change_requests', ['id' => $id, 'approved_cost' => 55000000, 'approved_schedule_days' => 3, 'approval_notes' => 'Y-KIEN-ZA']);
        $this->actingAs($this->pm)->get("/operator/change-requests/{$id}")->assertOk()
            ->assertSee('Y-KIEN-ZA')->assertSee('55,000,000')->assertSee('3 ngày');
    }

    public function test_the_days_of_an_approval_are_counted_once_in_the_baseline(): void
    {
        $this->addParticipant($this->project, $this->owner);
        $headers = ['X-Tenant-ID' => (string) $this->a->id];
        // Days given at the approval move the project's end; without them the days asked for go to the baseline only.
        foreach ([[['approved_schedule_days' => 3], '2027-01-04', '2027-01-04'], [[], '2027-01-01', '2027-01-08']] as [$approval, $projectEnd, $baselineEnd]) {
            $this->project->update(['start_date' => '2026-12-01', 'end_date' => '2027-01-01']);
            $this->send($this->pm, '/operator/change-requests', $this->changeRequestBody())->assertSessionHas('success');
            $id = (string) ChangeRequest::query()->where('status', 'draft')->value('id');
            \Laravel\Sanctum\Sanctum::actingAs($this->owner);
            $this->postJson("/api/zena/change-requests/{$id}/submit", [], $headers)->assertOk();
            $this->postJson("/api/zena/change-requests/{$id}/approve", $approval, $headers)->assertOk();
            $this->postJson("/api/zena/change-requests/{$id}/apply", [], $headers)->assertOk();
            $this->assertSame($projectEnd, $this->project->refresh()->end_date?->toDateString());
            $baseline = \App\Models\Baseline::query()->where('linked_contract_id', $id)->firstOrFail();
            $this->assertSame($baselineEnd, \Carbon\Carbon::parse($baseline->end_date)->toDateString());
        }
    }

    // ---- certificates

    public function test_quantities_typed_on_the_page_are_stored_and_paid(): void
    {
        $cert = $this->certificate();
        $this->assertArrayHasKey($this->qtyField(), $this->fieldsOnPage($cert));

        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '12.5'])->assertSessionHasNoErrors();
        $this->assertSame(25000000.0, $cert->refresh()->total_this_period);
        $this->assertSame('12.5', (string) $this->fieldsOnPage($cert)[$this->qtyField()]);

        $this->typeAndSend($cert, 'submit')->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->get($this->certUri($cert))->assertOk()->assertSee('12,5');
        $this->send($this->owner, $this->certUri($cert, 'approve'))->assertSessionHasNoErrors();
        $this->assertSame(PaymentCertificate::STATUS_APPROVED, $cert->refresh()->status);
        $this->assertDatabaseHas('contract_payments', ['contract_id' => (string) $this->contract->id, 'amount' => 25000000]);
    }

    public function test_quantities_typed_but_not_saved_are_not_sent(): void
    {
        $cert = $this->certificate();
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '10']);

        $this->typeAndSend($cert, 'submit', [$this->qtyField() => '20'])->assertSessionHasErrors('lines');
        $this->assertSame(PaymentCertificate::STATUS_DRAFT, $cert->refresh()->status);
        $this->assertSame(20000000.0, $cert->total_this_period);
        // What was typed is still in the cell, and the reason is on the page.
        $this->actingAs($this->owner)->withSession(['_old_input' => ['lines' => [(string) $this->line->id => '20']]])
            ->get($this->certUri($cert))->assertOk()->assertSee('value="20"', false);
    }

    public function test_an_empty_certificate_is_not_sent_from_its_page_nor_approved(): void
    {
        $cert = $this->certificate();
        $this->typeAndSend($cert, 'submit')->assertSessionHasErrors('lines');
        $this->assertSame(PaymentCertificate::STATUS_DRAFT, $cert->refresh()->status);

        $cert->update(['status' => PaymentCertificate::STATUS_SUBMITTED]);
        $this->send($this->owner, $this->certUri($cert, 'approve'))->assertSessionHasErrors('status');
        $this->assertSame(0, ContractPayment::query()->count());

        $this->send($this->pm, $this->certUri($cert, 'return'));
        $this->assertSame(PaymentCertificate::STATUS_SUBMITTED, $cert->refresh()->status);
        $this->send($this->owner, $this->certUri($cert, 'return'))->assertSessionHasNoErrors();
        $this->assertSame(PaymentCertificate::STATUS_DRAFT, $cert->refresh()->status);
        $this->assertDatabaseHas('event_records', ['event_key' => 'payment_certificate.returned', 'aggregate_id' => (string) $cert->id]);
        $this->send($this->owner, $this->certUri($cert, 'return'))->assertSessionHasErrors('status');
    }

    /** @param array<string, mixed> $values what another request writes right after this one has read the certificate */
    private function changeAfterFirstRead(PaymentCertificate $certificate, array $values): void
    {
        $done = false;
        PaymentCertificate::retrieved(function () use (&$done, $certificate, $values): void {
            if (!$done) {
                $done = true;
                \Illuminate\Support\Facades\DB::table('payment_certificates')->where('id', (string) $certificate->id)->update($values);
            }
        });
    }

    public function test_a_late_submit_does_not_reopen_an_approved_certificate(): void
    {
        $cert = $this->certificate();
        $this->changeAfterFirstRead($cert, ['status' => PaymentCertificate::STATUS_APPROVED]);
        $this->send($this->owner, $this->certUri($cert, 'submit'))->assertSessionHasErrors('status');
        $this->assertSame(PaymentCertificate::STATUS_APPROVED, $cert->refresh()->status);
    }

    public function test_an_overlapping_save_leaves_the_total_of_its_own_lines(): void
    {
        $cert = $this->certificate();
        $body = ['lines' => [(string) $this->line->id => '10']];
        $this->send($this->owner, $this->certUri($cert, 'lines'), $body);
        $this->changeAfterFirstRead($cert, ['total_this_period' => 40000000, 'net_payable' => 40000000]);
        $this->send($this->owner, $this->certUri($cert, 'lines'), $body)->assertSessionHasNoErrors();
        $this->assertSame(20000000.0, $cert->refresh()->total_this_period);
        $this->assertSame(20000000.0, $cert->net_payable);
    }

    public function test_a_suggested_deduction_follows_the_settings_of_the_contract(): void
    {
        $cert = $this->certificate();
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '10']);
        $this->contract->update(['advance_amount' => 100000000, 'advance_recovery_percent' => 10]);
        // The page shows the new suggestion, which was not saved yet.
        $this->typeAndSend($cert, 'submit')->assertSessionHasErrors('lines');
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '20', 'advance_deduction' => '4000000', 'advance_deduction_shown' => '4000000']);
        $this->assertSame(4000000.0, $cert->refresh()->advance_deduction);
        $this->contract->update(['advance_recovery_percent' => 20]);
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '30']);
        $this->assertSame(12000000.0, $cert->refresh()->advance_deduction);
    }

    public function test_bad_quantities_and_lines_of_another_boq_are_refused(): void
    {
        $cert = $this->certificate();
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '10']);
        foreach (['abc', '-1', '1e20'] as $bad) {
            $this->typeAndSend($cert, 'lines', [$this->qtyField() => $bad])->assertSessionHasErrors();
            $this->assertSame(20000000.0, $cert->refresh()->total_this_period, $bad);
        }

        $other = Boq::query()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'code' => 'B2', 'name' => 'B2']);
        $foreign = BoqLineItem::query()->create([
            'tenant_id' => (string) $this->a->id, 'boq_id' => (string) $other->id, 'code' => 'X', 'name' => 'X', 'quantity' => 1, 'unit' => 'm', 'unit_price' => 5,
        ]);
        $this->send($this->owner, $this->certUri($cert, 'lines'), ['lines' => [(string) $this->line->id => 1, (string) $foreign->id => 1]]);
        $this->assertSame(2000000.0, $cert->refresh()->total_this_period);
    }

    public function test_the_advance_deduction_follows_the_quantities_until_someone_types_one(): void
    {
        $this->contract->update(['advance_amount' => 100000000, 'advance_recovery_percent' => 10]);
        $cert = $this->certificate();
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '10']);
        $this->assertSame(2000000.0, $cert->refresh()->advance_deduction);
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '20']);
        $this->assertSame(4000000.0, $cert->refresh()->advance_deduction);

        // Typed by hand, zero included: kept when the quantities change and by the approval.
        $this->typeAndSend($cert, 'lines', ['advance_deduction' => '0']);
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '30']);
        $this->assertSame(0.0, $cert->refresh()->advance_deduction);
        $this->typeAndSend($cert, 'submit', ['advance_deduction' => '1'])->assertSessionHasErrors('lines');
        // The refused figure is still in the cell; the saved one is typed again.
        $this->typeAndSend($cert, 'submit', ['advance_deduction' => '0'])->assertSessionHasNoErrors();
        $this->send($this->owner, $this->certUri($cert, 'approve'))->assertSessionHasNoErrors();
        $this->assertSame(60000000.0, $cert->refresh()->net_payable);
        $this->assertDatabaseHas('contract_payments', ['amount' => 60000000]);
    }

    public function test_a_page_opened_before_the_settings_changed_neither_sends_nor_fixes_the_former_suggestion(): void
    {
        $this->contract->update(['advance_amount' => 100000000, 'advance_recovery_percent' => 10]);
        $cert = $this->certificate();
        $this->typeAndSend($cert, 'lines', [$this->qtyField() => '10']);
        $old = $this->fieldsOnPage($cert);
        $this->contract->update(['advance_recovery_percent' => 20]);

        $this->typeAndSend($cert, 'submit', $old)->assertSessionHasErrors('lines');
        $this->assertSame(PaymentCertificate::STATUS_DRAFT, $cert->refresh()->status);
        // The refused page comes back with what it sent; saving it takes today's suggestion.
        $this->typeAndSend($cert, 'lines')->assertSessionHasNoErrors();
        $this->assertSame(4000000.0, $cert->refresh()->advance_deduction);
        $this->assertFalse($cert->advance_deduction_manual);
        $this->typeAndSend($cert, 'submit')->assertSessionHasNoErrors();
        $this->assertSame(PaymentCertificate::STATUS_SUBMITTED, $cert->refresh()->status);
    }

    // ---- contract and instalments

    public function test_a_draft_contract_is_put_in_force_once(): void
    {
        $uri = "/operator/contracts/{$this->contract->id}";
        $this->actingAs($this->owner)->get($uri)->assertOk()->assertSee("{$uri}/activate", false);
        $this->send($this->pm, "{$uri}/activate");
        $this->assertSame(Contract::STATUS_DRAFT, $this->contract->refresh()->status);

        $this->send($this->owner, "{$uri}/activate")->assertSessionHasNoErrors();
        $this->assertSame(Contract::STATUS_ACTIVE, $this->contract->refresh()->status);
        $this->assertDatabaseHas('event_records', ['event_key' => 'contract.activated', 'aggregate_id' => (string) $this->contract->id]);
        $this->actingAs($this->owner)->get($uri)->assertOk()->assertDontSee("{$uri}/activate", false);

        $this->contract->update(['status' => Contract::STATUS_CANCELLED]);
        $this->send($this->owner, "{$uri}/activate")->assertSessionHasErrors('status');
        $this->assertSame(Contract::STATUS_CANCELLED, $this->contract->refresh()->status);
    }

    private function payment(Contract $contract): ContractPayment
    {
        return ContractPayment::query()->create(['tenant_id' => (string) $contract->tenant_id, 'contract_id' => (string) $contract->id, 'name' => 'Đợt 1', 'amount' => 25000000]);
    }

    public function test_an_instalment_is_marked_as_received_and_the_mark_can_be_taken_back(): void
    {
        $payment = $this->payment($this->contract);
        $uri = "/operator/contracts/{$this->contract->id}/payments/{$payment->id}";
        $today = SiteTime::today()->toDateString();
        $this->actingAs($this->owner)->get("/operator/contracts/{$this->contract->id}")->assertOk()->assertSee("{$uri}/paid", false);

        $this->send($this->owner, "{$uri}/paid", ['paid_at' => SiteTime::today()->addDay()->toDateString()])->assertSessionHasErrors('paid_at');
        $this->send($this->owner, "{$uri}/paid")->assertSessionHasErrors('paid_at');
        $this->send($this->pm, "{$uri}/paid", ['paid_at' => $today]);
        $this->assertSame(ContractPayment::STATUS_PLANNED, $payment->refresh()->status);

        $this->send($this->owner, "{$uri}/paid", ['paid_at' => $today])->assertSessionHasNoErrors();
        $this->assertSame(ContractPayment::STATUS_PAID, $payment->refresh()->status);
        $this->assertSame($today, $payment->paid_at?->toDateString());
        $this->assertDatabaseHas('event_records', ['event_key' => 'contract_payment.paid', 'aggregate_id' => (string) $payment->id]);
        $this->send($this->owner, "{$uri}/paid", ['paid_at' => '2026-01-01'])->assertSessionHasErrors('payment');
        $this->assertSame($today, $payment->refresh()->paid_at?->toDateString());

        $this->send($this->owner, "{$uri}/unpaid")->assertSessionHasNoErrors();
        $this->assertSame(ContractPayment::STATUS_PLANNED, $payment->refresh()->status);
        $this->assertNull($payment->paid_at);
        $this->assertDatabaseHas('event_records', ['event_key' => 'contract_payment.unpaid', 'aggregate_id' => (string) $payment->id]);
    }

    public function test_money_already_followed_in_the_treasury_keeps_its_mark(): void
    {
        $payment = $this->payment($this->contract);
        $payment->update(['status' => ContractPayment::STATUS_PAID, 'paid_at' => '2026-12-20']);
        $wallet = \App\Models\Treasury\TreasuryWallet::factory()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id]);
        $route = TreasuryPaymentRoute::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'total_allocated_amount' => 25000000,
            'status' => TreasuryPaymentRoute::STATUS_PLANNED, 'linked_contract_payment_id' => (string) $payment->id, 'expected_destination_wallet_id' => (string) $wallet->id,
        ]);
        $uri = "/operator/contracts/{$this->contract->id}/payments/{$payment->id}/unpaid";

        $this->send($this->owner, $uri)->assertSessionHasErrors('payment');
        $this->assertSame(ContractPayment::STATUS_PAID, $payment->refresh()->status);
        $route->update(['status' => TreasuryPaymentRoute::STATUS_CANCELLED]);
        $this->send($this->owner, $uri)->assertSessionHasNoErrors();
        $this->assertSame(ContractPayment::STATUS_PLANNED, $payment->refresh()->status);
    }

    public function test_another_company_and_another_contract_are_out_of_reach(): void
    {
        $b = Tenant::factory()->create();
        $foreign = $this->contractOf($b, Project::factory()->create(['tenant_id' => (string) $b->id]), 'HD-B');
        $foreignPayment = $this->payment($foreign);
        $paid = ['paid_at' => SiteTime::today()->toDateString()];

        $this->send($this->owner, "/operator/contracts/{$foreign->id}/activate")->assertNotFound();
        $this->send($this->owner, "/operator/contracts/{$foreign->id}/payments/{$foreignPayment->id}/paid", $paid)->assertNotFound();
        $this->send($this->owner, "/operator/contracts/{$this->contract->id}/payments/{$foreignPayment->id}/paid", $paid)->assertNotFound();
        $this->assertDatabaseHas('contracts', ['id' => (string) $foreign->id, 'status' => 'draft']);
        $this->assertDatabaseHas('contract_payments', ['id' => (string) $foreignPayment->id, 'status' => 'planned']);
    }
}
