<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Boq;
use App\Models\BoqLineItem;
use App\Models\Contract;
use App\Models\ContractExpense;
use App\Models\PaymentCertificate;
use App\Models\PaymentCertificateLine;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\Treasury\TreasuryFinancialDocument;
use App\Models\Treasury\TreasuryFinancialParty;
use App\Models\Treasury\TreasuryWallet;
use App\Models\User;
use App\Services\Treasury\TreasuryExpenseService;
use App\Services\Treasury\TreasuryPostingService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18ze — OWN-2026-024 S0.51: quantities and costs that certificates or the treasury use are not deleted.
 *
 * Contract: the addresses that delete a bill of quantities, one of its lines or an expense refuse with a reason and change nothing.
 * Deleting an entire project is not covered here.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zeS51UsedQuantityAndCostDeletionTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const TABLES = ['boqs', 'boq_line_items', 'payment_certificates', 'payment_certificate_lines', 'contract_expenses', 'treasury_financial_documents', 'treasury_cost_settlement_allocations'];

    private Tenant $a;

    private User $owner;

    private Project $project;

    private Contract $contract;

    private Boq $boq;

    private BoqLineItem $used;

    private BoqLineItem $free;

    private ContractExpense $cost;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZE');
        $tenant = ['tenant_id' => (string) $this->a->id];
        $in = $tenant + ['project_id' => (string) $this->project->id];
        $this->contract = Contract::query()->create($in + ['code' => 'HD-ZE', 'title' => 'HD-ZE', 'contract_type' => Contract::TYPE_CONSTRUCTION, 'currency' => 'VND', 'total_value' => 2000]);
        $this->boq = Boq::query()->create($in + ['contract_id' => (string) $this->contract->id, 'code' => 'BOQ-ZE', 'name' => 'BOQ']);
        $line = $tenant + ['boq_id' => (string) $this->boq->id, 'unit' => 'm3', 'quantity' => 10, 'unit_price' => 100];
        $this->used = BoqLineItem::query()->create($line + ['code' => 'A1', 'name' => 'Móng']);
        $this->free = BoqLineItem::query()->create($line + ['code' => 'A2', 'name' => 'Cột']);
        $this->cost = ContractExpense::query()->create($tenant + ['contract_id' => (string) $this->contract->id, 'expense_date' => '2026-12-01', 'amount' => 500, 'category' => 'labor', 'description' => 'Tổ nề', 'recorded_by' => (string) $this->owner->id]);
    }

    private function certify(string $status): void
    {
        $certificate = PaymentCertificate::factory()->create(['tenant_id' => (string) $this->a->id, 'contract_id' => (string) $this->contract->id, 'status' => $status]);
        PaymentCertificateLine::query()->create([
            'tenant_id' => (string) $this->a->id, 'payment_certificate_id' => (string) $certificate->id, 'boq_line_item_id' => (string) $this->used->id,
            'qty_this_period' => 2, 'unit_price_snapshot' => 100, 'amount_this_period' => 200,
        ]);
    }

    /** A treasury expense that pays $this->cost and names the used BOQ line. */
    private function treasuryDraft(bool $approve = false): void
    {
        $tenant = ['tenant_id' => (string) $this->a->id];
        $investor = TreasuryFinancialParty::factory()->create($tenant + ['party_type' => 'investor']);
        $payee = TreasuryFinancialParty::factory()->create($tenant + ['party_type' => 'labour']);
        $wallet = TreasuryWallet::factory()->create($tenant + ['project_id' => (string) $this->project->id]);
        app(TreasuryPostingService::class)->declareFunding($this->project, $this->owner, [
            'document_type' => 'funding', 'source_party_id' => (string) $investor->id, 'destination_wallet_id' => (string) $wallet->id, 'amount' => '10000', 'transaction_date' => '2026-12-01',
        ]);
        $expenses = app(TreasuryExpenseService::class);
        $draft = $expenses->createDraft($this->project, $this->owner, [
            'source_wallet_id' => (string) $wallet->id, 'destination_party_id' => (string) $payee->id, 'amount' => '500', 'transaction_date' => '2026-12-02', 'boq_line_item_id' => (string) $this->used->id,
            'allocations' => [['cost_source_type' => TreasuryExpenseService::COST_CONTRACT_EXPENSE, 'cost_source_id' => (string) $this->cost->id, 'amount' => '500']],
        ]);
        if ($approve) {
            $expenses->submit($this->project, $this->owner, $draft);
            $expenses->approve($this->project, $this->owner, $draft->refresh());
        }
    }

    private function page(string $name, string $record): TestResponse
    {
        return $this->actingAs($this->owner)->withSession(['_token' => 'ze'])->from(route('operator.contracts.show', (string) $this->contract->id, false))
            ->post(route($name, [(string) $this->contract->id, $record], false), ['_token' => 'ze']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function uses(): array
    {
        return [
            'draft certificate' => [PaymentCertificate::STATUS_DRAFT, 'chứng chỉ thanh toán'],
            'approved certificate' => [PaymentCertificate::STATUS_APPROVED, 'chứng chỉ thanh toán'],
            'treasury expense' => ['treasury', 'chứng từ ở Ngân quỹ'],
            'both' => ['both', 'chứng chỉ thanh toán và chứng từ ở Ngân quỹ'],
        ];
    }

    #[DataProvider('uses')]
    public function test_a_quantity_in_use_is_kept(string $use, string $named): void
    {
        if ($use !== 'treasury') {
            $this->certify($use === 'both' ? PaymentCertificate::STATUS_DRAFT : $use);
        }
        if (in_array($use, ['treasury', 'both'], true)) {
            $this->treasuryDraft();
        }
        $before = $this->snapshotTables(...self::TABLES);

        $line = ['boq' => (string) $this->boq->id, 'lineItem' => (string) $this->used->id];
        $this->assertSame(
            "Bảng khối lượng đã dùng trong {$named} nên không xóa được.",
            $this->callAs($this->owner, 'DELETE', route('api.zena.boqs.destroy', (string) $this->boq->id, false))->assertStatus(422)->json('error.details.data.boq.0'),
        );
        $this->assertSame(
            "Dòng khối lượng đã dùng trong {$named} nên không xóa được.",
            $this->callAs($this->owner, 'DELETE', route('api.zena.boqs.line-items.destroy', $line, false))->assertStatus(422)->json('error.details.data.line_item.0'),
        );
        $message = $use === PaymentCertificate::STATUS_APPROVED ? 'Bảng khối lượng đã khóa (đã có chứng chỉ được duyệt).' : "Dòng khối lượng đã dùng trong {$named} nên không xóa được.";
        $this->page('operator.contracts.boq-lines.delete', (string) $this->used->id)
            ->assertRedirect(route('operator.contracts.show', (string) $this->contract->id))->assertSessionHasErrors(['boq' => $message]);
        $this->assertSame($before, $this->snapshotTables(...self::TABLES));

        // A line nobody used may go as before.
        $this->callAs($this->owner, 'DELETE', route('api.zena.boqs.line-items.destroy', ['lineItem' => (string) $this->free->id] + $line, false))->assertOk();
        $this->assertSame([(string) $this->used->id], BoqLineItem::query()->withoutGlobalScopes()->pluck('id')->all());
    }

    public function test_a_quantity_not_in_use_is_deleted_as_before(): void
    {
        $this->page('operator.contracts.boq-lines.delete', (string) $this->free->id)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->callAs($this->owner, 'DELETE', route('api.zena.boqs.destroy', (string) $this->boq->id, false))->assertOk();
        $this->assertSame([0, 0], [DB::table('boqs')->count(), DB::table('boq_line_items')->count()]);
    }

    public function test_only_the_records_of_the_named_bill_and_contract_count(): void
    {
        $in = ['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id];
        $other = Contract::query()->create($in + ['code' => 'HD-ZE-2', 'title' => 'HD-ZE-2', 'contract_type' => Contract::TYPE_CONSTRUCTION, 'currency' => 'VND', 'total_value' => 2000]);
        $bill = Boq::query()->create($in + ['contract_id' => (string) $other->id, 'code' => 'BOQ-ZE-2', 'name' => 'BOQ 2']);
        BoqLineItem::query()->create(['tenant_id' => (string) $this->a->id, 'boq_id' => (string) $bill->id, 'unit' => 'm3', 'quantity' => 1, 'code' => 'B1', 'name' => 'Mái']);
        $before = $this->snapshotTables(...self::TABLES);

        // Not through the page of another contract.
        foreach (['operator.contracts.boq-lines.delete' => $this->free, 'operator.contracts.expenses.delete' => $this->cost] as $name => $record) {
            $this->actingAs($this->owner)->withSession(['_token' => 'ze'])
                ->post(route($name, [(string) $other->id, (string) $record->getKey()], false), ['_token' => 'ze'])->assertNotFound();
        }
        $this->assertSame($before, $this->snapshotTables(...self::TABLES));

        // A certificate on the first bill does not keep the second.
        $this->certify(PaymentCertificate::STATUS_APPROVED);
        $this->callAs($this->owner, 'DELETE', route('api.zena.boqs.destroy', (string) $bill->id, false))->assertOk();
        $this->assertSame([(string) $this->boq->id], Boq::query()->withoutGlobalScopes()->pluck('id')->all());
        $this->assertSame([2, 1], [DB::table('boq_line_items')->count(), DB::table('payment_certificate_lines')->count()]);
    }

    public function test_a_cost_paid_by_the_treasury_is_kept_with_a_reason(): void
    {
        $this->treasuryDraft(approve: true);
        $this->assertSame(TreasuryFinancialDocument::STATUS_POSTED_UNRECONCILED, TreasuryFinancialDocument::query()->where('document_type', 'expense')->sole()->status);
        $before = $this->snapshotTables(...self::TABLES);

        $this->page('operator.contracts.expenses.delete', (string) $this->cost->id)
            ->assertRedirect(route('operator.contracts.show', (string) $this->contract->id))
            ->assertSessionHasErrors(['expense' => 'Chi phí này đã gắn với chứng từ ở Ngân quỹ nên không xóa được.']);
        $this->assertSame($before, $this->snapshotTables(...self::TABLES));
        $this->actingAs($this->owner)->get(route('operator.contracts.show', (string) $this->contract->id, false))->assertOk()->assertSee('Chi phí này đã gắn với chứng từ ở Ngân quỹ');
    }

    public function test_a_cost_the_treasury_did_not_pay_is_deleted_as_before(): void
    {
        $this->page('operator.contracts.expenses.delete', (string) $this->cost->id)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(0, DB::table('contract_expenses')->count());
    }

    /**
     * What is read before a lock is waited for can be out of date. The contract comes first, as when a certificate is saved.
     * SQLite has no row locks; the MySQL run also checks that the reads take them.
     */
    public function test_use_is_checked_under_the_locks(): void
    {
        $seen = new \ArrayObject();
        Event::listen(TransactionBeginning::class, static fn () => $seen->append('BEGIN'));
        Event::listen(TransactionCommitted::class, static fn () => $seen->append('COMMIT'));
        DB::listen(static fn (QueryExecuted $query) => $seen->append(str_replace(['`', '"'], '', $query->sql)));
        $lock = '[^\n]*' . (DB::connection()->getDriverName() === 'mysql' ? ' for update' : '') . '\n';
        $checks = 'select exists\(select \* from payment_certificate_lines [^\n]*\nselect exists\(select \* from treasury_financial_documents [^\n]*\n';

        $this->callAs($this->owner, 'DELETE', route('api.zena.boqs.line-items.destroy', ['boq' => (string) $this->boq->id, 'lineItem' => (string) $this->free->id], false))->assertOk();
        $lines = 'select id from contracts ' . $lock . 'select id from boqs ' . $lock . 'select id from boq_line_items ' . $lock . $checks;
        $this->assertMatchesRegularExpression('/^BEGIN\n' . $lines . 'delete from boq_line_items [^\n]*\nCOMMIT$/m', implode("\n", $seen->getArrayCopy()));

        $seen->exchangeArray([]);
        $this->callAs($this->owner, 'DELETE', route('api.zena.boqs.destroy', (string) $this->boq->id, false))->assertOk();
        $this->assertMatchesRegularExpression('/^BEGIN\n' . $lines . 'delete from boqs [^\n]*\nCOMMIT$/m', implode("\n", $seen->getArrayCopy()));

        $seen->exchangeArray([]);
        $this->page('operator.contracts.expenses.delete', (string) $this->cost->id)->assertSessionHas('success');
        $this->assertMatchesRegularExpression(
            '/^BEGIN\nselect \* from contract_expenses ' . $lock . 'select exists\(select \* from treasury_cost_settlement_allocations [^\n]*\ndelete from contract_expenses [^\n]*\nCOMMIT$/m',
            implode("\n", $seen->getArrayCopy()),
        );
    }
}
