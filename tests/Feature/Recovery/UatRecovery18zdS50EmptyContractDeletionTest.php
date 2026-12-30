<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Boq;
use App\Models\Contract;
use App\Models\ContractExpense;
use App\Models\ContractPayment;
use App\Models\MaterialReceipt;
use App\Models\PaymentCertificate;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\Treasury\TreasuryFinancialDocument;
use App\Models\Treasury\TreasuryFinancialParty;
use App\Models\Treasury\TreasuryWallet;
use App\Models\User;
use App\Services\Treasury\TreasuryExpenseService;
use App\Services\Treasury\TreasuryPostingService;
use App\Services\Treasury\TreasuryRuleViolation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zd — OWN-2026-024 S0.50: only a contract nothing was recorded on is deleted (Owner decision, 2026-12-30).
 *
 * Contract: instalments, expenses, certificates, bills of quantities and material receipts each keep it, and nothing changes;
 * and nothing is added to a contract that was deleted meanwhile.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zdS50EmptyContractDeletionTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const TABLES = ['contracts', 'contract_payments', 'contract_expenses', 'payment_certificates', 'boqs', 'boq_line_items', 'material_receipts'];

    private Tenant $a;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZD');
    }

    private function contract(string $code): Contract
    {
        return Contract::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'code' => $code, 'title' => $code,
            'contract_type' => Contract::TYPE_CONSTRUCTION, 'currency' => 'VND', 'total_value' => 2000,
        ]);
    }

    private function record(string $kind, Contract $contract): void
    {
        $of = ['tenant_id' => (string) $this->a->id, 'contract_id' => (string) $contract->id];
        $in = $of + ['project_id' => (string) $this->project->id];
        match ($kind) {
            'đợt thu' => ContractPayment::query()->create($of + ['name' => 'Đợt 1', 'amount' => 1000]),
            'chi phí' => ContractExpense::query()->create($of + ['expense_date' => '2026-12-01', 'amount' => 500, 'category' => 'misc', 'description' => 'Xe', 'recorded_by' => (string) $this->owner->id]),
            'chứng chỉ thanh toán' => PaymentCertificate::factory()->create($of + ['status' => PaymentCertificate::STATUS_APPROVED]),
            'bảng khối lượng' => Boq::query()->create($in + ['code' => 'BOQ-ZD', 'name' => 'BOQ']),
            'phiếu nhập vật tư' => MaterialReceipt::query()->create($in + ['receipt_number' => 'PN-ZD', 'receipt_date' => '2026-12-01']),
        };
    }

    /** @return array<string, array{0: string}> */
    public static function kinds(): array
    {
        return ['instalment' => ['đợt thu'], 'expense' => ['chi phí'], 'certificate' => ['chứng chỉ thanh toán'], 'bill of quantities' => ['bảng khối lượng'], 'receipt' => ['phiếu nhập vật tư']];
    }

    #[DataProvider('kinds')]
    public function test_a_contract_with_something_recorded_is_kept(string $kind): void
    {
        $used = $this->contract('HD-ZD-1');
        $this->record($kind, $used);
        $empty = $this->contract('HD-ZD-2');
        $before = $this->snapshotTables(...self::TABLES);

        foreach (['api.v1.projects.contracts.destroy', 'api.zena.projects.contracts.destroy'] as $name) {
            $refused = $this->callAs($this->owner, 'DELETE', $this->uri($name, $used))->assertStatus(422);
            $this->assertSame(
                "Hợp đồng đã có {$kind} nên không xóa được. " . (in_array($kind, ['chứng chỉ thanh toán', 'phiếu nhập vật tư'], true)
                    ? 'Hãy giữ lại hợp đồng này.'
                    : 'Chỉ xóa những mục nhập nhầm rồi thử lại; nếu là số liệu thật thì giữ lại hợp đồng.'),
                $refused->json('error.details.data.contract.0'),
            );
            $this->assertSame($before, $this->snapshotTables(...self::TABLES));
        }

        $this->callAs($this->owner, 'DELETE', $this->uri($name, $empty))->assertOk();
        $this->assertSame([(string) $used->id], Contract::query()->withoutGlobalScopes()->pluck('id')->all());
    }

    public function test_the_answer_names_everything_recorded(): void
    {
        $used = $this->contract('HD-ZD-3');
        $this->record('bảng khối lượng', $used);
        $this->record('đợt thu', $used);
        $this->record('chi phí', $used);

        $answer = fn (): string => (string) $this->callAs($this->owner, 'DELETE', $this->uri('api.zena.projects.contracts.destroy', $used))->assertStatus(422)->json('error.details.data.contract.0');
        $this->assertStringStartsWith('Hợp đồng đã có đợt thu, chi phí, bảng khối lượng nên', $answer());
        // A certificate cannot be deleted, so nobody is told to delete the rest for nothing.
        $this->record('chứng chỉ thanh toán', $used);
        $this->assertSame('Hợp đồng đã có đợt thu, chi phí, chứng chỉ thanh toán, bảng khối lượng nên không xóa được. Hãy giữ lại hợp đồng này.', $answer());
    }

    private function uri(string $name, Contract $of): string
    {
        return route($name, ['project' => (string) $this->project->id, 'contract' => (string) $of->id], false);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function writers(): array
    {
        return [
            'instalment by the API' => ['instalment', 'contract_payments'],
            'expense on the page' => ['expense', 'contract_expenses'],
            'advance on the page' => ['advance', 'contract_payments'],
            'bill of quantities on the page' => ['boq', 'boqs'],
            'expense by the treasury' => ['treasury', 'contract_expenses'],
        ];
    }

    /** Prepares the write and returns it; the write itself answers whether it was accepted. */
    private function writer(string $kind, Contract $contract): \Closure
    {
        $page = fn (string $name, array $body): \Closure => fn (): bool => $this->actingAs($this->owner)->withSession(['_token' => 'zd'])
            ->post(route($name, (string) $contract->id, false), $body + ['_token' => 'zd'])->getStatusCode() !== 404;

        return match ($kind) {
            'instalment' => fn (): bool => $this->callAs($this->owner, 'POST', route('api.v1.contracts.payments.store', (string) $contract->id, false), ['name' => 'Đợt 1', 'amount' => 1000])->getStatusCode() !== 404,
            'expense' => $page('operator.contracts.expenses.store', ['expense_date' => '2026-12-01', 'amount' => 500, 'category' => 'misc', 'description' => 'Xe']),
            'advance' => $page('operator.contracts.finance-settings.update', ['retention_percent' => 0, 'advance_amount' => 100, 'advance_recovery_percent' => 10]),
            'boq' => $page('operator.contracts.boq-lines.store', ['code' => 'A1', 'name' => 'Móng', 'unit' => 'm3', 'quantity' => 2]),
            'treasury' => $this->treasuryExpense($contract),
        };
    }

    private function treasuryExpense(Contract $contract): \Closure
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
            'source_wallet_id' => (string) $wallet->id, 'destination_party_id' => (string) $payee->id, 'amount' => '500', 'transaction_date' => '2026-12-02', 'allocations' => [],
            'new_contract_expense' => ['contract_id' => (string) $contract->id, 'category' => 'labor', 'amount' => '500'],
        ]);
        $expenses->submit($this->project, $this->owner, $draft);

        return function () use ($expenses, $draft): bool {
            try {
                $expenses->approve($this->project, $this->owner, $draft->refresh());

                return true;
            } catch (TreasuryRuleViolation $e) {
                $this->assertStringContainsString('Hợp đồng', $e->getMessage());
                $this->assertSame(TreasuryFinancialDocument::STATUS_SUBMITTED, $draft->refresh()->status);

                return false;
            }
        };
    }

    #[DataProvider('writers')]
    public function test_nothing_is_added_to_a_contract_deleted_meanwhile(string $kind, string $table): void
    {
        $contract = $this->contract('HD-ZD-4');
        $write = $this->writer($kind, $contract);
        // The contract goes after the first look at it, just before the write.
        [$looked, $gone] = [$kind === 'treasury', false];
        DB::listen(static function (QueryExecuted $query) use (&$looked): void {
            $looked = $looked || preg_match('/^select .* from .contracts. /', $query->sql) === 1;
        });
        Event::listen(TransactionBeginning::class, static function () use ($contract, &$looked, &$gone): void {
            if ($looked && !$gone) {
                $gone = true;
                DB::table('contracts')->where('id', (string) $contract->id)->delete();
            }
        });

        $this->assertFalse($write());
        $this->assertTrue($gone);
        $this->assertSame(0, DB::table($table)->count());
    }

    public function test_what_is_recorded_is_read_after_the_locks(): void
    {
        $contract = $this->contract('HD-ZD-6');
        $seen = $this->statements();
        $this->callAs($this->owner, 'DELETE', $this->uri('api.zena.projects.contracts.destroy', $contract))->assertOk();
        $this->assertMatchesRegularExpression(
            '/^BEGIN\nselect id from contracts [^\n]*\nselect id from contract_payments [^\n]*\nselect exists\(select \* from treasury_payment_routes [^\n]*\n'
            . '(?:select exists\(select \* from (?:contract_expenses|payment_certificates|boqs|material_receipts) where contract_id = \?\) as exists\n){4}delete from contracts [^\n]*\nCOMMIT$/m',
            implode("\n", $seen->getArrayCopy()),
        );
    }

    /**
     * The contract is the first lock of all five, so that they cannot wait for each other in a circle.
     * SQLite has no row locks; the MySQL run also checks that the contract is read under one.
     */
    #[DataProvider('writers')]
    public function test_the_contract_stays_locked_until_the_record_is_written(string $kind, string $table): void
    {
        $write = $this->writer($kind, $this->contract('HD-ZD-5'));
        $seen = $this->statements();

        $this->assertTrue($write());
        $this->assertSame(1, DB::table($table)->count());
        $lock = DB::connection()->getDriverName() === 'mysql' ? ' for update' : '';
        $this->assertMatchesRegularExpression(
            '/^BEGIN\nselect id from contracts where contracts\.id = \? limit 1' . $lock . '\n(?:(?!COMMIT)[^\n]*\n)*insert into ' . $table . ' /m',
            implode("\n", $seen->getArrayCopy()),
        );
    }

    /** @return \ArrayObject<int, string> filled with every statement from now on */
    private function statements(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject();
        Event::listen(TransactionBeginning::class, static fn () => $seen->append('BEGIN'));
        Event::listen(TransactionCommitted::class, static fn () => $seen->append('COMMIT'));
        DB::listen(static fn (QueryExecuted $query) => $seen->append(str_replace(['`', '"'], '', $query->sql)));

        return $seen;
    }
}
