<?php

namespace Tests\Feature;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientFundsException;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Needs MySQL (row locks + CHECK constraint). Concurrency itself is covered by `php artisan wallet:stress`. */
class WalletTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::factory()->create(['name' => $name]);
    }

    public function test_same_idempotency_key_moves_money_once(): void
    {
        $svc = app(WalletService::class);
        $a = $this->user('a');

        $first = $svc->deposit($a, 10000, 'k1');
        $second = $svc->deposit($a, 10000, 'k1');

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame(10000, $svc->userWallet($a->id)->balance);
    }

    public function test_same_key_different_body_is_rejected(): void
    {
        $svc = app(WalletService::class);
        $a = $this->user('a');
        $svc->deposit($a, 10000, 'k1');

        $this->expectException(IdempotencyConflictException::class);
        $svc->deposit($a, 20000, 'k1');
    }

    public function test_transfer_cannot_overdraw(): void
    {
        $svc = app(WalletService::class);
        [$a, $b] = [$this->user('a'), $this->user('b')];
        $svc->deposit($a, 1000, 'd1');

        $this->expectException(InsufficientFundsException::class);
        $svc->transfer($a, $b->id, 1000, 't1'); // 1000 + 1% fee > 1000
    }

    public function test_transfer_writes_balanced_ledger_with_fee(): void
    {
        $svc = app(WalletService::class);
        [$a, $b] = [$this->user('a'), $this->user('b')];
        $svc->deposit($a, 100000, 'd1');
        $svc->transfer($a, $b->id, 50000, 't1'); // fee = 500

        $this->assertSame(49500, $svc->userWallet($a->id)->balance);
        $this->assertSame(50000, $svc->userWallet($b->id)->balance);
        $this->assertSame(500, $svc->systemWallet('fee')->balance);

        $row = DB::selectOne("SELECT
            SUM(CASE WHEN direction='debit' THEN amount END) d,
            SUM(CASE WHEN direction='credit' THEN amount END) c FROM ledger_entries");
        $this->assertEquals($row->d, $row->c);
    }
}
