<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\Account;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\AccountTransaction;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use App\Http\Resources\TransactionResource;
use App\Http\Resources\TransactionCreateResource;

class TransactionController extends Controller
{
    /** How long a shared report link stays valid. */
    private const SHARE_URL_TTL_DAYS = 7;

    public function index(): JsonResponse
    {
        try {
            $transactions = Transaction::with('category');

            if (!request('account_id')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account ID is required/missing',
                ], 400);
            }

            // Only list transactions of an account the logged-in user belongs to
            if (!Auth::user()->accounts()->whereKey(request('account_id'))->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account not found',
                ], 404);
            }

            $transactions = $transactions->whereHas('accountTransactions', function ($query) {
                $query->where('account_id', request('account_id'));
            });

            if (request('date') && !empty(request('date'))) {
                $date = \Carbon\Carbon::createFromFormat('!Y-m', request('date'));
                $transactions->whereYear('date', $date->format('Y'))->whereMonth('date', $date->format('m'));
            }

            if (request('type') && !empty(request('type'))) {
                $transactions = $transactions->where('type', request('type'));
            }

            if (request('transactions_category_id') && !empty(request('transactions_category_id'))) {
                $transactions = $transactions->where('transactions_category_id', request('transactions_category_id'));
            }

            $transactions = $transactions->orderBy('date', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            $totalIncome = 0;
            $totalExpense = 0;
            $dailyExpense = [];

            // Get the start of the current week (Monday)
            $startOfWeek = \Carbon\Carbon::now()->startOfWeek(\Carbon\Carbon::MONDAY);

            // Get the end of the current week (Sunday)
            $endOfWeek = \Carbon\Carbon::now()->endOfWeek(\Carbon\Carbon::SUNDAY);

            $dates = [];

            for ($i = 0; $i < 7; $i++) {
                $date = $startOfWeek->copy()->addDays($i)->format('Y-m-d');
                $dates[$date] = 0;
            }

            foreach ($transactions as $transaction) {
                if ($transaction->type === 'income') {
                    $totalIncome += $transaction->amount;
                } else if ($transaction->type === 'expense') {
                    $totalExpense += $transaction->amount;

                    $date = $transaction->date->format('Y-m-d');
                    // Only track expenses that occurred within the current week (Monday-Sunday)
                    if ($transaction->date >= $startOfWeek && $transaction->date <= $endOfWeek) {
                        $dates[$date] += $transaction->amount;
                    }
                }
            }

            $dailyExpense = $dates;
            $weeklyExpense = array_sum($dailyExpense);

            return response()->json([
                'success' => true,
                'message' => 'List of all transactions',
                'total_amount' => [
                    'income' => $totalIncome,
                    'expense' => $totalExpense,
                    'total' => $totalIncome - $totalExpense,
                    'daily_expense' => $dailyExpense,
                    'weekly_expense' => $weeklyExpense
                ],
                'data' => TransactionResource::collection($transactions),
                'length' => $transactions->count(),
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'date' => 'nullable|date',
                'description' => 'nullable|string|max:255',
                'amount' => 'required|numeric|gt:0',
                'type' => 'required|in:income,expense',
                'transactions_category_id' => 'required|exists:transactions_categories,id',
                'account_id' => 'required|exists:accounts,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation errors',
                    'errors' => $validator->errors(),
                ], 400);
            }

            $validatedData = $validator->validated();
            $validatedData['date'] = empty($validatedData['date']) ? now()->format('Y-m-d') : $validatedData['date'];

            $transaction = null;
            $accountTransaction = null;
            $account = null;

            DB::transaction(function () use ($validatedData, &$transaction, &$accountTransaction, &$account) {
                // Pastikan akun milik user login
                $account = Auth::user()->accounts()->lockForUpdate()->find($validatedData['account_id']);

                if (!$account) {
                    throw new \Exception("The selected account does not belong to the logged-in user.");
                }

                // Simpan transaksi
                $transaction = Transaction::create([
                    'date' => $validatedData['date'],
                    'description' => $validatedData['description'] ?? null,
                    'amount' => $validatedData['amount'],
                    'type' => $validatedData['type'],
                    'transactions_category_id' => $validatedData['transactions_category_id'],
                ]);

                // Simpan relasi akun-transaksi
                $accountTransaction = AccountTransaction::create([
                    'date' => $validatedData['date'],
                    'amount' => $validatedData['amount'],
                    'account_id' => $validatedData['account_id'],
                    'transaction_id' => $transaction->id,
                ]);

                // A back-dated transaction shifts the ending balance of every
                // later one, so recompute the account's running balance.
                $account->recalculateBalances();
                $accountTransaction->refresh();
            });

            return response()->json([
                'success' => true,
                'message' => 'Transaction created successfully',
                'transaction' => TransactionCreateResource::make($transaction, $accountTransaction),
            ], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while creating the transaction',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    public function destroy(String $transaction_id): JsonResponse
    {
        try {
            $transaction = null;
            $accountTransactions = null;

            DB::transaction(function () use ($transaction_id, &$transaction, &$accountTransactions) {
                // Lock the transaction first so a second concurrent delete waits
                // here and then finds nothing, instead of adjusting the balance twice.
                $transaction = Transaction::lockForUpdate()->findOrFail($transaction_id);
                $accountTransactions = AccountTransaction::where('transaction_id', $transaction->id)->get();

                if ($accountTransactions->isEmpty()) {
                    throw new \Exception('No account transactions found for this transaction');
                }

                $accounts = [];
                foreach ($accountTransactions as $accountTransaction) {
                    $account = Auth::user()->accounts()->lockForUpdate()->find($accountTransaction->account_id);

                    if (!$account) {
                        throw new \Exception('Unauthorized access to account.');
                    }

                    $accounts[] = $account;
                }

                AccountTransaction::where('transaction_id', $transaction->id)->delete();
                $transaction->delete();

                // Rebuild the running balance so later transactions' ending_balance stays right
                foreach ($accounts as $account) {
                    $account->recalculateBalances();
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Transaction deleted successfully',
                'data' => TransactionResource::make($transaction),
            ], 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction not found',
            ], 404);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while deleting the transaction',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    public function generateEncryptedShareUrl(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'account_id' => 'required|string',
            'date' => 'nullable|date_format:Y-m',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation errors',
                'errors' => $validator->errors(),
            ], 400);
        }

        // A share link can only be made for an account the logged-in user belongs to.
        // user_id always comes from the session, never from the request body.
        if (!Auth::user()->accounts()->whereKey($request->account_id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Account not found',
            ], 404);
        }

        try {
            $expiresAt = now()->addDays(self::SHARE_URL_TTL_DAYS);
            $data = json_encode([
                'user_id' => Auth::id(),
                'account_id' => $request->account_id,
                'date' => $request->date,
                'expires_at' => $expiresAt->timestamp,
            ]);
            $encrypted = Crypt::encrypt($data);

            return response()->json([
                'success' => true,
                'message' => 'Encrypted URL generated successfully',
                'data' => [
                    'encryptedUrl' => $encrypted,
                    'expires_at' => $expiresAt->toIso8601String(),
                ]
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    public function streamReportEncrypted(string $encryptedData): JsonResponse
    {
        try {
            try {
                $data = json_decode(Crypt::decrypt($encryptedData), true);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                $data = null;
            }

            // Links made before expiry was added have no expires_at and are rejected:
            // they could have been generated for an account the requester did not own.
            if (
                !is_array($data)
                || empty($data['user_id'])
                || empty($data['account_id'])
                || empty($data['expires_at'])
                || now()->timestamp > (int) $data['expires_at']
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Report link is invalid or has expired',
                ], 404);
            }

            $user_id = $data['user_id'];
            $account_id = $data['account_id'];
            $date = $data['date'] ?? null;

            $user = User::findOrFail($user_id);
            // The account must still belong to the user who shared it
            $account = $user->accounts()->findOrFail($account_id);
            $transactions = Transaction::with('category')
                ->whereHas('accountTransactions', function ($query) use ($account_id) {
                    $query->where('account_id', $account_id);
                });

            // No month in the link means the current month
            $date = $date
                ? \Carbon\Carbon::createFromFormat('!Y-m', $date)
                : now()->startOfMonth();
            $transactions->whereYear('date', $date->format('Y'))->whereMonth('date', $date->format('m'));

            $transactions = $transactions->orderBy('date', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            $totalIncome = 0;
            $totalExpense = 0;
            foreach ($transactions as $transaction) {
                if ($transaction->type === 'income') {
                    $totalIncome += $transaction->amount;
                } else if ($transaction->type === 'expense') {
                    $totalExpense += $transaction->amount;
                }
            }
            return response()->json([
                'success' => true,
                'message' => 'Stream report',
                'data' => [
                    // A plain month, not a timestamp: serialized as UTC, midnight in a
                    // timezone ahead of UTC would fall in the previous month
                    'date' => $date->format('Y-m'),
                    'user' => $user,
                    'account' => $account,
                    'total_amount' => [
                        'income' => $totalIncome,
                        'expense' => $totalExpense,
                        'total' => $totalIncome - $totalExpense,
                        // account.balance is today's balance; this is the balance at the end of the reported month
                        'balance_end' => $account->balanceAt($date->copy()->endOfMonth()),
                    ],
                    'transactions' => $transactions
                ]
            ], 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Report link is invalid or has expired',
            ], 404);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    public function streamReport(string $user_id, string $account_id, string $date): JsonResponse
    {
        try {
            $user = User::findOrFail($user_id);
            $account = Account::findOrFail($account_id);
            $transactions = Transaction::with('category')
                ->whereHas('accountTransactions', function ($query) use ($account_id) {
                    $query->where('account_id', $account_id);
                });

            if ($date) {
                $date = \Carbon\Carbon::createFromFormat('!Y-m', $date);
                $transactions->whereYear('date', $date->format('Y'))->whereMonth('date', $date->format('m'));
            } else {
                $transactions->whereYear('date', now()->format('Y'))->whereMonth('date', now()->format('m'));
            }

            $transactions = $transactions->orderBy('date', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            $totalIncome = 0;
            $totalExpense = 0;
            foreach ($transactions as $transaction) {
                if ($transaction->type === 'income') {
                    $totalIncome += $transaction->amount;
                } else if ($transaction->type === 'expense') {
                    $totalExpense += $transaction->amount;
                }
            }
            return response()->json([
                'success' => true,
                'message' => 'Stream report',
                'data' => [
                    'user' => $user,
                    'account' => $account,
                    'total_amount' => [
                        'income' => $totalIncome,
                        'expense' => $totalExpense,
                        'total' => $totalIncome - $totalExpense,
                    ],
                    'transactions' => $transactions
                ]
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
    }
}
