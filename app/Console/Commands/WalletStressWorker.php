<?php

namespace App\Console\Commands;

use App\Exceptions\InsufficientFundsException;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Console\Command;
use Throwable;

/** Internal: one parallel worker for wallet:stress. Not meant to be run by hand. */
class WalletStressWorker extends Command
{
    protected $signature = 'wallet:stress-worker {--plan=} {--start-at=}';
    protected $description = 'Internal worker for wallet:stress';
    protected $hidden = true;

    public function handle(WalletService $wallets): int
    {
        $plan = json_decode(file_get_contents($this->option('plan')), true);

        // load users up front so we don't spend the parallel window on boot work
        $users = User::whereIn('id', collect($plan)->pluck('from')->unique())->get()->keyBy('id');

        // busy-wait so every worker starts at the same instant
        $startAt = (float) $this->option('start-at');
        while (microtime(true) < $startAt) {
            usleep(500);
        }

        $r = ['created' => 0, 'replayed' => 0, 'insufficient' => 0, 'errors' => 0, 'samples' => []];

        foreach ($plan as $item) {
            try {
                $res = $wallets->transfer($users[$item['from']], $item['to'], $item['amount'], $item['key']);
                $res['replayed'] ? $r['replayed']++ : $r['created']++;
            } catch (InsufficientFundsException) {
                $r['insufficient']++;
            } catch (Throwable $e) {
                $r['errors']++;
                if (count($r['samples']) < 3) {
                    $r['samples'][] = substr(get_class($e) . ': ' . $e->getMessage(), 0, 200);
                }
            }
        }

        $this->line('RESULT:' . json_encode($r));

        return self::SUCCESS;
    }
}
