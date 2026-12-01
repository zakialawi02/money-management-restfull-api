<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->decimal('opening_balance', 15, 2)->after('balance')->default(0.00);
        });

        // Backfill: the opening balance is whatever the current balance holds
        // beyond the net of all recorded transactions.
        DB::table('accounts')->orderBy('id')->each(function ($account) {
            $net = DB::table('account_transactions')
                ->join('transactions', 'account_transactions.transaction_id', '=', 'transactions.id')
                ->where('account_transactions.account_id', $account->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN transactions.type = 'income' THEN account_transactions.amount ELSE -account_transactions.amount END), 0) as net")
                ->value('net');

            DB::table('accounts')
                ->where('id', $account->id)
                ->update(['opening_balance' => round((float) $account->balance - (float) $net, 2)]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('opening_balance');
        });
    }
};
