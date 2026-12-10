# Wallet module (Laravel + MySQL)

Deposit, transfer, history. Focus was **correctness**, not features.
No wallet/ledger packages used, all logic is in `app/Services/WalletService.php`.

## How to run

```bash
# fresh Laravel 10/11 project, then copy these folders on top (app, config, database, routes, tests)
cp .env.example .env && php artisan key:generate
# set DB_* in .env to a MySQL 8 database
php artisan migrate
```

**Laravel 11 only:** there is no `routes/api.php` by default. Register it in `bootstrap/app.php`:
```php
->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
```
(Laravel 10 already loads it.)

```bash
php artisan wallet:stress          # THE important one: 5000 parallel transfers + verification
php artisan test                   # small functional tests (needs MySQL, not sqlite)
php artisan serve
```

## API (all money values are integers in **paise**)

| Method | URL | Notes |
|---|---|---|
| POST | `/api/register` `{name,email}` | returns `user_id` + `token` (basic auth, shown once) |
| GET | `/api/wallet` | balance |
| POST | `/api/wallet/deposit` `{amount}` | needs `Idempotency-Key` header |
| POST | `/api/wallet/transfer` `{to_user_id, amount}` | needs `Idempotency-Key` header |
| GET | `/api/wallet/history?per_page=20&page=1` | paginated, newest first |

Send `Authorization: Bearer <token>` on everything except register.

```bash
curl -X POST localhost:8000/api/wallet/transfer \
  -H "Authorization: Bearer $TOKEN" -H "Idempotency-Key: 7f3a-...-uuid" \
  -H "Content-Type: application/json" -d '{"to_user_id":2,"amount":50000}'
```
First call -> `201`. Same key again -> `200` with `"replayed": true` and `Idempotent-Replayed: true` header, money is NOT cut again.

## Why I did it this way

**Money as integer paise.** No floats, no rounding surprises.

**Double-entry ledger (`ledger_entries`).** Balance column is just a cache. The truth is the ledger, which is append-only.
Every movement has debits == credits. Deposit = debit the `external` system wallet, credit the user
(so external goes negative; that is correct, it is where money comes from).
Transfer = debit sender (amount) + debit sender (fee), credit receiver (amount), credit `fee` wallet (fee).

**Balance never negative, even with 50 parallel requests.** Inside a DB transaction I do `SELECT ... FOR UPDATE`
on the wallets, and only *after* getting the lock I read the balance and check it. So parallel requests on the
same wallet run one after another and each sees the latest balance. Extra safety: a MySQL
`CHECK (type <> 'user' OR balance >= 0)` so even a bug in my code can't commit a negative balance.

**Retries = money cut once.** Client sends `Idempotency-Key`. `wallet_transactions` has `UNIQUE(user_id, idempotency_key)`.
The transaction row is inserted first, so if the same key arrives twice at the same time, the second one waits on the
unique index, then gets a duplicate-key error and we return the stored result. I also store a hash of the body:
same key with a different body gets `409` (that is a client bug, better to be loud).
Failed requests (e.g. insufficient balance) are rolled back completely and not stored, so the client can retry later with the same key.

**No deadlocks for A->B and B->A.** Classic deadlock = T1 locks A then wants B, T2 locks B then wants A.
Fix: every transaction locks all the wallets it needs **sorted by id** (`orderBy('id')->lockForUpdate()`).
Everybody takes locks in the same order so a cycle is impossible. `DB::transaction($fn, 3)` additionally retries if MySQL
still picks a victim for some reason.

Small thing I found while designing: `wallet_transactions.from_wallet_id/to_wallet_id` have **no foreign key** on purpose.
In InnoDB an FK insert takes a shared lock on the parent row; later we need an exclusive lock on the same row
-> lock-upgrade deadlock between two transactions. Lock first, no FK on that table, no problem.

**Transfer charge (my call).** 1% of amount, charged to the sender on top, rounded half-up to paise, goes to the `fee` system wallet
and has its own ledger entry (visible in history as `entry_type: fee`). Configurable: `WALLET_FEE_BPS` in `.env` (100 = 1%).
Example: send 500.00, sender pays 505.00, receiver gets 500.00, fee wallet gets 5.00.

**History** reads from the ledger (index on `wallet_id, id`), paginated, shows balance after each entry.

**Auth** is deliberately basic: random token, sha256 stored in `users.api_token`, small middleware.

## The stress command: `php artisan wallet:stress`

Options: `--transfers=5000 --workers=20 --users=10 --balance=1000000 --retry-percent=10`

What it does:
1. Creates 10 users, funds each through the real service.
2. Builds 5000 random transfers between them. **Few users on purpose** so A->B / B->A collide a lot.
   10% of calls are sent twice with the same key (simulating the app retrying on a slow network).
3. Starts 20 separate PHP processes (real parallelism, real DB connections). They all wait and start at the same instant.
4. After they finish it checks from the DB:
   - total money in users + fee wallet is unchanged (money conserved)
   - fee wallet gain == sum of fees
   - no negative balances
   - every wallet's `balance` == sum of its ledger entries
   - total debits == total credits, and every single transaction is balanced
   - number of transfers in DB == number of transfers workers created (so duplicates did not cut money twice)
   - no deadlock / unexpected exception leaked
5. Prints `TOTAL MATCHING: yes/NO` and exits 0/1.

Workers call the service directly instead of HTTP because `artisan serve` is single threaded, so HTTP would not be parallel.
The code path (locks, idempotency, ledger) is exactly the same as the API.

**My run:** 5000 transfers + 500 retries (5500 calls), 20 workers, 10 users, Windows + XAMPP MySQL.
Took about 63s (~86 calls/sec). created=4964, retries deduplicated=499, rejected for insufficient balance=37, errors=0.
All 9 checks PASS, `TOTAL MATCHING: yes`. Throughput is limited because every transfer locks the single fee-wallet row (see limitations).

## Known limitations / what I'd do next
- `fee` and `external` wallets are touched by every transaction, so those rows serialize everything. Fine at this scale,
  at higher scale I'd shard them (fee_1..fee_N) and sum.
- No reversal/refund flow. It would be a new transaction with opposite entries (never edit old rows).
- Tokens are basic, no expiry.
