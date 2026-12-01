<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionBalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private TransactionCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->category = TransactionCategory::create(['name' => 'General']);
        Sanctum::actingAs($this->user);
    }

    private function createAccount(float $balance = 0): Account
    {
        $response = $this->postJson('/api/v1/accounts', [
            'name' => 'Wallet',
            'description' => 'Main wallet',
            'balance' => $balance,
        ])->assertCreated();

        return Account::findOrFail($response->json('data.id'));
    }

    private function addTransaction(Account $account, string $type, float $amount, string $date): string
    {
        return $this->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'transactions_category_id' => $this->category->id,
            'type' => $type,
            'amount' => $amount,
            'date' => $date,
        ])->assertCreated()->json('transaction.id');
    }

    private function endingBalances(Account $account): array
    {
        return AccountTransaction::where('account_id', $account->id)
            ->orderBy('date')->orderBy('created_at')->orderBy('id')
            ->pluck('ending_balance')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    public function test_store_without_description_succeeds(): void
    {
        $account = $this->createAccount();

        $this->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'transactions_category_id' => $this->category->id,
            'type' => 'income',
            'amount' => 50,
        ])->assertCreated()->assertJsonPath('transaction.ending_balance', 50);
    }

    public function test_backdated_transaction_recomputes_later_ending_balances(): void
    {
        $account = $this->createAccount(100);

        $this->addTransaction($account, 'income', 50, '2026-03-10');   // 150
        $this->addTransaction($account, 'expense', 30, '2026-03-01');  // back-dated

        $this->assertSame([70.0, 120.0], $this->endingBalances($account));
        $this->assertSame(120.0, $account->fresh()->balance);
    }

    public function test_delete_recomputes_ending_balances_and_second_delete_is_404(): void
    {
        $account = $this->createAccount(100);

        $first = $this->addTransaction($account, 'expense', 20, '2026-03-01');   // 80
        $this->addTransaction($account, 'income', 40, '2026-03-05');             // 120

        $this->deleteJson("/api/v1/transactions/{$first}")->assertOk();
        $this->deleteJson("/api/v1/transactions/{$first}")->assertNotFound();

        $this->assertSame([140.0], $this->endingBalances($account));
        $this->assertSame(140.0, $account->fresh()->balance);
    }

    public function test_recalculate_command_keeps_opening_balance(): void
    {
        $account = $this->createAccount(100);
        $this->addTransaction($account, 'income', 25, '2026-03-01');

        AccountTransaction::query()->update(['ending_balance' => 0]);
        $this->artisan('recalculate:ending-balances')->assertSuccessful();

        $this->assertSame([125.0], $this->endingBalances($account));
        $this->assertSame(125.0, $account->fresh()->balance);
    }

    public function test_month_filter_is_correct_at_end_of_month(): void
    {
        $account = $this->createAccount();
        $this->addTransaction($account, 'income', 10, '2026-02-15');
        $this->addTransaction($account, 'income', 99, '2026-03-02');

        Carbon::setTestNow('2026-01-31 12:00:00');

        $this->getJson("/api/v1/transactions?account_id={$account->id}&date=2026-02")
            ->assertOk()
            ->assertJsonPath('length', 1)
            ->assertJsonPath('total_amount.income', 10);

        Carbon::setTestNow();
    }

    public function test_unimplemented_resource_routes_are_not_registered(): void
    {
        $this->getJson('/api/v1/transactions/anything')->assertStatus(405);
        $this->postJson('/api/v1/users', [])->assertStatus(405);
    }
}
