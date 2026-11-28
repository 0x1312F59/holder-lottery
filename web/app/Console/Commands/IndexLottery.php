<?php

namespace App\Console\Commands;

use App\Lottery\LotteryIndexer;
use Illuminate\Console\Command;
use Throwable;

/** Runs the indexer in a loop (or once with --once). */
class IndexLottery extends Command
{
    protected $signature = 'lottery:index {--once : Do a single pass and exit} {--interval=1 : Seconds between passes}';

    protected $description = 'Copy the lottery\'s events from the chain into the database';

    private bool $running = true;

    public function handle(LotteryIndexer $indexer): int
    {
        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);
        do {
            try {
                do {
                    $result = $indexer->tick();
                    if ($result['events'] || $result['reorg_from'] !== null) {
                        $this->line(sprintf(
                            'blocks to %d: %d event(s)%s',
                            $result['scanned_to'], $result['events'],
                            $result['reorg_from'] !== null ? ", reorganisation, rescanned from block {$result['reorg_from']}" : '',
                        ));
                    }
                } while ($result['scanned_to'] < $result['head'] && $this->running); // catch up first
            } catch (Throwable $exception) {
                // Keep going: an unreachable node or a transient error must not stop indexing.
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
