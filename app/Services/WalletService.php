<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientFundsException;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * All money movement goes through here. Rules:
 *  1. Amounts are integers in paise.
 *  2. Every movement = balanced ledger entries (total debit == total credit).
 *  3. Wallet rows are locked in ascending id order -> no deadlocks between A->B and B->A.
 *  4. (user_id, idempotency_key) is UNIQUE -> a retried request can never move money twice.
 */
class WalletService
{
    public const EXTERNAL = 'external';
    public const FEE = 'fee';

    public function calculateFee(int $amount): int
    {
        // 1% (configurable), rounded half-up to the nearest paisa.
        return intdiv($amount * (int) config('wallet.fee_bps') + 5000, 10000);
    }

    /** @return array{transaction: WalletTransaction, replayed: bool} */
    public function deposit(User $user, int $amount, string $key): array
    {
        $userWallet = $this->userWallet($user->id);
        $external = $this->systemWallet(self::EXTERNAL);
        $hash = $this->hash(['deposit', $amount]);

        return $this->idempotent($user->id, $key, $hash, function () use ($user, $amount, $key, $hash, $userWallet, $external) {
            // Insert first: a concurrent duplicate request waits here (unique index) until we commit.
            $txn = WalletTransaction::create([
                'user_id' => $user->id,
                'idempotency_key' => $key,
                'request_hash' => $hash,
                'type' => 'deposit',
                'amount' => $amount,
                'fee' => 0,
                'from_wallet_id' => $external->id,
                'to_wallet_id' => $userWallet->id,
            ]);

            $wallets = $this->lockWallets([$userWallet->id, $external->id]);

            $this->post($txn, $wallets[$external->id], 'debit', $amount);
            $this->post($txn, $wallets[$userWallet->id], 'credit', $amount);

            return $txn;
        });
    }

    /** @return array{transaction: WalletTransaction, replayed: bool} */
    public function transfer(User $from, int $toUserId, int $amount, string $key): array
    {
        if ($from->id === $toUserId) {
            throw new ApiException('You cannot transfer to yourself', 422, 'self_transfer');
        }
        if (! User::whereKey($toUserId)->exists()) {
            throw new ApiException('Recipient not found', 404, 'recipient_not_found');
        }

        $fromWallet = $this->userWallet($from->id);
        $toWallet = $this->userWallet($toUserId);
        $feeWallet = $this->systemWallet(self::FEE);
        $fee = $this->calculateFee($amount);
        $hash = $this->hash(['transfer', $toUserId, $amount]);

        return $this->idempotent($from->id, $key, $hash, function () use ($from, $key, $hash, $amount, $fee, $fromWallet, $toWallet, $feeWallet) {
            $txn = WalletTransaction::create([
                'user_id' => $from->id,
                'idempotency_key' => $key,
                'request_hash' => $hash,
                'type' => 'transfer',
                'amount' => $amount,
                'fee' => $fee,
                'from_wallet_id' => $fromWallet->id,
                'to_wallet_id' => $toWallet->id,
            ]);

            // Lock sender, receiver and fee wallet together, in id order.
            $w = $this->lockWallets([$fromWallet->id, $toWallet->id, $feeWallet->id]);
            $sender = $w[$fromWallet->id];

            // Balance is read AFTER the lock, so 50 parallel requests can't all see the same old balance.
            if ($sender->balance < $amount + $fee) {
                throw new InsufficientFundsException($sender->balance, $amount + $fee);
            }

            $this->post($txn, $sender, 'debit', $amount);
            if ($fee > 0) {
                $this->post($txn, $sender, 'debit', $fee, 'fee');
            }
            $this->post($txn, $w[$toWallet->id], 'credit', $amount);
            if ($fee > 0) {
                $this->post($txn, $w[$feeWallet->id], 'credit', $fee, 'fee');
            }

            return $txn;
        });
    }

    public function userWallet(int $userId): Wallet
    {
        // insertOrIgnore + select = safe even if two requests create the wallet at the same time.
        Wallet::query()->insertOrIgnore([[
            'user_id' => $userId,
            'type' => 'user',
            'balance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);

        return Wallet::where('user_id', $userId)->firstOrFail();
    }

    public function systemWallet(string $code): Wallet
    {
        Wallet::query()->insertOrIgnore([[
            'type' => $code,
            'code' => $code,
            'balance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);

        return Wallet::where('code', $code)->firstOrFail();
    }

    // ---------------------------------------------------------------- internals

    /**
     * Runs $work inside a DB transaction. If the same (user, key) was already processed,
     * returns the stored transaction instead of doing anything again.
     */
    private function idempotent(int $userId, string $key, string $hash, Closure $work): array
    {
        // Fast path: a plain retry usually lands here, no locks needed.
        if ($existing = $this->findExisting($userId, $key)) {
            return $this->replay($existing, $hash);
        }

        try {
            // 3 attempts: Laravel automatically retries the whole closure if MySQL kills us as a deadlock victim.
            $txn = DB::transaction($work, 3);

            return ['transaction' => $txn, 'replayed' => false];
        } catch (QueryException $e) {
            // 1062 = duplicate key. Another request with the same key committed first.
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            $existing = $this->findExisting($userId, $key);
            if (! $existing) {
                throw $e;
            }

            return $this->replay($existing, $hash);
        }
    }

    private function findExisting(int $userId, string $key): ?WalletTransaction
    {
        return WalletTransaction::where('user_id', $userId)->where('idempotency_key', $key)->first();
    }

    private function replay(WalletTransaction $existing, string $hash): array
    {
        if (! hash_equals($existing->request_hash, $hash)) {
            throw new IdempotencyConflictException();
        }

        return ['transaction' => $existing, 'replayed' => true];
    }

    /**
     * SELECT ... FOR UPDATE on all wallets, ordered by id.
     * Everybody locks in the same global order, so two transactions can never wait on each other in a cycle.
     */
    private function lockWallets(array $ids): Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return Wallet::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** Apply one side of a movement: update the (already locked) wallet and append a ledger row. */
    private function post(WalletTransaction $txn, Wallet $wallet, string $direction, int $amount, string $type = 'principal'): void
    {
        $wallet->balance += $direction === 'credit' ? $amount : -$amount;
        $wallet->save();

        LedgerEntry::create([
            'wallet_transaction_id' => $txn->id,
            'wallet_id' => $wallet->id,
            'direction' => $direction,
            'entry_type' => $type,
            'amount' => $amount,
            'balance_after' => $wallet->balance,
        ]);
    }

    private function hash(array $parts): string
    {
        return hash('sha256', json_encode($parts));
    }
}
