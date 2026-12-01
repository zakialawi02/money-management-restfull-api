<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    use HasFactory, HasUlids;

    protected $table = 'accounts';
    protected $fillable = [
        'name',
        'balance',
        'description',
    ];

    // opening_balance is deliberately not fillable: it is set once on create
    // and must not change through a mass-assigned update.
    protected $casts = [
        'balance' => 'float',
        'opening_balance' => 'float',
    ];

    /**
     * Recompute ending_balance for every transaction of this account in
     * chronological order, starting from opening_balance, and store the
     * final figure as the account balance. Call it inside a DB transaction
     * with the account row locked.
     */
    public function recalculateBalances(): void
    {
        $balance = (float) $this->opening_balance;

        $rows = AccountTransaction::query()
            ->join('transactions', 'account_transactions.transaction_id', '=', 'transactions.id')
            ->where('account_transactions.account_id', $this->id)
            ->orderBy('account_transactions.date')
            ->orderBy('account_transactions.created_at')
            ->orderBy('account_transactions.id')
            ->select('account_transactions.id', 'account_transactions.amount', 'account_transactions.ending_balance', 'transactions.type')
            ->get();

        foreach ($rows as $row) {
            $balance = round($row->type === 'income' ? $balance + $row->amount : $balance - $row->amount, 2);

            if (round((float) $row->ending_balance, 2) !== $balance) {
                AccountTransaction::whereKey($row->id)->update(['ending_balance' => $balance]);
            }
        }

        $this->balance = $balance;
        $this->save();
    }

    /**
     * Balance of this account at the end of the given day: opening_balance
     * plus the net of every transaction dated on or before it.
     */
    public function balanceAt(\DateTimeInterface $date): float
    {
        $net = AccountTransaction::query()
            ->join('transactions', 'account_transactions.transaction_id', '=', 'transactions.id')
            ->where('account_transactions.account_id', $this->id)
            ->whereDate('account_transactions.date', '<=', $date->format('Y-m-d'))
            ->selectRaw("COALESCE(SUM(CASE WHEN transactions.type = 'income' THEN account_transactions.amount ELSE -account_transactions.amount END), 0) as net")
            ->value('net');

        return round((float) $this->opening_balance + (float) $net, 2);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'account_user', 'account_id', 'user_id')->withTimestamps();
    }
}
