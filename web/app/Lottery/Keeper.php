<?php

namespace App\Lottery;

use App\Chain\ChainClient;
use App\Chain\Signer;

/**
 * Moves rounds along: closes a round once its time is up, draws it as soon as the target block
 * is mined, and voids it if the draw was somehow missed. Every step is permissionless except
 * that drawing needs the next secret of the hash chain, which only the keeper knows.
 *
 * One transaction at a time: a step is not repeated while the previous one is unmined.
 */
final class Keeper
{
    private ?string $inFlight = null;

    private int $sentAt = 0;

    public function __construct(
        private readonly ChainClient $chain,
        private readonly LotteryContract $lottery,
        private readonly Signer $signer,
        private readonly ?HashChain $secrets,
    ) {}

    /** @return string|null what was done, if anything */
    public function tick(): ?string
    {
        if ($this->inFlight !== null) {
            $receipt = $this->chain->receipt($this->inFlight);
            if ($receipt === null && time() - $this->sentAt < 30) {
                return null;
            }
            $this->inFlight = null;
        }

        $head = $this->chain->blockNumber();
        $now = $this->chain->block($head)['timestamp'];
        $number = $this->lottery->nextRound();
        $round = $this->lottery->round($number);

        if ($round['status'] === LotteryContract::OPEN && $now >= $this->lottery->roundEnd($number)) {
            return $this->send(LotteryContract::closeCall(), "close round {$number}");
        }
        if ($round['status'] !== LotteryContract::CLOSED || $head <= $round['target_block']) {
            return null;
        }
        if ($head > $round['target_block'] + LotteryContract::BLOCKHASH_WINDOW) {
            return $this->send(LotteryContract::voidCall(), "void round {$number}: its target block hash expired");
        }
        $secret = $this->secrets?->secretFor($this->lottery->seedCommitment());
        if ($secret === null) {
            return "round {$number} waits for a draw, but the commitment is not on this keeper's chain";
        }

        return $this->send(LotteryContract::drawCall($secret), "draw round {$number}", 600_000);
    }

    private function send(string $data, string $action, int $gas = 300_000): string
    {
        $this->inFlight = $this->signer->send($this->lottery->address(), $data, $gas);
        $this->sentAt = time();

        return "{$action} ({$this->inFlight})";
    }

    /** The hash of the transaction sent last and not yet seen mined, if any. */
    public function inFlight(): ?string
    {
        return $this->inFlight;
    }
}
