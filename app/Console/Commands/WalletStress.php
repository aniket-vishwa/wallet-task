<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * php artisan wallet:stress
 *
 * Spawns N separate PHP processes (real parallelism, real DB connections), all released at the same
 * instant, firing transfers between a small set of users (small set = lots of A->B / B->A collisions).
 * ~10% of requests are sent TWICE (simulated client retry) with the same Idempotency-Key.
 * Afterwards it checks the books from the DB itself and says MATCH / MISMATCH.
 */
class WalletStress extends Command
{
    protected $signature = 'wallet:stress
        {--transfers=5000 : number of unique transfers}
        {--workers=20 : parallel php processes}
        {--users=10 : number of users involved (fewer = more contention)}
        {--balance=1000000 : starting balance per user, in paise}
        {--retry-percent=10 : % of transfers that are sent twice with same key}';

    protected $description = 'Run parallel transfers and verify that money is conserved and the ledger balances';

    public function handle(WalletService $wallets): int
    {
        $n = (int) $this->option('transfers');
        $workers = max(1, (int) $this->option('workers'));
        $userCount = max(2, (int) $this->option('users'));
        $startBalance = (int) $this->option('balance');
        $runId = Str::lower(Str::random(8));
        $prefix = "stress:{$runId}:";

        // ---- 1. setup users and fund them (through the real service, so ledger is real too)
        $this->info("Setting up {$userCount} users...");
        $users = [];
        for ($i = 1; $i <= $userCount; $i++) {
            $u = User::where('email', "stress{$i}@example.test")->first();
            if (! $u) {
                $u = new User();
                $u->forceFill([
                    'name' => "Stress {$i}",
                    'email' => "stress{$i}@example.test",
                    'password' => Hash::make(Str::random(16)),
                ])->save();
            }
            $wallets->deposit($u, $startBalance, "{$prefix}fund:{$u->id}");
            $users[] = $u->id;
        }

        $userWalletIds = Wallet::whereIn('user_id', $users)->pluck('id')->all();
        $sumBefore = (int) Wallet::whereIn('id', $userWalletIds)->sum('balance');
        $feeBefore = $wallets->systemWallet(WalletService::FEE)->balance;

        // ---- 2. build the plan: unique transfers + duplicate "retries", shuffled, split across workers
        $plan = [];
        for ($i = 0; $i < $n; $i++) {
            $from = $users[array_rand($users)];
            do {
                $to = $users[array_rand($users)];
            } while ($to === $from);
            $plan[] = ['key' => "{$prefix}t:{$i}", 'from' => $from, 'to' => $to, 'amount' => random_int(100, 50000)];
        }
        $retries = (int) floor($n * ((int) $this->option('retry-percent')) / 100);
        for ($i = 0; $i < $retries; $i++) {
            $plan[] = $plan[array_rand($plan)]; // exact same key + body
        }
        shuffle($plan);
        $totalCalls = count($plan);

        $files = [];
        $chunks = array_chunk($plan, (int) ceil($totalCalls / $workers));
        foreach ($chunks as $idx => $chunk) {
            $file = storage_path("app/stress-{$runId}-{$idx}.json");
            file_put_contents($file, json_encode($chunk));
            $files[] = $file;
        }

        // ---- 3. launch all workers, they all wait for the same start time
        $startAt = microtime(true) + 3; // give processes time to boot
        $this->info(count($files) . " workers, {$n} unique transfers + {$retries} retries = {$totalCalls} calls. Go!");
        $began = microtime(true);

        $procs = [];
        foreach ($files as $file) {
            $p = new Process([PHP_BINARY, base_path('artisan'), 'wallet:stress-worker', "--plan={$file}", "--start-at={$startAt}"]);
            $p->setTimeout(null);
            $p->start();
            $procs[] = $p;
        }
        foreach ($procs as $p) {
            $p->wait();
        }
        $elapsed = microtime(true) - $startAt;

        // ---- 4. collect worker results
        $agg = ['created' => 0, 'replayed' => 0, 'insufficient' => 0, 'errors' => 0];
        $errorSamples = [];
        foreach ($procs as $p) {
            $line = collect(explode("\n", trim($p->getOutput())))->last(fn ($l) => str_starts_with($l, 'RESULT:'));
            if (! $line) {
                $agg['errors']++;
                $errorSamples[] = 'worker produced no result: ' . trim($p->getErrorOutput());
                continue;
            }
            $r = json_decode(substr($line, 7), true);
            foreach (['created', 'replayed', 'insufficient', 'errors'] as $k) {
                $agg[$k] += $r[$k];
            }
            $errorSamples = array_merge($errorSamples, $r['samples']);
        }
        foreach ($files as $f) {
            @unlink($f);
        }

        // ---- 5. verify from the DB
        $sumAfter = (int) Wallet::whereIn('id', $userWalletIds)->sum('balance');
        $feeAfter = $wallets->systemWallet(WalletService::FEE)->balance;

        $runTxns = WalletTransaction::where('type', 'transfer')->where('idempotency_key', 'like', $prefix . 't:%');
        $dbTransfers = (clone $runTxns)->count();
        $dbFees = (int) (clone $runTxns)->sum('fee');

        $negative = Wallet::where('type', 'user')->where('balance', '<', 0)->count();

        $walletMismatch = DB::selectOne("
            SELECT COUNT(*) c FROM wallets w
            LEFT JOIN (
                SELECT wallet_id, SUM(CASE WHEN direction='credit' THEN amount ELSE -amount END) s
                FROM ledger_entries GROUP BY wallet_id
            ) l ON l.wallet_id = w.id
            WHERE w.balance <> COALESCE(l.s, 0)")->c;

        $g = DB::selectOne("SELECT
            COALESCE(SUM(CASE WHEN direction='debit' THEN amount END),0) d,
            COALESCE(SUM(CASE WHEN direction='credit' THEN amount END),0) c
            FROM ledger_entries");

        $unbalancedTxns = DB::selectOne("
            SELECT COUNT(*) c FROM (
                SELECT wallet_transaction_id FROM ledger_entries
                GROUP BY wallet_transaction_id
                HAVING SUM(CASE WHEN direction='debit' THEN amount ELSE 0 END)
                    <> SUM(CASE WHEN direction='credit' THEN amount ELSE 0 END)
            ) x")->c;

        $checks = [
            ['Money conserved (users + fee wallet unchanged in total)', ($sumAfter + ($feeAfter - $feeBefore)) === $sumBefore, $this->rs($sumBefore) . ' -> ' . $this->rs($sumAfter + ($feeAfter - $feeBefore))],
            ['Fee wallet gained exactly the fees on the ledger', ($feeAfter - $feeBefore) === $dbFees, $this->rs($feeAfter - $feeBefore) . ' vs ' . $this->rs($dbFees)],
            ['No user wallet is negative', $negative === 0, "{$negative} negative"],
            ['wallet.balance == sum of its ledger entries (all wallets)', (int) $walletMismatch === 0, "{$walletMismatch} mismatches"],
            ['Total debits == total credits (whole ledger)', (int) $g->d === (int) $g->c, $this->rs((int) $g->d) . ' / ' . $this->rs((int) $g->c)],
            ['Every transaction is individually balanced', (int) $unbalancedTxns === 0, "{$unbalancedTxns} unbalanced"],
            ['Money cut once: DB transfers == transfers created by workers', $dbTransfers === $agg['created'], "{$dbTransfers} vs {$agg['created']}"],
            ['Every call accounted for', array_sum($agg) === $totalCalls, 'created+replayed+insufficient+errors = ' . array_sum($agg) . " / {$totalCalls}"],
            ['No unexpected errors / deadlocks leaked', $agg['errors'] === 0, "{$agg['errors']} errors"],
        ];

        $this->newLine();
        $this->table(['Check', 'Result', 'Detail'], array_map(fn ($c) => [$c[0], $c[1] ? 'PASS' : 'FAIL', $c[2]], $checks));
        $this->line(sprintf(
            'created=%d replayed(dedup)=%d insufficient=%d errors=%d | %.2fs (~%d calls/sec)',
            $agg['created'], $agg['replayed'], $agg['insufficient'], $agg['errors'], $elapsed, $totalCalls / max($elapsed, 0.001)
        ));
        foreach (array_slice($errorSamples, 0, 5) as $s) {
            $this->warn("  sample error: {$s}");
        }

        $ok = collect($checks)->every(fn ($c) => $c[1]);
        $ok ? $this->info('TOTAL MATCHING: yes, all checks passed') : $this->error('TOTAL MATCHING: NO, something is wrong');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function rs(int $paise): string
    {
        return number_format($paise / 100, 2);
    }
}
