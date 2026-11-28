<?php

namespace App\Lottery;

use App\Chain\ChainClient;
use App\Chain\Hex;
use App\Chain\Signer;

/**
 * The other players of the local demo. Each claims tickets once per round, at a moment of
 * its own, unless it forgets (how often depends on its habit), and collects prizes it won.
 * Decisions are derived from the round number, so they are the same every time.
 */
final class DemoBots
{
    /** @var array<string, array{hash: string, at: int}> address => transaction in flight */
    private array $inFlight = [];

    public function __construct(
        private readonly ChainClient $chain,
        private readonly LotteryContract $lottery,
    ) {}

    /**
     * Sends the claims and prize collections due at chain time `$now`.
     *
     * @param  bool  $ignoreDelays  claim at once instead of at each player's own moment
     * @param  list<array{name: string, address: string, visitor: bool, habit: float, key: string}>|null  $players
     * @return list<string> transaction hashes
     */
    public function tick(int $now, bool $ignoreDelays = false, ?array $players = null): array
    {
        $round = $this->lottery->roundAt($now);
        if ($round < 0) {
            return [];
        }
        $sent = [];
        foreach ($players ?? Players::bots() as $player) {
            if ($this->busy($player['address'])) {
                continue;
            }
            $data = $this->claimDue($player, $round, $now, $ignoreDelays) ? LotteryContract::claimTicketsCall() : $this->collectCall($player);
            if ($data === null) {
                continue;
            }
            $hash = (new Signer($this->chain, $player['key']))->send($this->lottery->address(), $data, 400_000);
            $this->inFlight[$player['address']] = ['hash' => $hash, 'at' => time()];
            $sent[] = $hash;
        }

        return $sent;
    }

    /** Whether `$player` plays round `$round` at all: a fixed coin toss weighted by habit. */
    public static function plays(array $player, int $round): bool
    {
        return self::fraction("{$player['name']}:{$round}:play") < $player['habit'];
    }

    /** Seconds into the round at which `$player` claims: somewhere in its first five days. */
    public static function claimDelay(array $player, int $round, int $roundLength): int
    {
        return (int) (self::fraction("{$player['name']}:{$round}:when") * $roundLength * 5 / 7);
    }

    private function claimDue(array $player, int $round, int $now, bool $ignoreDelays): bool
    {
        if (! self::plays($player, $round)) {
            return false;
        }
        $delay = $ignoreDelays ? 0 : self::claimDelay($player, $round, $this->lottery->params()['round_length']);

        return $now >= $this->lottery->roundStart($round) + $delay
            && $this->lottery->ticketsOf($round, $player['address']) === 0
            && $this->lottery->eligibleTickets($round, $player['address']) > 0;
    }

    /** A claimPrizes call for prizes owed from recent rounds, or null if there are none. */
    private function collectCall(array $player): ?string
    {
        $next = $this->lottery->nextRound();
        $rounds = [];
        for ($r = max(0, $next - 4); $r < $next; $r++) {
            $owed = $this->chain->call($this->lottery->address(), Hex::encodeCall('prizeOwed(uint256,address)', [$r, $player['address']]));
            if (Hex::toDecimal($owed) !== '0') {
                $rounds[] = $r;
            }
        }

        return $rounds === [] ? null : LotteryContract::claimPrizesCall($rounds);
    }

    private function busy(string $address): bool
    {
        $pending = $this->inFlight[$address] ?? null;
        if ($pending === null) {
            return false;
        }
        if ($this->chain->receipt($pending['hash']) === null && time() - $pending['at'] < 30) {
            return true;
        }
        unset($this->inFlight[$address]);

        return false;
    }

    private static function fraction(string $label): float
    {
        return hexdec(substr(Hex::keccak($label), 2, 12)) / 0xFFFFFFFFFFFF;
    }
}
