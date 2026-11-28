<?php

namespace App\Lottery;

use App\Chain\Anvil;
use App\Chain\Hex;
use App\Chain\JsonRpcChainClient;
use App\Chain\Signer;
use Closure;

/**
 * Plays the first weeks of the lottery on the local chain at high speed, so the demo opens with
 * a draw history and a leaderboard. Everything happens through real transactions; only the
 * clock is moved. Ends partway into the next round, with some players already in.
 */
final class DemoSeeder
{
    public function __construct(
        private readonly JsonRpcChainClient $chain,
        private readonly LotteryContract $lottery,
        private readonly Keeper $keeper,
        private readonly DemoBots $bots,
    ) {}

    public function needed(): bool
    {
        return $this->lottery->nextRound() === 0 && (new Anvil($this->chain))->now() < $this->lottery->roundStart(0);
    }

    /** @param Closure(string): void $report */
    public function run(int $rounds, Closure $report): void
    {
        $anvil = new Anvil($this->chain);
        $length = $this->lottery->params()['round_length'];
        // In the replayed weeks the visitor plays too, now and then, so "You" has a history.
        $players = array_map(
            fn (array $player) => $player['visitor'] ? [...$player, 'habit' => 0.6] : $player,
            Players::demo(),
        );

        for ($r = 0; $r < $rounds; $r++) {
            $anvil->warpTo($this->lottery->roundStart($r) + 3600);
            if ($r === 3) {
                $this->whaleSellsSome($anvil, $players);
            }
            $anvil->settle($this->bots->tick($anvil->now(), true, $players)); // claims
            $anvil->settle($this->bots->tick($anvil->now(), true, $players)); // last round's prizes
            $anvil->warpTo($this->lottery->roundEnd($r));
            $this->settleKeeper($anvil); // close
            $anvil->mine(); // the target block
            $anvil->mine(); // its hash is readable from the next one
            $this->settleKeeper($anvil); // draw
            $report("round {$r} played");
        }

        $anvil->warpTo($this->lottery->roundStart($rounds) + (int) ($length * 2.5 / 7));
        // Prizes from the last replayed round, and the claims of players whose moment has come.
        $anvil->settle($this->bots->tick($anvil->now()));
        $anvil->settle($this->bots->tick($anvil->now()));
        $report("round {$rounds} open");
    }

    private function settleKeeper(Anvil $anvil): void
    {
        $this->keeper->tick();
        if ($this->keeper->inFlight() !== null) {
            $anvil->settle([$this->keeper->inFlight()]);
        }
    }

    /** A large holder moves tokens to a smaller one mid-round: tickets follow only from the next round. */
    private function whaleSellsSome(Anvil $anvil, array $players): void
    {
        [$whale, $buyer] = [$players[1], $players[4]];
        $hash = (new Signer($this->chain, $whale['key']))->send(
            config('lottery.hold_token.address'),
            Hex::encodeCall('transfer(address,uint256)', [$buyer['address'], '30000'.str_repeat('0', 18)]),
            100_000,
        );
        $anvil->settle([$hash]);
    }
}
