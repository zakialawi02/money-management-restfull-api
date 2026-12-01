<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\TransactionCategory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportBalanceTest extends TestCase
{
    use RefreshDatabase;

    private TransactionCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create());
        $this->category = TransactionCategory::create(['name' => 'General']);
    }

    private function createAccount(float $balance): Account
    {
        $id = $this->postJson('/api/v1/accounts', [
            'name' => 'Wallet',
            'description' => 'Main wallet',
            'balance' => $balance,
        ])->assertCreated()->json('data.id');

        return Account::findOrFail($id);
    }

    private function addTransaction(Account $account, string $type, float $amount, string $date): void
    {
        $this->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'transactions_category_id' => $this->category->id,
            'type' => $type,
            'amount' => $amount,
            'date' => $date,
        ])->assertCreated();
    }

    /** Opening 100; Jan +50 → 150; Mar −30 → 120; May +10 → 130 (today). */
    private function seedHistory(): Account
    {
        $account = $this->createAccount(100);
        $this->addTransaction($account, 'income', 50, '2026-01-10');
        $this->addTransaction($account, 'income', 10, '2026-05-02');
        $this->addTransaction($account, 'expense', 30, '2026-03-20'); // back-dated

        return $account->fresh();
    }

    private function streamReport(Account $account, ?string $month)
    {
        $encrypted = $this->postJson('/api/v1/get-streams-url', [
            'account_id' => $account->id,
            'date' => $month,
        ])->assertOk()->json('data.encryptedUrl');

        return $this->getJson('/api/v1/stream-report/' . $encrypted)->assertOk();
    }

    public function test_balance_at_returns_balance_at_end_of_day(): void
    {
        $account = $this->seedHistory();

        $this->assertSame(130.0, $account->balance);
        $this->assertSame(100.0, $account->balanceAt(Carbon::parse('2025-12-31')));
        $this->assertSame(150.0, $account->balanceAt(Carbon::parse('2026-02-28')));
        $this->assertSame(120.0, $account->balanceAt(Carbon::parse('2026-03-31')));
        $this->assertSame(130.0, $account->balanceAt(Carbon::parse('2026-05-31')));
    }

    public function test_stream_report_returns_balance_at_end_of_requested_month(): void
    {
        $account = $this->seedHistory();

        $this->streamReport($account, '2026-03')
            ->assertJsonPath('data.date', '2026-03')
            ->assertJsonPath('data.total_amount.balance_end', 120)
            ->assertJsonPath('data.account.balance', 130);

        // A month with no transactions still gets the carried-over balance
        $this->streamReport($account, '2026-02')
            ->assertJsonPath('data.total_amount.balance_end', 150);
    }

    public function test_stream_report_without_month_uses_current_month(): void
    {
        Carbon::setTestNow('2026-05-15 10:00:00');
        $account = $this->seedHistory();

        $this->streamReport($account, null)
            ->assertJsonPath('data.date', '2026-05')
            ->assertJsonPath('data.total_amount.balance_end', 130);

        Carbon::setTestNow();
    }

    public function test_stream_report_month_is_not_shifted_by_app_timezone(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');

        try {
            $account = $this->seedHistory();

            $this->streamReport($account, '2026-03')
                ->assertJsonPath('data.date', '2026-03')
                ->assertJsonPath('data.total_amount.balance_end', 120);
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function test_pdf_report_renders_for_month_without_transactions_and_all_time(): void
    {
        $account = $this->seedHistory();

        $this->get("/api/v1/account/{$account->id}/report/download?date=2026-02")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->get("/api/v1/account/{$account->id}/report/download")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
