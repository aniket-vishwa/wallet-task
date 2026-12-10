<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class WalletController extends Controller
{
    public function __construct(private WalletService $wallets)
    {
    }

    /** POST /api/register  -> creates a user and returns a token (shown only once). */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'unique:users,email'],
        ]);

        $token = Str::random(40);
        $user = new User();
        $user->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make(Str::random(16)),
            'api_token' => hash('sha256', $token),
        ])->save();

        return response()->json(['user_id' => $user->id, 'token' => $token], 201);
    }

    /** GET /api/wallet */
    public function show(Request $request): JsonResponse
    {
        $wallet = $this->wallets->userWallet($request->user()->id);

        return response()->json(['user_id' => $wallet->user_id, 'balance' => $wallet->balance]);
    }

    /** POST /api/wallet/deposit  {amount}  + header Idempotency-Key */
    public function deposit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:' . config('wallet.max_amount')],
        ]);

        $result = $this->wallets->deposit($request->user(), (int) $data['amount'], $this->idempotencyKey($request));

        return $this->respond($result, $request->user());
    }

    /** POST /api/wallet/transfer  {to_user_id, amount}  + header Idempotency-Key */
    public function transfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to_user_id' => ['required', 'integer'],
            'amount' => ['required', 'integer', 'min:1', 'max:' . config('wallet.max_amount')],
        ]);

        $result = $this->wallets->transfer(
            $request->user(),
            (int) $data['to_user_id'],
            (int) $data['amount'],
            $this->idempotencyKey($request)
        );

        return $this->respond($result, $request->user());
    }

    /** GET /api/wallet/history?per_page=20&page=1  (newest first) */
    public function history(Request $request): JsonResponse
    {
        $perPage = max(1, min((int) $request->query('per_page', 20), 100));
        $wallet = $this->wallets->userWallet($request->user()->id);

        $page = LedgerEntry::where('wallet_id', $wallet->id)
            ->with('transaction:id,type,from_wallet_id,to_wallet_id')
            ->orderByDesc('id')
            ->paginate($perPage);

        $page->getCollection()->transform(fn (LedgerEntry $e) => [
            'entry_id' => $e->id,
            'transaction_id' => $e->wallet_transaction_id,
            'type' => $e->transaction->type,
            'direction' => $e->direction,
            'entry_type' => $e->entry_type,
            'amount' => $e->amount,
            'balance_after' => $e->balance_after,
            'created_at' => $e->created_at,
        ]);

        return response()->json($page);
    }

    // ----------------------------------------------------------------

    private function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! $key || strlen($key) > 100) {
            throw new ApiException('Idempotency-Key header is required (max 100 chars)', 422, 'idempotency_key_required');
        }

        return $key;
    }

    private function respond(array $result, User $user): JsonResponse
    {
        /** @var WalletTransaction $txn */
        $txn = $result['transaction'];
        $wallet = $this->wallets->userWallet($user->id);

        // balance of the caller right after this transaction (same value on a replay)
        $balanceAfter = LedgerEntry::where('wallet_transaction_id', $txn->id)
            ->where('wallet_id', $wallet->id)
            ->orderByDesc('id')
            ->value('balance_after');

        return response()->json([
            'transaction_id' => $txn->id,
            'type' => $txn->type,
            'amount' => $txn->amount,
            'fee' => $txn->fee,
            'balance_after' => $balanceAfter,
            'replayed' => $result['replayed'],
        ], $result['replayed'] ? 200 : 201)
            ->header('Idempotent-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
