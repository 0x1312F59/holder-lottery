<?php

namespace App\Console\Commands;

use App\Chain\ChainClient;
use App\Chain\JsonRpcChainClient;
use App\Lottery\DemoBots;
use App\Lottery\DemoSeeder;
use App\Lottery\Keeper;
use Illuminate\Console\Command;
use Throwable;

/** Closes and draws rounds as they end; in the demo, also plays the other players. */
class RunKeeper extends Command
{
    protected $signature = 'lottery:keep {--once : Do a single pass and exit} {--interval=1 : Seconds between passes}';

    protected $description = 'Close, draw and (if missed) void rounds as they come due';

    private bool $running = true;

    public function handle(ChainClient $chain, Keeper $keeper, DemoBots $bots): int
    {
        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);

        if (config('lottery.demo') && $chain instanceof JsonRpcChainClient) {
            $seeder = app(DemoSeeder::class);
            if ($seeder->needed()) {
                $this->info('replaying the first weeks of the demo lottery');
                $seeder->run(config('lottery.demo_rounds'), fn (string $line) => $this->line($line));
            }
        }

        do {
            try {
                if (($action = $keeper->tick()) !== null) {
                    $this->line($action);
                }
                if (config('lottery.demo')) {
                    $now = $chain->block($chain->blockNumber())['timestamp'];
                    foreach ($bots->tick($now) as $hash) {
                        $this->line("demo player transaction {$hash}");
                    }
                }
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());
            }
            if ($this->option('once')) {
                break;
            }
            sleep((int) $this->option('interval'));
        } while ($this->running);

        return self::SUCCESS;
    }
}
