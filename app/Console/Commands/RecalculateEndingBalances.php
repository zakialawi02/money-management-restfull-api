<?php

namespace App\Console\Commands;

use App\Models\Account;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecalculateEndingBalances extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'recalculate:ending-balances';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recalculate ending_balance for all account_transactions based on chronological order';


    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info("Starting recalculation of ending balances...");

        $accounts = Account::all();

        foreach ($accounts as $account) {
            DB::transaction(function () use ($account) {
                // Starts from the account's opening_balance, so an initial
                // balance set when the account was created is kept.
                $account = Account::lockForUpdate()->find($account->id);
                $account->recalculateBalances();

                $this->info("✔ Updated: {$account->name} (balance: {$account->balance})");
            });
        }

        $this->info("✅ Done recalculating ending balances.");
        return Command::SUCCESS;
    }
}
