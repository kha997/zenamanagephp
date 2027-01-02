<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Contract;
use App\Models\ContractPayment;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\Treasury\TreasuryPaymentRoute;
use App\Models\Treasury\TreasuryWallet;
use App\Models\User;
use App\Services\Treasury\TreasuryRouteService;
use App\Services\Treasury\TreasuryRuleViolation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zc — OWN-2026-024 S0.49: a contract whose instalments have a treasury route is not deleted.
 *
 * Contract: both addresses of the API refuse, and nothing changes; the treasury makes no route for a contract that is gone.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zcS49ContractDeletionTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private Project $project;

    private TreasuryWallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Nhà phố ZC');
        $this->wallet = TreasuryWallet::factory()->create(['tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id]);
    }

    /** @return array{0: Contract, 1: ContractPayment} a contract whose second instalment was received */
    private function contract(string $code): array
    {
        $contract = Contract::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'code' => $code, 'title' => $code,
            'contract_type' => Contract::TYPE_CONSTRUCTION, 'currency' => 'VND', 'total_value' => 2000,
        ]);
        $common = ['tenant_id' => (string) $this->a->id, 'contract_id' => (string) $contract->id, 'amount' => 1000];
        ContractPayment::query()->create($common + ['name' => 'Đợt 1']);

        return [$contract, ContractPayment::query()->create($common + ['name' => 'Đợt 2', 'status' => ContractPayment::STATUS_PAID, 'paid_at' => '2026-12-20'])];
    }

    /** @return array<string, array{0: string}> */
    public static function addresses(): array
    {
        return ['v1' => ['api.v1.projects.contracts.destroy'], 'zena' => ['api.zena.projects.contracts.destroy']];
    }

    #[DataProvider('addresses')]
    public function test_a_contract_with_an_instalment_in_the_treasury_is_kept(string $name): void
    {
        [$contract, $payment] = $this->contract('HD-ZC-1');
        [$free] = $this->contract('HD-ZC-2');
        $route = TreasuryPaymentRoute::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'total_allocated_amount' => 1000,
            'status' => TreasuryPaymentRoute::STATUS_PLANNED, 'linked_contract_payment_id' => (string) $payment->id, 'expected_destination_wallet_id' => (string) $this->wallet->id,
        ]);
        $uri = fn (Contract $of): string => route($name, ['project' => (string) $this->project->id, 'contract' => (string) $of->id], false);

        $refused = $this->callAs($this->owner, 'DELETE', $uri($contract))->assertStatus(422);
        $this->assertStringContainsString('Ngân quỹ', (string) $refused->json('error.details.data.contract.0'));
        // The treasury keeps a cancelled route, and it still refers to the instalment.
        $route->update(['status' => TreasuryPaymentRoute::STATUS_CANCELLED]);
        $this->callAs($this->owner, 'DELETE', $uri($contract))->assertStatus(422);
        $this->assertDatabaseHas('contracts', ['id' => (string) $contract->id]);
        $this->assertSame(2, ContractPayment::query()->withoutGlobalScopes()->where('contract_id', (string) $contract->id)->count());

        // Another contract of the same project, with no route: since S0.50 (Owner decision) its instalments keep it, and it may go without them.
        $this->callAs($this->owner, 'DELETE', $uri($free))->assertStatus(422);
        ContractPayment::query()->where('contract_id', (string) $free->id)->delete();
        $this->callAs($this->owner, 'DELETE', $uri($free))->assertOk();
        $this->assertDatabaseMissing('contracts', ['id' => (string) $free->id]);
    }

    public function test_the_treasury_makes_no_route_for_a_contract_deleted_meanwhile(): void
    {
        [$contract, $payment] = $this->contract('HD-ZC-3');
        // The contract goes after the first check, just before the route is written.
        $gone = false;
        Event::listen(TransactionBeginning::class, static function () use ($contract, &$gone): void {
            if (!$gone) {
                $gone = true;
                DB::table('contracts')->where('id', (string) $contract->id)->delete();
            }
        });

        try {
            app(TreasuryRouteService::class)->createContractPaymentRoute($this->project, $this->owner, $payment, [
                'expected_destination_wallet_id' => (string) $this->wallet->id, 'amount' => '1000',
            ]);
            $this->fail('A route was made for the instalment of a deleted contract.');
        } catch (TreasuryRuleViolation $e) {
            $this->assertStringContainsString('không thuộc hợp đồng', $e->getMessage());
        }
        $this->assertTrue($gone);
        $this->assertSame(0, TreasuryPaymentRoute::query()->withoutGlobalScopes()->count());
    }

    /**
     * Two people at once cannot be played in one test process, so the order of the reads is held here: what is read before
     * a lock is waited for can be out of date. SQLite has no row locks; the MySQL run also checks that the reads take them.
     */
    public function test_the_locks_come_before_the_checks_they_protect(): void
    {
        [$contract, $payment] = $this->contract('HD-ZC-4');
        $seen = [];
        Event::listen(TransactionBeginning::class, static function () use (&$seen): void {
            $seen[] = 'BEGIN';
        });
        DB::listen(static function (QueryExecuted $query) use (&$seen): void {
            $seen[] = str_replace(['`', '"'], '', $query->sql);
        });
        $lock = DB::connection()->getDriverName() === 'mysql' ? '[^\n]* for update' : '[^\n]*';

        app(TreasuryRouteService::class)->createContractPaymentRoute($this->project, $this->owner, $payment, [
            'expected_destination_wallet_id' => (string) $this->wallet->id, 'amount' => '1000',
        ]);
        $this->assertMatchesRegularExpression(
            '/^BEGIN\nselect \* from contract_payments where contract_payments\.id = ' . $lock . '\n(?:select [^\n]*\n)*?select [^\n]*contracts\b[^\n]*\n(?:select [^\n]*\n)*insert into treasury_payment_routes /m',
            implode("\n", $seen),
        );

        $seen = [];
        $this->callAs($this->owner, 'DELETE', route('api.zena.projects.contracts.destroy', ['project' => (string) $this->project->id, 'contract' => (string) $contract->id], false))->assertStatus(422);
        $this->assertMatchesRegularExpression(
            '/^BEGIN\nselect id from contracts where ' . $lock . '\nselect id from contract_payments where ' . $lock . '\nselect exists\(select \* from treasury_payment_routes /m',
            implode("\n", $seen),
        );
    }
}
